// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
/**
 * Explicit tier selections. A run without SP_UI_SPECS executes exactly one
 * tier's spec files, never "everything under specs/". Tier A stays the default.
 *
 * The installer is a separate, explicitly stateful selection. It never runs
 * with Tier A/B specs in the same Playwright invocation; a combined run is
 * orchestrated by scripts/ui-smoke.sh as seeded specs first, then the installer.
 */
export const TIER_A_SPECS = ['login.spec.ts', 'shell.spec.ts'];

export const TIER_B_SPECS = [
  'accessManager.spec.ts',
  'itemManager.spec.ts',
  'securityManager.spec.ts',
  'configManager.spec.ts',
  'notification.spec.ts',
  'userSettingsManager.spec.ts',
  'plugin.spec.ts',
];

export const TIER_INSTALL_SPECS = ['install.spec.ts'];

export const TIER_WIRING_SPECS = ['adminNavigation.wiring.spec.ts'];

export const TIER_WRITE_SPECS = ['accountCreate.write.spec.ts', 'accountEdit.write.spec.ts', 'accountRequest.write.spec.ts', 'accountDelete.write.spec.ts', 'accountFavorite.write.spec.ts', 'accountListFiles.write.spec.ts', 'accountFileDelete.write.spec.ts', 'accountHistoryManagerRestore.write.spec.ts', 'accountHistoryManagerSearch.write.spec.ts', 'accountManagerSearch.write.spec.ts', 'accountManagerDelete.write.spec.ts', 'accountManagerBulkEdit.write.spec.ts', 'authTokenCreate.write.spec.ts', 'authTokenDelete.write.spec.ts', 'categoryEdit.write.spec.ts', 'clientEdit.write.spec.ts', 'customFieldCreate.write.spec.ts', 'eventlogClear.write.spec.ts', 'itemMetadataDelete.write.spec.ts', 'itemPresetCreate.write.spec.ts', 'notificationDelete.write.spec.ts', 'notificationSave.write.spec.ts', 'tagEdit.write.spec.ts', 'trackUnlock.write.spec.ts', 'userGroupCreate.write.spec.ts', 'userGroupDelete.write.spec.ts', 'userCreate.write.spec.ts', 'userDelete.write.spec.ts', 'userEdit.write.spec.ts', 'userEditPass.write.spec.ts', 'userProfileDelete.write.spec.ts', 'userProfileEdit.write.spec.ts'];

export const TIER_DISCOVERY_SPECS = ['discovery.spec.ts'];

export const TIER_SPECS = {
  A: TIER_A_SPECS,
  B: TIER_B_SPECS,
  INSTALL: TIER_INSTALL_SPECS,
  WIRING: TIER_WIRING_SPECS,
  WRITE: TIER_WRITE_SPECS,
  DISCOVERY: TIER_DISCOVERY_SPECS,
};

/**
 * Normalize a caller-supplied tier token. Lower-case and surrounding whitespace
 * are accepted; anything outside the explicit A/B/INSTALL/WIRING/WRITE/DISCOVERY
 * selection is a usage error rather than an unknown "Tier Z" observation.
 *
 * @param {string | null | undefined} value
 * @returns {'A' | 'B' | 'INSTALL' | 'WIRING' | 'WRITE' | 'DISCOVERY'}
 */
export function normalizeTier(value) {
  const normalized = String(value ?? 'A').trim().toUpperCase();

  if (!Object.hasOwn(TIER_SPECS, normalized)) {
    throw new Error(`Unknown UI smoke tier: ${String(value)}`);
  }

  return normalized;
}

/**
 * @param {string} tier
 * @returns {string[]}
 */
export function specsForTier(tier) {
  return TIER_SPECS[normalizeTier(tier)];
}
