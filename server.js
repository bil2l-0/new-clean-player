#!/usr/bin/env node
'use strict';
/**
 * Clean Player — يعمل مع مشغّل SirTV / Siiir (والنسخ الأقدم)
 * بدون أي مكتبات:  node server.js  →  http://localhost:3000
 *
 * الجديد في هذا الإصدار:
 *   - يقرأ data-url / data-mobile-url (بنية SirTV الحالية)
 *   - يقرأ data-path / data-mobile-path (البنية القديمة) وأشكال data-* الأخرى
 *   - يفكّ blob المشفّر XOR (tabsConfig) كطريقة إضافية
 *   - يتبع سلسلة التحويلات: صفحة المباراة → hard.html → مشغّل → رابط البث
 */

const http = require('http');
const { URL } = require('url');

const PORT = process.env.PORT || 3000;
const UA = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
const MATCH_ORIGIN = 'https://siretv.kora-live.app/?m=';

/* ------------------------------------------------------------------ *
 *  أدوات مساعدة
 * ------------------------------------------------------------------ */

function decodeEntities(s) {
  return String(s || '')
    .replace(/&amp;/g, '&')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;|&apos;/g, "'")
    .replace(/&#x2f;/gi, '/')
    .replace(/&#47;/g, '/')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>');
}

function normUrl(u) {
  u = decodeEntities(u).trim();
  u = u.replace(/\\\//g, '/').replace(/\\u0026/gi, '&').replace(/\\u003d/gi, '=').trim();
  if (u.startsWith('//')) u = 'https:' + u;
  return u;
}

function parseAttrs(tag) {
  const out = {};
  const re = /([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("([^"]*)"|'([^']*)'|([^\s"'>]+))/g;
  let m;
  while ((m = re.exec(tag))) {
    out[m[1].toLowerCase()] = normUrl(m[3] !== undefined ? m[3] : (m[4] !== undefined ? m[4] : m[5]));
  }
  return out;
}

/* أسماء الخصائص: الجديدة + القديمة */
const DESKTOP_ATTRS = [
  'data-url', 'data-path', 'data-src', 'data-stream', 'data-hls', 'data-link', 'data-file',
  'data-video', 'data-play', 'data-play-url', 'data-src-hls', 'data-m3u8',
  'data-desktop-url', 'data-url-desktop', 'data-desktop-path',
];
const MOBILE_ATTRS = [
  'data-mobile-url', 'data-mobile-path', 'data-mobile-src', 'data-mobile-link',
  'data-mobile-stream', 'data-mobile-hls', 'data-mobile-file', 'data-mobile-video',
  'data-mob-url', 'data-mob-path', 'data-m-url',
];

function looksStream(u) {
  return /\.m3u8|m3u8|playlist|chunklist|\/hls\/|brightcove|\.mpd/i.test(u || '');
}

/* ------------------------------------------------------------------ *
 *  استخراج مصادر البث من صفحة المشغّل
 * ------------------------------------------------------------------ */
function extractSources(html, pageUrl) {
  const out = [];
  const seen = new Set();

  const push = (u, name, type, mobile) => {
    u = normUrl(u);
    if (!u) return;
    if (!/^https?:\/\//i.test(u)) {
      try { u = new URL(u, pageUrl).href; } catch (e) { return; }
    }
    if (!/^https?:/i.test(u)) return;
    if (/\.(css|js|png|jpe?g|gif|svg|ico|woff2?)(\?|#|$)/i.test(u)) return;
    if (seen.has(u)) return;
    seen.add(u);
    out.push({ url: u, name: (name || '').trim(), type: (type || '').trim(), mobile: !!mobile });
  };

  /* 1) وسوم <a>/<li>/<button> اللي فيها data-url / data-mobile-url / data-path ... */
  const tagRe = /<[a-z][^>]*>/gi;
  let t;
  while ((t = tagRe.exec(html))) {
    if (t[0].length > 6000) continue;
    const a = parseAttrs(t[0]);
    // نص الوسم (مثل <a ...>KoraPlus</a>) يُستخدم كاسم للسيرفر
    const after = html.slice(tagRe.lastIndex, tagRe.lastIndex + 120).replace(/<[^>]*>[\s\S]*$/, '').replace(/\s+/g, ' ').trim();
    const label = after.length && after.length <= 40 ? after : '';
    const name = a['data-name'] || a['data-title'] || a['data-quality'] || a['data-label'] || a['title'] || label || '';
    const type = a['data-type'] || '';
    const isTab = /tablinks|player|server|quality/i.test(a['class'] || '') || !!a['data-type'];

    for (const k of DESKTOP_ATTRS) {
      if (a[k] && (isTab || looksStream(a[k]))) push(a[k], name, type, false);
    }
    for (const k of MOBILE_ATTRS) {
      if (a[k] && (isTab || looksStream(a[k]))) push(a[k], name, type, true);
    }
    for (const k in a) {
      if (!k.startsWith('data-')) continue;
      if (DESKTOP_ATTRS.includes(k) || MOBILE_ATTRS.includes(k)) continue;
      if (/\.m3u8/i.test(a[k])) push(a[k], name, type, /mob|mobile/i.test(k));
    }
  }

  /* 2) blob مشفّر XOR → tabsConfig JSON (طريقة SirTV) */
  const scriptRe = /<script[^>]*>([\s\S]*?)<\/script>/gi;
  let sm;
  while ((sm = scriptRe.exec(html))) {
    const code = sm[1];
    const bm = code.match(/_0x\s*=\s*["']([A-Za-z0-9+/=]{40,})["']/);
    if (!bm) continue;
    const km = code.match(/(?:var\s+)?(?:k|key|_k)\s*=\s*["']([^"']{1,64})["']/);
    if (!km) continue;
    try {
      const raw = Buffer.from(bm[1], 'base64').toString('latin1');
      const key = km[1];
      let dec = '';
      for (let i = 0; i < raw.length; i++) {
        dec += String.fromCharCode(raw.charCodeAt(i) ^ key.charCodeAt(i % key.length));
      }
      const utf = Buffer.from(dec, 'latin1').toString('utf8');
      const json = JSON.parse(utf);

      const walk = (o) => {
        if (Array.isArray(o)) { o.forEach(walk); return; }
        if (!o || typeof o !== 'object') return;
        const u = o.url || o.path || o.link || o.stream || o.src;
        const mu = o.mobile_url || o.mobileUrl || o.mobile_path || o.mobilePath || o.murl;
        const nm = o.name || o.title || o.label || o.quality || '';
        const ty = o.type || '';
        if (typeof u === 'string' && /^(https?:)?\//.test(u)) push(u, nm, ty, false);
        if (typeof mu === 'string' && /^(https?:)?\//.test(mu)) push(mu, nm, ty, true);
        for (const k in o) walk(o[k]);
      };
      walk(json);
    } catch (e) { /* تجاهل — نجرب الطرق الثانية */ }
  }

  /* 3) أي رابط m3u8 ظاهر مباشرة داخل الصفحة */
  const raw = html.match(/https?:(?:\\?\/){2}[^\s"'<>]{5,700}?\.m3u8(?:\?[^\s"'<>]*)?/gi) || [];
  raw.forEach((u) => push(u, '', '', false));

  // ترتيب: m3u8 أولاً ثم الباقي
  out.sort((a, b) => (looksStream(b.url) ? 1 : 0) - (looksStream(a.url) ? 1 : 0));
  return out;
}

/* ------------------------------------------------------------------ *
 *  تتبّع سلسلة التحويلات: مباراة → hard.html → مشغّل
 * ------------------------------------------------------------------ */
function candidates(html, baseUrl, matchId) {
  const out = [];
  const add = (u) => {
    if (!u) return;
    try { out.push(new URL(normUrl(u), baseUrl).href); } catch (e) {}
  };

  // 1) صفحة المباراة:  PLAYER_HOST + /hard/<prefix> + pid + .html?match=
  const host = (html.match(/PLAYER_HOST\s*=\s*['"]([^'"]+)['"]/) || [])[1];
  const pidDefault = (html.match(/\bpid\s*=\s*['"]([A-Za-z0-9]+)['"]/) || [])[1];
  const hardPrefix = (html.match(/\/hard\/([A-Za-z0-9]+)/) || [])[1];
  if (host && hardPrefix) {
    add('https://' + host + '/hard/' + hardPrefix + (pidDefault || '') + '.html' + (matchId ? '?match=' + matchId : ''));
  }

  // 2) APP_PLAYER = 'https://...playervv5.php?match={m}&key=...'
  const appPlayer = (html.match(/APP_PLAYER\s*=\s*['"]([^'"]+)['"]/) || [])[1];
  if (appPlayer && /playerv/i.test(appPlayer)) add(appPlayer.replace('{m}', encodeURIComponent(matchId || '')));

  // 3) window.__playerSrc = 'https://.../playerv5.php?match=' + encodeURIComponent(m) + '&key=...'
  const ps = html.match(/__playerSrc\s*=\s*([^;\n]+)/);
  if (ps) {
    const lits = [];
    const reL = /'([^']*)'|"([^"]*)"/g;
    let lm;
    while ((lm = reL.exec(ps[1]))) lits.push(lm[1] !== undefined ? lm[1] : lm[2]);
    if (lits.length) {
      let full = lits[0];
      if (lits.length > 1) full += (matchId || '') + lits.slice(1).join('');
      if (/playerv|player/i.test(full)) add(full);
    }
  }

  // 4) أي رابط playervX.php ظاهر بالصفحة
  const pv = html.match(/(?:https?:)?\/\/[^\s"'<>]*playerv[a-z0-9]*\.php[^\s"'<>]*/gi) || [];
  pv.forEach(add);
  const pv2 = html.match(/playerv[a-z0-9]*\.php\?[^\s"'<>]+/gi) || [];
  pv2.forEach(add);

  // 5) iframe / src / href فيه player
  const fr = html.match(/(?:src|href)\s*=\s*["']([^"']*player[^"']*)["']/gi) || [];
  fr.forEach((m) => {
    const v = m.replace(/^(?:src|href)\s*=\s*["']/i, '').replace(/["']$/, '');
    add(v);
  });

  // 6) meta refresh
  let mm;
  const metaRe = /<meta[^>]*>/gi;
  while ((mm = metaRe.exec(html))) {
    const tag = mm[0];
    if (!/refresh/i.test(tag)) continue;
    const c = (tag.match(/content\s*=\s*["']([^"']+)["']/i) || [])[1] || '';
    const u = (c.match(/url\s*=\s*([^;'"]+)/i) || [])[1];
    if (u) add(u.trim());
  }

  // 7) location.replace('...') / location.href = '...'
  const loc = html.match(/location\.(?:replace|assign)\(\s*['"]([^'"]+)['"]\s*\)/gi) || [];
  loc.forEach((m) => {
    const u = (m.match(/['"]([^'"]+)['"]/) || [])[1];
    if (u) add(u);
  });
  const href = html.match(/location\.href\s*=\s*['"]([^'"]+)['"]/gi) || [];
  href.forEach((m) => {
    const u = (m.match(/['"]([^'"]+)['"]/) || [])[1];
    if (u) add(u);
  });

  // نرتّب: الروابط اللي فيها playerv / hard أولاً
  const uniq = [...new Set(out)];
  const prio = (u) => (/playerv/i.test(u) ? 0 : /\/hard\//i.test(u) ? 1 : /kora-live|sirtv|siiir|sir-tv/i.test(u) ? 2 : 3);
  uniq.sort((a, b) => prio(a) - prio(b));
  return uniq;
}

async function fetchPage(url, referer) {
  const headers = {
    'User-Agent': UA,
    'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language': 'ar,en;q=0.9',
  };
  if (referer) headers['Referer'] = referer;
  const r = await fetch(url, { headers, redirect: 'follow', signal: AbortSignal.timeout(20000) });
  const text = await r.text();
  return { status: r.status, text, url: r.url || url };
}

async function resolveSources(startUrl, matchId) {
  const chain = [];
  const seen = new Set();
  let cur = startUrl;

  for (let hop = 0; hop < 8; hop++) {
    if (!cur || seen.has(cur)) break;
    seen.add(cur);
    let p;
    try { p = await fetchPage(cur, chain[chain.length - 1]); }
    catch (e) { chain.push(cur + '  ✗ ' + e.message); break; }
    chain.push(p.url);

    const isPlayer = /player/i.test(p.url) ||
      /tablinks|tabsConfig|albaplayer|data-mobile-url|data-mobile-path|data-path=/i.test(p.text);

    if (isPlayer) {
      const src = extractSources(p.text, p.url);
      if (src.length) return { ok: true, pageUrl: p.url, sources: src, chain };
    }

    const next = candidates(p.text, p.url, matchId).filter((u) => !seen.has(u));
    if (!next.length) break;
    cur = next[0];
  }
  return { ok: false, pageUrl: cur, sources: [], chain };
}

/* ------------------------------------------------------------------ *
 *  صفحة المشغّل النظيف
 * ------------------------------------------------------------------ */
function esc(s) {
  return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function renderPlayer(info, originalUrl) {
  const sources = info.sources.map((s, i) => ({
    url: '/proxy?u=' + encodeURIComponent(s.url),
    raw: s.url,
    label: (s.name || 'سيرفر ' + (i + 1)) + (s.mobile ? ' · موبايل' : ''),
  }));

  const opts = sources.map((s, i) => `<option value="${i}">${esc(s.label)}</option>`).join('');

  return `<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Clean Player</title>
<style>
  *{box-sizing:border-box}
  html,body{margin:0;height:100%;background:#0b0b16;color:#eee;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Tahoma,sans-serif}
  .bar{display:flex;gap:10px;align-items:center;padding:10px 14px;background:#14142a;border-bottom:1px solid #26264a;flex-wrap:wrap}
  .brand{font-weight:800;color:#8b5cf6}
  select{background:#1d1d3a;color:#fff;border:1px solid #33335c;border-radius:8px;padding:6px 10px;font-size:14px}
  .bar a{color:#9aa;font-size:12px;text-decoration:none;margin-inline-start:auto}
  .wrap{height:calc(100% - 52px);display:flex;align-items:center;justify-content:center;background:#000}
  video{width:100%;height:100%;max-height:100%;background:#000}
  #msg{position:fixed;inset:auto 0 0 0;padding:10px;text-align:center;font-size:13px;color:#f88;background:#1a0f16;display:none}
</style>
</head>
<body>
<div class="bar">
  <span class="brand">Clean Player ✓</span>
  <select id="src">${opts}</select>
  <a href="${esc(originalUrl)}" target="_blank" rel="noopener">الصفحة الأصلية</a>
</div>
<div class="wrap"><video id="v" controls autoplay playsinline></video></div>
<div id="msg"></div>
<script src="https://cdn.jsdelivr.net/npm/hls.js@1/dist/hls.min.js"></script>
<script>
var SOURCES = ${JSON.stringify(sources)};
var v = document.getElementById('v');
var sel = document.getElementById('src');
var msg = document.getElementById('msg');
var hls = null, curIdx = -1, triedProxy = false;

function say(t){ if(!t){ msg.style.display='none'; return; } msg.textContent=t; msg.style.display='block'; }

function load(idx, useProxy){
  curIdx = idx;
  var s = SOURCES[idx];
  if(!s) return;
  triedProxy = !!useProxy;
  say('');
  if(hls){ hls.destroy(); hls = null; }
  var url = useProxy ? s.url : s.raw;
  if(window.Hls && Hls.isSupported()){
    hls = new Hls({lowLatencyMode:true});
    hls.loadSource(url);
    hls.attachMedia(v);
    hls.on(Hls.Events.MANIFEST_PARSED, function(){ v.play().catch(function(){}); });
    hls.on(Hls.Events.ERROR, function(_, d){
      if(d && d.fatal){
        if(!triedProxy){ load(idx, true); return; }
        if(idx + 1 < SOURCES.length){ load(idx + 1, false); return; }
        say('تعذّر تشغيل البث — جرّب تحديث الصفحة أو الرابط الأصلي.');
      }
    });
  } else {
    v.src = url;
    v.play().catch(function(){});
  }
}

sel.addEventListener('change', function(){ load(parseInt(sel.value, 10) || 0, false); });
if(SOURCES.length) load(0, false); else say('ما لقيت مصدر بث بهذه الصفحة.');
</script>
</body>
</html>`;
}

function renderError(info, startUrl) {
  const list = (info.chain || []).map((c, i) => `<li>${i + 1}. ${esc(c)}</li>`).join('');
  return `<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Clean Player</title>
<style>body{background:#0b0b16;color:#eee;font-family:sans-serif;padding:20px;line-height:1.7}
a{color:#8b5cf6}code{font-size:12px;color:#9aa}li{word-break:break-all;font-size:12px;color:#9aa}</style></head>
<body><h3>ما لقيت مصدر بث بهذه الصفحة</h3>
<p>الرابط اللي جربته: <code>${esc(startUrl)}</code></p>
<p>جربت هذه الصفحات:</p><ol>${list}</ol>
<p>تأكد إن المباراة لسا مباشرة (بعض المباريات المنتهية تحذف المشغّل).</p>
<p><a href="/">رجوع</a></p></body></html>`;
}

function renderForm() {
  return `<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Clean Player</title>
<style>body{background:#0b0b16;color:#eee;font-family:sans-serif;padding:24px;max-width:640px;margin:auto}
input{width:100%;padding:12px;border-radius:10px;border:1px solid #33335c;background:#1d1d3a;color:#fff;font-size:15px;margin:10px 0}
button{padding:12px 22px;border:0;border-radius:10px;background:linear-gradient(135deg,#7c3aed,#ec4899);color:#fff;font-size:15px;font-weight:700}
small{color:#889}</style></head>
<body>
<h2>Clean Player 🎯</h2>
<p>الصق رابط المباراة (أو رابط المشغّل، أو رقم المباراة فقط):</p>
<form method="get" action="/watch">
  <input name="u" placeholder="https://.../playerv5.php?match=123  أو  https://...?m=123">
  <button type="submit">تشغيل</button>
</form>
<p><small>أو مباشرة: <a style="color:#8b5cf6" href="/watch?m=123456">/watch?m=رقم_المباراة</a></small></p>
</body></html>`;
}

/* ------------------------------------------------------------------ *
 *  بروكسي HLS (يضيف Referer عند اللزوم ويصلّح الروابط النسبية)
 * ------------------------------------------------------------------ */
async function handleProxy(req, res, q) {
  const target = q.get('u');
  if (!target || !/^https?:\/\//i.test(target)) { res.writeHead(400); return res.end('bad url'); }
  const referer = q.get('r') || 'https://912acsss8af382.siiir.online/';
  try {
    const headers = { 'User-Agent': UA, 'Referer': referer, 'Origin': new URL(referer).origin };
    const r = await fetch(target, { headers, signal: AbortSignal.timeout(25000) });
    const ct = r.headers.get('content-type') || '';
    const isM3u8 = /mpegurl/i.test(ct) || /\.m3u8/i.test(target.split('?')[0]);

    const base = new URL(target);
    const prox = (u) => '/proxy?u=' + encodeURIComponent(new URL(u, base).href) + '&r=' + encodeURIComponent(referer);

    res.writeHead(r.status, {
      'Content-Type': ct || (isM3u8 ? 'application/vnd.apple.mpegurl' : 'application/octet-stream'),
      'Access-Control-Allow-Origin': '*',
      'Cache-Control': 'no-cache',
    });

    if (isM3u8) {
      let text = await r.text();
      text = text.split(/\r?\n/).map((line) => {
        const s = line.trim();
        if (!s) return line;
        if (s.startsWith('#')) {
          return line.replace(/URI="([^"]+)"/g, (_, u) => 'URI="' + prox(u) + '"');
        }
        return prox(s);
      }).join('\n');
      return res.end(text);
    }
    return res.end(Buffer.from(await r.arrayBuffer()));
  } catch (e) {
    res.writeHead(502, { 'Content-Type': 'text/plain; charset=utf-8' });
    res.end('proxy error: ' + e.message);
  }
}

/* ------------------------------------------------------------------ *
 *  السيرفر
 * ------------------------------------------------------------------ */
function send(res, code, type, body) {
  res.writeHead(code, { 'Content-Type': type, 'Access-Control-Allow-Origin': '*' });
  res.end(body);
}

const server = http.createServer(async (req, res) => {
  const u0 = new URL(req.url, 'http://' + (req.headers.host || 'localhost'));
  const path = u0.pathname;
  const q = u0.searchParams;

  if (path === '/proxy') return handleProxy(req, res, q);

  if (path === '/api/streams') {
    const rawInput = q.get('u') || q.get('url') || q.get('m') || q.get('match') || '';
    if (!rawInput) return send(res, 400, 'application/json', JSON.stringify({ ok: false, error: 'missing ?u= or ?m=' }));
    const isId = /^[A-Za-z0-9_-]+$/.test(rawInput) && !/^https?:/.test(rawInput);
    const startUrl = isId ? MATCH_ORIGIN + encodeURIComponent(rawInput) : rawInput;
    const info = await resolveSources(startUrl, isId ? rawInput : (q.get('match') || ''));
    return send(res, 200, 'application/json; charset=utf-8', JSON.stringify({ ok: info.ok, pageUrl: info.pageUrl, chain: info.chain, sources: info.sources }, null, 2));
  }

  if (path === '/watch') {
    const rawInput = q.get('u') || q.get('url') || q.get('m') || q.get('match') || '';
    if (!rawInput) return send(res, 400, 'text/html; charset=utf-8', renderForm());
    const isId = /^[A-Za-z0-9_-]+$/.test(rawInput) && !/^https?:/.test(rawInput);
    const startUrl = isId ? MATCH_ORIGIN + encodeURIComponent(rawInput) : rawInput;
    const info = await resolveSources(startUrl, isId ? rawInput : (q.get('match') || ''));
    if (!info.ok) return send(res, 404, 'text/html; charset=utf-8', renderError(info, startUrl));
    return send(res, 200, 'text/html; charset=utf-8', renderPlayer(info, info.pageUrl));
  }

  if (path === '/' || path === '/index.html') {
    return send(res, 200, 'text/html; charset=utf-8', renderForm());
  }

  return send(res, 404, 'text/plain', 'Not found');
});

server.listen(PORT, () => {
  console.log('Clean Player running → http://localhost:' + PORT);
  console.log('استخدم:  /watch?u=<رابط المباراة أو المشغّل>   أو   /watch?m=<رقم المباراة>');
});
