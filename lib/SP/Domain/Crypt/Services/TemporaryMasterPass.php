<?php

declare(strict_types=1);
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

namespace SP\Domain\Crypt\Services;

use Exception;
use SP\Domain\Crypt\Services\Hash;
use SP\Domain\Config\Ports\ConfigFileService;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Notification\Dtos\MailMessage;
use SP\Domain\Common\Providers\Password;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Config\Dtos\ConfigRequest;
use SP\Domain\Config\Ports\ConfigService;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Crypt\Ports\TemporaryKeyCleanup;
use SP\Domain\Notification\Ports\MailService;
use SP\Domain\User\Ports\UserService;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;

/**
 * Class TemporaryMasterPass
 */
final class TemporaryMasterPass extends Service implements TemporaryMasterPassService
{
    /**
     * Número máximo de intentos
     */
    public const MAX_ATTEMPTS = 50;
    /**
     * Parámetros de configuración
     */
    private const PARAM_PASS     = 'tempmaster_pass';
    private const PARAM_KEY      = 'tempmaster_passkey';
    private const PARAM_HASH     = 'tempmaster_passhash';
    public const  PARAM_TIME     = 'tempmaster_passtime';
    public const  PARAM_MAX_TIME = 'tempmaster_maxtime';
    public const  PARAM_ATTEMPTS = 'tempmaster_attempts';

    private ?int $maxTime = null;

    public function __construct(
        ConfigFileService $config,
        EventDispatcherInterface $eventDispatcher,
        Context $context,
        private readonly ConfigService  $configService,
        private readonly UserService    $userService,
        private readonly MailService    $mailService,
        private readonly CryptInterface $crypt,
        private readonly MasterKeyStore $masterKeyStore,
        private readonly TemporaryKeyCleanup $temporaryKeyCleanup,
    ) {
        parent::__construct($config, $eventDispatcher, $context);
    }


    /**
     * Crea una clave temporal para encriptar la clave maestra y guardarla.
     *
     * @param int $maxTime El tiempo máximo de validez de la clave
     *
     * @return string
     * @throws ServiceException
     */
    public function create(int $maxTime = 14400): string
    {
        try {
            $this->maxTime = time() + $maxTime;

            // Encriptar la clave maestra con hash aleatorio generado
            $randomKey = Password::generateRandomBytes(32);
            $secureKey = $this->crypt->makeSecuredKey($randomKey);

            $configRequest = new ConfigRequest();
            $configRequest->add(
                self::PARAM_PASS,
                $this->crypt->encrypt($this->masterKeyStore->get(), $secureKey, $randomKey)
            );
            $configRequest->add(self::PARAM_KEY, $secureKey);
            $configRequest->add(self::PARAM_HASH, Hash::hashKey($randomKey));
            $configRequest->add(self::PARAM_TIME, (string)time());
            $configRequest->add(self::PARAM_MAX_TIME, (string)$this->maxTime);
            $configRequest->add(self::PARAM_ATTEMPTS, '0');

            $this->configService->saveBatch($configRequest);

            $this->eventDispatcher->notify(
                'create.tempMasterPassword',
                new Event(
                    $this,
                    EventMessage::build()->addDescription(__u('Generate temporary password'))
                )
            );

            return $randomKey;
        } catch (Exception $e) {
            throw new ServiceException(__u('Error while generating the temporary password'));
        }
    }

    /**
     * Comprueba si la clave temporal es válida
     *
     * @param string $key clave a comprobar
     *
     * @return bool
     * @throws ServiceException
     */
    public function checkKey(string $key): bool
    {
        try {
            $passMaxTime = (int)$this->configService->getByParam(self::PARAM_MAX_TIME);

            // Comprobar si el tiempo de validez o los intentos se han superado
            if ($passMaxTime === 0) {
                $this->eventDispatcher->notify(
                    'check.tempMasterPassword',
                    new Event(
                        $this,
                        EventMessage::build()
                            ->addDescription(__u('Temporary password expired'))
                    )
                );

                return false;
            }

            $passTime = (int)$this->configService->getByParam(self::PARAM_TIME);
            $attempts = (int)$this->configService->getByParam(self::PARAM_ATTEMPTS);

            if ($attempts >= self::MAX_ATTEMPTS
                || $passTime <= 0 || time() >= $passMaxTime
            ) {
                $this->expire();

                return false;
            }

            $isValid = Hash::checkHashKey(
                $key,
                $this->configService->getByParam(self::PARAM_HASH)
            );

            if (!$isValid) {
                $this->configService->save(self::PARAM_ATTEMPTS, (string)($attempts + 1));
            }

            return $isValid;
        } catch (NoSuchItemException) {
            return false;
        } catch (Exception $e) {
            throw new ServiceException(__u('Error while checking the temporary password'));
        }
    }

