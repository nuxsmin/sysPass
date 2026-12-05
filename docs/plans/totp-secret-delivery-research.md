<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# TOTP enrollment and recovery-code response handling

This source inspection informs the [migration plan](totp-plugin-retirement.md). No core TOTP response or browser test exists yet. Findings about existing helpers do not establish what headers every current route emits after PHP, the Web server or a proxy processes a response.

## Relevant response and frontend behavior

- [`LayoutHelper::setResponseHeaders()`](../../app/modules/web/Presenters/Helpers/LayoutHelper.php) sets `Cache-Control: public, no-cache, max-age=0, must-revalidate` for the layout it prepares. The [`RFC 9111 response directives`](https://www.rfc-editor.org/rfc/rfc9111#section-5.2.2) distinguish `no-cache`, which requires validation before reuse, from `no-store`, which directs compliant caches not to store the request or response. The layout header is not itself a no-storage contract; no claim is made about how a particular browser or intermediary actually caches a particular response.
- The frontend [`app-requests.js`](../../public/js/app-requests.js) defaults to `cache: false` and `addHistory: false`. If a caller opts into history, the helper retains the request options, including request data and callback, in an in-memory array. Its default AJAX error handler also incorporates response text into an error message and logs it. These are source-level properties of shared helpers, not evidence that existing routes put TOTP secrets in history or error responses.
- The accepted design needs to show a new provisioning secret or QR to its intended User and display newly generated recovery codes. A QR image and provisioning URI encode the same secret and need equivalent handling. The exact response format, endpoint and frontend are not selected; no current header or JavaScript default proves their confidentiality or single-display semantics.

## Delivery contract and verification

For responses containing a seed, QR, provisioning URI or recovery codes, explicitly set and test suitable sensitive-response headers, including `Cache-Control: no-store`, on successful and error paths, and verify they survive the actual middleware and deployment proxy. Do not rely on the AJAX `cache` option or a layout-only header to establish server and intermediary behavior. `no-store` is not a guarantee that a compromised client, malicious intermediary or browser extensions cannot retain data.

Deliver the data only to the authorized User's verified flow; do not place it in a URL, redirect, referrer, shared application bootstrap, analytics, client history, logs or exception response. Avoid retaining secret-bearing request options or callbacks through the shared history facility; ensure error handling cannot display or log a raw sensitive payload. Use a local QR renderer and avoid external QR services. Define whether an interrupted initial display requires an authorized restart or secure regeneration; for recovery codes, response loss after a committed regeneration must not revive previous codes. Clear UI state when the flow ends as feasible, without claiming JavaScript memory can be reliably zeroized.

Exercise real Web responses and frontend behavior with synthetic secrets: success, authorization denial, server error, timeout, cancellation, reload, back/forward, multiple tabs, expired pending enrollment and response loss. Assert headers and bodies at the external boundary, no secret in URL, application logs or helper history, no cross-User access, and correct resulting enrollment and recovery-code state. Test relevant browser and proxy configurations without claiming to control arbitrary intermediaries. These checks, the output format and maintainer security review remain open.
