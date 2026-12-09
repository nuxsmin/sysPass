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
<section class="sp-maintenance-state" aria-labelledby="generic-error-title">
    <h1 id="generic-error-title" class="mdl-typography--display-1">
        <?= htmlspecialchars(__('Internal error'), ENT_QUOTES) ?>
    </h1>
    <p><?= htmlspecialchars(__('The request could not be completed. Please try again.'), ENT_QUOTES) ?></p>
    <a class="mdl-button sp-btn-primary" href="index.php">
        <?= htmlspecialchars(__('Continue to sysPass'), ENT_QUOTES) ?>
    </a>
</section>
