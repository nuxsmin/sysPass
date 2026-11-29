// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { runInNewContext } from "node:vm";

const publicKey = `-----BEGIN PUBLIC KEY-----
MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC/r4OLGpIFpOgqZTPRAMTkvQPw
eiO1kqtWOzhVK6W13LdTcfWdBVbeAYssrHWGxNmxStWU9k/ufUpeE/1npvYLfTsK
FuSjouPg7ce6GhWY8TFrLRqgQwn/qDnhFutafjN75cQYUUcWdX9h0MKJQacrptdl
S+Msur77HxB+4KM8/QIDAQAB
-----END PUBLIC KEY-----`;

for (const asset of ["jsencrypt.js", "jsencrypt.min.js"]) {
    test(`${asset} preserves the leading zero byte of RSA ciphertext`, () => {
        const browser = {
            navigator: { appName: "Netscape" },
            // This fixed entropy and the synthetic key produce ciphertext starting with 0x00.
            crypto: { getRandomValues: values => values.fill(60) },
        };
        browser.window = browser;
        const source = readFileSync(new URL(`../../public/vendor/js/${asset}`, import.meta.url), "utf8");
        runInNewContext(source, browser);

        const encryptor = new browser.JSEncrypt();
        encryptor.setPublicKey(publicKey);
        const ciphertext = Buffer.from(encryptor.encrypt("Synthetic fixture value"), "base64");

        assert.equal(ciphertext.length, 128);
        assert.equal(ciphertext[0], 0);
        assert.equal(ciphertext[1], 0xf4);
    });
}
