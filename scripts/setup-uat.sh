#!/usr/bin/env bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

set +x
set -euo pipefail
umask 077

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
cd "$REPO"
UI="$REPO/tests/ui"
# shellcheck source=lib/totp-test-stack.sh
. "$REPO/scripts/lib/totp-test-stack.sh"
DOCKER_BIN="${DOCKER_BIN:-docker}"
PHP_IMAGE="${PHP_IMAGE:-php-testing-composer:latest}"
DB_IMAGE="${SP_UAT_DB_IMAGE:-mariadb:10.3}"
PROXY_IMAGE="${SP_UAT_PROXY_IMAGE:-nginx:1.27-alpine}"
export DOCKER_BIN PHP_IMAGE

usage() {
  cat <<'EOF'
scripts/setup-demo.sh --uat                         Create and start a retained HTTPS instance
scripts/setup-demo.sh --uat --start RUN_ROOT        Start with the current working tree
scripts/setup-demo.sh --uat --refresh RUN_ROOT      Restart with the current working tree and retained database
scripts/setup-demo.sh --uat --stop RUN_ROOT         Stop, retaining the database and configuration
scripts/setup-demo.sh --uat --down RUN_ROOT         Delete the instance and its data
scripts/setup-demo.sh --uat --verify                Verify using a separate fresh stack and remove it
EOF
}

fail() { printf 'UAT: %s\n' "$*" >&2; exit 1; }

action="${1:-create}"
case "$action" in
  --help|-h) usage; exit 0 ;;
  create) [ "$#" -eq 0 ] || fail "Unexpected arguments" ;;
  --verify) [ "$#" -eq 1 ] || fail "Verification takes no retained run root" ;;
  --start|--refresh|--stop|--down) [ "$#" -eq 2 ] || fail "Supply the run root printed at setup" ;;
  *) usage >&2; exit 2 ;;
esac

for cmd in flock realpath stat "$DOCKER_BIN"; do
  command -v "$cmd" >/dev/null || fail "Missing command: $cmd"
done
"$DOCKER_BIN" info --format '{{.ServerVersion}}' >/dev/null || fail "Docker is unavailable"

if [[ "$action" != --stop && "$action" != --down ]]; then
  for cmd in node openssl curl; do
    command -v "$cmd" >/dev/null || fail "Missing command: $cmd"
  done
  for image in "$PHP_IMAGE" "$DB_IMAGE" "$PROXY_IMAGE"; do
    "$DOCKER_BIN" image inspect "$image" >/dev/null 2>&1 || fail "Required local image: $image"
  done
  for path in vendor/autoload.php .env app/config app/cache app/temp app/modules/web/module.php; do
    [ -e "$REPO/$path" ] && [ "$(realpath "$REPO/$path")" = "$REPO/$path" ] \
      || fail "Required checkout path is missing or is a symlink: $path"
  done
fi

require_outside_checkout() {
  case "$1/" in
    "$REPO/"*) fail "UAT run root must be outside the checkout" ;;
  esac
}

if [[ "$action" = create || "$action" = --verify ]]; then
  temp_parent="$(realpath -e "${TMPDIR:-/tmp}")"
  require_outside_checkout "$temp_parent"
  RUN="$(mktemp -d "$temp_parent/sp-ui-smoke.XXXXXX")"
  token="$(openssl rand -hex 6)"
  port="$(node "$UI/src/find-free-port.mjs")"
  printf '%s\n' "$token" "$port" "$REPO" > "$RUN/uat-instance"
else
  RUN="$2"
fi

[[ "$(basename "$RUN")" =~ ^sp-ui-smoke\.[[:alnum:]]+$ ]] \
  && [ "$(realpath "$RUN")" = "$RUN" ] && [ "$(stat -c '%u:%a' "$RUN")" = "$(id -u):700" ] \
  || fail "Invalid or unowned UAT run root"
