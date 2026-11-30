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
The account Files checks can be selected with `SP_UI_TIER=WRITE`,
`SP_UI_MANUAL_CHECKS=1`, and `SP_UI_SPECS=accountFilesPanel.manual.spec.ts`.
Set `SP_UI_STABILIZATION_SCREENSHOTS=1` to capture synthetic views under
`/tmp/syspass-stabilization/`. Browser zoom can be skipped by headless Chromium;
the CSS scaling check is not a substitute for testing real browser zoom.
