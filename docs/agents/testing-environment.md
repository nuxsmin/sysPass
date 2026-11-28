<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Testing environment

Use this setup for database-backed PHPUnit troubleshooting. It creates a disposable database containing synthetic fixtures; fixture loading truncates tables. Never point it at a developer or production database. Run database suites and UI smoke sequentially: concurrent runs can interfere through shared runtime paths.

AI sessions must first source `.ai-cli/env.sh` and follow `.ai-cli/README.md` and `AGENTS.md`. Docker container creation, execution and removal require explicit human approval; the PHP wrapper's ephemeral container is the documented exception. Building the PHP image also requires approval. The commands below use the wrappers and `ai-run` so they work in the configured agent environment.

## Prerequisites

- Docker, the `php-testing-composer:latest` image, the `mariadb:10.3` image, and installed Composer dependencies in `vendor/`. See `.ai-cli/README.md` for the PHP image and `docs/agents/linting.md` for dependencies.
- Port `127.0.0.1:3306` available. The fixture loader invokes the MariaDB client without passing `DB_PORT`, so a different published port will not work for fixture reloads.
- For UI smoke, install the Node dependencies, generated assets and Playwright Chromium as described in [UI smoke suite](ui-smoke-suite.md). Its runner owns and cleans up its own containers; it does not use the database below.

## Start a disposable database

After approval, from the repository root, check that the name `syspass-test-db` is unused. If it is already in use, choose a different name and substitute it consistently below; do not reuse or stop the existing container. Record the container ID printed by the successful `run` command. If creation fails, stop here and do not run the schema or cleanup commands against that name.

```bash
source .ai-cli/env.sh
export MARIADB_ROOT_PASSWORD=synthetic-test-only
.ai-cli/bin/ai-run -- "$DOCKER_BIN" run -d --rm --name syspass-test-db \
  -e MARIADB_ROOT_PASSWORD -e MARIADB_DATABASE=syspass \
  -p 127.0.0.1:3306:3306 mariadb:10.3
```

Wait until the container reports it is ready with `.ai-cli/command-templates/docker-read.sh logs syspass-test-db`. If it exits or the port is occupied, inspect the error and resolve it before proceeding. Load the schema once into this new database:

```bash
.ai-cli/bin/ai-run -- "$DOCKER_BIN" exec -i syspass-test-db sh -c \
  'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mysql -uroot syspass' < schemas/dbstructure.sql
export PHP_DOCKER_NETWORK=host DB_SERVER=127.0.0.1 DB_PORT=3306
export DB_NAME=syspass DB_USER=root DB_PASS="$MARIADB_ROOT_PASSWORD"
```

The host network setting connects the PHP container to the published local port on Linux; other Docker platforms may require a different host address. The database container is disposable and must be used only for tests.

## Reproduce and verify

Run the smallest failing test first, then the relevant suite. For example:

```bash
.ai-cli/bin/ai-run --timeout 300 -- "$PHP_BIN" vendor/bin/phpunit -c tests/phpunit.xml \
  --no-coverage tests/SP/Modules/Api/AccountBoundaryTest.php
.ai-cli/bin/ai-run --timeout 900 -- "$PHP_BIN" vendor/bin/phpunit -c tests/phpunit.xml \
  --no-coverage --group integration --testsuite modules
```

For CI-aligned PHPStan and PHPCS checks, follow [Static analysis and formatting](linting.md). For the isolated browser suite, with the required explicit approval, run `TESTS_UI_ENABLED=true .ai-cli/bin/ai-run --timeout 1800 -- ./scripts/ui-smoke.sh`. The runner verifies its synthetic fixture twice before starting browser tests and retains sanitized summaries on failure.

If a fixture reset hangs, inspect `docker-read.sh logs syspass-test-db` and the database process list in the disposable container. A timed-out PHP wrapper can leave its container running and holding locks; inspect Docker containers and stop only the container belonging to that test run. Do not retry against an unknown database.

## Clean up

After testing, stop the container only if this session successfully created it and its ID still matches the ID recorded above. If ownership is uncertain, inspect it and leave it running. Then clear the test connection settings:

```bash
.ai-cli/bin/ai-run -- "$DOCKER_BIN" stop syspass-test-db
unset PHP_DOCKER_NETWORK DB_SERVER DB_PORT DB_NAME DB_USER DB_PASS MARIADB_ROOT_PASSWORD
```

The `--rm` container is removed on stop. Preserve unrelated containers, volumes, worktree changes and runtime files.

## Live LDAP provider tests

