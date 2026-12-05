<?php
/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
declare(strict_types=1);

namespace SP\Infrastructure\Plugin;

use SP\Domain\Plugin\Dtos\AuthenticatorLegacyRecord;
use SP\Domain\Plugin\Exceptions\AuthenticatorLegacyReaderException;

final class AuthenticatorLegacyParser
{
    private int $pos = 0;
    private const MODEL = 'SP\\Modules\\Web\\Plugins\\Authenticator\\Models\\AuthenticatorData';

    public function __construct(#[\SensitiveParameter] private readonly string $input)
    {
    }

    /** @return list<AuthenticatorLegacyRecord> */
    public function blob(): array
    {
        if (str_starts_with($this->input, 'O:')) {
            $this->fail('unsupported');
        }
        $this->literal('a:');
        $count = $this->number(':');
        if ($count > 100000 || $count > strlen($this->input) - $this->pos) {
            $this->fail('limit');
        }
        $this->literal('{');
        $records = [];
        $seen = [];
        for ($i = 0; $i < $count; ++$i) {
            $id = $this->integer();
            if ($id <= 0 || isset($seen[$id])) {
                $this->fail();
            }
            $seen[$id] = true;
            $records[] = $this->object($id, 'blob');
        }
        $this->literal('}');
        $this->end();
        return $records;
    }

    public function row(int $id): AuthenticatorLegacyRecord
    {
        $record = $this->object($id, 'row');
        $this->end();
        return $record;
    }

    private function object(int $id, string $source): AuthenticatorLegacyRecord
    {
        $this->literal('O:');
        $length = $this->number(':');
        $this->literal('"');
        if ($length !== strlen(self::MODEL)) {
            $this->fail('unsupported');
        }
        $this->literal(self::MODEL . '":7:{');
        $values = [];
        for ($i = 0; $i < 7; ++$i) {
            $key = $this->string();
            if (array_key_exists($key, $values)) {
                $this->fail();
            }
            $values[$key] = match ($key) {
                'userId', 'twofaEnabled', 'lastRecoveryTime' => $this->integer(),
                'date', 'expireDays' => $this->nullableInteger(),
                'IV' => $this->nullableString(),
                'recoveryCodes' => $this->codes(),
                default => $this->fail('unsupported'),
            };
        }
        $this->literal('}');
        foreach (['userId', 'twofaEnabled', 'date', 'expireDays', 'IV', 'recoveryCodes', 'lastRecoveryTime'] as $key) {
            if (!array_key_exists($key, $values)) {
                $this->fail();
            }
        }
        if ($values['userId'] !== $id || !in_array($values['twofaEnabled'], [0, 1], true)
            || ($values['date'] !== null && $values['date'] < 0)
            || ($values['expireDays'] !== null && ($values['expireDays'] < 0
                || $values['expireDays'] > intdiv(PHP_INT_MAX - ($values['date'] ?? 0), 86400)))
            || $values['lastRecoveryTime'] < 0
            || ($values['twofaEnabled'] === 1
                && ($values['IV'] === null || $values['date'] === null || $values['expireDays'] === null))) {
            $this->fail();
        }
        if ($values['IV'] !== null && !preg_match('/\A[A-Z2-7]{16}\z/D', $values['IV'])) {
            $this->fail(preg_match('/\A[A-Za-z2-7]{13,}\z/D', $values['IV']) ? 'unsupported' : 'malformed');
        }
        return new AuthenticatorLegacyRecord(
            $source,
            $id,
            $values['twofaEnabled'],
            $values['date'],
            $values['expireDays'],
            $values['IV'],
            $values['recoveryCodes'],
            $values['lastRecoveryTime']
        );
    }

    /** @return array<int, string> */
    private function codes(): array
    {
        $this->literal('a:');
        $count = $this->number(':');
        if ($count > 100 || $count > strlen($this->input) - $this->pos) {
            $this->fail('limit');
        }
        $this->literal('{');
        $codes = [];
        for ($i = 0; $i < $count; ++$i) {
            $index = $this->integer();
            if ($index < 0 || array_key_exists($index, $codes)) {
                $this->fail();
            }
            $code = $this->string();
            if (!preg_match('/\A[0-9a-f]{20}\z/D', $code)) {
                $this->fail(strlen($code) === 20 ? 'unsupported' : 'malformed');
            }
            $codes[$index] = $code;
        }
        $this->literal('}');
        return $codes;
    }

    private function nullableInteger(): ?int
    {
        if (substr($this->input, $this->pos, 2) === 'N;') {
            $this->pos += 2;
            return null;
        }
        return $this->integer();
    }

    private function nullableString(): ?string
    {
        if (substr($this->input, $this->pos, 2) === 'N;') {
            $this->pos += 2;
            return null;
        }
        return $this->string();
    }

    private function integer(): int
    {
        $this->literal('i:');
        return $this->number(';');
    }

    private function string(): string
    {
        $this->literal('s:');
        $length = $this->number(':');
        $this->literal('"');
        if ($length > 128) {
            $this->fail('limit');
        }
        if ($length > strlen($this->input) - $this->pos) {
            $this->fail();
        }
        $value = substr($this->input, $this->pos, $length);
        $this->pos += $length;
        $this->literal('";');
        return $value;
    }

    private function number(string $terminator): int
    {
        $end = strpos($this->input, $terminator, $this->pos);
        if ($end === false || $end - $this->pos > 19) {
            $this->fail();
        }
        $digits = substr($this->input, $this->pos, $end - $this->pos);
        if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $digits)
            || (strlen($digits) === 19 && strcmp($digits, (string)PHP_INT_MAX) > 0)) {
            $this->fail();
        }
        $this->pos = $end + 1;
        return (int)$digits;
    }

    private function literal(string $value): void
    {
        if (substr_compare($this->input, $value, $this->pos, strlen($value)) !== 0) {
            $this->fail();
        }
        $this->pos += strlen($value);
    }

    private function end(): void
    {
        if ($this->pos !== strlen($this->input)) {
            $this->fail();
        }
    }

    private function fail(string $category = 'malformed'): never
    {
        throw match ($category) {
            'unsupported' => AuthenticatorLegacyReaderException::unsupported(),
            'limit' => AuthenticatorLegacyReaderException::limit(),
            default => AuthenticatorLegacyReaderException::malformed(),
        };
    }
}
