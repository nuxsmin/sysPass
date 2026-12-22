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

use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Install\Services\Installer;
use SP\Modules\Web\Html\ConfigKit;

use function SP\__;

/**
 * @var ThemeIconsInterface $icons
 * @var callable $_getvar
 */
/** @var ConfigKit $ui */
$ui = $_getvar('ui') ?? new ConfigKit();
$escape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
                <dd><code><?= $escape(Installer::VERSION_TEXT) ?></code></dd>
            </div>
            <div>
                <dt><?= $escape(__('Language')) ?></dt>
                <dd>
                    <div class="sp-info-value-help">
                        <code><?= $escape($_getvar('locale')) ?></code>
                        <?= $ui->help('info-locale', __('Language'), [
                            __('Tells whether the language is available or not.'),
                            __(
                                'If it is not installed, you would need install the right operating system locales. More info at Wiki.'
                            ),
                        ]); ?>
                    </div>
                </dd>
            </div>
        </dl>
    </section>

    <?php require __DIR__ . '/back-action.inc'; ?>
</section>
