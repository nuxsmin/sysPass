<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Contributing

Read [AGENTS.md](AGENTS.md) for architecture and contributor responsibilities,
[testing](docs/agents/testing.md) before behavior changes, and
[documentation maintenance](docs/agents/documentation.md) for every implementation.

For the CI static-analysis checks and PHP formatting instructions, see the
[linting guide](docs/agents/linting.md).

## Build numbers and schema upgrades

Use `YYMMDDCC` for new values of [`Version::BUILD`](lib/SP/Domain/Common/Providers/Version.php).
Each part has two digits. Use the last two digits of the year, the month, the
day, and a counter that starts at `01` and increments for each build on that date.
For example, the first build on 27 November 2026 is `26112701`.

When a build adds a database schema upgrade, use the same build number in its
[`UpgradeVersion` tag](lib/SP/Domain/Upgrade/Services/UpgradeDatabase.php) and
SQL filename. For sysPass 4.0.0, the tag `400.26112701` maps to
`schemas/40026112701.sql` by removing the dot and adding `.sql`. Leave existing
upgrade tags and filenames in place so installations can select the steps they
still need to run.

## Where to post

| Need | Where |
| --- | --- |
| Bug, with version and steps to reproduce | Issue (bug report template) |
| Feature request that solves a concrete problem | Issue (feature request template) |
| Question or how-to | [Discussions, Q&A](https://github.com/nuxsmin/sysPass/discussions/new?category=q-a) |
| Early idea or general discussion | [Discussions, Ideas](https://github.com/nuxsmin/sysPass/discussions/new?category=ideas) |
| Security vulnerability | Private report, see [SECURITY.md](SECURITY.md). Never a public issue |

## Issue triage

- New issues start with `needs-triage`. Maintainers replace it with a triage label after review.
- Issues that lack the information needed to reproduce or evaluate them are labelled `needs-info`.
- Questions and ideas filed as issues are closed with a link to the matching Discussions category. Continue the conversation there.
