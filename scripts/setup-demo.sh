#!/usr/bin/env bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
#
# Build and provision the Docker-based sysPass demo from this checkout.
#
# The stack is defined in build/docker-compose-demo.yml and uses a dedicated
# MariaDB container and volume. A fresh database is installed with the sysPass
# CLI (sp:install). Setup also provisions SQL and LDAP demo fixtures unless
# --no-fixtures is selected.
# Nginx serves HTTPS with a locally generated certificate.
#
# Usage:
#   scripts/setup-demo.sh [--start [--xdebug]|--stop|--down]
#   scripts/setup-demo.sh [--build-image] [--reset|--installer [--backup-config]] [--no-fixtures] [--xdebug]
#
#   --start         Start the existing Compose stack.
#   --stop          Stop the Compose stack without removing its containers.
#   --down          Remove the stack and delete its MariaDB and LDAP volumes.
#   --build-image   Rebuild the PHP image with make -C scripts/docker build.
#   --reset         Drop and recreate the application database (destructive).
#   --installer     Start the Web Installer with a fresh database name.
#   --backup-config Back up config.xml before starting the Web Installer.
#   --no-fixtures   Skip demo fixture loading and LDAP provisioning.
#   --xdebug        Enable request-triggered Xdebug for the Web and API demo.
#
# Environment overrides:
#   COMPOSE_FILE, PHP_IMAGE, APP_PORT, APP_URL, MAILPIT_PORT, APP_CONTAINER_NAME,
#   DB_CONTAINER_NAME, DB_NAME, DB_USER, DB_PASS,
#   ADMIN_LOGIN, ADMIN_PASSWORD, MASTER_PASSWORD, APP_DEBUG,
#   APP_SESSION_TIMEOUT, APP_UID, APP_GID, REPO_ROOT, DEMO_XDEBUG_SERVER

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPOSE_FILE="${COMPOSE_FILE:-$ROOT/build/docker-compose-demo.yml}"
PHP_IMAGE="${PHP_IMAGE:-php-testing-composer:latest}"
APP_CONTAINER_NAME="${APP_CONTAINER_NAME:-syspass-uw-app}"
DB_CONTAINER_NAME="${DB_CONTAINER_NAME:-syspass-uw-db}"
APP_PORT="${APP_PORT:-8080}"
MAILPIT_PORT="${MAILPIT_PORT:-8025}"
APP_URL="${APP_URL:-https://localhost:$APP_PORT}"
APP_URL="${APP_URL%/}"
DB_NAME="${DB_NAME:-syspass}"
DB_USER="${DB_USER:-root}"
DB_PASS="${DB_PASS:-syspass}"
ADMIN_LOGIN="${ADMIN_LOGIN:-admin}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-admin123}"
MASTER_PASSWORD="${MASTER_PASSWORD:-12345678900}"
APP_DEBUG="${APP_DEBUG:-0}"
APP_SESSION_TIMEOUT="${APP_SESSION_TIMEOUT:-300}"
APP_UID="${APP_UID:-$(id -u)}"
APP_GID="${APP_GID:-$(id -g)}"
REPO_ROOT="${REPO_ROOT:-$ROOT}"
TLS_DIR="$REPO_ROOT/app/config/demo-tls"
DOCKER="${DOCKER_BIN:-docker}"

export COMPOSE_FILE PHP_IMAGE APP_CONTAINER_NAME DB_CONTAINER_NAME
export APP_PORT APP_URL MAILPIT_PORT DB_NAME DB_PASS APP_UID APP_GID REPO_ROOT

BUILD_IMAGE=0
RESET_DB=0
WEB_INSTALLER=0
BACKUP_CONFIG=0
LOAD_FIXTURES=1
ENABLE_XDEBUG=0
ACTION=setup

