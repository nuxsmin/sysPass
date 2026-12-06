<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# 0013 - Integrate TOTP and retire the plugin system

Status: Accepted (2026-11-24); migration feasibility gates remain open

## Context

The only known plugin is Authenticator, which supplies TOTP for sysPass login. Its documented releases target older sysPass versions; current web bootstrap disables runtime plugin loading. The shared PluginData table holds encrypted durable data, and ADR-0005 deliberately excludes it from the unauthenticated upgrade. Removing the framework without migration would lose enrollments. Commit `9b8f85178` added a bounded reader for two fixture-backed legacy representations and a real-lock reader test. The migration, historical database writes and production CLI unlock path remain unverified; this decision is a target, not a claim that migration works today.

## Decision

Provide TOTP as a core web-login feature and retire the general plugin framework in a breaking release. Migrate the Authenticator model to feature-scoped storage using the same encryption key as its existing data. Preserve each enrollment and the plugin's effective enabled state. An inactive enrollment remains stored; activation requires proof of possession. Mandatory TOTP requires even preserved inactive enrollments to be challenged, with recovery available.

Use a restricted operator CLI migration after the master key is unlocked, before normal web login resumes on installations with legacy Authenticator data. Knowledge of the current master password, together with permitted server CLI access, authorizes management of this migration, including ambiguous-enrollment resets and last-administrator recovery; it does not establish a person's sysPass identity. The operator verifies the affected User and explicitly confirms each reset. The migration verifies all enrollments, fails closed on unreadable, unrecognized or unmapped rows, preserves source data on failure, and is transactional or safely resumable. Completion and retries are verifiable and idempotent. Remove the shared tables only after recognized data is resolved; unexpected rows block cleanup. This authenticated migration complements ADR-0005 rather than changing its unauthenticated-upgrade exception. Verify legacy model, state and key access before finalizing the mechanism.

TOTP is optional by default. Administrators may require it after enrolling themselves; unenrolled users then enter restricted enrollment after primary authentication. Active enrollments remain enforced even if the installation-wide requirement is off. Local, LDAP and browser web authentication paths must enforce the challenge. API tokens and CLI authentication remain outside its initial scope. Invalidate web sessions on upgrade and when mandatory policy is enabled.

Issue single-use recovery codes at enrollment and require migrated users to generate them after their first successful TOTP challenge unless compatible legacy recovery exists. Regeneration invalidates previous codes. An administrator may reset another user's enrollment and codes with an audit event; the last administrator has a documented server-side CLI recovery path. Changing or disabling an enrollment requires recent primary authentication and an existing second factor, except for authorized recovery. A used recovery code permits login and prompts the user to replace the authenticator or codes.

Rate-limit failed second-factor attempts across sessions, reject reuse of an accepted TOTP time step atomically, and deny login if verification storage is unavailable. Do not log secrets or codes. Require maintainer security review before merge.

## Alternatives and consequences

Retaining the extension framework avoids a breaking change but preserves a broad maintenance surface for one outdated feature. Dropping plugin tables during ordinary upgrade is simpler but cannot decrypt and safely migrate durable data. The chosen CLI gate requires planned downtime, operator access, a backup and documented rollback by restoring the matching database, configuration and keys. Private plugins cease to work. Migration supports only formats verified with representative fixtures and must report unsupported data without deleting it.

Implementation steps and unresolved evidence are tracked in [the migration plan](../plans/totp-plugin-retirement.md).
