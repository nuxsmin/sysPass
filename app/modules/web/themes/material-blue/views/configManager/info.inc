<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

use SP\Domain\Common\Providers\Version;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Install\Services\Installer;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var callable $_getRoute
 */
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$demo = $_getvar('isDemo');
$dbInfo = $_getvar('dbInfo');
$dbLabels = [
    'SERVER_VERSION' => __('Server version'),
    'CLIENT_VERSION' => __('Client version'),
    'CONNECTION_STATUS' => __('Connection status'),
];
// Both downloads have historically been gated by the log availability flag.
$downloadLog = $_getvar('downloadLog');
$backIcon = $icons->getIconByName('back');
$backLabel = $escape(__('Back'));
$downloadIcon = $icons->getIconByName('download');
$helpIcon = $icons->getIconByName('help');
?>
<section class="sp-config-info" aria-labelledby="config-info-title">
    <h2 id="config-info-title" class="sp-settings-heading">
        <i class="material-icons" aria-hidden="true">info</i>
        <?= $escape(__('Application Information')) ?>
    </h2>

    <section class="sp-info-section">
        <h3><?= $escape(__('Application')) ?></h3>
        <dl class="sp-info-list">
            <div>
                <dt><?= $escape(__('sysPass version')) ?></dt>
                <dd><code><?= $escape(Installer::VERSION_TEXT) ?> (<?= $escape(Version::getVersionStringNormalized()) ?>)</code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Configuration version')) ?></dt>
                <dd><code><?= $escape($configData->getConfigVersion()) ?></code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Application version')) ?></dt>
                <dd><code><?= $escape($configData->getAppVersion()) ?></code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Database schema version')) ?></dt>
                <dd><code><?= $escape($configData->getDatabaseVersion()) ?></code></dd>
            </div>
        </dl>
    </section>

    <section class="sp-info-section">
        <h3><?= $escape(__('Database')) ?></h3>
        <dl class="sp-info-list">
            <?php foreach ($dbInfo as $key => $value): ?>
                <?php if ($key === 'SERVER_INFO') {
                    continue;
                } ?>
                <div>
                    <dt><?= $escape($dbLabels[$key] ?? $key) ?></dt>
                    <dd><code><?= $escape($value) ?></code></dd>
                </div>
            <?php endforeach; ?>
            <div>
                <dt><?= $escape(__('Name')) ?></dt>
                <dd><code><?= $escape($demo ? '***' : $_getvar('dbName')) ?></code></dd>
            </div>
        </dl>
        <?php if (array_key_exists('SERVER_INFO', $dbInfo)): ?>
            <details id="info-db-statistics" class="sp-info-disclosure">
                <summary><?= $escape(__('Database runtime statistics')) ?></summary>
                <pre><code><?= $escape($dbInfo['SERVER_INFO']) ?></code></pre>
            </details>
        <?php endif; ?>
    </section>

    <section class="sp-info-section">
        <h3><?= $escape(__('PHP and server')) ?></h3>
        <dl class="sp-info-list">
            <div>
                <dt><?= $escape(__('PHP version')) ?></dt>
                <dd><code><?= $escape(PHP_VERSION) ?></code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Server software')) ?></dt>
                <dd><code><?= $escape($demo ? '***' : ($_SERVER['SERVER_SOFTWARE'] ?? '')) ?></code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Used Memory')) ?></dt>
                <dd class="sp-tabular"><?= sprintf('%d KB', memory_get_usage(true) / 1024) ?></dd>
            </div>
            <div>
                <dt><?= $escape(__('User')) ?></dt>
                <dd><code><?= $escape($demo ? '***' : get_current_user()) ?></code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Download rate')) ?></dt>
                <dd class="sp-tabular"><?= sprintf('%d MB/s', $_getvar('downloadRate')) ?></dd>
            </div>
        </dl>
        <details id="info-extensions" class="sp-info-disclosure">
            <summary><?= $escape(__('PHP extensions')) ?></summary>
            <p><code><?= $escape(implode(', ', get_loaded_extensions())) ?></code></p>
            <?php if ($_getvar('missingExtensions')): ?>
                <dl class="sp-info-list">
                    <div>
                        <dt><?= $escape(__('Unavailable extensions')) ?></dt>
                        <dd><code><?= $escape(implode(', ', $_getvar('missingExtensions'))) ?></code></dd>
                    </div>
                </dl>
            <?php endif; ?>
        </details>

        <?php $opcacheStatus = function_exists('opcache_get_status') ? opcache_get_status(false) : false; ?>
        <?php if (is_array($opcacheStatus) && isset($opcacheStatus['opcache_statistics']) && PHP_VERSION_ID >= 50600): ?>
            <details id="info-opcache" class="sp-info-disclosure">
                <summary><?= $escape(__('OPcache statistics')) ?></summary>
                <dl class="sp-info-list sp-tabular">
                    <?php foreach ($opcacheStatus['opcache_statistics'] as $key => $value): ?>
                        <div>
                            <dt><code><?= $escape($key) ?></code></dt>
                            <dd><code><?= $escape($value) ?></code></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </details>
        <?php endif; ?>
    </section>

    <section class="sp-info-section">
        <h3><?= $escape(__('Configuration and security')) ?></h3>
        <dl class="sp-info-list">
            <div>
                <dt><?= $escape(__('Language')) ?></dt>
                <dd>
                    <div class="sp-info-value-help">
                        <code><?= $escape($_getvar('locale')) ?></code>
                        <details class="sp-info-help">
                            <summary aria-label="<?= $escape(sprintf(__('%s help'), __('Language'))) ?>">
                                <i class="material-icons" aria-hidden="true"><?= $escape($helpIcon->getIcon()) ?></i>
                            </summary>
                            <p><?= $escape(__('Tells whether the language is available or not.')) ?></p>
                            <p><?= $escape(__(
                                'If it is not installed, you would need install the right operating system locales. More info at Wiki.'
                            )) ?></p>
                        </details>
                    </div>
                </dd>
            </div>
            <div>
                <dt><?= $escape(__('Encrypted Session')) ?></dt>
                <dd>
                    <div class="sp-info-value-help">
                        <span><?= $escape($_getvar('securedSession')
                            ? __('Encrypted on the server')
                            : __('Unencrypted on the server')) ?></span>
                        <details class="sp-info-help">
                            <summary aria-label="<?= $escape(sprintf(__('%s help'), __('Encrypted Session'))) ?>">
                                <i class="material-icons" aria-hidden="true"><?= $escape($helpIcon->getIcon()) ?></i>
                            </summary>
                            <p><?= $escape(__('Tells whether the session data are encrypted in the server side or not')) ?></p>
                        </details>
                    </div>
                </dd>
            </div>
            <div>
                <dt><?= $escape(__('Configuration Backup')) ?></dt>
                <dd class="sp-info-file">
                    <span class="sp-tabular"><?= $escape($_getvar('configBackupDate')) ?></span>
                    <?php if ($downloadLog): ?>
                        <a href="<?= $escape($_getRoute('configGeneral/downloadConfigBackup/json')) ?>"
                           class="download mdl-button sp-btn-secondary sp-info-action" target="_blank" rel="noopener">
                            <i class="material-icons" aria-hidden="true"><?= $escape($downloadIcon->getIcon()) ?></i>
                            <?= $escape(sprintf(__('Download %s'), 'JSON')) ?>
                        </a>
                    <?php endif; ?>
                </dd>
            </div>
        </dl>
    </section>

    <?php if ($downloadLog): ?>
        <section class="sp-info-section">
            <h3><?= $escape(__('Diagnostics')) ?></h3>
            <dl class="sp-info-list">
                <div>
                    <dt><?= $escape(__('Log file')) ?></dt>
                    <dd class="sp-info-file">
                        <code><?= $escape(basename(LOG_FILE)) ?></code>
                        <a href="<?= $escape($_getRoute('configGeneral/downloadLog')) ?>"
                           class="download mdl-button sp-btn-secondary sp-info-action" target="_blank" rel="noopener">
                            <i class="material-icons" aria-hidden="true"><?= $escape($downloadIcon->getIcon()) ?></i>
                            <?= $escape(__('Download log')) ?>
                        </a>
                    </dd>
                </div>
            </dl>
        </section>
    <?php endif; ?>

    <div class="tab-actions">
        <ul>
            <li>
                <button type="button"
                        class="btn-back mdl-button mdl-js-button mdl-button--fab mdl-button--mini-fab mdl-button--colored <?= $escape($backIcon->getClassButton()) ?>"
                        aria-label="<?= $backLabel ?>" title="<?= $backLabel ?>">
                    <i class="material-icons" aria-hidden="true"><?= $escape($backIcon->getIcon()) ?></i>
                </button>
            </li>
        </ul>
    </div>
</section>
