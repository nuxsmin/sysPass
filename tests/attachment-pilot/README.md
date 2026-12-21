<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Account-view attachment pilot (#2116)

Choose the **native registry** for [ADR-0011 D10](../../docs/adr/0011-keep-server-side-rendering-with-an-auto-escaping-renderer.md#d10-attachment-contract-for-2097).
All three implementations passed. The root marker gives a direct Page and a
Fragment the same dispatch contract. Shell-owned teardown can clear a dialog
before its root leaves the DOM. Every replacement path must call it.

| Option | Minified JS bytes | gzip bytes | Dispatch and lifetime |
| --- | ---: | ---: | --- |
| Envelope | 2,210 | 959 | An allowlisted `binder` works on a Fragment. Direct entry needs a separate Page mapping, which can drift. |
| Stimulus 3.2.2 | 46,779 | 11,475 | `data-controller` and `data-action` automate discovery. Observer callbacks run asynchronously after DOM changes. The additional runtime buys little for one shell-owned root. |
| Native | 2,105 | 904 | One `data-sp-view` key, explicit setup and disposal, no new runtime. |

These are complete additional pilot bundles including common shell and account
behaviour. They exclude existing jQuery/MDL, HTML, source maps and test code.
The 55-byte compressed difference between the two explicit registries carries
little weight. The extra dispatch protocol is the deciding cost.

## Reproduce

Use a disposable checkout, Node 24, npm and an installed Chromium. From the
repository root run

```sh
npm ci
npm run build
npm ci --prefix tests/attachment-pilot --ignore-scripts
CHROMIUM=/usr/bin/chromium node tests/attachment-pilot/run.mjs
```

Set `CHROMIUM` to the local executable or omit it for a matching Playwright
browser. The normal build regenerates assets and may dirty the checkout.
The separate pilot install supplies only test packages. The runner uses the
root build tools to bundle a single in-memory IIFE per variant (esbuild 0.28.2,
ES2020), minify with Terser 5.51.4 (compress and mangle), and measure UTF-8
and gzip level 9 bytes. The current [asset script](../../scripts/build-assets.sh)
minifies each JS file separately, so a production ES module entry needs an
explicit bundling step. The experiment sets no production browser floor.

## Evidence and limits

At `f7a9a68b6`, Node 24.22.3, Playwright Core 1.63.0 and headless Chromium
156.0.8078.79 passed all six cases with the checked-in assets and again after
the normal build. The build reported Sass deprecations and CSS syntax warnings.
For each approach [the runner](run.mjs) exercises both direct entry and
in-shell navigation. Only attachment metadata and the adapter vary.

- Each case mounts four roots and disposes four. Each mount issues one
  `accountFile/list/7` request and displays its returned text. Each reveal click
  fires once. Close and Escape clear the synthetic value. The runner simulates
  departure while a modal is open and retains the old node to verify the dialog
  closed, the output cleared, the MDL widget downgraded and clicks became inert.
- Vendored jQuery 3.3.1 handles shell navigation. The material-blue MDL script
  upgrades one button per root. Each document enforces
  `default-src 'none'; script-src 'self'; connect-src 'self'`. No CSP violations
  or browser errors occurred. This tests the isolated scripts, excluding full
  application boot, styling, other widgets and deployment policies.
- The same hostile string appears escaped inside a server-created `strong` and as
  a JSON file name assigned via `textContent`. Both render literally without
  creating injected elements. The named Fragment sink rejects errors, an
  untyped HTML field, duplicate roots and unknown dispatch keys. Invalid direct
  entry also fails closed. Server-side producer control remains essential.
- Playwright intercepts every request. The synthetic Page, Fragment and file
  response isolate attachment from PHP, authorization, real data and transport.
  The file response is simplified JSON. This does not verify the production
  file format, linked-account loading, request races or full legacy coexistence.
  All options expose request completion and DOM effects to the
  [Tier A contract](../ui/src/contracts.ts). #2097 still needs real HTTP and
  smoke coverage on both paths. No production routes or bundles ship this pilot.