`tests/SP/Domain/Auth/Providers/Ldap/LdapLiveConnectionTest.php` exercises the
LDAP connection and standard provider against a disposable OpenLDAP directory.
It binds as a synthetic administrator, creates a synthetic user, checks valid
and invalid passwords, and deletes that user. These checks do not exercise Web
login, browser authentication, or TOTP. The separate LDAPS test below checks TLS.
Never point these tests at a real directory.

### Synthetic directory fixtures

The fixtures are defined in the live test files; no LDIF import or external
account is needed. OpenLDAP creates the base directory and administrator at
startup. The provider test creates and deletes its user within the test.

| Fixture | Value | Purpose |
| --- | --- | --- |
| Base DN | `dc=example,dc=test` | Search base for the synthetic directory. |
| Administrator DN | `cn=admin,dc=example,dc=test` | Test-only bind account used to prepare and inspect the directory. |
| Administrator password | `synthetic-only` | Test-only password; it is public and hard-coded in the tests. |
| User DN | `uid=synthetic-user,dc=example,dc=test` | Temporary entry added and removed by the provider test. |
| User attributes | `objectClass: inetOrgPerson`, `uid: synthetic-user`, `cn: Synthetic User`, `sn: User` | Entry searched by the standard LDAP provider. |
| User password | `synthetic-user-password` | Exercises successful authentication; `wrong-synthetic-password` exercises denial. |
| Plain LDAP | `127.0.0.1:1389` | Loopback-only listener for the provider tests. |
| LDAPS | `127.0.0.1:1636` | Separate loopback-only listener for the TLS test. |

The LDAPS fixture uses a fresh self-signed certificate generated locally with
`DNS:localhost` and `IP:127.0.0.1` subject alternative names. Its private key
is runtime-only; no private key or certificate needs to be checked into the
repository. The positive test trusts this certificate and the negative test uses
the PHP image's system CA bundle, which must not trust it. Each TLS test runs in
a separate process to keep libldap's global TLS options isolated.

The following setup is for Linux Docker with host networking. It requires
installed Composer dependencies, the project's `php-testing-composer:latest`
image with the LDAP extension, and a free `127.0.0.1:1389` port. Build the PHP
image as described in `.ai-cli/README.md` if it is unavailable. AI sessions must
obtain explicit approval before building an image, pulling the LDAP image, or
creating and removing the LDAP container.

From the repository root, check that `syspass-test-ldap` is unused; choose
another name if necessary. Pull the pinned test image if it is not present, then
start a fresh container. The fixed credentials below are public synthetic test
fixtures and must never be used for a real installation. Record the container ID
printed by the successful run. If creation fails, stop and do not run the tests
or cleanup against that name.

```bash
source .ai-cli/env.sh
.ai-cli/bin/ai-run -- "$DOCKER_BIN" pull osixia/openldap:1.5.0
export LDAP_ORGANISATION='Example Test' LDAP_DOMAIN=example.test
export LDAP_ADMIN_PASSWORD=synthetic-only LDAP_TLS=false
.ai-cli/bin/ai-run -- "$DOCKER_BIN" run -d --rm --name syspass-test-ldap \
  -e LDAP_ORGANISATION -e LDAP_DOMAIN -e LDAP_ADMIN_PASSWORD -e LDAP_TLS \
  -p 127.0.0.1:1389:389 osixia/openldap:1.5.0
```

Wait for `slapd starting` in the output of
`.ai-cli/command-templates/docker-read.sh logs syspass-test-ldap`. If the server exits or the port is occupied, resolve that
before continuing; do not reuse another directory. The test guard uses the two
`DB_*` variables as an explicit opt-in; this suite does not need a database.
The PHP wrapper forwards these variables and joins the host network so its
container can reach the loopback port.

```bash
export PHP_DOCKER_NETWORK=host DB_SERVER=127.0.0.1
export DB_NAME=syspass_ldap_synthetic_test
.ai-cli/bin/ai-run --timeout 120 -- "$PHP_BIN" vendor/bin/phpunit \
  -c tests/phpunit.xml --no-coverage --fail-on-skipped --fail-on-warning \
  tests/SP/Domain/Auth/Providers/Ldap/LdapLiveConnectionTest.php \
  tests/SP/Domain/Auth/Providers/Ldap/LdapConnectionTest.php \
  tests/SP/Domain/Auth/Providers/Ldap/LdapAuthTest.php
```

The live test should run four cases: a direct bind, connections using both a
bare host and an `ldap://` URL with port 1389, and provider authentication
with accepted and rejected credentials. PHPUnit notices may be reported;
`--fail-on-skipped` ensures a missing opt-in cannot be mistaken for a live pass.
If the user-add case reports an existing entry, do not delete it from an unknown
server: stop the run and confirm that the listener and container are disposable.

