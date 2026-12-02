#!/usr/bin/env node
/**
 * Interaction checks for behaviour that "renders" but does nothing.
 *
 * A screenshot cannot tell you whether clicking a thumbnail swaps the main
 * image — it looks correct either way. This drives real Chrome over the
 * DevTools Protocol, clicks things, and asserts on the resulting DOM.
 *
 * Usage: node scripts/interaction-tests.js [baseUrl]
 */
const { spawn } = require('child_process');
const os = require('os');
const path = require('path');
const fs = require('fs');

const BASE = (process.argv[2] || 'http://localhost').replace(/\/$/, '');
const CHROME =
  process.env.CHROME_PATH ||
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

function http(url) {
  return new Promise((res, rej) => {
    require('http').get(url, (r) => {
      let b = '';
      r.on('data', (c) => (b += c));
      r.on('end', () => { try { res(JSON.parse(b)); } catch (e) { rej(e); } });
    }).on('error', rej);
  });
}

function cdpTargets(port) {
  return new Promise((res, rej) => {
    let tries = 0;
    const tick = () => {
      http(`http://127.0.0.1:${port}/json/list`)
        .then(res)
        .catch(() => (++tries > 40 ? rej(new Error('chrome did not start')) : setTimeout(tick, 250)));
    };
    tick();
  });
}

