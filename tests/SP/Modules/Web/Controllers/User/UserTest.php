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

namespace SP\Modules\Web\Controllers\User;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Core\Context\Session;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\Notification\MailerException;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\Totp\Dtos\TotpPolicyState;
use SP\Domain\Totp\Ports\TotpPolicyRepository;
use SP\Domain\Totp\Ports\TotpRecoveryService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserPassRecoverService;
use SP\Infrastructure\Database\QueryData;
use SP\Tests\BodyChecker;
use SP\Tests\Generators\UserDataGenerator;
use SP\Tests\IntegrationTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Characterisation tests for the User web area.
 */
#[Group('integration')]
final class UserTest extends IntegrationTestCase
{
    #[Test]
    #[BodyChecker('outputCheckerCreateForm')]
    public function create(): void
    {
        $this->runRoute('get', 'user/create');
    }

    #[Test]
    #[BodyChecker('outputCheckerDeleteMultiple')]
    public function deleteMultiple(): void
    {
        $this->databaseQueryResolver = fn() => new QueryResult(null, 2);

        $this->runRoute('get', 'user/delete', ['items' => [100, 200]]);
    }

    #[Test]
    #[BodyChecker('outputCheckerDeleteSingle')]
    public function deleteSingle(): void
    {
        $this->runRoute('get', 'user/delete/100');
    }

    #[Test]
    #[BodyChecker('outputCheckerEditForm')]
    public function edit(): void
    {
        $this->runUserEditRoute('get', 'user/edit/100');
    }

    #[Test]
    #[BodyChecker('outputCheckerPassForm')]
    public function editPass(): void
    {
        $this->addUserResolver();

        $this->runRoute('get', 'user/editPass/100');
    }

    #[Test]
    #[BodyChecker('outputCheckerSaveCreate')]
    public function saveCreate(): void
    {
        $this->runRoute('post', 'user/saveCreate', [], $this->buildUserPayload());
    }

    #[Test]
    #[TestWith([false], 'SMTP submission failure')]
    #[TestWith([true], 'audit receiver failure after submission')]
    public function saveCreateKeepsPasswordChangeMailDiagnosticsPrivate(bool $auditFailed): void
    {
        $recover = $this->createStub(UserPassRecoverService::class);
        $recover->method('requestForUserId')->willReturn('synthetic-token');
        $recover->method('getMailMessage')->willReturn(new MailMessage(sensitive: true));

        $mail = $this->createMock(MailService::class);
        $mail->expects(self::once())->method('send')->willThrowException(
            $auditFailed
                ? MailerException::auditFailed(new \RuntimeException('Synthetic receiver details', 551))
                : MailerException::submissionFailed(550)
        );

        $request = self::buildRequest(
            'post',
            'index.php',
            ['r' => 'user/saveCreate'],
            array_merge($this->buildUserPayload(), ['changepass_enabled' => '1'])
        );
        $container = $this->buildContainer($request, [
            UserPassRecoverService::class => $recover,
            MailService::class => $mail,
        ]);
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }

        $response = $container->get(\Klein\Response::class);
        self::assertSame(200, $response->code());
        self::assertSame(
            ['status' => 'ERROR', 'description' => 'Error while sending the email', 'data' => null],
            json_decode((string)$response->body(), true, flags: JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    #[BodyChecker('outputCheckerSaveEdit')]
    public function saveEdit(): void
    {
        $this->runUserEditRoute('post', 'user/saveEdit/100', $this->buildUserPayload());
    }

    #[Test]
    #[BodyChecker('outputCheckerSaveEditPass')]
    public function saveEditPass(): void
    {
        $this->runRoute(
            'post',
            'user/saveEditPass/100',
            [],
            [
                'password' => 'new-password',
                'password_repeat' => 'new-password',
            ]
        );
    }

    #[Test]
    #[BodyChecker('outputCheckerSearch')]
    public function search(): void
    {
        $generator = UserDataGenerator::factory();

        $this->addDatabaseMapperResolver(
            User::class,
            QueryResult::withTotalNumRows(
                [
                    $generator->buildUserData(),
                    $generator->buildUserData(),
                ],
                2
            )
        );

        $this->runRoute('get', 'user/search', ['search' => 'test']);
    }

    #[Test]
    #[BodyChecker('outputCheckerSearchWithTwoFactorStatus')]
    public function searchWithTwoFactorStatus(): void
    {
        $session = self::createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('wasEstablishedWithTotpRecovery')->willReturn(true);
        $session->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['id' => 100, 'isAdminApp' => true]));
        $session->method('getUserProfile')->willReturn($this->getUserProfile());

        $totp = self::createStub(TotpRecoveryService::class);
        $totp->method('resetMarker')->willReturnCallback(static fn(int $id) => match ($id) {
            4 => 'synthetic reset marker',
            5 => throw SPException::error('Synthetic status lookup failure'),
            default => null,
        });
        $totp->method('hasEnrollment')->willReturnCallback(static fn(int $id) => in_array($id, [1, 2], true));
        $totp->method('hasActiveEnrollment')->willReturnCallback(static fn(int $id) => $id === 1);

        $users = [];
        for ($id = 1; $id <= 5; $id++) {
            $users[] = $this->buildUser()->mutate(['id' => $id, 'isAdminApp' => $id === 1]);
        }
        $this->addDatabaseMapperResolver(User::class, QueryResult::withTotalNumRows($users, 5));

        $request = self::buildRequest('get', 'index.php', ['r' => 'user/search'], server: ['HTTPS' => 'on']);
        self::runApp($this->buildContainer($request, [
            Context::class => $session,
            TotpRecoveryService::class => $totp,
            'webTotpRecoveryEnabled' => true,
        ]));
    }

