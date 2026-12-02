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

namespace SP\Tests\Modules\Api;

use DI\ContainerBuilder;
use Klein\Request;
use Klein\Response;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use SP\Core\Definitions\CoreDefinitions;
use SP\Core\Definitions\DomainDefinitions;
use SP\Domain\Api\Enums\JsonRpcErrorCode;
use SP\Domain\Api\Ports\ApiRequestService;
use SP\Domain\Api\Services\Api as ApiServiceClass;
use SP\Domain\Auth\Models\AuthToken as AuthTokenModel;
use SP\Domain\Auth\Services\AuthToken as AuthTokenService;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Bootstrap\BootstrapInterface;
use SP\Domain\Core\Bootstrap\ModuleInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\ServiceException;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Database\Dtos\DatabaseConnectionData;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Exceptions\UserAuthorizationException;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Ports\UserGroupRepository;
use SP\Domain\User\Ports\UserToUserGroupRepository;
use SP\Infrastructure\File\FileSystem;
use SP\Modules\Api\Adapters\ApiRequestAdapter;
use SP\Modules\Api\Bootstrap;
use SP\Tests\DatabaseTrait;

use function DI\create;
use function DI\decorate;
use function SP\Tests\getDbHandler;

defined('APP_MODULE') || define('APP_MODULE', 'api');

/**
 * DB-backed characterization tests for JSON-RPC API boundaries:
 * token lookup/scope, disabled users, denied ACL, vault errors, Track LIMIT 1,
 * request ID coercion, notifications, malformed payloads, and unknown methods.
 */
#[Group('integration')]
final class ApiBoundaryTest extends TestCase
{
    use DatabaseTrait;

    private const TOKEN_PASS = 'synthetic-api-token-pass-2026';
    private const MASTER_PASS = '12345678900';

