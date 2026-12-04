// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Page } from '@playwright/test';

import { FIXTURE } from './fixture';
import { expect } from './session';

export interface SecurityContext {
  sk: string;
  csrf: string;
}

let uniqueCounter = 0;

export function uniqueSuffix(): string {
  uniqueCounter += 1;
  const timePart = (Date.now() % 1_679_616).toString(36).padStart(4, '0');
  const seqPart = uniqueCounter.toString(36);
  const randPart = Math.random().toString(36).slice(2, 5);
  return `${timePart}${seqPart}${randPart}`;
}

export async function getSecurityContext(page: Page): Promise<SecurityContext> {
  return page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: app.sk.get(), csrf: app.config.CSRF };
  });
}

export async function createSyntheticAccount(
  page: Page,
  security: SecurityContext,
  {
    name,
    login,
    password,
  }: {
    name: string;
    login: string;
    password: string;
  },
): Promise<number> {
  const response = await page.request.post('/index.php?r=account/saveCreate', {
    headers: { 'X-CSRF': security.csrf },
    form: {
      name,
      login,
      client_id: String(FIXTURE.ids.clients.primary),
      category_id: String(FIXTURE.ids.categories.primary),
      password,
      password_repeat: password,
      sk: security.sk,
      isAjax: '1',
    },
  });
  expect(response.status()).toBe(200);
  const body = (await response.json()) as { status?: string; data?: { itemId?: number } };
  expect(body.status).toBe('OK');
  expect(typeof body.data?.itemId).toBe('number');
  expect(body.data!.itemId!).toBeGreaterThan(0);
  return body.data!.itemId!;
}

export async function extractRowIds(page: Page, html: string): Promise<string[]> {
  return page.evaluate((markup) => {
    const doc = new DOMParser().parseFromString(markup, 'text/html');
    return Array.from(doc.querySelectorAll('tr[data-item-id]'))
      .map((row) => row.getAttribute('data-item-id'))
      .filter((id): id is string => Boolean(id));
  }, html);
}

export async function cleanupSyntheticAccountsAndHistory(
  page: Page,
  security: SecurityContext,
  accountIds: number[],
  historySearchPrefix: string,
): Promise<void> {
  const headers = { 'X-CSRF': security.csrf };
  for (const accountId of accountIds) {
    await page.request
      .get(
        `/index.php?r=accountManager/delete/${accountId}&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
        { headers },
      )
      .catch(() => undefined);
  }

  const historySearch = await page.request
    .get(
      `/index.php?r=accountHistoryManager/search&search=${encodeURIComponent(historySearchPrefix)}&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
    )
    .catch(() => undefined);

  if (historySearch && historySearch.status() === 200) {
    const body = (await historySearch.json().catch(() => null)) as {
      status?: string;
      data?: { html?: string };
    } | null;
    if (body?.status === 'OK' && typeof body.data?.html === 'string') {
      const ids = await extractRowIds(page, body.data.html);
      if (ids.length > 0) {
        const itemsQuery = ids.map((id) => `items[]=${encodeURIComponent(id)}`).join('&');
        await page.request
          .get(
            `/index.php?r=accountHistoryManager/delete&${itemsQuery}&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
            { headers },
          )
          .catch(() => undefined);
      }
    }
  }
}