Afterward, inspect the container and compare its ID with the recorded ID. Stop
only the container created for this run; `--rm` removes it. If ownership is
uncertain, leave it running. Clear the test environment when finished.

```bash
.ai-cli/bin/ai-run -- .ai-cli/command-templates/docker-read.sh inspect syspass-test-ldap --format '{{.Id}}'
.ai-cli/bin/ai-run -- "$DOCKER_BIN" stop syspass-test-ldap
unset PHP_DOCKER_NETWORK DB_SERVER DB_NAME LDAP_ORGANISATION LDAP_DOMAIN LDAP_ADMIN_PASSWORD LDAP_TLS
```

### LDAPS with a non-default port

Run this separately from the plain LDAP setup. It requires OpenSSL and a free
`127.0.0.1:1636` port. Generate a fresh, short-lived synthetic certificate;
the image's bundled default CA may be expired. Do not reuse this key elsewhere.
The test expects the exact directory shown below. Start with an absent directory
and container name; if either already exists, preserve it and resolve ownership
before proceeding. The image can take several minutes to generate DH parameters.

```bash
source .ai-cli/env.sh
mkdir -p tests/_output
mkdir tests/_output/ldaps-test-certs
.ai-cli/bin/ai-run -- openssl req -x509 -newkey rsa:2048 -nodes \
  -keyout tests/_output/ldaps-test-certs/ldap.key \
  -out tests/_output/ldaps-test-certs/ldap.crt -days 2 -subj /CN=localhost \
  -addext subjectAltName=DNS:localhost,IP:127.0.0.1 \
  -addext basicConstraints=critical,CA:TRUE
export LDAP_ORGANISATION='Example Test' LDAP_DOMAIN=example.test
export LDAP_ADMIN_PASSWORD=synthetic-only LDAP_TLS=true
export LDAP_TLS_VERIFY_CLIENT=never LDAP_TLS_CA_CRT_FILENAME=ldap.crt
export LDAP_OPENLDAP_UID="$(id -u)" LDAP_OPENLDAP_GID="$(id -g)"
.ai-cli/bin/ai-run -- "$DOCKER_BIN" run -d --rm --name syspass-test-ldaps \
  --hostname localhost -e LDAP_ORGANISATION -e LDAP_DOMAIN -e LDAP_ADMIN_PASSWORD \
  -e LDAP_TLS -e LDAP_TLS_VERIFY_CLIENT -e LDAP_TLS_CA_CRT_FILENAME \
  -e LDAP_OPENLDAP_UID -e LDAP_OPENLDAP_GID \
  -v "$PWD/tests/_output/ldaps-test-certs:/container/service/slapd/assets/certs" \
  -p 127.0.0.1:1636:636 osixia/openldap:1.5.0
```

Record the container ID, and wait for `slapd starting` in the container logs.
The client test requires the synthetic certificate and verifies the server;
`LDAP_TLS_VERIFY_CLIENT=never` only disables client-certificate authentication
on the disposable server. The UID and GID settings help keep the generated
files removable by their owner. The negative case rejects an untrusted server certificate.

```bash
export PHP_DOCKER_NETWORK=host DB_SERVER=127.0.0.1 DB_NAME=syspass_ldaps_synthetic_test
.ai-cli/bin/ai-run --timeout 120 -- "$PHP_BIN" vendor/bin/phpunit \
  -c tests/phpunit.xml --no-coverage --fail-on-skipped --fail-on-warning \
  tests/SP/Domain/Auth/Providers/Ldap/LdapsLiveConnectionTest.php
```

Expect two cases: the test binds to `ldaps://127.0.0.1:1636` with the generated
certificate trusted, then checks that the same connection is rejected with the
system CA bundle. A successful bind must occur before the denial case can be
interpreted as evidence of certificate verification. If the positive case fails,
check server readiness, the port mapping, certificate expiry and IP subject
alternative name, and that the test CA path points to this run's certificate.

Inspect the container ID and stop only the container created for this run, as
in the plain LDAP instructions. Remove the run-owned certificate directory and
private key after the container is stopped; Docker may have changed its ownership.
Clear `PHP_DOCKER_NETWORK`, `DB_SERVER`, `DB_NAME`, and the `LDAP_*` variables
set above. Do not commit the generated files.

If the operating system denies removal because the server changed ownership,
ask the host administrator to remove only that run-owned directory. Do not
change permissions on unrelated files or use a different container to bypass
the host's filesystem permissions.
