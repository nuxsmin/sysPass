// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from '@playwright/test';

const theme = new URL('../../../app/modules/web/themes/material-blue/', import.meta.url);
const captureDir = process.env.SP_UI_FOCUS_CAPTURE_DIR;
const mdlField = (id, attributes = '') =>
  `<input id="${id}" class="mdl-textfield__input" type="text" ${attributes}>
   <label class="mdl-textfield__label" for="${id}">${id}</label>`;

const generalConfiguration = `
  <div class="sp-cfg">
    <label for="field">Session duration</label>
    <div class="mdl-textfield mdl-js-textfield sp-cfg-textfield">
      <input id="field" class="mdl-textfield__input" type="number" min="1" value="15">
    </div>
  </div>`;

const surfaces = [
  ['account-search', `
    <div id="searchbox"><form><div class="sp-searchbox__primary">
      <div class="search-text">
        <input id="field" class="sp-searchbox__input" placeholder="Search accounts" aria-label="Search accounts">
      </div>
    </div></form></div>`],
  ['account-details', `
    <div class="sp-account-page"><div id="account-panel">
      <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
        ${mdlField('field', 'readonly value="Synthetic account"')}
      </div>
    </div></div>`],
  ['general-configuration', generalConfiguration],
  ['users-and-accesses', `
    <div class="mdl-textfield mdl-js-textfield mdl-textfield--expandable">
      <label class="mdl-button" for="field">Search</label>
      <div class="mdl-textfield__expandable-holder">${mdlField('field')}</div>
    </div>`],
];

const fieldStyle = (field) => field.evaluate((input) => {
  const style = getComputedStyle(input);
  const label = input.nextElementSibling;
  const indicator = label?.matches('.mdl-textfield__label') && getComputedStyle(label, '::after').display !== 'none'
    ? label : input.parentElement;
  const line = getComputedStyle(indicator, '::after');
  const wrapper = getComputedStyle(input.parentElement);
  return {
    outline: style.outlineStyle === 'none' ? 'none' : style.outlineColor,
    shadow: style.boxShadow,
    wrapperShadow: wrapper.boxShadow,
    edges: [style.borderTopWidth, style.borderRightWidth, style.borderLeftWidth],
    line: [line.visibility, line.backgroundColor, line.height, line.width],
    duration: line.transitionDuration,
    transform: line.transform,
    forcedColorAdjust: line.forcedColorAdjust,
    bottomStyle: style.borderBottomStyle,
    surface: getComputedStyle(input.closest('.sp-app')).backgroundColor,
  };
});

const loadTheme = async (page, markup) => {
  await page.setContent(markup);
  for (const file of ['material', 'selectize-custom', 'styles', 'totp']) {
    await page.addStyleTag({ path: new URL(`css/${file}.min.css`, theme).pathname });
  }
  await page.addScriptTag({ path: new URL('js/material.min.js', theme).pathname });
  await page.evaluate(() => window.componentHandler.upgradeDom());
};

const finishAnimations = (page) => page.evaluate(() =>
  Promise.all(document.getAnimations().map((animation) => animation.finished)));

const luminance = (rgb) => rgb.match(/\d+/g).slice(0, 3).map((value) => {
  const channel = Number(value) / 255;
  return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
}).reduce((total, channel, index) => total + channel * [0.2126, 0.7152, 0.0722][index], 0);

const contrast = (foreground, background) => {
  const a = luminance(foreground);
  const b = luminance(background);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
};

const assertUnderline = async (field, color) => {
  const styles = await fieldStyle(field);
  assert.equal(styles.outline, 'none');
  assert.equal(styles.shadow, 'none');
  assert.equal(styles.wrapperShadow, 'none');
  assert.deepEqual(styles.edges, ['0px', '0px', '0px']);
  assert.deepEqual(styles.line.slice(0, 3), ['visible', color, '2px']);
  assert.ok(parseFloat(styles.line[3]) > 10);
  assert.ok(contrast(color, styles.surface) >= 3, 'underline contrast must be at least 3:1');
  if (styles.transform !== 'none') {
    assert.equal(styles.transform, 'matrix(1, 0, 0, 1, 0, 0)');
  }
  return styles;
};

