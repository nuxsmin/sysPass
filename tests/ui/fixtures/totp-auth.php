<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Totp\Dtos\TotpEnrollment;
use SP\Domain\Totp\Ports\TotpEnrollmentRepository;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserService;

$root = dirname(__DIR__, 3);
$runRoot = getenv('SP_UI_RUN_ROOT');
$runId = getenv('SP_UI_RUN_ID');
$database = getenv('DATABASE_NAME');
$tempRoot = getenv('SP_UI_TEMP_ROOT');
$origin = getenv('SP_UI_TOTP_ORIGIN');
if (!is_string($runRoot) || !is_string($tempRoot) || realpath($tempRoot) !== $tempRoot
    || dirname($runRoot) !== $tempRoot || !preg_match('/^sp-ui-smoke\.[A-Za-z0-9]+$/D', basename($runRoot))
    || realpath($runRoot) !== $runRoot || !is_string($runId)
    || trim((string)@file_get_contents($runRoot . '/owner')) !== $runId
    || !is_string($database) || !preg_match('/^sp_ui_[0-9a-f]{12}$/D', $database)
    || !is_string($origin) || !preg_match('#^https?://127\.0\.0\.1:[0-9]+$#D', $origin)
    || getenv('DATABASE_HOST') !== 'db') {
    throw new RuntimeException('TOTP fixture requires a runner-owned disposable instance');
}