    private static ?array $moduleDefinitions = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$moduleDefinitions === null) {
            self::$moduleDefinitions = FileSystem::require(
                FileSystem::buildPath(REAL_APP_ROOT, 'app', 'modules', 'api', 'module.php')
            );
        }
    }

    protected function setUp(): void
    {
        self::loadFixtures();
        self::truncateTable('AuthToken');
        self::truncateTable('Track');

        parent::setUp();
    }

    /**
     * Characterization of Api::setup() missing-token and wrong-action-scope handling:
     * 1. Unknown authToken triggers NoSuchItemException from AuthTokenRepository::getTokenByToken()
     *    and returns "Internal error" (-32603) WITHOUT adding a Track row.
     * 2. Valid authToken belonging to ACCOUNT_SEARCH used against tag/search (TAG_SEARCH) also fails
     *    getTokenByToken() because SQL filters `WHERE actionId = :actionId AND token = :token`,
     *    returning "Internal error" WITHOUT adding a Track row (making line 133 actionId check unreachable).
     */
    #[Test]
    public function unknownTokenAndWrongActionScopeReturnInternalErrorWithoutRecordingTrack(): void
    {
        $pdo = getDbHandler()->getConnection();
        $accountSearchToken = $this->seedTokenForUser(1, AclActionsInterface::ACCOUNT_SEARCH);

        // 1. Unknown token
        $unknownRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/search',
            'params' => ['authToken' => 'nonexistent-synthetic-token-2026'],
            'id' => 11,
        ]);

        self::assertSame(200, $unknownRes['code']);
        self::assertSame(11, $unknownRes['json']['id'] ?? null);
        self::assertSame(JsonRpcErrorCode::INTERNAL_ERROR, $unknownRes['json']['error']['code'] ?? null);
        self::assertSame('Internal error', $unknownRes['json']['error']['message'] ?? null);
        self::assertNull($unknownRes['json']['error']['data'] ?? null);

        // 2. Valid token scoped to ACCOUNT_SEARCH called on tag/search
        $wrongScopeRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/search',
            'params' => ['authToken' => $accountSearchToken->getToken()],
            'id' => 12,
        ]);

        self::assertSame(200, $wrongScopeRes['code']);
        self::assertSame(12, $wrongScopeRes['json']['id'] ?? null);
        self::assertSame(JsonRpcErrorCode::INTERNAL_ERROR, $wrongScopeRes['json']['error']['code'] ?? null);
        self::assertSame('Internal error', $wrongScopeRes['json']['error']['message'] ?? null);
        self::assertNull($wrongScopeRes['json']['error']['data'] ?? null);

        // Independent DB read: neither call persisted a Track row
        self::assertSame(0, $this->countApiTracks($pdo));
    }

    /**
     * Characterization:
     * 1. Disabled user with valid authToken receives "Unauthorized access" (-32603) and records Track.
     * 2. Enabled non-admin user lacking TAG_SEARCH profile permission receives "Unauthorized access" (-32603)
     *    and ALSO records Track (post-authentication ACL denial is counted in Track).
     */
    #[Test]
    public function disabledUserAndDeniedAclReturnUnauthorizedAccessAndRecordTrack(): void
    {
        $pdo = getDbHandler()->getConnection();

        // Seed a non-admin profile without TAG_SEARCH
        $profileData = new ProfileData();
        $profileData->setAccView(true);
        $profileStmt = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (:name, :profile)');
        $profileStmt->execute([
            'name' => 'Synthetic Restricted API Profile',
            'profile' => Serde::serialize($profileData),
        ]);
        $restrictedProfileId = (int)$pdo->lastInsertId();

        $disabledUserId = $this->insertUser($pdo, 'api_disabled_' . bin2hex(random_bytes(4)), $restrictedProfileId, true);
        $restrictedUserId = $this->insertUser($pdo, 'api_restricted_' . bin2hex(random_bytes(4)), $restrictedProfileId, false);

        $disabledToken = $this->seedTokenForUser($disabledUserId, AclActionsInterface::TAG_SEARCH);
        $restrictedToken = $this->seedTokenForUser($restrictedUserId, AclActionsInterface::TAG_SEARCH);

        // Disabled user
        $disabledRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/search',
            'params' => ['authToken' => $disabledToken->getToken()],
            'id' => 21,
        ]);
        self::assertSame(200, $disabledRes['code']);
        self::assertSame('Unauthorized access', $disabledRes['json']['error']['message'] ?? null);
        self::assertSame(JsonRpcErrorCode::INTERNAL_ERROR, $disabledRes['json']['error']['code'] ?? null);
        self::assertSame(1, $this->countApiTracks($pdo));

        // Enabled user denied by ACL (TAG_SEARCH missing in profile)
        $aclRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/search',
            'params' => ['authToken' => $restrictedToken->getToken()],
            'id' => 22,
        ]);
        self::assertSame(200, $aclRes['code']);
        self::assertSame('Unauthorized access', $aclRes['json']['error']['message'] ?? null);
        self::assertSame(JsonRpcErrorCode::INTERNAL_ERROR, $aclRes['json']['error']['code'] ?? null);
        self::assertSame(2, $this->countApiTracks($pdo));
    }

    /**
     * Secured-action vault & Track behavior:
     * 1. Wrong tokenPass returns "Unauthorized access", adds Track, and leaves Account.countView unchanged.
     * 2. Empty/null vault returns "Internal error" with error.data redacted (null).
     * 3. Corrupt serialized vault returns "Internal error" without exposing deserialization internals in error.data.
     */
    #[Test]
    public function wrongTokenPassTracksAndVaultFailuresRedactHintsWithoutSideEffects(): void
    {
        $pdo = getDbHandler()->getConnection();
        $token = $this->seedTokenForUser(1, AclActionsInterface::ACCOUNT_VIEW_PASS);

        $countBefore = (int)$pdo->query('SELECT countView FROM Account WHERE id = 1')->fetchColumn();

        // 1. Wrong tokenPass
        $wrongPassRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'account/viewPass',
            'params' => [
                'authToken' => $token->getToken(),
                'tokenPass' => 'wrong-synthetic-token-pass',
                'id' => 1,
            ],
            'id' => 31,
        ]);
        self::assertSame(200, $wrongPassRes['code']);
        self::assertSame('Unauthorized access', $wrongPassRes['json']['error']['message'] ?? null);
        self::assertNull($wrongPassRes['json']['error']['data'] ?? null);
        self::assertSame(1, $this->countApiTracks($pdo));

        // Account.countView unchanged
        self::assertSame($countBefore, (int)$pdo->query('SELECT countView FROM Account WHERE id = 1')->fetchColumn());

        // 2. Empty vault with matching tokenPass hash -> error.data omitted
        $pdo->prepare('UPDATE AuthToken SET vault = NULL WHERE id = :id')->execute(['id' => $token->getId()]);

        $emptyVaultRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'account/viewPass',
            'params' => [
                'authToken' => $token->getToken(),
                'tokenPass' => self::TOKEN_PASS,
                'id' => 1,
            ],
            'id' => 32,
        ]);
        self::assertSame('Internal error', $emptyVaultRes['json']['error']['message'] ?? null);
        self::assertNull($emptyVaultRes['json']['error']['data'] ?? null);
        self::assertSame(1, $this->countApiTracks($pdo));

        // 3. Corrupt serialized vault -> error.data omitted (no deserialization detail leaked)
        $pdo->prepare('UPDATE AuthToken SET vault = :vault WHERE id = :id')->execute([
            'vault' => 'not-a-valid-serialized-vault',
            'id' => $token->getId(),
        ]);

        $corruptVaultRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'account/viewPass',
            'params' => [
                'authToken' => $token->getToken(),
                'tokenPass' => self::TOKEN_PASS,
                'id' => 1,
            ],
            'id' => 33,
        ]);
        self::assertSame('Internal error', $corruptVaultRes['json']['error']['message'] ?? null);
        self::assertNull($corruptVaultRes['json']['error']['data'] ?? null);
        self::assertStringNotContainsString('serialized payload', $corruptVaultRes['body']);
        self::assertSame(1, $this->countApiTracks($pdo));
    }

    /**
     * Target contract for API rate-limit tracking without TrackRepository LIMIT 1:
     * 10 consecutive denied requests persist 10 rows in MariaDB `Track` (source=Api::class),
     * and the 11th request triggers tracking delay + "Attempts exceeded" (11 Track rows total).
     */
    #[Test]
    public function repeatedApiAccessDenialsTriggerThrottleAfterTenAttempts(): void
    {
        $pdo = getDbHandler()->getConnection();
        $token = $this->seedTokenForUser(1, AclActionsInterface::ACCOUNT_VIEW_PASS);

        for ($i = 1; $i <= 10; $i++) {
            $res = $this->dispatchJsonRpc([
                'jsonrpc' => '2.0',
                'method' => 'account/viewPass',
                'params' => [
                    'authToken' => $token->getToken(),
                    'tokenPass' => 'wrong-pass-' . $i,
                    'id' => 1,
                ],
                'id' => $i,
            ]);

            self::assertSame('Unauthorized access', $res['json']['error']['message'] ?? null);
        }

        $throttledRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'account/viewPass',
            'params' => [
                'authToken' => $token->getToken(),
                'tokenPass' => 'wrong-pass-11',
                'id' => 1,
            ],
            'id' => 11,
        ]);

        self::assertSame('Attempts exceeded', $throttledRes['json']['error']['message'] ?? null);
        self::assertSame(11, $this->countApiTracks($pdo));
    }

    /**
     * Target JSON-RPC ID preservation at the full API dispatch boundary.
     *
     * @param int|float|string|null $sentId
     * @param int|float|string|null $expectedId
     */
    #[DataProvider('provideSuccessRequestIds')]
    #[Test]
    public function validApiRequestsPreserveExactIdsIncludingZeroStringFloatAndNull(
        int|float|string|null $sentId,
        int|float|string|null $expectedId
    ): void {
        $token = $this->seedTokenForUser(1, AclActionsInterface::TAG_SEARCH);

        $res = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/search',
            'params' => ['authToken' => $token->getToken()],
            'id' => $sentId,
        ]);

        self::assertSame(200, $res['code']);
        self::assertSame(0, $res['json']['result']['resultCode'] ?? null);
        self::assertArrayHasKey('id', $res['json']);
        self::assertSame($expectedId, $res['json']['id']);
    }

    public static function provideSuccessRequestIds(): array
    {
        return [
            'zero preserved' => [0, 0],
            'negative int preserved' => [-5, -5],
            'large int preserved' => [9007199254740991, 9007199254740991],
            'string id preserved' => ['req-xyz', 'req-xyz'],
            'numeric string preserved' => ['77', '77'],
            'float preserved' => [2.5, 2.5],
            'null preserved' => [null, null],
        ];
    }

    /**
     * Target JSON-RPC notification, parse/invalid-request error HTTP status codes,
     * request-ID correlation, and redaction through Api\Bootstrap.
     */
    #[Test]
    public function invalidJsonNullIdNotificationAndUnknownMethodReturnSafeClientHttpStatuses(): void
    {
        $pdo = getDbHandler()->getConnection();
        $token = $this->seedTokenForUser(1, AclActionsInterface::TAG_CREATE);

        // 1a. Unauthorized notification (omitted id) returns HTTP 204 empty body and creates 0 tags
        $deniedNotificationRes = $this->dispatchRawBody(json_encode([
            'jsonrpc' => '2.0',
            'method' => 'tag/create',
            'params' => [
                'authToken' => 'invalid-notification-token',
                'name' => 'notification-tag-should-not-exist',
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertSame(204, $deniedNotificationRes['code']);
        self::assertSame('', $deniedNotificationRes['body']);
        self::assertNull($deniedNotificationRes['json']);
        self::assertSame(
            0,
            (int)$pdo->query("SELECT COUNT(*) FROM Tag WHERE name = 'notification-tag-should-not-exist'")->fetchColumn()
        );

        // 1b. Authorized notification (omitted id) executes silently with HTTP 204 and empty body
        $okNotificationRes = $this->dispatchRawBody(json_encode([
            'jsonrpc' => '2.0',
            'method' => 'tag/create',
            'params' => [
                'authToken' => $token->getToken(),
                'name' => 'notification-tag-created',
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertSame(204, $okNotificationRes['code']);
        self::assertSame('', $okNotificationRes['body']);
        self::assertNull($okNotificationRes['json']);
        self::assertSame(
            1,
            (int)$pdo->query("SELECT COUNT(*) FROM Tag WHERE name = 'notification-tag-created'")->fetchColumn()
        );

        // 2. Null ID on invalid request (missing authToken) returns HTTP 400 INVALID_REQUEST with id=null
        $nullIdRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/search',
            'params' => [],
            'id' => null,
        ]);
        self::assertSame(400, $nullIdRes['code']);
        self::assertArrayHasKey('id', $nullIdRes['json']);
        self::assertNull($nullIdRes['json']['id']);
        self::assertSame(JsonRpcErrorCode::INVALID_REQUEST, $nullIdRes['json']['error']['code'] ?? null);
        self::assertSame('Invalid format', $nullIdRes['json']['error']['message'] ?? null);
        self::assertNull($nullIdRes['json']['error']['data'] ?? null);

        // 3. Malformed JSON returns HTTP 400 PARSE_ERROR with id=null and redacts JsonException message from error.data
        $malformedRes = $this->dispatchRawBody('{invalid-json');
        self::assertSame(400, $malformedRes['code']);
        self::assertArrayHasKey('id', $malformedRes['json']);
        self::assertNull($malformedRes['json']['id']);
        self::assertSame(JsonRpcErrorCode::PARSE_ERROR, $malformedRes['json']['error']['code'] ?? null);
        self::assertSame('Invalid data', $malformedRes['json']['error']['message'] ?? null);
        self::assertNull($malformedRes['json']['error']['data'] ?? null);
        self::assertStringNotContainsString('Syntax error', $malformedRes['body']);

        // 4. Empty body returns HTTP 400 PARSE_ERROR with id=null
        $emptyRes = $this->dispatchRawBody('');
        self::assertSame(400, $emptyRes['code']);
        self::assertArrayHasKey('id', $emptyRes['json']);
        self::assertNull($emptyRes['json']['id']);
        self::assertSame(JsonRpcErrorCode::PARSE_ERROR, $emptyRes['json']['error']['code'] ?? null);
        self::assertSame('Invalid data', $emptyRes['json']['error']['message'] ?? null);
        self::assertNull($emptyRes['json']['error']['data'] ?? null);

        // 5. Unknown method returns HTTP 404 METHOD_NOT_FOUND with request ID preserved
        $unknownMethodRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'nonexistent/action',
            'params' => ['authToken' => 'any-token'],
            'id' => 55,
        ]);
        self::assertSame(404, $unknownMethodRes['code']);
        self::assertSame(55, $unknownMethodRes['json']['id'] ?? null);
        self::assertSame(JsonRpcErrorCode::METHOD_NOT_FOUND, $unknownMethodRes['json']['error']['code'] ?? null);
        self::assertSame(
            'Oops, it looks like this content does not exist...',
            $unknownMethodRes['json']['error']['message'] ?? null
        );
        self::assertNull($unknownMethodRes['json']['error']['data'] ?? null);

        // 6. Existing public non-Action method on a real controller returns HTTP 404 METHOD_NOT_FOUND
        $nonActionMethodRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'account/isAuthenticated',
            'params' => ['authToken' => 'any-token'],
            'id' => 56,
        ]);
        self::assertSame(404, $nonActionMethodRes['code']);
        self::assertSame(56, $nonActionMethodRes['json']['id'] ?? null);
        self::assertSame(JsonRpcErrorCode::METHOD_NOT_FOUND, $nonActionMethodRes['json']['error']['code'] ?? null);
        self::assertNull($nonActionMethodRes['json']['error']['data'] ?? null);
    }

    /**
     * Missing required parameters on Account/ViewController returns INVALID_PARAMS (-32602)
     * with AccountHelp details in error.data.help and leaves Account.countView unchanged.
     */
    #[Test]
    public function missingRequiredParameterReturnsHelpHintWithoutModifyingAccountCountView(): void
    {
        $pdo = getDbHandler()->getConnection();
        $token = $this->seedTokenForUser(1, AclActionsInterface::ACCOUNT_VIEW);
        $countBefore = (int)$pdo->query('SELECT countView FROM Account WHERE id = 1')->fetchColumn();

        $res = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'account/view',
            'params' => ['authToken' => $token->getToken()],
            'id' => 61,
        ]);

        self::assertSame(200, $res['code']);
        self::assertSame(61, $res['json']['id'] ?? null);
        self::assertSame(JsonRpcErrorCode::INVALID_PARAMS, $res['json']['error']['code'] ?? null);
        self::assertSame('Wrong parameters', $res['json']['error']['message'] ?? null);
        self::assertIsArray($res['json']['error']['data']['help'] ?? null);
        self::assertSame($countBefore, (int)$pdo->query('SELECT countView FROM Account WHERE id = 1')->fetchColumn());
    }

    /**
     * Token expiration enforcement at the API dispatch boundary:
     * - Expired (time()-10), exact boundary (time()), and invalid (0) expireDate fail closed
     *   with "Internal error" (-32603) and 0 Track rows.
     * - Future expireDate and explicit admin no-expiry (NULL) succeed.
     */
    #[Test]
    public function expiredAndInvalidTokensFailClosedWhileFutureAndNoExpiryTokensSucceed(): void
    {
        $pdo = getDbHandler()->getConnection();
        $expiredToken = $this->seedTokenForUser(1, AclActionsInterface::TAG_SEARCH);
        $boundaryToken = $this->seedTokenForUser(1, AclActionsInterface::ACCOUNT_SEARCH);
        $zeroToken = $this->seedTokenForUser(1, AclActionsInterface::CLIENT_SEARCH);
        $futureToken = $this->seedTokenForUser(1, AclActionsInterface::CATEGORY_SEARCH);
        $nullToken = $this->seedTokenForUser(1, AclActionsInterface::TAG_CREATE);

        $pdo->prepare('UPDATE AuthToken SET expireDate = :exp WHERE id = :id')
            ->execute(['exp' => time() - 10, 'id' => $expiredToken->getId()]);
        $pdo->prepare('UPDATE AuthToken SET expireDate = :exp WHERE id = :id')
            ->execute(['exp' => time(), 'id' => $boundaryToken->getId()]);
        $pdo->prepare('UPDATE AuthToken SET expireDate = 0 WHERE id = :id')
            ->execute(['id' => $zeroToken->getId()]);
        $pdo->prepare('UPDATE AuthToken SET expireDate = NULL WHERE id = :id')
            ->execute(['id' => $nullToken->getId()]);

        foreach ([
            ['tag/search', $expiredToken->getToken(), 71],
            ['account/search', $boundaryToken->getToken(), 72],
            ['client/search', $zeroToken->getToken(), 73],
        ] as [$method, $bearer, $id]) {
            $res = $this->dispatchJsonRpc([
                'jsonrpc' => '2.0',
                'method' => $method,
                'params' => ['authToken' => $bearer],
                'id' => $id,
            ]);

            self::assertSame(200, $res['code']);
            self::assertSame($id, $res['json']['id'] ?? null);
            self::assertSame(JsonRpcErrorCode::INTERNAL_ERROR, $res['json']['error']['code'] ?? null);
            self::assertSame('Internal error', $res['json']['error']['message'] ?? null);
            self::assertNull($res['json']['error']['data'] ?? null);
        }

        // 0 Track rows for rejected expired/invalid tokens (indistinguishable from unknown token)
        self::assertSame(0, $this->countApiTracks($pdo));

        $futureRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'category/search',
            'params' => ['authToken' => $futureToken->getToken()],
            'id' => 74,
        ]);
        self::assertSame(200, $futureRes['code']);
        self::assertSame(0, $futureRes['json']['result']['resultCode'] ?? null);

        $nullRes = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0',
            'method' => 'tag/create',
            'params' => ['authToken' => $nullToken->getToken(), 'name' => 'api-no-expiry-tag'],
            'id' => 75,
        ]);
        self::assertSame(200, $nullRes['code']);
        self::assertSame(0, $nullRes['json']['result']['resultCode'] ?? null);
    }

    #[Test]
    public function groupManagerCanAddOrdinaryMemberButCannotAddAdministratorThroughApi(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profile = (new ProfileData())->setMgmGroups(true);
        $stmt = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (:name, :profile)');
        $stmt->execute(['name' => 'Synthetic API group manager', 'profile' => Serde::serialize($profile)]);
        $profileId = (int)$pdo->lastInsertId();
        $managerId = $this->insertUser($pdo, 'api_group_manager', $profileId, false);
        $memberId = $this->insertUser($pdo, 'api_group_member', $profileId, false);
        $pdo->exec("INSERT INTO UserGroup (name) VALUES ('Synthetic API group')");
        $groupId = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO UserGroup (name) VALUES ('Synthetic other group')");
        $otherGroupId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)');
        $stmt->execute([$memberId, $otherGroupId]);
        $pdo->prepare('UPDATE Account SET userId = 1, userGroupId = ? WHERE id = 1')->execute([$groupId]);
        $token = $this->seedTokenForUser($managerId, AclActionsInterface::GROUP_EDIT);
        $request = [
            'jsonrpc' => '2.0', 'method' => 'userGroup/edit', 'id' => 81,
            'params' => ['authToken' => $token->getToken(), 'id' => $groupId,
                'name' => 'Synthetic renamed group', 'usersId' => [$memberId]],
        ];
        $response = $this->dispatchJsonRpc($request);
        self::assertSame(0, $response['json']['result']['resultCode'] ?? null);
        $request['params']['name'] = 'Unauthorized change';
        $request['params']['usersId'][] = 1;
        $response = $this->dispatchJsonRpc($request);
        self::assertArrayHasKey('error', $response['json']);
        $stmt = $pdo->prepare('SELECT name FROM UserGroup WHERE id = ?');
        $stmt->execute([$groupId]);
        self::assertSame('Synthetic renamed group', $stmt->fetchColumn());
        $stmt = $pdo->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ?');
        $stmt->execute([$groupId]);
        self::assertSame([$memberId], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

        $pdo->prepare('UPDATE UserProfile SET profile = ? WHERE id = ?')
            ->execute([Serde::serialize(new ProfileData()), $profileId]);
        $request['params']['usersId'] = [];
        $response = $this->dispatchJsonRpc($request);
        self::assertArrayHasKey('error', $response['json']);
        $stmt->execute([$groupId]);
        self::assertSame([$memberId], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    #[Test]
    public function groupManagerCanCreateAndDeleteOrdinaryGroupsThroughApi(): void
    {
        $pdo = getDbHandler()->getConnection();
        $profiles = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (?, ?)');
        $profiles->execute(['Synthetic group lifecycle manager', Serde::serialize((new ProfileData())->setMgmGroups(true))]);
        $profileId = (int)$pdo->lastInsertId();
        $managerId = $this->insertUser($pdo, 'api_group_lifecycle', $profileId, false);
        $memberId = $this->insertUser($pdo, 'api_group_lifecycle_member', $profileId, false);
        $create = $this->seedTokenForUser($managerId, AclActionsInterface::GROUP_CREATE);
        $delete = $this->seedTokenForUser($managerId, AclActionsInterface::GROUP_DELETE);
        $name = 'Synthetic API lifecycle group';
        $findGroup = $pdo->prepare('SELECT id FROM UserGroup WHERE name = ?');

        $request = [
            'jsonrpc' => '2.0', 'method' => 'userGroup/create', 'id' => 82,
            'params' => ['authToken' => $create->getToken(), 'name' => $name, 'usersId' => [1]],
        ];
        self::assertArrayHasKey('error', $this->dispatchJsonRpc($request)['json']);
        $findGroup->execute([$name]);
        self::assertFalse($findGroup->fetchColumn());

        $request['params']['usersId'] = [$memberId];
        self::assertSame(0, $this->dispatchJsonRpc($request)['json']['result']['resultCode'] ?? null);
        $findGroup->execute([$name]);
        $groupId = (int)$findGroup->fetchColumn();
        self::assertGreaterThan(0, $groupId);
        $members = $pdo->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? ORDER BY userId');
        $members->execute([$groupId]);
        self::assertSame([$memberId], array_map('intval', $members->fetchAll(PDO::FETCH_COLUMN)));

        $pdo->exec("INSERT INTO UserGroup (name) VALUES ('Synthetic API administrator membership')");
        $protectedId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (1, ?)')->execute([$protectedId]);
        $request = [
            'jsonrpc' => '2.0', 'method' => 'userGroup/delete', 'id' => 83,
            'params' => ['authToken' => $delete->getToken(), 'id' => $protectedId],
        ];
        self::assertArrayHasKey('error', $this->dispatchJsonRpc($request)['json']);
        $members->execute([$protectedId]);
        self::assertSame([1], array_map('intval', $members->fetchAll(PDO::FETCH_COLUMN)));

        $request['params']['id'] = $groupId;
        self::assertSame(0, $this->dispatchJsonRpc($request)['json']['result']['resultCode'] ?? null);
        $findGroup->execute([$name]);
        self::assertFalse($findGroup->fetchColumn());
        $members->execute([$groupId]);
        self::assertSame([], $members->fetchAll(PDO::FETCH_COLUMN));
    }

    #[Test]
    public function jsonRpcGroupDeletionHoldsMembershipLockThroughCleanup(): void
    {
        $other = getDbHandler()->getConnection();
        ['groupId' => $groupId, 'memberId' => $memberId, 'token' => $token] = $this->seedGroupDeletionFixture($other);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $membership = $other->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? AND userId = ? FOR UPDATE');
        $assertMembershipLocked = static function () use ($other, $membership, $groupId, $memberId): void {
            self::assertLockWaits($other, $membership, [$groupId, $memberId]);
        };

        $response = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0', 'method' => 'userGroup/delete', 'id' => 84,
            'params' => ['authToken' => $token->getToken(), 'id' => $groupId],
        ], [
            UserGroupRepository::class => decorate(
                function (UserGroupRepository $production) use ($groupId, $assertMembershipLocked): UserGroupRepository {
                    $observer = $this->createMock(UserGroupRepository::class);
                    $observer->method('getById')->willReturnCallback($production->getById(...));
                    $observer->method('getUsageByUsers')->willReturnCallback($production->getUsageByUsers(...));
                    $observer->expects(self::once())->method('getUsageTypesForUpdate')->with($groupId)->willReturnCallback(
                        static function (int $id) use ($production, $assertMembershipLocked): array {
                            $usage = $production->getUsageTypesForUpdate($id);
                            $assertMembershipLocked();
                            return $usage;
                        }
                    );
                    $observer->expects(self::once())->method('delete')->with($groupId)
                        ->willReturnCallback($production->delete(...));
                    return $observer;
                }
            ),
            CustomFieldDataService::class => decorate(
                function (CustomFieldDataService $production) use ($groupId, $assertMembershipLocked): CustomFieldDataService {
                    $observer = $this->createMock(CustomFieldDataService::class);
                    $observer->expects(self::once())->method('delete')->with([$groupId], AclActionsInterface::GROUP)
                        ->willReturnCallback(static function (array $ids, int $module) use ($production, $assertMembershipLocked): void {
                            $production->delete($ids, $module);
                            $assertMembershipLocked();
                        });
                    return $observer;
                }
            ),
        ]);

        self::assertSame(0, $response['json']['result']['resultCode'] ?? null, $response['json']['error']['message'] ?? '');
        self::assertSame('Group deleted', $response['json']['result']['resultMessage'] ?? null);
        $group = $other->prepare('SELECT id FROM UserGroup WHERE id = ?');
        $group->execute([$groupId]);
        self::assertFalse($group->fetchColumn());
        $field = $other->prepare('SELECT 1 FROM CustomFieldData WHERE moduleId = ? AND itemId = ?');
        $field->execute([AclActionsInterface::GROUP, $groupId]);
        self::assertFalse($field->fetchColumn());
        $membership->execute([$groupId, $memberId]);
        self::assertFalse($membership->fetchColumn());
    }

    #[Test]
    #[DataProvider('singleGroupDeletionReferences')]
    public function jsonRpcSingleDeletionLocksReferences(?string $reference, ?string $seedProbe): void
    {
        $other = getDbHandler()->getConnection();
        $unused = $reference === null;
        [
            'groupId' => $groupId,
            'memberId' => $memberId,
            'token' => $token,
            'groupName' => $groupName,
            'fieldData' => $fieldData,
        ] = $this->seedGroupDeletionFixture($other, withMembership: !$unused);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $emptyProbes = self::prepareEmptyGroupReferenceProbes($other);
        if ($unused) {
            $probes = $emptyProbes;
        } else {
            $emptyProbes[$seedProbe]->execute([$groupId]);
            $probes = [$reference => $other->prepare("SELECT userGroupId FROM `$reference` WHERE userGroupId = ? FOR UPDATE")];
        }
        foreach ($probes as $name => $statement) {
            self::assertNull(self::probeLock($other, $statement, $groupId), $name . ' probe before the request');
        }
        $expectedUsage = $unused ? [] : ['UserGroup', $reference];
        $field = $other->prepare('SELECT 1 FROM CustomFieldData WHERE moduleId = ? AND itemId = ?');
        $cleanup = $unused ? [
            CustomFieldDataService::class => decorate(
                function (CustomFieldDataService $production, ContainerInterface $container) use (
                    $groupId, $other, $probes, $field
                ): CustomFieldDataService {
                    $requestConnection = $container->get(DbStorageHandler::class)->getConnection();
                    $observer = $this->createMock(CustomFieldDataService::class);
                    $observer->expects(self::once())->method('delete')->with([$groupId], AclActionsInterface::GROUP)
                        ->willReturnCallback(static function (array $ids, int $module) use (
                            $production, $other, $probes, $groupId, $field, $requestConnection
                        ): void {
                            $production->delete($ids, $module);
                            $field->execute([$module, $groupId]);
                            self::assertSame(1, (int)$field->fetchColumn(), 'Cleanup is still uncommitted');
                            self::assertEmptyGroupReferenceWrites($other, $probes, $groupId, 1205);
                            self::assertGroupDeletionTransactionContinues($requestConnection);
                        });
                    return $observer;
                }
            ),
        ] : [];
        $response = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0', 'method' => 'userGroup/delete', 'id' => 84,
            'params' => ['authToken' => $token->getToken(), 'id' => $groupId],
        ], [
            ...$cleanup,
            UserGroupRepository::class => decorate(
                function (UserGroupRepository $production, ContainerInterface $container) use (
                    $groupId, $unused, $expectedUsage, $other, $probes
                ): UserGroupRepository {
                    $requestConnection = $container->get(DbStorageHandler::class)->getConnection();
                    $observer = $this->createMock(UserGroupRepository::class);
                    $observer->method('getById')->willReturnCallback($production->getById(...));
                    $observer->method('getUsageByUsers')->willReturnCallback($production->getUsageByUsers(...));
                    $observer->expects(self::once())->method('getUsageTypesForUpdate')->with($groupId)->willReturnCallback(
                        static function (int $id) use ($production, $expectedUsage, $other, $probes, $unused, $requestConnection): array {
                            if ($unused) {
                                self::markGroupDeletionTransaction($requestConnection);
                            }
                            $usage = $production->getUsageTypesForUpdate($id);
                            self::assertEqualsCanonicalizing($expectedUsage, $usage);
                            // Probe as soon as the production usage reads return.
                            foreach ($probes as $name => $statement) {
                                self::assertSame(1205, self::probeLock($other, $statement, $id), $name . ' reference lock');
                            }
                            return $usage;
                        }
                    );
                    $observer->expects($unused ? self::once() : self::never())->method('delete')->with($groupId)
                        ->willReturnCallback($production->delete(...));
                    return $observer;
                }
            ),
        ]);

        self::assertSame(84, $response['json']['id'] ?? null);
        if ($unused) {
            self::assertSame(0, $response['json']['result']['resultCode'] ?? null, $response['json']['error']['message'] ?? '');
            self::assertSame('Group deleted', $response['json']['result']['resultMessage'] ?? null);
            $group = $other->prepare('SELECT id FROM UserGroup WHERE id = ?');
            $group->execute([$groupId]);
            self::assertFalse($group->fetchColumn());
            $field->execute([AclActionsInterface::GROUP, $groupId]);
            self::assertFalse($field->fetchColumn());
            self::assertEmptyGroupReferenceWrites($other, $probes, $groupId, null);
            return;
        }

        self::assertSame(UserAuthorizationException::DENIED, $response['json']['error']['code'] ?? null);
        self::assertSame("You don't have permission to do this operation", $response['json']['error']['message'] ?? null);
        $this->assertRestoredGroupDeletionRows($other, $groupId, $groupName, $memberId, $fieldData);
        self::assertProtectedGroupReferenceUnlocked($other, $probes[$reference], $groupId);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function singleGroupDeletionReferences(): iterable
    {
        yield 'empty reference ranges' => [null, null];
        yield 'primary user group' => ['User', 'Primary user group'];
        yield 'account sharing' => ['AccountToUserGroup', 'Account sharing'];
        yield 'account ownership' => ['Account', 'Account ownership'];
        yield 'item preset' => ['ItemPreset', 'Item preset'];
        yield 'account history' => ['AccountHistory', 'Account history'];
    }

    #[Test]
    public function jsonRpcGroupDeletionRestoresRowsAndReleasesLocksWhenCleanupFails(): void
    {
        $other = getDbHandler()->getConnection();
        [
            'groupId' => $groupId,
            'memberId' => $memberId,
            'token' => $token,
            'groupName' => $groupName,
            'fieldData' => $fieldData,
        ] = $this->seedGroupDeletionFixture($other);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $membership = $other->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? ORDER BY userId FOR UPDATE');
        $fields = $other->prepare(
            'SELECT moduleId, itemId, definitionId, data, `key` FROM CustomFieldData
             WHERE itemId = ? AND moduleId = ? ORDER BY definitionId FOR UPDATE'
        );
        $failureMessage = 'Synthetic JSON-RPC failure after group custom-field cleanup';
        $response = $this->dispatchJsonRpc([
            'jsonrpc' => '2.0', 'method' => 'userGroup/delete', 'id' => 84,
            'params' => ['authToken' => $token->getToken(), 'id' => $groupId],
        ], [
            CustomFieldDataService::class => decorate(
                function (CustomFieldDataService $production, ContainerInterface $container) use (
                    $groupId, $other, $membership, $fields, $failureMessage
                ): CustomFieldDataService {
                    $observer = $this->createMock(CustomFieldDataService::class);
                    $observer->expects(self::once())->method('delete')->with([$groupId], AclActionsInterface::GROUP)
                        ->willReturnCallback(static function (array $ids, int $module) use (
                            $production, $container, $groupId, $other, $membership, $fields, $failureMessage
                        ): never {
                            $production->delete($ids, $module);
                            self::assertSame(0, $container->get(UserGroupRepository::class)->getById($groupId)->getNumRows());
                            self::assertSame(0, $container->get(UserToUserGroupRepository::class)->getById($groupId)->getNumRows());
                            self::assertSame([], $production->getBy($module, $groupId));
                            self::assertLockWaits($other, $membership, [$groupId]);
                            self::assertLockWaits($other, $fields, [$groupId, $module]);
                            throw QueryException::error($failureMessage, code: JsonRpcErrorCode::INTERNAL_ERROR);
                        });
                    return $observer;
                }
            ),
        ]);

        self::assertSame(84, $response['json']['id'] ?? null);
        self::assertSame(JsonRpcErrorCode::INTERNAL_ERROR, $response['json']['error']['code'] ?? null);
        self::assertSame($failureMessage, $response['json']['error']['message'] ?? null);
        $this->assertRestoredGroupDeletionRows($other, $groupId, $groupName, $memberId, $fieldData);
    }

    #[Test]
    public function jsonRpcGroupDeletionRollsBackWhenCustomFieldCleanupTimesOut(): void
    {
        $other = getDbHandler()->getConnection();
        [
            'groupId' => $groupId,
            'memberId' => $memberId,
            'token' => $token,
            'groupName' => $groupName,
            'fieldData' => $fieldData,
        ] = $this->seedGroupDeletionFixture($other);
        $fieldLock = $other->prepare(
            'SELECT itemId FROM CustomFieldData WHERE moduleId = ? AND itemId = ? AND definitionId = 2 FOR UPDATE'
        );

        $this->assertGroupDeletionFailsWithLockedRow($other, $fieldLock, [AclActionsInterface::GROUP, $groupId], $groupId, $token, [
            CustomFieldDataService::class => decorate(
                function (CustomFieldDataService $production, ContainerInterface $container) use ($groupId): CustomFieldDataService {
                    $observer = $this->createMock(CustomFieldDataService::class);
                    $observer->expects(self::once())->method('delete')->with([$groupId], AclActionsInterface::GROUP)
                        ->willReturnCallback(static function (array $ids, int $module) use ($production, $container, $groupId): void {
                            self::assertSame(0, $container->get(UserGroupRepository::class)->getById($groupId)->getNumRows());
                            self::assertSame(0, $container->get(UserToUserGroupRepository::class)->getById($groupId)->getNumRows());
                            try {
                                $production->delete($ids, $module);
                                self::fail('MariaDB should reject cleanup while the second connection holds the field lock');
                            } catch (ServiceException $exception) {
                                self::assertServiceLockWaitTimeout($exception);
                                throw $exception;
                            }
                        });
                    return $observer;
                }
            ),
        ]);
        $this->assertRestoredGroupDeletionRows($other, $groupId, $groupName, $memberId, $fieldData);
    }

    #[Test]
    public function jsonRpcGroupDeletionRollsBackWhenGroupDeleteTimesOut(): void
    {
        $other = getDbHandler()->getConnection();
        [
            'groupId' => $groupId,
            'memberId' => $memberId,
            'token' => $token,
            'groupName' => $groupName,
            'fieldData' => $fieldData,
        ] = $this->seedGroupDeletionFixture($other);
        $groupLock = $other->prepare('SELECT id FROM UserGroup WHERE id = ? FOR UPDATE');
        $fields = $this->createMock(CustomFieldDataService::class);
        $fields->expects(self::never())->method('delete');

        $this->assertGroupDeletionFailsWithLockedRow($other, $groupLock, [$groupId], $groupId, $token, [
            UserGroupRepository::class => decorate(
                function (UserGroupRepository $production) use ($groupId): UserGroupRepository {
                    $observer = $this->createMock(UserGroupRepository::class);
                    $observer->method('getById')->willReturnCallback($production->getById(...));
                    $observer->method('getUsageTypesForUpdate')->willReturnCallback($production->getUsageTypesForUpdate(...));
                    $observer->expects(self::once())->method('delete')->with($groupId)->willReturnCallback(
                        static function (int $id) use ($production): never {
                            try {
                                $production->delete($id);
                                self::fail('MariaDB should reject the DELETE while the second connection holds the group lock');
                            } catch (QueryException $exception) {
                                self::assertQueryLockWaitTimeout($exception);
                                throw $exception;
                            }
                        }
                    );
                    return $observer;
                }
            ),
            CustomFieldDataService::class => $fields,
        ]);
        $this->assertRestoredGroupDeletionRows($other, $groupId, $groupName, $memberId, $fieldData);
    }

    /**
     * @param list<int> $lockParameters
     * @param array<class-string, mixed> $overrides
     */
    private function assertGroupDeletionFailsWithLockedRow(
        PDO $other,
        \PDOStatement $lock,
        array $lockParameters,
        int $groupId,
        AuthTokenModel $token,
        array $overrides
    ): void {
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other->beginTransaction();
        try {
            $lock->execute($lockParameters);
            self::assertSame($groupId, $lock->fetchColumn());
            $lock->closeCursor();
            $response = $this->dispatchJsonRpc([
                'jsonrpc' => '2.0', 'method' => 'userGroup/delete', 'id' => 84,
                'params' => ['authToken' => $token->getToken(), 'id' => $groupId],
            ], [
                DbStorageHandler::class => decorate(static function (DbStorageHandler $production): DbStorageHandler {
                    $production->getConnection()->exec('SET SESSION innodb_lock_wait_timeout = 1');
                    return $production;
                }),
            ] + $overrides);
        } finally {
            $other->rollBack();
        }

        self::assertSame('2.0', $response['json']['jsonrpc'] ?? null);
        self::assertSame(84, $response['json']['id'] ?? null);
        self::assertArrayNotHasKey('result', $response['json']);
        self::assertIsInt($response['json']['error']['code'] ?? null);
        self::assertIsString($response['json']['error']['message'] ?? null);
    }

    private function assertRestoredGroupDeletionRows(
        PDO $other,
        int $groupId,
        string $groupName,
        int $memberId,
        string $fieldData
    ): void {
        $other->beginTransaction();
        try {
            $group = $other->prepare('SELECT id, name, description FROM UserGroup WHERE id = ? FOR UPDATE');
            $group->execute([$groupId]);
            self::assertSame([[$groupId, $groupName, null]], $group->fetchAll(PDO::FETCH_NUM));
            $membership = $other->prepare('SELECT userId FROM UserToUserGroup WHERE userGroupId = ? ORDER BY userId FOR UPDATE');
            $membership->execute([$groupId]);
            self::assertSame([$memberId], $membership->fetchAll(PDO::FETCH_COLUMN));
            $fields = $other->prepare(
                'SELECT moduleId, itemId, definitionId, data, `key` FROM CustomFieldData
                 WHERE itemId = ? AND moduleId = ? ORDER BY definitionId FOR UPDATE'
            );
            $fields->execute([$groupId, AclActionsInterface::GROUP]);
            self::assertSame(
                [[AclActionsInterface::GROUP, $groupId, 2, $fieldData, null]],
                $fields->fetchAll(PDO::FETCH_NUM)
            );
        } finally {
            $other->rollBack();
        }
    }

    /** @return array{groupId: int, memberId: int, token: AuthTokenModel, groupName: string, fieldData: string} */
    private function seedGroupDeletionFixture(PDO $pdo, bool $withMembership = true): array
    {
        $profiles = $pdo->prepare('INSERT INTO UserProfile (name, profile) VALUES (?, ?)');
        $profiles->execute(['Synthetic API deletion manager', Serde::serialize((new ProfileData())->setMgmGroups(true))]);
        $profileId = (int)$pdo->lastInsertId();
        $managerId = $this->insertUser($pdo, 'api_delete_manager', $profileId, false);
        $memberId = $this->insertUser($pdo, 'api_delete_member', $profileId, false);
        $token = $this->seedTokenForUser($managerId, AclActionsInterface::GROUP_DELETE);
        $groupName = 'Synthetic API locking group';
        $fieldData = 'Synthetic API cleanup field';
        $pdo->prepare('INSERT INTO UserGroup (name) VALUES (?)')->execute([$groupName]);
        $groupId = (int)$pdo->lastInsertId();
        if ($withMembership) {
            $pdo->prepare('INSERT INTO UserToUserGroup (userId, userGroupId) VALUES (?, ?)')->execute([$memberId, $groupId]);
        }
        $pdo->prepare('INSERT INTO CustomFieldData (moduleId, itemId, definitionId, data) VALUES (?, ?, 2, ?)')
            ->execute([AclActionsInterface::GROUP, $groupId, $fieldData]);

        return [
            'groupId' => $groupId, 'memberId' => $memberId, 'token' => $token, 'groupName' => $groupName, 'fieldData' => $fieldData,
        ];
    }

    /** @param list<int> $parameters */
    private static function assertLockWaits(PDO $connection, \PDOStatement $statement, array $parameters): void
    {
        $connection->beginTransaction();
        try {
            $statement->execute($parameters);
            self::fail('The row should stay locked until group deletion and cleanup finish');
        } catch (\PDOException $exception) {
            self::assertSame(1205, $exception->errorInfo[1] ?? null);
        } finally {
            $connection->rollBack();
        }
    }

    private function seedTokenForUser(int $userId, int $actionId): AuthTokenModel
    {
        $databaseConnectionData = DatabaseConnectionData::getFromEnvironment();

        $dic = (new ContainerBuilder())
            ->addDefinitions(array_merge(
                CoreDefinitions::getDefinitions(REAL_APP_ROOT, 'api'),
                DomainDefinitions::getDefinitions(),
                self::$moduleDefinitions,
                [
                    DatabaseConnectionData::class => $databaseConnectionData,
                    ConfigDataInterface::class => static function (ConfigFileService $config) use ($databaseConnectionData) {
                        $version = \SP\Domain\Common\Providers\Version::getVersionStringNormalized();
                        $configData = $config->getConfigData()
                            ->setDbHost($databaseConnectionData->getDbHost())
                            ->setDbName($databaseConnectionData->getDbName())
                            ->setDbUser($databaseConnectionData->getDbUser())
                            ->setDbPass($databaseConnectionData->getDbPass())
                            ->setAppVersion($version)
                            ->setDatabaseVersion($version)
                            ->setConfigVersion($version)
                            ->setUpgradeKey(null)
                            ->setInstalled(true);
                        $config->save($configData, false);

                        return $configData;
                    },
                ]
            ))
            ->build();

        $context = $dic->get(Context::class);
        $context->initialize();
        $context->setUserData(new UserDto(
            id: 1,
            login: 'admin',
            isAdminApp: true,
            preferences: new UserPreferences(['lang' => 'en_US'])
        ));
        $context->setTrasientKey('_masterpass', self::MASTER_PASS);

        /** @var AuthTokenService $service */
        $service = $dic->get(AuthTokenService::class);
        $lock = $dic->get(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class);
        $lock->acquire();
        try {
            $id = $service->create(new AuthTokenModel([
                'actionId' => $actionId,
                'createdBy' => 1,
                'hash' => self::TOKEN_PASS,
                'userId' => $userId,
            ]));
        } finally {
            $lock->release();
        }

        return $service->getById($id);
    }

    private function insertUser(PDO $pdo, string $login, int $profileId, bool $isDisabled): int
    {
        $stmt = $pdo->prepare(
            'INSERT INTO User (name, userGroupId, login, pass, email, userProfileId, isAdminApp, isAdminAcc, isDisabled, hashSalt, isChangePass, isChangedPass, isLdap, isMigrate)
             VALUES (:name, 1, :login, :pass, :email, :profileId, 0, 0, :disabled, :salt, 0, 0, 0, 0)'
        );
        $stmt->execute([
            'name' => 'Synthetic ' . $login,
            'login' => $login,
            'pass' => Hash::hashKey('synthetic-pass-' . $login),
            'email' => $login . '@example.test',
            'profileId' => $profileId,
            'disabled' => $isDisabled ? 1 : 0,
            'salt' => sha1($login),
        ]);

        return (int)$pdo->lastInsertId();
    }

    private function countApiTracks(PDO $pdo): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM Track WHERE source = :source');
        $stmt->execute(['source' => ApiServiceClass::class]);

        return (int)$stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<class-string, mixed> $definitionsOverride
     * @return array{code: int, body: string, json: ?array<string, mixed>}
     */
    private function dispatchJsonRpc(array $payload, array $definitionsOverride = []): array
    {
        return $this->dispatchRawBody(json_encode($payload, JSON_THROW_ON_ERROR), $definitionsOverride);
    }

    /**
     * @param array<class-string, mixed> $definitionsOverride
     * @return array{code: int, body: string, json: ?array<string, mixed>}
     */
    private function dispatchRawBody(string $rawBody, array $definitionsOverride = []): array
    {
        $databaseConnectionData = DatabaseConnectionData::getFromEnvironment();
        $requestFile = tempnam(TMP_PATH, 'api-boundary-');
        if ($requestFile === false) {
            throw new RuntimeException('Unable to create temporary API request file');
        }

        try {
            file_put_contents($requestFile, $rawBody);

            $dic = (new ContainerBuilder())
                ->addDefinitions(array_merge(
                    CoreDefinitions::getDefinitions(REAL_APP_ROOT, 'api'),
                    DomainDefinitions::getDefinitions(),
                    self::$moduleDefinitions,
                    [
                        DatabaseConnectionData::class => $databaseConnectionData,
                        ConfigDataInterface::class => static function (ConfigFileService $config) use ($databaseConnectionData) {
                            $version = \SP\Domain\Common\Providers\Version::getVersionStringNormalized();
                            $configData = $config->getConfigData()
                                ->setDbHost($databaseConnectionData->getDbHost())
                                ->setDbName($databaseConnectionData->getDbName())
                                ->setDbUser($databaseConnectionData->getDbUser())
                                ->setDbPass($databaseConnectionData->getDbPass())
                                ->setAppVersion($version)
                                ->setDatabaseVersion($version)
                                ->setConfigVersion($version)
                                ->setUpgradeKey(null)
                                ->setInstalled(true);
                            $config->save($configData, false);

                            return $configData;
                        },
                        ApiRequestService::class => static fn() => ApiRequestAdapter::buildFromRequest($requestFile),
                        Request::class => new Request(
                            [],
                            [],
                            [],
                            [
                                'HTTP_HOST' => 'localhost:8080',
                                'HTTP_ACCEPT' => 'application/json',
                                'HTTP_USER_AGENT' => 'ApiBoundaryTest/1.0',
                                'REQUEST_URI' => '/api.php',
                                'REQUEST_METHOD' => 'POST',
                                'HTTP_CONTENT_TYPE' => 'application/json',
                                'REMOTE_ADDR' => '127.0.0.1',
                            ],
                            [],
                            null
                        ),
                        Response::class => create(Response::class),
                    ]
                ))
                ->addDefinitions($definitionsOverride)
                ->build();

            ob_start();
            try {
                Bootstrap::run($dic->get(BootstrapInterface::class), $dic->get(ModuleInterface::class));
            } finally {
                $echoed = (string)ob_get_clean();
            }

            self::assertFalse(
                $dic->get(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class)->isActive(),
                'The request must release its master password lock before returning'
            );

            /** @var Response $response */
            $response = $dic->get(Response::class);
            $body = (string)$response->body();
            $effectiveBody = $body !== '' ? $body : $echoed;

            return [
                'code' => (int)$response->code(),
                'body' => $effectiveBody,
                'json' => $effectiveBody === '' ? null : json_decode($effectiveBody, true, 512, JSON_THROW_ON_ERROR),
            ];
        } finally {
            @unlink($requestFile);
        }
    }
}
