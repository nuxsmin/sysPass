<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Tests\Infrastructure\Plugin;

use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Crypt\Crypt;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Ports\MasterKeyStore;
use SP\Domain\Database\Dtos\QueryResult;
use SP\Domain\User\Models\User;
use SP\Domain\User\Ports\UserRepository;
use SP\Domain\Plugin\Ports\AuthenticatorLegacyReader as ReaderPort;
use SP\Infrastructure\Plugin\AuthenticatorLegacyReader;
use SP\Domain\Plugin\Exceptions\AuthenticatorLegacyReaderException;
use SP\Tests\Stubs\AuthenticatorPluginBlobFixture;
use SP\Tests\Stubs\AuthenticatorEncryptedLegacyFixture as Encrypted;
use SP\Tests\Stubs\AuthenticatorLegacyShapesPhp74Fixture as Shapes;
use SP\Tests\Stubs\AuthenticatorEncryptedPhp74Fixture as Encrypted74;
use SP\Tests\Stubs\AuthenticatorPluginWritePhp74Fixture as Write74;

final class AuthenticatorLegacyReaderTest extends TestCase
{
    public function testFailureTraceRedactsBlobWhenExceptionArgumentsAreEnabled(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $this->reader()->readBlob('Authenticator', 'synthetic-trace-secret');
                self::fail('Expected rejection');
            } catch (AuthenticatorLegacyReaderException $e) {
                $frames = array_values(array_filter(
                    $e->getTrace(),
                    static fn (array $frame) => ($frame['function'] ?? '') === 'readBlob'
                ));
                self::assertCount(1, $frames);
                self::assertInstanceOf(\SensitiveParameterValue::class, $frames[0]['args'][1]);
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testEncryptedFailureTraceRedactsCiphertextAndProtectedKey(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $this->reader()->readRow('Authenticator', 42, 'synthetic-ciphertext', 'synthetic-protected-key');
                self::fail('Expected rejection');
            } catch (AuthenticatorLegacyReaderException $e) {
                $frames = array_values(array_filter(
                    $e->getTrace(),
                    static fn (array $frame) => ($frame['function'] ?? '') === 'readRow'
                ));
                self::assertCount(1, $frames);
                self::assertInstanceOf(\SensitiveParameterValue::class, $frames[0]['args'][2]);
                self::assertInstanceOf(\SensitiveParameterValue::class, $frames[0]['args'][3]);
                self::assertNull($e->getPrevious());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function testRejectsOversizedAuthenticatedPlaintext(): void
    {
        $crypt = $this->createStub(CryptInterface::class);
        $crypt->method('decrypt')->willReturn(str_repeat('x', 65536));
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willReturn('synthetic-key');
        $reader = new AuthenticatorLegacyReader($crypt, $this->createStub(UserRepository::class), $keys);
        try {
            $reader->readRow('Authenticator', 42, 'synthetic-ciphertext', 'synthetic-protected-key');
            self::fail('Expected limit rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame('limit', $e->category);
        }
    }

    public function testOversizedEnvelopeIsRejectedBeforeKeyAccessOrDecryption(): void
    {
        $crypt = $this->createMock(CryptInterface::class);
        $crypt->expects(self::never())->method('decrypt');
        $keys = $this->createMock(MasterKeyStore::class);
        $keys->expects(self::never())->method('get');
        $reader = new AuthenticatorLegacyReader($crypt, $this->createStub(UserRepository::class), $keys);
        try {
            $reader->readRow('Authenticator', 42, str_repeat('x', 65536), 'synthetic-protected-key');
            self::fail('Expected limit rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame('limit', $e->category);
        }
    }

    public function testReaderExposesTheMigrationFacingPort(): void
    {
        self::assertInstanceOf(ReaderPort::class, $this->reader());
    }

    public function testRejectsAnEnrollmentWhoseUserNoLongerExists(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn(new QueryResult());
        $reader = new AuthenticatorLegacyReader(new Crypt(), $users, $this->createStub(MasterKeyStore::class));
        $this->expectException(AuthenticatorLegacyReaderException::class);
        $reader->readBlob('Authenticator', base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true));
    }

    public function testRejectsAUserLookupReturningADifferentIdentity(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturn(new QueryResult([new User(['id' => 43])]));
        $reader = new AuthenticatorLegacyReader(new Crypt(), $users, $this->createStub(MasterKeyStore::class));
        $this->expectException(AuthenticatorLegacyReaderException::class);
        $reader->readBlob('Authenticator', base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true));
    }

    public function testEncryptedRowRequiresAValidatedKeyFromTheStore(): void
    {
        $users = $this->createStub(UserRepository::class);
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willThrowException(new \RuntimeException('sensitive detail'));
        $reader = new AuthenticatorLegacyReader(new Crypt(), $users, $keys);
        try {
            $reader->readRow('Authenticator', 42, Encrypted::DATA, Encrypted::KEY);
            self::fail('Expected rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame('key_context', $e->category);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('sensitive detail', $e->getMessage());
        }
    }

    public function testReadsHistoricalBlob(): void
    {
        $reader = $this->reader();
        $records = $reader->readBlob('Authenticator', base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true));
        self::assertCount(1, $records);
        self::assertSame(42, $records[0]->userId);
        self::assertSame('JBSWY3DPEHPK3PXP', $records[0]->secret);
    }

    public function testEnabledEnrollmentRequiresDateAndExpirationFields(): void
    {
        $blob = base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true);
        foreach (['s:4:"date";i:1600000000;' => 's:4:"date";N;',
                  's:10:"expireDays";i:90;' => 's:10:"expireDays";N;'] as $original => $replacement) {
            try {
                $this->reader()->readBlob('Authenticator', str_replace($original, $replacement, $blob));
                self::fail('Expected rejection');
            } catch (AuthenticatorLegacyReaderException $e) {
                self::assertSame('malformed', $e->category);
            }
        }
    }

    public function testPotentiallyUsableUnverifiedCredentialShapesAreUnsupported(): void
    {
        $blob = base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true);
        foreach ([
            str_replace('JBSWY3DPEHPK3PXP', 'jbswy3dpehpk3pxp', $blob),
            str_replace('0123456789abcdef0123', '0123456789abcdef012g', $blob),
        ] as $input) {
            try {
                $this->reader()->readBlob('Authenticator', $input);
                self::fail('Expected unsupported input');
            } catch (AuthenticatorLegacyReaderException $e) {
                self::assertSame('unsupported', $e->category);
            }
        }
    }

