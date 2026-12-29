#!/usr/bin/env python3
"""
A throwaway HTTP front for the REAL router, for tests/oauth-token-endpoint.test.php.

An independent OAuth client (curl, Python requests) speaks HTTP, and the
router runs as php-cgi in the test harness. This script is the missing wire:
it takes each HTTP request, runs it through one php-cgi child with the same
environment tests/lib/api-write-safety-db.php gives a request, and sends the
child's status, headers and body back. It adds no behavior of its own: no
header is added, removed or rewritten except the CGI Status line.

Usage: oauth-cgi-bridge.py <test-file> <database> [php-cgi option...]
Prints "PORT <n>" on its first line, then serves until it is killed. It binds
127.0.0.1 and port 0, so two runs never collide.

The scratch database credentials come from FOG_TEST_DSN, FOG_TEST_USER and
FOG_TEST_PASS in the environment, which the child inherits.
"""
import http.server
import os
import shutil
import subprocess
import sys

TEST_FILE = sys.argv[1]
DATABASE = sys.argv[2]
# The test passes problemCgiCacheOptions() here.
CGI_OPTIONS = sys.argv[3:]
PHP_CGI = shutil.which("php-cgi")


class Bridge(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.0"

    def _run(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else b""
        path, _, query = self.path.partition("?")
        env = {
            "PATH": os.environ.get("PATH", "/usr/bin:/bin"),
            "REDIRECT_STATUS": "200",
            "SNAP_CHILD": "1",
            "SNAP_REAL_DB": DATABASE,
            "SCRIPT_FILENAME": TEST_FILE,
            "REQUEST_METHOD": self.command,
            "REQUEST_URI": self.path,
            "QUERY_STRING": query,
            "SERVER_PROTOCOL": "HTTP/1.1",
            "REMOTE_ADDR": "192.0.2.10",
            # Row 44: the token endpoint and a Bearer token are refused over
            # plain HTTP. The bridge stands in for a TLS-terminating server.
            "HTTPS": "on",
            "CONTENT_LENGTH": str(len(body)),
        }
        for key in ("FOG_TEST_DSN", "FOG_TEST_USER", "FOG_TEST_PASS"):
            if key in os.environ:
                env[key] = os.environ[key]
        if self.headers.get("Content-Type"):
            env["CONTENT_TYPE"] = self.headers["Content-Type"]
        if self.headers.get("Authorization"):
            env["HTTP_AUTHORIZATION"] = self.headers["Authorization"]
        proc = subprocess.run(
            [PHP_CGI, "-q", "-d", "display_errors=0"] + CGI_OPTIONS,
            input=body,
            env=env,
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
        )
        head, _, payload = proc.stdout.partition(b"\r\n\r\n")
        if not _:
            head, _, payload = proc.stdout.partition(b"\n\n")
        status = 200
        lines = []
        for line in head.decode("latin-1").splitlines():
            if line.lower().startswith("status:"):
                status = int(line.split(":", 1)[1].strip().split()[0])
            elif ":" in line:
                lines.append(line)
        self.send_response(status)
        for line in lines:
            name, _, value = line.partition(":")
            self.send_header(name.strip(), value.strip())
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(payload)

    do_GET = do_POST = do_PUT = do_DELETE = do_PATCH = do_HEAD = _run

    def log_message(self, *args):
        pass


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Bridge)
print("PORT", server.server_address[1], flush=True)
server.serve_forever()
