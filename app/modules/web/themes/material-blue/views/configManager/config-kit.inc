<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

/*
 * Shared presentation kit for Configuration tabs.
 *
 * Usage from a tab template:
 *
 *     $ui = require __DIR__ . '/config-kit.inc';
 *     $ui->sectionStart('site', __('Site'));
 *     $ui->field(['id' => 'site_timeout', 'name' => 'session_timeout', ...]);
 *     $ui->sectionEnd();
 *
 * The kit only renders markup. It never changes values, names, identifiers
 * or submission rules: callers pass the existing ones. Every helper escapes
 * its text arguments; arguments documented as "html" must already be safe.
 *
 * The `$icons` and `$escape` variables of the including template are not
 * required. Icons are Material Icons ligatures (existing MDL-compatible font).
 */

use SP\Modules\Web\Mvc\View\Components\SelectItem;

use function SP\__;

if (!class_exists('SpConfigKit', false)) {
    final class SpConfigKit
    {
        /** Material Icons glyph used by the shared contextual help disclosure. */
        public const ICON_HELP = 'help_outline';

        /** @var array<string, string> tone => Material Icons glyph (text always accompanies the glyph) */
        private const TONE_ICONS = [
            'success' => 'check_circle',
            'info' => 'info_outline',
            'warning' => 'warning',
            'error' => 'error_outline',
            'muted' => 'info_outline',
        ];

        public function esc(mixed $value): string
        {
            return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        /**
         * Returns an already-translated sentence-case label while falling back to a translated
         * legacy key when the active catalog has not yet migrated.
         */
        public function label(string $translated, ?string $legacyKey = null, ?string $source = null): string
        {
            $isUntranslated = $source !== null
                ? $translated === $source
                : ($legacyKey !== null && strcasecmp($translated, $legacyKey) === 0);

            if ($isUntranslated && $legacyKey !== null) {
                $legacy = __($legacyKey);
                if ($legacy !== $legacyKey) {
                    return $legacy;
                }
            }

            return $translated;
        }

        /**
         * Renders a decorative Material icon (hidden from assistive technology).
         */
        public function icon(string $glyph, string $class = ''): string
        {
            return '<i class="material-icons sp-cfg-icon' . ($class !== '' ? ' ' . $this->esc($class) : '')
                . '" aria-hidden="true">' . $this->esc($glyph) . '</i>';
        }

        /**
         * Renders attribute pairs. `true` renders a boolean attribute, `false`/`null` omit it.
         *
         * @param array<string, scalar|null> $attributes
         */
        public function attrs(array $attributes): string
        {
            $out = '';
            foreach ($attributes as $name => $value) {
                if ($value === false || $value === null) {
                    continue;
                }
                $out .= ' ' . $this->esc($name) . ($value === true ? '' : '="' . $this->esc($value) . '"');
            }

            return $out;
        }

        /**
         * Opens a page-level wrapper for a tab. `$modifier` selects a content width
         * (`narrow`, `default`, `wide`); tabs are intentionally not forced to a common width.
         */
        public function rootStart(string $id, string $modifier = 'default'): void
        {
            echo '<div class="sp-cfg sp-cfg--' . $this->esc($modifier) . '" id="' . $this->esc($id) . '">';
        }

        public function rootEnd(): void
        {
            echo '</div>';
        }

        /**
         * Opens a flat, headed section. `<h2>` is reserved for the tab title.
         *
         * @param string|null $intro Plain-text introduction rendered under the heading.
         * @param array{
         *     tag?: 'h2'|'h3',
         *     titleId?: string,
         *     sectionClass?: string,
         *     ariaLabelledBy?: string,
         *     help?: string|list<string|array{items: list<string>}>,
         *     helpId?: string,
         *     helpWithBodyId?: bool
         * } $o
         */
        public function sectionStart(
            string $id,
            string $title,
            ?string $intro = null,
            string $icon = '',
            array $o = []
        ): void {
            $tag = in_array($o['tag'] ?? 'h3', ['h2', 'h3'], true) ? $o['tag'] ?? 'h3' : 'h3';
            $titleId = (string)($o['titleId'] ?? ($id . '-title'));
            $sectionClass = trim('sp-cfg-section ' . ($o['sectionClass'] ?? ''));
            $ariaLabelledBy = (string)($o['ariaLabelledBy'] ?? $titleId);
            $heading = '<' . $tag . ' id="' . $this->esc($titleId) . '" class="sp-cfg-section__title">'
                . ($icon !== '' ? $this->icon($icon) : '') . $this->esc($title) . '</' . $tag . '>';

            echo '<section class="' . $this->esc($sectionClass) . '" id="' . $this->esc($id) . '" aria-labelledby="'
                . $this->esc($ariaLabelledBy) . '">';
            if (!empty($o['help'])) {
                $helpId = (string)($o['helpId'] ?? $id);
                $helpWithBodyId = (bool)($o['helpWithBodyId'] ?? false);
                echo '<div class="sp-cfg-section__header">' . $heading
                    . $this->help($helpId, $title, $o['help'], $helpWithBodyId) . '</div>';
            } else {
                echo $heading;
            }
            if ($intro !== null && $intro !== '') {
                echo '<p class="sp-cfg-section__intro">' . $this->esc($intro) . '</p>';
            }
        }

        public function sectionEnd(): void
        {
            echo '</section>';
        }

        /**
         * Opens a logical group inside a section (related fields). Rendered as a named group.
         */
        public function groupStart(string $id, ?string $title = null): void
        {
            echo '<div class="sp-cfg-group" role="group"' . ($title !== null ? ' aria-labelledby="'
                    . $this->esc($id) . '-title"' : '') . ' id="' . $this->esc($id) . '">';
            if ($title !== null) {
                echo '<h4 id="' . $this->esc($id) . '-title" class="sp-cfg-group__title">' . $this->esc($title) . '</h4>';
            }
        }

        public function groupEnd(): void
        {
            echo '</div>';
        }

        /**
         * Contextual help popover. Non-submitting button trigger anchored to an auto-dismissed
         * popover panel (`{$id}-help` when `$withBodyId` is true, or `{$id}-help-popover` otherwise),
         * which fields reference through aria-describedby.
         *
         * @param string|list<string|array{items: list<string>}> $text Paragraph strings and/or code example lists
         */
        public function help(string $id, string $label, string|array $text, bool $withBodyId = true): string
        {
            $blocks = [];
            foreach ((array)$text as $entry) {
                if (is_array($entry) && isset($entry['items'])) {
                    $items = array_map(
                        fn(string $item): string => '<li><code>' . $this->esc($item) . '</code></li>',
                        $entry['items']
                    );
                    $blocks[] = '<ul>' . implode('', $items) . '</ul>';
                } else {
                    $blocks[] = '<p>' . $this->esc((string)$entry) . '</p>';
                }
            }
            $name = $this->esc(__('Help') . ' – ' . $label);
            $popoverId = $this->esc($id . ($withBodyId ? '-help' : '-help-popover'));

            return '<span class="sp-cfg-help">'
                . '<button type="button" class="sp-cfg-help__trigger" aria-expanded="false"'
                . ' aria-controls="' . $popoverId . '" aria-label="' . $name . '" title="' . $name . '"'
                . ' data-cfg-help-trigger>' . $this->icon(self::ICON_HELP) . '</button>'
                . '<div id="' . $popoverId . '" class="sp-cfg-help__popover sp-cfg-help__body"'
                . ' popover="auto" data-cfg-help-popover hidden>' . implode('', $blocks) . '</div>'
                . '</span>';
        }

        /**
         * Opens a labelled row: label (left on desktop, stacked on narrow layouts) and a control area.
         * Pair with {@see rowEnd()}.
         *
         * @param string $forId Id of the form control the visible label belongs to.
         */
        public function rowStart(string $forId, string $label, string $class = '', ?string $labelId = null): void
        {
            echo '<div class="sp-cfg-row' . ($class !== '' ? ' ' . $this->esc($class) : '') . '"><div class="sp-cfg-label">'
                . '<label for="' . $this->esc($forId) . '"' . ($labelId !== null ? ' id="' . $this->esc($labelId) . '"' : '')
                . '>' . $this->esc($label) . '</label></div><div class="sp-cfg-control">';
        }

        public function rowEnd(): void
        {
            echo '</div></div>';
        }

        /**
         * Editable field row (text, number, url, email, password).
         *
         * Options:
         * - id, name, label (required); value; type (text|number|url|email|password)
         * - width: xs (ports, counts) | sm (durations) | md (ordinary text) | lg | xl (URLs) | full (DNs, filters)
         * - help: string|list<string>; hint: visible plain-text hint under the control
         * - unit: visible unit text shown after the control (verified unit only)
         * - mono: technical value typography
         * - required, readonly, disabled: booleans
         * - attrs: extra input attributes, e.g. ['maxlength' => 255, 'min' => 1, 'autocomplete' => 'off']
         * - password: null | 'show' (masked + visibility toggle) | 'full' (adds the existing generator menu)
         * - after: html rendered inside the control row after the input (e.g. an existing trigger)
         * - class: extra row class
         *
         * @param array<string, mixed> $o
         */
        public function field(array $o): void
        {
            $id = (string)$o['id'];
            $label = (string)$o['label'];
            $type = (string)($o['type'] ?? 'text');
            $password = $o['password'] ?? null;
            $width = (string)($o['width'] ?? 'md');
            $describedBy = [];
            if (!empty($o['help'])) {
                $describedBy[] = $id . '-help';
            }
            if (!empty($o['hint'])) {
                $describedBy[] = $id . '-hint';
            }
            if (!empty($o['unit'])) {
                $describedBy[] = $id . '-unit';
            }
            $inputClass = 'mdl-textfield__input';
            if ($password === 'show') {
                $inputClass .= ' passwordfield__input-show';
            } elseif ($password === 'full') {
                $inputClass .= ' passwordfield__input';
            }
            if (!empty($o['mono'])) {
                $inputClass .= ' sp-cfg-mono';
            }
            $attrs = [
                'id' => $id,
                'name' => $o['name'] ?? $id,
                'type' => $password !== null ? 'password' : $type,
                'class' => $inputClass,
                'value' => $o['value'] ?? '',
                'required' => !empty($o['required']),
                'readonly' => !empty($o['readonly']),
                'disabled' => !empty($o['disabled']),
                'aria-describedby' => $describedBy ? implode(' ', $describedBy) : null,
            ];
            if ($password === null && in_array($type, ['text', 'url', 'email'], true)) {
                $attrs += ['spellcheck' => 'false'];
            }
            $attrs = array_merge($attrs, $o['attrs'] ?? []);

            $this->rowStart($id, $label, (string)($o['class'] ?? ''));
            echo '<div class="sp-cfg-input' . ($password !== null ? ' sp-cfg-password' : '') . ' sp-cfg-w-' . $this->esc($width) . '">';
            echo '<div class="mdl-textfield mdl-js-textfield sp-cfg-textfield"><input' . $this->attrs($attrs) . '></div>';
            echo '</div>';
            if (!empty($o['unit'])) {
                echo '<span class="sp-cfg-unit" id="' . $this->esc($id) . '-unit">' . $this->esc($o['unit']) . '</span>';
            }
            echo $o['after'] ?? '';
            if (!empty($o['help'])) {
                echo $this->help($id, $label, $o['help']);
            }
            if (!empty($o['hint'])) {
                echo '<p class="sp-cfg-hint" id="' . $this->esc($id) . '-hint">' . $this->esc($o['hint']) . '</p>';
            }
            $this->rowEnd();
        }

        /**
         * Selector row (single or multiple, dynamically populated through the existing selectize binding).
         *
         * Options: id, name, label, items (iterable<SelectItem>) or options (value => text),
         * placeholder (leading empty option), multiple, required, disabled, width, help, hint,
         * class (extra classes on the select, e.g. `select-box-deselect`), data (data-* attributes),
         * attrs, selected (array of values for `options`).
         *
         * Single selectors align with the shared underlined selectize presentation and accessibility hooks.
         *
         * @param array<string, mixed> $o
         */
        public function select(array $o): void
        {
            $id = (string)$o['id'];
            $label = (string)$o['label'];
            $multiple = !empty($o['multiple']);
            $width = (string)($o['width'] ?? 'md');
            $describedBy = [];
            if (!empty($o['help'])) {
                $describedBy[] = $id . '-help';
            }
            if (!empty($o['hint'])) {
                $describedBy[] = $id . '-hint';
            }
            $class = 'select-box ' . ($multiple ? 'sp-selectize-multi ' : '') . ($o['class'] ?? '');
            $attrs = [
                'id' => $id,
                'name' => $o['name'] ?? ($multiple ? $id . '[]' : $id),
                'class' => trim($class),
                'multiple' => $multiple ? 'multiple' : null,
                'required' => !empty($o['required']),
                'disabled' => !empty($o['disabled']),
                'aria-describedby' => $describedBy ? implode(' ', $describedBy) : null,
            ];
            foreach ($o['data'] ?? [] as $name => $value) {
                $attrs['data-' . $name] = $value;
            }
            $attrs = array_merge($attrs, $o['attrs'] ?? []);

            $this->rowStart($id, $label, 'sp-cfg-row--select' . ($multiple ? ' sp-cfg-row--multi' : ''));
            echo '<div class="sp-cfg-input sp-cfg-w-' . $this->esc($width) . '"><select' . $this->attrs($attrs) . '>';
            if (isset($o['placeholder'])) {
                echo '<option value="">' . $this->esc($o['placeholder']) . '</option>';
            }
            $selected = array_map('strval', $o['selected'] ?? []);
            $useNameAsValue = !empty($o['useNameAsValue']);
            if (isset($o['items'])) {
                /** @var SelectItem $item */
                foreach ($o['items'] as $item) {
                    $optionValue = $useNameAsValue ? $item->getName() : $item->getId();
                    $isSelected = $item->isSelected() || in_array((string)$optionValue, $selected, true);
                    echo '<option value="' . $this->esc($optionValue) . '"' . ($isSelected ? ' selected' : '') . '>'
                        . $this->esc($item->getName()) . '</option>';
                }
            }
            foreach ($o['options'] ?? [] as $value => $text) {
                echo '<option value="' . $this->esc($value) . '"' . (in_array((string)$value, $selected, true) ? ' selected' : '')
                    . '>' . $this->esc($text) . '</option>';
            }
            echo '</select></div>';
            echo $o['after'] ?? '';
            if (!empty($o['help'])) {
                echo $this->help($id, $label, $o['help']);
            }
            if (!empty($o['hint'])) {
                echo '<p class="sp-cfg-hint" id="' . $this->esc($id) . '-hint">' . $this->esc($o['hint']) . '</p>';
            }
            $this->rowEnd();
        }

        /**
         * Tag-input row for comma-separated text fields enhanced with Selectize (`#wikifilter`, `.select-items-tag`).
         * Does not wrap in `.mdl-textfield` so Selectize attaches cleanly.
         *
         * @param array<string, mixed> $o
         */
        public function tags(array $o): void
        {
            $id = (string)$o['id'];
            $label = (string)$o['label'];
            $width = (string)($o['width'] ?? 'lg');
            $describedBy = [];
            if (!empty($o['help'])) {
                $describedBy[] = $id . '-help';
            }
            if (!empty($o['hint'])) {
                $describedBy[] = $id . '-hint';
            }
            $attrs = [
                'id' => $id,
                'name' => $o['name'] ?? $id,
                'type' => 'text',
                'class' => $o['class'] ?? null,
                'value' => $o['value'] ?? '',
                'disabled' => !empty($o['disabled']),
                'aria-describedby' => $describedBy ? implode(' ', $describedBy) : null,
            ];
            foreach ($o['data'] ?? [] as $name => $value) {
                $attrs['data-' . $name] = $value;
            }
            $attrs = array_merge($attrs, $o['attrs'] ?? []);

            $this->rowStart($id, $label, trim('sp-cfg-row--select sp-cfg-row--multi ' . ($o['rowClass'] ?? '')));
            echo '<div class="sp-cfg-input sp-cfg-w-' . $this->esc($width) . '"><input' . $this->attrs($attrs) . '></div>';
            if (!empty($o['help'])) {
                echo $this->help($id, $label, $o['help']);
            }
            if (!empty($o['hint'])) {
                echo '<p class="sp-cfg-hint" id="' . $this->esc($id) . '-hint">' . $this->esc($o['hint']) . '</p>';
            }
            $this->rowEnd();
        }

        /**
         * Settings row with a switch, a persistent label and explanatory text.
         *
         * Options: id, name, label, description (string|list<string>), note (contextual plain text),
         * checked, disabled, value, attrs (extra input attributes), dependents (html rendered under the
         * row, visually related to the switch), class, status (html shown next to the label, e.g. a
         * text status), labelId, descId, noteId, prefix (trusted html such as hidden inputs).
         *
         * @param array<string, mixed> $o
         */
        public function toggle(array $o): void
        {
            $id = (string)$o['id'];
            $label = (string)$o['label'];
            $labelId = (string)($o['labelId'] ?? ($id . '-label'));
            $descId = (string)($o['descId'] ?? ($id . '-desc'));
            $noteId = (string)($o['noteId'] ?? ($id . '-note'));
            $description = (array)($o['description'] ?? []);
            $note = $o['note'] ?? null;
            $describedBy = [];
            if ($description) {
                $describedBy[] = $descId;
            }
            if ($note !== null && $note !== '') {
                $describedBy[] = $noteId;
            }
            $attrs = [
                'type' => 'checkbox',
                'id' => $id,
                'name' => $o['name'] ?? $id,
                'class' => 'mdl-switch__input',
                'value' => $o['value'] ?? null,
                'checked' => !empty($o['checked']),
                'disabled' => !empty($o['disabled']),
                'aria-labelledby' => $labelId,
                'aria-describedby' => $describedBy ? implode(' ', $describedBy) : null,
            ];
            $attrs = array_merge($attrs, $o['attrs'] ?? []);

            echo '<div class="sp-cfg-switch' . (!empty($o['class']) ? ' ' . $this->esc($o['class']) : '') . '">';
            echo '<label class="mdl-switch mdl-js-switch mdl-js-ripple-effect sp-cfg-switch__control" for="' . $this->esc($id)
                . '"><input' . $this->attrs($attrs) . '></label>';
            echo '<div class="sp-cfg-switch__text"><label class="sp-cfg-switch__label" id="' . $this->esc($labelId) . '" for="'
                . $this->esc($id) . '">' . $this->esc($label) . '</label>' . ($o['status'] ?? '');
            if ($description) {
                echo '<div class="sp-cfg-switch__desc" id="' . $this->esc($descId) . '">'
                    . implode('', array_map(fn(string $p): string => '<p>' . $this->esc($p) . '</p>', $description)) . '</div>';
            }
            if ($note !== null && $note !== '') {
                echo '<div class="sp-cfg-switch__note" id="' . $this->esc($noteId) . '">' . $this->esc((string)$note) . '</div>';
            }
            echo $o['prefix'] ?? '';
            echo '</div></div>';
            echo $o['dependents'] ?? '';
        }

        /**
         * Opens a block of fields that depend on a feature switch. Fields stay editable and are
         * always submitted; the block only shows the relationship (see `$switchId`).
         *
         * @param string $switchId Id of the controlling switch
         * @param string $label Accessible name of the dependent group
         */
        public function dependentsStart(string $switchId, string $label): void
        {
            echo '<div class="sp-cfg-dependents" role="group" aria-label="' . $this->esc($label)
                . '" data-depends-on="' . $this->esc($switchId) . '">';
        }

        public function dependentsEnd(): void
        {
            echo '</div>';
        }

        /**
         * Read-only information and status rows.
         *
         * Each row: ['label' => string, 'value' => string, 'mono' => bool, 'muted' => bool,
         * 'status' => ?array, 'html' => ?string] where `html` (trusted) replaces `value`, and `status`
         * is ['text' => string, 'tone' => success|info|warning|error|muted, 'icon' => ?string].
         *
         * @param list<array<string, mixed>> $rows
         */
        public function info(array $rows, string $class = ''): void
        {
            echo '<dl class="sp-cfg-info' . ($class !== '' ? ' ' . $this->esc($class) : '') . '">';
            foreach ($rows as $row) {
                echo '<div class="sp-cfg-info__row"><dt>' . $this->esc($row['label']) . '</dt><dd>';
                if (isset($row['html'])) {
                    echo $row['html'];
                } else {
                    $value = (string)($row['value'] ?? '');
                    if ($value !== '') {
                        if (!empty($row['mono'])) {
                            echo '<code>' . $this->esc($value) . '</code>';
                        } else {
                            $valueClass = !empty($row['muted']) ? 'sp-cfg-info__muted sp-tabular' : 'sp-tabular';
                            echo '<span class="' . $valueClass . '">' . $this->esc($value) . '</span>';
                        }
                    }
                }
                if (!empty($row['status'])) {
                    echo ((isset($row['html']) || (($row['value'] ?? '') !== '')) ? ' ' : '')
                        . $this->status($row['status']['text'], $row['status']['tone'] ?? 'muted', $row['status']['icon'] ?? null);
                }
                echo '</dd></div>';
            }
            echo '</dl>';
        }

        /**
         * Lightweight semantic status label (icon + text, never colour alone, without boxed badge chrome).
         */
        public function status(string $text, string $tone = 'muted', ?string $icon = null): string
        {
            $tone = isset(self::TONE_ICONS[$tone]) ? $tone : 'muted';

            return '<span class="sp-cfg-status sp-cfg-status--' . $tone . '">'
                . $this->icon($icon ?? self::TONE_ICONS[$tone]) . '<span>' . $this->esc($text) . '</span></span>';
        }

        /**
         * Inline semantic feedback (success, info, warning, error).
         * `error`/`warning` use role="alert"; others role="status". An empty message
         * renders a hidden live region that scripts or later requests can fill.
         *
         * @param array{id?: string, title?: ?string, hidden?: bool, html?: ?string} $o
         */
        public function notice(string $tone, string|array $text, array $o = []): void
        {
            $tone = isset(self::TONE_ICONS[$tone]) ? $tone : 'info';
            $role = in_array($tone, ['error', 'warning'], true) ? 'alert' : 'status';
            $paragraphs = (array)$text;
            echo '<div class="sp-cfg-notice sp-cfg-notice--' . $tone . '" role="' . $role . '"'
                . (isset($o['id']) ? ' id="' . $this->esc($o['id']) . '"' : '') . (!empty($o['hidden']) ? ' hidden' : '') . '>'
                . $this->icon(self::TONE_ICONS[$tone]) . '<div class="sp-cfg-notice__body">';
            if (!empty($o['title'])) {
                echo '<strong class="sp-cfg-notice__title">' . $this->esc($o['title']) . '</strong>';
            }
            foreach ($paragraphs as $paragraph) {
                echo '<p>' . $this->esc($paragraph) . '</p>';
            }
            echo ($o['html'] ?? '') . '</div></div>';
        }

        /**
         * Visible-label button. `variant`: primary (save/execute), secondary, destructive.
         *
         * Options: label, variant, icon (Material glyph), type (button|submit), id, form,
         * disabled, attrs, class. Icon is decorative: the visible label names the button.
         *
         * @param array<string, mixed> $o
         */
        public function button(array $o): string
        {
            $variant = in_array($o['variant'] ?? 'primary', ['primary', 'secondary', 'destructive'], true) ? $o['variant'] ?? 'primary' : 'primary';
            $attrs = [
                'type' => $o['type'] ?? 'button',
                'id' => $o['id'] ?? null,
                'form' => $o['form'] ?? null,
                'class' => trim('mdl-button mdl-js-button sp-cfg-btn sp-btn-' . $variant . ' ' . ($o['class'] ?? '')),
                'disabled' => !empty($o['disabled']),
            ];
            $attrs = array_merge($attrs, $o['attrs'] ?? []);

            return '<button' . $this->attrs($attrs) . '>' . (!empty($o['icon']) ? $this->icon($o['icon']) : '')
                . '<span class="sp-cfg-btn__label">' . $this->esc($o['label']) . '</span></button>';
        }

        /**
         * Shared neutral navigation Back button for placement inside an actions region.
         */
        public function backButton(string $id, string $class = '', string $icon = 'arrow_back'): string
        {
            $label = __('Back');

            return $this->button([
                'type' => 'button',
                'id' => $id,
                'variant' => 'secondary',
                'class' => trim('btn-back sp-config-secondary-action ' . $class),
                'icon' => $icon,
                'label' => $label,
                'attrs' => [
                    'aria-label' => $label,
                ],
            ]);
        }

        /**
         * Link styled as a secondary button (downloads). Icon is decorative.
         *
         * @param array<string, mixed> $o label, href, icon, id, attrs, class
         */
        public function linkButton(array $o): string
        {
            $attrs = [
                'href' => $o['href'],
                'id' => $o['id'] ?? null,
                'class' => trim('mdl-button sp-cfg-btn sp-btn-secondary ' . ($o['class'] ?? '')),
            ];
            $attrs = array_merge($attrs, $o['attrs'] ?? []);

            return '<a' . $this->attrs($attrs) . '>' . (!empty($o['icon']) ? $this->icon($o['icon']) : '')
                . '<span class="sp-cfg-btn__label">' . $this->esc($o['label']) . '</span></a>';
        }

        /**
         * Administrative action region placed next to the content it affects.
         *
         * @param list<string> $buttons Already rendered buttons (see {@see button()})
         * @param array{id?: string, label?: string, note?: string} $o
         */
        public function actions(array $buttons, array $o = []): void
        {
            echo '<div class="sp-cfg-actions"' . (isset($o['id']) ? ' id="' . $this->esc($o['id']) . '"' : '')
                . (isset($o['label']) ? ' role="group" aria-label="' . $this->esc($o['label']) . '"' : '') . '>'
                . implode('', $buttons);
            if (!empty($o['note'])) {
                echo '<p class="sp-cfg-actions__note">' . $this->esc($o['note']) . '</p>';
            }
            echo '</div>';
        }

        /**
         * Technical value block (command line, identifier) with optional copy affordance.
         */
        public function code(string $id, string $value): string
        {
            return '<pre class="sp-cfg-code" id="' . $this->esc($id) . '" tabindex="0"><code>' . $this->esc($value) . '</code></pre>';
        }
    }
}

return new SpConfigKit();
