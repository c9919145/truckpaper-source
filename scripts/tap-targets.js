#!/usr/bin/env node
/**
 * Aggregates small-tap-targets by selector so CSS fixes can be made in bulk
 * instead of element by element. Reuses the same CDP approach as
 * responsive-audit.js.
 *
 * Usage: node scripts/tap-targets.js [baseUrl] [width] [height]
 */
const { spawn } = require('child_process');
const os = require('os');
const path = require('path');
const fs = require('fs');

const BASE = process.argv[2] || 'http://localhost';
const W = +(process.argv[3] || 390);
const H = +(process.argv[4] || 844);
const CHROME = process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

const PROBE = `(() => {
  const vw = document.documentElement.clientWidth;
  const groups = {};
  document.querySelectorAll('a, button, select, input[type=submit], [role=button]').forEach((el) => {
    const r = el.getBoundingClientRect();
    if (!r.width || !r.height) return;
    const cs = getComputedStyle(el);
    if (cs.visibility === 'hidden' || cs.display === 'none' || cs.opacity === '0') return;
    if (el.tagName === 'A' && el.closest('p, .detail-desc, .breadcrumb, .about-section, .info-page')) return;
    if (r.height >= 44 && r.width >= 44) return;
    // Walk up to the nearest meaningful ancestor class for grouping.
    let host = el, label = null;
    while (host && host !== document.body) {
      if (host.classList && host.classList.length) {
        label = host.tagName.toLowerCase() + '.' + [...host.classList].join('.');
        break;
      }
      host = host.parentElement;
    }
    label = label || el.tagName.toLowerCase();
    groups[label] = groups[label] || { count: 0, minH: 999, minW: 999, sample: '' };
    const g = groups[label];
    g.count++;
    g.minH = Math.min(g.minH, Math.round(r.height));
    g.minW = Math.min(g.minW, Math.round(r.width));
    if (!g.sample) g.sample = (el.textContent || '').trim().slice(0, 28);
  });
  return Object.entries(groups)
    .map(([k, v]) => ({ sel: k, ...v }))
    .sort((a, b) => b.count - a.count);
})()`;

function http(url) {
  return new Promise((res, rej) => {
    require('http').get(url, (r) => { let b = ''; r.on('data', c => b += c); r.on('end', () => { try { res(JSON.parse(b)); } catch (e) { rej(e); } }); }).on('error', rej);
  });
}

(async () => {
  const userDir = fs.mkdtempSync(path.join(os.tmpdir(), 'tp-tap-'));
  const port = 9700 + Math.floor(Math.random() * 200);
  const chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${userDir}`,
    '--no-first-run', '--disable-gpu', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
  const cleanup = () => { try { chrome.kill('SIGKILL'); } catch {} fs.rmSync(userDir, { recursive: true, force: true }); };
  process.on('exit', cleanup);

  let targets;
  for (let i = 0; i < 40; i++) {
    try { targets = await http(`http://127.0.0.1:${port}/json/list`); break; } catch { await new Promise(r => setTimeout(r, 250)); }
  }
  const t = targets.find(x => x.type === 'page');
  const ws = new WebSocket(t.webSocketDebuggerUrl);
  await new Promise(r => (ws.onopen = r));
  let id = 0; const pending = new Map();
  ws.onmessage = m => { const msg = JSON.parse(m.data); if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); } };
  const send = (method, params = {}) => new Promise(res => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })); });

  await send('Page.enable');
  await send('Emulation.setDeviceMetricsOverride', { width: W, height: H, deviceScaleFactor: 3, mobile: true });
  await send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });

  console.log(`Sub-44px tap targets @ ${W}x${H} (touch)\n`);
  const totals = {};
  for (const page of ['/', '/listing/260172923', '/login', '/dealers']) {
    await send('Page.navigate', { url: BASE + page });
    await new Promise(r => setTimeout(r, 1600));
    const m = await send('Runtime.evaluate', { expression: PROBE, returnByValue: true });
    const rows = m.result?.result?.value || [];
    console.log(`--- ${page} ---`);
    for (const r of rows) {
      console.log(`  ${String(r.count).padStart(4)}x  min ${String(r.minW).padStart(4)}x${String(r.minH).padStart(3)}  ${r.sel}`);
      totals[r.sel] = (totals[r.sel] || 0) + r.count;
    }
  }
  console.log('\n=== worst offenders across pages ===');
  Object.entries(totals).sort((a, b) => b[1] - a[1]).slice(0, 20)
    .forEach(([s, n]) => console.log(`  ${String(n).padStart(5)}  ${s}`));
  cleanup();
  process.exit(0);
})();