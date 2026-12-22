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

namespace SP\Modules\Web\Controllers\Notification;

use SP\Domain\Common\Dtos\ActionResponse;
use SP\Modules\Web\Controllers\ControllerBase;
use SP\Modules\Web\Forms\NotificationForm;
use SP\Modules\Web\Mvc\Controller\WebControllerHelper;

use function SP\__u;

/**
 * Class NotificationSaveBase
 */
abstract class NotificationSaveBase extends ControllerBase
{
    protected NotificationForm $form;

    public function __construct(
        WebControllerHelper $webControllerHelper
    ) {
        parent::__construct($webControllerHelper);

        $this->checkLoggedIn();

        $this->form = new NotificationForm($this->config, $this->session, $this->request);
    }

    /** @return array{list<int>, int} */
    protected function selection(): array
    {
        $items = $this->router->request()->paramsPost()->get('items');
        $ids = [];
        $invalid = 0;
        foreach (is_array($items) ? $items : [] as $item) {
            if ((!is_string($item) && !is_int($item))
                || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$item) || (int)$item > 4294967295) {
                ++$invalid;
                continue;
            }
            $ids[(int)$item] = (int)$item;
        }

        return [array_values($ids), count($ids) + $invalid];
    }

    /** @param int[] $ids */
    protected function selectionResponse(array $ids, int $total, string $success): ActionResponse
    {
        $count = count($ids);
        $data = ['succeeded' => $count, 'failed' => $total - $count, 'ids' => $ids];
        if (!$count) {
            return ActionResponse::error(__u('No notifications changed'), $data);
        }
        if ($count < $total) {
            return ActionResponse::warning(
                __u('Completed %1$d of %2$d notifications. The rest were unchanged.'),
                $data
            );
        }

        return ActionResponse::ok($success, $data);
    }
}
