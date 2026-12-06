<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# 0014 - Commit TOTP disable with its audit

Status: Proposed, pending maintainer security review.

## Context

[ADR-0003](0003-use-case-and-command-result-convention.md) keeps session data out
of Commands and emits events from the use case after a successful write. TOTP
disable must recheck the actor under the database lock and roll back if the
audit record cannot be stored.

## Decision

For TOTP disable, the Web adapter supplies server-derived authorization evidence
through the Command. This includes the session ID digest, the actor's Web
revocation generation, and the factor proof. The Command also carries the
request peer address for audit attribution. The storage adapter rechecks the
evidence under lock and writes the audit record in the same transaction as
enrollment removal, recovery code revocation, and the Web session generation
change. The record contains identifiers and the outcome. Passwords, authenticator
seeds, and recovery codes stay out of the audit.

## Consequences

An audit failure rolls back the full disable operation. An event emitted after
commit could report the operation but could not provide that rollback guarantee.
This exception applies to the disable use case; [ADR-0015](0015-commit-totp-enrollment-and-policy-with-audit.md)
extends the same transactional-audit boundary to TOTP enrollment, activation,
administrator requirement, and site-wide mandatory policy changes. See the
[optional TOTP implementation and future policy integration](../plans/totp-plugin-retirement.md#recovery-proof).