usage() {
  cat <<'EOF'
Build and provision the Docker-based sysPass demo from this checkout.

The stack is defined in build/docker-compose-demo.yml and uses a dedicated
MariaDB container and volume. A fresh database is installed with the sysPass
CLI (sp:install). Setup also provisions SQL and LDAP demo fixtures unless
--no-fixtures is selected.
The standard stack captures demo email in Mailpit on http://127.0.0.1:8025.

The demo serves HTTPS with a locally generated certificate for localhost and
127.0.0.1. OpenSSL is required for setup. Use the printed certificate to trust
the instance in local clients.

Usage:
  scripts/setup-demo.sh [--start [--xdebug]|--stop|--down]
  scripts/setup-demo.sh [--build-image] [--reset|--installer [--backup-config]] [--no-fixtures] [--xdebug]

  --start         Start the existing Compose stack.
  --stop          Stop the Compose stack without removing its containers.
  --down          Remove the stack and delete its MariaDB and LDAP volumes.
  --build-image   Rebuild the PHP image with make -C scripts/docker build.
  --reset         Drop and recreate the application database (destructive).
  --installer     Start the Web Installer with a fresh database name.
  --backup-config Back up config.xml before starting the Web Installer.
  --no-fixtures   Skip demo fixture loading and LDAP provisioning.
  --xdebug        Enable request-triggered Xdebug for the Web and API demo.
                  With --start, recreate only the existing demo's PHP services.

Environment overrides:
  COMPOSE_FILE, PHP_IMAGE, APP_PORT, APP_URL, MAILPIT_PORT, APP_CONTAINER_NAME,
  DB_CONTAINER_NAME, DB_NAME, DB_USER, DB_PASS,
  ADMIN_LOGIN, ADMIN_PASSWORD, MASTER_PASSWORD, APP_DEBUG,
  APP_SESSION_TIMEOUT, APP_UID, APP_GID, REPO_ROOT
  DEMO_XDEBUG_SERVER  PhpStorm server name for --xdebug (default: sysPass Demo).
EOF
}

while [ "$#" -gt 0 ]; do
  case "$1" in
    --start)
      if [ "$ACTION" != setup ]; then
        echo "Choose only one lifecycle action: --start, --stop, or --down" >&2
        exit 2
      fi
      ACTION=start
      ;;
    --stop)
      if [ "$ACTION" != setup ]; then
        echo "Choose only one lifecycle action: --start, --stop, or --down" >&2
        exit 2
      fi
      ACTION=stop
      ;;
    --down)
      if [ "$ACTION" != setup ]; then
        echo "Choose only one lifecycle action: --start, --stop, or --down" >&2
        exit 2
      fi
      ACTION=down
      ;;
    --build-image)
      BUILD_IMAGE=1
      ;;
    --reset)
      RESET_DB=1
      ;;
    --installer)
      WEB_INSTALLER=1
      ;;
    --backup-config)
      BACKUP_CONFIG=1
      ;;
    --no-fixtures)
      LOAD_FIXTURES=0
      ;;
    --xdebug)
      ENABLE_XDEBUG=1
      ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      echo "Unknown option: $1" >&2
      usage >&2
      exit 2
      ;;
  esac
  shift
done

if [ "$BACKUP_CONFIG" -eq 1 ] && [ "$WEB_INSTALLER" -eq 0 ]; then
  echo "--backup-config requires --installer" >&2
  exit 2
fi

if [ "$ACTION" != setup ] && { [ "$BUILD_IMAGE" -eq 1 ] || [ "$RESET_DB" -eq 1 ] || [ "$WEB_INSTALLER" -eq 1 ] || [ "$LOAD_FIXTURES" -eq 0 ]; }; then
  echo "Lifecycle actions cannot be combined with setup options" >&2
  exit 2
fi

if [ "$ENABLE_XDEBUG" -eq 1 ] && { [ "$ACTION" = stop ] || [ "$ACTION" = down ]; }; then
  echo "--xdebug cannot be combined with --stop or --down" >&2
  exit 2
fi

if [ "$WEB_INSTALLER" -eq 1 ] && [ "$RESET_DB" -eq 1 ]; then
  echo "--installer requires a fresh database name and cannot be combined with --reset" >&2
  exit 2
fi

if [ "$ENABLE_XDEBUG" -eq 1 ]; then
  export XDEBUG_MODE=debug
  # A nonempty XDEBUG_CONFIG can trigger debugging in the image's Composer entrypoint.
  export XDEBUG_CONFIG=
  export DEMO_PHP_IDE_CONFIG="serverName=${DEMO_XDEBUG_SERVER:-sysPass Demo}"
fi

if "$DOCKER" compose version >/dev/null 2>&1; then
  COMPOSE=("$DOCKER" compose)
