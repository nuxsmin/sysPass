# Codex routing

The routing framework selects models for contributors' Codex sessions. Use the
lowest-cost available model that meets the task's quality, latency and risk
requirements. Include coordinator usage when comparing the cost of delegation.
Follow [repository instructions](../../AGENTS.md) and task acceptance criteria
at every tier.

The framework is installed in the user's Codex home, which defaults to
`~/.codex`. Checkouts on the same machine share that installation.

## Interactive sessions

Open the repository in a Codex client that supports personal agents. Your Codex
configuration supplies the coordinator defaults and any concurrency limit.

Handle small tasks directly. For substantial work with a clear handoff, use
these roles where delegation is authorized.

| Role | Scope |
| --- | --- |
| `routing_explorer` | Bounded read-only discovery, evidence extraction and summaries |
| `routing_implementer` | Independent implementation and verification with assigned files |
| `routing_specialist` | Read-only analysis for complex debugging, architecture and defensive security review |

Role definitions live in `~/.codex/agents/` or `$CODEX_HOME/agents/` when
`CODEX_HOME` is set.

Keep editing assignments disjoint. The coordinator owns integration and
verification. Escalate at most once per workstream after a failed check or an
unresolved blocker. Keep delegation at one level. Follow existing approval
rules for production incidents, secrets, infrastructure and irreversible
operations. Report unavailable models and ask which available model to use.

## Command-line routing

The `~/.local/bin/codex-router` launcher runs the router at
`${CODEX_HOME:-$HOME/.codex}/routing/scripts/codex-router.py` and needs
Python 3.11 or later.
Live execution also needs an authenticated Codex CLI on `PATH` with access
to the configured models. From the repository root, preview a route with
the [AI command kit](../../.ai-cli/README.md).

```bash
source .ai-cli/env.sh
.ai-cli/bin/ai-run -- "$HOME/.local/bin/codex-router" explore 'Map the plugin entry points' --dry-run
```

| Task categories | Starting tier |
| --- | --- |
| `extract`, `summarize`, `docs`, `explore` | Explorer |
| `implement`, `test`, `terraform`, `pipeline` | Implementer |
| `debug`, `architecture`, `security` | Specialist |

The category determines the route. Model IDs and effort come from the global
role TOMLs. The router starts a separate `codex exec` session at each tier,
passes the prompt through stdin and instructs the session to work directly. The
interactive role instructions apply when Codex spawns the named role.
Read-only sandboxing is the default. Use `--write` to allow workspace edits.
Exclude secrets from prompts, arguments and logs. A CLI failure stops the
run at the configured model.

## Validation and escalation

For an approved live run, use `--validate` with a trusted repository-relative
executable. The file receives no arguments and runs from the repository root
outside the child Codex sandbox. Review the executable and its dependencies.
Run in a disposable worktree without production credentials, and protect the
validation code and its dependencies from agent edits. The global router checks
that the executable resolves inside the repository when it starts.

For example, after preparing a trusted `scripts/check.sh` for the task:

```bash
.ai-cli/bin/ai-run --timeout 600 -- "$HOME/.local/bin/codex-router" implement 'Fix the failing plugin tests' \
  --write --validate scripts/check.sh --cascade
```

With `--cascade`, a nonzero validator exit advances to the next tier. The
router tries up to three tiers, including the starting tier, and stops when
validation passes. Attempts share workspace changes. The next session
receives a prompt noting that the validator failed. Routing metadata goes to
stderr. Validator output can share stdout with the CLI's JSONL events.
Review the final diff and report which checks ran and what they established.

| Exit code | Meaning |
| --- | --- |
| `0` | Dry run completed, or Codex finished successfully and validation passed if requested |
| `1` | Codex returned an error |
| `2` | Argument error or validation failed at the final tier |
| `127` | Codex CLI missing from `PATH` |

When comparing routes, measure acceptance rate, end-to-end latency and actual
usage by task type. Compare cascades with direct runs before adopting them
for repeated work.

## Verification

Use the dry-run example above to confirm that the global router can resolve
the route and model settings without launching Codex or a validator. Live
verification also requires checking authentication, model availability and
sandbox behavior with the intended Codex installation.

[Codex configuration](https://developers.openai.com/codex/config-reference/) ·
[Custom agents](https://developers.openai.com/codex/subagents/) ·
[CLI reference](https://developers.openai.com/codex/cli/reference/)
