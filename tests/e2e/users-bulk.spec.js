const { test } = require('@playwright/test');
const path = require('node:path');
const { wpEval, expect, fixture, login } = require('./helpers');

const id = fixture.subscriberId;
const store = '$s=new AuthorOrUserImage\\Image_Store();';
const state = () => wpEval(`${store}echo (int)$s->get_user_attachment_id(${id}),' ',$s->is_blocked(${id})?'blocked':'allowed';`);
const giveAvatar = () => wpEval(`${store}$r=$s->save_local_file('${path.join(__dirname, 'fixtures', 'maya.png')}',${id});echo is_int($r)?'ok':$r->get_error_code();`);
const allow = () => wpEval(`${store}$s->set_blocked(${id},false);`);

async function bulk(page, action) {
  // The list is paged; search for the user so the row is on the first page.
  await page.goto(`/wp-admin/users.php?s=mayachen`);
  await page.locator(`#user_${id}`).check();
  await page.locator('#bulk-action-selector-top').selectOption(action);
  await page.locator('#doaction').click();
}

test.afterAll(() => allow());

test('an administrator removes an avatar and blocks and allows uploads from the Users list', async ({ page }) => {
  allow();
  expect(giveAvatar()).toBe('ok');
  expect(state()).toMatch(/^[1-9]\d* allowed$/);
  await login(page, 'admin');

  await bulk(page, 'zmai_remove_avatar');
  await expect(page.locator('.notice-success')).toContainText('Local avatar removed for 1 user.');
  expect(state()).toBe('0 allowed');
  await expect(page).toHaveURL(url => !url.search.includes('zmai_bulk'));

  expect(giveAvatar()).toBe('ok');
  await bulk(page, 'zmai_block_avatar');
  await expect(page.locator('.notice-success')).toContainText('Avatar uploads blocked for 1 user. A local avatar they had was removed.');
  expect(state()).toBe('0 blocked');
  await expect(page.locator(`#user-${id} .zmai-status-blocked`)).toHaveText('Blocked');

  await bulk(page, 'zmai_unblock_avatar');
  await expect(page.locator('.notice-success')).toContainText('Avatar uploads allowed for 1 user.');
  expect(state()).toBe('0 allowed');
  await expect(page.locator(`#user-${id} .zmai-status-blocked`)).toHaveCount(0);

  await bulk(page, 'zmai_remove_avatar');
  await expect(page.locator('.notice-warning')).toContainText('Nothing was changed for 1 user');
  await expect(page.locator('.notice-success')).toHaveCount(0);
});

test('a subscriber is not offered the avatar bulk actions', async ({ page }) => {
  await login(page);
  const response = await page.goto('/wp-admin/users.php');
  expect(response.status()).toBe(403);
  await expect(page.locator('#bulk-action-selector-top')).toHaveCount(0);
});
