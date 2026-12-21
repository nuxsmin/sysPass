<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# 0011 - Keep server-side rendering and move it to an auto-escaping, view-model-fed renderer

Status: Accepted (2026-11-02)
Issue: #2089
Related: ADR-0001 (superseded for template files), ADR-0002, ADR-0004, ADR-0006 (independent), ADR-0007, ADR-0008, ADR-0009

## Context

sysPass renders HTML in three different ways that have always been described by one phrase. **Page SSR** wraps content templates in `_layouts/main.inc` through `ControllerBase::upgradeView()` (`app/modules/web/Controllers/ControllerBase.php:153-164`). **Fragments** are HTML fetched over AJAX and injected into `#content` (`public/js/app-actions.js:41-70`), which is the normal path: a fresh authenticated shell loads its first content this way (`public/js/app-triggers.js:269-270`). **In-envelope HTML** is a server-rendered string inside `ActionResponse.data`, e.g. `data.html` from `Account/SearchController.php:51-59`. Nine Actions carry both a page and a fragment contract behind an `isAjax` flag.

The renderer is a bespoke engine that is not a sandbox and does not escape. `Template::assign()` stores values raw and the render path only reads them back (`app/modules/web/Mvc/View/Template.php:208-211,245`). Consequences measured during the original assessment: 85 template files, 15,439 lines, 2,963 PHP logic tags, **290 `use` imports inside `.inc` files** reaching Domain ports, models and DTOs, 1,048 `__()` calls, 506 `$_getvar()` reads, **107 echo sites with no `htmlspecialchars`**, and only 38 of 85 files escaping at all.

Nothing checks any of it. `LayerRules::phpFiles()` skips every non-`.php` file (`tests/SP/Architecture/LayerRules.php:388-417`), and ADR-0008's deprecation gate and lint gate include `suffix=".php"` too. ADR-0001 permits Presentation to depend on Domain ports and models, so the imports are legal today — but they are legal inside files no tool can parse, which means the layering of the presentation tier has never been enforced rather than merely permissive.

The leak has already happened once: `lib/SP/Domain/Account/Adapters/AccountSearchItem.php:221` returns `nl2br(htmlspecialchars($notes, ENT_QUOTES))` from a Domain adapter. ADR-0001 rule 3 bans only `__()` and `processException()` calls, so it passes. Under any auto-escaping renderer it becomes a visible defect, because already-escaped markup is escaped twice.

The Master Key stays server-side in the session-scoped store under either rendering strategy. Per-action authorisation and response minimisation define the secret boundary. Existing plaintext paths include explicit copy (`CopyPassController`), reveal (`AccountPasswordHelper`) and public-link access (`ViewLinkController`, subject to hash and expiry checks). Review these separately from renderer migration.

CI uses npm and [the asset build](../../scripts/build-assets.sh) to compile Sass and minify individual JavaScript and CSS files. The repository tracks minified assets under `public/` and the material-blue theme. The build can modify tracked files. A new ES module entry needs an explicit bundling step. Deployments must supply the built assets, and the PHP runtime requires no Node.js.

## Decision

