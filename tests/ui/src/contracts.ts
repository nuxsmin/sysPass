// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
export type ActionFormat = 'json' | 'html' | 'none';

export interface ActionSpec {
  route: string;
  format?: ActionFormat;
  content?: string[];
  exactRoute?: string;
  renderedMarkup?: boolean;
  page?: boolean;
  emptyBodyFails?: boolean;
}

export type Condition =
  | { kind: 'visible' | 'hidden'; selector: string; label?: string }
  | { kind: 'count'; selector: string; min?: number; max?: number; label?: string }
  | { kind: 'text'; selector: string; contains: string; label?: string }
  | { kind: 'class'; selector: string; name: string; label?: string }
  | { kind: 'attribute'; selector: string; name: string; value?: string; label?: string };

export interface PageContract {
  environment?: 'anonymous' | 'authenticated';
  name: string;
  actions: ActionSpec[];
  conditions: Condition[];
}

/**
 * Anonymous login page. It deliberately has no `#content` requirement: the
 * login and installer pages render outside the authenticated shell.
 */
export function loginContract(): PageContract {
  return {
    name: 'anonymous login',
    environment: 'anonymous',
    actions: [
      { route: 'login/index', format: 'html' },
    ],
    conditions: [
      { kind: 'visible', selector: '#box-login' },
      { kind: 'attribute', selector: '#frmLogin', name: 'method', value: 'post' },
      { kind: 'attribute', selector: '#frmLogin', name: 'data-onsubmit', value: 'main/login' },
      { kind: 'attribute', selector: '#frmLogin', name: 'data-route', value: 'login/login' },
      { kind: 'visible', selector: '#user' },
      { kind: 'visible', selector: '#pass' },
      { kind: 'visible', selector: '#btnLogin' },
      { kind: 'attribute', selector: '#frmLogin input[name="isAjax"]', name: 'value', value: '1' },
      { kind: 'hidden', selector: '#wrap-loading' },
    ],
  };
}

/**
 * Normal browser installer page. It is rendered outside the authenticated
 * shell, so it must not require `#content`. The current required fields and
 * Master Password confirmation are asserted before the spec submits anything.
 */
export function installPageContract(): PageContract {
  return {
    name: 'installer page',
    environment: 'anonymous',
    actions: [
      {
        route: 'install/index',
        format: 'html',
        content: ['id="frmInstall"', 'data-route="install/install"', 'id="masterpasswordR"'],
      },
    ],
    conditions: [
      { kind: 'visible', selector: '#frmInstall' },
      { kind: 'attribute', selector: '#frmInstall', name: 'data-onsubmit', value: 'main/install' },
      { kind: 'attribute', selector: '#frmInstall', name: 'data-route', value: 'install/install' },
      { kind: 'visible', selector: 'input[name="adminlogin"]' },
      { kind: 'count', selector: 'input[name="adminpass"]', min: 1 },
      { kind: 'count', selector: 'input[name="masterpassword"]', min: 1 },
      { kind: 'visible', selector: 'input[name="masterpasswordr"]' },
      { kind: 'visible', selector: 'input[name="dbuser"]' },
      { kind: 'visible', selector: 'input[name="dbpass"]' },
      { kind: 'visible', selector: 'input[name="dbname"]' },
      { kind: 'visible', selector: 'input[name="dbhost"]' },
      { kind: 'count', selector: 'select[name="sitelang"]', min: 1 },
      { kind: 'visible', selector: 'label[for="hostingmode"]' },
      { kind: 'count', selector: 'input[name="hostingmode"]', min: 1 },
      { kind: 'count', selector: '#hostingmode:checked', max: 0, label: 'hosting mode is not selected by this spec' },
      { kind: 'hidden', selector: '#wrap-loading' },
    ],
  };
}

/**
 * Authenticated shell on the freshly installed wizard instance. It has no
 * seeded accounts yet, so the automatic `account/indexFragment` action must produce
 * the empty-state content rather than the seeded fixture rows. The boot,
 * notification action and shell roots are the same positive contract as the
 * seeded suite.
 */
