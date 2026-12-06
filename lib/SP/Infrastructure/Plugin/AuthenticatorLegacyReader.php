<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Infrastructure\Plugin;

use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Plugin\Dtos\AuthenticatorLegacyRecord;
use SP\Domain\Plugin\Exceptions\AuthenticatorLegacyReaderException;
use SP\Domain\Plugin\Ports\AuthenticatorLegacyReader as ReaderPort;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserRepository;

final class AuthenticatorLegacyReader implements ReaderPort
{
    /** @param UserRepository<User> $users */
    public function __construct(
        private readonly CryptInterface $crypt,
        private readonly UserRepository $users,
        private readonly MasterKeyStore $keys
    ) {
    }

    /** @return AuthenticatorLegacyRecord[] */
    public function readBlob(string $name, #[\SensitiveParameter] ?string $blob): array
    {
        if ($name !== 'Authenticator') {
            throw AuthenticatorLegacyReaderException::unsupported();
        }
        if ($blob === null) {
            throw AuthenticatorLegacyReaderException::nullBlob();
        }
        if (strlen($blob) > 16777215) {
            throw AuthenticatorLegacyReaderException::limit();
        }
        $parser = new AuthenticatorLegacyParser($blob);
        $records = $parser->blob();
        foreach ($records as $record) {
            $this->assertUserExists($record->userId);
        }
        return $records;
    }

    /** The configured store must validate the key under the master-password request lock. */
    public function readRow(
        string $name,
        int $itemId,
        #[\SensitiveParameter] string $data,
        #[\SensitiveParameter] string $key
    ): AuthenticatorLegacyRecord {
        if ($name !== 'Authenticator') {
            throw AuthenticatorLegacyReaderException::unsupported();
        }
        if (strlen($data) > 65535 || strlen($key) > 2000) {
            throw AuthenticatorLegacyReaderException::limit();
        }
        if ($itemId <= 0 || $data === '' || $key === '') {
            throw AuthenticatorLegacyReaderException::malformed();
        }
        try {
            $masterKey = $this->keys->get();
        } catch (\Throwable $e) {
            throw AuthenticatorLegacyReaderException::keyContext();
        }
        if ($masterKey === '') {
            throw AuthenticatorLegacyReaderException::keyContext();
        }
        try {
            $plaintext = $this->crypt->decrypt($data, $key, $masterKey);
        } catch (\Throwable $e) {
            throw AuthenticatorLegacyReaderException::decryptFailed();
        } finally {
            unset($masterKey);
        }
        if (strlen($plaintext) > 65535) {
            throw AuthenticatorLegacyReaderException::limit();
        }
        $record = (new AuthenticatorLegacyParser($plaintext))->row($itemId);
        $this->assertUserExists($itemId);
        return $record;
    }

    private function assertUserExists(int $id): void
    {
        try {
            $user = $this->users->getById($id)->getData();
        } catch (\Throwable $e) {
            throw AuthenticatorLegacyReaderException::userLookupFailed();
        }
        if (!$user instanceof User || $user->getId() !== $id) {
            throw AuthenticatorLegacyReaderException::identityMismatch();
        }
    }
}
