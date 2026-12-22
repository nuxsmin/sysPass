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

namespace SP\Modules\Web\Html\DataGrid;

use SP\Modules\Web\Html\DataGrid\Action\DataGridActionInterface;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridHeaderInterface;
use SP\Modules\Web\Html\DataGrid\Layout\DataGridPagerInterface;

/**
 * Interface DataGridInterface
 *
 * @package SP\Modules\Web\Html\DataGrid
 */
interface DataGridInterface
{
    public const ROW_SLOT_STATUS = 'status';
    public const ROW_SLOT_ACTIONS = 'actions';

    public function setId(string $id);

    public function getId(): string;

    public function setHeader(DataGridHeaderInterface $header);

    public function getHeader(): DataGridHeaderInterface;

    public function setData(DataGridDataInterface $data);

    public function getData(): DataGridDataInterface;

    public function addDataAction(DataGridActionInterface $action, bool $isMenu = false): DataGridInterface;

    /**
     * @return DataGridActionInterface[]
     */
    public function getDataActions(): array;

    public function getGrid(): DataGridInterface;

    public function setPager(DataGridPagerInterface $pager);

    public function getPager(): ?DataGridPagerInterface;

    public function setOnCloseAction(int $action);

    public function getOnCloseAction(): int;

    public function hasTotpControls(): bool;

    public function getDataActionsCount(): int;

    public function getDataActionsMenuCount(): int;

    /**
     * Devuelve el tiempo total de carga del DataGrid
     */
    public function getTime(): int;

    /**
     * Establece el tiempo total de carga del DataGrid
     */
    public function setTime(int|float $time);

    /**
     * Devolver las acciones que se muestran en un menu
     *
     * @return DataGridActionInterface[]
     */
    public function getDataActionsMenu(): array;

    /**
     * Devolver las acciones filtradas
     *
     * @return DataGridActionInterface[]
     */
    public function getDataActionsFiltered(mixed $filter): array;

    /**
     * Devolver las acciones de menu filtradas
     *
     * @return DataGridActionInterface[]
     */
    public function getDataActionsMenuFiltered(mixed $filter): array;

    /**
     * Actualizar los datos del paginador
     */
    public function updatePager(): DataGridInterface;
}