**Keep server-side rendering and replace the Web renderer.** [#2089](https://github.com/nuxsmin/sysPass/issues/2089) tracks the migration and amendments. The numbered decisions below describe the target architecture.

1. **Retain SSR** for lower maintenance and testing costs. Centralised escaping and HTTP integration tests cover the rendered output.
2. **Distinguish Page, Fragment and in-envelope HTML.** Pages return HTML. Non-page responses use a single `ActionResponse` envelope with a typed Rendered Markup payload for HTML. Rename `ResponseType::PLAIN_TEXT` to `HTML` without changing behaviour. Later, replace `isAjax` branches with separate Page and Fragment routes using distinct values of the existing `r` parameter.
3. **The renderer becomes `latte/latte` `^3.1`**, added to `require` with `ext-tokenizer`. It is chosen because it is the only candidate that satisfies all three hard requirements at once: context-sensitive auto-escaping by default (`Latte\Runtime\Html` / `HtmlStringable` mark already-rendered markup, so nested rendering does not double-escape), an explicit sandbox policy, and PHP-syntax expressions inside tags. Its supported range (PHP 8.2–8.6) fits the `>=8.3 <8.6` window.
4. **Auto-escaping is a hard requirement, not an axis.** Options that cannot make unescaped output impossible by default were disqualified before scoring.
5. **Templates receive only View Models.** This supersedes ADR-0001’s Presentation row for template files. Enable `setSandboxMode(true)` with an explicit deny-by-default policy. Latte checks tags, filters and functions at compile time and methods and properties at runtime. Implicit `__toString()` calls bypass these checks. Exclude objects with sensitive or side-effecting string conversions from the entire View Model.
6. **Unescaped markup has a closed list of producers**: the renderer's own output and explicitly allowlisted Presentation helpers. A test fails when a value able to bypass escaping is constructed elsewhere, and `Latte\Runtime\Html` must never appear under `lib/SP/Domain`. In #2090, move line-break rendering to the template and return plain text from `AccountSearchItem::getShortNotes()`.
7. **Keep translations in templates.** Register `__()` as a template function and escape its result in the output context.
8. **Isolate compiled templates by release.** Use `CACHE_PATH/latte/<release version>` with `Version::getVersionStringNormalized()`, following `ContainerFactory::getCompilationPath()`. Warm each release with `warmupCache()` during deployment. Set `setAutoRefresh(DEBUG)` and never read another release’s compiled directory.
9. **DataGrid stops being a second composition system**: its `.inc` path resolution (`app/modules/web/Html/DataGrid/DataGridBase.php:196-225`) becomes ordinary template components.
10. **Use a native View Binder registry for migrated targets.** The [#2116 account-view comparison](../../tests/attachment-pilot/README.md) found all three approaches viable. A root marker works on both entry paths, avoids a second dispatch mapping for direct Pages and provides synchronous teardown without a controller runtime. Keep jQuery and MDL. Follow the attachment contract below.
11. **`bootstrap/getEnvironment` is folded into the shell render.** Every page currently pays one AJAX round trip before binding any behaviour (`app-main.js:410-435`), and ADR-0009 built Page Readiness around detecting failures of that request. This amends the Page Readiness definition in `CONTEXT.md` and ADR-0009's boot path.
12. **Keep theme resolution.** Preserve site and user preferences. Only `material-blue` is supported. There is no plugin view API commitment.
13. **Migrate one area at a time.** During dual runtime, a dedicated test compares the remaining legacy templates with a shrinking allowlist of theme-relative file paths. Track individual files because several migrations share a directory. Delete the test when the last legacy template is removed.
14. **Extend HTTP integration tests per area.** Use BodyChecker assertions for Render Contract roots, meaningful content and dispatch attributes. Verify escaping of hostile input, denied access and absence of unintended secret data. ADR-0009 Tier A in `tests/ui/` gates transport and boot changes only. It catches failures after the initial page response.
15. **Sequencing.** Follow the PHP 8.5 train (#1977). Neither ADR-0006 nor ADR-0007 is a prerequisite. Migrate at least one area to Latte before changing transport or boot. During migration, the Latte shell embeds legacy output through a single allowlisted bridge removed in #2111.

### D10 attachment contract for #2097

- Both the direct Page and the Fragment supply one content element under `#content` with `data-sp-view="account-view"`. Keep existing Render Contract roots and dispatch attributes inside it. The shell validates the single root and expected key against a fixed registry on both paths. Reject missing, unknown or mismatched keys and multiple roots. Never look up globals or fall through to a legacy dispatcher for a migrated target.
- The Fragment carries no binder field. Only a successful, expected same-origin Fragment Action may supply the Web adapter's typed Rendered Markup, serialized as `data.renderedMarkup` on an `OK` Action Response. Parse only that field in a detached template at one designated sink. Validate the candidate before replacing content. Preserve error and session-loss handling. A string's shape cannot establish trust. Audit producers and sinks, escape server data in context and use text APIs for plain text.
- Shell boot and successful insertion call the same `mount(root)` once per live root. Map the exact key to a root-scoped setup function returning a disposer. Store the disposer by element identity. Make repeat mount and unmount harmless. The shell must call `unmount(root)` synchronously before replacement or removal. Remove handlers and timers, cancel requests and ignore stale results, dispose widgets, and close and clear reveal dialogs. Also clear on dismissal or Escape. Give each interaction and theme upgrade exactly one owner.
- Assert the marker and dispatch hooks with BodyChecker. In ADR-0009 Tier A, verify both routes, positive Action responses, file-list and linked-account requests and populated content. Suppressed initialization must fail the relevant case. Keep repeated replacement and dialog checks in focused lifecycle tests. #2129 uses the same ownership convention on its existing transport.

## Considered options

- **Client-side rendering over a full REST API.** Rewriting views and maintaining a second rendering and testing stack costs more than fixing the server renderer. Both designs require the same controls on secret disclosure.
- **Hand-harden `Template.php`.** Rejected: context-sensitive escaping is a compiler, so this means maintaining a compiler, and it leaves 2,963 logic tags and 290 imports reachable by review alone. Its only advantage — zero new dependencies — is paid for by keeping every measured defect possible.
- **A Plates-style PHP wrapper with explicit `$this->esc()`.** Rejected: opt-in escaping converts 107 silent omissions into 107 deliberate ones and offers no sandbox, while costing the same template rewrite as the chosen engine.
- **Twig.** Twig supports explicit sandbox allowlists and strategy-based escaping. Latte detects the output context automatically and uses PHP-like expressions, reducing manual strategy selection and migration effort.
- **Renderer snippet regions as the fragment mechanism.** Rejected: it moves "which region renders" into markup where no Route-level test, ACL manifest or `BodyChecker` assertion can see it. The Render Contract is asserted per Route today, so fragments stay per Route.
- **Byte-identical HTML as the migration's assertion level.** Rejected: it would silently veto the rewrite. The observable contract is Render Contract roots plus dispatch attributes.
- **Remove the theme setting entirely.** Rejected: it is persisted, per-user, upgrade-surviving state, and cutting a user-visible feature should not ride along with a rendering decision.
- **Require browser tests for every area.** HTTP integration tests exercise template output directly. Reserve browser prerequisites for changes to transport and boot.
- **Big-bang template rewrite.** Rejected in favour of per-area dual runtime behind a shrinking allowlist, consistent with how the hexagonal migration was run.

## Consequences

- Latte combines automatic escaping with compile-time and runtime policy checks. ADR-0008’s PHP deprecation gate does not inspect template sources.
- Legacy template files and their presenters will be rewritten, in stages, over multiple releases. `Template.php`, `TemplateResolver`, `TemplateCollection`, `OutputHandler`, `assignWithScope()` and the DataGrid path resolver are deleted at the end.
- Latte 3.1 compiles templates with `strict_types` and deprecates `$this` in templates, so the 33 `$this->` uses (mostly partial inclusion) become `{include}` with explicit parameters rather than porting literally.
- New ADRs and rules must be written for things the architecture test cannot see: the raw-HTML producer allowlist, the shrinking legacy-view allowlist, and "no renderer types in Domain".
- `CONTEXT.md` gains the three render-target terms and amends Page Readiness and Render Contract; ADR-0001 gains a pointer that its Presentation row no longer applies to template files; ADR-0004 and ADR-0009 are amended for the ratchet division and the removed boot request.
- `CACHE_PATH` becomes a hard runtime requirement for compiled templates, and deploy tooling gains a warm-up step. An installation with an unwritable cache path fails to render instead of degrading, so this is an install-time check, not a runtime fallback.
- Stored `siteTheme` and per-user theme preferences must keep resolving across the migration, which is what forces the theme path to stay the resolution root even with one theme.
- The `data-*` dispatch attributes become test-visible contract. Changes to dispatch attributes or the selected attachment mechanism require corresponding Render Contract tests.

## References

- [Migration decisions and backlog](https://github.com/nuxsmin/sysPass/issues/2089) and [attachment pilot](https://github.com/nuxsmin/sysPass/issues/2116).
- Code: `app/modules/web/Mvc/View/Template.php:208-211,245`, `app/modules/web/Controllers/ControllerBase.php:153-164`, `app/modules/web/Controllers/Account/SearchController.php:51-59`, `app/modules/web/Presenters/Helpers/Account/AccountPasswordHelper.php:77-104,132-150`, `app/modules/web/Html/DataGrid/DataGridBase.php:196-225`, `lib/SP/Domain/Account/Adapters/AccountSearchItem.php:221`, `lib/SP/Core/UI/Theme.php:56-62,68-93`, `lib/SP/Core/Definitions/CoreDefinitions.php:537-562`, `lib/Base.php:59`, `lib/SP/Core/Crypt/SessionMasterKeyStore.php:69-75`, `lib/SP/Core/Crypt/CryptPKI.php:44-45`.
- Client: `public/js/app-actions.js:41-70,395-420,1162-1201`, `public/js/app-triggers.js:108-163,242-394`, `public/js/app-main.js:410-435`, `public/js/app-config.js:32-80`.
- Tests: `tests/SP/Architecture/LayerRules.php:388-417`, `tests/SP/IntegrationTestCase.php:365-384`, `tests/SP/Modules/Web/Controllers/Account/AccountTest.php:1287-1300`.
- Related decisions: ADR-0001, ADR-0002, ADR-0004, ADR-0006, ADR-0007, ADR-0008, ADR-0009.
