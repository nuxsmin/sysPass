// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { hasEnvironment } from './environment.mjs';

const argumentsMap = new Map();

for (let index = 2; index < process.argv.length; index += 2) {
  argumentsMap.set(process.argv[index], process.argv[index + 1]);
}

const url = argumentsMap.get('--url');
const marker = argumentsMap.get('--marker');
const timeoutSeconds = Number.parseInt(argumentsMap.get('--timeout') ?? '120', 10);
const requestTimeoutMs = Number.parseInt(argumentsMap.get('--request-timeout-ms') ?? '5000', 10);

if (!url || !marker) {
  process.stderr.write('Usage: wait-for-http.mjs --url <url> --marker <text> [--timeout <seconds>] [--request-timeout-ms <milliseconds>]\n');
  process.exit(2);
}

if (!Number.isFinite(requestTimeoutMs) || requestTimeoutMs <= 0) {
  process.stderr.write('--request-timeout-ms must be a positive integer\n');
  process.exit(2);
}

const deadline = Date.now() + timeoutSeconds * 1000;
let lastError = 'no response';

while (Date.now() < deadline) {
  // A ref'd timer keeps the process alive while the connect/response is pending.
  // AbortSignal.timeout() uses an unref'd timer, which lets Node exit 13 when the
  // first request races the container's listener before an attempt can abort.
  const controller = new AbortController();
  const requestTimer = setTimeout(() => controller.abort(), requestTimeoutMs);

  try {
    const response = await fetch(url, {
      redirect: 'error',
      signal: controller.signal,
      headers: {
        'User-Agent': 'sysPass-ui-smoke/1.0 (+https://github.com/nuxsmin/sysPass)',
      },
    });
    const body = await response.text();

    const ready = new URL(url).pathname === '/__totp_test_ready' || hasEnvironment(body, false);
    if (response.status === 200 && body.includes(marker) && ready) {
      process.stdout.write(`ready: ${response.status}\n`);
      process.exit(0);
    }

    lastError = `status ${response.status}, marker ${body.includes(marker) ? 'present' : 'missing'}, valid boot ${ready}`;
  } catch (error) {
    lastError = error instanceof Error ? error.message : String(error);
  } finally {
    clearTimeout(requestTimer);
  }

  await new Promise((resolve) => setTimeout(resolve, 500));
}

process.stderr.write(`UI server did not become ready: ${lastError}\n`);
process.exit(1);
