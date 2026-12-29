const { test } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const zlib = require('node:zlib');
const { wpEval, resetUploadRates, expect, fixture, avatarPage, login } = require('./helpers');

// A real PNG of the given size: horizontal colour bands, built without an image library.
function png(width, height) {
  const crcTable = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
  const crc = buffer => { let c = 0xffffffff; for (const byte of buffer) c = crcTable[(c ^ byte) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => {
    const body = Buffer.concat([Buffer.from(type), data]);
    const out = Buffer.alloc(body.length + 8);
    out.writeUInt32BE(data.length, 0); body.copy(out, 4); out.writeUInt32BE(crc(body), body.length + 4);
    return out;
  };
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0); header.writeUInt32BE(height, 4); header[8] = 8; header[9] = 2;
  const row = 1 + width * 3;
  const raw = Buffer.alloc(row * height);
  for (let y = 0; y < height; y++) raw.fill([40, 90, 160][Math.floor(y * 3 / height)] + (y % 7), y * row + 1, (y + 1) * row);
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', header), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const stored = () => wpEval(`$s=new AuthorOrUserImage\\Image_Store();$id=$s->get_user_attachment_id(${fixture.subscriberId});$m=wp_get_attachment_metadata($id,true);echo $id?($m['width'].'x'.$m['height'].' '.get_post_status($id)):'none';`);
const wide = png(5000, 3000);

test.beforeEach(() => resetUploadRates());

test('a photo wider than 4096 pixels is shrunk in the browser and then uploaded', async ({ page }) => {
  await login(page);
  await page.goto(avatarPage);
  const input = page.locator('#user_avatar');
  await input.setInputFiles({ name: 'wide photo.png', mimeType: 'image/png', buffer: wide });
  await expect(page.locator('.zmai-crop-resized')).toHaveText('This photo is larger than the site accepts. A smaller copy (2048 × 1229 pixels) will be uploaded instead.');
  const chosen = await input.evaluate(el => ({ name: el.files[0].name, type: el.files[0].type, size: el.files[0].size, count: el.files.length }));
  expect(chosen).toMatchObject({ name: 'wide photo.png', type: 'image/png', count: 1 });
  expect(chosen.size).not.toBe(wide.length);
  await input.locator('..').getByRole('button', { name: 'Upload image', exact: true }).click();
  await expect(page.locator('.notice-success')).toContainText('The image was uploaded.');
  expect(stored()).toBe('2048x1229 private');
});

test('a click on Upload right after choosing an oversized photo still uploads the smaller copy', async ({ page }) => {
  await login(page);
  await page.goto(avatarPage);
  const input = page.locator('#user_avatar');
  // Slow the encoder down so the click is certain to come while the copy is still being made.
  await page.evaluate(() => {
    const real = HTMLCanvasElement.prototype.toBlob;
    HTMLCanvasElement.prototype.toBlob = function (callback, ...rest) {
      const canvas = this;
      setTimeout(() => real.call(canvas, callback, ...rest), 1500);
    };
  });
  await input.setInputFiles({ name: 'quick.png', mimeType: 'image/png', buffer: wide });
  await input.locator('..').getByRole('button', { name: 'Upload image', exact: true }).click();
  await expect(page.locator('.notice-success')).toContainText('The image was uploaded.');
  expect(stored()).toBe('2048x1229 private');
});

test('a photo over the byte limit is re-encoded in the browser and then uploaded', async ({ page }) => {
  await login(page);
  await page.goto(avatarPage);
  const small = fs.readFileSync(path.join(__dirname, 'fixtures', 'maya.png'));
  const heavy = Buffer.concat([small, Buffer.alloc(8 * 1024 * 1024 + 1 - small.length)]);
  const input = page.locator('#user_avatar');
  await input.setInputFiles({ name: 'heavy.png', mimeType: 'image/png', buffer: heavy });
  await expect(page.locator('.zmai-crop-resized')).toContainText(/A smaller copy \(\d+ × \d+ pixels\)/);
  expect(await input.evaluate(el => el.files[0].size)).toBeLessThan(8 * 1024 * 1024);
  await input.locator('..').getByRole('button', { name: 'Upload image', exact: true }).click();
  await expect(page.locator('.notice-success')).toContainText('The image was uploaded.');
});

test('a photo within the limits is sent unchanged', async ({ page }) => {
  await login(page);
  await page.goto(avatarPage);
  const small = fs.readFileSync(path.join(__dirname, 'fixtures', 'maya.png'));
  const input = page.locator('#user_avatar');
  await input.setInputFiles({ name: 'maya.png', mimeType: 'image/png', buffer: small });
  await expect(page.locator('.zmai-crop-stage')).toBeVisible();
  await page.waitForTimeout(500);
  await expect(page.locator('.zmai-crop-resized')).toHaveCount(0);
  expect(await input.evaluate(el => el.files[0].size)).toBe(small.length);
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });
  test('the server still refuses a photo wider than 4096 pixels and keeps the avatar', async ({ page }) => {
    // The shared login helper waits for a focus script, which does not run here.
    await page.goto('/wp-login.php');
    await page.locator('#user_login').fill('mayachen');
    await page.locator('#user_pass').fill(process.env.E2E_PASSWORD || 'Local-avatar-demo-2026!');
    await page.locator('#wp-submit').click();
    await expect(page.locator('#wpadminbar')).toBeVisible();
    const before = stored();
    await page.goto(avatarPage);
    await page.locator('#user_avatar').setInputFiles({ name: 'wide.png', mimeType: 'image/png', buffer: wide });
    await page.getByRole('button', { name: 'Upload image', exact: true }).first().click();
    await expect(page.locator('.notice-error')).toContainText('4096');
    expect(stored()).toBe(before);
  });
});
