<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# 0015 - Commit TOTP enrollment, requirement, and mandatory policy with their audit

Status: Proposed, pending maintainer security review.

## Context

[ADR-0003](0003-use-case-and-command-result-convention.md) keeps session-derived
data out of Commands and emits events from the use case after a successful
write. [ADR-0014](0014-commit-totp-disable-with-its-audit.md) records a narrow
exception for `DisableTotpUseCase` because the actor's Web revocation generation
must be rechecked under the database lock and the mutation must roll back if
its audit record cannot be persisted.

Self-service TOTP enrollment (`EnrollTotpUseCase`), proof-of-possession
activation of a preserved inactive enrollment (`ActivateTotpUseCase`),
mandatory-policy sign-in enrollment confirmation
(`ConfirmMandatoryTotpEnrollmentUseCase`), administrator per-user enrollment
requirement (`RequireTotpByAdministratorUseCase`), and site-wide mandatory TOTP
policy updates (`UpdateTotpPolicyUseCase`) share the same atomicity and
revocation requirements: actor eligibility, session generation, and policy state
must be rechecked under lock, and a failed audit write must roll back the full
operation.

## Decision

Extend the [ADR-0014](0014-commit-totp-disable-with-its-audit.md) exception to:

- `EnrollTotpUseCase` (`totp.enroll`)
- `ActivateTotpUseCase` (`totp.enroll`)
- `ConfirmMandatoryTotpEnrollmentUseCase` (`totp.enroll`)
- `RequireTotpByAdministratorUseCase` (`totp.require`)
- `UpdateTotpPolicyUseCase` (`totp.policy`)

For each use case, the driving Web adapter supplies server-derived session
evidence (`actorSessionGeneration`, plus `policySessionGeneration` for
`ConfirmMandatoryTotpEnrollmentUseCase` and `UpdateTotpPolicyUseCase`, and
`maintenanceActive` for `UpdateTotpPolicyUseCase`)
plus the validated peer `ipAddress` through the Command DTO. The storage adapter
rechecks actor eligibility, credential revision or active enrollment
preconditions, and session generations under the database lock and writes the
audit record in the same transaction as the TOTP enrollment, reset marker, or
`TotpPolicy` mutation. Passwords, authenticator seeds, and recovery codes stay
out of the audit.

Mandatory sign-in confirmation uses the generations captured from the pending
Web session before login completion clears its authentication state. The storage
adapter compares them with the locked policy and actor generation before
persisting enrollment and its audit. The Command may also carry an optional
server-created callback for deferred master-password wrapper persistence.
This exception to ADR-0003 lets the adapter run the callback after the locked
checks and roll back enrollment if the callback throws. The callback runs only
within the current sign-in request.

The policy update returns the committed policy and whether the locked row
changed. A queued update that finds the requested state already in effect
returns unchanged and writes no policy audit.

Installation seeds the singleton policy row with an explicit optional value.
Upgrade seeds it when absent and preserves an existing policy. Runtime reads and
locked mutations reject missing or malformed policy state. Authenticator
disablement requires a valid optional value.

## Consequences

- An audit write failure rolls back the enrollment, activation, requirement, or
  site-wide policy change completely.
- `UpdateTotpPolicyUseCase` also commits the new global
  `TotpPolicy.sessionGeneration` atomically with `mandatory = true` and its
  `totp.policy` audit row, invalidating existing Web sessions on their next
  request before configuration persistence finishes.
- This exception remains scoped to these security-critical TOTP mutations;
  ordinary domain use cases continue to follow
  [ADR-0003](0003-use-case-and-command-result-convention.md).
