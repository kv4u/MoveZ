// Makes the website's smaller .webp copies of docs/screenshots/*.png. Run after retaking screenshots.
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join, resolve } from 'node:path';

const require = createRequire(resolve('web/package.json'));
const { chromium } = require('playwright-core');

const dir = 'docs/screenshots';
// PLAYWRIGHT_CHANNEL=msedge uses an installed browser instead of Playwright's own
const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL });
const page = await browser.newPage();

for (const file of readdirSync(dir).filter((f) => f.endsWith('.png'))) {
  const png = readFileSync(join(dir, file)).toString('base64');
  const webp = await page.evaluate(async (data) => {
    const img = new Image();
    img.src = `data:image/png;base64,${data}`;
    await img.decode();
    const canvas = Object.assign(document.createElement('canvas'), { width: img.width, height: img.height });
    canvas.getContext('2d').drawImage(img, 0, 0);
    return canvas.toDataURL('image/webp', 0.9).split(',')[1];
  }, png);
  writeFileSync(join(dir, file.replace('.png', '.webp')), Buffer.from(webp, 'base64'));
  console.log(file.replace('.png', '.webp'));
}

await browser.close();
