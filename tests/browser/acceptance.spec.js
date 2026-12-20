import { test, expect } from '@playwright/test';

async function login(page, username = 'admin') {
  await page.goto('/admin/');
  await page.locator('[name="username"]').fill(username);
  await page.locator('[name="password"]').fill('FixtureTestPassword123');
  await page.locator('button[type="submit"]').click();
  await expect(page.getByRole('heading', { name: 'Overview', exact: true })).toBeVisible();
}

async function noDocumentOverflow(page) {
  const width = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    document: document.documentElement.scrollWidth,
  }));
  expect(width.document, `Horizontal document overflow at ${page.url()}`).toBeLessThanOrEqual(width.viewport + 1);
}

test('public navigation, search, unpublished content', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('heading', { name: 'Acceptance fixture' })).toBeVisible();
  await page.getByRole('link', { name: 'About acceptance' }).click();
  await expect(page.getByText('About acceptance fixture')).toBeVisible();
  const search = page.locator('input[name="q"]');
  await search.fill('About acceptance');
  await search.press('Enter');
  await expect(page.getByRole('link', { name: 'About acceptance', exact: true }).last()).toBeVisible();
  const draft = await page.goto('/section-0/private-fixture/');
  expect(draft.status()).toBe(404);
  await expect(page.locator('body')).not.toContainText('PRIVATE-READINESS-DO-NOT-LEAK');
  await page.goto('/');
  for (const width of [640, 390]) {
    await page.setViewportSize({ width, height: 844 });
    await noDocumentOverflow(page);
  }
});

