# Selective settings pull

Refs #3321 and #3282.

Phase 1 adds a manual comparison and selective apply to Remote FOG Servers. An enabled pairing with a confirmed TLS pin and a scoped Bearer token can read the eight core display settings from the source. The local administrator chooses the changes. Settings absent from the source remain local. Older sources without the v1 route are reported as unsupported.

The comparison captures both servers' values. Apply rechecks the source and compares the selected local rows under a database lock before saving. Changes since the comparison require a fresh comparison. Each successful setting write uses the existing audit model. The request's audit header identifies the source pairing.

Qualification uses two independent Beta installations. Record the tested Core revisions and verify both directions, selective and empty values, conflicts, malformed responses, permission boundaries, and source failures. Restore the test settings when finished.
