// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

test('demo setup opts into request debugging and passes the PhpStorm server to Compose', (t) => {
  const directory = mkdtempSync(path.join(os.tmpdir(), 'syspass-demo-compose-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const docker = path.join(directory, 'docker');
  writeFileSync(docker, `#!/bin/bash
if [[ "$*" == "compose version" ]]; then
  exit 0
fi
printf '%s\\n' "${'$'}{XDEBUG_MODE:-off}" "${'$'}{XDEBUG_CONFIG:-}" "${'$'}{DEMO_PHP_IDE_CONFIG:-}" > "$DEMO_TEST_OUTPUT"
exit 42
`, { mode: 0o700 });
  const output = path.join(directory, 'compose-env');
  const env = {
    ...process.env,
    DOCKER_BIN: docker,
    DEMO_TEST_OUTPUT: output,
    DEMO_XDEBUG_SERVER: 'Local Demo',
  };
  delete env.XDEBUG_MODE;
  delete env.XDEBUG_CONFIG;
  delete env.DEMO_PHP_IDE_CONFIG;

  const setup = (...args) => spawnSync('bash', ['scripts/setup-demo.sh', ...args], {
    cwd: REPO_ROOT,
    env,
    encoding: 'utf8',
  });

  const normal = setup();
  assert.equal(normal.status, 42, normal.stderr);
  assert.equal(readFileSync(output, 'utf8'), 'off\n\n\n');

  const debug = setup('--xdebug');
  assert.equal(debug.status, 42, debug.stderr);
  assert.equal(readFileSync(output, 'utf8'), 'debug\n\nserverName=Local Demo\n');
});

test('starting the existing demo with Xdebug only recreates its PHP services', (t) => {
  const directory = mkdtempSync(path.join(os.tmpdir(), 'syspass-demo-start-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const docker = path.join(directory, 'docker');
  writeFileSync(docker, `#!/bin/bash
if [[ "$*" != "compose version" ]]; then
  printf '%s | %s\\n' "$XDEBUG_MODE" "$*" >> "$DEMO_TEST_OUTPUT"
fi
`, { mode: 0o700 });
  const output = path.join(directory, 'docker-commands');
  const composeFile = path.join(REPO_ROOT, 'build/docker-compose-demo.yml');
  const result = spawnSync('bash', ['scripts/setup-demo.sh', '--start', '--xdebug'], {
    cwd: REPO_ROOT,
    env: { ...process.env, DOCKER_BIN: docker, COMPOSE_FILE: composeFile, DEMO_TEST_OUTPUT: output },
    encoding: 'utf8',
  });

  assert.equal(result.status, 0, result.stderr);
  const compose = `debug | compose -f ${composeFile}`;
  assert.deepEqual(readFileSync(output, 'utf8').trimEnd().split('\n'), [
    `${compose} config`,
    `${compose} up -d --force-recreate --no-deps --no-build --pull never app api`,
    `${compose} start`,
  ]);
});

function read(relativePath) {
  return readFileSync(path.join(REPO_ROOT, relativePath), 'utf8');
}

test('check-ui-required.sh reads workflow content without GNU-specific base64 flags', () => {
  const source = read('scripts/ci/check-ui-required.sh');

  assert.doesNotMatch(source, /base64\s+(--decode|-d|-D)/, 'base64 flags are not portable across GNU and BSD');
  assert.doesNotMatch(source, /command -v base64/, 'base64 must not be a required tool');
  assert.match(
    source,
    /application\/vnd\.github\.v3\.raw/,
    'the read-only check should request raw content directly from the GitHub API',
  );
  assert.match(source, /\[ "\$workflow_file" = "ui-smoke\.yml" \] && continue/);
  assert.match(
    source,
    /\[ "\$workflow_file" = "ui-smoke-run\.yml" \] && continue/,
    'the shared runner is the pipeline, not an independent aggregate reference',
  );
});

test('scripts/docker is the single shared image build entry point', () => {
  const shared = read('scripts/docker/Makefile');
  const ai = read('.ai-cli/docker/Makefile');
  const setup = read('scripts/setup-demo.sh');

  assert.match(shared, /^	docker build/m, 'scripts/docker must own the build recipe');
  assert.match(shared, /Dockerfile\.php-testing/);
  assert.doesNotMatch(ai, /^\s*docker build/m, '.ai-cli/docker must delegate instead of duplicating the recipe');
  assert.match(ai, /scripts\/docker/, '.ai-cli/docker must delegate to scripts/docker');
  assert.doesNotMatch(setup, /\.ai-cli\/docker/, 'setup-demo must use the shared scripts/docker entry point');
  assert.match(setup, /scripts\/docker/);
  assert.match(read('AGENTS.md'), /make -C scripts\/docker build/);
  assert.match(read('.ai-cli/bin/php'), /make -C scripts\/docker build/);
  assert.equal(
    existsSync(path.join(REPO_ROOT, '.ai-cli', 'docker', 'Dockerfile.composer')),
    false,
    'the deleted Dockerfile must not remain',
  );
});