require_outside_checkout "$RUN"
[[ "$REPO$RUN" != *:* && "$REPO$RUN" != *$'\n'* ]] || fail "Unsupported character in bind path"
exec 9< "$RUN"
flock -n 9 || fail "Another lifecycle command is using this instance"
[ -f "$RUN/uat-instance" ] && [ ! -L "$RUN/uat-instance" ] || fail "Missing UAT instance metadata"
mapfile -t instance < "$RUN/uat-instance"
[ "${#instance[@]}" -eq 3 ] && [[ "${instance[0]}" =~ ^[0-9a-f]{12}$ ]] \
  && [[ "${instance[1]}" =~ ^[1-9][0-9]{0,4}$ ]] && (( instance[1] <= 65535 )) \
  && [ "${instance[2]}" = "$REPO" ] || fail "UAT instance belongs to a different checkout or metadata is invalid"
token="${instance[0]}"
port="${instance[1]}"
origin="https://127.0.0.1:$port"
database="sp_ui_$token"
prefix="sp-uat-$token"
network="$prefix-net"
db="$prefix-db"
web="$prefix-web"
proxy="$prefix-proxy"
data="$prefix-data"
pending="$prefix-pending"
label="org.syspass.uat=$RUN"
pending_options="$(totp_test_pending_options)"

# Keep the mount specification shared between launch and ownership checks.
app_binds=(
  "$REPO:$REPO:ro"
  "$RUN:$RUN:rw"
  "$RUN/env/app.env:$REPO/.env:ro"
  "$RUN/config:$REPO/app/config:rw"
  "$RUN/app-cache:$REPO/app/cache:rw"
  "$RUN/app-temp:$REPO/app/temp:rw"
)
web_binds=("${app_binds[@]}" "$RUN/module.php:$REPO/app/modules/web/module.php:ro")
proxy_binds=("$RUN/tls:/tls:ro" "$RUN/nginx.conf:/etc/nginx/nginx.conf:ro")

docker_args_for_binds() {
  local bind
  for bind in "$@"; do
    printf '%s\n' -v "$bind"
  done
}

resource_exists() {
  local names format="{{.Name}}"
  if [ "$1" = container ]; then format="{{.Names}}"; fi
  names="$("$DOCKER_BIN" "$1" ls "${@:3}" --format "$format" 2>/dev/null)" \
    || fail "Unable to list Docker $1 resources"
  [[ $'\n'"$names"$'\n' == *$'\n'"$2"$'\n'* ]]
}

check_owner() {
  local actual
  actual="$("$DOCKER_BIN" "$1" inspect -f "$3" "$2" 2>/dev/null)" \
    && [ "$actual" = "$RUN" ] || fail "Docker ownership check failed for $2"
}

check_container() {
  local name=$1 ports=$2 actual expected attached
  shift 2
  check_owner container "$name" '{{index .Config.Labels "org.syspass.uat"}}'
  actual="$("$DOCKER_BIN" container inspect -f \
    '{{.HostConfig.NetworkMode}}{{println}}{{json .HostConfig.PortBindings}}{{range .Mounts}}{{println}}{{if eq .Type "volume"}}{{.Name}}{{else}}{{.Source}}{{end}}:{{.Destination}}:{{if .RW}}rw{{else}}ro{{end}}{{end}}' "$name" | sort)"
  expected="$(printf '%s\n' "$network" "$ports" "$@" | sort)"
  [ "$actual" = "$expected" ] || fail "Network, port or mount mismatch for $name"
  attached="$("$DOCKER_BIN" container inspect -f '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$name")"
  [ "$attached" = "$network" ] || fail "Unexpected network attachments for $name"
}

check_resources() {
  local name members
  if resource_exists network "$network"; then
    check_owner network "$network" '{{index .Labels "org.syspass.uat"}}'
    members="$("$DOCKER_BIN" network inspect -f '{{range .Containers}}{{println .Name}}{{end}}' "$network")"
    for name in $members; do
      [[ "$name" = "$db" || "$name" = "$web" || "$name" = "$proxy" ]] \
        || fail "Unexpected container on the UAT network"
    done
  fi
  for name in "$data" "$pending"; do
    if resource_exists volume "$name"; then
      check_owner volume "$name" '{{index .Labels "org.syspass.uat"}}'
    fi
  done
  if resource_exists volume "$pending"; then
    [ "$("$DOCKER_BIN" volume inspect -f '{{.Driver}}:{{index .Options "type"}}:{{index .Options "device"}}:{{index .Options "o"}}' "$pending")" \
      = "local:tmpfs:tmpfs:$pending_options" ] || fail "Pending-key volume options do not match"
  fi
  if resource_exists container "$db" -a; then
    check_container "$db" '{}' "$data:/var/lib/mysql:rw"
  fi
  if resource_exists container "$web" -a; then
    check_container "$web" '{}' "${web_binds[@]}" "$pending:$TOTP_TEST_PENDING_PATH:rw"
  fi
  if resource_exists container "$proxy" -a; then
    check_container "$proxy" "{\"8443/tcp\":[{\"HostIp\":\"127.0.0.1\",\"HostPort\":\"$port\"}]}" "${proxy_binds[@]}"
  fi
}