    public function testReadsHistoricalEncryptedRow(): void
    {
        $reader = $this->reader();
        $record = $reader->readRow('Authenticator', 42, Encrypted::DATA, Encrypted::KEY);
        self::assertSame(42, $record->userId);
        self::assertSame('JBSWY3DPEHPK3PXP', $record->secret);
    }

    public function testReadsPhp74HistoricalEnvelopes(): void
    {
        $row = $this->reader(Encrypted74::PASSWORD)->readRow('Authenticator', 42, Encrypted74::DATA, Encrypted74::KEY);
        self::assertSame('JBSWY3DPEHPK3PXP', $row->secret);
        foreach ([Write74::CREATE, Write74::UPDATE] as $envelope) {
            $row = $this->reader(Write74::PASSWORD)->readRow('Authenticator', 42, $envelope['data'], $envelope['key']);
            self::assertSame(42, $row->userId);
            self::assertCount(2, $row->recoveryCodes);
        }
    }

    public function testRejectsTruncatedBlobWithoutExposingItsContents(): void
    {
        $reader = $this->reader();
        try {
            $reader->readBlob('Authenticator', 'a:1:{');
            self::fail('Expected rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertInstanceOf(SPException::class, $e);
            self::assertSame(AuthenticatorLegacyReaderException::MALFORMED, $e->getCode());
            self::assertSame('malformed', $e->category);
            self::assertStringNotContainsString('a:1:{', $e->getMessage());
        }
    }

    public function testEveryTruncationFailsWithASanitizedReaderError(): void
    {
        $reader = $this->reader();
        $blob = base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true);
        for ($length = 0; $length < strlen($blob); ++$length) {
            try {
                $reader->readBlob('Authenticator', substr($blob, 0, $length));
                self::fail('Truncated input was accepted');
            } catch (AuthenticatorLegacyReaderException $e) {
                self::assertNull($e->getPrevious());
                self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $e->getMessage());
            }
        }
    }

    public function testReadsEmptyAndMultipleUserFixtures(): void
    {
        $reader = $this->reader();
        self::assertSame([], $reader->readBlob('Authenticator', base64_decode(Shapes::EMPTY_ARRAY_BASE64, true)));
        $records = $reader->readBlob('Authenticator', base64_decode(Shapes::MULTI_USER_BASE64, true));
        self::assertSame([42, 81], array_map(static fn ($record) => $record->userId, $records));
        self::assertSame(0, $records[0]->expireDays);
        self::assertSame([], $records[1]->recoveryCodes);
    }

    public function testReadsSyntheticInactiveDefaultModel(): void
    {
        $object = base64_decode(Shapes::DEFAULT_INACTIVE_BASE64, true);
        $records = $this->reader()->readBlob('Authenticator', 'a:1:{i:99;' . $object . '}');
        self::assertSame(0, $records[0]->enabled);
        self::assertNull($records[0]->date);
        self::assertNull($records[0]->expireDays);
        self::assertNull($records[0]->secret);
        self::assertSame([], $records[0]->recoveryCodes);
    }

    public function testUserLookupErrorsAreSanitized(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willThrowException(new \RuntimeException('sensitive lookup detail'));
        $reader = new AuthenticatorLegacyReader(new Crypt(), $users, $this->createStub(MasterKeyStore::class));
        try {
            $reader->readBlob('Authenticator', base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true));
            self::fail('Expected rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame('user_lookup', $e->category);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('sensitive lookup detail', $e->getMessage());
        }
    }

    public function testRecoveryCodeLimitIsEnforcedAtTheBoundary(): void
    {
        $blob = base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true);
        $original = serialize(['0123456789abcdef0123', 'fedcba9876543210fedc']);
        $hundred = array_fill(0, 100, '0123456789abcdef0123');
        $reader = $this->reader();
        $records = $reader->readBlob('Authenticator', str_replace($original, serialize($hundred), $blob));
        self::assertCount(100, $records[0]->recoveryCodes);
        $hundred[] = '0123456789abcdef0123';
        try {
            $reader->readBlob('Authenticator', str_replace($original, serialize($hundred), $blob));
            self::fail('Expected limit rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame('limit', $e->category);
        }
    }

    public function testNearMaximumBlobWithDenseRecoveryCodesFitsTheMemoryBudget(): void
    {
        $blob = base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true);
        $object = substr($blob, strlen('a:1:{i:42;'), -1);
        $codes = serialize(array_fill(0, 100, '0123456789abcdef0123'));
        $object = str_replace(serialize(['0123456789abcdef0123', 'fedcba9876543210fedc']), $codes, $object);
        $body = '';
        $count = 0;
        while (true) {
            $id = $count + 1;
            $entry = 'i:' . $id . ';' . str_replace('s:6:"userId";i:42;', 's:6:"userId";i:' . $id . ';', $object);
            if (strlen($body) + strlen($entry) + 20 > 16777215) {
                break;
            }
            $body .= $entry;
            ++$count;
        }
        $blob = 'a:' . $count . ':{' . $body . '}';
        unset($body, $entry, $object, $codes);
        self::assertGreaterThan(16770000, strlen($blob));
        memory_reset_peak_usage();
        $start = memory_get_usage(true);
        $records = $this->reader()->readBlob('Authenticator', $blob);
        $peak = memory_get_peak_usage(true);
        self::assertCount($count, $records);
        self::assertSame(100, count($records[$count - 1]->recoveryCodes));
        self::assertLessThan(256 * 1024 * 1024, $peak - $start, 'Reader allocation exceeds 256 MiB');
    }

    public function testNearMaximumBlobWithManyUsersFitsTheMemoryBudget(): void
    {
        $object = base64_decode(Shapes::DEFAULT_INACTIVE_BASE64, true);
        $body = '';
        $count = 0;
        while (true) {
            $id = $count + 1;
            $entry = 'i:' . $id . ';' . str_replace('s:6:"userId";i:99;', 's:6:"userId";i:' . $id . ';', $object);
            if (strlen($body) + strlen($entry) + 20 > 16777215) {
                break;
            }
            $body .= $entry;
            ++$count;
        }
        $blob = 'a:' . $count . ':{' . $body . '}';
        unset($body, $entry, $object);
        self::assertGreaterThan(16770000, strlen($blob));
        memory_reset_peak_usage();
        $start = memory_get_usage(true);
        $records = $this->reader()->readBlob('Authenticator', $blob);
        $peak = memory_get_peak_usage(true);
        self::assertCount($count, $records);
        self::assertSame($count, $records[$count - 1]->userId);
        self::assertLessThan(256 * 1024 * 1024, $peak - $start, 'Reader allocation exceeds 256 MiB');
    }

    public function testRejectsWholeBlobIfAnyUserIsMissing(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturnCallback(
            static fn (int $id) => new QueryResult($id === 42 ? [new User(['id' => 42])] : [])
        );
        $reader = new AuthenticatorLegacyReader(new Crypt(), $users, $this->createStub(MasterKeyStore::class));
        try {
            $reader->readBlob('Authenticator', base64_decode(Shapes::MULTI_USER_BASE64, true));
            self::fail('Expected rejection');
        } catch (AuthenticatorLegacyReaderException $e) {
            self::assertSame('identity', $e->category);
        }
    }

    public function testRejectsInvalidInputsAndResourceLimits(): void
    {
        $reader = $this->reader();
        $blob = base64_decode(AuthenticatorPluginBlobFixture::DATA_BASE64, true);
        $inputs = [
            ['Authenticator', null, 'null'],
            ['authenticator', $blob, 'unsupported'],
            ['Authenticator', str_repeat('x', 16777216), 'limit'],
            ['Authenticator', 'a:100001:{}', 'limit'],
            ['Authenticator', $blob . 'x', 'malformed'],
            ['Authenticator', str_replace('i:42;O:', 'i:43;O:', $blob), 'malformed'],
            ['Authenticator', str_replace('AuthenticatorData', 'AuthenticatorDatb', $blob), 'malformed'],
            ['Authenticator', str_replace('s:12:"twofaEnabled";i:1;', 's:6:"userId";i:1;', $blob), 'malformed'],
            ['Authenticator', str_replace('0123456789abcdef0123', '0123456789abcdef012g', $blob), 'unsupported'],
            ['Authenticator', str_replace('i:1600000000;', 'i:-1;', $blob), 'malformed'],
            ['Authenticator', str_replace('i:1;s:20:', 'i:0;s:20:', $blob), 'malformed'],
            ['Authenticator', str_replace('s:13:"recoveryCodes";a:2:', 's:13:"recoveryCodes";a:101:', $blob), 'limit'],
            ['Authenticator', str_replace('s:12:"twofaEnabled";i:1;', 's:12:"twofaEnabled";b:1;', $blob), 'malformed'],
            ['Authenticator', str_replace('s:2:"IV";s:16:', 's:2:"IV";s:15:', $blob), 'malformed'],
            ['Authenticator', str_replace('s:4:"date";i:1600000000;', 's:4:"date";i:9223372036854775808;', $blob), 'malformed'],
            ['Authenticator', str_replace('s:16:"JBSWY3DPEHPK3PXP"', 's:129:"' . str_repeat('A', 129) . '"', $blob), 'limit'],
            ['Authenticator', 'a:1:{i:1;a:1:{i:1;R:1;}}', 'malformed'],
            ['Authenticator', 'a:1:{i:1;R:1;}', 'malformed'],
            ['Authenticator', 'a:999999999999999999999999:{}', 'malformed'],
            ['Authenticator', 'O:4:"Vault":0:{}', 'unsupported'],
        ];
        foreach ($inputs as [$name, $input, $category]) {
            try {
                $reader->readBlob($name, $input);
                self::fail('Expected rejection');
            } catch (AuthenticatorLegacyReaderException $e) {
                self::assertSame($category, $e->category);
            }
        }
    }

    public function testEncryptedFailuresAreNonSecret(): void
    {
        $corrupt = Encrypted::DATA;
        $corrupt[20] = $corrupt[20] === '0' ? '1' : '0';
        foreach ([
            [42, Encrypted::DATA, Encrypted::KEY, 'wrong-key', 'decrypt'],
            [42, $corrupt, Encrypted::KEY, Encrypted::PASSWORD, 'decrypt'],
            [43, Encrypted::DATA, Encrypted::KEY, Encrypted::PASSWORD, 'malformed'],
            [42, str_repeat('x', 65536), Encrypted::KEY, Encrypted::PASSWORD, 'limit'],
            [42, Encrypted::DATA, str_repeat('x', 2001), Encrypted::PASSWORD, 'limit'],
        ] as [$id, $data, $key, $password, $category]) {
            try {
                $this->reader($password)->readRow('Authenticator', $id, $data, $key);
                self::fail('Expected rejection');
            } catch (AuthenticatorLegacyReaderException $e) {
                self::assertSame($category, $e->category);
                self::assertStringNotContainsString($password, $e->getMessage());
                self::assertNull($e->getPrevious());
            }
        }
    }

    private function reader(string $password = Encrypted::PASSWORD): AuthenticatorLegacyReader
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('getById')->willReturnCallback(
            static fn (int $id) => new QueryResult([new User(['id' => $id])])
        );
        $keys = $this->createStub(MasterKeyStore::class);
        $keys->method('get')->willReturn($password);
        return new AuthenticatorLegacyReader(new Crypt(), $users, $keys);
    }
}
