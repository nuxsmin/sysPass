<?php

declare(strict_types=1);
/**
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

namespace SP\Modules\Web\Mvc\View;

use Latte\Runtime\Html;

/** Presenter operations for composing a Latte view. */
interface TemplateInterface
{
    public function addContentTemplate(string $name, ?string $base = null): void;

    public function remove(string $name): void;

    public function addTemplate(string $name, ?string $base = null): void;

    public function render(): string;

    /** Keep nested output typed until the containing template renders it. */
    public function renderMarkup(): Html;

    public function append(string $name, mixed $value): void;

    public function reset(): void;

    /** Move the current selection into the Page layout's content slot. */
    public function upgrade(): void;

    public function assign(string $name, mixed $value): void;

    /** Whether the current item dialog was requested in view mode. */
    public function isView(): bool;

    public function setLayout(string $name): void;

    public function addPartial(string $name): void;
}
