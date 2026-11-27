<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Authenticator duplicate enrollment research

This assessment uses Authenticator v2.2.2 (`0749480963ed107ab22da3df34f0533efa9e975e`) and sysPass 3.2.11. It is a proposed migration rule, not implemented behavior; it does not establish the behavior of every historical release or database repair.

## Evidence

- The [legacy upgrader](https://github.com/sysPass/plugin-Authenticator/blob/0749480963ed107ab22da3df34f0533efa9e975e/src/lib/Services/UpgradeService.php) iterates the old `Plugin.data` array, inserts each item using its embedded user ID, and catches errors individually. The historical [sysPass plugin manager](https://github.com/nuxsmin/sysPass/blob/3.2.11/lib/SP/Plugin/PluginManager.php) then clears `Plugin.data` and updates the version after the upgrade callback returns. Thus the version marker and a completed callback do not prove every enrollment was copied; an already-cleared blob cannot be reconstructed from that marker.
- Later [plugin login](https://github.com/sysPass/plugin-Authenticator/blob/0749480963ed107ab22da3df34f0533efa9e975e/src/lib/Plugin.php) reads the per-user `PluginData` entry. Its [recovery service](https://github.com/sysPass/plugin-Authenticator/blob/0749480963ed107ab22da3df34f0533efa9e975e/src/lib/Services/AuthenticatorService.php) removes a used recovery code and saves the updated model; its [controller](https://github.com/sysPass/plugin-Authenticator/blob/0749480963ed107ab22da3df34f0533efa9e975e/src/lib/Controllers/AuthenticatorController.php) deletes the per-user entry when the user disables TOTP. The older blob can therefore differ from a later row, and a blob-only enrollment can be either unmigrated or an older copy of an enrollment subsequently removed. These are possible histories, not proof of the state of any installation.
- `date` is an enrollment timestamp and `lastRecoveryTime` records recovery-code changes in the examined source; neither is a general record update time or tombstone. Neither, nor the plugin version marker, can prove which source is authoritative. The old blob may contain plaintext secrets; do not record values, raw payloads, serialized objects or reusable hashes in diagnostics.

## Proposed reconciliation

Inventory both sources under a stable, write-excluding migration boundary. Decode only using a constrained reader; validate the expected class and exact supported properties, value types, array structure and bounds before comparison. Match `Authenticator` records to existing users by user ID, verifying blob array key, embedded `userId` and row `itemId` agree. Fail closed on corrupt or unknown fields, unexpected plugin names, invalid IDs, or missing users. Never treat an unreadable source as an absent source. Preserve both original sources on failure.

| Observed state | Proposed handling |
| --- | --- |
| One validated per-user row, no blob entry | Migrate the row, subject to global and per-user enabled-state validation and durable evidence of a stable inventory. |
| One validated blob entry, no row | Migrate only if the installation can be shown to be in the legacy-only state with no later per-user use. Otherwise flag a conflict: it could have been disabled after partial migration. Do not assume absence proves a deletion or a failed copy. |
| Both sources for a user, semantically identical | Create one destination enrollment after strict comparison of all supported persisted fields, including enabled state, secret, dates, recovery codes and recovery timestamp. Compare source values before any recovery-code deduplication; the candidate for identical recovery-code entries is described in [recovery migration research](totp-recovery-migration-research.md). Unsupported or invalid entries block migration. Compare secret-bearing values privately; do not log them. |
| Both sources differ in any supported field | Stop and request explicit operator resolution for that user; preserve both sources. Do not choose by timestamp, encryption, version marker or presumed source precedence. |
| Target enrollment already exists after a retry | Accept only a verified match to the intended result and migration provenance; otherwise stop as a conflict. Do not overwrite a live or independently created enrollment. |

Do not merge recovery-code lists: a code present only in a stale blob may already have been consumed. Do not silently reactivate a blob-only enrollment or bypass TOTP after an ambiguous conflict. Operator resolution needs a separately specified and authorized process, such as verifying the affected user and choosing a documented reset/re-enrollment; never expose or compare secrets in logs. Any manual choice must be auditable without secret values. A source selected by an operator requires durable provenance and a repeated migration must produce the same result.

## Verification needed

Build synthetic fixtures for identical and differing copies, consumed recovery codes, disabled users with a surviving blob, partial upgrades, missing rows, mismatched IDs, missing users, corrupt/unsupported payloads, unknown properties and duplicate recovery codes. Test an already-cleared blob as an unrecoverable source-data condition rather than manufacturing an enrollment. Exercise inventory and migration while writers and other migration runs are excluded; test rollback, repeated runs, changed sources between inspection and commit, and restoration after interruption. Determine what trustworthy evidence can establish the legacy-only state; until then treat blob-only data after any plausible mixed-state history as ambiguous. All diagnostics must remain non-secret. Maintainer security review is required before merge.
