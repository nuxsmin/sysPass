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

namespace SP\Modules\Web\Forms;

use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Http\Method;
use SP\Domain\ItemPreset\Exceptions\ItemPresetException;
use SP\Domain\ItemPreset\Models\AccountPermission;
use SP\Domain\ItemPreset\Models\AccountPrivate;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\ItemPreset\Models\Password;
use SP\Domain\ItemPreset\Models\SessionTimeout;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Modules\Web\Mvc\Controller\Validators\Validator;

use function SP\__u;

/**
 * Class ItemsPresetForm
 *
 * @package SP\Modules\Web\Forms
 */
final class ItemsPresetForm extends FormBase implements FormInterface
{
    protected ?ItemPreset $itemPreset = null;

    /**
     * Validar el formulario
     *
     * @param  int  $action
     * @param  int|null  $id
     *
     * @return ItemsPresetForm|FormInterface
     * @throws ValidationException
     */
    public function validateFor(int $action, ?int $id = null): FormInterface
    {
        if ($id !== null) {
            $this->itemId = $id;
        }

        switch ($action) {
            case AclActionsInterface::ITEMPRESET_CREATE:
            case AclActionsInterface::ITEMPRESET_EDIT:
                $this->analyzeRequestData();
                $this->checkCommon();
                break;
        }

        return $this;
    }

    /**
     * Analizar los datos de la petición HTTP
     *
     * @return void
     * @throws ValidationException
     */
    protected function analyzeRequestData(): void
    {
        $type = $this->request->analyzeString('type');
        $itemPresetData = new ItemPreset([
            'id' => $this->itemId > 0 ? $this->itemId : null,
            'userId' => $this->request->analyzeInt('user_id') ?: null,
            'userGroupId' => $this->request->analyzeInt('user_group_id') ?: null,
            'userProfileId' => $this->request->analyzeInt('user_profile_id') ?: null,
            'fixed' => (int)$this->request->analyzeBool('fixed_enabled', false),
            'priority' => in_array($type, [
                ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD,
                ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION,
                ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE,
            ], true)
                ? $this->parsePriority()
                : $this->request->analyzeInt('priority', ItemPreset::PRIORITY_MIN),
            'type' => $type,
        ]);

        switch ($itemPresetData->getType()) {
            case ItemPresetInterface::ITEM_TYPE_ACCOUNT_PERMISSION:
                $preset = $this->makePermissionPreset();
                break;
            case ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE:
                $preset = $this->makePrivatePreset();
                break;
            case ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT:
                $preset = $this->makeSessionTimeoutPreset();
                break;
            case ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD:
                $preset = $this->makePasswordPreset();
                break;
            default:
                throw new ValidationException(__u('Value type not set or incorrect'));
        }

        $this->itemPreset = $itemPresetData->dehydrate($preset);
    }

    /**
     * @throws ValidationException
     */
    private function parsePriority(): int
    {
        $value = $this->request->analyzeArray('priority', static fn(array $values): array => $values) === null
            ? $this->request->analyzeUnsafeString('priority', '')
            : null;

        if ($value === '') {
            return ItemPreset::PRIORITY_MIN;
        }

        $priority = (int)$value;

        if ($value === null || !preg_match('/\A[+-]?[0-9]+\z/', $value)
            || $priority < ItemPreset::PRIORITY_MIN || $priority > ItemPreset::PRIORITY_MAX
        ) {
            throw new ValidationException(
                sprintf(
                    __u('Priority must be a whole number between %d and %d'),
                    ItemPreset::PRIORITY_MIN,
                    ItemPreset::PRIORITY_MAX
                )
            );
        }

        return $priority;
    }

    /**
     * @return \SP\Domain\ItemPreset\Models\AccountPermission
     * @throws ValidationException
     */
    private function makePermissionPreset(): AccountPermission
    {
        $accountPermission = new AccountPermission(
            $this->request->analyzeArray('users_view', null, []),
            $this->request->analyzeArray('users_edit', null, []),
            $this->request->analyzeArray('user_groups_view', null, []),
            $this->request->analyzeArray('user_groups_edit', null, [])
        );

        if (!$accountPermission->hasItems()) {
            throw new ValidationException(__u('There aren\'t any defined permissions'));
        }

        return $accountPermission;
    }

    /**
     * @return AccountPrivate
     */
    private function makePrivatePreset(): AccountPrivate
    {
        return new AccountPrivate(
            $this->request->analyzeBool('private_user_enabled', false),
            $this->request->analyzeBool('private_group_enabled', false)
        );
    }

    /**
     * @return SessionTimeout
     * @throws ValidationException
     */
    private function makeSessionTimeoutPreset(): SessionTimeout
    {
        try {
            return new SessionTimeout(
                $this->request->analyzeString('ip_address', ''),
                $this->parseTimeout()
            );
        } catch (InvalidArgumentException|ItemPresetException $e) {
            throw ValidationException::from($e);
        }
    }

    private function parseTimeout(): int
    {
        $request = $this->request->getRequest();
        $params = match ($this->request->getMethod()) {
            Method::GET => $request->paramsGet(),
            Method::POST => $request->paramsPost(),
        };
        $input = $params->get('timeout', '0');
        if ((!is_string($input) && !is_int($input))
            || !preg_match('/\A([+-]?)0*([0-9]+)\z/', trim((string)$input, " \t\r\n"), $parts)
        ) {
            throw ItemPresetException::invalidTimeout();
        }

        // Keep decimal inputs with leading zeros valid. Reject overflow before casting.
        $timeout = filter_var($parts[1].$parts[2], FILTER_VALIDATE_INT);

        if ($timeout === false) {
            throw ItemPresetException::invalidTimeout();
        }

        return $timeout;
    }

    /**
     * @return \SP\Domain\ItemPreset\Models\Password
     * @throws ValidationException
     */
    private function makePasswordPreset(): Password
    {
        $regex = $this->request->analyzeUnsafeString('regex');

        if (!empty($regex) && Validator::isRegex($regex) === false) {
            throw new ValidationException(__u('Invalid regular expression'));
        }

        return new Password(
            $this->request->analyzeInt('length', 1),
            $this->request->analyzeBool('use_numbers_enabled', false),
            $this->request->analyzeBool('use_letters_enabled', false),
            $this->request->analyzeBool('use_symbols_enabled', false),
            $this->request->analyzeBool('use_upper_enabled', false),
            $this->request->analyzeBool('use_lower_enabled', false),
            $this->request->analyzeBool('use_image_enabled', false),
            $this->request->analyzeInt('expire_time', 0),
            $this->request->analyzeInt('score', 0),
            $regex
        );
    }

    /**
     * @throws ValidationException
     */
    protected function checkCommon(): void
    {
        $itemPresetData = $this->itemPreset;

        if (!$itemPresetData->getUserId()
            && !$itemPresetData->getUserGroupId()
            && !$itemPresetData->getUserProfileId()
        ) {
            throw new ValidationException(__u('An element of type user, group or profile need to be set'));
        }
    }

    public function getItemData(): ?ItemPreset
    {
        return $this->itemPreset;
    }
}
