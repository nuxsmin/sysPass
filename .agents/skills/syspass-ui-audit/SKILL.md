---
name: syspass-ui-audit
description: Execute one approved sysPass application UI/UX audit work package or slice from the consolidated matrix and backlog. Use for reproduction, contract investigation, approved visual fixes, targeted regression verification and evidence handoff; not for unrelated UI redesign or general UI action coverage.
---

<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# sysPass UI audit execution

Work on **one package and one slice** per session. The maintainer approved the consolidation structure, not every proposed change. Do not treat screenshot evidence as runtime proof.

## Choose work for the current pass

Read the backlog's `current_pass` before selecting a slice. Use its named next slice while eligible and while it has current-pass work. When that work is complete or blocked, use the helper's `list` command to find the next eligible slice with work in scope, including later slices in the same package. A maintainer can explicitly select follow-up work.

- Prioritize completion and recovery in core workflows, accurate security and policy guidance, and consistent behavior of shared navigation, forms, dialogs, tabs and feedback. Start with one representative binding per shared pattern and expand checks when other bindings differ or show a regression.
- Reuse recorded evidence for matching revisions, fixtures and assertions. Use page smoke checks for rendering, browser workflow tests for wiring, and HTTP or backend checks for authorization, rejection and independent readback. Use targeted browser checks for observable behavior in the supported themes.
- Defer broad keyboard, contrast, zoom, forced-colors, reduced-motion and long-locale sweeps, along with minor spacing, alignment and decorative polish. Keep reachability, focus and readability checks when they affect completion, recovery, or safe interpretation of a priority workflow. Preserve deferred criteria as open, record their follow-up, and keep the slice partial when required checks remain.

## Start

1. Read checkout `AGENTS.md`, applicable nested instructions, `CONTEXT.md`, relevant ADRs and repository execution/permission rules. Record HEAD and dirty state; preserve unrelated changes. Read `docs/agents/web-ui.md` and `docs/agents/testing.md` as applicable. Security-sensitive work also requires `SECURITY.md` and current security guidance. Repository contracts take precedence over historical observations; escalate conflicts with approved design targets rather than silently overriding them.
2. Locate the canonical JSON pair (suggested `docs/qa/ui-ux-audit/`; use actual maintainer-selected paths). Never read or paste either complete JSON into model context. Use the read-only helper below, invoked through repository-approved commands if required. If Python 3 is unavailable or not permitted, use an equivalent bounded JSON query; do not install dependencies without permission.
3. Run `python3 <skill>/scripts/audit_context.py --data <directory> next` for the first eligible unfinished candidate and apply the current-pass rules above, or use the explicitly requested ID. A candidate is not permission to implement. Check dependency completion and approval yourself. For a selected package, run `... package WP-SYS-01 --slice WP-SYS-01-01` (replace IDs). This returns compact scope, reconciliations, finding excerpts and screenshot reference index, not complete screenshot records. Use `... evidence WP-SYS-01 --screens S003-L S003-D` for exact requirements and notes. Add `--findings G01` to retrieve one complete original finding including nested comparisons; add `--prior` to review prior execution evidence before repeating work. For a large slice, add `--findings G02` as appropriate, and use only relevant screenshot IDs. Load `references/execution-contract.md` for status rules and reporting; load only relevant sections of the companion project reference snapshots if repository guidance is insufficient.

## Original screenshot evidence and historical provenance

Original screenshots are available under `docs/qa/ui-ux-audit/evidence/screenshots/`. Resolve screenshot paths using the canonical matrix `path` field. Preserve original filenames, directory structure and recorded hashes.

Inspect only screenshots referenced by the selected package or slice when visual evidence is necessary. Do not load the complete screenshot inventory.

Distinguish historical capture provenance from current implementation verification:

- Recover original revision, fixture, response and timing metadata where available.
- Never invent missing historical metadata.
- If historical provenance cannot be recovered, record the limitation and attempt controlled reproduction against the current repository revision using equivalent synthetic fixtures.
- Capture current HTTP status, response, DOM, timing and applicable visual evidence.
- Missing historical metadata alone must not block current implementation verification or unrelated work packages.
- If equivalent failure conditions cannot be reproduced, retain the affected historical reproduction requirement as unresolved.
- Do not claim that a historical defect has been fixed solely because the current implementation passes a different scenario.
- Keep unexecuted acceptance criteria open. Record exact blockers and continue with other eligible slices when dependencies permit.

Store sanitized reproduction artifacts under `docs/qa/ui-ux-audit/evidence/reproductions/<work-package-id>/<slice-id>/`.

Keep the original audit matrix immutable.

## Execute

4. Establish evidence roles: actual affected observation, positive comparison, historical candidate, unknown cause or contract. Trace the real route, template, CSS/JS binding, server policy and exact existing test assertions. Compare current revision with unknown screenshot revision; reproduce with synthetic fixtures and settled states. Do not change comparison-only surfaces without independent evidence. For initial viewport clipping check scroll end; for redactions do not infer hidden geometry. For G01 start with reproduction only.
5. Choose the smallest authorized outcome: investigation, verification of established requirement, approved implementation, or evidence-backed no change. Stop for unresolved contract, proposed change awaiting approval, security policy change, dependency or fixture blocker. Do not bypass approvals. Keep the parent package open when other slices remain.
6. For approved implementation reuse the shipped component/pattern; no broad restyle, new dependency or contract change. Follow repo red-green guidance for bugs/behavior changes. Test actual authorized outcome, rejection, independent persisted readback and safe failure state where applicable. Authorization belongs in HTTP/backend tests; ADR-0012 browser wiring checks are not visual/usability tests. Respect sensitive-flow exclusions and obtain separate approval when needed. Test visual/accessibility separately (both themes, keyboard/focus, computed contrast, responsive/zoom, long translations, forced colors/reduced motion, async reinsertion as applicable). Preserve synthetic-only evidence, no secrets. Do not run mutation tests on production.
7. **Code review gate.** If the session modifies production code, tests, configuration or shared components, invoke the existing `$code-review` skill after initial targeted verification and before final acceptance. Review only the changes attributable to the selected package/slice, including affected callers, shared-component regressions and test adequacy.
   - Provide the reviewer with the selected acceptance criteria, approved scope, relevant preservation requirements, changed files and initial test results. Do not load the complete audit matrix or backlog.
   - Follow the existing code-review skill's methodology and severity classifications.
   - Resolve blocking and actionable correctness, security, accessibility, architecture and regression findings within the approved scope.
   - Record unrelated findings separately without expanding implementation scope.
   - Rerun affected verification checks after review-driven changes and repeat the review where changes are material.
   - Do not close the slice while blocking review findings remain unresolved or the required review has not been performed.
   - If the session is investigation-only and produces no implementation changes, record code review as not applicable with rationale. If the required skill is unavailable, record the review as blocked rather than claiming completion.
8. Update only the selected backlog package/slice and append evidence; never alter original matrix evidence or unrelated packages. See execution contract. If a parent remains partial, record next slice and blockers. Run `... validate` after edits; this is structural validation, not application verification. Report actual results, changes, approvals and risks. Do not commit/push without repository authorization and gates.