    public function isCurrentKey(string $key): bool
    {
        try {
            $maxTime = (int)$this->configService->getByParam(self::PARAM_MAX_TIME);
            $created = (int)$this->configService->getByParam(self::PARAM_TIME);
            $attempts = (int)$this->configService->getByParam(self::PARAM_ATTEMPTS);
            if ($maxTime === 0 || $created <= 0 || time() >= $maxTime || $attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            $hash = $this->configService->getByParam(self::PARAM_HASH);
            return is_string($hash) && $hash !== '' && Hash::checkHashKey($key, $hash);
        } catch (NoSuchItemException) {
            return false;
        } catch (Exception $e) {
            throw new ServiceException(__u('Error while checking the temporary password'));
        }
    }

    public function activeGrant(): ?string
    {
        try {
            $expiry = (int)$this->configService->getByParam(self::PARAM_MAX_TIME);
            $created = (int)$this->configService->getByParam(self::PARAM_TIME);
            $attempts = (int)$this->configService->getByParam(self::PARAM_ATTEMPTS);
            $hash = $this->configService->getByParam(self::PARAM_HASH);

            return $created > 0 && $expiry > time() && $attempts < self::MAX_ATTEMPTS && $hash
                ? hash('sha256', serialize([$created, $expiry, $hash]))
                : null;
        } catch (NoSuchItemException) {
            return null;
        }
    }

    /**
     * @throws ServiceException
     */
    protected function expire(): void
    {
        $this->cleanupExpired();
    }

    public function cleanupExpired(): bool
    {
        if ($this->temporaryKeyCleanup->cleanup()) {
            $this->eventDispatcher->notify(
                'expire.tempMasterPassword',
                new Event($this, EventMessage::build()->addDescription(__u('Temporary password expired')))
            );
            return true;
        }
        return false;
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     * @throws \PHPMailer\PHPMailer\Exception
     */
    public function sendByEmailForGroup(int $groupId, string $key): void
    {
        $mailMessage = $this->getMessageForEmail($key);

        $emails = array_map(
            static function ($value) {
                return $value->email;
            },
            $this->userService->getUserEmailForGroup($groupId)
        );

        $this->mailService->send($mailMessage->getTitle(), $emails, $mailMessage);
    }

    private function getMessageForEmail(string $key): MailMessage
    {
        $mailMessage = new MailMessage();
        $mailMessage->setTitle(sprintf(__u('%s Temporary Master Password'), AppInfoInterface::APP_NAME));
        $mailMessage->addDescription(
            __u(
                'A temporary Master Password has been generated. When prompted at login, select Temporary Master Password and enter the password below.'
            )
        );
        $mailMessage->addDescription(sprintf(__u('The temporary Master Password is: %s'), $key));
        $mailMessage->addDescription(sprintf(__u('This password will be valid until: %s'), date('r', $this->maxTime)));
        $mailMessage->addDescription(__u('Please, don\'t forget to log in as soon as possible to save the changes.'));

        return $mailMessage;
    }

    /**
     * @throws \PHPMailer\PHPMailer\Exception
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function sendByEmailForAllUsers(string $key): void
    {
        $mailMessage = $this->getMessageForEmail($key);

        $emails = array_map(
            static function ($value) {
                return $value->email;
            },
            $this->userService->getUserEmailForAll()
        );

        $this->mailService->send($mailMessage->getTitle(), $emails, $mailMessage);
    }

    /**
     * Devuelve la clave maestra que ha sido encriptada con la clave temporal
     *
     * @param $key string con la clave utilizada para encriptar
     *
     * @return string con la clave maestra desencriptada
     * @throws NoSuchItemException
     * @throws ServiceException
     * @throws CryptException
     */
    public function getUsingKey(string $key): string
    {
        return $this->crypt->decrypt(
            $this->configService->getByParam(self::PARAM_PASS),
            $this->configService->getByParam(self::PARAM_KEY),
            $key
        );
    }
}