export function installShellContract(): PageContract {
  return {
    name: 'freshly installed shell',
    environment: 'authenticated',
    actions: [
      navigationAction('in-shell', 'account/index', ['No records found', 'data-sp-view="account-search"']),
      { route: 'items/notifications', format: 'json' },
    ],
    conditions: [
      { kind: 'class', selector: 'body', name: 'main' },
      { kind: 'visible', selector: '#wrap' },
      { kind: 'visible', selector: '#content' },
      { kind: 'attribute', selector: '#content', name: 'data-page' },
      { kind: 'attribute', selector: '#content > [data-sp-view="account-search"]', name: 'data-sp-mounted', value: 'account-search' },
      { kind: 'visible', selector: '#searchbox' },
      { kind: 'visible', selector: '#res-content' },
      { kind: 'text', selector: '#res-content', contains: 'No records found' },
      { kind: 'hidden', selector: '#wrap-loading' },
    ],
  };
}

export interface ShellContractOptions {
  parentAccount: string;
  childAccount: string;
  client: string;
  category: string;
}

export type AccountNavigationMode = 'in-shell' | 'direct';
interface AccountPageContractOptions {
  mode: AccountNavigationMode;
  accountId: number;
  accountName: string;
  parentAccount: string;
  childFile: string;
}

function navigationAction(mode: AccountNavigationMode, page: string, content: string[], id?: number): ActionSpec {
  const route = mode === 'direct' ? page : page + 'Fragment';
  const exactRoute = id === undefined ? route : route + '/' + id;
  return mode === 'direct'
    ? { route, exactRoute, format: 'html', page: true, content }
    : { route, exactRoute, format: 'json', renderedMarkup: true, content };
}

function contentPageCondition(mode: AccountNavigationMode, page: string): Condition[] {
  return mode === 'direct'
    ? [{ kind: 'attribute', selector: '#content', name: 'data-page', value: page }]
    : [];
}

function accountCommonConditions(mode: AccountNavigationMode, page: string): Condition[] {
  return [
    { kind: 'visible', selector: '#content' },
    ...contentPageCondition(mode, page),
    { kind: 'count', selector: '#content > *', min: 1, max: 1 },
    { kind: 'attribute', selector: `#content > [data-sp-view="${page}"]`, name: 'data-sp-mounted', value: page },
    { kind: 'hidden', selector: '#wrap-loading' },
  ];
}

function parentSelectConditions(
  parentAccount: string,
  itemId: string,
  expectOptionList = false,
): Condition[] {
  const selectedOrListedOption: Condition = {
    kind: 'count',
    selector: [
      `#parent_account_id + .selectize-control .item:has-text("${parentAccount}")`,
      `#parent_account_id + .selectize-control .option:has-text("${parentAccount}")`,
    ].join(', '),
    min: 1,
    label: 'eligible seeded parent-account option',
  };

  return [
    {
      kind: 'attribute',
      selector: '#parent_account_id',
      name: 'data-action-route',
      value: 'items/accountsUser',
    },
    {
      kind: 'attribute',
      selector: '#parent_account_id',
      name: 'data-item-id',
      value: itemId,
    },
    ...(expectOptionList
      ? [
          {
            kind: 'count' as const,
            selector: '#parent_account_id + .selectize-control .option',
            // Account::getForUser() excludes child accounts, so the seeded fixture yields 1 eligible parent account.
            min: 1,
            label: 'linked-account options produced by items/accountsUser',
          },
        ]
      : []),
    selectedOrListedOption,
  ];
}

function accountFileConditions(accountId: number, childFile: string): Condition[] {
  return [
    {
      kind: 'attribute',
      selector: '#list-account-files',
      name: 'data-action-route',
      value: 'accountFile/list',
    },
    {
      kind: 'attribute',
      selector: '#list-account-files',
      name: 'data-item-id',
      value: String(accountId),
    },
    {
      kind: 'text',
      selector: '#list-account-files',
      contains: childFile,
      label: 'seeded file-list content produced by accountFile/list',
    },
  ];
}

