<?php
// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

use SP\Modules\Web\Html\ContextualHelp;

use function SP\__;

echo ContextualHelp::render($searchHelpId, ucwords(__('Special parameters')), [
    __('You could use either one or several special parameters separated by blank spaces'),
    ['examples' => [
        'user:"login"' => __('Search for accounts which \'login\' has access rights'),
        'owner:"login"' => __('Get the accounts in which user login "login" is the owner'),
        'group:"group_name"' => __('Search for accounts which \'group_name\' has access rights'),
        'maingroup:"group_name"' => __('Get the accounts in which main group "group_name" is set'),
        'file:"file_name"' => __('Search for accounts which contain a file with the name \'file_name\''),
        'client:"client_name"' => __('Search for accounts by client name'),
        'category:"category_name"' => __('Search for accounts by category name'),
        'id:"account_id"' => __('Returns the account for the given ID'),
        'name_regex:"regex"' => __('Search for accounts name by regular expression'),
        'is|not:expired' => __('Search for accounts with expired password'),
        'is|not:private' => __('Get private accounts for current user'),
        'op:and|or' => __('Operator for special parameters'),
    ]],
]);
