/**
 * Grapheus's own browser for a practice portal (Availity, Optum, any medical-business site).
 * The password and the MFA code are used once and never logged or returned.
 * Chromium is installed on the host with: npx playwright install --with-deps chromium
 */

import { randomBytes } from 'node:crypto';

const sessions = new Map();
const BLOCK = /facebook|instagram|tiktok|tinder|bumble|snapchat|reddit\.com|dating|onlyfans/i;

export function portalAllowed(url) {
  let u;
  try {
    u = new URL(String(url || ''));
  } catch {
    return 'That address is not a usable URL.';
  }
  if (u.protocol !== 'https:') return 'The address has to be https.';
  if (BLOCK.test(u.hostname + u.pathname)) return 'That site is not practice business.';
  return '';
}

function prune() {
  const now = Date.now();
  for (const [id, s] of sessions) {
    if (now - s.at > 10 * 60 * 1000) {
      sessions.delete(id);
      s.browser.close().catch(() => {});
    }
  }
}

async function pageText(page) {
  try {
    const t = await page.locator('body').innerText({ timeout: 5000 });
    return String(t || '').replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim().slice(0, 6000);
  } catch {
    return '';
  }
}

async function shotOf(page) {
  try {
    const buf = await page.screenshot({ type: 'jpeg', quality: 35 });
    if (buf.length > 180000) return '';
    return buf.toString('base64');
  } catch {
    return '';
  }
}

async function fillLogin(page, username, secret) {
  const pass = page.locator('input[type="password"]').first();
  if (!(await pass.count())) return false;
  if (username) {
    const user = page.locator('input[type="email"], input[name*="user" i], input[name*="login" i], input[id*="user" i], input[type="text"]').first();
    if (await user.count()) await user.fill(username);
  }
  await pass.fill(secret);
  const btn = page.locator('button[type="submit"], input[type="submit"], button:has-text("Sign In"), button:has-text("Log In"), button:has-text("Continue")').first();
  if (await btn.count()) await btn.click({ timeout: 8000 });
  else await pass.press('Enter');
  return true;
}

async function mfaLocator(page) {
  const loc = page.locator('input[autocomplete="one-time-code"], input[name*="otp" i], input[name*="code" i], input[id*="otp" i], input[id*="mfa" i], input[id*="token" i]').first();
  if (await loc.count()) return loc;
  const text = (await pageText(page)).toLowerCase();
  if (/verification code|authenticator|one-time|two-step|2-step|enter the code|security code/.test(text)) {
    const any = page.locator('input[type="tel"], input[type="number"], input[type="text"]').first();
    if (await any.count()) return any;
  }
  return null;
}

async function launch() {
  let chromium;
  try {
    ({ chromium } = await import('playwright'));
  } catch {
    return null;
  }
  try {
    return await chromium.launch({ headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
  } catch {
    return null;
  }
}

export async function openPortal(body) {
  prune();
  const why = portalAllowed(body && body.url);
  if (why) return { status: 400, body: { ok: false, error: why } };
  const secret = String((body && body.secret) || '');
  if (!secret) return { status: 400, body: { ok: false, error: 'No password was sent.' } };
  if (sessions.size >= 3) return { status: 429, body: { ok: false, error: 'A sign-in is already open. Finish that one first.' } };
  const browser = await launch();
  if (!browser) return { status: 503, body: { ok: false, error: 'The practice browser is not installed on the Grapheus server.' } };
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await context.newPage();
  try {
    await page.goto(String(body.url), { waitUntil: 'domcontentloaded', timeout: 45000 });
    const signed = await fillLogin(page, String(body.username || ''), secret);
    if (signed) await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
    const mfa = await mfaLocator(page);
    const text = await pageText(page);
    const shot = await shotOf(page);
    const site = String(body.name || '').slice(0, 80);
    if (mfa) {
      const session = randomBytes(18).toString('hex');
      sessions.set(session, { browser, page, at: Date.now() });
      return { status: 200, body: { ok: true, mfa: true, session, site, text: text.slice(0, 400), shot } };
    }
    await browser.close();
    return { status: 200, body: { ok: true, mfa: false, landed: true, site, text, shot } };
  } catch {
    await browser.close().catch(() => {});
    return { status: 502, body: { ok: false, error: 'The page did not open.' } };
  }
}

export async function submitCode(body) {
  prune();
  const session = String((body && body.session) || '');
  const s = sessions.get(session);
  if (!s) return { status: 404, body: { ok: false, error: 'That sign-in expired. Ask again.' } };
  const page = s.page;
  try {
    if (!body.approved) {
      const code = String(body.code || '').replace(/\D/g, '');
      if (code.length < 4 || code.length > 8) return { status: 400, body: { ok: false, error: 'Enter the code from your phone.' } };
      const mfa = await mfaLocator(page);
      if (!mfa) return { status: 409, body: { ok: false, error: 'The page is not asking for a code anymore.' } };
      await mfa.fill(code);
      const btn = page.locator('button[type="submit"], input[type="submit"], button:has-text("Verify"), button:has-text("Continue"), button:has-text("Submit")').first();
      if (await btn.count()) await btn.click({ timeout: 8000 });
      else await mfa.press('Enter');
    }
    await page.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {});
    const text = await pageText(page);
    const shot = await shotOf(page);
    sessions.delete(session);
    await s.browser.close().catch(() => {});
    return { status: 200, body: { ok: true, landed: true, text, shot } };
  } catch {
    return { status: 502, body: { ok: false, error: 'The code was not accepted.' } };
  }
}
