# shellcheck shell=bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

TOTP_TEST_PENDING_PATH=/run/syspass-uat-pending
TOTP_TEST_PENDING_LIMITS=(--memory 512m --memory-swap 512m --ulimit core=0)

totp_test_pending_options() {
  printf 'noswap,nodev,nosuid,noexec,size=1m,mode=0700,uid=%s,gid=%s\n' "$(id -u)" "$(id -g)"
}

totp_test_create_pending_volume() {
  local docker_bin=$1 volume=$2
  shift 2
  "$docker_bin" volume create --driver local --opt type=tmpfs --opt device=tmpfs \
    --opt "o=$(totp_test_pending_options)" "$@" "$volume" >/dev/null
}

totp_test_pending_mount() {
  printf 'type=volume,src=%s,dst=%s,volume-nocopy\n' "$1" "$TOTP_TEST_PENDING_PATH"
}

totp_test_write_overlay() {
  node - "$1" "$3" > "$2" <<'NODE'
const fs = require('node:fs');
let moduleSource = fs.readFileSync(process.argv[2], 'utf8');
const disabledFlag = "'webTotpRecoveryEnabled' => false";
const enabledFlag = "'webTotpRecoveryEnabled' => true";
if (moduleSource.split(disabledFlag).length === 2) {
  moduleSource = moduleSource.replace(disabledFlag, enabledFlag);
} else if (moduleSource.split(enabledFlag).length !== 2) {
  console.error('TOTP test overlay requires exactly one webTotpRecoveryEnabled definition');
  process.exit(1);
}
const definitions = [];
if (process.argv[3] !== 'browser') {
  definitions.push([
    "'uatLocalTotpChallenge' => get('sessionTotpHandoff')",
    "'uatLocalTotpChallenge' => get(LocalTotpChallenge::class)",
  ]);
}
for (const [from, to] of definitions) {
  if (moduleSource.split(from).length !== 2) {
    console.error('TOTP test overlay requires exactly one match for each Web definition');
    process.exit(1);
  }
  moduleSource = moduleSource.replace(from, to);
}
process.stdout.write(moduleSource);
NODE
}
