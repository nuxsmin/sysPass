<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Manual browser checks

These opt-in usability and accessibility checks are separate from the UI smoke
and workflow suites. They use the smoke runner only to provision its disposable
synthetic instance. They are not CI qualification evidence. Follow the runner's
prerequisites and approval rules in `docs/agents/ui-smoke-suite.md`.

To run the management checks from the repository root:

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=managementStabilization.manual.spec.ts ./scripts/ui-smoke.sh
```

Set `SP_UI_CHROMIUM_EXECUTABLE` when using the documented local Chromium fallback.

Use `SP_UI_TIER=B`, `SP_UI_MANUAL_CHECKS=1` and
`SP_UI_SPECS=auditClearFocus.manual.spec.ts` to check Event Log and Tracks
in both themes at 1440 and 390 CSS pixels. The check dismisses Clear with
pointer Cancel and keyboard Escape, verifies focus and filter retention,
and fails if either Clear request is sent.

Use `SP_UI_TIER=B`, `SP_UI_MANUAL_CHECKS=1`, `SP_UI_LOCAL_TRACE=0` and
`SP_UI_SPECS=wp-ui-04-view-link-lifetime.manual.spec.ts` to check the
managed Public Links grid and View Link. The probe creates a synthetic
link, switches to German and checks both themes at 1440 and 320 CSS
pixels. It blocks public visits and fails if any are attempted.

Use `SP_UI_TIER=B`, `SP_UI_MANUAL_CHECKS=1`, `SP_UI_LOCAL_TRACE=0` and
`SP_UI_SPECS=userMetadata.manual.spec.ts` to check the restricted fixture's
read-only fields and Details in View User. Before and after switching tabs,
the check copies Name and Login, verifies that empty Email and Notes leave
the clipboard unchanged, and checks that typing cannot replace the values.
It uses the disposable Chromium clipboard and clears it afterward. It runs
in both themes at 1440 and 320 CSS pixels without submitting the form.

Use `SP_UI_TIER=WRITE`, `SP_UI_MANUAL_CHECKS=1` and
`SP_UI_SPECS=toastPlacement.manual.spec.ts` for toast placement and pointer
dismissal. The probe checks both themes, a persistent warning and a rejected
Group Edit followed by a successful retry with independent readback.

Run the selector layout check with `SP_UI_TIER=B`, `SP_UI_MANUAL_CHECKS=1`,
and `SP_UI_SPECS=selectorNarrow.manual.spec.ts`. It checks Create and Edit
Authorization and New Public Link at 320 and 390 CSS pixels in both themes
in English and French. The French New Public Link check adds synthetic choices
to the rendered Account widget, selects the last choice and measures the
open list against Notify. The measured forms remain unsubmitted.

To check account history restore from the management grid, select
`SP_UI_TIER=WRITE`, `SP_UI_MANUAL_CHECKS=1`, and
`SP_UI_SPECS=wp-ui-08-manager-restore.manual.spec.ts`. The probe verifies
that Cancel sends no restore request and that confirming persists the selected
revision. It independently reads the account after each outcome.

The account Files checks can be selected with `SP_UI_TIER=WRITE`,
`SP_UI_MANUAL_CHECKS=1`, and `SP_UI_SPECS=accountFilesPanel.manual.spec.ts`.
Set `SP_UI_STABILIZATION_SCREENSHOTS=1` to capture synthetic views under
`/tmp/syspass-stabilization/`. Browser zoom can be skipped by headless Chromium;
the CSS scaling check is not a substitute for testing real browser zoom.

Run the Permission Preset save and refresh checks with both theme palettes:

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=itemPresetRefresh.manual.spec.ts ./scripts/ui-smoke.sh
```

The fixture exercises hidden Priority validation, grant retention, duplicate
submission, rejection and retry, filtered pagination, focus across delayed
grid updates, and in-app Back.

Run the Presets and Tracks pager checks against the isolated fixture:

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=adminGridPagination.manual.spec.ts ./scripts/ui-smoke.sh
```

The probe checks empty, filtered, populated and rejected grid reads in both
palettes. It also exercises next and first page navigation in Presets.

Run the Information tab checks on a fresh synthetic instance with the
following selection.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=configurationInformation.manual.spec.ts ./scripts/ui-smoke.sh
```

The checks cover authenticated tab switching, keyboard access to disclosures,
the Chromium accessibility tree, log download, Back, and navigation after
successful and failed downloads. The fault cases use only the run-owned log
and the fixture's absent configuration backup.
Set `SP_UI_INFORMATION_BACKUP=1` to replace the missing-file and failure
scenario with a successful download of a minimal synthetic JSON backup.
For local captures, set `SP_UI_INFORMATION_SCREENSHOTS` to a directory for
the PNG files and enable the synthetic backup. This captures the authenticated
shell and applies the reference dark palette for a separate preview.

Run the Import Accounts regression on a fresh synthetic instance:

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=WRITE SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=importLive.manual.spec.ts ./scripts/ui-smoke.sh
```

The check verifies the signed-in administrator's default user and group, then
exercises keyboard assignment selection, live CSV and KeePass XML
imports, partial and malformed files, result feedback and focus, account
search, and upload temporary-file cleanup. With this single-spec selection,
the runner also reads the disposable database to verify persisted owner and
group IDs, account metadata, and the absence of rejected or rolled-back rows.
A readback failure returns a nonzero runner status and retains the browser report.
Set `SP_UI_IMPORT_SCREENSHOTS` to a local directory to capture the synthetic
import states.

Run the Mail contrast, keyboard and scroll-end checks in light and dark.
Set `SP_UI_CHROMIUM_EXECUTABLE` to a full Chromium build if the installed
Playwright browser cannot open the native zoom settings.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=mailAccessibility.manual.spec.ts ./scripts/ui-smoke.sh
```

The check also covers forced colors, reduced motion and native 200% and 400%
zoom in the French locale.

Run the Client Global guidance check in light and dark at desktop and narrow
widths.

```sh
TESTS_UI_ENABLED=true SP_UI_TIER=B SP_UI_MANUAL_CHECKS=1 \
  SP_UI_SPECS=clientVisibility.manual.spec.ts ./scripts/ui-smoke.sh
```

The check opens both Client dialogs, verifies the switch name and adjacent
description, toggles with Space and dismisses with Escape. It also checks
draft retention and reopens the original client after a real duplicate-name
rejection.
