#!/usr/bin/env bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
# From the repository root, run bash tests/ai-cli-run.sh.
set -euo pipefail

repo_root="$(CDPATH= cd -- "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
source "$repo_root/.ai-cli/env.sh"
runner="$AI_CLI_ROOT/bin/ai-run"
scratch="$(mktemp -d)"
trap 'rm -r -- "$scratch"' EXIT
cd "$scratch"

if "$runner" -- bash -c 'printf stdout; printf stderr >&2; exit 42' >stdout 2>stderr; then
  exit 1
else
  [[ $? == 42 ]]
fi
[[ $(<stdout) == stdout && $(<stderr) == stderr ]]
[[ ! -e .ai-cli/logs ]]

if "$runner" --timeout 0.01 -- sleep 5; then
  exit 1
else
  [[ $? == 124 ]]
fi

for run in 1 2; do
  "$runner" --log --timeout 5 -- bash -c 'echo stdout; echo stderr >&2' >stdout
  [[ $(<stdout) == *stdout*stderr* ]]
done
logs=(.ai-cli/logs/*.log)
[[ ${#logs[@]} == 2 ]]
for log in "${logs[@]}"; do
  content="$(<"$log")"
  [[ $content == *stdout*stderr*'--- exit: 0 ---' ]]
done
