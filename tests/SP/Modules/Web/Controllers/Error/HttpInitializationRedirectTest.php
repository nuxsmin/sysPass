<?php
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

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\Error;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Real HTTP redirect and logout tests executed against an isolated
 * PHP built-in web server (`php -S`) without modifying repository config files.
 */
#[Group('integration')]
final class HttpInitializationRedirectTest extends TestCase
{
    private static string $tempDir = '';
    private static string $hostPort = '';
    /** @var resource|null */
    private static $serverProcess = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$tempDir = sys_get_temp_dir() . '/sp-http-redirect-' . bin2hex(random_bytes(6));
        mkdir(self::$tempDir, 0700);
        mkdir(self::$tempDir . '/cache', 0777, true);
        mkdir(self::$tempDir . '/sessions', 0777, true);
        mkdir(self::$tempDir . '/config', 0777, true);

        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($probe, 'Failed to allocate ephemeral port: ' . $errstr);
        $boundName = stream_socket_get_name($probe, false);
        fclose($probe);

        self::assertIsString($boundName);
        self::$hostPort = $boundName;

        $routerPath = self::$tempDir . '/router.php';
        file_put_contents($routerPath, self::buildRouterScript(REAL_APP_ROOT, self::$tempDir));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', self::$tempDir . '/server-stdout.log', 'a'],
            2 => ['file', self::$tempDir . '/server-stderr.log', 'a'],
        ];

        $env = array_merge($_ENV, getenv());
        $env['CONFIG_PATH'] = self::$tempDir . '/config';
        $env['CONFIG_FILE'] = self::$tempDir . '/config/config.xml';
        $env['LOG_FILE'] = self::$tempDir . '/syspass.log';
        unset($env['ACTIONS_FILE'], $env['MIMETYPES_FILE']);

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'error_reporting=24575', '-S', self::$hostPort, $routerPath],
            $descriptors,
            $pipes,
            REAL_APP_ROOT,
            $env
        );
        self::assertIsResource($process, 'Failed to start php -S subprocess');
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        self::$serverProcess = $process;

        $ready = false;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $sock = @stream_socket_client('tcp://' . self::$hostPort, $eNo, $eStr, 0.2);
            if ($sock !== false) {
                fclose($sock);
                $ready = true;
                break;
            }
            usleep(50000);
        }

        self::assertTrue($ready, 'php -S failed to listen on ' . self::$hostPort);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }

        if (self::$tempDir !== '' && is_dir(self::$tempDir)) {
            self::removeDirRecursive(self::$tempDir);
        }

        parent::tearDownAfterClass();
    }

    #[Test]
    public function uninstalledRouteFollowsReal302RedirectToInstallPage(): void
    {
        $hop1 = $this->httpGet('/index.php?r=account/search', 'uninstalled');
        $stderr = @file_get_contents(self::$tempDir . '/server-stderr.log');
        self::assertSame(
            302,
            $hop1['status'],
            'Expected HTTP 302 from Init checkInstalled. Headers: ' . json_encode($hop1['headers'])
                . ' Body: ' . substr($hop1['body'], 0, 500)
                . ' Stderr: ' . substr((string) $stderr, 0, 800)
        );
        $location = $hop1['headers']['location'] ?? '';
        self::assertStringContainsString('r=' . rawurlencode('install'), $location);

        $hop2Target = $this->locationToPathAndQuery($location);
        $hop2 = $this->httpGet($hop2Target, 'uninstalled');
        self::assertSame(200, $hop2['status']);
        self::assertStringContainsString('id="frmInstall"', $hop2['body']);
    }

    #[Test]
    #[TestWith(['force_https', '/vault', null])]
    #[TestWith(['force_https_proxy', '', 'https://vault.example:9443/vault'])]
    public function forceHttpsRedirectsPublicLinkBeforeWebInitialization(
        string $scenario,
        string $requestPrefix,
        ?string $externalBase
    ): void
    {
        $target = '/index.php?r=account/viewLink/syntheticlink&fixture=encoded%2Bvalue';
        $response = $this->httpGet($requestPrefix . $target, $scenario);

        self::assertSame(302, $response['status']);
        self::assertSame(
            ($externalBase ?? 'https://' . self::$hostPort . $requestPrefix) . $target,
            $response['headers']['location'] ?? ''
        );
        self::assertSame('no-store', $response['headers']['cache-control'] ?? '');
        self::assertSame('', $response['body']);
    }

    #[Test]
    public function dbConnectionFailureFollowsReal302RedirectToDatabaseConnectionPage(): void
    {
        $hop1 = $this->httpGet('/index.php?r=account/search', 'db_connection_fail');
        self::assertSame(302, $hop1['status']);
        $location = $hop1['headers']['location'] ?? '';
        self::assertStringContainsString('r=' . rawurlencode('error/databaseConnection'), $location);

        $hop2 = $this->httpGet($this->locationToPathAndQuery($location), 'db_connection_fail');
        self::assertSame(200, $hop2['status']);
        self::assertStringContainsString('Unable to connect to DB', $hop2['body']);
        self::assertStringNotContainsString('r=install', $hop2['body']);
    }

    #[Test]
    public function dbTablesFailureFollowsReal302RedirectToDatabaseErrorPage(): void
    {
        $hop1 = $this->httpGet('/index.php?r=account/search', 'db_tables_fail');
        self::assertSame(302, $hop1['status']);
        $location = $hop1['headers']['location'] ?? '';
        self::assertStringContainsString('r=' . rawurlencode('error/databaseError'), $location);

        $hop2 = $this->httpGet($this->locationToPathAndQuery($location), 'db_tables_fail');
        self::assertSame(200, $hop2['status']);
        self::assertStringContainsString('Error while checking the database', $hop2['body']);
        self::assertStringNotContainsString('r=install', $hop2['body']);
    }

    #[Test]
    #[TestWith(['error/databaseConnection'])]
    #[TestWith(['error/databaseError'])]
    public function freshErrorPageOffersInstall(string $route): void
    {
        $response = $this->httpGet('/index.php?r=' . $route, 'uninstalled');
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('href="index.php?r=install"', $response['body']);
    }

    #[Test]
    #[TestWith(['error/databaseConnection', 'No es posible conectar con la BD'])]
    #[TestWith(['error/databaseError', 'Error al comprobar la base de datos'])]
    public function freshErrorPageUsesShippedSpanishLabels(string $route, string $message): void
    {
        $response = $this->httpGet('/index.php?r=' . $route, 'uninstalled_spanish');
        self::assertSame(200, $response['status']);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $response['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        self::assertSame($message, $xpath->evaluate('normalize-space(//li[@class="msg-critical"]/strong)'));
        self::assertStringContainsString('Volver', $xpath->evaluate('normalize-space(//button[@id="btnBack"])'));
        self::assertStringContainsString('Instalar', $xpath->evaluate('normalize-space(//a[@href="index.php?r=install"])'));
    }

    #[Test]
    #[TestWith(['install'])]
    #[TestWith(['install/index'])]
    public function installedInstallerPageRedirectsToSignIn(string $route): void
    {
        $response = $this->httpGet('/index.php?r=' . $route . '&skipInstalled=true', 'db_connection_fail');
        self::assertSame(302, $response['status']);
        self::assertStringContainsString('r=login', $response['headers']['location'] ?? '');
        self::assertStringNotContainsString('id="frmInstall"', $response['body']);
    }

    #[Test]
    public function installedInstallerSubmissionReturnsForbidden(): void
    {
        $response = $this->httpRequest('/index.php?r=install/install', 'db_connection_fail', null, 'POST');
        self::assertSame(403, $response['status']);
        self::assertSame('ERROR', json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    #[Test]
    #[TestWith(['/'])]
    #[TestWith(['/vault/'])]
    public function maintenanceModeRedirectsToMaintenanceErrorPage(string $basePath): void
    {
        $hop1 = $this->httpGet($basePath . 'index.php?r=account/search', 'maintenance_loop');
        self::assertSame(302, $hop1['status']);
        $loc1 = $hop1['headers']['location'] ?? '';
        self::assertStringContainsString('r=' . rawurlencode('error/maintenanceError'), $loc1);

        $hop2 = $this->httpGet($this->locationToPathAndQuery($loc1), 'maintenance_loop');
        self::assertSame(200, $hop2['status']);
        $document = new DOMDocument();
        $document->loadHTML($hop2['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        self::assertSame('Under maintenance', $xpath->evaluate('normalize-space(//main//h1)'));
        self::assertStringContainsString('sysPass is temporarily unavailable. Please try again later.', $hop2['body']);
        $retry = '//main//form[@method="get"][not(@action or .//*[@name])]/button[@type="submit"]';
        self::assertSame('Try again', $xpath->evaluate("normalize-space($retry)"));
        self::assertStringNotContainsString('>Debug<', $hop2['body']);
        // A form without an action submits to the current path with a fresh query.
        $entry = explode('?', $this->locationToPathAndQuery($loc1), 2)[0];
        self::assertSame(rtrim($basePath, '/') ?: '/index.php', $entry);

        $stillDown = $this->httpGet($entry, 'maintenance_loop');
        self::assertSame(302, $stillDown['status']);
        $location = $stillDown['headers']['location'];
        $retryTarget = str_starts_with($location, '?') ? $entry . $location : $this->locationToPathAndQuery($location);
        $maintenance = $this->httpGet($retryTarget, 'maintenance_loop');
        self::assertSame(200, $maintenance['status']);
        self::assertStringContainsString('Under maintenance', $maintenance['body']);

        $available = $this->httpGet($entry, 'maintenance_ended');
        self::assertSame(302, $available['status']);
        self::assertStringContainsString('r=login', $available['headers']['location']);
    }

    #[Test]
    #[TestWith(['encrypted_logout'])]
    #[TestWith(['fallback_logout'])]
    public function encryptedLogoutIssuesAFreshCookieAndShowsFeedbackOnce(string $scenario): void
    {
        $oldCookie = $this->seedSessionCookie($scenario);
        $logout = $this->httpGet('/index.php?r=login/logout', $scenario, $oldCookie);
        self::assertSame(302, $logout['status']);
        self::assertSame('index.php?r=login&loggedOut=1', $logout['headers']['location']);
        self::assertSame('no-store', $logout['headers']['cache-control']);
        self::assertSame('', $logout['body']);
        $replacement = array_values(array_filter($logout['cookies'], self::isActiveSessionCookie(...)));
        self::assertCount(1, $replacement);
        self::assertTrue(
            self::finalSessionCookie($logout['cookies']) === $replacement[0],
            'The fresh feedback cookie must be the final session cookie header'
        );
        self::assertStringContainsStringIgnoringCase('; HttpOnly', $replacement[0]);
        self::assertStringContainsStringIgnoringCase('; SameSite=Strict', $replacement[0]);
        $feedbackCookie = explode(';', $replacement[0], 2)[0];
        self::assertTrue($feedbackCookie !== $oldCookie, 'Logout feedback must use a fresh session cookie');

        $location = $this->locationToPathAndQuery($logout['headers']['location']);
        $signIn = $this->httpGet($location, $scenario, $feedbackCookie);
        self::assertSame(200, $signIn['status']);
        self::assertStringContainsString('You have been signed out.', $signIn['body']);
        self::assertFinalSessionCookieExpires($signIn['cookies']);
        $revisit = $this->httpGet($location, $scenario, $feedbackCookie);
        self::assertSame(200, $revisit['status']);
        self::assertStringNotContainsString('You have been signed out.', $revisit['body']);

        $protected = $this->httpGet('/index.php?r=account/index', $scenario, $oldCookie);
        self::assertSame(302, $protected['status']);
        self::assertStringContainsString('r=login', $protected['headers']['location']);
    }

    #[Test]
    public function failedLogoutExpiresTheCookieWithoutReplacingItOrRedirecting(): void
    {
        $scenario = 'failed_logout';
        $oldCookie = $this->seedSessionCookie($scenario);
        $logout = $this->httpGet('/index.php?r=login/logout', $scenario, $oldCookie);
        self::assertSame(500, $logout['status']);
        self::assertArrayNotHasKey('location', $logout['headers']);
        self::assertFinalSessionCookieExpires($logout['cookies']);
        foreach (array_filter($logout['cookies'], self::isActiveSessionCookie(...)) as $cookie) {
            self::assertTrue(str_starts_with($cookie, $oldCookie . ';'), 'A failed logout must not issue a replacement cookie');
        }
        self::assertStringNotContainsString('You have been signed out.', $logout['body']);
        $signIn = $this->httpGet('/index.php?r=login&loggedOut=1', $scenario);
        self::assertSame(200, $signIn['status']);
        self::assertStringNotContainsString('You have been signed out.', $signIn['body']);
    }

    private function seedSessionCookie(string $scenario): string
    {
        $response = $this->httpGet('/test-session', $scenario);
        self::assertSame(204, $response['status']);
        $cookies = array_values(array_filter($response['cookies'], self::isActiveSessionCookie(...)));
        self::assertCount(1, $cookies);

        return explode(';', $cookies[0], 2)[0];
    }

    private static function isActiveSessionCookie(string $cookie): bool
    {
        return str_starts_with($cookie, 'PHPSESSID=') && !str_contains(strtolower($cookie), 'max-age=0');
    }

    /** @param list<string> $cookies */
    private static function finalSessionCookie(array $cookies): string
    {
        $sessionCookies = array_filter($cookies, static fn(string $cookie): bool =>
            str_starts_with($cookie, 'PHPSESSID='));

        return end($sessionCookies) ?: '';
    }

    /** @param list<string> $cookies */
    private static function assertFinalSessionCookieExpires(array $cookies): void
    {
        $final = self::finalSessionCookie($cookies);
        self::assertTrue(
            str_starts_with($final, 'PHPSESSID=deleted;') && str_contains(strtolower($final), 'max-age=0'),
            'The final session cookie header must expire the cookie'
        );
    }

    /**
     * @return array{status: int, headers: array<string, string>, cookies: list<string>, body: string}
     */
    private function httpGet(string $pathAndQuery, string $scenario, ?string $cookie = null): array
    {
        return $this->httpRequest($pathAndQuery, $scenario, $cookie, 'GET');
    }

    /**
     * @return array{status: int, headers: array<string, string>, cookies: list<string>, body: string}
     */
    private function httpRequest(string $pathAndQuery, string $scenario, ?string $cookie, string $method): array
    {
        $client = @stream_socket_client('tcp://' . self::$hostPort, $errno, $errstr, 5.0);
        self::assertNotFalse($client, 'HTTP socket connect failed: ' . $errstr);

        stream_set_timeout($client, 5);

        $request = "{$method} {$pathAndQuery} HTTP/1.1\r\n"
            . 'Host: ' . self::$hostPort . "\r\n"
            . "X-Test-Scenario: {$scenario}\r\n"
            . ($cookie === null ? '' : "Cookie: {$cookie}\r\n")
            . "Connection: close\r\n\r\n";

        fwrite($client, $request);

        $raw = '';
        while (!feof($client)) {
            $chunk = fread($client, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $raw .= $chunk;
        }
        fclose($client);

        [$headerBlock, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $headerLines = explode("\r\n", $headerBlock);
        $statusLine = array_shift($headerLines) ?? '';
        preg_match('#^HTTP/\d+\.\d+\s+(\d+)#', $statusLine, $matches);
        $status = isset($matches[1]) ? (int) $matches[1] : 0;

        $headers = [];
        $cookies = [];
        foreach ($headerLines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                if ($name === 'set-cookie') {
                    $cookies[] = trim($value);
                } else {
                    $headers[$name] = trim($value);
                }
            }
        }

        if (($headers['transfer-encoding'] ?? '') === 'chunked') {
            $body = self::decodeChunked($body);
        }

        return [
            'status' => $status,
            'headers' => $headers,
            'cookies' => $cookies,
            'body' => $body,
        ];
    }

    private function locationToPathAndQuery(string $location): string
    {
        $parts = parse_url($location);
        $path = $parts['path'] ?? '/index.php';
        $query = isset($parts['query']) ? ('?' . $parts['query']) : '';

        return '/' . ltrim($path, '/') . $query;
    }

    private static function decodeChunked(string $data): string
    {
        $decoded = '';
        $offset = 0;
        $len = strlen($data);
        while ($offset < $len) {
            $pos = strpos($data, "\r\n", $offset);
            if ($pos === false) {
                break;
            }
            $chunkSize = (int) hexdec(trim(substr($data, $offset, $pos - $offset)));
            $offset = $pos + 2;
            if ($chunkSize === 0) {
                break;
            }
            $decoded .= substr($data, $offset, $chunkSize);
            $offset += $chunkSize + 2;
        }

        return $decoded;
    }

    private static function buildRouterScript(string $appRoot, string $tempDir): string
    {
        return sprintf(
            <<<'PHP'
<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

use Defuse\Crypto\Key;
use Dotenv\Dotenv;
use Klein\Exceptions\LockedResponseException;
use SP\Core\Bootstrap\Path;
use SP\Core\Bootstrap\PathsContext;
use SP\Core\Context\Session;
use SP\Core\Crypt\CryptSessionHandler;
use SP\Core\Definitions\ContainerFactory;
use SP\Domain\Config\Adapters\ConfigData;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Bootstrap\BootstrapInterface;
use SP\Domain\Core\Bootstrap\ModuleInterface;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\Crypt\Ports\MasterPasswordRequestLock;
use SP\Domain\Database\Ports\DatabaseUtilInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Infrastructure\File\FileSystem;
use SP\Modules\Web\Bootstrap;
use function DI\add;
use function DI\decorate;
use function SP\initModule;

define('APP_ROOT', %s);
define('APP_MODULE', 'web');
define('DEBUG', false);

require APP_ROOT . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'bootstrap.php';

define('APP_PATH', FileSystem::buildPath(APP_ROOT, 'app'));

require APP_ROOT . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'BaseFunctions.php';

$tempDir = %s;
ini_set('session.save_path', $tempDir . '/sessions');

$_SERVER['SCRIPT_FILENAME'] = APP_ROOT . '/index.php';

$dotenv = Dotenv::createImmutable(APP_ROOT);
$dotenv->safeLoad();

$scenario = $_SERVER['HTTP_X_TEST_SCENARIO'] ?? 'uninstalled';
$logoutScenario = in_array($scenario, ['encrypted_logout', 'fallback_logout', 'failed_logout'], true);
$sessionDefinitions = [];
if ($logoutScenario) {
    $seeding = $_SERVER['REQUEST_URI'] === '/test-session';
    $failDelete = $scenario !== 'encrypted_logout' && ($_GET['r'] ?? '') === 'login/logout';
    $storage = new class ($failDelete, $scenario === 'failed_logout') extends SessionHandler {
        private bool $failedDeletion = false;

        public function __construct(private readonly bool $failDelete, private readonly bool $failWrite)
        {
        }
        public function destroy(string $id): bool
        {
            $this->failedDeletion = $this->failDelete;

            return !$this->failedDeletion && parent::destroy($id);
        }
        public function write(string $id, string $data): bool
        {
            return !($this->failedDeletion && $this->failWrite) && parent::write($id, $data);
        }
    };
    if ($seeding) {
        file_put_contents($tempDir . '/test-session-key', Key::createNewRandomKey()->saveToAsciiSafeString());
    }
    $key = Key::loadFromAsciiSafeString(file_get_contents($tempDir . '/test-session-key'));
    $handler = new CryptSessionHandler($key, new Crypt(), $storage);
    if ($seeding) {
        session_set_save_handler($handler);
        $session = new Session();
        $session->initialize();
        $session->setUserData(new UserDto(login: 'synthetic', preferences: new UserPreferences()));
        $session->setUserProfile(new ProfileData());
        $session->setAuthCompleted(true);
        $session->setTotpRecoveryEnabledAtLogin(true);
        $session->setSessionTimeout(300);
        $session->setLastActivity(time());
        Session::close();
        http_response_code(CryptSessionHandler::$isSecured ? 204 : 500);
        return;
    }
    $sessionDefinitions = [
        SessionHandlerInterface::class => $handler,
    ];
}
if ($logoutScenario || $scenario === 'maintenance_ended') {
    $sessionDefinitions += [
        MasterPasswordRequestLock::class => new class implements MasterPasswordRequestLock {
            public function acquire(): void
            {
            }
            public function upgradeToExclusive(): void
            {
            }
            public function assertCurrentMasterPassword(string $password): void
            {
            }
            public function isActive(): bool
            {
                return false;
            }
            public function protectWrite(PDO $connection): void
            {
            }
            public function release(): void
            {
            }
        },
    ];
}
$configData = new ConfigData();
$configData->setSiteLang($scenario === 'uninstalled_spanish' ? 'es_ES' : 'en_US');
$configData->setSiteTheme('material-blue');
$configData->setPasswordSalt('synthetic-http-redirect-salt-2026');
$configData->setDbHost('127.0.0.1');
$configData->setDbPort(1);
$configData->setDbName('syspass_synthetic');
$configData->setDbUser('sp_synthetic');
$configData->setDbPass('sp_synthetic_pass');
$currentVersion = \SP\Domain\Common\Providers\Version::getVersionStringNormalized();
$configData->setAppVersion($currentVersion);
$configData->setDatabaseVersion($currentVersion);
$configData->setConfigVersion($currentVersion);
$configData->setInstalled(!in_array($scenario, ['uninstalled', 'uninstalled_spanish'], true));
$configData->setMaintenance($scenario === 'maintenance_loop');
$configData->setHttpsEnabled(in_array($scenario, ['force_https', 'force_https_proxy'], true));
if ($scenario === 'force_https_proxy') {
    $configData->setApplicationUrl('https://vault.example:9443/vault');
}

$configFileService = new class ($configData) implements ConfigFileService {
    public function __construct(private ConfigDataInterface $data)
    {
    }
    public function getConfigData(): ConfigDataInterface
    {
        return $this->data;
    }
    public function reload(): ConfigDataInterface
    {
        return $this->data;
    }
    public function getPersistedBackupHash(): ?string
    {
        return $this->data->getBackupHash();
    }
    public function save(ConfigDataInterface $configData, ?bool $commit = true): ConfigFileService
    {
        $this->data = $configData;
        return $this;
    }
    public function generateUpgradeKey(): ConfigFileService
    {
        return $this;
    }
};

$dbConnectionOk = $logoutScenario || in_array($scenario, ['db_tables_fail', 'maintenance_loop', 'maintenance_ended'], true);
$dbTablesOk = $logoutScenario || in_array($scenario, ['maintenance_loop', 'maintenance_ended'], true);
$databaseUtil = new class ($dbConnectionOk, $dbTablesOk) implements DatabaseUtilInterface {
    public function __construct(private bool $conn, private bool $tables)
    {
    }
    public function checkDatabaseConnection(): bool
    {
        return $this->conn;
    }
    public function checkDatabaseTables(string $dbName): bool
    {
        return $this->tables;
    }
    public function getDBinfo(): array
    {
        return [];
    }
    public function escape(string $str): string
    {
        return addslashes($str);
    }
};

$appLock = new class implements AppLockHandler {
    public function getLock(): bool|int
    {
        return false;
    }
    public function lock(int $userId, string $subject): void
    {
    }
    public function tryLock(int $userId, string $subject): bool
    {
        return true;
    }
    public function unlock(): void
    {
    }
};

$moduleDefinitions = initModule(APP_MODULE);
$builder = ContainerFactory::createBuilder(APP_ROOT, APP_MODULE, $moduleDefinitions, null);
$builder->addDefinitions([
    PathsContext::class => decorate(static function (PathsContext $pathsContext) use ($tempDir): PathsContext {
        if ($pathsContext->offsetExists(Path::CACHE)) {
            $pathsContext->offsetUnset(Path::CACHE);
        }
        $pathsContext->addPath(Path::CACHE, $tempDir . '/cache');

        if ($pathsContext->offsetExists(Path::LOG_FILE)) {
            $pathsContext->offsetUnset(Path::LOG_FILE);
        }
        $pathsContext->addPath(Path::LOG_FILE, $tempDir . '/syspass.log');

        return $pathsContext;
    }),
    ConfigFileService::class => $configFileService,
    ConfigDataInterface::class => $configData,
    DatabaseUtilInterface::class => $databaseUtil,
    AppLockHandler::class => $appLock,
] + $sessionDefinitions);

$dic = $builder->build();

try {
    Bootstrap::run($dic->get(BootstrapInterface::class), $dic->get(ModuleInterface::class));
} catch (LockedResponseException) {
    // Init already emitted and locked the 302 Location response.
}
PHP,
            var_export($appRoot, true),
            var_export($tempDir, true)
        );
    }

    private static function removeDirRecursive(string $dir): void
    {
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                self::removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