remove_frontend() {
  local name
  for name in "$proxy" "$web"; do
    if resource_exists container "$name" -a; then
      "$DOCKER_BIN" rm -f "$name" >/dev/null || fail "Unable to remove $name"
    fi
  done
}

destroy() {
  check_resources
  remove_frontend
  if resource_exists container "$db" -a; then
    "$DOCKER_BIN" rm -f "$db" >/dev/null || fail "Unable to remove $db"
  fi
  if resource_exists network "$network"; then
    "$DOCKER_BIN" network rm "$network" >/dev/null || fail "Unable to remove $network"
  fi
  local name
  for name in "$pending" "$data"; do
    if resource_exists volume "$name"; then
      "$DOCKER_BIN" volume rm "$name" >/dev/null || fail "Unable to remove $name"
    fi
  done
  rm -rf -- "$RUN"
}

check_paths() {
  local path
  for path in config cache temp sessions env app-cache app-temp tls; do
    [ -d "$RUN/$path" ] && [ "$(realpath "$RUN/$path")" = "$RUN/$path" ] \
      || fail "Invalid instance directory: $path"
  done
  for path in owner env/app.env env/common.env env/php.args config/config.xml \
      tls/cert.pem tls/key.pem nginx.conf module.php; do
    [ -f "$RUN/$path" ] && [ "$(realpath "$RUN/$path")" = "$RUN/$path" ] \
      || fail "Invalid instance file: $path"
  done
  [ "$(< "$RUN/owner")" = "$token" ] || fail "Run owner marker does not match"
}

# For AI sessions PHP_BIN is the repository's Docker wrapper. Contributor
# sessions use the same container arguments directly through Docker.
php_run() {
  local -a args=()
  mapfile -t args < "$RUN/env/php.args"
  if [ -n "${PHP_BIN:-}" ]; then
    PHP_DOCKER_NETWORK= PHP_DOCKER_ARGS_FILE="$RUN/env/php.args" "$PHP_BIN" "$@"
  else
    "$DOCKER_BIN" run --rm --user "$(id -u):$(id -g)" "${args[@]}" \
      -w "$REPO" "$PHP_IMAGE" php "$@"
  fi
}

php_args() {
  {
    docker_args_for_binds "${app_binds[@]}"
    printf '%s\n' --pull=never --log-driver=none --network "$network" \
      --env-file "$RUN/env/common.env" -e HOME=/tmp -e TMPDIR="$RUN/temp" "$@"
  } > "$RUN/env/php.args"
}

php_ini=(
  -d display_errors=0 -d log_errors=0 -d zend.exception_ignore_args=1
  -d "session.save_path=$RUN/sessions" -d "upload_tmp_dir=$RUN/temp"
  -d "sys_temp_dir=$RUN/temp"
)

wait_for_db() {
  local attempt
  for ((attempt=0; attempt<60; attempt++)); do
    if "$DOCKER_BIN" exec "$db" sh -c \
        'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mysql -h 127.0.0.1 -uroot -e "SELECT 1"' \
        >/dev/null 2>&1; then
      return
    fi
    sleep 1
  done
  fail "MariaDB did not become ready"
}

