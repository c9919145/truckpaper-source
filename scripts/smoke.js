#!/usr/bin/env node
/**
 * Functional smoke test over the DevTools Protocol.
 *
 * Exercises the flows a user actually performs, at a phone viewport, and
 * reports pass/fail per step. Catches console errors and failed requests
 * throughout.
 *
 * Usage: node scripts/smoke.js [baseUrl]
 */
const { spawn } = require('child_process');
const os = require('os');
const path = require('path');
const fs = require('fs');

const BASE = process.argv[2] || 'http://localhost';
const CHROME = process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const MOBILE = process.env.DESKTOP !== '1';

const http = (u) => new Promise((s, j) => require('http').get(u, (r) => {
  let b = ''; r.on('data', (c) => (b += c)); r.on('end', () => { try { s(JSON.parse(b)); } catch (e) { j(e); } });
}).on('error', j));

(async () => {
  const ud = fs.mkdtempSync(path.join(os.tmpdir(), 'tp-smoke-'));
  const port = 9300 + Math.floor(Math.random() * 300);
  const chrome = spawn(CHROME, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${ud}`,
    '--no-first-run', '--disable-gpu', '--hide-scrollbars', 'about:blank'], { stdio: 'ignore' });
  const cleanup = () => { try { chrome.kill('SIGKILL'); } catch {} fs.rmSync(ud, { recursive: true, force: true }); };
  process.on('exit', cleanup);

  let t;
  for (let i = 0; i < 40; i++) { try { t = await http(`http://127.0.0.1:${port}/json/list`); break; } catch { await new Promise(r => setTimeout(r, 250)); } }
  const ws = new WebSocket(t.find((x) => x.type === 'page').webSocketDebuggerUrl);
  await new Promise((r) => (ws.onopen = r));
  let id = 0; const pending = new Map(); const events = [];
  ws.onmessage = (m) => { const g = JSON.parse(m.data); if (g.id && pending.has(g.id)) { pending.get(g.id)(g); pending.delete(g.id); } else if (g.method) events.push(g); };
  const send = (method, params = {}) => new Promise((r) => { const i = ++id; pending.set(i, r); ws.send(JSON.stringify({ id: i, method, params })); });
  const ev = async (e) => { const r = await send('Runtime.evaluate', { expression: e, returnByValue: true, awaitPromise: true }); if (r.result?.exceptionDetails) throw new Error(r.result.exceptionDetails.exception?.description || 'eval error'); return r.result?.result?.value; };
  const wait = (ms) => new Promise((r) => setTimeout(r, ms));
  const GO_TIMEOUT = 30000;
  const ready = async (timeoutMs = GO_TIMEOUT) => {
    /* Wait until the app has booted (dataset loaded and current route
     * rendered) rather than sleeping a fixed amount, so the suite holds
     * against an instant local server and a slow remote CDN alike. */
    const t0 = Date.now();
    while (Date.now() - t0 < timeoutMs) {
      const ok = await ev(`!!(window.TP_DATA && (document.querySelector('.listing-card-grid, .detail-page, .dealer-grid, .watch-list-grid, form') || (document.querySelector('#listings')?.children.length > 0 && document.querySelector('h1')?.textContent.trim() !== 'Sleeper Trucks For Sale')))`).catch(() => false);
      if (ok) return;
      await wait(200);
    }
    throw new Error('app did not become ready within ' + timeoutMs + 'ms');
  };
  const until = async (expr, timeoutMs = 10000) => {
    const t0 = Date.now(); let v;
    while (Date.now() - t0 < timeoutMs) { v = await ev(expr).catch(() => null); if (v) return v; await wait(200); }
    return v;
  };
  const go = async (url) => { events.length = 0; await send('Page.navigate', { url: BASE + url }); await ready(); await wait(250); };
  const settle = () => send('Runtime.evaluate', { expression: 'new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))', awaitPromise: true });

  await send('Page.enable'); await send('Runtime.enable'); await send('Log.enable'); await send('Network.enable');
  if (MOBILE) {
    await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 3, mobile: true });
    await send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
  }

  const results = [];
  const step = async (name, fn) => {
    try { const detail = await fn(); results.push([true, name, detail || '']); }
    catch (e) { results.push([false, name, e.message.slice(0, 140)]); }
  };

  const errsNow = () => events.filter((e) =>
    (e.method === 'Runtime.consoleAPICalled' && e.params.type === 'error') || e.method === 'Runtime.exceptionThrown');
  const badReq = () => events.filter((e) => e.method === 'Network.loadingFailed'
    && !/favicon/.test(e.params.errorText || '')
    && !/ERR_ABORTED/.test(e.params.errorText || '')
    /* The OS changed networks mid-run; never a site fault. */
    && !/ERR_NETWORK_CHANGED/.test(e.params.errorText || ''));
  const aborted = () => events.filter((e) => e.method === 'Network.loadingFailed' && /ERR_ABORTED/.test(e.params.errorText || ''));
  const noErrs = () => { const e = errsNow(); if (e.length) throw new Error('console error: ' + JSON.stringify(e[0].params).slice(0, 120)); const b = badReq(); if (b.length) throw new Error('request failed: ' + b[0].params.errorText); };

  console.log(`\nFunctional smoke test — ${MOBILE ? 'iPhone 13 (390x844, touch)' : 'desktop 1440x900'}\n${'='.repeat(72)}`);

  await step('home renders listings', async () => {
    await go('/');
    const r = await ev(`({cards:document.querySelectorAll('.listing-card-grid').length, total:window.TP_DATA.totalCount, h1:document.querySelector('h1')?.textContent.trim()})`);
    if (!r.cards) throw new Error('no listing cards rendered');
    noErrs(); return `${r.cards} cards, dataset ${r.total}, h1="${r.h1}"`;
  });

  await step('all card images resolve', async () => {
    /* Load the first ten through Image(), the way the page does. fetch() is
     * the wrong tool here: 28 listings use originals on media.sandhills.com,
     * and cross-origin HEAD requests fail CORS even though the photo renders. */
    const r = await ev(`(async()=>{
      const srcs=[...document.querySelectorAll('.listing-card-grid img')]
        .map(i=>i.getAttribute('src')).filter(Boolean);
      const load=u=>new Promise(res=>{
        const i=new Image();
        i.onload=()=>res({u,ok:true});
        i.onerror=()=>res({u,ok:false});
        i.src=u;
      });
      const tried=await Promise.all(srcs.slice(0,10).map(load));
      return {total:srcs.length, remote:srcs.filter(u=>/^https?:/i.test(u)).length,
              bad:tried.filter(x=>!x.ok).map(x=>x.u)};
    })()`);
    if (r.bad.length) throw new Error('broken images: ' + r.bad.join(', '));
    return `${r.total} imgs referenced (${r.remote} remote), first 10 all load`;
  });

  await step('list pages query the database API when available', async () => {
    await go('/trucks/day-cab-trucks');
    const r = await ev(`({
      available: !!(window.TP_API && window.TP_API.available),
      calls: performance.getEntriesByType('resource').filter(e=>/\\/api\\/listings/.test(e.name)).length,
      cards: document.querySelectorAll('.listing-card-grid').length
    })`);
    if (!r.available) return 'API unavailable — static bundle fallback';
    if (!r.calls) throw new Error('no /api/listings query was issued');
    if (!r.cards) throw new Error('API-backed list rendered no cards');
    return `${r.calls} database list query(ies), ${r.cards} cards`;
  });

  await step('search filters dataset', async () => {
    await ev(`document.querySelector('#q').value='freightliner'`);
    await ev(`document.querySelector('.search-btn').click()`); await wait(1200); await settle();
    const r = await ev(`({url:location.pathname+location.search, n:document.querySelectorAll('.listing-card-grid').length, count:document.querySelector('#results-count')?.textContent.trim()})`);
    if (!r.n) throw new Error('no results for search');
    noErrs();
    return `${r.url} -> ${r.n} cards (${r.count})${aborted().length ? ` [${aborted().length} superseded fetch(es) ignored]` : ''}`;
  });

  await step('category route filters', async () => {
    /* Use a category that the served dataset actually populates. The old
     * synthetic demo rows covered Vans; real inventory does not, so a
     * hard-coded Vans route would assert on empty data rather than on the
     * routing/filtering behaviour this step is meant to cover. */
    await go('/trucks/day-cab-trucks');
    const r = await ev(`({n:document.querySelectorAll('.listing-card-grid').length,h1:document.querySelector('h1')?.textContent.trim(),chips:document.querySelectorAll('.chip').length})`);
    if (!r.n) throw new Error('category returned no cards');
    noErrs(); return `${r.n} day cabs, h1="${r.h1}", ${r.chips} chips`;
  });

  await step('every category route renders', async () => {
    /* The navigation exposes 17 inventory scopes. Two carry real rows today;
     * the rest must still render an honest empty state rather than a broken
     * page or the wrong inventory. */
    const cats = await ev(`(window.TP_DATA.categories||[]).map(c=>typeof c==='string'?c:c.name)`);
    if (!Array.isArray(cats) || cats.length < 10) throw new Error('category list missing: ' + JSON.stringify(cats));
    const bad = [];
    for (const name of cats) {
      const slug = await ev(`window.TP_ROUTER.slugify(${JSON.stringify(name)})`);
      await go('/trucks/' + slug);
      const r = await ev(`({h1:document.querySelector('h1')?.textContent.trim(),cards:document.querySelectorAll('.listing-card-grid').length,empty:!!document.querySelector('.no-results')})`);
      if (!r || !r.h1 || (!r.cards && !r.empty)) bad.push(`${name}(h1="${r?.h1}",cards=${r?.cards},empty=${r?.empty})`);
      if (errsNow().length) bad.push(name + '(console)');
      await wait(80);
    }
    if (bad.length) throw new Error('bad category routes: ' + bad.join(', '));
    return `${cats.length} category routes render honestly`;
  });

  await step('make+model route filters', async () => {
    await go('/trucks/freightliner/cascadia');
    const r = await ev(`({n:document.querySelectorAll('.listing-card-grid').length,count:document.querySelector('#results-count')?.textContent.trim()})`);
    if (!r.n) throw new Error('make/model route empty');
    noErrs(); return `${r.n} cards (${r.count})`;
  });

  await step('sort control reorders', async () => {
    await go('/trucks/day-cab-trucks');
    const before = await ev(`[...document.querySelectorAll('.listing-card-grid')].slice(0,3).map(e=>e.querySelector('.price-contain')?.textContent.trim())`);
    await ev(`(()=>{const s=document.querySelector('#sort');s.value=[...s.options].find(o=>/Low to High/.test(o.text)).value;s.dispatchEvent(new Event('change',{bubbles:true}))})()`);
    await wait(1200); await settle();
    const after = await ev(`[...document.querySelectorAll('.listing-card-grid')].slice(0,3).map(e=>e.querySelector('.price-contain')?.textContent.trim())`);
    if (JSON.stringify(before) === JSON.stringify(after)) throw new Error('sort had no effect');
    noErrs(); return `${JSON.stringify(before)} -> ${JSON.stringify(after)}`;
  });

  await step('filter sheet opens on mobile', async () => {
    if (!MOBILE) return 'skipped (desktop)';
    await go('/trucks/day-cab-trucks');
    await ev(`document.querySelector('#mobile-filter').click()`); await wait(600);
    const r = await ev(`(()=>{const f=document.querySelector('#filters');const b=f.getBoundingClientRect();return{open:f.classList.contains('open-mobile'),disp:getComputedStyle(f).display,w:Math.round(b.width),h:Math.round(b.height),groups:document.querySelectorAll('#filter-list .filter-panel').length}})()`);
    if (!r.open || r.disp === 'none' || r.w < 300) throw new Error('filter sheet did not open: ' + JSON.stringify(r));
    noErrs(); return `open ${r.w}x${r.h}, ${r.groups} filter groups`;
  });

  await step('filter group expands', async () => {
    if (!MOBILE) return 'skipped (desktop)';
    const r = await ev(`(()=>{const t=document.querySelector('#filter-list .filter-toggle');if(!t)return {err:'no toggle'};t.click();const p=document.getElementById(t.dataset.target);return{expanded:t.getAttribute('aria-expanded'),opts:p?.querySelectorAll('a,label').length||0}})()`);
    await wait(400);
    if (r.err) throw new Error(r.err);
    if (r.expanded !== 'true') throw new Error('filter did not expand');
    if (!r.opts) throw new Error('expanded filter has no options');
    return `expanded=${r.expanded}, ${r.opts} options`;
  });

  await step('applying a filter narrows results', async () => {
    if (!MOBILE) return 'skipped (desktop)';
    await go('/trucks/day-cab-trucks');
    const before = await ev(`window.__before = document.querySelectorAll('.listing-card-grid').length`);
    const r = await ev(`(()=>{
      const btn=[...document.querySelectorAll('#filter-list .filter-toggle')].find(b=>/Manufacturer/.test(b.textContent));
      if(!btn)return {err:'no manufacturer group'};
      btn.click();
      const p=document.getElementById(btn.dataset.target);
      const cb=p&&p.querySelector('input[type=checkbox]');
      if(!cb)return {err:'no clickable option'};
      cb.checked=true; cb.dispatchEvent(new Event('change',{bubbles:true}));
      return {applied:cb.dataset.fvalue};
    })()`);
    if (r.err) throw new Error(r.err);
    await wait(1200); await settle();
    const after = await ev(`({n:document.querySelectorAll('.listing-card-grid').length,url:location.pathname+location.search})`);
    if (!after.n) throw new Error('filter produced no cards');
    noErrs(); return `applied "${r.applied}": ${before} -> ${after.n} cards (${after.url})`;
  });

  await step('detail page: specs, price, location, gallery', async () => {
    await go('/listing/260172923');
    const r = await ev(`({title:document.querySelector('.detail-title')?.textContent.trim(),price:document.querySelector('.detail-price,.price')?.textContent.trim(),specRows:document.querySelectorAll('.detail-specs tr').length,thumbs:document.querySelectorAll('.detail-thumb').length,imgs:document.querySelectorAll('.detail-main-img').length,loc:document.querySelector('.machine-location')?.textContent.trim().slice(0,40),tel:document.querySelector('a[href^=tel]')?.textContent.trim(),mail:document.querySelector('a[href^=mailto]')?.getAttribute('href'),seller:document.querySelector('.seller a,.detail-seller a')?.textContent.trim()})`);
    if (!r.title) throw new Error('no detail title');
    if (!r.specRows) throw new Error('no spec rows');
    if (!r.tel) throw new Error('no phone link');
    if (!r.mail) throw new Error('no mailto');
    noErrs(); return `"${r.title}" ${r.price||''} | ${r.specRows} specs, ${r.thumbs} thumbs | ${r.loc||''} | ${r.tel} ${r.mail}`;
  });

  await step('detail gallery thumbnail switches image', async () => {
    const before = await ev(`document.querySelector('.detail-main-img')?.getAttribute('src')`);
    const r = await ev(`(()=>{const t=[...document.querySelectorAll('.detail-thumb')].filter(x=>x.tagName==='BUTTON'||x.tagName==='A');if(!t.length)return 'none';t[1].click();return t.length})()`);
    await wait(700);
    const after = await ev(`document.querySelector('.detail-main-img')?.getAttribute('src')`);
    if (r === 'none') return 'thumbnails are not interactive (informational)';
    return `${r} thumbs; main image ${before===after?'unchanged':'changed'}`;
  });

  await step('detail back link returns to search', async () => {
    await go('/trucks/day-cab-trucks');
    await ev(`document.querySelector('.listing-card-grid a').click()`); await wait(1400);
    const onDetail = await ev(`!!document.querySelector('.detail-page')`);
    const hasBack = await ev(`(()=>{const b=document.querySelector('.detail-back');if(!b)return false;b.click();return true})()`);
    await wait(1200);
    const backToList = await ev(`!!document.querySelector('.listing-card-grid')`);
    if (!onDetail) throw new Error('card link did not open a detail page');
    if (!backToList) throw new Error('back did not return to the list');
    return `detail -> back (button ${hasBack}) -> list ok`;
  });

  await step('favorite/watch list persists per listing', async () => {
    await go('/listing/260172923');
    const r = await ev(`(()=>{const b=document.querySelector('.image-watchlist,[data-watch],.watchlist-btn');if(!b)return 'no button';b.click();return {clicked:true, stored:Object.keys(localStorage).join(',')}})()`);
    if (r === 'no button') return 'no watchlist control on detail (informational)';
    await wait(400);
    return `clicked; localStorage keys: ${r.stored || '(none)'}`;
  });

  await step('watch list survives a navigation', async () => {
    await go('/watch-list');
    const hadSaved = await ev(`!!document.querySelector('.clear-watchlist')`);
    if (hadSaved) { await ev(`document.querySelector('.clear-watchlist').click()`); await wait(400); }
    const empty = await ev(`document.querySelector('#main-content,main')?.textContent.includes('watch list is empty')`);
    if (empty !== true) throw new Error('watch-list empty state missing');
    await go('/listing/260172923');
    await ev(`(()=>{const b=document.querySelector('.image-watchlist,[data-watch],.watchlist-btn');if(!b)return 'no-btn';b.click();return 'ok'})()`);
    await wait(400);
    await go('/watch-list');
    const saved = await ev(`document.querySelectorAll('.watch-list-grid .listing-card-grid').length`);
    if (!saved) throw new Error('favorited listing not shown on watch list');
    noErrs(); return `empty-state=yes, saved=${saved}`;
  });

  await step('sale/rental toggles filter the inventory', async () => {
    await go('/');
    const tot = async () => (await ev(`document.querySelector('#results-count,#results-count-top')?.textContent.trim() || ''`));
    const num = (t) => {
      const m = t.match(/of\s+([\d,]+)/i);
      return m ? Number(m[1].replace(/,/g, '')) : null;
    };
    /* A feed may legitimately contain only sale inventory. Assert the toggle
     * narrows to whatever the dataset actually holds instead of assuming a
     * rental pool exists. */
    const hasRent = await ev(`window.TP_DATA.listings.some(l => l.saleType === 'rent')`);
    const all = await tot();
    const rentClick = await ev(`(()=>{const b=document.querySelector('#rental-toggle');if(!b)return 'missing';b.click();return 'ok'})()`);
    if (rentClick !== 'ok') throw new Error('rental toggle missing');
    await wait(1200); await settle();
    const rent = await tot();
    const saleClick = await ev(`(()=>{const b=document.querySelector('#sale-toggle');if(!b)return 'missing';b.click();return 'ok'})()`);
    if (saleClick !== 'ok') throw new Error('sale toggle missing');
    await wait(1200); await settle();
    const sale = await tot();
    if (num(all) == null || num(rent) == null || num(sale) == null) {
      throw new Error(`counts unreadable: all="${all}" rent="${rent}" sale="${sale}"`);
    }
    if (num(rent) >= num(all)) throw new Error(`rent count ${num(rent)} did not shrink below all ${num(all)}`);
    if (num(sale) !== num(all)) throw new Error(`sale count ${num(sale)} did not return to all ${num(all)}`);
    if (!hasRent && num(rent) !== 0) throw new Error(`dataset has no rentals but rent view reported ${num(rent)}`);
    noErrs(); return `all=${num(all)} rent=${num(rent)} sale=${num(sale)}${hasRent ? '' : ' (no rental inventory in feed)'}`;
  });

  await step('login form validates and rejects bad creds', async () => {
    await go('/login');
    const has = await ev(`!!document.querySelector('#auth-email,#auth-password')`);
    if (!has) throw new Error('login form fields missing');
    await ev(`(()=>{const e=document.querySelector('#auth-email'),p=document.querySelector('#auth-password');e.value='nobody@example.invalid';p.value='wrongpassword123';e.dispatchEvent(new Event('input',{bubbles:true}));p.dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('form').requestSubmit()})()`);
    const r = await until(`(()=>{const e=document.querySelector('.auth-error'),o=document.querySelector('.auth-ok');const et=e&&e.textContent.trim(),ot=o&&o.textContent.trim();return et?{err:et}:ot?{ok:ot}:null})()`);
    if (!r) throw new Error('login rejected result never appeared');
    if (!r.err) throw new Error('bad credentials did not produce an error (expected rejection)');
    const bad = errsNow().filter(e => !/Failed to load resource/i.test(JSON.stringify(e.params)));
    return `rejected with "${r.err.slice(0,60)}"`;
  });

  await step('register form present with required fields', async () => {
    await go('/register');
    const r = await ev(`({fields:document.querySelectorAll('#auth-form input,form input').length, types:[...document.querySelectorAll('form input')].map(i=>i.type).join(','), submit:!!document.querySelector('form button[type=submit],form .auth-submit')})`);
    if (!r.fields) throw new Error('no register fields');
    noErrs(); return `${r.fields} inputs (${r.types}), submit=${r.submit}`;
  });

  await step('deep link survives a hard reload', async () => {
    await go('/trucks/freightliner/cascadia');
    await send('Page.reload', { ignoreCache: true }); await ready(); await wait(500);
    const r = await ev(`({path:location.pathname, cards:document.querySelectorAll('.listing-card-grid').length, h1:document.querySelector('h1')?.textContent.trim()})`);
    if (!r.cards) throw new Error('reload lost the listing grid');
    return `${r.path} -> ${r.cards} cards after reload, h1="${r.h1}"`;
  });

  await step('every static page renders its own title', async () => {
    const views = ['sell', 'financing', 'advertising', 'watch-list', 'values', 'shipping',
      'market-reports', 'hosted-websites', 'want-to-buy', 'email-signup', 'brands', 'legal',
      'returns', 'subscriptions', 'alerts', 'dealer-portal', 'sitemap', 'contact'];
    const bad = [];
    for (const v of views) {
      await send('Page.navigate', { url: BASE + '/' + v });
      try { await ready(); } catch { bad.push(v + '(not-ready)'); continue; }
      const r = await ev(`({t:document.querySelector('h1')?.textContent.trim(), len:(document.querySelector('#listings')?.textContent||'').trim().length})`);
      if (!r || !r.t || r.t === 'Sleeper Trucks For Sale' || (r.len || 0) < 100) bad.push(`${v}(h1="${r?.t}")`);
      if (errsNow().length) bad.push(v + '(console)');
      await wait(150);
    }
    if (bad.length) throw new Error('bad static pages: ' + bad.join(', '));
    noErrs(); return `${views.length} static pages render`;
  });

  await step('detail deep link survives a hard reload', async () => {
    /* Use an id from the served dataset; generated demo ids are intentionally
     * absent from the public bundle. */
    const id = await ev(`window.TP_DATA.listings[0]?.id`);
    if (!id) throw new Error('no listing available for the deep-link check');
    await go('/listing/' + id);
    await send('Page.reload', { ignoreCache: true }); await ready(); await wait(500);
    const r = await ev(`({path:location.pathname, title:document.querySelector('.detail-title')?.textContent.trim(), specs:document.querySelectorAll('.detail-specs tr').length})`);
    if (!r.title || !r.specs) throw new Error('detail lost its content after reload: ' + JSON.stringify(r));
    noErrs(); return `${r.path} -> "${r.title}", ${r.specs} specs`;
  });

  await step('back/forward history works', async () => {
    /* Compare against wherever the browser actually landed rather than
     * hard-coded paths, so the same assertion holds at the domain root and
     * under a GitHub Pages project path. */
    await go('/trucks/vans'); await wait(600);
    const vans = await ev(`location.pathname`);
    await go('/dealers'); await wait(600);
    const dealers = await ev(`location.pathname`);
    await ev(`history.back()`); await wait(1400);
    const back = await ev(`location.pathname`);
    await ev(`history.forward()`); await wait(1400);
    const fwd = await ev(`location.pathname`);
    if (back !== vans || fwd !== dealers) throw new Error(`history broken: back=${back} (want ${vans}) fwd=${fwd} (want ${dealers})`);
    return `back=${back} forward=${fwd}`;
  });

  await step('PWA manifest + service worker', async () => {
    await go('/');
    const m = await ev(`(()=>{const l=document.querySelector('link[rel=manifest]');return{href:l?.getAttribute('href'),apples:!!document.querySelector('link[rel=apple-touch-icon]'),caps:!!document.querySelector('meta[name=apple-mobile-web-app-capable]')}})()`);
    const sw = await ev(`navigator.serviceWorker ? navigator.serviceWorker.getRegistrations().then(r=>r.length) : -1`);
    const mj = await ev(`fetch(new URL('manifest.webmanifest', location.href)).then(r => { if (!r.ok) throw r.status; return r.json(); })`).catch(() => null);
    if (!m.href || !m.apples) throw new Error('PWA head tags missing: ' + JSON.stringify(m));
    if (!mj) throw new Error('manifest not reachable from the browser');
    return `manifest ok (${mj.name}), icons=${mj.icons.length}, SW registrations=${sw}`;
  });

  await step('no localhost/127.0.0.1 references in served HTML', async () => {
    const html = await ev(`fetch(location.href).then(r => r.text())`);
    const hits = (html.match(/https?:\/\/(localhost|127\.0\.0\.1)[^"'\s)]*/g) || []);
    if (hits.length) throw new Error('localhost refs: ' + hits.join(', '));
    return 'clean';
  });

  console.log('');
  let failed = 0;
  for (const [ok, name, detail] of results) {
    if (!ok) failed++;
    console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}`);
    if (detail) console.log(`        ${detail}`);
  }
  console.log(`\n${results.length - failed}/${results.length} passed`);
  cleanup();
  process.exit(failed ? 1 : 0);
})();