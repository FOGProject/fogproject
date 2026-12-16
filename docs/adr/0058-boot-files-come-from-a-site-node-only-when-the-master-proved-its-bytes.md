# Boot files come from a site node only when the master proved its bytes

## Status

accepted, 2026-12-15, on the maintainer's decision for #2892 phase 2. The trust
rule in D1 is the maintainer's, dated 2026-12-15: an https boot gets the kernel
and init from a site node only if that node serves https with a certificate
that FOG issued. Otherwise it gets them from the main server. It never
downgrades.

This extends the source table of ADR 0046 with the boot files.

## Context

The FOS kernel and init are code that the client runs. Today every client
fetches them from the main server. A site with a slow link to the main server
loads them over that link on every boot. The site already has a storage node
(#2407), so the node can serve them, but a node is a second source of code.
A wrong or stale file costs the client its boot. A file from a node that FOG
did not vouch for is a worse failure: the client runs it.

## Decisions

- **D1. The trust rule.** A scope switch (`networkScopes.nsBootFiles`, off by
  default) lets the clients of that scope use a site node for the kernel and
  init. An http boot uses a node over http. An https boot uses a node only if
  the node serves https (`serveHttps`) with a valid TLS pin and the master
  proved the files over that https. A boot never moves from http to https and
  never from https to http. Every other case stays on the main server.
- **D2. The master proves the bytes.** `BootFileProbe` runs in the main
  server's sync service and is the only writer of `bootFileNodes`. For each
  eligible node and each file in use, it fetches the file over http and, when
  the node is https-capable, over https. It hashes the body as it streams.
  A flag per scheme is 1 only when the SHA-256 equals the main server's own.
  Any error sets the flag to 0. The row holds the hash the node served, the
  ETag per scheme (a later pass sends `If-None-Match`), and the database clock.
- **D3. The selector reads only proven, fresh rows.** `SiteBootFiles::pick()`
  offers a node only when every wanted file has a row whose hash equals the
  main server's current checksum, whose flag for the scheme of the boot is 1,
  and whose check is no older than three sync periods by the database clock
  (`SiteBootFiles::window()`). The master's own files must still match their
  checksums, so a Kernel Update in flight sends no boot to a node.
- **D4. The probe proves the URL that the client fetches.** `SiteBootFiles::
  nodeBase()` is the one builder of the node prefix. The selector gives it to
  the client and the probe fetches under it.
- **D5. Pin binding.** An https probe stores the TLS pin it passed with
  (`bootFileNodes.bfnTlsPin`). The https gate in the selector needs the row's
  pin to equal the node's live `tlsPin`. A node that gets a new key is not
  offered over https until a probe passes with the new pin. A 304 that
  confirms bytes already proven records the pin of the connection that
  returned it.
- **D6. The probe trusts the FOG root and nothing else.** The https probe
  checks the node's certificate against the published root
  (`management/other/ca.cert.pem`, `CURLOPT_CAINFO`). `CURLOPT_CAPATH` is an
  empty directory that the probe makes, so libcurl's built-in CA path does not
  count. The pin, `CURLOPT_SSL_VERIFYPEER` and `CURLOPT_SSL_VERIFYHOST` 2
  stay. A public certificate does not pass, and neither does a certificate an
  admin supplied by hand.
- **D7. The node mirrors the files.** `BootFileMirror` runs on a storage node.
  It copies the files in use from the main server, checks the SHA-256, and
  writes them atomically. A node never probes and never writes
  `bootFileNodes`. The download is https only, authenticated by the main
  server's key pin (`FosTlsPin::kernelWeb()`, the same pin FOS gets as
  `fogpin=`), with no redirect. A CA check cannot work here: a node publishes
  its own root as `ca.cert.pem`, not the main server's (#2911). The install
  goes over SFTP as the node's storage account, because the boot directory
  belongs to that account and the service runs as the web user. The node
  copies a file to a temporary name, then renames it into place. OpenSSH
  refuses a rename over an existing file. So the node first renames the old
  file aside. It then checks the hash of the new file, and puts the old file
  back if the check fails.
- **D8. The fallback is the main server.** On iPXE the kernel is fetched as
  `fogkern` from the node first (`--timeout 10000`), then from the main server
  if the node does not answer. The init line has the same fallback. On U-Boot
  the document has a second label that uses the main server's URLs. Any miss
  in the selector leaves the relative URLs, as before.
- **D9. A plugin that chose a source is left alone.** The selector runs only
  when a plugin changed none of the kernel, init and web server, and the host's
  own kernel and init are bare file names. The Location plugin sets its own
  node and wins.
- **D10. One definition of ready.** The Boot files column of the scope list
  calls `SiteBootFiles::readyNodeIDs()`, which uses the selector's held-rows
  query and ready rule. The count is what a boot would accept for at least one
  scheme.
- **D11. One file name rule.** `SiteBootFiles::validName()` is the only
  definition: one path segment of plain characters, with no `..`.
  There is one exception (#2914): a WinPE media file is named
  `winpe/<id>/<file>`, because three media can hold files with the same name.
  `SiteBootFiles::winpeName()` is the only rule for that name: a decimal id
  from 1 to 2147483647 with no leading zero, and one of `bcd`, `boot.sdi` or
  `boot.wim`. `winpeFileName()` is the only builder. `validName()` still
  refuses every name with a slash. `urlPath()` encodes each segment of an
  accepted name, so the probe asks for the slash name as a real path.

## Known gaps

- **No issuer check.** The probe does not compare the node's certificate issuer
  with the Web CA of this server. The Web CA certificate is not published and
  the web tier cannot read it (ADR 0036), so the probe has no reliable copy.
  What a node must pass is the chain to the FOG root plus the stored pin. A
  certificate that the FOG root signed for another purpose would pass the chain
  check, and the pin still has to match. This does not downgrade a boot: iPXE
  embeds only the Web CA (ADR 0016). A client that meets such a certificate
  refuses that node, and the relative `||` fallback fetches the file from this
  server over https.
- **A TLS-terminating proxy.** A proxy that sends none of `HTTPS`,
  `X-Forwarded-Proto` and `Forwarded` makes FOG treat the whole boot as http,
  as it does today: `boot-url` and `web=` are already http. The selector then
  offers a node over http only, so the site node fetch is http too.
- **HTTPS over IPv6 is off.** `SiteBootFiles::HTTPS_V6` is false until a rig
  shows that iPXE accepts a bracketed IPv6 host with an IP SAN. An IPv6 boot
  uses a node over http only.
- **A hostname `FOG_WEB_HOST` stops the mirror.** The pin is looked up by IP
  address, so a hostname gets no pin. The mirror then idles with "no pin for
  the main server", and clients keep booting from the main server. A DNS
  lookup on the node does not get to decide whom the node trusts.
- **The U-Boot fallback is unit-tested only.** The second label has no run on a
  real board.
- **An older iPXE or FOS.** The feature needs no change in FOS. It changes the
  menu that the server renders.

## Consequences

- **The feature is off by default.** A default install changes nothing. A scope
  needs its Boot files switch on, a site node in the scope, and a node that
  holds the files. The sync service must run. The master checks every sync
  period, so a node becomes usable after the first pass that proves it.
- **A new file name or a Kernel Update is a short fallback.** Until the node
  has the new bytes and the master has proved them, clients use the main
  server.
- **Schema.** Named step `gh2892-site-boot-files` adds `networkScopes.nsBootFiles`
  and the table `bootFileNodes` with `bfnTlsPin`. A node deleted takes its rows
  (ADR 0031).
- **Downstream.** FogApi gains no route class. The network scope gains the
  field `bootFiles`.
