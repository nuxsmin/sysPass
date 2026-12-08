<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# UI smoke harness

See `docs/agents/ui-smoke-suite.md` for prerequisites and the execution model.
See `docs/agents/ui-workflow-tests.md` for the WIRING/WRITE CI observation,
qualification criteria, check names and durable run table.

```sh
cd tests/ui
npm ci
PLAYWRIGHT_BROWSERS_PATH="$PWD/.browsers" ./node_modules/.bin/playwright install chromium
npm run typecheck
npm run test:unit
npm run test:preflight
cd ../..
```

Run the shared `./scripts/ui-smoke.sh` examples below from the repository root.
AI sessions must follow `.ai-cli/README.md`; provisioning requires approval.
Historical verification paragraphs below record their stated dates, not the
current checkout's dependency availability or browser results.

`npm run test:unit` runs the detector, redaction, reporter, retention and canary
tests. `scripts/ui-smoke.sh` runs the same suite before Playwright, so a
harness regression fails the smoke run before it creates any container.

The real suite is started only through `scripts/ui-smoke.sh`, which creates the isolated instance and supplies the run-owned origin.

## Coverage

Tier A currently covers:

| Surface | Source |
| --- | --- |
| Anonymous login page | `specs/login.spec.ts` |
| Authenticated shell and account list | `specs/shell.spec.ts` |
| Account view, create and edit, opened in-shell and by direct URL | `specs/shell.spec.ts`, contracts in `src/contracts.ts` |
| Session SID rotation and reuse | `specs/shell.spec.ts` |

The authoritative JS-to-backend wiring inventory is [docs/agents/ui-interaction-inventory.md](../../docs/agents/ui-interaction-inventory.md).

Detailed readiness contracts, isolation rules and artifact handling are in `docs/agents/ui-smoke-suite.md`.

## Text-field focus component checks

Run the focus regression against the built Material Blue stylesheet and MDL
runtime using the pinned Chromium. The fixtures use synthetic markup and run
without a sysPass instance or database.

```sh
PLAYWRIGHT_BROWSERS_PATH="$PWD/tests/ui/.browsers" \
  node tests/ui/src/text-field-focus.browser.mjs
```

Set `SP_UI_FOCUS_CAPTURE_DIR` to capture the four component fixtures. Use the
isolated UI smoke runner for application navigation and server-rendered forms.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_SPECS=text-field-focus.spec.ts ./scripts/ui-smoke.sh
```

## Contextual help regression

Run the reporting selection on the disposable synthetic instance.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B \
  SP_UI_SPECS=config-help.spec.ts,config-alignment.spec.ts,dialogsAndPreferences.spec.ts \
  ./scripts/ui-smoke.sh
TESTS_UI_ENABLED=true SP_UI_TIER=WRITE SP_UI_SPECS=accountVisual.write.spec.ts \
  ./scripts/ui-smoke.sh
```

