# Engineering standards

Status: Repository-derived navigation and project principles.

Read [AGENTS.md](https://github.com/nuxsmin/sysPass/blob/main/AGENTS.md), [CONTEXT.md](https://github.com/nuxsmin/sysPass/blob/main/CONTEXT.md), [documentation index](https://github.com/nuxsmin/sysPass/blob/main/docs/README.md), applicable ADRs and the issue before editing.

## Architecture
Respect the domain core and ports/adapters design. Keep request handling and output formatting at Web/API/CLI boundaries; keep business policy independent of framework concerns. Inspect DI bindings and actual callers before changing interfaces. Relevant locations include lib/SP/Domain, lib/SP/Infrastructure, lib/SP/Core, app/modules, tests/SP and schemas. Preserve persistence compatibility and stable public contracts. Use repository terminology. Verify accepted migration targets against actual dependencies and source; do not assume the renderer or router transition is complete.

## Development
Prefer small, maintainable changes; no new dependencies or broad migrations without justification. Preserve unrelated work and third-party attribution; follow current copyright and commit rules. Use the repository command kit, approved wrappers and runtime, including Docker PHP rather than host PHP. Read current permission rules before executing commands. Do not commit or push without applicable authorization and gates. Update relevant documentation in the same change; check links and examples against actual source.

## Runtime reference
Repository README retrieved Dec 6 lists PHP 8.3–8.5 and MySQL/MariaDB. Consult composer.json, lockfiles, CI and Docker definitions for exact current constraints rather than treating this snapshot as a fixed support policy.

Sources: [README](https://github.com/nuxsmin/sysPass/blob/main/README.md), [Documentation maintenance](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/documentation.md), [Testing](https://github.com/nuxsmin/sysPass/blob/main/docs/agents/testing.md).
