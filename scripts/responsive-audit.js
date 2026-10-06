#!/usr/bin/env node
/**
 * Responsive audit harness.
 *
 * Drives real Chrome over the DevTools Protocol (no puppeteer dependency) and
 * reports, per device width:
 *   - horizontal overflow (document scrollWidth vs clientWidth)
 *   - any element wider than the viewport, named by selector
 *   - tap targets below 44x44 that are actually visible
 *   - console errors and failed network requests
 *   - whether a viewport meta tag is present and correct
 *
 * Usage: node scripts/responsive-audit.js [baseUrl]
 */
const { spawn } = require('child_process');
const os = require('os');
const path = require('path');
const fs = require('fs');

const BASE = process.argv[2] || 'http://localhost';
const CHROME =
  process.env.CHROME_PATH ||
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

const DEVICES = [
  { name: 'iPhone SE',        w: 375,  h: 667,  dsf: 2, mobile: true },
  { name: 'iPhone 15 Pro',    w: 393,  h: 852,  dsf: 3, mobile: true },
  { name: 'iPhone 15 Pro Max',w: 430,  h: 932,  dsf: 3, mobile: true },
  { name: 'iPad mini',        w: 744,  h: 1133, dsf: 2, mobile: true },
  { name: 'iPad Pro 11',      w: 834,  h: 1194, dsf: 2, mobile: true },
  { name: 'iPad Pro 12.9',    w: 1024, h: 1366, dsf: 2, mobile: true },
  { name: 'MacBook Air',      w: 1440, h: 900,  dsf: 2, mobile: false },
  { name: 'Windows 1080p',    w: 1920, h: 1080, dsf: 1, mobile: false },
];

const PAGES = [
  '/',
  '/trucks/day-cab-trucks',
  '/listing/260172923',
  '/login',
  '/dealers',
];

const MEASURE = `(() => {
  const vw = document.documentElement.clientWidth;
  const out = { vw, scrollW: document.documentElement.scrollWidth,
                bodyScrollW: document.body.scrollWidth,
                overflow: [], smallTaps: [], viewportMeta: null, checks: {} };

  const meta = document.querySelector('meta[name=viewport]');
  out.viewportMeta = meta ? meta.getAttribute('content') : null;

  // Elements sticking out past the right edge.
  const describe = (el) => {
    let s = el.tagName.toLowerCase();
    if (el.id) s += '#' + el.id;
    if (el.className && typeof el.className === 'string') {
      s += '.' + el.className.trim().split(/\\s+/).slice(0, 3).join('.');
    }
    return s;
  };
  document.querySelectorAll('*').forEach((el) => {
    const r = el.getBoundingClientRect();
    if (r.width === 0 && r.height === 0) return;
    const cs = getComputedStyle(el);
    if (cs.position === 'fixed') return;
    if (r.right > vw + 1 || r.left < -1) {
      // Ignore children of a deliberately scrollable ancestor.
      let p = el.parentElement, scrollable = false;
      while (p) {
        const pcs = getComputedStyle(p);
        if (pcs.overflowX === 'auto' || pcs.overflowX === 'scroll' || pcs.overflowX === 'hidden') { scrollable = true; break; }
        p = p.parentElement;
      }
      if (!scrollable) {
        out.overflow.push({ el: describe(el), left: Math.round(r.left), right: Math.round(r.right), w: Math.round(r.width) });
      }
    }
  });

  // Visible interactive elements smaller than the 44px touch guideline.
  document.querySelectorAll('a, button, select, input[type=submit], [role=button]').forEach((el) => {
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) return;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || cs.opacity === '0') return;
    // Skip inline links inside prose: they are read, not tapped.
    if (el.tagName === 'A' && el.closest('p, .detail-desc, .breadcrumb, .about-section, .info-page')) return;
    if (r.height < 44 || r.width < 44) {
      out.smallTaps.push({ el: describe(el), w: Math.round(r.width), h: Math.round(r.height) });
    }
  });

  // Presence of key mobile affordances.
  const nav = document.querySelector('#mobile-nav-btn');
  out.checks.navButton = nav ? getComputedStyle(nav).display : 'absent';
  out.checks.navDrawer = !!document.querySelector('#mobile-nav');
  out.checks.manifest = !!document.querySelector('link[rel=manifest]');
  out.checks.listingCards = document.querySelectorAll('.listing-card-grid').length;
  out.checks.title = document.title.slice(0, 40);
  return out;
})()`;

function cdpTargets(port) {
  return new Promise((res, rej) => {
    let tries = 0;
    const tick = () => {
      http('http://127.0.0.1:' + port + '/json/list')
        .then(res)
        .catch(() => (++tries > 40 ? rej(new Error('chrome did not start')) : setTimeout(tick, 250)));
    };
    tick();
  });
}

function http(url) {
  return new Promise((res, rej) => {
    require('http').get(url, (r) => {
      let b = '';
      r.on('data', (c) => (b += c));
      r.on('end', () => { try { res(JSON.parse(b)); } catch (e) { rej(e); } });
    }).on('error', rej);
  });
}