provision() {
  mkdir -p "$RUN"/{config,cache,temp,sessions,env,app-cache,app-temp,tls}
  printf '%s\n' "$token" > "$RUN/owner"
  : > "$RUN/env/app.env"
  {
    printf 'CONFIG_PATH=%s/config\nCONFIG_FILE=%s/config/config.xml\nCACHE_PATH=%s/cache\n' "$RUN" "$RUN" "$RUN"
    printf 'LOG_FILE=/dev/null\nDEBUG=0\nSP_UI_UAT_HTTPS=1\nSP_UI_TOTP_PROVIDER=local\n'
    printf 'SP_UI_RUN_ROOT=%s\nSP_UI_RUN_ID=%s\nSP_UI_TEMP_ROOT=%s\n' "$RUN" "$token" "$(dirname "$RUN")"
    printf 'SP_UI_FIXTURE_FILE=%s/fixtures/e2e-fixture.json\n' "$UI"
    printf 'SP_UI_TOTP_ORIGIN=%s\nDATABASE_HOST=db\nDATABASE_NAME=%s\n' "$origin" "$database"
  } > "$RUN/env/common.env"
  local password
  password="$(openssl rand -hex 24)"
  printf 'MARIADB_ROOT_PASSWORD=%s\n' "$password" > "$RUN/env/db.env"
  {
    printf 'DATABASE_USER=root\nDATABASE_PASSWORD=%s\n' "$password"
    printf 'LANGUAGE=en_US\nINSTALL=1\nFORCE_INSTALL=1\nHOSTING_MODE=0\n'
    node -e '
      const admin = require(process.argv[1]).credentials.admin;
      for (const [key, value] of Object.entries({
        ADMIN_LOGIN: admin.login, ADMIN_PASSWORD: admin.password, MASTER_PASSWORD: admin.masterPassword,
      })) {
        if (typeof value !== "string" || !value || /[\r\n]/.test(value)) process.exit(1);
        process.stdout.write(key + "=" + value + "\n");
      }
    ' "$UI/fixtures/e2e-fixture.json"
  } > "$RUN/env/install.env"

  "$DOCKER_BIN" network create --label "$label" "$network" >/dev/null
  "$DOCKER_BIN" volume create --label "$label" "$data" >/dev/null
  totp_test_create_pending_volume "$DOCKER_BIN" "$pending" --label "$label"
  "$DOCKER_BIN" run -d --pull=never --log-driver=none --label "$label" --name "$db" \
    --network "$network" --network-alias db --env-file "$RUN/env/db.env" \
    --mount "type=volume,src=$data,dst=/var/lib/mysql" "$DB_IMAGE" >/dev/null
  wait_for_db
  php_args --env-file "$RUN/env/install.env"
  php_run "${php_ini[@]}" cli.php sp:install </dev/null >/dev/null 2>&1 \
    && [ -s "$RUN/config/config.xml" ] || fail "Synthetic installation failed"
  php_run "${php_ini[@]}" tests/ui/fixtures/seed.php --reset >/dev/null 2>&1 \
    || fail "Synthetic seed failed"
  php_run "${php_ini[@]}" tests/ui/fixtures/seed.php --verify >/dev/null 2>&1 \
    || fail "Synthetic seed verification failed"
  php_args
  php_run "${php_ini[@]}" tests/ui/fixtures/totp-auth.php 2>/dev/null \
    | grep -Fx 'Synthetic TOTP and HTTP authentication fixture ready' >/dev/null \
    || fail "Synthetic TOTP setup failed"
  rm -f -- "$RUN/env/install.env"
}

write_overlay() {
  totp_test_write_overlay "$REPO/app/modules/web/module.php" "$RUN/module.next" local
  mv -fT -- "$RUN/module.next" "$RUN/module.php"
}

