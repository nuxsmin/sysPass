#!/usr/bin/env bash
# Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
set -euo pipefail

if [[ $# != 1 || $1 != /* ]]; then
  echo "Usage: bash scripts/ui-screenshots.sh /absolute/path/to/new-output-directory" >&2
  exit 2
fi

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
output="${1%/}"
if [[ -z "$output" ]]; then
  echo "Choose a new output directory below the filesystem root." >&2
  exit 2
fi
if [[ -e "$output" || -e "$output.tar.gz" ]]; then
  echo "Choose a new output directory and archive name." >&2
  exit 2
fi

unset E2E_BASE_URL
export TESTS_UI_ENABLED=true SP_UI_DIAGNOSTIC_RETRY=0 SP_UI_INSTALL=0 SP_UI_TOTP_AUTH=0
umask 077
mkdir -- "$output"

status=0
SP_UI_TIER=A SP_UI_SPECS='desktop-screenshots.spec.ts,desktop-special-screenshots.spec.ts' SP_UI_SCREENSHOT_DIR="$output" \
  "$root/scripts/ui-smoke.sh" || status=1
SP_UI_TIER=INSTALL SP_UI_SPECS=install.spec.ts SP_UI_DESKTOP_GALLERY_DIR="$output" \
  "$root/scripts/ui-smoke.sh" || status=1
SP_UI_TIER=A SP_UI_SPECS=totp-auth.spec.ts SP_UI_TOTP_AUTH=1 SP_UI_TOTP_PROVIDER=browser \
  SP_UI_DESKTOP_GALLERY_DIR="$output" "$root/scripts/ui-smoke.sh" || status=1
if [[ $status != 0 ]]; then
  echo "Capture did not complete. See the run output and files in $output." >&2
  exit "$status"
fi

node "$root/scripts/lib/verify-ui-screenshots.mjs" "$output"
tar -czf "$output.tar.gz" -C "$output" .
echo "Desktop screenshot bundle: $output.tar.gz"
