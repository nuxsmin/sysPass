# Software quality and UI action coverage

Status: Repository requirements plus proposed coverage-matrix convention derived from Nov 30 UI Action Test Coverage conversation.

Read [testing workflow](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/testing.md) and [documentation index](https://github.com/nuxsmin/sysPass/blob/main/docs/README.md) for current test commands, environment, smoke/workflow suites and CI gates. Use red-green cycles for behavioral changes; verify real defect reproduction rather than setup failure. Run relevant architecture, wiring, persistence and regression checks. Capture actual commands, exit results, revision, runtime and blockers. Do not fabricate coverage or extrapolate from unit coverage.

## Action coverage
Use [UI interaction inventory](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/ui-interaction-inventory.md) as the starting inventory for JavaScript-bound actions, not the complete UI coverage oracle. It explicitly excludes visual/usability checks, denied-access coverage and page-load contracts. Reconcile with application intents, source routes, templates, JS, permissions, native forms and navigation, and test discovery. PHP integration tests alone cannot establish browser event dispatch or rendering/focus behavior.

Proposed matrix fields (human-readable Markdown plus machine-readable JSON or YAML): stable action ID, screen, actor/permission, trigger, handler, route/method, expected success and failure, state readback, applicable security cases, layer-specific test references, actual execution evidence, coverage status, gap and priority. Distinguish mapped test from executed test. Suggested statuses: verified, mapped-not-run, partial, missing, not-applicable (with rationale), blocked.

## Evidence by layer
- Unit/domain: policy and edge cases.
- Integration/HTTP: real persistence, permission denial, request/response semantics and state transitions.
- Browser workflow: actual trigger, dispatch, user feedback and independent readback for mutations.
- Browser smoke: page/render contracts and required view loads.
- Manual/automated accessibility and visual checks: keyboard, focus, layout, contrast and localization.

Historical gitignored UI run directories are not reproducible evidence in a clean checkout. Re-run or recover sanitized retained artifacts. Never mark a scenario verified without evidence. Use the current pre-push gate for every required PHP matrix entry on the intended revision; hold push if blocked.

Visual audit work packages reference stable finding and screenshot IDs, and retain every finding-specific and screenshot-specific verification requirement. Use existing UI interaction coverage only for exact wiring assertions supported by actual execution. ADR-0012 excludes layout/usability from the wiring suite and assigns authorization to HTTP/backend tests; honor sensitive-flow exclusions and obtain separate approval when applicable. Track visual/accessibility evidence separately. A verified visual inventory is not verified application behavior.
