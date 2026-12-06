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

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Modules\Web\Mvc\View\TemplateInterface;

use function SP\__;

/**
 * @var ConfigDataInterface $configData
 * @var callable $_getvar
 * @var TemplateInterface $this
 */

/** @var SpConfigKit $ui */
$ui = require __DIR__ . '/config-kit.inc';
?>
<form method="post" name="frmWiki" id="frmWiki" class="form-action sp-cfg-form"
      data-onsubmit="config/save"
      data-action-route="configWiki/save"
      data-hash="">
    <?php
    $ui->sectionStart(
        'accounts-wiki',
        __('Wiki'),
        __('Links accounts whose names match a configured prefix to entries in an external Wiki.'),
        'folder'
    );

    $ui->toggle([
        'id' => 'wiki_enabled',
        'label' => __('Enable Wiki links'),
        'description' => __('Enables the option to add a link to search for results in an external Wiki.'),
        'checked' => $configData->isWikiEnabled(),
    ]);

    $ui->dependentsStart('wiki_enabled', __('Wiki'));
    $ui->field([
        'id' => 'wiki_searchurl',
        'name' => 'wiki_searchurl',
        'type' => 'url',
        'width' => 'xl',
        'mono' => true,
        'label' => __('Wiki search URL'),
        'value' => $configData->getWikiSearchurl() ?? '',
        'help' => [
            __('URL that Wiki uses for making an entry searching.'),
            __('The client\'s name is used as parameter.'),
            __('Example:') . ' https://wiki.example.org/search.php?phrase=',
        ],
        'attrs' => [
            'maxlength' => 255,
        ],
    ]);

    $ui->field([
        'id' => 'wiki_pageurl',
        'name' => 'wiki_pageurl',
        'type' => 'url',
        'width' => 'xl',
        'mono' => true,
        'label' => __('Wiki page URL'),
        'value' => $configData->getWikiPageurl() ?? '',
        'help' => [
            __('URL that Wiki uses for accessing to the entry details.'),
            __('Account\'s name is used as parameter of Wiki search variable.'),
            __('Example:') . ' https://wiki.example.org/show.php?name=',
        ],
        'attrs' => [
            'maxlength' => 255,
        ],
    ]);

    $ui->tags([
        'id' => 'wikifilter',
        'name' => 'wiki_filter',
        'width' => 'lg',
        'label' => __('Account name prefix'),
        'value' => implode(',', $configData->getWikiFilter()),
        'help' => [
            __('Prefix to determine which accounts have a link to the Wiki.'),
            __('Examples:') . ' serv- | srv- | vm-',
        ],
    ]);
    $ui->dependentsEnd();

    $ui->sectionEnd();

    $ui->actions(
        [
            $ui->button([
                'type' => 'submit',
                'form' => 'frmWiki',
                'variant' => 'primary',
                'icon' => 'save',
                'label' => __('Save Wiki settings'),
            ]),
        ],
        [
            'note' => __('Wiki URLs and prefixes are saved only while Wiki links are enabled.'),
        ]
    );
    ?>
</form>
