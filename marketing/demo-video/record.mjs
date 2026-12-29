import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(fileURLToPath(import.meta.url));
const script = JSON.parse(fs.readFileSync(path.join(root, 'script.json'), 'utf8'));
const args = process.argv.slice(2);
const onlyScene = valueOf('--scene');
const onlyLang = valueOf('--lang');
const password = process.env.DEMO_PASSWORD || 'AuraDemo2026!';
const langs = onlyLang ? [onlyLang] : ['es', 'en'];

function valueOf(flag) {
  const index = args.indexOf(flag);
  return index >= 0 ? args[index + 1] : null;
}

async function login(page, lang) {
  await page.goto(`${script.baseUrl}/lang/${lang}`, { waitUntil: 'networkidle' });
  await page.goto(`${script.baseUrl}/login`, { waitUntil: 'networkidle' });
  await page.fill('#email', script.ownerEmail);
  await page.fill('#password', password);
  await Promise.all([
    page.waitForURL(/\/(dashboard|app\/)/, { timeout: 20000 }),
    page.click('button[type="submit"]'),
  ]);
}

async function dismissChrome(page) {
  const dismiss = page.locator('button[aria-label*="Descartar"], button[aria-label*="Dismiss"], button[aria-label*="Cerrar"], button[aria-label*="Close"]');
  const count = await dismiss.count();
  for (let i = 0; i < count; i += 1) {
    await dismiss.nth(i).click().catch(() => {});
  }
}

async function openFirstPatient(page) {
  await page.goto(`${script.baseUrl}/app/${script.clinicSlug}/patients`, { waitUntil: 'networkidle' });
  await dismissChrome(page);
  const link = page.locator(`a[href*="/app/${script.clinicSlug}/patients/"]:not([href*="/create"]):not([href*="/edit"])`).first();
  await link.click();
  await page.waitForLoadState('networkidle');
}

async function openFirstRecord(page) {
  await openFirstPatient(page);
  const recordsTab = page.locator('button[wire\\:click="setTab(\'historial\')"]');
  await recordsTab.click();
  await page.waitForTimeout(1200);
  const record = page.locator('a[href*="/records/"]:not([href*="/create"]):not([href*="/edit"])').first();
  if (await record.count()) {
    await record.click();
    await page.waitForLoadState('networkidle');
  }
}

async function openTemplates(page) {
  await page.goto(`${script.baseUrl}/app/${script.clinicSlug}/settings/templates`, { waitUntil: 'networkidle' });
  await dismissChrome(page);
  await page.waitForTimeout(2200);
  const specialtyRow = page.locator('li').filter({ hasText: /Pediatría|Pediatrics|Control pediátrico/ }).first();
  const edit = specialtyRow.locator('button[wire\\:click^="edit("]').first();
  if (await edit.count()) {
    await edit.click();
    await page.waitForTimeout(1800);
    const close = page.locator('button[wire\\:click="closeModal"]').first();
    if (await close.count()) {
      await close.click();
      await page.waitForTimeout(700);
    }
  }
}

async function recordScene(browser, lang, scene) {
  const dir = path.join(root, 'output', 'raw', lang);
  fs.mkdirSync(dir, { recursive: true });
  const context = await browser.newContext({
    viewport: script.viewport,
    recordVideo: { dir, size: script.viewport },
    locale: lang === 'es' ? 'es-ES' : 'en-US',
  });
  const page = await context.newPage();
  await page.goto(`${script.baseUrl}/lang/${lang}`, { waitUntil: 'networkidle' });

  if (scene.auth) {
    await login(page, lang);
  }

  if (scene.openFirstRecord) {
    await openFirstRecord(page);
  } else if (scene.openFirstPatient) {
    await openFirstPatient(page);
  } else if (scene.openTemplates) {
    await openTemplates(page);
  } else {
    await page.goto(`${script.baseUrl}${scene.path}`, { waitUntil: 'networkidle' });
  }

  await dismissChrome(page);
  await page.waitForTimeout(scene.holdMs || 4000);
  await page.screenshot({ path: path.join(dir, `${scene.id}.png`), fullPage: false });
  const video = page.video();
  await context.close();
  const recorded = await video.path();
  const target = path.join(dir, `${scene.id}.webm`);
  fs.renameSync(recorded, target);
  console.log(`recorded ${lang}/${scene.id}`);
}

const browser = await chromium.launch({ headless: true });
try {
  for (const lang of langs) {
    for (const scene of script.scenes) {
      if (onlyScene && scene.id !== onlyScene) continue;
      await recordScene(browser, lang, scene);
    }
  }
} finally {
  await browser.close();
}
