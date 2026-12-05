// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
'use strict';

const { createHmac } = require('node:crypto');

/** @param {string | Buffer} seed */
function authenticatorCode(seed) {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const digest = createHmac('sha1', seed).update(counter).digest();
  const offset = digest[digest.length - 1] & 15;
  return String((digest.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(6, '0');
}

module.exports = { authenticatorCode };
