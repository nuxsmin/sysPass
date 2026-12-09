# Security baseline

Status: Established requirements; not a certification of implementation.

Read [SECURITY.md](https://github.com/nuxsmin/sysPass/blob/main/SECURITY.md), [security guidance](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/security.md) and relevant ADRs. Use the private disclosure path; do not expose vulnerability details or secrets publicly. Maintainer security review is required before merging sensitive changes.

## Review checklist
- Identify actors, assets, trust boundaries, alternate access paths and affected Web/API/CLI entry points.
- Enforce permission checks on the server for the specific resource and operation; UI hiding is not authorization.
- Preserve authentication, CSRF, session invalidation, public-link restrictions and non-enumerating responses.
- Validate input, parameterize database access and escape output appropriately; verify actual renderer protections.
- Use synthetic secrets; keep plaintext, keys, tokens and session material out of logs, URLs, snapshots, fixtures and review reports.
- Preserve established cryptographic abstractions and stored-data compatibility. No insecure fallbacks or advisory bypass. Review any key, algorithm or format change explicitly.
- Test authorized success and denied access, invalid/expired context, cross-user access, malformed input, leakage and compatibility where relevant.

TOTP UX changes must preserve proof requirements, mandatory policy, one-time recovery-code handling and server-confirmed transitions. Read [Web UI](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/web-ui.md) and the current authenticator references in the documentation index. Do not weaken controls for visual convenience.

Report risks, assumptions, tests and actual outcomes, outstanding approvals and compatibility implications. Passing tests do not constitute security sign-off.