(async () => {
  const userDir = fs.mkdtempSync(path.join(os.tmpdir(), 'tp-audit-'));
  const port = 9222 + Math.floor(Math.random() * 400);
  const chrome = spawn(CHROME, [
    '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${userDir}`,
    '--no-first-run', '--no-default-browser-check', '--disable-gpu',
    '--hide-scrollbars', '--disable-extensions', 'about:blank',
  ], { stdio: 'ignore' });

  const cleanup = () => { try { chrome.kill('SIGKILL'); } catch {} fs.rmSync(userDir, { recursive: true, force: true }); };
  process.on('exit', cleanup);

  let failures = 0;
  try {
    const targets = await cdpTargets(port);
    const target = targets.find((t) => t.type === 'page');
    const WebSocket = globalThis.WebSocket;
    const ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((r) => (ws.onopen = r));

    let id = 0;
    const pending = new Map();
    const events = [];
    ws.onmessage = (m) => {
      const msg = JSON.parse(m.data);
      if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
      else if (msg.method) events.push(msg);
    };
    const send = (method, params = {}) =>
      new Promise((res) => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })); });

    await send('Page.enable');
    await send('Runtime.enable');
    await send('Log.enable');
    await send('Network.enable');

    for (const dev of DEVICES) {
      console.log('\n' + '='.repeat(74));
      console.log(`${dev.name}  ${dev.w}x${dev.h} @${dev.dsf}x  ${dev.mobile ? 'touch' : 'pointer'}`);
      console.log('='.repeat(74));

      await send('Emulation.setDeviceMetricsOverride', {
        width: dev.w, height: dev.h, deviceScaleFactor: dev.dsf, mobile: dev.mobile,
        screenWidth: dev.w, screenHeight: dev.h,
      });
      await send('Emulation.setTouchEmulationEnabled', { enabled: dev.mobile, maxTouchPoints: dev.mobile ? 5 : 0 });

      for (const page of PAGES) {
        events.length = 0;
        await send('Page.navigate', { url: BASE + page });
        await new Promise((r) => setTimeout(r, 1400));
        // Let the SPA route and render.
        await send('Runtime.evaluate', { expression: 'new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))', awaitPromise: true });
        await new Promise((r) => setTimeout(r, 500));

        const m = await send('Runtime.evaluate', { expression: MEASURE, returnByValue: true });
        const res = m.result?.result?.value;
        if (!res) { console.log(`  ${page}  !! no measurement`); failures++; continue; }

        const errs = events.filter((e) =>
          (e.method === 'Runtime.consoleAPICalled' && e.params.type === 'error') ||
          e.method === 'Runtime.exceptionThrown' ||
          (e.method === 'Log.entryAdded' && e.params.entry.level === 'error'));
        const badReq = events.filter((e) =>
          e.method === 'Network.loadingFailed' && !/favicon|sw\.js|manifest/.test(e.params.errorText || ''));

        const over = res.scrollW > res.vw + 1 || res.bodyScrollW > res.vw + 1;
        const flags = [];
        if (over) flags.push('H-OVERFLOW');
        if (errs.length) flags.push('CONSOLE-ERR');
        if (badReq.length) flags.push('NET-FAIL');
        if (flags.length) failures++;

        console.log(`  ${page.padEnd(26)} vw=${res.vw} scrollW=${res.scrollW} cards=${res.checks.listingCards} navBtn=${res.checks.navButton} ${flags.length ? '<<< ' + flags.join(',') : 'ok'}`);

        if (over) {
          const culprits = res.overflow.slice(0, 5).map((o) => `${o.el} [${o.left}..${o.right}]`).join(' | ');
          console.log(`      overflow: scrollW=${res.scrollW} bodyScrollW=${res.bodyScrollW} culprits: ${culprits || '(none isolated — body scrollWidth)'}`);
        }
        if (res.smallTaps.length) {
          const t = res.smallTaps.slice(0, 4).map((s) => `${s.el} ${s.w}x${s.h}`).join(' | ');
          console.log(`      small taps: ${t}${res.smallTaps.length > 4 ? ` (+${res.smallTaps.length - 4})` : ''}`);
        }
        for (const e of errs.slice(0, 3)) {
          const txt = e.params?.entry?.text || e.params?.exceptionDetails?.exception?.description || JSON.stringify(e.params).slice(0, 160);
          console.log(`      console: ${String(txt).slice(0, 180)}`);
        }
        for (const e of badReq.slice(0, 3)) console.log(`      net: ${e.params.errorText}`);
      }
    }

    const mv = await send('Runtime.evaluate', { expression: 'document.querySelector(\'meta[name=viewport]\')?.content', returnByValue: true });
    console.log('\nviewport meta: ' + (mv.result?.result?.value || 'MISSING'));
    console.log(failures ? `\n${failures} page/device combinations flagged.` : '\nAll page/device combinations clean.');
  } catch (e) {
    console.error('audit failed:', e.message);
    failures++;
  } finally {
    cleanup();
  }
  process.exit(failures ? 1 : 0);
})();