/**
 * Account view page. Both navigation modes must complete the account view,
 * its file list and the linked-account option load; a static panel or the
 * select's placeholder option cannot satisfy the contract.
 */
export function accountViewContract({
  mode,
  accountId,
  accountName,
  parentAccount,
  childFile,
}: AccountPageContractOptions): PageContract {
  return {
    name: `account view (${mode})`,
    environment: 'authenticated',
    actions: [
      navigationAction(mode, 'account/view', [accountName, 'Account Details', 'data-sp-view="account-view"'], accountId),
      { route: 'accountFile/list', format: 'html', content: [childFile] },
      { route: 'items/accountsUser', format: 'json', content: [parentAccount] },
    ],
    conditions: [
      ...accountCommonConditions(mode, 'account-view'),
      { kind: 'text', selector: '#title', contains: 'Account Details' },
      { kind: 'attribute', selector: '#frmAccount', name: 'data-onsubmit', value: 'account/save' },
      { kind: 'attribute', selector: '#frmAccount', name: 'data-action-route', value: '' },
      {
        kind: 'attribute',
        selector: '#frmAccount',
        name: 'data-item-id',
        value: String(accountId),
      },
      ...accountFileConditions(accountId, childFile),
      ...parentSelectConditions(parentAccount, String(accountId)),
    ],
  };
}

/**
 * New-account page. It has no account id yet, so accountFile/list must not be
 * expected; the seeded linked-account options must still be action-produced.
 */
export function accountCreateContract({
  mode,
  parentAccount,
}: Pick<AccountPageContractOptions, 'mode' | 'parentAccount'>): PageContract {
  return {
    name: `account create (${mode})`,
    environment: 'authenticated',
    actions: [
      navigationAction(mode, 'account/create', ['New Account', 'data-sp-view="account-create"', 'data-action-route="account/saveCreate"']),
      { route: 'items/accountsUser', format: 'json', content: [parentAccount] },
    ],
    conditions: [
      ...accountCommonConditions(mode, 'account-create'),
      { kind: 'text', selector: '#title', contains: 'New Account' },
      { kind: 'attribute', selector: '#frmAccount', name: 'data-onsubmit', value: 'account/save' },
      {
        kind: 'attribute',
        selector: '#frmAccount',
        name: 'data-action-route',
        value: 'account/saveCreate',
      },
      { kind: 'attribute', selector: '#frmAccount', name: 'data-item-id', value: '' },
      ...parentSelectConditions(parentAccount, '0', true),
    ],
  };
}

/**
 * Account edit page. Both the seeded file list and the linked-account options
 * are required in both navigation modes.
 */
export function accountEditContract({
  mode,
  accountId,
  accountName,
  parentAccount,
  childFile,
}: AccountPageContractOptions): PageContract {
  return {
    name: `account edit (${mode})`,
    environment: 'authenticated',
    actions: [
      navigationAction(mode, 'account/edit', [accountName, 'Edit Account', 'data-sp-view="account-edit"', 'data-action-route="account/saveEdit"'], accountId),
      { route: 'accountFile/list', format: 'html', content: [childFile] },
      { route: 'items/accountsUser', format: 'json', content: [parentAccount] },
    ],
    conditions: [
      ...accountCommonConditions(mode, 'account-edit'),
      { kind: 'text', selector: '#title', contains: 'Edit Account' },
      { kind: 'attribute', selector: '#frmAccount', name: 'data-onsubmit', value: 'account/save' },
      {
        kind: 'attribute',
        selector: '#frmAccount',
        name: 'data-action-route',
        value: 'account/saveEdit',
      },
      {
        kind: 'attribute',
        selector: '#frmAccount',
        name: 'data-item-id',
        value: String(accountId),
      },
      ...accountFileConditions(accountId, childFile),
      ...parentSelectConditions(parentAccount, String(accountId)),
    ],
  };
}

/**
 * Authenticated shell after its automatic Page-load Actions.
 *
 * The account rows are action-produced content, not static shell markup, so a
 * static panel heading or placeholder options cannot satisfy the contract.
 */