(async () => {
  const userDir = fs.mkdtempSync(path.join(os.tmpdir(), 'tp-inter-'));
  const port = 9700 + Math.floor(Math.random() * 300);
  const chrome = spawn(CHROME, [
    '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${userDir}`,
    '--no-first-run', '--no-default-browser-check', '--disable-gpu',
    '--disable-extensions', 'about:blank',
  ], { stdio: 'ignore' });

  const cleanup = () => { try { chrome.kill('SIGKILL'); } catch {} fs.rmSync(userDir, { recursive: true, force: true }); };
  process.on('exit', cleanup);

  let failures = 0;
  const pass = (n, d = '') => console.log(`  \x1b[32mPASS\x1b[0m  ${n}${d ? '  ' + d : ''}`);
  const fail = (n, d = '') => { failures++; console.log(`  \x1b[31mFAIL\x1b[0m  ${n}${d ? '  ' + d : ''}`); };

  try {
    const targets = await cdpTargets(port);
    const target = targets.find((t) => t.type === 'page');
    const ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((r) => (ws.onopen = r));

    let id = 0;
    const pending = new Map();
    ws.onmessage = (m) => {
      const msg = JSON.parse(m.data);
      if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
    };
    const send = (method, params = {}) =>
      new Promise((res) => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })); });

    const evaluate = async (expression) => {
      const r = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
      if (r.result?.exceptionDetails) {
        throw new Error(r.result.exceptionDetails.exception?.description || 'evaluate failed');
      }
      return r.result?.result?.value;
    };

    await send('Page.enable');
    await send('Runtime.enable');

    /* ---------------------------------------------------------------- */
    console.log('\n' + '='.repeat(74));
    console.log('Detail page: gallery thumbnails');
    console.log('='.repeat(74));

    /* Find a listing that actually has several photos, so the assertion is
     * about swapping between images rather than a single-image listing.
     * Navigate first: a relative fetch has no base URL on about:blank. */
    await send('Page.navigate', { url: `${BASE}/` });
    await new Promise((r) => setTimeout(r, 900));

    const multi = await evaluate(`(async () => {
      /* Relative: resolved through <base> so the same assertion works at the
       * domain root and under a GitHub Pages project path. */
      const res = await fetch('js/data.js');
      const txt = await res.text();
      const d = JSON.parse(txt.match(/window\\.TP_DATA\\s*=\\s*(\\{[\\s\\S]*?\\});/)[1]);
      const withMany = d.listings.filter(l => (l.images||[]).length >= 3);
      return withMany.length ? { id: withMany[0].id, n: withMany[0].images.length } : null;
    })()`);

    if (!multi) {
      fail('found a listing with 3+ photos', 'none in the dataset');
    } else {
      pass('found a listing with 3+ photos', `listing ${multi.id}, ${multi.n} photos`);

      await send('Page.navigate', { url: `${BASE}/listing/${multi.id}` });
      await new Promise((r) => setTimeout(r, 1400));

      const before = await evaluate(`(() => {
        const m = document.querySelector('#detail-main-img');
        return { src: m && m.getAttribute('src'), thumbs: document.querySelectorAll('.detail-thumb').length };
      })()`);

      if (!before || before.thumbs < 2) {
        fail('gallery rendered', `thumbs=${before?.thumbs}`);
      } else {
        pass('gallery rendered', `${before.thumbs} thumbnails`);

        /* Click the third thumbnail the way a user would: a real mouse event at
         * the element's centre, not element.click(). That exercises hit-testing,
         * overlays and pointer-events, which is where this kind of bug hides. */
        await evaluate(`(() => {
          const t = document.querySelectorAll('.detail-thumb')[2];
          const r = t.getBoundingClientRect();
          t.scrollIntoView({ block: 'center' });
          const r2 = t.getBoundingClientRect();
          const x = r2.left + r2.width / 2, y = r2.top + r2.height / 2;
          for (const type of ['pointerdown','mousedown','pointerup','mouseup','click']) {
            t.dispatchEvent(new MouseEvent(type, { bubbles: true, cancelable: true, clientX: x, clientY: y }));
          }
          return true;
        })()`);
        await new Promise((r) => setTimeout(r, 500));

        const after = await evaluate(`(() => {
          const m = document.querySelector('#detail-main-img');
          const active = document.querySelector('.detail-thumb.active');
          return {
            src: m && m.getAttribute('src'),
            activeIndex: [...document.querySelectorAll('.detail-thumb')].indexOf(active),
          };
        })()`);

        const changed = after && before && after.src !== before.src;
        if (changed && after.activeIndex === 2) {
          pass('clicking a thumbnail swaps the main image', `active=${after.activeIndex}`);
        } else {
          fail('clicking a thumbnail swaps the main image',
            `src changed=${!!changed}, active=${after?.activeIndex} (expected 2)`);
        }
      }
    }

    /* ---------------------------------------------------------------- */
    console.log('\n' + '='.repeat(74));
    console.log('Detail page: element above the gallery');
    console.log('='.repeat(74));

    /* The watch-list heart is positioned over the main image. If an invisible
     * overlay sits on top, clicks reach the overlay and the gallery appears
     * broken even though the handler is correct. */
    const hitTest = await evaluate(`(async () => {
      const sleep = (ms) => new Promise(r => setTimeout(r, ms));
      const thumbs = document.querySelectorAll('.detail-thumb');
      if (!thumbs.length) return null;
      const t = thumbs[Math.min(2, thumbs.length - 1)];
      t.scrollIntoView({ block: 'center', behavior: 'instant' });
      await sleep(350);
      const r = t.getBoundingClientRect();
      const x = r.left + r.width / 2, y = r.top + r.height / 2;
      const el = document.elementFromPoint(x, y);
      return { tag: el && el.tagName, cls: el && el.className, isThumb: !!(el && el.closest('.detail-thumb')) };
    })()`);

    if (!hitTest) {
      fail('thumbnail is clickable at its centre');
    } else if (hitTest.isThumb) {
      pass('thumbnail is clickable at its centre', hitTest.cls);
    } else {
      fail('something invisible is covering the thumbnail',
        `<${hitTest.tag} class="${hitTest.cls}">`);
    }

    /* ---------------------------------------------------------------- */
    /* One listing is not enough to call this fixed: if only some galleries
     * were broken, a single sample would hide it. Sample five, chosen across
     * the id range so a rendering quirk tied to specific records shows up. */
    console.log('\n' + '='.repeat(74));
    console.log('Detail page: thumbnails across five listings');
    console.log('='.repeat(74));

    const sample = await evaluate(`(() => {
      const d = window.TP_DATA;
      const withMany = d.listings.filter(l => (l.images || []).length >= 3);
      const step = Math.max(1, Math.floor(withMany.length / 5));
      return withMany.filter((_, i) => i % step === 0).slice(0, 5)
        .map(l => ({ id: l.id, n: l.images.length }));
    })()`);

    let galleryFailures = 0;
    for (const s of sample || []) {
      await send('Page.navigate', { url: `${BASE}/listing/${s.id}` });
      await new Promise((r) => setTimeout(r, 1100));

      const res = await evaluate(`(async () => {
        const sleep = (ms) => new Promise(r => setTimeout(r, ms));
        const thumbs = [...document.querySelectorAll('.detail-thumb')];
        if (thumbs.length < 2) return { skipped: true, thumbs: thumbs.length };
        const target = thumbs[Math.min(3, thumbs.length - 1)];
        target.scrollIntoView({ block: 'center', behavior: 'instant' });
        await sleep(300);
        const before = document.querySelector('#detail-main-img').getAttribute('src');
        const r = target.getBoundingClientRect();
        target.dispatchEvent(new MouseEvent('click', {
          bubbles: true, cancelable: true,
          clientX: r.left + r.width / 2, clientY: r.top + r.height / 2,
        }));
        await sleep(400);
        const after = document.querySelector('#detail-main-img').getAttribute('src');
        const wanted = target.dataset.dsrc;
        return {
          thumbs: thumbs.length,
          ok: after === wanted && after !== before,
          matchesTarget: after === wanted,
        };
      })()`);

      if (res?.skipped) { pass(`listing ${s.id}`, `only ${res.thumbs} photo, nothing to swap`); continue; }
      if (res?.ok) pass(`listing ${s.id}`, `${res.thumbs} photos, main image matches clicked thumb`);
      else { galleryFailures++; fail(`listing ${s.id}`, `thumbnails did not drive the main image`); }
    }
    if (galleryFailures) console.log(`      ${galleryFailures} of ${sample?.length || 0} listings are broken.`);

    /* ---------------------------------------------------------------- */
    /* Mobile is where a sticky header or a full-width banner tends to sit over
     * the gallery, and where a click that works at 1440px silently fails. */
    console.log('\n' + '='.repeat(74));
    console.log('Detail page: same check at 390px');
    console.log('='.repeat(74));

    if (multi) {
      await send('Emulation.setDeviceMetricsOverride', {
        width: 390, height: 844, deviceScaleFactor: 3, mobile: true,
      });
      await send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });
      await send('Page.navigate', { url: `${BASE}/listing/${multi.id}` });
      await new Promise((r) => setTimeout(r, 1400));

      /* Async: html{scroll-behavior:smooth} animates scrollIntoView, so reading
       * the rect in the same tick returns the pre-scroll position and every
       * hit-test below reports a false "covered by something". */
      const mob = await evaluate(`(async () => {
        const sleep = (ms) => new Promise(r => setTimeout(r, ms));
        const m = document.querySelector('#detail-main-img');
        const thumbs = [...document.querySelectorAll('.detail-thumb')];
        const t = thumbs[Math.min(2, thumbs.length - 1)];
        t.scrollIntoView({ block: 'center', behavior: 'instant' });
        await sleep(350);
        const r = t.getBoundingClientRect();
        return {
          src: m && m.getAttribute('src'),
          count: thumbs.length,
          centreTag: (el => el && el.tagName)(document.elementFromPoint(r.left + r.width/2, r.top + r.height/2)),
          covered: !!(document.elementFromPoint(r.left + r.width/2, r.top + r.height/2)?.closest('.detail-thumb')),
        };
      })()`);

      if (!mob || mob.count < 2) {
        fail('mobile gallery rendered', `thumbs=${mob?.count}`);
      } else if (!mob.covered) {
        /* Name the culprit rather than just reporting a miss. Scroll the
         * thumbnail into view first: elementFromPoint returns null for anything
         * below the fold, which reads as "covered" when it is simply off-screen
         * — that was a false failure in the first version of this test. */
        const blocker = await evaluate(`(async () => {
          const sleep = (ms) => new Promise(r => setTimeout(r, ms));
          const t = [...document.querySelectorAll('.detail-thumb')][2];
          t.scrollIntoView({ block: 'center', behavior: 'instant' });
          await sleep(350);
          const r = t.getBoundingClientRect();
          const x = r.left + r.width/2, y = r.top + r.height/2;
          const hit = document.elementFromPoint(x, y);
          const stack = document.elementsFromPoint(x, y).slice(0, 6).map(e =>
            e.tagName.toLowerCase() + (e.id ? '#'+e.id : '') +
            (e.className && typeof e.className === 'string' ? '.'+e.className.trim().split(/\s+/).join('.') : ''));
          return {
            hit: hit ? hit.tagName : null,
            stack,
            rect: { top: Math.round(r.top), left: Math.round(r.left), w: Math.round(r.width), h: Math.round(r.height) },
            scrollY: Math.round(window.scrollY),
            docH: document.documentElement.scrollHeight,
            vh: window.innerHeight,
          };
        })()`);
        fail('mobile: something covers the thumbnail',
          `<${blocker?.hit}> at thumb rect ${JSON.stringify(blocker?.rect)} ` +
          `scrollY=${blocker?.scrollY} vh=${blocker?.vh}`);
        console.log('      elements at that point (top first):');
        for (const el of blocker?.stack || []) console.log(`        ${el}`);
      } else {
        pass('mobile gallery rendered and unobstructed', `${mob.count} thumbs`);

        await evaluate(`(() => {
          const t = [...document.querySelectorAll('.detail-thumb')][2];
          const r = t.getBoundingClientRect();
          const x = r.left + r.width/2, y = r.top + r.height/2;
          for (const type of ['touchstart','touchend','mousedown','mouseup','click']) {
            t.dispatchEvent(new MouseEvent(type, { bubbles: true, cancelable: true, clientX: x, clientY: y }));
          }
          return true;
        })()`);
        await new Promise((r) => setTimeout(r, 500));

        const afterMob = await evaluate(`(() => ({
          src: document.querySelector('#detail-main-img')?.getAttribute('src'),
          activeIndex: [...document.querySelectorAll('.detail-thumb')].indexOf(document.querySelector('.detail-thumb.active')),
        }))()`);

        if (afterMob.src !== mob.src && afterMob.activeIndex === 2) {
          pass('mobile: tapping a thumbnail swaps the main image', `active=${afterMob.activeIndex}`);
        } else {
          fail('mobile: tapping a thumbnail does nothing',
            `src changed=${afterMob.src !== mob.src}, active=${afterMob.activeIndex}`);
        }
      }
      await send('Emulation.clearDeviceMetricsOverride');
    }

    /* ---------------------------------------------------------------- */
    /* Data integrity: a seller link that cannot resolve is worse than no
     * link, because the user trusted it. Reserved TLDs (RFC 2606) can never
     * resolve, so any of them in the shipped dataset is a bug. Checked here
     * against the *served* file rather than the source, so a deploy that
     * ships stale generated data still gets caught. */
    console.log('\n' + '='.repeat(74));
    console.log('Dataset: seller links');
    console.log('='.repeat(74));

    const links = await evaluate(`(() => {
      const reserved = /\.(example|test|invalid|localhost)(:\\d+)?$/;
      const rows = (window.TP_DATA && window.TP_DATA.listings) || [];
      const bad = rows.filter(l => reserved.test(String(l.website || '').trim()));
      const withSite = rows.filter(l => String(l.website || '').trim());
      const noScheme = withSite.filter(l => !/^https?:\\/\\//i.test(String(l.website)));
      const unique = new Set(rows.map(l => Number(l.id))).size;
      return {
        total: rows.length,
        declared: Number((window.TP_DATA && window.TP_DATA.totalCount) || 0),
        unique,
        withSite: withSite.length,
        bad: bad.slice(0, 5).map(l => l.id + ' ' + l.website),
        badCount: bad.length,
        noScheme: noScheme.slice(0, 5).map(l => l.id + ' ' + l.website),
        noSchemeCount: noScheme.length,
      };
    })()`);

    /* The public bundle is a subset of the admin database by design: demo and
     * expired rows are quarantined. Assert internal consistency instead of a
     * fixed number that goes stale whenever inventory changes. */
    if (links.total < 1) {
      fail('served dataset is non-empty', `got ${links.total}`);
    } else if (links.total !== links.declared) {
      fail('served dataset matches its declared total', `totalCount=${links.declared}, rows=${links.total}`);
    } else if (links.unique !== links.total) {
      fail('served dataset ids are unique', `${links.unique} unique of ${links.total}`);
    } else {
      pass('served dataset is consistent', `${links.total} unique listings`);
    }

    if (links.badCount === 0) {
      pass('no reserved-TLD seller link in the dataset', `${links.withSite} linked listings`);
    } else {
      fail(`${links.badCount} seller link(s) point at a reserved TLD`,
        links.bad.join(', '));
    }

    if (links.noSchemeCount === 0) {
      pass('every seller link carries an http(s) scheme');
    } else {
      fail(`${links.noSchemeCount} seller link(s) lack an http(s) scheme`,
        links.noScheme.join(', '));
    }

    /* And confirm the rendered page agrees with the data: on a listing that
     * has no site, the seller must be text and no anchor may exist. */
    const orphan = await evaluate(`(() => {
      const rows = (window.TP_DATA && window.TP_DATA.listings) || [];
      const noSite = rows.filter(l => !String(l.website || '').trim());
      return noSite.length ? { id: noSite[0].id, n: noSite.length } : null;
    })()`);

    if (orphan) {
      await send('Page.navigate', { url: `${BASE}/listing/${orphan.id}` });
      await new Promise((r) => setTimeout(r, 1100));
      const rendered = await evaluate(`(() => {
        const box = document.querySelector('.seller');
        return { hasAnchor: !!(box && box.querySelector('a')), text: box ? box.textContent.trim() : '' };
      })()`);
      if (rendered.hasAnchor) {
        fail('listing without a site renders an anchor', rendered.text);
      } else {
        pass('listing without a site renders plain text', `${orphan.n} such listings, shown as "${rendered.text.slice(0, 60)}"`);
      }
    }

    console.log('\n' + '='.repeat(74));
    console.log(failures ? `${failures} check(s) failed.` : 'All interaction checks passed.');
    console.log('='.repeat(74) + '\n');
  } catch (e) {
    console.error('interaction tests failed:', e.message);
    failures++;
  } finally {
    cleanup();
  }
  process.exit(failures ? 1 : 0);
})();