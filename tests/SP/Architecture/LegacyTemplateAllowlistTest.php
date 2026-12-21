<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('unitary')]
final class LegacyTemplateAllowlistTest extends TestCase
{
    // ADR-0011: only remove migrated paths. Delete this test with the last legacy template (#2111).
    private const ALLOWLIST = [
        'views/_layouts/main.inc',
        'views/_partials/appearance-options.inc',
        'views/_partials/auth-brand.inc',
        'views/_partials/error-full.inc',
        'views/_partials/error-list.inc',
        'views/_partials/error.inc',
        'views/_partials/fixed-header.inc',
        'views/_partials/footer.inc',
        'views/_partials/help_account_search.inc',
        'views/_partials/no_records_found.inc',
        'views/_partials/recovery-codes.inc',
        'views/_partials/totp-disable-dialog.inc',
        'views/account/account-editpass.inc',
        'views/account/account-history.inc',
        'views/account/account-link.inc',
        'views/account/account-permissions.inc',
        'views/account/account-request.inc',
        'views/account/account.inc',
        'views/account/actions.inc',
        'views/account/details.inc',
        'views/account/files-list.inc',
        'views/account/files.inc',
        'views/account/linkedAccounts.inc',
        'views/account/search-header.inc',
        'views/account/search-index.inc',
        'views/account/search-rows.inc',
        'views/account/search-searchbox.inc',
        'views/account/viewpass.inc',
        'views/common/aux-customfields.inc',
        'views/common/datatabs.inc',
        'views/common/debug.inc',
        'views/common/errorfancy.inc',
        'views/common/tab-set.inc',
        'views/configManager/accounts.inc',
        'views/configManager/back-action.inc',
        'views/configManager/backup.inc',
        'views/configManager/encryption.inc',
        'views/configManager/general-auth.inc',
        'views/configManager/general-events.inc',
        'views/configManager/general-proxy.inc',
        'views/configManager/general-site.inc',
        'views/configManager/general.inc',
        'views/configManager/import.inc',
        'views/configManager/info.inc',
        'views/configManager/ldap.inc',
        'views/configManager/mail.inc',
        'views/configManager/wiki.inc',
        'views/error/error-database.inc',
        'views/error/error-maintenance.inc',
        'views/error/error.inc',
        'views/eventlog/datagrid-rows.inc',
        'views/eventlog/index.inc',
        'views/grid/datagrid-grid.inc',
        'views/grid/datagrid-nav-full.inc',
        'views/grid/datagrid-rows.inc',
        'views/grid/datagrid-table-simple.inc',
        'views/grid/datagrid-table.inc',
        'views/grid/datatabs-grid.inc',
        'views/grid/user-totp-actions.inc',
        'views/grid/user-totp-progress.inc',
        'views/grid/user-totp-status.inc',
        'views/install/index.inc',
        'views/itemshow/account_bulkedit.inc',
        'views/itemshow/auth_token.inc',
        'views/itemshow/category.inc',
        'views/itemshow/client.inc',
        'views/itemshow/custom_field.inc',
        'views/itemshow/file.inc',
        'views/itemshow/item_preset-password.inc',
        'views/itemshow/item_preset-permission.inc',
        'views/itemshow/item_preset-private.inc',
        'views/itemshow/item_preset-session_timeout.inc',
        'views/itemshow/item_preset.inc',
        'views/itemshow/public_link.inc',
        'views/itemshow/results.inc',
        'views/itemshow/tag.inc',
        'views/itemshow/user.inc',
        'views/itemshow/user_group.inc',
        'views/itemshow/user_pass.inc',
        'views/itemshow/user_profile.inc',
        'views/login/index.inc',
        'views/login/recovery-credentials.inc',
        'views/login/recovery.inc',
        'views/main/update.inc',
        'views/main/upgrade.inc',
        'views/notification/index.inc',
        'views/notification/notification.inc',
        'views/plugin/index.inc',
        'views/plugin/plugin.inc',
        'views/upgrade/index.inc',
        'views/userPassReset/request.inc',
        'views/userPassReset/reset.inc',
        'views/usersettings/general.inc',
        'views/usersettings/recovery-feedback.inc',
        'views/usersettings/recovery-notice.inc',
        'views/usersettings/security.inc',
        'views/wiki/wikipage.inc',
    ];

    #[Test]
    public function legacyTemplatesMatchTheAllowlist(): void
    {
        $theme = dirname(__DIR__, 3) . '/app/modules/web/themes/material-blue/';
        $files = new RecursiveDirectoryIterator($theme, FilesystemIterator::SKIP_DOTS);
        $templates = [];

        foreach (new RecursiveIteratorIterator($files) as $file) {
            if ($file->isFile() && $file->getExtension() === 'inc') {
                $path = substr($file->getPathname(), strlen($theme));
                $templates[] = str_replace(DIRECTORY_SEPARATOR, '/', $path);
            }
        }

        self::assertSame(
            [],
            array_diff($templates, self::ALLOWLIST),
            'Use Latte for new templates.'
        );
        self::assertSame(
            [],
            array_diff(self::ALLOWLIST, $templates),
            'Remove migrated .inc paths from the allowlist.'
        );
    }
}