elif command -v docker-compose >/dev/null 2>&1; then
  COMPOSE=(docker-compose)
else
  echo "Docker Compose is required (docker compose or docker-compose)" >&2
  exit 1
fi

compose() {
  "${COMPOSE[@]}" -f "$COMPOSE_FILE" "$@"
}

compose config >/dev/null

if [ "$ACTION" = start ]; then
  if [ "$ENABLE_XDEBUG" -eq 1 ]; then
    compose up -d --force-recreate --no-deps --no-build --pull never app api
  fi
  compose start
  echo "sysPass demo stack started"
  exit 0
fi

if [ "$ACTION" = stop ]; then
  compose stop
  echo "sysPass demo stack stopped"
  exit 0
fi

if [ "$ACTION" = down ]; then
  compose down --volumes
  echo "sysPass demo stack and volumes removed"
  exit 0
fi

COMPOSE_SERVICES="$(compose config --services)"
DEMO_MAILPIT=0
if grep -Fxq mailpit <<< "$COMPOSE_SERVICES"; then
  DEMO_MAILPIT=1
fi

if [[ ! "$DB_NAME" =~ ^[A-Za-z0-9_]+$ ]]; then
  echo "DB_NAME may only contain letters, digits, and underscores" >&2
  exit 1
fi

if [ -z "$DB_PASS" ]; then
  echo "DB_PASS must not be empty" >&2
  exit 1
fi

if [[ ! "$APP_PORT" =~ ^[0-9]+$ ]]; then
  echo "APP_PORT must be a number" >&2
  exit 1
fi

