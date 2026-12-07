---
name: ui-action-coverage
description: Audit, implement, verify, and document one bounded sysPass UI action coverage backlog batch. Use when processing UI action coverage requirements, auditing existing evidence, or closing coverage gaps.
---

# UI action coverage

Complete one small, verifiable batch, persist evidence, and stop.

## Sources of truth

Follow applicable `AGENTS.md`, `docs/adr/0012-ui-interaction-coverage.md`, and `docs/agents/testing.md`. Use `docs/qa/ui-action-coverage/backlog.json` for discovery and `docs/qa/ui-action-coverage/matrix.json` for evidence. Repository policies and schemas govern evidence and closure; do not invent contracts or fields.

## Context discipline

- Inspect JSON structure if unfamiliar, then use targeted structural queries (e.g. Python or jq) to retrieve only candidate IDs, priorities, gaps, and scoped evidence. Never dump complete matrices, backlogs, or generated reports into context.
- Search before reading; inspect relevant routes, functions, rendered bindings, fixtures, and assertions with bounded excerpts. Reuse evidence already inspected unless changes require rechecking.
- Capture verbose test output in a temporary log outside the worktree, preserving exit status. Read summaries first and expand only relevant failures. Avoid full browser snapshots, traces, and generated diffs unless necessary to establish evidence or diagnose a failure.
- Keep progress updates concise. Store durable findings in the matrix rather than repeating them in chat. Context limits must not weaken verification or security requirements.

## Adaptive subagent orchestration

Act as the parent orchestrator. Use subagents when delegation materially reduces context consumption, improves independent verification, or enables parallel exploration.

### Delegation policy

- Keep trivial batches in the parent session.
- For non-trivial batches, delegate independent backend and browser evidence audits to at most two concurrent subagents.
- Assign explicit requirement IDs, evidence boundaries, relevant references, and expected outputs.
- Do not delegate unrestricted repository exploration.
- Do not allow recursive subagent spawning.
- Close completed subagents after collecting their findings.

### Execution phases

1. Select and scope one batch in the parent session.
2. Run independent read-only evidence audits where useful.
3. Wait for the audit results and consolidate confirmed gaps.
4. Implement only those gaps, using the parent or one implementation worker.
5. For complex or security-sensitive changes, delegate an independent review of the implementation and evidence.
6. Resolve findings and verify the final batch.
7. Update matrix.json and regenerate reports in the parent session.

### Context management

Subagents must use targeted source inspection, structural JSON queries, and bounded command output.

Return only:

- Requirement IDs.
- Relevant file and symbol references.
- Exact assertion evidence.
- Confirmed gaps.
- Recommended minimal changes.
- Actual commands and execution outcomes, if applicable.
- Blockers and uncertainties.

Do not return raw logs, complete source files, generated reports, or duplicated repository guidance. Retain sanitized detailed artifacts only when required for verification.

### Ownership and isolation

- Audit and review subagents are read-only and must not mutate runtime state.
- Permit only one implementation writer unless disjoint ownership and environment isolation have been established.
- Serialize state-changing tests unless fixture, database, browser and service isolation are verified.
- Reserve matrix.json updates, report generation and final coverage decisions for the parent.
- Do not commit or push without explicit authorization.

Subagent findings are candidate evidence, not automatic grounds for closing requirements. The parent must reconcile findings against the exact requirement and observed verification results.

If subagent functionality is unavailable or delegation overhead outweighs its benefit, execute the same workflow sequentially.

Preserve all existing scope, security, verification and stopping requirements.

## Procedure

### 1. Select and bound

- Check worktree status and preserve unrelated changes.
- Select one workflow or closely related action family, defaulting to 1–3 requirement IDs. Expand only if existing evidence or the same test change can satisfy additional IDs without substantial new exploration.
- Prefer high-priority writes missing independent readback or state preservation after real server rejection. Group requirements sharing a route, fixture, or existing test.
- If both password-change browser readbacks remain open, begin by auditing `account/saveEditPass` and `user/saveEditPass`, unless the user explicitly sets a different scope.
- Do not start a second workflow. If a candidate is blocked, finish its verifiable subset; if none exists, document the blocker and stop.

### 2. Audit before editing

Identify scoped requirement IDs and exact acceptance conditions. Inspect cited evidence, trace the relevant server route and UI binding, and credit existing assertions only when they satisfy the exact requirement. Reuse backend evidence across bindings where the matrix shares the requirement; verify browser evidence against the specific rendered binding. Distinguish source-level assertions from tests executed in this session. Leave undefined contracts and unavailable fixtures open with specific blockers.

### 3. Fill confirmed gaps only

Extend existing tests and fixtures where practical. Choose the evidence layer required by the contract:

- HTTP integration: authorization and response contracts.
- DB-backed: persistence, state preservation, and persisted audit events.
- Browser: rendered dispatch, feedback, and independent readback.

Use disposable synthetic fixtures for state-changing browser tests; keep the first browser run reporting-only, following repository conventions. Do not substitute mocked rejection for real server rejection or dispatch/feedback for independent readback when the requirement demands otherwise. If a test exposes a behavior bug, follow repository red–green workflow and applicable security-review rules. Avoid unrelated refactoring.

### 4. Verify

Run the smallest relevant test set and directly affected regressions. Record exact commands and observed outcomes, including failures or skips relevant to the evidence. Do not claim execution for source-only evidence or close requirements when evidence is insufficient. Apply repository closure rules.

### 5. Persist and regenerate

Update `docs/qa/ui-action-coverage/matrix.json` with scoped test references, assertion evidence, run results, and blockers as supported by its schema. Modify derived reports only through the generator. From the repository root, run:

```sh
python3 docs/qa/ui-action-coverage/generate.py
python3 docs/qa/ui-action-coverage/generate.py --check
```

Review scoped source/test/matrix diffs and generated report changes; inspect the updated backlog using targeted queries. Confirm the batch status matches the evidence and unrelated work remains intact. Do not claim successful verification if a command fails or cannot run.

### 6. Report and stop

Provide a concise final report with:

- Closed requirement IDs and brief evidence summary.
- Remaining scoped IDs and specific blockers.
- Exact verification commands and observed outcomes, distinguishing source-only evidence from executed tests.
- Next recommended batch based on the updated backlog; do not begin it.

Do not duplicate detailed evidence already persisted in the matrix. Commit only if explicitly requested. Stop after the selected batch is verified and documented, or report any verification blocker that prevents completion.