test('admin navigation, keyboard palette and 200% equivalent reflow', async ({ page }) => {
  await page.goto('/');
  await login(page);
  const chart = page.locator('.linechart__line').first();
  await expect(chart).toHaveAttribute('d', /^M[\d., ]+C/);
  expect(await chart.getAttribute('d')).not.toMatch(/NaN|Infinity|INF/);
  const trigger = page.locator('#jump-trigger');
  await trigger.focus();
  await page.keyboard.press('Control+k');
  const dialog = page.locator('#jump-modal');
  await expect(dialog).toBeVisible();
  await expect(dialog).toHaveAttribute('role', 'dialog');
  await expect(page.locator('#jump-input')).toBeFocused();
  await page.locator('#jump-input').fill('Post 59');
  await expect(dialog.getByText('Post 59', { exact: true })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(trigger).toBeFocused();
  for (const path of ['/admin/', '/admin/posts/', '/admin/pages/', '/admin/categories/', '/admin/media/', '/admin/users/', '/admin/settings/', '/admin/posts/new/']) {
    const response = await page.goto(path);
    expect(response.status(), path).toBe(200);
    await page.setViewportSize({ width: 640, height: 450 });
    await noDocumentOverflow(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await noDocumentOverflow(page);
  }
});

test('editor preview, lazy pickers, shortcuts and publication', async ({ page, context }, testInfo) => {
  await login(page);
  const lookups = [];
  page.on('request', request => { if (request.url().includes('/lookup/?')) lookups.push(request.url()); });
  await page.goto('/admin/posts/new/');
  await expect(page.locator('#editor-form')).toBeVisible();
  expect(lookups).toHaveLength(0);
  const suffix = testInfo.project.name;
  const title = `Browser post ${suffix}`;
  const marker = `Browser content ${suffix}`;
  await page.locator('#post-title').fill(title);
  const content = page.locator('#post-content');
  await content.fill(marker);
  await content.focus();
  await page.keyboard.press('Control+Shift+k');
  await expect(content).toHaveValue(/\]\(url\)/);
  await expect(page.locator('#jump-modal')).toBeHidden();
  await content.fill(marker);

  await page.locator('#related-pick-btn').click();
  const related = page.locator('#related-modal');
  await expect(related).toBeVisible();
  await page.locator('#related-search').fill('Post 59');
  await expect(related.getByText('Post 59', { exact: true })).toBeVisible();
  await related.getByText('Post 59', { exact: true }).click();
  await expect(page.locator('#post-related')).toHaveValue(/post-59/);
  await expect(related).toBeHidden();
  await page.locator('.js-pick-media[data-target="post-cover"]').click();
  const media = page.locator('#media-pick-modal');
  await expect(media).toBeVisible();
  await page.locator('#media-pick-search').fill('image-54.svg');
  await expect(media.getByText('image-54.svg', { exact: true })).toBeVisible();
  await media.getByText('image-54.svg', { exact: true }).click();
  await expect(page.locator('#post-cover')).toHaveValue(/image-54\.svg/);
  await expect(media).toBeHidden();
  expect(lookups.some(url => url.includes('kind=related'))).toBeTruthy();
  expect(lookups.some(url => url.includes('kind=media'))).toBeTruthy();

  const popup = context.waitForEvent('page');
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  const preview = await popup;
  await expect(preview.getByText(marker, { exact: true })).toBeVisible();
  await preview.close();
  await page.locator('#post-status').selectOption('published');
  await page.locator('#post-slug').fill(`browser-${suffix}`);
  await page.locator('[name="category"]').selectOption('section-0');
  await page.locator('#save-btn').click();
  await expect(page.locator('#editor-form')).toBeVisible();
  await expect(page.getByText('Saved', { exact: true })).toBeVisible();
  await expect(content).toHaveValue(new RegExp(`^${marker}\\n?$`));
  const stalePage = await context.newPage();
  await stalePage.goto(page.url());
  const latest = `${marker} accepted`;
  const stale = `${marker} conflicting`;
  await content.fill(latest);
  await page.locator('#save-btn').click();
  await expect(page.getByText('Saved', { exact: true })).toBeVisible();
  await expect(content).toHaveValue(new RegExp(`^${latest}\\n?$`));
  await stalePage.locator('#post-content').fill(stale);
  await stalePage.locator('#save-btn').click();
  await expect(stalePage.getByText(/This item has changed/)).toBeVisible();
  await expect(stalePage.locator('#post-content')).toHaveValue(stale);
  await stalePage.close();
  await page.goto(`/section-0/browser-${suffix}/`);
  await expect(page.getByRole('heading', { name: title })).toBeVisible();
  await expect(page.getByText(latest, { exact: true })).toBeVisible();
  await expect(page.locator('body')).not.toContainText(stale);
});


test('draft changes, review link and trash', async ({ page, context }, testInfo) => {
  await login(page);
  await page.goto('/admin/posts/new/');
  const slug = `review-${testInfo.project.name}`;
  const original = `Original ${slug}`;
  const changed = `Changed ${slug}`;
  await page.locator('#post-title').fill(`Review ${slug}`);
  await page.locator('#post-content').fill(original);
  await page.locator('#post-status').selectOption('published');
  await page.locator('#post-slug').fill(slug);
  await page.locator('[name="category"]').selectOption('section-0');
  await page.locator('#save-btn').click();
  await expect(page.getByText('Saved', { exact: true })).toBeVisible();
  await page.locator('#post-content').fill(changed);
  await page.locator('#post-status').selectOption('working');
  await expect(page.locator('.editor__actions button')).toHaveCount(2);
  await page.locator('#save-btn').click();
  await expect(page.getByText('Saved', { exact: true })).toBeVisible();
  await expect(page.locator('#post-status')).toHaveValue('working');
  await expect(page.locator('#working-help')).toHaveCount(0);
  await expect(page.locator('[data-tab="link"]')).toHaveCount(0);
  await expect(page.locator('.editor .tabs button')).toHaveText(['Options', 'SEO', 'History', 'Fields']);
  const spacing = await page.locator('.editor .tabs button').evaluateAll(buttons => buttons.map(button => ({ padding: getComputedStyle(button).paddingInlineStart, fits: button.scrollWidth <= button.clientWidth + 1 })));
  expect(spacing.every(tab => tab.padding === '12px' && tab.fits)).toBeTruthy();
  await expect(page.locator('#post-content')).toHaveValue(new RegExp(changed));
  const visitor = await context.newPage();
  await visitor.goto(`/section-0/${slug}/`);
  await expect(visitor.getByText(original, { exact: true })).toBeVisible();
  await expect(page.getByRole('group', { name: 'Link access', exact: true })).toBeVisible();
  await expect(page.locator('#review-access button')).toHaveCount(1);
  await page.getByRole('button', { name: 'Open access', exact: true }).click();
  const review = page.getByRole('textbox', { name: 'Review link', exact: true });
  await expect(review).toBeVisible();
  await expect(page.locator('#tab-params #review-access')).toBeVisible();
  await expect(page.locator('#tab-history')).toBeHidden();
  await expect(page.locator('#review-access h3, #review-access p')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Close access', exact: true })).toBeVisible();
  await expect(page.locator('#review-access button')).toHaveCount(2);
  await expect(page.getByRole('group', { name: 'Link access', exact: true })).toBeVisible();
  let reviewUrl = await review.inputValue();
  await visitor.goto(reviewUrl);
  await expect(visitor.getByText(changed, { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Refresh link', exact: true }).click();
  await expect(review).not.toHaveValue(reviewUrl);
  expect((await visitor.goto(reviewUrl)).status()).toBe(404);
  reviewUrl = await review.inputValue();
  await visitor.goto(reviewUrl);
  await expect(visitor.getByText(changed, { exact: true })).toBeVisible();
  await page.locator('[data-tab="params"]').click();
  await page.locator('#post-status').selectOption('published');
  await page.locator('#save-btn').click();
  await expect(page.getByText('Saved', { exact: true })).toBeVisible();
  await visitor.goto(`/section-0/${slug}/`);
  await expect(visitor.getByText(changed, { exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Close access', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Open access', exact: true })).toBeVisible();
  await expect(review).toHaveCount(0);
  expect((await visitor.goto(reviewUrl)).status()).toBe(404);
  await page.goto('/admin/posts/?q=' + encodeURIComponent(`Review ${slug}`));
  await page.locator('.js-delete').click();
  await page.locator('#delete-modal button[type="submit"]').click();
  await page.locator('.sidebar__nav').getByRole('link', { name: 'Trash', exact: true }).click();
  await expect(page.locator('.sidebar__nav a.active')).toHaveText('Trash');
  const row = page.getByRole('row').filter({ hasText: `Review ${slug}` });
  await expect(row).toBeVisible();
  await expect(row.locator('[data-trash-remaining]')).toHaveText(/^\d+ d \d+ h$/);
  await expect(row.getByRole('button', { name: 'Restore', exact: true })).toHaveText('');
  await row.getByRole('button', { name: 'Restore', exact: true }).click();
  await expect(page.locator('#post-status')).toHaveValue('draft');
  expect((await visitor.goto(`/section-0/${slug}/`)).status()).toBe(404);
  await page.goto('/admin/posts/?q=' + encodeURIComponent(`Review ${slug}`));
  await page.locator('.js-delete').click();
  await page.locator('#delete-modal button[type="submit"]').click();
  await page.locator('.sidebar__nav').getByRole('link', { name: 'Trash', exact: true }).click();
  await expect(row.getByRole('button', { name: 'Delete permanently', exact: true })).toHaveText('');
  await row.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await page.locator('#delete-modal .js-modal-close').click();
  await expect(row).toBeVisible();
  await row.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await page.locator('#delete-modal button[type="submit"]').click();
  await expect(row).toHaveCount(0);
  await visitor.close();
});
