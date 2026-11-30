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

declare(strict_types=1);

namespace SP\Tests\Modules\Web\Controllers\ConfigEncryption;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Crypt\Ports\MasterPassService;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Tests\InjectVault;
use SP\Tests\IntegrationTestCase;

/**
 * Encryption settings boundary tests.
 */
#[Group('integration')]
#[InjectVault]
class ConfigEncryptionTest extends IntegrationTestCase
{
    private bool $mailEnabled = false;

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), ['isMailEnabled' => $this->mailEnabled]);
    }
    #[Test]
    public function removedHashOnlySaveRouteReturnsNotFound(): void
    {
        $master = $this->createMock(MasterPassService::class);
        $master->expects(self::never())->method('updateConfig');
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'configEncryption/save'], [
                'no_account_change' => '1', 'confirm_masterpass_change' => '1',
                'current_masterpass' => 'synthetic-old', 'new_masterpass' => 'synthetic-new',
                'new_masterpass_repeat' => 'synthetic-new', 'isAjax' => '1',
            ]),
            [MasterPassService::class => $master]
        );
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        self::assertSame(404, $container->get(\Klein\Response::class)->code());
    }

    #[Test]
    public function removedRefreshRouteReturnsNotFound(): void
    {
        $container = $this->buildContainer(self::buildRequest('get', 'index.php', ['r' => 'configEncryption/refresh']));
        ob_start();
        try {
            self::runApp($container);
        } finally {
            ob_end_clean();
        }
        self::assertSame(404, $container->get(\Klein\Response::class)->code());
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    public function saveTemp()
    {
        $service = $this->createMock(TemporaryMasterPassService::class);
        $service->expects(self::once())->method('create')->willReturn('synthetic temporary key');

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'configEncryption/saveTemp'], ['temporary_masterpass_maxtime' => '3600']),
            [TemporaryMasterPassService::class => $service]
        );
        ob_start();
        try {
            IntegrationTestCase::runApp($container);
            $body = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        self::assertSame('OK', $body['status']);
        self::assertTrue($body['data']['temporaryPassword'] === 'synthetic temporary key');
        self::assertSame('no-store', $container->get(\Klein\Response::class)->headers()->get('Cache-Control'));
    }

    #[Test]
    public function getCannotGenerateOrReturnATemporaryKey(): void
    {
        $service = $this->createMock(TemporaryMasterPassService::class);
        $service->expects(self::never())->method('create');
        $container = $this->buildContainer(
            self::buildRequest('get', 'index.php', ['r' => 'configEncryption/saveTemp']),
            [TemporaryMasterPassService::class => $service]
        );
        ob_start();
        try {
            self::runApp($container);
            $body = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        self::assertSame('ERROR', $body['status']);
        self::assertNull($body['data']);
    }

    #[Test]
    public function mailFailureStillReturnsTheOneTimeKey(): void
    {
        $this->mailEnabled = true;
        $service = $this->createMock(TemporaryMasterPassService::class);
        $service->expects(self::once())->method('create')->willReturn('synthetic temporary key');
        $service->expects(self::once())->method('sendByEmailForAllUsers')->willThrowException(new \RuntimeException('synthetic mail error'));
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'configEncryption/saveTemp'], ['temporary_masterpass_email' => '1']),
            [TemporaryMasterPassService::class => $service]
        );
        ob_start();
        try {
            self::runApp($container);
            $body = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        self::assertSame('OK', $body['status']);
        self::assertTrue($body['data']['temporaryPassword'] === 'synthetic temporary key');
        self::assertFalse($body['data']['emailSent']);
        self::assertStringNotContainsString('synthetic mail error', $body['description']);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function oneTimeKeyMessagesAreTranslatedInSpanish(): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('Spanish locale is not installed');
        }
        putenv('LANGUAGE=es_ES');
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');
        self::assertSame(
            'Copie ahora esta contraseña temporal. No se mostrará de nuevo.',
            \SP\__('Copy this temporary password now. It will not be shown again.')
        );
        self::assertSame(
            'Contraseña temporal generada, pero no se pudo enviar el correo electrónico.',
            \SP\__('Temporary password generated, but email delivery failed')
        );
        $this->mailEnabled = true;
        $service = $this->createStub(TemporaryMasterPassService::class);
        $service->method('create')->willReturn('synthetic temporary key');
        $service->method('sendByEmailForAllUsers')->willThrowException(new \RuntimeException('synthetic mail error'));
        $container = $this->buildContainer(
            self::buildRequest('post', 'index.php', ['r' => 'configEncryption/saveTemp'], ['temporary_masterpass_email' => '1']),
            [TemporaryMasterPassService::class => $service, LanguageInterface::class => $this->createStub(LanguageInterface::class)]
        );
        ob_start();
        try {
            self::runApp($container);
            $body = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        self::assertSame('Contraseña temporal generada, pero no se pudo enviar el correo electrónico.', $body['description']);
        self::assertTrue($body['data']['temporaryPassword'] === 'synthetic temporary key');
    }

    public static function translatedLocales(): array
    {
        return [
            ['ca_ES', 'Copieu ara aquesta contrasenya temporal. No es tornarà a mostrar.', "S'ha generat la contrasenya temporal, però no s'ha pogut enviar el correu electrònic."],
            ['da', 'Kopiér denne midlertidige adgangskode nu. Den vises ikke igen.', 'Den midlertidige adgangskode blev genereret, men e-mailen kunne ikke sendes.'],
            ['de_DE', 'Kopieren Sie dieses temporäre Passwort jetzt. Es wird nicht erneut angezeigt.', 'Das temporäre Passwort wurde erstellt, aber die E-Mail konnte nicht gesendet werden.'],
            ['es_ES', 'Copie ahora esta contraseña temporal. No se mostrará de nuevo.', 'Contraseña temporal generada, pero no se pudo enviar el correo electrónico.'],
            ['fo', 'Avrita fyribils loyniorðið nú. Tað verður ikki víst aftur.', 'Fyribils loyniorðið varð gjørt, men telduposturin kundi ikki sendast.'],
            ['fr_FR', 'Copiez ce mot de passe temporaire maintenant. Il ne sera plus affiché.', 'Le mot de passe temporaire a été généré, mais l’envoi de l’e-mail a échoué.'],
            ['hu_HU', 'Másolja ki most az ideiglenes jelszót. Nem jelenik meg újra.', 'Az ideiglenes jelszó létrejött, de az e-mail küldése sikertelen volt.'],
            ['it_IT', 'Copia ora questa password temporanea. Non verrà più mostrata.', "Password temporanea generata, ma invio dell'email non riuscito."],
            ['ja_JP', 'この一時パスワードを今すぐコピーしてください。再表示されません。', '一時パスワードは生成されましたが、メールを送信できませんでした。'],
            ['nl_NL', 'Kopieer dit tijdelijke wachtwoord nu. Het wordt niet opnieuw weergegeven.', 'Het tijdelijke wachtwoord is aangemaakt, maar de e-mail kon niet worden verzonden.'],
            ['pl_PL', 'Skopiuj teraz to hasło tymczasowe. Nie zostanie ono ponownie wyświetlone.', 'Hasło tymczasowe zostało wygenerowane, ale nie udało się wysłać wiadomości e-mail.'],
            ['pt_BR', 'Copie esta senha temporária agora. Ela não será exibida novamente.', 'Senha temporária gerada, mas não foi possível enviar o e-mail.'],
            ['ru_RU', 'Скопируйте временный пароль сейчас. Он больше не будет показан.', 'Временный пароль создан, но отправить электронное письмо не удалось.'],
        ];
    }

    #[Test]
    #[DataProvider('translatedLocales')]
    #[RunInSeparateProcess]
    public function oneTimeKeyMessagesAreAvailableInEachCatalog(string $locale, string $warning, string $failure): void
    {
        if (setlocale(LC_ALL, 'es_ES.UTF-8', 'es_ES.utf8') === false) {
            self::markTestSkipped('A non-C locale is required for gettext');
        }
        putenv('LANGUAGE=' . $locale);
        bindtextdomain('messages', dirname(__DIR__, 6) . '/app/locales');
        bind_textdomain_codeset('messages', 'UTF-8');
        textdomain('messages');
        self::assertSame($warning, \SP\__('Copy this temporary password now. It will not be shown again.'));
        self::assertSame($failure, \SP\__('Temporary password generated, but email delivery failed'));
    }

    protected function getUserDataDto(): UserDto
    {
        return parent::getUserDataDto()->mutate(['id' => 100]);
    }
}