The Configuration spec checks trigger and surrounding geometry, unobscured keyboard focus,
the Chromium accessibility tree, light/dark contrast, narrow viewports, CSS
zoom, long content, a native modal, scrolling, asynchronous anchor movement,
repeated fragment replacement and absence of form submission. The
Preferences and dialogs spec covers search, touch, Preferences, the preset
dialog, account grid and visible client-access guidance. The account visual
workflow exercises authored custom-field help. Its explicit selection above
keeps visual assertions out of the default WRITE wiring suite.
Set `SP_UI_REFINEMENT_CAPTURE_DIR` to a local directory to capture synthetic
visual evidence subject to the [capture policy](../../docs/agents/ui-smoke-suite.md#evidence-redaction-and-capture-policy).

## Administrator navigation wiring (reporting only)

`SP_UI_TIER=WIRING` selects only `specs/adminNavigation.wiring.spec.ts`. It is a
separate reporting-only selection, never part of Tier A or Tier B, and it sets
no `completeTierA`, `completeTierB` or `completeTierInstall` flag.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=WIRING ./scripts/ui-smoke.sh
```

The runner provisions the same isolated, runner-owned seeded instance used by
the seeded tiers and retains evidence under `summaries/tier-wiring/`.

Coverage is limited to the ACL-gated administrator menu entries declared by
`LayoutHelper::getMenu` and dispatched by the `.btn-menu` handler in
`public/js/app-triggers.js` through `getContent` in `public/js/app-actions.js`:

| Menu control | Route |
| --- | --- |
| `#btn-5002` | `accessManager/index` |
| `#btn-5001` | `itemManager/index` |
| `#btn-5003` | `securityManager/index` |
| `#btn-config` | `configManager/index` |

Each case clicks the actual shell menu control, requires exactly one GET Action
request for the expected route, a successful HTTP response, and route-specific
stable markup rendered inside `#content`. The selection makes no layout,
visibility-only, active-state, viewport or translated-text assertions.

Excluded: Search and New Account are not ACL-gated administrator menu entries
and remain outside this selection. Restricted-profile navigation and denied
access are not asserted here; server-side authorization remains covered by
backend/HTTP tests and is an explicit later gap for browser navigation.

Verification on 2026-11-12: the targeted harness unit tests for this selection
passed; the full `npm --prefix tests/ui run test:unit` run reported 296 passes
and 5 failures because this worktree has no `tests/ui/node_modules` or
`tests/ui/.browsers`, so the Playwright CLI, pinned Chromium and the
version/screenshot canaries are unavailable. `npm --prefix tests/ui run
typecheck` was not run because `tsc` is not installed. The live browser wiring
run was not executed: it requires an approved isolated provisioning run
(`scripts/ui-smoke.sh`), which this task must not start.

## Account write wiring (reporting only)

`SP_UI_TIER=WRITE` selects the account and Item Manager write specs listed in
[the WRITE manifest](src/tiers.mjs). It is a separate reporting-only selection,
never part of Tier A or Tier B, and it sets no `completeTierA`, `completeTierB`
or `completeTierInstall` flag.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=WRITE ./scripts/ui-smoke.sh
```

The runner provisions the same isolated, runner-owned seeded instance used by
the seeded tiers and retains evidence under `summaries/tier-write/`.

The New Authorization spec checks that an intercepted opening error shows the
error toast and keeps the dialog closed. Retrying calls the live create GET and
opens the form. It submits the rendered Save button for a synthetic user and
checks the success toast, one-time API token dialog and active-tab
refresh. Separate authorized search and view requests verify the saved
recipient and action and confirm that the view masks the token. A live duplicate
submission shows the server's error, keeps the draft open, and leaves the
original authorization unchanged in separate reads. The rendered Edit
Authorization control opens the prefilled form for the same row. After the
fixture is deleted, the stale row's Edit control shows the live missing-token
error and keeps the dialog closed and the grid in place. Failure screenshots
mask the token dialog. Set
`SP_UI_SPECS=authTokenCreate.write.spec.ts` to run this spec alone.

The Category spec checks the rendered New Category and Edit Category Save
actions, their success toasts, and the active-tab refresh. Separate authorized
category searches verify the stored name and description. Both forms exercise
a real duplicate-name rejection with HTTP 400, an error toast, and an open
dialog. Independent searches verify the stored rows after rejection.
The spec verifies the dialog-opening GET for New Category and for the selected
Edit Category row. A synthetic error response leaves the Categories grid
visible and shows the error toast without opening either dialog.
Set `SP_UI_SPECS=categoryEdit.write.spec.ts` to run this spec alone.

The Client spec covers the rendered New Client and Edit Client Save actions
with synthetic data. Both check the success toast and active-tab refresh.
Creation is verified by an independent search for the new row. Separate
authorized edit requests read back the saved name, description and Global
flag. Duplicate-name rejections keep the form open and preserve the original
values. The rendered Edit Client row also opens the populated editor through
`GET client/edit/{id}`. Clicking that control after deleting its synthetic
Client exercises a real missing-Client response, shows the error toast and
leaves the editor closed. An independent search confirms the Client is absent.
Set `SP_UI_SPECS=clientEdit.write.spec.ts` to run this spec alone.

The Tag spec checks that the rendered New Tag control sends an Ajax
`GET tag/create` and opens the empty form bound to `tag/saveCreate`. A
synthetic error response to the same click shows the error toast and keeps
the Tags grid visible without a popup, save, or manager refresh.
The rendered Edit Tag control sends an Ajax `GET tag/edit/{id}` and opens
the populated editor. Clicking a stale row after deleting its synthetic tag
shows the server's error toast and leaves the editor closed. An independent
search confirms the tag is absent. Save shows success, refreshes the active
tab and persists the rename in an independent edit read. A duplicate-name
rejection returns HTTP 200 with an error envelope, keeps the form open, and preserves both
tags in separate authorized reads. Set `SP_UI_SPECS=tagEdit.write.spec.ts` to
run this spec alone.

The User edit spec exercises the rendered Save button as the fixture
administrator. The success case creates a disposable synthetic user, then
checks the success toast, editor closing, active-tab refresh, and saved name
and notes in an independent user view. The rejection case submits a
whitespace-only name, checks the error toast and retained form values, and
compares independent user views before and after the rejection.
Set `SP_UI_SPECS=userEdit.write.spec.ts` to run this spec alone.

The New User spec submits the rendered Save button in two cases. The success
case verifies the toast, editor closing, and active-tab refresh, then checks
the new user's details through independent search and view requests. The
duplicate-login case verifies the returned error, retained form values, and
unchanged results from independent user searches.
Set `SP_UI_SPECS=userCreate.write.spec.ts` to run this spec alone.

The New Group success step clicks the rendered Save button, checks the
success toast and active-tab refresh, and reads back the new group and
its selected member through separate requests. The rejection step adds a
duplicate member field before clicking the rendered Save button. It verifies
the server error and uses independent group search and edit requests to
confirm that the group list and the synthetic control group's membership
are unchanged. The Edit Group step uses that same group. It submits a name
already assigned to another group and checks the live error, retained form
values, and preserved stored state. It then saves a unique name, checks the
active-tab refresh, and reads the new description and membership through
fresh authorized requests. The test then deletes the synthetic group and
clicks Edit on its stale row. It checks the live error toast, verifies that
the editor stays closed, and uses a fresh authorized search to confirm the
group remains absent and the remaining group list is unchanged.
Set `SP_UI_SPECS=userGroupCreate.write.spec.ts` to
run this spec alone.

The Profile spec creates a disposable profile through the rendered New
Profile form, then edits that profile through its row control. Each Save
first submits a duplicate name and checks the live error, retained draft,
and preserved stored settings. The corrected saves refresh the active tab,
and fresh authorized reads confirm the profile name and permissions.
Set `SP_UI_SPECS=userProfileEdit.write.spec.ts` to run this spec alone.

The Account Manager bulk-edit spec selects two synthetic accounts and checks
that opening the form sends both IDs and renders the returned form. On submit,
it checks the success toast and active-tab refresh, then independently reads
each account to verify the new client.
The validation case submits a stale client selection, checks that the toast
shows the server's message and the form stays open on the same tab, and reads
both accounts again to confirm their clients are unchanged.
Use `SP_UI_SPECS=accountManagerBulkEdit.write.spec.ts` with the WRITE command
above to run this spec by itself.

The Account History Manager restore spec creates and deletes a synthetic
account, restores it from the rendered history row, and checks the success
toast and active-tab refresh. A separate account view request verifies the
restored ID and metadata. The stale-snapshot case deletes the snapshot after
the history row renders. It checks the server message and unchanged tab,
then verifies through separate searches that the account and snapshot remain
absent. Use
`SP_UI_SPECS=accountHistoryManagerRestore.write.spec.ts` to run it by itself.

The Account History Manager search spec uses two synthetic snapshots to verify
live search and pager requests and rendered results. It also checks the grid
feedback for a synthetic JSON error from each control. Use
`SP_UI_SPECS=accountHistoryManagerSearch.write.spec.ts` for this selection.

The Account Manager search spec uses two synthetic accounts to verify the
live search form and pager requests and the exact row rendered on each page.
It also verifies the grid feedback for a synthetic JSON error from each
control. Use `SP_UI_SPECS=accountManagerSearch.write.spec.ts` to run it by itself.

The Account Favorites spec marks and unmarks one synthetic account using
its rendered search-result star. It checks each POST, success toast and
star update, then reads the state through a separate authenticated account
search. Use `SP_UI_SPECS=accountFavorite.write.spec.ts` with the reporting-only
WRITE selection to run it by itself.
Before each successful write, the spec supplies a synthetic JSON error for the
same button and checks the error toast and retained favorite state.

The New Account controls case in `accountVisual.write.spec.ts` checks that the
inline Category button dispatches `GET category/create`, opens the returned
form, and makes the saved category available in the account form's select.
The inline duplicate-name case submits a real rejection and checks the error
toast, open dialog, and preserved account draft and category selection.
The inline open rejection case supplies the GET action's JSON error envelope
and checks the error toast and retained account draft without opening a dialog.

The create spec also checks that submitting without a name shows field
validation before any save request, and that a whitespace-only name produces a
server validation error while leaving the create form open. After each attempt,
an independent Account Manager search verifies that the unique account is
absent. Use `SP_UI_SPECS=accountCreate.write.spec.ts` to run this spec by itself.

The spec covers saving a copy from a seeded synthetic Account. It checks the
rendered Copy and Save controls, one `account/saveCopy` POST, the server's
success toast and the edit form for the new Account. A separate Account Details
request verifies the new ID and the persisted name, login, client and category.
The copy validation case submits a whitespace-only name to the real server,
checks the error toast and retained copy form, and verifies through Account
Manager search that the attempted login is absent.

The create success case creates exactly one synthetic Account. It fills a unique
name/login derived from the run timestamp, selects the fixture client and
category, types a synthetic password and repeat, and submits through the real
`.form-action` pipeline rather than calling the Action URL directly. It
asserts:

- exactly one form-urlencoded POST Action for `account/saveCreate`, containing
  the entered name/login/client/category and `isAjax=1`, with both password
  fields present but not equal to the typed plaintext;
- the `ActionResponse::ok` envelope from
  `SaveCreateController::saveCreateAction()`: `status: "OK"`, an integer
  `data.itemId > 0`, and a non-empty `data.nextAction` equal to the account edit
  route rendered by the application. Translated text and `description` are not
  asserted;
- persistence through an independent authorized GET to
  `account/view/<itemId>` in the same authenticated session, checking the
  unique name and login. The toast is never treated as persistence proof.

The dispatch, envelope and persistence checks live in
`src/account-create-contract.mjs`; `src/account-create-contract.test.mjs`
injects omitted dispatch, false-success and missing-persistence faults through
`npm run test:unit`.

The run instance must be disposable. Fixture reset removes only the stable
fixture rows and does not delete arbitrary Accounts created by this or earlier
runs, so never point the runner at a developer or production database.

Coverage limits: this selection verifies the authorized Account-create
JS-to-backend wiring only. A restricted-user/denied write is not asserted in the
browser; server-side authorization and denied writes remain covered by
HTTP/DB-backed tests. Layout, visibility, active state, viewport, styling and
translated-text checks are out of scope.

### Account delete

`specs/accountDelete.write.spec.ts` creates its own uniquely named disposable
Account through the same create form, then deletes it through the search-row
control and the JavaScript confirmation dialog. It does not delete fixture rows
or Accounts created by earlier runs, so the run instance must be disposable.

The spec asserts:

- `#search-rows` exposes exactly one row action with
  `data-onclick="account/delete"`, `data-action-route="account/saveDelete"` and
  the created `data-item-id`;
- clicking the row action opens `#orrsDiag`, and `#orrsDiag #alert-text` is
  visible; the positive confirm button is `#orrsDiag #positive` and is matched
  by id, not translated text;
- the positive button sends exactly one form-urlencoded
  `POST /index.php` whose body route is `account/saveDelete/<id>` and whose `sk`
  is non-empty; no `account/delete/<id>` request is sent;
- the response is HTTP 200 with the JSON envelope `status: "OK"` and
  `data: null`; the create-response fields `itemId` and `nextAction` are not
  expected;
- the D7 `account/search` refresh runs after the delete regardless of the
  envelope; and
- an independent authenticated `GET /index.php?r=account/search&search=<name>`
  returns `status: "OK"` and its `data.html` contains neither the unique name
  nor `data-item-id="<id>"`.

The dispatch, envelope and absence checks live in
`src/account-delete-contract.mjs`; `src/account-delete-contract.test.mjs`
injects omitted dispatch, legacy and URL-only routing, false-success and
still-present rows through `npm run test:unit`. The delete route is asserted
from the POST form body; `ActionTracker` and `parseActionRoute` cannot observe
that route because it is not in the request URL.

Denied deletes are not asserted in the browser. The existing HTTP integration
coverage in
`tests/SP/Modules/Web/Controllers/Account/AccountTest.php`
(`unauthenticatedAccountMutationsAreRejected`,
`accountMutationWithoutActionIsRejected` and
`accountMutationWithoutVisibilityIsRejected`) remains the authorization
evidence.

Status: reporting-only, live browser run pending. The delete interaction is not
marked Covered in the inventory until a live run has executed.

### Account modification requests

`specs/accountRequest.write.spec.ts` submits the rendered request form as a
restricted synthetic user. It checks the live HTTP 400 response for whitespace,
the visible error, the retained form, and unchanged notification IDs in the
account owner's separate session. A valid submission checks the success
response, toast, and return to the account list. A fresh owner notification
search identifies the new notification ID, and a separate detail request
verifies the unique request description and account name.

The reporting-only run passed all three cases after fixing nested event
dispatch. The account owner's search and detail requests confirmed persistence.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=WRITE SP_UI_SPECS=accountRequest.write.spec.ts ./scripts/ui-smoke.sh
```

### Event Log clear

`specs/eventlogClear.write.spec.ts` confirms the rendered Event Log clear
action on the disposable WRITE instance. It checks the authenticated POST,
success toast, and audit grid refresh. Separate authorized Event Log searches
before and after the clear verify removal of synthetic events.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=WRITE SP_UI_SPECS=eventlogClear.write.spec.ts ./scripts/ui-smoke.sh
```

### Item Manager file deletion

`specs/accountFileDelete.write.spec.ts` uses the Files grid's rendered row and
selection controls. Each case uploads disposable files through the authorized
setup route. Cancel closes the dialog and sends no delete request. Confirm sends
the current CSRF header and the row ID or selected IDs. Success refreshes the
active Files tab and removes only the submitted attachments. For row rejection,
the fixture removes the disposable file after rendering, and the original row
submits its stale ID to the server. For selection rejection, the test forwards a
stale ID alongside the real selection. Both cases verify the server's error
response and the refreshed grid. Independent account-file list requests check
file IDs after every outcome and verify cleanup of files created by the attempt.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=WRITE SP_UI_SPECS=accountFileDelete.write.spec.ts ./scripts/ui-smoke.sh
```

## Inventory discovery (manual, working-tree only)

`SP_UI_TIER=DISCOVERY` selects only `specs/discovery.spec.ts`. It is a manual
inventory browsing mechanism, not a qualification run, not CI evidence, and it
sets no `completeTierA`, `completeTierB`, `completeTierInstall`,
`completeTierWiring` or `completeTierWrite` flag. It cannot run the installer.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=DISCOVERY ./scripts/ui-smoke.sh
```

The run provisions the same isolated, runner-owned seeded instance, logs in as
the synthetic administrator and the synthetic restricted user, and browses the
fixed page set in `src/discovery.mjs`. It records only page route/status and
structural control metadata: `data-onclick`, `data-onsubmit`,
`data-action-route`, `data-route`, `data-view`, `data-onchange`, element
`id`/`name` and form name. It does not record passwords, form values,
credentials, cookies, response bodies or account field values.

Output is retained under `summaries/inventory-discovery/<run-id>/` as
`inventory.json` plus `run-metadata.json`. `summaries/` is gitignored, so this is
working-tree evidence only and is never committed. Because it is not CI
evidence, the discovery selection skips the standard `run-summary.json` /
`junit.xml` / `upload-manifest.json` retention set; the runner still owns and
removes the isolated containers.
