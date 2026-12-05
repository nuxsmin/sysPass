// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export interface FixtureCredential {
  login: string;
  password: string;
  masterPassword: string;
}

export interface UiFixture {
  totpSeed: string;
  credentials: {
    admin: FixtureCredential;
    demo: FixtureCredential;
    restricted: FixtureCredential;
  };
  trustedHttpLogout: Pick<FixtureCredential, 'login' | 'password'>;
  trustedHttpActivation: Pick<FixtureCredential, 'login' | 'password'>;
  ids: {
    groups: { demo: number; restricted: number };
    profiles: { demo: number; restricted: number };
    users: { admin: number; demo: number; restricted: number };
    clients: { primary: number; secondary: number };
    categories: { primary: number };
    tags: { primary: number };
    accounts: { parent: number; child: number };
    notifications: { sticky: number };
    files: { childDocument: number };
  };
  names: {
    demoGroup: string;
    demoProfile: string;
    restrictedGroup: string;
    restrictedProfile: string;
    client: string;
    secondClient: string;
    tag: string;
    category: string;
    parentAccount: string;
    childAccount: string;
    stickyNotification: string;
    childFile: string;
  };
  content: {
    parentLogin: string;
    childLogin: string;
    parentPassword: string;
    childPassword: string;
    childFileText: string;
  };
}

const moduleDirectory = path.dirname(fileURLToPath(import.meta.url));

export const FIXTURE = JSON.parse(
  readFileSync(path.join(moduleDirectory, '..', 'fixtures', 'e2e-fixture.json'), 'utf8'),
) as UiFixture;

export const ADMIN_CREDENTIALS = FIXTURE.credentials.admin;
export const DEMO_CREDENTIALS = FIXTURE.credentials.demo;
export const RESTRICTED_CREDENTIALS = FIXTURE.credentials.restricted;