test('theme text fields use a visible underline with no enclosing focus styles', async (t) => {
  const browser = await chromium.launch();
  t.after(() => browser.close());

  for (const [name, markup] of surfaces) {
    await t.test(name, async () => {
      const page = await browser.newPage({ viewport: { width: 900, height: 480 } });
      try {
        await loadTheme(page, `<main class="sp-app"><div id="content">
          <h1>${name.replaceAll('-', ' ')}</h1><button id="before">Previous</button>
          ${markup}<button id="after">Next</button></div></main>`);
        await page.locator('#before').focus();
        const field = page.locator('#field');
        const beforeFocus = await field.boundingBox();
        await page.keyboard.press('Tab');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'field');
        await finishAnimations(page);
        if (captureDir) {
          await page.screenshot({ path: `${captureDir}/${name}.png` });
        }
        const styles = await fieldStyle(field);
        t.diagnostic(JSON.stringify(styles));
        await assertUnderline(field, 'rgb(57, 73, 171)');
        assert.equal(styles.duration, '0.2s');
        if (name !== 'users-and-accesses') {
          assert.deepEqual(await field.boundingBox(), beforeFocus);
        }
        await page.keyboard.press('Tab');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'after');
        await page.keyboard.press('Shift+Tab');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'field');

        await page.setViewportSize({ width: 360, height: 480 });
        await page.locator('main').evaluate((main) => main.dataset.theme = 'dark');
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.locator('#after').focus();
        if (name === 'users-and-accesses') {
          await page.locator('.mdl-textfield--expandable .mdl-button').click();
        } else {
          await field.click();
        }
        assert.equal(await page.evaluate(() => document.activeElement.id), 'field');
        await finishAnimations(page);
        const reduced = await assertUnderline(field, 'rgb(174, 187, 255)');
        assert.ok(parseFloat(reduced.duration) < 0.001);
        if (name === 'general-configuration') {
          await field.fill('0');
          assert.equal(await field.evaluate((input) => input.validity.rangeUnderflow), true);
          await finishAnimations(page);
          await assertUnderline(field, 'rgb(255, 148, 148)');
          await field.fill('15');
          await finishAnimations(page);
          await assertUnderline(field, 'rgb(174, 187, 255)');
        }

        await page.emulateMedia({ forcedColors: 'active', reducedMotion: 'reduce' });
        // Flush the new media styles before waiting for MDL's background transition.
        await fieldStyle(field);
        await finishAnimations(page);
        const forced = await fieldStyle(field);
        assert.equal(forced.forcedColorAdjust, 'none');
        assert.equal(forced.line[0], 'visible');
        assert.equal(forced.line[2], '2px');
        assert.ok(contrast(forced.line[1], forced.surface) >= 3, JSON.stringify(forced));
      } finally {
        await page.close();
      }
    });
  }

  await t.test('login autofocus and dynamically initialized password and textarea states', async () => {
    const page = await browser.newPage({ viewport: { width: 960, height: 720 } });
    try {
      await loadTheme(page, `<main class="sp-app"><div id="box-pub-noheader"><div id="box-login">
        <div class="mdl-textfield mdl-js-textfield">
          <label class="mdl-textfield__label" for="login">User</label>
          <input id="login" class="mdl-textfield__input" autofocus>
        </div></div></div><div id="fragment"></div><button id="submit">Continue</button></main>`);
      await page.waitForFunction(() => document.activeElement?.id === 'login');
      await finishAnimations(page);
      await assertUnderline(page.locator('#login'), 'rgb(57, 73, 171)');
      await page.locator('#fragment').evaluate((fragment) => {
        fragment.innerHTML = `<div class="sp-cfg"><div class="mdl-textfield mdl-js-textfield sp-cfg-textfield">
          <input id="password" class="mdl-textfield__input passwordfield__input-show"
                 aria-label="Synthetic password" type="password" value="synthetic" aria-invalid="true">
          </div></div><div class="mdl-textfield mdl-js-textfield">
          <textarea id="notes" class="mdl-textfield__input" readonly>Synthetic notes</textarea>
          <label class="mdl-textfield__label" for="notes">Notes</label>
          </div><div class="mdl-textfield mdl-js-textfield">
          <input id="disabled" class="mdl-textfield__input" disabled aria-label="Disabled"></div>`;
        window.componentHandler.upgradeDom();
        document.body.style.zoom = '2';
      });
      const password = page.locator('#password');
      await password.focus();
      await finishAnimations(page);
      assert.equal(await password.getAttribute('aria-invalid'), 'true');
      await assertUnderline(password, 'rgb(198, 40, 40)');

      await page.keyboard.press('Tab');
      const notes = page.locator('#notes');
      assert.equal(await page.evaluate(() => document.activeElement.id), 'notes');
      await finishAnimations(page);
      assert.equal((await assertUnderline(notes, 'rgb(57, 73, 171)')).bottomStyle, 'dotted');
      await page.keyboard.press('Tab');
      assert.equal(await page.evaluate(() => document.activeElement.id), 'submit');
      assert.equal(await page.locator('#submit').evaluate((el) => getComputedStyle(el).outlineWidth), '3px');
    } finally {
      await page.close();
    }
  });
});

test('configuration focus remains visible at 200% and 400% browser zoom', async () => {
  const context = await chromium.launchPersistentContext('', {
    channel: 'chromium',
    viewport: { width: 1280, height: 800 },
  });
  try {
    const page = await context.newPage();
    await page.route('http://focus-fixture.test/', (route) =>
      route.fulfill({ contentType: 'text/html', body: '<!doctype html>' }));
    await page.goto('http://focus-fixture.test/');
    await loadTheme(page, `<main class="sp-app"><button id="before">Previous</button>
      ${generalConfiguration}</main>`);
    const settings = await context.newPage();
    await settings.goto('chrome://settings/appearance');
    const field = page.locator('#field');
    for (const factor of [2, 4]) {
      await settings.evaluate((zoom) => window.chrome.settingsPrivate.setDefaultZoom(zoom), factor);
      await page.bringToFront();
      await page.waitForFunction((width) => window.innerWidth === width, 1280 / factor);
      await page.locator('#before').focus();
      await page.keyboard.press('Tab');
      assert.equal(await page.evaluate(() => document.activeElement.id), 'field');
      await finishAnimations(page);
      await assertUnderline(field, 'rgb(57, 73, 171)');
      assert.equal(await field.evaluate((input) => {
        const { left, right } = input.getBoundingClientRect();
        return left >= 0 && right <= window.innerWidth;
      }), true);
    }
  } finally {
    await context.close();
  }
});
