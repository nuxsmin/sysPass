# AI implementation prompt standard

Status: Established project expectations; the template below is a proposed reusable format.

For an implementation request, produce a copy-ready standalone prompt, not just design advice. Include enough context to operate independently of the ChatGPT conversation. Apply the relevant workstream references and repository [AGENTS.md](https://github.com/nuxsmin/sysPass/blob/main/AGENTS.md). Do not prescribe invented file paths or implementations.

## Template
```text
Task: <specific objective>
Context: <observed evidence, repository/branch if known, relevant decisions>
Read first: AGENTS.md, CONTEXT.md, applicable ADRs and task-specific guidance.
Scope: <included surfaces and behaviors>
Non-goals: <unrelated areas, forbidden scope expansion>
Requirements: <numbered, testable changes and preserved behavior>
Implementation: inspect actual source and reuse existing patterns; identify affected paths;
  use smallest suitable change; do not silently override approved decisions.
Acceptance criteria: <observable success, failure and relevant security/accessibility states>
Verification: <targeted tests, browser checks, commands and evidence appropriate to scope>
Report: actual changes, files, decisions, tests run and outcomes, blockers, remaining risks,
  unverified criteria and documentation updates. Do not claim completion for unrun checks.
```

## Handoff
Require actual evidence, not just assertions. For iterative work identify which criteria are resolved, still open or blocked; do not repeat already verified work without reason. Preserve existing behavior and unrelated modifications. Use repository permissions, commit and push rules. For screenshot reviews, normally provide a prompt after assessment when implementation is warranted. For machine-readable coverage or implementation reports, request JSON/YAML only where useful or explicitly requested; a structured report is not a substitute for an actionable prompt.

For incremental backlog work, load one selected package/slice, applicable repository guidance, referenced canonical evidence and relevant source/tests. Audit existing assertions before creating new tests. Preserve parent status until all applicable slices and requirements have evidence. Record actual commands, exit results, source revision, exact evidence, blockers and next action in backlog; do not copy the full audit into each session or auto-approve proposed changes.
