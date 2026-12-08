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
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

use function SP\__;

?>
<section class="sp-maintenance-state" aria-labelledby="maintenance-title">
    <span class="material-icons sp-color-text--warning" aria-hidden="true">build</span>
    <h1 id="maintenance-title" class="mdl-typography--display-1">
        <?= htmlspecialchars(__('Under maintenance'), ENT_QUOTES) ?>
    </h1>
    <p><?= htmlspecialchars(__('sysPass is temporarily unavailable. Please try again later.'), ENT_QUOTES) ?></p>
    <form method="get">
        <button type="submit"
                class="mdl-button mdl-js-button mdl-button--raised mdl-button--colored sp-btn-primary">
            <?= htmlspecialchars(__('Try again'), ENT_QUOTES) ?>
        </button>
    </form>
</section>