    #[Test]
    #[BodyChecker('outputCheckerSearchWithMandatoryPolicy')]
    public function searchWithTwoFactorStatusUnderMandatoryPolicy(): void
    {
        $session = self::createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('wasEstablishedWithTotpRecovery')->willReturn(true);
        $session->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['id' => 100, 'isAdminApp' => true]));
        $session->method('getUserProfile')->willReturn($this->getUserProfile());

        $totp = self::createStub(TotpRecoveryService::class);
        $totp->method('resetMarker')->willReturn(null);
        $totp->method('hasEnrollment')->willReturnCallback(static fn(int $id) => in_array($id, [1, 2], true));
        $totp->method('hasActiveEnrollment')->willReturnCallback(static fn(int $id) => $id === 1);

        $policy = self::createStub(TotpPolicyRepository::class);
        $policy->method('isMandatory')->willReturn(true);
        $policy->method('policySessionGeneration')->willReturn(null);
        $policy->method('current')->willReturn(new TotpPolicyState(true, null));

        $users = [];
        for ($id = 1; $id <= 3; $id++) {
            $users[] = $this->buildUser()->mutate(['id' => $id]);
        }
        $this->addDatabaseMapperResolver(User::class, QueryResult::withTotalNumRows($users, 3));

        $request = self::buildRequest('get', 'index.php', ['r' => 'user/search'], server: ['HTTPS' => 'on']);
        self::runApp($this->buildContainer($request, [
            Context::class => $session,
            TotpRecoveryService::class => $totp,
            TotpPolicyRepository::class => $policy,
            'webTotpRecoveryEnabled' => true,
        ]));
    }

    #[Test]
    #[BodyChecker('outputCheckerViewForm')]
    public function view(): void
    {
        $this->addUserResolver();

        $this->runRoute('get', 'user/view/100');
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function viewShowsStoredFlagsAsText(bool $enabled): void
    {
        $this->addDatabaseMapperResolver(User::class, new QueryResult([
            $this->buildUser()->mutate([
                'isAdminApp' => $enabled,
                'isAdminAcc' => $enabled,
                'isDisabled' => $enabled,
            ]),
        ]));

        $crawler = $this->renderUserView();
        foreach (['Application Admin', 'Accounts Admin', 'Disabled'] as $label) {
            $row = $crawler->filterXPath(sprintf('//div[@id="options-panel"]//li[.//span[normalize-space(.)="%s"]]', $label));
            self::assertCount(1, $row);
            self::assertCount(0, $row->filterXPath('.//input'));
            self::assertSame($enabled ? 'Yes' : 'No', $row->filterXPath('.//span[@class="sp-readonly-value"]')->text());
        }
    }

    #[Test]
    #[TestWith([null, false])]
    #[TestWith(['', false])]
    #[TestWith(['fixture@example.invalid', true])]
    public function viewDistinguishesEmptyMetadataFromZeroLogins(?string $email, bool $filled): void
    {
        $this->addDatabaseMapperResolver(User::class, new QueryResult([$this->buildUser()->mutate([
            'id' => 100,
            'email' => $email,
            'loginCount' => $filled ? 7 : 0,
            'lastLogin' => $filled ? '2026-01-03 04:05:06' : null,
            'lastUpdateMPass' => $filled ? 1767225600 : 0,
        ])]));
        $this->databaseQueryResolver = function (QueryData $query) use ($filled): QueryResult {
            if (isset($query->getQuery()->getBindValues()['userIdAccountEdit'])) {
                return new QueryResult($filled ? [(object)['ref' => 'UserGroup', 'name' => 'Fixture group', 'id' => 12]] : []);
            }
            return $this->resolveDatabaseQuery($query);
        };

        $crawler = $this->renderUserView();
        $field = $crawler->filterXPath('//input[@id="email" and @readonly]');
        self::assertSame($email ?? '', $field->attr('value'));
        self::assertSame($filled ? null : '—', $field->attr('placeholder'));
        $value = static fn(string $label): string => $crawler->filterXPath(
            '//div[@id="details-panel"]//tr[td[1][normalize-space(.)="' . $label . '"]]/td[2]'
        )->text();
        self::assertSame($filled ? '7' : '0', $value('Logins'));
        self::assertSame($filled ? '2026-01-03 04:05:06' : '—', $value('Last login'));
        self::assertSame($filled ? '2026-01-01 00:00:00' : '—', $value('User master password updated (UTC)'));
        if ($filled) {
            self::assertStringContainsString('UserGroup: Fixture group', $value('Used in'));
        } else {
            self::assertSame('—', $value('Used in'));
        }
    }

    private function renderUserView(): Crawler
    {
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('wasEstablishedWithTotpRecovery')->willReturn(true);
        $session->method('getUserData')->willReturn($this->getUserDataDto()->mutate(['id' => 100, 'isAdminApp' => true]));
        $session->method('getUserProfile')->willReturn($this->getUserProfile());
        $request = self::buildRequest('get', 'index.php', ['r' => 'user/view/100'], server: ['HTTPS' => 'on']);
        $container = $this->buildContainer($request, [Context::class => $session]);
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        $output = (string)$container->get(\Klein\Response::class)->body();
        self::assertSame(200, $container->get(\Klein\Response::class)->code());
        return new Crawler($this->decodeSuccessfulResponse($output)['data']['html']);
    }

    private function runUserEditRoute(string $method, string $route, array $params = []): void
    {
        $administrator = $this->buildUser()->mutate(['id' => 7, 'isAdminApp' => true]);
        $target = $this->buildUser()->mutate(['id' => 100, 'isAdminApp' => false]);
        $this->databaseQueryResolver = function (QueryData $query) use ($administrator, $target): QueryResult {
            if ($query->getMapClassName() !== User::class) {
                return $this->resolveDatabaseQuery($query);
            }

            return new QueryResult(match ($query->getQuery()->getBindValues()) {
                ['id' => 7] => [$administrator],
                ['id' => 100] => [$target],
                ['actorId' => 7, 'targetId' => 100] => [$administrator, $target],
                default => [],
            });
        };

        $session = self::createStub(Session::class);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAuthCompleted')->willReturn(true);
        $session->method('wasEstablishedWithTotpRecovery')->willReturn(true);
        $session->method('getUserData')->willReturn(UserDto::fromModel($administrator));
        $session->method('getUserProfile')->willReturn($this->getUserProfile());

        $request = self::buildRequest($method, 'index.php', ['r' => $route], $params);
        self::runApp($this->buildContainer($request, [Context::class => $session]));
    }

    private function addUserResolver(): void
    {
        $this->addDatabaseMapperResolver(
            User::class,
            new QueryResult([$this->buildUser()])
        );
    }

    private function buildUser(): User
    {
        return UserDataGenerator::factory()
                                ->buildUserData()
                                ->mutate(
                                    [
                                        'isLdap' => false,
                                        'isDisabled' => false,
                                        'isChangePass' => false,
                                    ]
                                );
    }

    private function buildUserPayload(): array
    {
        return [
            'name' => 'Test User',
            'login' => 'test.user',
            'email' => 'test.user@example.com',
            'usergroup_id' => 100,
            'userprofile_id' => 200,
            'isLdap' => 0,
            'password' => 'new-password',
            'password_repeat' => 'new-password',
        ];
    }

    private function outputCheckerViewForm(string $output): void
    {
        $this->outputCheckerForm($output, '');
    }

    private function outputCheckerForm(string $output, string $route): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        $crawler = new Crawler($json['data']['html']);
        $root = $crawler->filterXPath('//div[@id="box-popup"]');
        self::assertCount(1, $root);
        $form = $root->filterXPath('.//form[@id="frmUsers" and @name="frmUsers"]');
        self::assertCount(1, $form);
        self::assertSame('appMgmt/save', $form->attr('data-onsubmit'));
        self::assertSame($route, $form->attr('data-action-route'));
        self::assertCount(1, $form->filterXPath('.//input[@name="name"]'));
        self::assertCount($route === '' ? 0 : 1, $root->filterXPath('.//button[@form="frmUsers"]'));
    }

    private function outputCheckerEditForm(string $output): void
    {
        $this->outputCheckerForm($output, 'user/saveEdit/100');
        $crawler = new Crawler($this->decodeSuccessfulResponse($output)['data']['html']);
        self::assertCount(1, $crawler->filterXPath('//input[@id="email" and not(@placeholder) and not(@readonly)]'));
        self::assertCount(0, $crawler->filterXPath('//*[@id="details-panel"]'));
    }

    private function outputCheckerCreateForm(string $output): void
    {
        $this->outputCheckerForm($output, 'user/saveCreate');
        $json = $this->decodeSuccessfulResponse($output);
        $crawler = new Crawler($json['data']['html']);
        $ldap = $crawler->filterXPath('//form[@name="frmUsers"]//input[@name="isLdap"]');
        self::assertCount(1, $ldap);
        self::assertSame('0', $ldap->attr('value'));
        foreach (['password', 'password_repeat'] as $name) {
            $field = $crawler->filterXPath(sprintf('//form[@name="frmUsers"]//input[@name="%s"][@type="password"][@required]', $name));
            self::assertCount(1, $field, sprintf('New User must include a required %s field', $name));
        }
    }

    private function outputCheckerPassForm(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        $crawler = new Crawler($json['data']['html']);
        $form = $crawler->filterXPath('//div[@id="box-popup"]//form[@id="frmUpdUsrPass" and @name="updUsrPass"]');
        self::assertCount(1, $form);
        self::assertSame('user/savePassword', $form->attr('data-onsubmit'));
        self::assertSame('user/saveEditPass/100', $form->attr('data-action-route'));
        foreach (['password', 'password_repeat'] as $name) {
            $fields = $form->filterXPath(sprintf('.//input[@name="%s" and @type="password" and not(@value)]', $name));
            self::assertCount(1, $fields);
        }
    }

    private function outputCheckerDeleteMultiple(string $output): void
    {
        $this->assertSuccessDescription($output, 'Users deleted');
    }

    private function outputCheckerDeleteSingle(string $output): void
    {
        $this->assertSuccessDescription($output, 'User deleted');
    }

    private function outputCheckerSaveCreate(string $output): void
    {
        $this->assertSuccessDescription($output, 'User added');
    }

    private function outputCheckerSaveEdit(string $output): void
    {
        $this->assertSuccessDescription($output, 'User updated');
    }

    private function outputCheckerSaveEditPass(string $output): void
    {
        $this->assertSuccessDescription($output, 'Password updated');
    }

    private function outputCheckerSearch(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        self::assertStringContainsString('tblUsers', $json['data']['html']);
        self::assertStringNotContainsString('data-totp-status', $json['data']['html']);
        self::assertStringNotContainsString('data-totp-controls', $json['data']['html']);
        self::assertStringNotContainsString('data-disable-csrf', $json['data']['html']);
        self::assertStringNotContainsString('>2FA</th>', $json['data']['html']);
    }

    private function outputCheckerSearchWithTwoFactorStatus(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);
        $table = (new Crawler($json['data']['html']))->filterXPath('//table');
        self::assertSame(['Properties', '2FA'], array_slice($table->filterXPath('.//thead//th')->each(
            static fn(Crawler $header): string => $header->text()
        ), -3, 2));
        self::assertSame(
            ['Enabled', 'Disabled', 'Disabled', 'Setup pending', 'Unavailable'],
            $table->filterXPath('.//td[contains(@class, "cell-status")]//*[@data-totp-status]')
                  ->each(static fn(Crawler $status): string => $status->text())
        );
        self::assertCount(0, $table->filterXPath('.//td[contains(@class, "cell-nodata")]//*[@data-totp-status]'));
        self::assertCount(3, $table->filterXPath('.//*[@data-totp-controls and @data-csrf and @data-disable-csrf]'));
        self::assertCount(3, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-trigger]'));
        self::assertCount(1, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-action="require-user"]'));
    }

    private function outputCheckerSearchWithMandatoryPolicy(string $output): void
    {
        $json = $this->decodeSuccessfulResponse($output);
        $table = (new Crawler($json['data']['html']))->filterXPath('//table');
        self::assertCount(2, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-trigger]'));
        self::assertCount(0, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-action="disable-user"]'));
        self::assertCount(0, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-action="require-user"]'));
        self::assertCount(1, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-action="revoke-codes"]'));
        self::assertCount(2, $table->filterXPath('.//td[@class="cell-actions"]//*[@data-totp-action="reset-user"]'));
    }

    private function assertSuccessDescription(string $output, string $description): void
    {
        $json = $this->decodeSuccessfulResponse($output);

        self::assertSame($description, $json['description']);
    }

    /**
     * Accepts both the legacy integer status and the ActionResponse status name.
     */
    private function decodeSuccessfulResponse(string $output): array
    {
        $json = json_decode($output, true);

        self::assertIsArray($json, $output);
        self::assertTrue(in_array($json['status'] ?? null, [0, 'OK'], true), $output);

        return $json;
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function runRoute(string $method, string $route, array $paramsGet = [], array $paramsPost = []): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                $method,
                'index.php',
                array_merge(['r' => $route], $paramsGet),
                $paramsPost
            )
        );

        IntegrationTestCase::runApp($container);
    }
}
