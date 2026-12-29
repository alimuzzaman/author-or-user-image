const { test } = require('@playwright/test');
const path = require('node:path');
const { wpEval, expect, fixture, login, managePage } = require('./helpers');

const id = fixture.subscriberId;
const store = '$s=new AuthorOrUserImage\\Image_Store();';
const giveAvatar = () => wpEval(`${store}$s->set_blocked(${id},false);$r=$s->save_local_file('${path.join(__dirname, 'fixtures', 'maya.png')}',${id});echo is_int($r)?'ok':$r->get_error_code();`);


test('an administrator searches the user images table', async ({ page }) => {
  expect(giveAvatar()).toBe('ok');
  await login(page, 'admin');
  await page.goto(managePage);
  const row = page.locator(`#user-${id}`);
  await expect(row).toHaveCount(1);

  await page.locator('#zmai-user-search-input').fill('mayachen');
  await page.locator('#zmai-user-search-submit').click();
  await expect(page).toHaveURL(/page=author-or-user-image-manage.*s=mayachen/);
  await expect(row).toHaveCount(1);
  await expect(page.locator('.zmai-search-summary')).toContainText('Search results for: mayachen');
  await expect(page.locator('#zmai-user-search-input')).toHaveValue('mayachen');

  await page.locator('#zmai-user-search-input').fill('nobody-has-this-name');
  await page.locator('#zmai-user-search-input').press('Enter');
  await expect(page.locator('.wp-list-table tbody')).toContainText('No users match your search.');
  await expect(row).toHaveCount(0);

  await page.locator('.zmai-search-summary a').click();
  await expect(page).toHaveURL(url => !url.searchParams.has('s'));
  await expect(row).toHaveCount(1);
});
