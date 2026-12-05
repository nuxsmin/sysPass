<!-- Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org -->

# Legacy Authenticator encrypted-row size limits

This investigation supports [the migration plan](totp-plugin-retirement.md) and [bounded reader design](authenticator-bounded-reader-design.md). It examines the pinned sysPass 3.2.11 source and Defuse 2.3.1 format, not every historical database or an implemented migration. No MySQL/MariaDB write or SQL-mode test was performed.

## Source schema and verified envelope

The historical [PluginData schema](https://github.com/nuxsmin/sysPass/blob/9d0e169d2163897238877fb65130db47fe1ddcfa/schemas/31019012201.sql) stores `data` as `BLOB` and its separately protected `key` as `VARBINARY(2000)`. The plugin operation serializes the model and the data service encrypts it before the repository write, as described in [legacy repository research](totp-historical-repository-contract-research.md). This encrypted per-user row is distinct from the older plaintext serialized `Plugin.data` array, which is `MEDIUMBLOB`.

In the pinned [sysPass Crypt wrapper](https://github.com/nuxsmin/sysPass/blob/9d0e169d2163897238877fb65130db47fe1ddcfa/lib/SP/Core/Crypt/Crypt.php), Defuse encryption is called without requesting raw binary output. The pinned [Defuse 2.3.1 Crypto implementation](https://github.com/defuse/php-encryption/blob/77880488b9954b7884c25555c2a0ea9e7053f9d2/src/Crypto.php) builds the current-version envelope and emits hexadecimal; [Core](https://github.com/defuse/php-encryption/blob/77880488b9954b7884c25555c2a0ea9e7053f9d2/src/Core.php) specifies 4 bytes of version, 32 salt, 16 IV and 32 MAC, with AES-CTR ciphertext the same length as plaintext. Thus, for this verified version and output mode only:

```text
stored data bytes = 2 × (serialized plaintext bytes + 84)
```

A `BLOB` can contain at most 65,535 bytes ([MariaDB BLOB documentation](https://mariadb.com/docs/server/reference/data-types/string-data-types/blob)). Because this format's hexadecimal output has even length, 32,683 plaintext bytes correspond to 65,534 stored bytes, while 32,684 correspond to 65,536 and exceed the column. These are calculated limits, not proof that every payload up to that size can be persisted: server limits, actual schema and write behavior also matter. The serialized PHP object includes property names, types, lengths and values, not just the seed or recovery-code contents.

The parent agent ran a synthetic probe using the *current* Defuse 2.4 implementation and confirmed this formula for plaintext lengths 0, 1, 1,024, 32,683 and 32,684 bytes. Separately, the pinned historical PHP 7.4/Defuse 2.3.1 fixture contains 323 plaintext bytes, 814 ciphertext bytes and a 512-byte protected-key encoding. The fixture's measured size is one sample, not a general guarantee about all key formats. No source `PluginData` database column or SQL mode was involved in either check.

## Persistence and reader implications

MySQL documents that in non-strict SQL mode an oversized BLOB value can be truncated with a warning; strict mode can reject the write ([MySQL BLOB documentation](https://dev.mysql.com/doc/refman/8.4/en/blob.html)). MariaDB documents an error for an overlong BLOB in strict mode ([MariaDB BLOB documentation](https://mariadb.com/docs/server/reference/data-types/string-data-types/blob)). Actual behavior depends on the deployed server, session SQL mode and schema. These docs do not prove that any sysPass deployment stored truncated data. A row might also be damaged for unrelated reasons; do not infer the cause from length alone.

The migration should apply the declared schema maximum as a **pre-decryption resource bound**, then authenticate and decode the envelope as already planned. Truncated hexadecimal, missing/incomplete keys, invalid headers and authentication failures are unreadable source and must block that row; never interpret the failure as an empty enrollment or retry as plaintext. Retain the source and report a non-secret failure category. An odd stored length is incompatible with the inspected ASCII-hex format, but do not use the 84-byte formula to classify unknown formats as valid or to guess alternate encryption. A decodable plaintext must separately satisfy parser, model and ownership limits.

Typical plugin-generated records with ten 20-character recovery codes are much smaller than the computed boundary, but serialized model and array sizes vary; no survey of production rows has been performed. A large or malformed input is not proof of a compromised or modified installation. Before claiming support for another sysPass or Defuse version, inspect its storage types and envelope output independently. Do not change the source column or truncate to make migration succeed.

## Verification required

- Generate synthetic serialized models near the boundary using the pinned historical PHP/Defuse path and verify exact ciphertext and key lengths; the current-library probe alone is not an exhaustive historical-format test.
- With an isolated supported MySQL/MariaDB database, run the actual historical repository insert and update below and above the limit under explicitly controlled strict and non-strict SQL modes. Inspect returned affected-row status, warnings and stored byte lengths. Do not infer that a successful query means an oversized value was stored intact.
- Test malformed, even- and odd-length, truncated ciphertext/key and wrong-password cases through the eventual migration boundary. Assert fail-closed behavior, no partial target enrollment, source preservation and no ciphertext or key in diagnostics.
- Test a blob near the separate `MEDIUMBLOB` maximum, parser budgets, schema drift, row-size/packet limits and interrupted or resumed migration independently. Do not require a near-maximum ordinary record for normal migration, and do not mistake these capacity checks for evidence of enrollment authority.
