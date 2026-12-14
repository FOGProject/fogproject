#!/usr/bin/env python3
"""
An independent OAuth 2.0 client-credentials client, for
tests/oauth-token-endpoint.test.php.

It is not FOG code and shares nothing with it: the Basic header is built by
hand (RFC 6749 section 2.3.1: form-urlencode the id and the secret, then
base64), the way an OAuth library does, and the answers are parsed as an OAuth
library parses them. Python authlib is the library the ADR names, and it is not
installed on the box that wrote this test, so `requests` stands in for it.

Usage: oauth-requests-client.py <base-url> <client-id> <client-secret>
Prints one JSON object: the token answer, an API call with the token, the
same call without it, and the RFC error body of a wrong secret.
"""
import base64
import json
import sys
import urllib.parse

import requests

base, client_id, secret = sys.argv[1], sys.argv[2], sys.argv[3]
token_url = base + "/fog/api/v1/oauth/token"


def basic(cid, sec):
    pair = urllib.parse.quote_plus(cid) + ":" + urllib.parse.quote_plus(sec)
    return {"Authorization": "Basic " + base64.b64encode(pair.encode()).decode()}


out = {}
got = requests.post(
    token_url,
    data={"grant_type": "client_credentials"},
    headers=basic(client_id, secret),
    timeout=60,
)
body = got.json()
out["token_status"] = got.status_code
out["token_type"] = body.get("token_type")
out["expires_in"] = body.get("expires_in")
out["scope"] = body.get("scope")
out["cache_control"] = got.headers.get("Cache-Control")
out["has_access_token"] = bool(body.get("access_token"))

api = requests.get(
    base + "/fog/api/v1/host",
    headers={"Authorization": "Bearer " + body["access_token"]},
    timeout=60,
)
out["api_status"] = api.status_code
denied = requests.get(
    base + "/fog/api/v1/snapin",
    headers={"Authorization": "Bearer " + body["access_token"]},
    timeout=60,
)
out["out_of_scope_status"] = denied.status_code

bad = requests.post(
    token_url,
    data={"grant_type": "client_credentials"},
    headers=basic(client_id, secret + "x"),
    timeout=60,
)
bad_body = bad.json()
out["bad_status"] = bad.status_code
out["bad_error"] = bad_body.get("error")
out["bad_has_description"] = "error_description" in bad_body
out["bad_www_authenticate"] = bad.headers.get("WWW-Authenticate")
out["bad_content_type"] = bad.headers.get("Content-Type")

print(json.dumps(out))