define('APP_ROOT', $root);
define('APP_MODULE', 'cli');
$container = require $root . '/lib/Base.php';
$fixture = json_decode((string)file_get_contents(__DIR__ . '/e2e-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$provider = getenv('SP_UI_TOTP_PROVIDER') ?: 'browser';
if (!in_array($provider, ['browser', 'local', 'ldap'], true)) {
    throw new RuntimeException('Invalid synthetic authentication provider');
}
$configFiles = $container->get(ConfigFileService::class);
$config = $configFiles->getConfigData();
$databaseFallback = $provider === 'ldap' && getenv('SP_UI_LDAP_FALLBACK_DISABLE_CHECK') === '1';
$applySettings = static function () use ($configFiles, $config, $origin, $provider, $databaseFallback): void {
    $config->setApplicationUrl($origin)
        ->setAuthBasicEnabled($provider === 'browser')
        ->setAuthBasicAutoLoginEnabled($provider === 'browser')
        ->setLdapEnabled($provider === 'ldap')
        ->setLdapDatabaseEnabled($databaseFallback);
    if (getenv('SP_UI_DEMO_EDIT_CHECK') === '1') {
        $config->setDemoEnabled(true);
    }
    if ($provider === 'ldap') {
        $config->setLdapServer('ldap')->setLdapType(1)->setLdapBindUser('cn=admin,dc=example,dc=test')
            ->setLdapBindPass('synthetic-only')->setLdapBase('dc=example,dc=test')
            ->setLdapGroup('*')->setLdapTlsEnabled(false);
    }
    $configFiles->save($config);
};
if (getenv('SP_UI_UAT_HTTPS') === '1') {
    if ($provider !== 'local' || !str_starts_with($origin, 'https://')
        || $config->getDbHost() !== 'db' || $config->getDbName() !== $database
        || $config->getDbPort() !== 3306 || $config->getDbSocket()) {
        throw new RuntimeException('UAT settings require the run-owned database and HTTPS origin');
    }
    $config->setDebug(false)->setLogEnabled(false)->setSyslogEnabled(false)
        ->setSyslogRemoteEnabled(false)->setMailEnabled(false)
        ->setCheckUpdates(false)->setCheckNotices(false);
}
if (($argv[1] ?? null) === '--settings-only') {
    if (getenv('SP_UI_UAT_HTTPS') !== '1') {
        throw new RuntimeException('Settings-only mode requires an HTTPS UAT instance');
    }
    $applySettings();
    echo "HTTPS UAT settings ready\n";
    exit;
}
if ($provider === 'ldap') {
    $directory = ldap_connect('ldap://ldap:389');
    ldap_set_option($directory, LDAP_OPT_PROTOCOL_VERSION, 3);
    $ready = false;
    for ($attempt = 0; $attempt < 45; $attempt++) {
        if (@ldap_bind($directory, 'cn=admin,dc=example,dc=test', 'synthetic-only')) {
            $ready = true;
            break;
        }
        sleep(1);
    }
    if (!$ready) {
        throw new RuntimeException('Unable to initialize synthetic LDAP directory');
    }
    foreach (['admin', 'demo', 'restricted'] as $account) {
        $credential = $fixture['credentials'][$account];
        if (!ldap_add($directory, 'uid=' . $credential['login'] . ',dc=example,dc=test', [
            'objectClass' => ['inetOrgPerson'], 'uid' => $credential['login'],
            'cn' => 'Synthetic ' . $account, 'sn' => $account,
            'userPassword' => $databaseFallback && $account === 'admin'
                ? 'synthetic directory-only password' : $credential['password'],
        ])) {
            throw new RuntimeException('Unable to add synthetic LDAP user');
        }
    }
    ldap_unbind($directory);
}
$lock = $container->get(MasterPasswordRequestLock::class);
$lock->acquire();
try {
    $container->get(MasterKeyStore::class)->set($fixture['credentials']['admin']['masterPassword']);
    if ($provider === 'browser' && getenv('SP_UI_DELEGATED_USER_EDIT_CHECK') === '1') {
        $profile = (new ProfileData())->setAccView(true)->setMgmUsers(true);
        $updateProfile = $container->get(DbStorageHandler::class)->getConnection()
            ->prepare('UPDATE UserProfile SET profile = ? WHERE id = ?');
        $updateProfile->execute([$profile->toJson(), $fixture['ids']['profiles']['demo']]);
        if ($updateProfile->rowCount() !== 1) {
            throw new RuntimeException('Unable to prepare the synthetic delegated user profile');
        }
    }
    if ($databaseFallback) {
        $markLdap = $container->get(DbStorageHandler::class)->getConnection()
            ->prepare('UPDATE User SET isLdap = 1 WHERE id = ?');
        $markLdap->execute([$fixture['ids']['users']['admin']]);
        if ($markLdap->rowCount() !== 1) {
            throw new RuntimeException('Unable to mark the database fallback fixture as LDAP-backed');
        }
    }
    $enrollments = $container->get(TotpEnrollmentRepository::class);
    $enrollment = new TotpEnrollment($fixture['ids']['users']['admin'], true, $fixture['totpSeed']);
    $enrollments->create($enrollment);
    if ($enrollments->find($enrollment->userId) != $enrollment) {
        throw new RuntimeException('Synthetic TOTP enrollment did not round-trip');
    }
    $enrollments->create(new TotpEnrollment($fixture['ids']['users']['demo'], true, $fixture['totpSeed']));
    $enrollments->create(new TotpEnrollment($fixture['ids']['users']['restricted'], false, $fixture['totpSeed']));
    if ($provider === 'browser') {
        foreach ([
            'trustedHttpLogout' => 'Synthetic HTTP logout user',
            'trustedHttpActivation' => 'Synthetic HTTP activation user',
        ] as $key => $name) {
            $credential = $fixture[$key];
            $userId = $container->get(UserService::class)->createWithMasterPass(
                new User([
                    'name' => $name,
                    'login' => $credential['login'],
                    'userGroupId' => $fixture['ids']['groups']['restricted'],
                    'userProfileId' => $fixture['ids']['profiles']['restricted'],
                ]),
                $credential['password'],
                $fixture['credentials']['admin']['masterPassword'],
            );
            if ($enrollments->find($userId) !== null) {
                throw new RuntimeException('Synthetic HTTP fixture user must start unenrolled');
            }
            if ($key === 'trustedHttpActivation') {
                $enrollments->create(new TotpEnrollment($userId, false, $fixture['totpSeed']));
            }
        }
    }
    $disable = $container->get(DbStorageHandler::class)->getConnection()
        ->prepare('UPDATE User SET isDisabled = 1 WHERE id = ?');
    $disable->execute([$fixture['ids']['users']['restricted']]);
    if ($disable->rowCount() !== 1) {
        throw new RuntimeException('Unable to disable synthetic restricted user');
    }
    $applySettings();
} finally {
    $lock->release();
}
echo "Synthetic TOTP and HTTP authentication fixture ready\n";
