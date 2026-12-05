#!/usr/bin/env bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

set -euo pipefail
umask 077
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
docker_bin="${DOCKER_BIN:-docker}"
control() { ./scripts/setup-demo.sh --uat "$@"; }

scratch="$(mktemp -d /tmp/sp-uat-lifecycle.XXXXXX)"
# Use a private checkout-local probe directory and remove it on every exit.
inside="$(mktemp -d "$PWD/.uat-lifecycle.XXXXXX")"
run=
bad_web=
teardown() {
  if ! control --down "$run" >/dev/null; then
    printf 'FAIL: teardown failed. Preserved run root: %s\n' "$run" >&2
    trap - EXIT
    exit 1
  fi
}
cleanup() {
  local status=$? directory
  trap - EXIT
  if [ -n "$bad_web" ]; then "$docker_bin" rm -f "$bad_web" >/dev/null || status=1; fi
  if [ -n "$run" ]; then teardown; fi
  # Provisioning can fail before setup prints the run root. Remove only empty
  # directories so any remaining run metadata is available for teardown.
  for directory in "$scratch" "$inside"; do
    if ! rmdir -- "$directory"; then
      printf 'Preserved lifecycle directory: %s\n' "$directory" >&2
      status=1
    fi
  done
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
if output="$(TMPDIR="$inside" control 2>&1)"; then
  run="$(sed -n 's/^Run root: //p' <<< "$output")"
  echo 'FAIL: setup accepted an in-checkout run root' >&2
  exit 1
fi
[[ "$output" == *'UAT run root must be outside the checkout'* ]]
[[ -z "$(ls -A "$inside")" ]]

output="$(TMPDIR="$scratch" control)"
run="$(sed -n 's/^Run root: //p' <<< "$output")"
[[ "$run" = "$scratch"/sp-ui-smoke.* ]]
if output="$(node tests/ui/uat-verify.cjs "$run" 2>&1)"; then
  echo 'FAIL: browser verifier accepted a retained instance' >&2
  exit 1
fi
[[ "$output" == *'failed at fresh stack identity'* ]]
IFS= read -r token < "$run/uat-instance"
prefix="sp-uat-$token"
database="sp_ui_$token"
sql() {
  "$docker_bin" exec -i "$prefix-db" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mysql -N -B -uroot "$1"' sh "$database"
}
fingerprint() {
  local table tables
  tables="$(printf 'SHOW TABLES;\n' | sql)"
  [ -n "$tables" ]
  while IFS= read -r table; do
    printf 'CHECKSUM TABLE `%s` EXTENDED;\n' "$table"
  done <<< "$tables" | sql | sha256sum
}

admin="$(node -p "require('./tests/ui/fixtures/e2e-fixture.json').ids.users.admin")"
printf 'UPDATE User SET name = "UAT lifecycle retained marker" WHERE id = %s;\n' "$admin" | sql >/dev/null
before="$(fingerprint)"
db_id="$("$docker_bin" container inspect -f '{{.Id}}' "$prefix-db")"
cli_cache="$(find "$run/cache/container" -path '*/cli/*' -name 'CompiledContainer.php' -print -quit)"
[ -f "$cli_cache" ]
printf '<?php intentionally invalid compiled cache\n' > "$cli_cache"
touch "$run/cache/container/stale-web"
printf '\n// Stale overlay regression marker\n' >> "$run/module.php"

control --refresh "$run" >/dev/null
[[ "$(fingerprint)" = "$before" ]]
[[ "$("$docker_bin" container inspect -f '{{.Id}}' "$prefix-db")" = "$db_id" ]]
[[ ! -e "$run/cache/container/stale-web" ]]
[[ -n "$(find "$run/cache/container" -path '*/web/*' -type f -print -quit)" ]]
if grep -Fq 'Stale overlay regression marker' "$run/module.php"; then
  echo 'FAIL: refresh retained the stale Web overlay' >&2
  exit 1
fi
"$docker_bin" container inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$prefix-web" \
  | grep -Fx 'SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED=1' >/dev/null
grep -Fq "'uatLocalTotpChallenge' => get(LocalTotpChallenge::class)" "$run/module.php"

control --stop "$run" >/dev/null
[[ "$("$docker_bin" container inspect -f '{{.State.Running}}' "$prefix-db")" = false ]]
[[ -z "$("$docker_bin" ps -a --filter "name=^/${prefix}-web$" -q)" ]]
"$docker_bin" run --rm -d --pull=never --log-driver=none --entrypoint sleep \
  --network "$prefix-net" --label "org.syspass.uat=$run" --name "$prefix-web" \
  "${SP_UAT_PROXY_IMAGE:-nginx:1.27-alpine}" 120 >/dev/null
bad_web="$prefix-web"
if output="$(control --refresh "$run" 2>&1)"; then
  echo 'FAIL: refresh accepted incorrect Web mounts' >&2
  exit 1
fi
[[ "$output" == *'Network, port or mount mismatch'* ]]
[[ "$("$docker_bin" container inspect -f '{{.State.Running}}' "$prefix-db")" = false ]]
"$docker_bin" rm -f "$bad_web" >/dev/null
bad_web=
control --start "$run" >/dev/null
[[ "$(fingerprint)" = "$before" ]]

teardown
[[ ! -e "$run" ]]
[[ -z "$("$docker_bin" ps -a --filter "label=org.syspass.uat=$run" -q)" ]]
[[ -z "$("$docker_bin" volume ls --filter "label=org.syspass.uat=$run" -q)" ]]
[[ -z "$("$docker_bin" network ls --filter "label=org.syspass.uat=$run" -q)" ]]
run=
echo 'UAT lifecycle regression passed'