export function shellContract({
  parentAccount,
  childAccount,
  client,
  category,
}: ShellContractOptions, mode: AccountNavigationMode = 'in-shell'): PageContract {
  return {
    name: 'authenticated shell',
    environment: 'authenticated',
    actions: [
      navigationAction(mode, 'account/index', [parentAccount, childAccount, client, category, 'data-sp-view="account-search"', 'data-onsubmit="account/search"']),
      { route: 'items/notifications', format: 'json' },
    ],
    conditions: [
      { kind: 'class', selector: 'body', name: 'main' },
      { kind: 'visible', selector: '#wrap' },
      { kind: 'visible', selector: '#content' },
      { kind: 'attribute', selector: '#content', name: 'data-page' },
      { kind: 'count', selector: '#content > [data-sp-view="account-search"][data-sp-mounted="account-search"] #frmSearch[data-onsubmit="account/search"]', min: 1, max: 1 },
      { kind: 'count', selector: '#search-rows .account-label', min: 2, label: 'seeded account rows' },
      { kind: 'text', selector: '#content', contains: parentAccount },
      { kind: 'text', selector: '#content', contains: childAccount },
      { kind: 'text', selector: '#content', contains: client },
      { kind: 'text', selector: '#content', contains: category },
      { kind: 'hidden', selector: '#wrap-loading' },
    ],
  };
}

/**
 * Shared Tier B in-shell contract helpers.
 *
 * Tier B indexes are loaded through the authenticated shell. The returned
 * fragment replaces `#content`, so every contract requires the index's own
 * root/content and proves that the previous account-search content is gone.
 */
function tierBStaleShellCondition(): Condition {
  return {
    kind: 'count',
    selector: '#content #search-rows',
    max: 0,
    label: 'stale account shell content must be replaced by the index',
  };
}

function tierBTriggerCondition(
  selector: string,
  name: string,
  value: string,
): Condition {
  return { kind: 'attribute', selector, name, value, label: `${selector} dispatch ${name}=${value}` };
}

function tierBTabConditions(route: string, gridSelectors: string[]): Condition[] {
  return [
    { kind: 'visible', selector: '#content' },
    tierBStaleShellCondition(),
    { kind: 'count', selector: `#content [data-tab-route="${route}"]`, min: 1, label: `${route} tab root` },
    { kind: 'count', selector: '#content [data-tab-list]', min: 1, label: 'index tab headers' },
    { kind: 'count', selector: '#content [data-tab-index="0"]', min: 1, label: 'first index tab panel' },
    ...gridSelectors.map(
      (selector): Condition => ({
        kind: 'count',
        selector: `#content ${selector}`,
        min: 1,
        label: `${route} content ${selector}`,
      }),
    ),
  ];
}

function tierBTabAction(route: string, content: string[]): ActionSpec {
  return { route, format: 'html', content: [`data-tab-route="${route}"`, ...content] };
}

/**
 * Access manager (`accessManager/index`): users, groups, profiles and API
 * tokens are rendered as tabs. Require the users and profiles grids so a bare
 * tab shell or stale account list cannot satisfy the contract.
 */
export function accessManagerContract(): PageContract {
  const route = 'accessManager/index';

  return {
    name: route,
    actions: [tierBTabAction(route, ['id="data-table-tblUsers"', 'id="data-table-tblProfiles"'])],
    conditions: [
      ...tierBTabConditions(route, ['#data-table-tblUsers', '#data-table-tblProfiles']),
      tierBTriggerCondition('#btn-5002', 'data-route', route),
      tierBTriggerCondition('#btn-5002', 'data-view', 'datatabs'),
    ],
  };
}

/**
 * Item manager (`itemManager/index`): categories and clients are required
 * action-produced grids inside the tab shell.
 */
export function itemManagerContract(): PageContract {
  const route = 'itemManager/index';

  return {
    name: route,
    actions: [tierBTabAction(route, ['id="data-table-tblCategories"', 'id="data-table-tblClients"'])],
    conditions: [
      ...tierBTabConditions(route, ['#data-table-tblCategories', '#data-table-tblClients']),
      tierBTriggerCondition('#btn-5001', 'data-route', route),
      tierBTriggerCondition('#btn-5001', 'data-view', 'datatabs'),
    ],
  };
}

