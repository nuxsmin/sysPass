<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

use function SP\__;

$tabs = $_getvar('tabs');
$active = $_getvar('activeTab');
$active = isset($tabs[$active]) ? $active : array_key_first($tabs);
$route = $_getvar('tabsRoute');
$tabSetClass = match (true) {
    $gridTabs => ' sp-management-tabs',
    in_array($route, ['configManager/index', 'userSettingsManager/index'], true) => ' sp-config-tabs',
    default => '',
};
$tabSetId = 'tabs-' . bin2hex(random_bytes(8));
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$label = $_getvar('tabsLabel') ?? match ($route) {
    'accessManager/index' => 'Access Management',
    'itemManager/index' => 'Item Management',
    'securityManager/index' => 'Security',
    'configManager/index' => 'Configuration',
    default => 'Settings',
};
?>
<?php if ($active === null): ?>
    <p><?= $escape(__('No sections available')) ?></p>
<?php else: ?>
    <div id="<?= $tabSetId ?>" class="mdl-tabs is-upgraded<?= $tabSetClass ?>" data-tab-set>
        <div class="mdl-tabs__tab-bar" role="tablist" data-tab-list aria-label="<?= $escape(__($label)) ?>">
            <?php foreach ($tabs as $index => $tab): ?>
                <a id="<?= $tabSetId ?>-tab-<?= $index ?>" href="#<?= $tabSetId ?>-panel-<?= $index ?>" role="tab"
                   class="mdl-tabs__tab<?= $index === $active ? ' is-active' : '' ?>"
                   aria-controls="<?= $tabSetId ?>-panel-<?= $index ?>" aria-selected="<?= $index === $active ? 'true' : 'false' ?>"
                   tabindex="<?= $index === $active ? '0' : '-1' ?>"><?= $escape($tab->getTitle()) ?></a>
            <?php endforeach; ?>
        </div>
        <?php foreach ($tabs as $index => $tab): ?>
            <div id="<?= $tabSetId ?>-panel-<?= $index ?>" class="mdl-tabs__panel<?= $index === $active ? ' is-active' : '' ?>"
                 role="tabpanel" aria-labelledby="<?= $tabSetId ?>-tab-<?= $index ?>" tabindex="0"
                 data-tab-route="<?= $escape($route) ?>" data-tab-index="<?= $index ?>"<?= $index === $active ? '' : ' hidden' ?>>
                <?php if ($gridTabs):
                    $data = $tab;
                    include __DIR__ . '/../grid/datagrid-grid.inc';
                else: ?>
                    <div class="tab-data"><?= $tab->render() ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
