# API Documentation and Swagger UI

The API Documentation page (`?node=apidocs`) uses Swagger UI's definition
selector. **API v1** is selected on first load. Select **Unversioned
(frozen)** to explore the legacy API. Try it out uses the server URL of
the selected contract.

| Purpose | Document relative to the web root | Format | Try it out base |
|---|---|---|---|
| API v1 in Swagger UI | `api/v1/system/openapi/ui` | OpenAPI 3.0.3 | `api/v1` |
| API v1 for API tools and webhook definitions | `api/v1/system/openapi` | OpenAPI 3.1.0 | `api/v1` |
| Frozen unversioned API | `system/openapi` | OpenAPI 3.0.3 | The web root |

Both v1 documents use the v1 generator paths, schema metadata, and security
schemes. The display document keeps the generator's OpenAPI 3.0 spelling,
including `nullable`, and includes request examples. The canonical document
also includes the top-level `webhooks` definitions. All three documents use
the existing API authentication gate.

The page provides both same-origin document URLs to Swagger UI through
`urls` and uses its native selector. The standalone preset is paired with
the vendored bundle at version 5.32.13. The existing FOG theme, deep links,
and request snippet generators are used. FOG owns the navigation URL and
history state. When AJAX navigation replaces the page fragment, it reattaches
the same Swagger mount, preserving the selected definition. Switching
definitions clears credentials entered through **Authorize** as part of
Swagger UI's normal definition switch. Existing same-origin sessions
continue to be sent.

## Browser checks

1. Sign in, open API Documentation, and confirm the selector shows API v1.
2. Expand a read-only operation and use Try it out. Confirm the request URL
   uses the v1 base and the snippet tabs appear. Switch to the frozen API
   and repeat. Confirm the request now uses the bare web root.
3. Leave API Documentation through the web UI, then return using AJAX
   navigation. Confirm the same Swagger instance and selection are present.
4. Open the full v1 document and verify that it is OpenAPI 3.1.0 with
   webhook definitions. Verify the console in both FOG themes.
5. To compare expansion cost, open the same operation on both definitions
   after the initial render settles. Measure from click to rendering of
   the operation body, use the same browser and machine, and report a
   median over repeated expansions.
