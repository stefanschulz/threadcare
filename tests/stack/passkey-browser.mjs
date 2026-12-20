// Stage 5 (docs/PHASE5.md 4): passkeys in a real headless Chrome or Edge with a virtual authenticator, through the web
// interface of a new instance (tests/stack/passkeys.sh makes one). Adapted from ThreadSafe.
//
//   node tests/stack/passkey-browser.mjs --url=http://localhost:8788 --password=... [--browser=PATH]
//
// Exits 0 only if every check passed. The instance keeps the second factor that was set up here.
import { spawn } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.replace(/^--/, '').split(/=(.*)/s)));
const url = new URL(args.url);
const base = url.origin;
const password = args.password;
const browser = [args.browser, 'C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
  '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'].find((p) => p && existsSync(p));
if (!browser) { console.log('no Chrome or Edge found (--browser=PATH)'); process.exit(2); }

const profile = mkdtempSync(join(tmpdir(), 'tc-passkeys-'));
const debug = 9300 + Math.floor(Math.random() * 500);
const chrome = spawn(browser, ['--headless=new', `--remote-debugging-port=${debug}`, `--user-data-dir=${profile}`, '--no-first-run', 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const stop = async () => {
  chrome.kill();
  await sleep(1000);
  try { rmSync(profile, { recursive: true, force: true }); } catch { /* the browser still holds it */ }
};

let failed = 0;
const check = (name, ok, detail = '') => {
  console.log(`${ok ? 'ok   ' : 'FAIL '} ${name}${ok || !detail ? '' : ': ' + detail}`);
  if (!ok) failed++;
};

try {
  let page;
  for (let i = 0; i < 60 && !page; i++) {
    await sleep(200);
    try { page = (await (await fetch(`http://127.0.0.1:${debug}/json/list`)).json()).find((t) => t.type === 'page'); } catch { /* not there yet */ }
  }
  const socket = new WebSocket(page.webSocketDebuggerUrl);
  await new Promise((r, j) => { socket.onopen = r; socket.onerror = j; });
  let id = 0;
  const waiting = new Map();
  socket.onmessage = (e) => { const m = JSON.parse(e.data); waiting.get(m.id)?.(m); waiting.delete(m.id); };
  const cdp = (method, params = {}) => new Promise((resolve, reject) => {
    waiting.set(++id, (m) => (m.error ? reject(new Error(`${method}: ${m.error.message}`)) : resolve(m.result)));
    socket.send(JSON.stringify({ id, method, params }));
  });
  const run = async (expression) => {
    const r = await cdp('Runtime.evaluate', { expression, awaitPromise: true, userGesture: true, returnByValue: true });
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description ?? r.exceptionDetails.text);
    return r.result.value;
  };
  const waitFor = async (expression, what, ms = 15000) => {
    for (const end = Date.now() + ms; Date.now() < end; await sleep(150)) {
      try { if (await run(expression)) return; } catch { /* the page is changing */ }
    }
    throw new Error(`timed out waiting for ${what}`);
  };
  const go = async (path, origin = base) => {
    await run('window.__old = true');
    await cdp('Page.navigate', { url: origin + path });
    await waitFor(`!window.__old && document.readyState === 'complete'`, path);
  };
  const text = () => run('document.body.innerText');
  const says = (what) => waitFor(`document.body.innerText.includes(${JSON.stringify(what)}) && document.readyState === 'complete'`, what);
  const set = (selector, value) => run(`document.querySelector(${JSON.stringify(selector)}).value = ${JSON.stringify(value)}`);
  const click = (selector) => run(`document.querySelector(${JSON.stringify(selector)}).click()`);
  const totp = (secret, at = Date.now()) => {
    let bits = '';
    for (const c of secret) bits += 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0');
    const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(at / 30000)));
    const h = createHmac('sha1', key).update(counter).digest();
    return String((h.readUInt32BE(h[19] & 15) & 0x7fffffff) % 1000000).padStart(6, '0');
  };
  const security = '/?page=system&part=security';
  const button = `!!document.getElementById('passkey-login') && getComputedStyle(document.getElementById('passkey-login')).display !== 'none'`;
  const rows = () => run(`[...document.querySelectorAll('.tile.connection > header h2')].map((h) => h.textContent.trim())`);
  const logout = async () => {
    await run(`document.querySelector('form[action="?page=logout"]').submit()`);
    await waitFor(`!!document.querySelector('input[name=password]') && document.readyState === 'complete'`, 'the login page');
  };
  const dashboard = () => waitFor(`!!document.querySelector('form[action="?page=logout"]') && document.body.innerText.includes('Add a site')`, 'the dashboard');
  const add = async (name, pass = password) => {
    await go(security);
    await click('[popovertarget=edit-add]');
    await set('#passkey-add input[name=name]', name);
    await set('#passkey-add input[name=password]', pass);
    await click('#passkey-add button[type=submit]');
  };
  const message = (pattern) => waitFor(`${pattern}.test(document.getElementById('passkey-message')?.textContent ?? '')`, `the message ${pattern}`);
  const remove = async (name) => {
    await go(security);
    await run(`(() => { const tile = [...document.querySelectorAll('.tile.connection')].find((t) => t.querySelector('h2').textContent.trim() === ${JSON.stringify(name)});
      const form = [...tile.querySelectorAll('form')].find((f) => f.elements.step.value === 'remove');
      form.elements.password.value = ${JSON.stringify(password)}; form.querySelector('button.danger').click(); })()`);
    await says('The passkey is removed.');
  };

  await cdp('Page.enable');
  await cdp('WebAuthn.enable');
  const options = { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true };
  let { authenticatorId } = await cdp('WebAuthn.addVirtualAuthenticator', { options });
  const held = async () => (await cdp('WebAuthn.getCredentials', { authenticatorId })).credentials;

  // a new instance: the password, then the second factor
  await go('/?page=login');
  check('no button without a passkey', !(await run(button)));
  await set('input[name=password]', password);
  await click('form.card button');
  await says('Code from the app');
  const secret = (await run(`document.querySelector('code').textContent`)).replace(/ /g, '');
  await set('input[name=code]', totp(secret));
  await click('form.card button');
  await says('I have saved them');

  // 1. a passkey, through the page
  await add('Key one', 'wrong wrong wrong');
  await message('/Wrong password/');
  await set('#passkey-add input[name=password]', password);
  await click('#passkey-add button[type=submit]');
  await says('The passkey is added.');
  check('a wrong password is refused, the right one adds the passkey', (await rows()).join() === 'Key one' && (await held()).length === 1 && (await held())[0].rpId === url.hostname);
  await add('again');
  await message('/already/');
  check('the same device is not registered twice', true);

  // 2. the login with it: no password, no code
  await go('/');
  await logout();
  check('the login page offers the button', await run(button));
  await click('#passkey-login button');
  await dashboard();
  await go(security);
  check('the passkey logs in and the list shows that it was used', /last used/.test(await text()));

  // 3. a second key on another device, then it is removed: its device is refused
  await cdp('WebAuthn.removeVirtualAuthenticator', { authenticatorId });
  ({ authenticatorId } = await cdp('WebAuthn.addVirtualAuthenticator', { options }));
  await add('Key two');
  await says('The passkey is added.');
  check('a second key from another device is listed beside the first', (await rows()).join() === 'Key one,Key two');
  await remove('Key two');
  check('the removed key is gone from the list', (await rows()).join() === 'Key one');
  await logout();
  await click('#passkey-login button');
  await says('The passkey was not accepted.');
  check('a device that holds a removed key is refused', true);

  // 4. a page that cannot bind passkeys: an IP address
  if (url.hostname === 'localhost') {
    await go('/?page=login', `http://127.0.0.1:${url.port}`);
    check('at an IP address there is no button', !(await run(button)));
  }

  // 5. the password with the code still asks for the code, and the last passkey goes away
  await go('/?page=login');
  await set('input[name=password]', password);
  await click('form.card button');
  await says('Code of your authenticator app');
  check('the password alone leads to the code, not to a passkey', !(await run(button)));
  await set('input[name=code]', totp(secret, Date.now() + 30000));
  await click('form.card button');
  await dashboard();
  await remove('Key one');
  await logout();
  check('without a passkey the button is gone again', !(await run(button)));
} catch (e) {
  console.log(`FAIL  ${e.message}`);
  failed++;
} finally {
  await stop();
}
console.log(failed === 0 ? 'all checks passed' : `${failed} check(s) failed`);
process.exit(failed === 0 ? 0 : 1);