/**
 * Security manager (`securityManager/index`): event log and track grids are
 * required action-produced content.
 */
export function securityManagerContract(): PageContract {
  const route = 'securityManager/index';

  return {
    name: route,
    actions: [tierBTabAction(route, ['id="data-table-tblEventLog"', 'id="data-table-tblTracks"'])],
    conditions: [
      ...tierBTabConditions(route, ['#data-table-tblEventLog', '#data-table-tblTracks']),
      tierBTriggerCondition('#btn-5003', 'data-route', route),
      tierBTriggerCondition('#btn-5003', 'data-view', 'datatabs'),
    ],
  };
}

/**
 * Configuration manager (`configManager/index`): the general configuration
 * form is required action-produced content.
 */
export function configManagerContract(): PageContract {
  const route = 'configManager/index';

  return {
    name: route,
    actions: [tierBTabAction(route, ['id="frmConfig"', 'data-action-route="configGeneral/save"'])],
    conditions: [
      ...tierBTabConditions(route, ['#frmConfig']),
      tierBTriggerCondition('#btn-config', 'data-route', route),
      tierBTriggerCondition('#btn-config', 'data-view', 'config'),
    ],
  };
}

/**
 * Notification index (`notification/index`): its own header and notification
 * grid are required.
 */
/**
 * Notification and plugin indexes share the same header/grid shape. Keep one
 * builder so their positive contracts cannot drift apart.
 */
function tierBGridContract({
  route,
  title,
  gridId,
  trigger,
  attributes,
}: {
  route: string;
  title: string;
  gridId: string;
  trigger: string;
  attributes: Record<string, string>;
}): PageContract {
  return {
    name: route,
    actions: [
      {
        route,
        format: 'html',
        content: ['class="datagrid-header-title"', title, `id="${gridId}"`],
      },
    ],
    conditions: [
      { kind: 'visible', selector: '#content' },
      tierBStaleShellCondition(),
      { kind: 'visible', selector: '#content .datagrid-header-title' },
      { kind: 'text', selector: '#content .datagrid-header-title', contains: title },
      { kind: 'visible', selector: `#content #${gridId}` },
      ...Object.entries(attributes).map(([name, value]) =>
        tierBTriggerCondition(trigger, name, value),
      ),
    ],
  };
}

export function notificationContract(): PageContract {
  return tierBGridContract({
    route: 'notification/index',
    title: 'Notifications',
    gridId: 'data-table-tblNotifications',
    trigger: '#notifications',
    attributes: {
      'data-route': 'notification/index',
      'data-view': 'notifications',
    },
  });
}

/**
 * User settings (`userSettingsManager/index`): the preferences tab and form
 * are required action-produced content.
 */
export function userSettingsManagerContract(): PageContract {
  const route = 'userSettingsManager/index';

  return {
    name: route,
    actions: [
      navigationAction('in-shell', route, ['id="frmPreferences"', 'id="sel-userlang"', 'data-sp-view="user-settings"']),
    ],
    conditions: [
      ...tierBTabConditions(route, ['#frmPreferences', '#sel-userlang']),
      { kind: 'attribute', selector: '#content > [data-sp-view="user-settings"]', name: 'data-sp-mounted', value: 'user-settings' },
      { kind: 'text', selector: '#content #title', contains: 'Site' },
      tierBTriggerCondition('#btnPrefs', 'data-action-route', route),
      tierBTriggerCondition('#btnPrefs', 'data-onclick', 'user/showSettings'),
    ],
  };
}

/**
 * Plugin index (`plugin/index`): its own header and plugin grid are required.
 */
export function pluginContract(): PageContract {
  return tierBGridContract({
    route: 'plugin/index',
    title: 'Plugins',
    gridId: 'data-table-tblPlugins',
    trigger: '#btn-1101',
    attributes: {
      'data-route': 'plugin/index',
      'data-view': 'plugin',
    },
  });
}