if [[ "$APP_URL" != https://* ]]; then
  echo "APP_URL must use https:// for the demo" >&2
  exit 1
fi

if ! command -v openssl >/dev/null 2>&1; then
  echo "OpenSSL is required to provision the demo TLS certificate" >&2
  exit 1
fi

for file in \
  "$COMPOSE_FILE" \
  "$ROOT/tests/res/config/config.xml" \
  "$ROOT/schemas/dbstructure.sql" \
  "$ROOT/tests/res/datasets/truncate.sql" \
  "$ROOT/tests/res/datasets/syspass.sql" \
  "$ROOT/scripts/configure-demo.php"; do
  if [ ! -f "$file" ]; then
    echo "Required file not found: $file" >&2
    exit 1
  fi
done

build_image() {
  local docker_dir

  docker_dir="$(cd "$(dirname "$DOCKER")" && pwd)"

  if [ "$docker_dir" != "$(pwd)" ]; then
    PATH="$docker_dir:$PATH" make -C "$ROOT/scripts/docker" build
  else
    make -C "$ROOT/scripts/docker" build
  fi
}

if [ "$BUILD_IMAGE" -eq 1 ] || ! "$DOCKER" image inspect "$PHP_IMAGE" >/dev/null 2>&1; then
  if [ "$BUILD_IMAGE" -eq 1 ]; then
    echo "Building PHP image: $PHP_IMAGE"
    build_image

    if ! "$DOCKER" image inspect "$PHP_IMAGE" >/dev/null 2>&1; then
      echo "Image $PHP_IMAGE was not built; adjust PHP_IMAGE or build it manually" >&2
      exit 1
    fi
  else
    echo "PHP image not found: $PHP_IMAGE" >&2
    echo "Run with --build-image, or build it with: make -C scripts/docker build" >&2
    exit 1
  fi
fi

if [ ! -f "$ROOT/vendor/autoload.php" ]; then
  echo "Installing Composer dependencies"
  "$DOCKER" run --rm \
    --user "$APP_UID:$APP_GID" \
    -e HOME=/tmp \
    -v "$REPO_ROOT:/repo" \
    -w /repo \
    --entrypoint composer \
    "$PHP_IMAGE" install --no-interaction --no-progress
fi

for owned in "$ROOT/app/config/key.pem" "$ROOT/app/config/pubkey.pem" "$ROOT/app/config/syspass.log"; do
  if [ -e "$owned" ] && [ "$(stat -c '%u:%g' "$owned")" != "$APP_UID:$APP_GID" ]; then
    echo "$owned is not owned by $APP_UID:$APP_GID; fix with: sudo chown $APP_UID:$APP_GID \"$owned\"" >&2
    exit 1
  fi
done

prepare_tls() (
  umask 077
  mkdir -p "$TLS_DIR"
  local staging
  staging="$(mktemp -d "$TLS_DIR/.new.XXXXXX")"
  trap 'rm -f -- "$staging/cert.pem" "$staging/key.pem" "$staging/server.pem"; rmdir -- "$staging"' EXIT

  if ! openssl x509 -in "$TLS_DIR/server.pem" -noout -checkend 86400 >/dev/null 2>&1; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 365 -subj '/CN=localhost' \
      -addext 'subjectAltName=DNS:localhost,IP:127.0.0.1' \
      -keyout "$staging/key.pem" -out "$staging/cert.pem"
    cat "$staging/cert.pem" "$staging/key.pem" > "$staging/server.pem"
    mv -f -- "$staging/server.pem" "$TLS_DIR/server.pem"
  fi

  openssl x509 -in "$TLS_DIR/server.pem" -out "$staging/cert.pem"
  mv -f -- "$staging/cert.pem" "$TLS_DIR/cert.pem"
)

prepare_tls

if [ ! -e "$REPO_ROOT/.env" ]; then
  (umask 077; set -o noclobber; : > "$REPO_ROOT/.env")
fi

if [ "$RESET_DB" -eq 1 ]; then
  echo "WARNING: dropping database '$DB_NAME' (--reset)"
  compose stop app >/dev/null 2>&1 || true
fi

compose up -d db

printf 'Waiting for database'
DB_READY=0
for _ in $(seq 1 60); do
  if "$DOCKER" exec "$DB_CONTAINER_NAME" \
    mysqladmin ping -h 127.0.0.1 -u"$DB_USER" -p"$DB_PASS" --silent >/dev/null 2>&1; then
    DB_READY=1
    break
  fi
  printf '.'
  sleep 1
done

if [ "$DB_READY" -ne 1 ]; then
  echo
  echo "Database did not become ready" >&2
  compose logs --tail=50 db
  exit 1
fi
echo " ready"

mysql_exec() {
  local database="$1"
  shift
  "$DOCKER" exec -i -e MYSQL_PWD="$DB_PASS" "$DB_CONTAINER_NAME" \
    mysql -u"$DB_USER" "$database" "$@"
}

if [ "$WEB_INSTALLER" -eq 1 ]; then
  DATABASE_EXISTS="$(mysql_exec information_schema -N -B \
    -e "SELECT COUNT(*) FROM SCHEMATA WHERE SCHEMA_NAME = '$DB_NAME'")"
  if [ "$DATABASE_EXISTS" != 0 ]; then
    echo "Database '$DB_NAME' already exists. Choose an unused DB_NAME for the Web Installer." >&2
    exit 1
  fi

  CONFIG_FILE="$REPO_ROOT/app/config/config.xml"
  if [ -e "$CONFIG_FILE" ] || [ -L "$CONFIG_FILE" ]; then
    if [ "$BACKUP_CONFIG" -eq 1 ]; then
      if [ ! -f "$CONFIG_FILE" ]; then
        echo "Cannot back up a config.xml that does not resolve to a regular file." >&2
        exit 1
      fi
      CONFIG_BACKUP="$(mktemp "$CONFIG_FILE.backup.XXXXXXXX")"
      if ! cp -- "$CONFIG_FILE" "$CONFIG_BACKUP" || ! cmp -s -- "$CONFIG_FILE" "$CONFIG_BACKUP"; then
        rm -f -- "$CONFIG_BACKUP"
        echo "Could not back up config.xml. Existing configuration was kept." >&2
        exit 1
      fi
      printf 'Backed up config.xml to %s\n' "$CONFIG_BACKUP"
      rm -- "$CONFIG_FILE"
    elif ! compose run --rm -T --no-deps --entrypoint php app -r '
      $config = simplexml_load_file("app/config/config.xml");
      exit($config !== false && $config->getName() === "config"
          && filter_var((string)$config->installed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false
          ? 0 : 1);
    ' < /dev/null; then
      echo "The Web Installer requires an uninstalled checkout. Existing configuration was kept." >&2
      echo "After removing the demo volumes, use --installer --backup-config to start fresh here." >&2
      exit 1
    fi
  fi
fi

mkdir -p "$ROOT/app/config" "$ROOT/app/cache"
rm -rf "$ROOT/app/cache/container"
rm -f "$ROOT/app/cache/actions.cache" "$ROOT/app/cache/config.cache" "$ROOT/app/cache/colors.cache"

if [ "$WEB_INSTALLER" -eq 0 ]; then
  if [ "$RESET_DB" -eq 1 ]; then
    "$DOCKER" exec -e MYSQL_PWD="$DB_PASS" "$DB_CONTAINER_NAME" \
      mysql -u"$DB_USER" \
      -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  else
    "$DOCKER" exec -e MYSQL_PWD="$DB_PASS" "$DB_CONTAINER_NAME" \
      mysql -u"$DB_USER" \
      -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  fi

  TABLE_COUNT="$("$DOCKER" exec -e MYSQL_PWD="$DB_PASS" "$DB_CONTAINER_NAME" \
    mysql -N -B -u"$DB_USER" \
    -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DB_NAME' AND table_name = 'Config'")"

  if [ "$RESET_DB" -eq 1 ] || [ "$TABLE_COUNT" = "0" ]; then
    echo "Installing sysPass with the CLI"
    cp "$ROOT/tests/res/config/config.xml" "$ROOT/app/config/config.xml"
    chmod 0640 "$ROOT/app/config/config.xml"

    compose run --rm -T --no-deps --remove-orphans \
      -e ADMIN_LOGIN="$ADMIN_LOGIN" \
      -e ADMIN_PASSWORD="$ADMIN_PASSWORD" \
      -e DATABASE_HOST=db \
      -e DATABASE_NAME="$DB_NAME" \
      -e DATABASE_USER="$DB_USER" \
      -e DATABASE_PASSWORD="$DB_PASS" \
      -e MASTER_PASSWORD="$MASTER_PASSWORD" \
      -e LANGUAGE=en_US \
      -e HOSTING_MODE=1 \
      -e FORCE_INSTALL=1 \
      -e INSTALL=1 \
      --entrypoint php \
      app -d display_errors=0 -d log_errors=1 cli.php sp:install --no-ansi --no-interaction < /dev/null

    SCHEMA_TABLE_COUNT="$("$DOCKER" exec -e MYSQL_PWD="$DB_PASS" "$DB_CONTAINER_NAME" \
      mysql -N -B -u"$DB_USER" \
      -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$DB_NAME' AND table_name IN ('Account', 'Config')")"

    if [ "$SCHEMA_TABLE_COUNT" != "2" ]; then
      echo "Installation did not create the required schema in database '$DB_NAME'" >&2
      exit 1
    fi

    if [ "$LOAD_FIXTURES" -eq 1 ]; then
      echo "Loading demo fixtures"
      mysql_exec "$DB_NAME" < "$ROOT/tests/res/datasets/truncate.sql"
      mysql_exec "$DB_NAME" < "$ROOT/tests/res/datasets/syspass.sql"
      # The fixture admin's serialized preferences specify Spanish. Both locale
      # strings have the same length, so the serialized string length stays valid.
      mysql_exec "$DB_NAME" -e "UPDATE \`User\` SET preferences = REPLACE(preferences, 0x733a353a2265735f4553223b, 0x733a353a22656e5f5553223b) WHERE id = 1" < /dev/null
    fi
  else
    echo "Database already provisioned; keeping existing data (use --reset to recreate)"
  fi
fi

if [ "$LOAD_FIXTURES" -eq 1 ]; then
  compose up -d ldap
  printf 'Waiting for LDAP fixtures'
  LDAP_READY=0
  for _ in $(seq 1 60); do
    if compose exec -T ldap ldapsearch -x -LLL -l 2 -o nettimeout=2 \
      -H ldap://127.0.0.1 -D 'cn=demo-reader,dc=demo,dc=example,dc=test' \
      -w synthetic-demo-directory-reader -b 'cn=syspass-demo,dc=demo,dc=example,dc=test' \
      -s base '(objectClass=groupOfNames)' member 2>/dev/null \
      | grep -Fx 'member: uid=ldap-demo,ou=people,dc=demo,dc=example,dc=test' >/dev/null; then
      LDAP_READY=1
      break
    fi
    printf '.'
    sleep 1
  done
  if [ "$LDAP_READY" -ne 1 ]; then
    printf '\nLDAP fixtures did not become ready\n' >&2
    compose logs --tail=30 ldap
    exit 1
  fi
  echo " ready"
fi

if [ "$WEB_INSTALLER" -eq 0 ]; then
  echo "Writing application config and credentials"
  rm -f "$ROOT/app/cache/colors.cache"
  compose run --rm -T --no-deps \
    -e APP_URL="$APP_URL" \
    -e APP_DB_HOST=db \
    -e APP_DB_PORT=3306 \
    -e APP_DB_NAME="$DB_NAME" \
    -e APP_DB_USER="$DB_USER" \
    -e APP_DB_PASS="$DB_PASS" \
    -e ADMIN_LOGIN="$ADMIN_LOGIN" \
    -e ADMIN_PASSWORD="$ADMIN_PASSWORD" \
    -e MASTER_PASSWORD="$MASTER_PASSWORD" \
    -e APP_DEBUG="$APP_DEBUG" \
    -e APP_SESSION_TIMEOUT="$APP_SESSION_TIMEOUT" \
    -e APP_DEMO_LDAP="$LOAD_FIXTURES" \
    -e APP_DEMO_MAILPIT="$DEMO_MAILPIT" \
    --entrypoint php \
    app scripts/configure-demo.php < /dev/null
fi

compose up -d --force-recreate app api web

if [ "$WEB_INSTALLER" -eq 1 ]; then
  READY_URL="$APP_URL/index.php?r=install/index"
else
  READY_URL="$APP_URL/index.php?r=login"
fi

printf 'Waiting for sysPass'
APP_READY=0
for _ in $(seq 1 30); do
  RESPONSE="$(curl --cacert "$TLS_DIR/cert.pem" --max-time 5 \
    -sS -w $'\n%{http_code}' "$READY_URL" 2>/dev/null || true)"
  if [[ "${RESPONSE##*$'\n'}" = 200 ]] &&
    { [ "$WEB_INSTALLER" -eq 0 ] || [[ "$RESPONSE" == *'id="frmInstall"'* ]]; }; then
    APP_READY=1
    break
  fi
  printf '.'
  sleep 1
done

if [ "$APP_READY" -ne 1 ]; then
  echo
  echo "sysPass did not respond at $APP_URL" >&2
  compose logs --tail=50 app
  exit 1
fi
echo " ready"

if [ "$WEB_INSTALLER" -eq 1 ]; then
  printf '\nThe sysPass Web Installer is ready.\n  URL:             %s\n' "$READY_URL"
  printf 'Choose the sysPass admin and master passwords in the installer. Leave Hosting Mode unchecked.\n'
else
  printf '\nsysPass is ready.\n  URL:             %s\n' "$APP_URL"
  printf '  Admin:           %s / %s\n  Master password: %s\n' "$ADMIN_LOGIN" "$ADMIN_PASSWORD" "$MASTER_PASSWORD"
fi
cat <<EOF
  TLS certificate: $TLS_DIR/cert.pem

Database connection
  Host:            db
  Port:            3306
  Database name:   $DB_NAME
  User:            $DB_USER
  Password:        $DB_PASS
EOF

if [ "$DEMO_MAILPIT" -eq 1 ]; then
  printf '\nMailpit inbox:    http://127.0.0.1:%s\n' "$MAILPIT_PORT"
fi

if [ "$LOAD_FIXTURES" -eq 1 ]; then
  cat <<'EOF'

LDAP connection
  Server:          ldap
  Port:            389
  Type:            OpenLDAP (StartTLS off on the private demo network)
  Base DN:         dc=demo,dc=example,dc=test
  Group DN:        cn=syspass-demo,dc=demo,dc=example,dc=test
  Bind DN:         cn=demo-reader,dc=demo,dc=example,dc=test
  Bind password:   synthetic-demo-directory-reader
  LDAP sign-in:    ldap-demo / synthetic-ldap-demo
                   ldap-guest / synthetic-ldap-guest
EOF
fi

cat <<EOF

Stop the stack:
  $0 --stop

Remove the stack and permanently delete its MariaDB and LDAP data:
  $0 --down

Remove sysPass development Docker resources, including the demo database volume:
  scripts/cleanup-docker.sh

Start the stack again:
  $0 --start

Recreate the database and fixtures:
  $0 --reset
EOF
