#!/usr/bin/env bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
# Remove Docker resources created by the demo, UI smoke and retained UAT stacks.
set -euo pipefail

if [ "${1:-}" = -h ] || [ "${1:-}" = --help ]; then
  cat <<'HELP'
Usage: scripts/cleanup-docker.sh [--dry-run]

Lists and removes resources from the sysPass demo, UI smoke, retained UAT
stacks and PHP wrapper containers. This permanently deletes their volumes and databases, and stops running
containers. Type 'delete' to confirm. COMPOSE_PROJECT_NAME selects the demo
project (default: syspass-demo); DOCKER_BIN selects the Docker executable.
Custom resources without these project labels or standard names are not detected.
--dry-run lists targets without removing them or prompting.
HELP
  exit 0
fi
dry_run=0
if [ "${1:-}" = --dry-run ]; then dry_run=1; shift; fi
[ "$#" -eq 0 ] || { echo 'Unknown arguments; use --help' >&2; exit 2; }
DOCKER="${DOCKER_BIN:-docker}"
project="${COMPOSE_PROJECT_NAME:-syspass-demo}"

# Snapshot the exact targets before asking for confirmation. Use Compose and
# UAT labels, plus the fixed names used by the unlabelled UI smoke runner.
containers_raw="$("$DOCKER" ps -a --format '{{.ID}} {{.Names}}')"
volumes_raw="$("$DOCKER" volume ls --format '{{.Name}}')"
networks_raw="$("$DOCKER" network ls --format '{{.ID}} {{.Name}}')"
smoke_containers="$("$DOCKER" ps -a -q --filter 'label=org.syspass.ui-smoke')"
php_containers="$("$DOCKER" ps -a -q --filter 'label=org.syspass.php-wrapper=true')"
smoke_volumes="$("$DOCKER" volume ls -q --filter 'label=org.syspass.ui-smoke')"
smoke_networks="$("$DOCKER" network ls -q --filter 'label=org.syspass.ui-smoke')"
compose_containers="$("$DOCKER" ps -a -q --filter "label=com.docker.compose.project=$project")"
uat_containers="$("$DOCKER" ps -a -q --filter 'label=org.syspass.uat')"
compose_volumes="$("$DOCKER" volume ls -q --filter "label=com.docker.compose.project=$project")"
uat_volumes="$("$DOCKER" volume ls -q --filter 'label=org.syspass.uat')"
compose_networks="$("$DOCKER" network ls -q --filter "label=com.docker.compose.project=$project")"
uat_networks="$("$DOCKER" network ls -q --filter 'label=org.syspass.uat')"
mapfile -t containers < <( { printf '%s\n' "$compose_containers" "$uat_containers" "$smoke_containers" "$php_containers"; printf '%s\n' "$containers_raw" | awk '$2 ~ /^(sp-ui-(web|db|ldap|install-db|install-web)|sp-uat-proxy)-[0-9a-f]+$/ && length($2) - length(substr($2, 1, match($2, /-[0-9a-f]+$/))) == 12 {print $1}'; } | sed '/^$/d' | sort -u)
mapfile -t volumes < <( { printf '%s\n%s\n%s\n' "$compose_volumes" "$uat_volumes" "$smoke_volumes"; printf '%s\n' "$volumes_raw" | sed -nE '/^sp-ui-totp-[0-9a-f]{12}$/p'; } | sed '/^$/d' | sort -u)
mapfile -t networks < <( { printf '%s\n%s\n%s\n' "$compose_networks" "$uat_networks" "$smoke_networks"; printf '%s\n' "$networks_raw" | awk '$2 ~ /^sp-ui-(net|install-net)-[0-9a-f]+$/ && length($2) - match($2, /-[0-9a-f]+$/) == 12 {print $1}'; } | sed '/^$/d' | sort -u)

printf 'Containers: %s\n' "${containers[*]:-(none)}"
printf 'Volumes: %s\n' "${volumes[*]:-(none)}"
printf 'Networks: %s\n' "${networks[*]:-(none)}"
if (( ${#containers[@]} + ${#volumes[@]} + ${#networks[@]} == 0 )); then
  exit 0
fi
if [ "$dry_run" -eq 1 ]; then exit 0; fi
printf 'This permanently deletes listed volumes and their data. Type delete to confirm: '
IFS= read -r answer || exit 1
[ "$answer" = delete ] || { echo 'Confirmation did not match; nothing removed.' >&2; exit 1; }
if ((${#containers[@]})); then "$DOCKER" rm -f "${containers[@]}"; fi
if ((${#networks[@]})); then "$DOCKER" network rm "${networks[@]}"; fi
if ((${#volumes[@]})); then "$DOCKER" volume rm "${volumes[@]}"; fi
