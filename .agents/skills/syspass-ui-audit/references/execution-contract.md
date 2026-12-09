# Execution and handoff contract

## Authority and state

The historical matrix is read-only. The bundled backlog is the approved structure's initial snapshot; its root `draft_pending_maintainer_review` is historical. The maintainer approved the structure on 2026-12-09; package `approval_status` and proposed changes are unchanged. The checkout and accepted ADRs establish actual contracts; project snapshots establish maintainer preferences, not proof of implementation. Reconcile contradictions explicitly. Suggested bundle placement is not a repository requirement.

- `reproduction_required`: reproduce and classify; no production fix until authorized. `contract_investigation_required`: establish actual contract before a proposal. `approved_requirement_verification`: verify established requirement, fix only within explicit implementation authorization. `implementation_candidate_pending_approval` / `optional_improvement`: no production change until specific approval. `preservation_regression_requirement`: verify without redesign.
- Keep original package `status` as classification while work is in progress. Add `execution_status` at package level (`in_progress`, `blocked`, `awaiting_approval`, `partial`, `verified`, `no_change_verified`); use the slice `status` for progress with the same vocabulary plus `not_started`. Terminal `verified` and `no_change_verified` require all applicable criteria and slices resolved and no unresolved blockers. No-change closure must substantiate fixture limitation, current compliance or non-reproduction with a bounded reproduction protocol; inability to reproduce due to missing fixtures is blocked, not resolved. A dependency is satisfied only when terminal and supported by evidence; verify the exact dependency contract. A new approved scope or changed requirement must be recorded with maintainer decision and date; never self-approve.
- For a multi-slice package the source slice descriptions are not exhaustive screenshot mappings. Choose scope-specific evidence explicitly; record which parent requirements are deferred and which slice owns them. Shared changes may require targeted regression on other bindings but do not expand production edits. Never close parent on one representative test alone.

## Evidence record

Append an object to `implementation_evidence` in the selected package, e.g. (placeholder values only):

```json
{
  "slice_id": "WP-SYS-01-01",
  "revision": "<git HEAD>",
  "working_tree": "<clean or changed paths/diff reference>",
  "mode": "reproduction",
  "approval_reference": null,
  "source_references": [],
  "changed_files": [],
  "commands": [],
  "requirements": [],
  "acceptance_criteria": [],
  "outcome": "partial",
  "blockers": [],
  "next_action": "<next bounded action>",
  "code_review": {
    "skill": "code-review",
    "status": "not_run",
    "reviewed_revision": null,
    "reviewed_diff_sha256": null,
    "findings": [],
    "unresolved_blockers": [],
    "evidence_reference": null
  },
  "historical_provenance": {
    "status": "unavailable",
    "capture_revision": null,
    "fixture": null,
    "original_http_response": null,
    "original_timing_trace": null
  },
  "current_verification": {
    "status": "partial",
    "revision": null,
    "equivalent_fixture_verified": false,
    "outstanding_checks": [
      "zoom",
      "forced_colors",
      "long_locale_layout"
    ]
  }
}
```

For commands record command, exit code, environment/runtime and sanitized output reference or short result. For requirements use helper pointers such as `finding:G01/verification_requirements/0`, `screenshot:S003-L/verification_requirements/0` or `finding:G02/cross_batch_evidence/0/verification`. Each result records pointer, `passed|failed|blocked|not_applicable|not_run`, exact assertion or evidence reference and rationale where appropriate. For acceptance criteria use zero-based index of the package array and same result vocabulary. Record independent readback and real rejection when applicable; evidence is not merely a test name. Do not store raw secrets, tokens, QR seeds, actual recovery codes or private URLs. Do not claim test or security sign-off from structural validation.

Preserve all original verification requirements, including nested evidence and screenshots without findings. Common V1 requirements apply by scope. Use separate evidence for browser layout/accessibility vs wiring, domain/HTTP authorization and persistence. Audit current existing coverage before adding tests, including any moved UI action coverage artifacts; prior 404 is not proof of absence. Do not promote reporting-only tests to mandatory CI or expand sensitive browser wiring scope without maintainer decision. Use repository-approved Docker PHP wrappers and pre-push gates if authorized to push.

If a required check is blocked, explain the missing fixture, runtime, approval or undefined contract; keep status open. Do not change historical dispositions, finding ownership or original references merely to make validation pass.

For implementation-bearing slices, terminal `verified` status requires a completed code review of the final scoped changes, no unresolved blocking review findings, and successful applicable regression checks after remediation. Material changes invalidate previous review evidence for the affected scope. Record deferred non-blocking findings with rationale and any required maintainer approval. Code review does not replace functional, accessibility or security verification.