start_frontend() {
  local attempt
  remove_frontend
  "$DOCKER_BIN" start "$db" >/dev/null
  wait_for_db
  [ ! -L "$RUN/module.next" ] || fail "Invalid overlay staging file"
  write_overlay
  php_args
  php_run "${php_ini[@]}" -l "$RUN/module.php" >/dev/null 2>&1 || fail "Invalid Web overlay"
  # Settings boot the CLI container and load configuration. Clear both caches
  # first, so that bootstrap also uses the current working tree.
  rm -rf -- "$RUN/cache/container"
  rm -f -- "$RUN/app-cache/config.cache"
  php_run "${php_ini[@]}" tests/ui/fixtures/totp-auth.php --settings-only 2>/dev/null \
    | grep -Fx 'HTTPS UAT settings ready' >/dev/null \
    || fail "Unable to apply isolated UAT settings"

  if ! openssl x509 -in "$RUN/tls/cert.pem" -noout -checkend 86400 >/dev/null 2>&1; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=127.0.0.1' \
      -addext 'subjectAltName=IP:127.0.0.1' -keyout "$RUN/tls/key.pem" \
      -out "$RUN/tls/cert.pem" >/dev/null 2>&1 || fail "TLS certificate generation failed"
  fi
  php_args -d --name "$web" --label "$label" --network-alias web -e SYSPASS_TOTP_SELF_ENROLLMENT_ENABLED=1 \
    -v "${web_binds[-1]}" --mount "$(totp_test_pending_mount "$pending")" \
    "${TOTP_TEST_PENDING_LIMITS[@]}"
  php_run "${php_ini[@]}" -S 0.0.0.0:8080 -t "$REPO" "$UI/server/router.php" >/dev/null 2>&1 \
    || fail "Web backend failed to start (check Docker tmpfs noswap support)"
  local -a binds
  mapfile -t binds < <(docker_args_for_binds "${proxy_binds[@]}")
  "$DOCKER_BIN" run -d --pull=never --log-driver=none --label "$label" --name "$proxy" \
    --network "$network" -p "127.0.0.1:$port:8443" "${binds[@]}" "$PROXY_IMAGE" >/dev/null
  check_resources

  for ((attempt=0; attempt<30; attempt++)); do
    if curl --noproxy '*' --cacert "$RUN/tls/cert.pem" --max-time 2 -fsS \
      "$origin/index.php?r=login/index" 2>/dev/null | grep 'id="box-login"' >/dev/null; then
      return
    fi
    sleep 1
  done
  fail "HTTPS sign-in page did not become ready"
}

write_proxy_config() {
  cat > "$RUN/nginx.conf" <<'NGINX'
error_log /dev/null;
events {}
http {
    access_log off;
    server {
        listen 8443 ssl;
        ssl_certificate /tls/cert.pem;
        ssl_certificate_key /tls/key.pem;
        location / {
            proxy_pass http://web:8080;
            proxy_set_header Host $http_host;
            proxy_set_header X-Forwarded-Proto https;
            proxy_set_header Authorization "";
        }
    }
}
NGINX
}

cleanup_on_exit() {
  local status=$?
  trap - EXIT
  if [ "$action" = --verify ] || [ "$status" -ne 0 ]; then
    (destroy) || { printf 'UAT cleanup failed for %s\n' "$RUN" >&2; exit 1; }
  fi
  exit "$status"
}

check_resources
trap 'exit 130' INT
trap 'exit 143' TERM
case "$action" in
  create|--verify)
    trap cleanup_on_exit EXIT
    provision
    write_proxy_config
    touch "$RUN/tls/"{cert,key}.pem
    start_frontend
    if [ "$action" = --verify ]; then
      printf '%s\n' "$origin" > "$RUN/verify-origin"
      env -u DEBUG -u PWDEBUG PLAYWRIGHT_BROWSERS_PATH="${PLAYWRIGHT_BROWSERS_PATH:-$UI/.browsers}" \
        node "$UI/uat-verify.cjs" "$RUN"
    fi
    ;;
  --start|--refresh)
    check_paths
    resource_exists network "$network" && resource_exists volume "$data" \
      && resource_exists volume "$pending" && resource_exists container "$db" -a \
      || fail "Retained Docker resources are missing"
    trap 'status=$?; if [ "$status" -ne 0 ]; then (check_resources; remove_frontend); fi' EXIT
    start_frontend
    ;;
  --stop)
    remove_frontend
    if resource_exists container "$db" -a; then
      "$DOCKER_BIN" stop "$db" >/dev/null
    fi
    printf 'UAT stopped. Run root: %s\n' "$RUN"
    ;;
  --down)
    destroy
    printf 'UAT instance and its data removed.\n'
    ;;
esac

if [[ "$action" = create || "$action" = --start || "$action" = --refresh ]]; then
  printf 'UAT origin: %s\nRun root: %s\nCertificate: %s/tls/cert.pem\n' "$origin" "$RUN" "$RUN"
fi
