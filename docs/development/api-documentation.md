# API Documentation and Swagger UI

The API Documentation page (`?node=apidocs`) uses Swagger UI's definition
selector, with the label "API version". It has **API v2 (newest)**, **API v1**
and **Old addresses without a version (deprecated)**, and starts with version 2.
Try it out uses the server URL of the selected contract.

| Purpose | Document relative to the web root | Format | Try it out base |
|---|---|---|---|
| API v2 in Swagger UI | `management/index.php?node=apidocs&sub=getV2Document` | OpenAPI 3.0.3 | `api/v2` |
| API v2 for API tools and webhook definitions | `api/v2/openapi` | OpenAPI 3.1.0 | `api/v2` |
| API v1 in Swagger UI | `api/v1/system/openapi/ui` | OpenAPI 3.0.3 | `api/v1` |
| API v1 for API tools and webhook definitions | `api/v1/system/openapi` | OpenAPI 3.1.0 | `api/v1` |
| Frozen unversioned API | `system/openapi` | OpenAPI 3.0.3 | The web root |

Both v1 documents use the v1 generator paths, schema metadata, and security
schemes. The display document keeps the generator's OpenAPI 3.0 spelling,
including `nullable`, and includes request examples. The canonical document
also includes the top-level `webhooks` definitions. The v1 and the unversioned
documents use the existing API authentication gate.

`api/v2/openapi` takes a Bearer token and drops the session, so the page cannot
read it. `getV2Document` is a page request: it needs a session with
`settings.view`, and answers 503 when the API is off. It sets the web root and
fires `API_VALID_CLASSES` as an API request does, so its paths are the ones of
the API. `V2OpenAPI::document(true)` makes the 3.0.3 form.

`fog.apidocs.list.js` adds one Swagger UI plugin. It shows the title, and puts
the rest of the introduction into the closed section **About this API**. It also
joins a wrapped line such as `9457) that` to the line before it, because Swagger
UI's Markdown makes a numbered list of it.

The page provides the same-origin document URLs to Swagger UI through
`urls` and uses its native selector. The standalone preset is paired with
the vendored bundle at version 5.32.13. The existing FOG theme, deep links,
and request snippet generators are used. FOG owns the navigation URL and
history state. When AJAX navigation replaces the page fragment, it reattaches
the same Swagger mount, preserving the selected definition. Switching
definitions clears credentials entered through **Authorize** as part of
Swagger UI's normal definition switch. Existing same-origin sessions
continue to be sent.

## Browser checks

1. Sign in, open API Documentation, and confirm the selector shows API v2
   and **About this API** is closed.
2. Expand a read-only operation and use Try it out. Confirm the request URL
   uses the v2 base and the snippet tabs appear. Without a token the answer is
   401. Switch to v1 and to the old addresses and repeat. Confirm the request
   uses the v1 base, then the bare web root.
3. Leave API Documentation through the web UI, then return using AJAX
   navigation. Confirm the same Swagger instance and selection are present.
4. Open the full v1 and v2 documents and verify that they are OpenAPI 3.1.0 with
   webhook definitions. Verify the console in both FOG themes.
5. To compare expansion cost, open the same operation on each definition
   after the initial render settles. Measure from click to rendering of
   the operation body, use the same browser and machine, and report a
   median over repeated expansions.
