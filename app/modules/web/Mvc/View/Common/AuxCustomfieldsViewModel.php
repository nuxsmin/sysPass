<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Mvc\View\Common;

final readonly class AuxCustomfieldsViewModel
{
    /**
     * @param list<array{
     *     id: int, formId: string, name: string, help: string, required: bool, type: string,
     *     encrypted: bool, valueEncrypted: bool, value: string, color: ?string
     * }> $fields
     */
    public function __construct(
        public array $fields,
        public bool $isView,
        public bool $readonly,
    ) {
    }

    /** @param list<\SP\Domain\CustomField\Services\CustomFieldItem> $items */
    public static function fromItems(array $items, bool $isView, bool $readonly, bool $showPasswords): self
    {
        $fields = [];
        foreach ($items as $item) {
            $value = (string)$item->value;
            if ($item->typeName === 'password' && !$showPasswords && $value !== '') {
                $value = '***';
            }

            $fields[] = [
                'id' => $item->definitionId,
                'formId' => $item->formId,
                'name' => htmlspecialchars_decode($item->definitionName, ENT_NOQUOTES),
                'help' => htmlspecialchars_decode((string)$item->help, ENT_NOQUOTES),
                'required' => $item->required,
                'type' => $item->typeName,
                'encrypted' => $item->isEncrypted,
                'valueEncrypted' => $item->isValueEncrypted,
                'value' => $value,
                'color' => preg_match('/^#[a-f0-9]{6}$/iD', $value) ? substr($value, 1) : null,
            ];
        }
        return new self($fields, $isView, $readonly);
    }
}
