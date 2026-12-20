import { test, expect, chromium } from '@playwright/test';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

test('Chromium native page zoom 200%', async ({ baseURL }) => {
  const extension = await mkdtemp(join(tmpdir(), 'deeno-zoom-'));
  let context;
  try {
    await writeFile(join(extension, 'manifest.json'), JSON.stringify({
      manifest_version: 3, name: 'Deeno local zoom check', version: '1.0',
      background: { service_worker: 'worker.js' },
    }));
    await writeFile(join(extension, 'worker.js'), 'chrome.runtime.onInstalled.addListener(() => {});');
    context = await chromium.launchPersistentContext('', {
      channel: 'chromium', viewport: null,
      args: ['--window-size=1280,900', `--disable-extensions-except=${extension}`, `--load-extension=${extension}`],
    });
    const worker = context.serviceWorkers()[0] || await context.waitForEvent('serviceworker');
    const page = context.pages()[0] || await context.newPage();
    await page.goto(baseURL);
    const normal = await page.evaluate(() => ({ width: innerWidth, ratio: devicePixelRatio }));
    const zoom = await worker.evaluate(async () => {
      const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
      await chrome.tabs.setZoom(tab.id, 2);
      return chrome.tabs.getZoom(tab.id);
    });
    expect(zoom).toBe(2);
    await expect.poll(() => page.evaluate(() => devicePixelRatio)).toBeCloseTo(normal.ratio * 2, 1);
    await expect.poll(() => page.evaluate(() => innerWidth)).toBeLessThan(normal.width * .6);
    for (const path of ['/', '/about/', '/admin/']) {
      await page.goto(baseURL + path);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, path).toBeLessThanOrEqual(1);
    }
    await page.locator('[name="username"]').fill('admin');
    await page.locator('[name="password"]').fill('FixtureTestPassword123');
    await page.locator('button[type="submit"]').click();
    await expect(page.getByRole('heading', { name: 'Overview', exact: true })).toBeVisible();
    for (const path of ['/admin/', '/admin/posts/', '/admin/posts/new/', '/admin/settings/']) {
      await page.goto(baseURL + path);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, path).toBeLessThanOrEqual(1);
      if (path.endsWith('/new/')) await expect(page.locator('#save-btn')).toBeVisible();
    }
    console.log(`Native zoom ${zoom * 100}%, viewport ${normal.width}px → ${await page.evaluate(() => innerWidth)}px`);
  } finally {
    if (context) await context.close();
    await rm(extension, { recursive: true, force: true });
  }
});
