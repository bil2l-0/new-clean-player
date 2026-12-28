// ==UserScript==
// @name         Clean Player — SirTV (بدون إعلانات)
// @namespace    zaka-clean-player
// @version      2.1.0
// @description  مشغّل نظيف بدون إعلانات — يدعم بنية SirTV الجديدة (data-url / data-mobile-url) والقديمة (data-path / data-mobile-path)
// @match        *://*/*player*
// @run-at       document-start
// @grant        none
// ==/UserScript==

(function () {
  'use strict';

  /* ---------- 1) قفل النوافذ المنبثقة + انتحال UA تلفاز ذكي (يتخطى حِزم الإعلانات) ---------- */
  try {
    Object.defineProperty(window, 'open', { value: function () { return null; }, configurable: true });
  } catch (e) {}
  try {
    Object.defineProperty(window, 'alert', { value: function () {}, configurable: true });
  } catch (e) {}

  var TV_UA = 'Mozilla/5.0 (SMART-TV; Linux; Tizen 6.0) AppleWebKit/537.36 (KHTML, like Gecko) Version/6.0 TV Safari/537.36';
  try {
    Object.defineProperty(navigator, 'userAgent', { get: function () { return TV_UA; }, configurable: true });
  } catch (e) {}

  /* ---------- 2) استخراج مصادر البث ---------- */
  var DESKTOP = ['data-url', 'data-path', 'data-src', 'data-stream', 'data-hls', 'data-link', 'data-file',
    'data-video', 'data-play', 'data-play-url', 'data-src-hls', 'data-m3u8',
    'data-desktop-url', 'data-url-desktop', 'data-desktop-path'];
  var MOBILE = ['data-mobile-url', 'data-mobile-path', 'data-mobile-src', 'data-mobile-link',
    'data-mobile-stream', 'data-mobile-hls', 'data-mobile-file', 'data-mobile-video',
    'data-mob-url', 'data-mob-path', 'data-m-url'];

  function decodeEnt(s) {
    return String(s || '').replace(/&amp;/g, '&').replace(/&quot;/g, '"')
      .replace(/&#0?39;|&apos;/g, "'").replace(/&#x2f;/gi, '/').replace(/&#47;/g, '/');
  }
  function norm(u) {
    u = decodeEnt(u).trim().replace(/\\\//g, '/').replace(/\\u0026/gi, '&').replace(/\\u003d/gi, '=');
    if (u.indexOf('//') === 0) u = 'https:' + u;
    return u;
  }
  function looksStream(u) { return /\.m3u8|m3u8|playlist|chunklist|\/hls\/|brightcove|\.mpd/i.test(u || ''); }

  function parseAttrs(tag) {
    var a = {}, re = /([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("([^"]*)"|'([^']*)'|([^\s"'>]+))/g, m;
    while ((m = re.exec(tag))) {
      a[m[1].toLowerCase()] = norm(m[3] !== undefined ? m[3] : (m[4] !== undefined ? m[4] : m[5]));
    }
    return a;
  }

  function extract(html, pageUrl) {
    var out = [], seen = {};
    function push(u, name, type, mobile) {
      u = norm(u);
      if (!u) return;
      if (!/^https?:\/\//i.test(u)) { try { u = new URL(u, pageUrl).href; } catch (e) { return; } }
      if (/\.(css|js|png|jpe?g|gif|svg|ico|woff2?)(\?|#|$)/i.test(u)) return;
      if (seen[u]) return;
      seen[u] = 1;
      out.push({ url: u, name: (name || '').trim(), type: (type || '').trim(), mobile: !!mobile });
    }

    /* أ) الوسوم ذات data-* (البنية الحالية + القديمة) */
    var tagRe = /<[a-z][^>]*>/gi, t;
    while ((t = tagRe.exec(html))) {
      if (t[0].length > 6000) continue;
      var a = parseAttrs(t[0]);
      var after = html.slice(tagRe.lastIndex, tagRe.lastIndex + 120)
        .replace(/<[^>]*>[\s\S]*$/, '').replace(/\s+/g, ' ').trim();
      var label = (after && after.length <= 40) ? after : '';
      var name = a['data-name'] || a['data-title'] || a['data-quality'] || a['data-label'] || a['title'] || label;
      var type = a['data-type'] || '';
      var isTab = !!a['data-type'] || /tablinks|player|server|quality/i.test(a['class'] || '');

      for (var i = 0; i < DESKTOP.length; i++) {
        var k = DESKTOP[i];
        if (a[k] && (isTab || looksStream(a[k]))) push(a[k], name, type, false);
      }
      for (var j = 0; j < MOBILE.length; j++) {
        var km = MOBILE[j];
        if (a[km] && (isTab || looksStream(a[km]))) push(a[km], name, type, true);
      }
      for (var key in a) {
        if (key.indexOf('data-') !== 0) continue;
        if (DESKTOP.indexOf(key) >= 0 || MOBILE.indexOf(key) >= 0) continue;
        if (/\.m3u8/i.test(a[key])) push(a[key], name, type, /mob|mobile/i.test(key));
      }
    }

    /* ب) blob مشفّر XOR → tabsConfig */
    try {
      var scriptRe = /<script[^>]*>([\s\S]*?)<\/script>/gi, sm;
      while ((sm = scriptRe.exec(html))) {
        var code = sm[1];
        var bm = code.match(/_0x\s*=\s*["']([A-Za-z0-9+/=]{40,})["']/);
        if (!bm) continue;
        var km2 = code.match(/(?:var\s+)?(?:k|key|_k)\s*=\s*["']([^"']{1,64})["']/);
        if (!km2) continue;
        var raw = atob(bm[1]), keyS = km2[1], dec = '';
        for (var x = 0; x < raw.length; x++) {
          dec += String.fromCharCode(raw.charCodeAt(x) ^ keyS.charCodeAt(x % keyS.length));
        }
        var json;
        try { json = JSON.parse(dec); } catch (e) {
          try { json = JSON.parse(decodeURIComponent(escape(dec))); } catch (e2) { continue; }
        }
        (function walk(o) {
          if (Array.isArray(o)) { o.forEach(walk); return; }
          if (!o || typeof o !== 'object') return;
          var u = o.url || o.path || o.link || o.stream || o.src;
          var mu = o.mobile_url || o.mobileUrl || o.mobile_path || o.mobilePath || o.murl;
          var nm = o.name || o.title || o.label || o.quality || '';
          var ty = o.type || '';
          if (typeof u === 'string' && /^(https?:)?\//.test(u)) push(u, nm, ty, false);
          if (typeof mu === 'string' && /^(https?:)?\//.test(mu)) push(mu, nm, ty, true);
          for (var kk in o) walk(o[kk]);
        })(json);
      }
    } catch (e) {}

    /* ج) روابط m3u8 مباشرة */
    var rawm = html.match(/https?:(?:\\?\/){2}[^\s"'<>]{5,700}?\.m3u8(?:\?[^\s"'<>]*)?/gi) || [];
    rawm.forEach(function (u) { push(u, '', '', false); });

    out.sort(function (a, b) { return (looksStream(b.url) ? 1 : 0) - (looksStream(a.url) ? 1 : 0); });
    return out;
  }

  /* ---------- 3) الانتظار لحين ظهور المشغّل ثم استبدال الصفحة ---------- */
  var scanDone = false;
  var scanTimer = null;
  var scanObserver = null;
  var scanStarted = Date.now();

  function scanForSources() {
    if (scanDone || !document.documentElement) return;
    var srcs = [];
    try { srcs = extract(document.documentElement.outerHTML, location.href); } catch (e) {}
    if (srcs.length) {
      scanDone = true;
      if (scanTimer) clearInterval(scanTimer);
      if (scanObserver) scanObserver.disconnect();
      render(srcs);
      return;
    }
    // Keep watching dynamic player tabs/scripts, but stop after 60 seconds.
    if (Date.now() - scanStarted > 60000) {
      if (scanTimer) clearInterval(scanTimer);
      if (scanObserver) scanObserver.disconnect();
    }
  }

  scanTimer = setInterval(scanForSources, 500);
  var attachObserver = setInterval(function () {
    if (!document.documentElement) return;
    clearInterval(attachObserver);
    try {
      scanObserver = new MutationObserver(scanForSources);
      scanObserver.observe(document.documentElement, {
        subtree: true, childList: true, attributes: true,
        attributeFilter: ['data-url','data-mobile-url','data-path','data-mobile-path','src','href']
      });
    } catch (e) {}
    scanForSources();
  }, 100);

  function render(srcs) {
    var list = srcs.map(function (s, i) {
      return { url: s.url, label: (s.name || 'سيرفر ' + (i + 1)) + (s.mobile ? ' · موبايل' : '') };
    });
    var opts = list.map(function (s, i) { return '<option value="' + i + '">' + s.label.replace(/</g, '&lt;') + '</option>'; }).join('');
    var css = '*{box-sizing:border-box}html,body{margin:0;height:100%;background:#0b0b16;color:#eee;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Tahoma,sans-serif}' +
      '.bar{display:flex;gap:10px;align-items:center;padding:10px 14px;background:#14142a;border-bottom:1px solid #26264a;flex-wrap:wrap}' +
      '.brand{font-weight:800;color:#8b5cf6}select{background:#1d1d3a;color:#fff;border:1px solid #33335c;border-radius:8px;padding:6px 10px;font-size:14px}' +
      '.bar a{color:#9aa;font-size:12px;text-decoration:none;margin-inline-start:auto}' +
      '.wrap{height:calc(100% - 52px);display:flex;align-items:center;justify-content:center;background:#000}video{width:100%;height:100%;background:#000}' +
      '#msg{position:fixed;inset:auto 0 0 0;padding:10px;text-align:center;font-size:13px;color:#f88;background:#1a0f16;display:none}';

    document.documentElement.innerHTML =
      '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' +
      '<title>Clean Player ✓</title><style>' + css + '</style></head><body>' +
      '<div class="bar"><span class="brand">Clean Player ✓</span><select id="cp-src">' + opts + '</select>' +
      '<a href="' + location.href.replace(/"/g, '&quot;') + '" target="_blank" rel="noopener">الصفحة الأصلية</a></div>' +
      '<div class="wrap"><video id="cp-v" controls autoplay playsinline></video></div><div id="msg"></div></body>';

    var sc = document.createElement('script');
    sc.src = 'https://cdn.jsdelivr.net/npm/hls.js@1/dist/hls.min.js';
    sc.onload = function () { start(list); };
    sc.onerror = function () { fallbackNative(list); };
    document.head.appendChild(sc);
  }

  function start(list) {
    var v = document.getElementById('cp-v');
    var sel = document.getElementById('cp-src');
    var msg = document.getElementById('msg');
    var hls = null, cur = 0, seq = 0, watchdog = 0;

    function say(t) { if (!t) { msg.style.display = 'none'; return; } msg.textContent = t; msg.style.display = 'block'; }
    function clearWatch() { if (watchdog) { clearTimeout(watchdog); watchdog = 0; } }

    ['loadedmetadata', 'canplay', 'playing'].forEach(function (ev) {
      v.addEventListener(ev, function () { clearWatch(); });
    });

    function load(i) {
      var src = list[i];
      if (!src) return;
      cur = i;
      say('');
      var my = ++seq;
      clearWatch();
      if (hls) { try { hls.destroy(); } catch (e) {} hls = null; }
      try { v.pause(); } catch (e) {}

      function fail() {
        if (my !== seq) return;
        clearWatch();
        if (i + 1 < list.length) { load(i + 1); return; }
        say('تعذّر تشغيل البث — حدّث الصفحة أو افتح الرابط الأصلي.');
      }

      function nativePlay() {
        function cleanup() {
          try {
            v.removeEventListener('error', onErr);
            v.removeEventListener('loadedmetadata', onOk);
            v.removeEventListener('playing', onOk);
          } catch (e) {}
        }
        function onErr() { cleanup(); fail(); }
        function onOk() { cleanup(); }
        v.addEventListener('error', onErr);
        v.addEventListener('loadedmetadata', onOk);
        v.addEventListener('playing', onOk);
        try {
          v.src = src.url;
          v.load();
          var p = v.play();
          if (p && p.catch) p.catch(function () {});
        } catch (e) { cleanup(); fail(); }
      }

      if (window.Hls && Hls.isSupported()) {
        try {
          hls = new Hls({ lowLatencyMode: true });
          hls.loadSource(src.url);
          hls.attachMedia(v);
          hls.on(Hls.Events.MANIFEST_PARSED, function () { v.play().catch(function () {}); });
          hls.on(Hls.Events.ERROR, function (_, d) {
            if (!d || !d.fatal) return;
            fail();
          });
        } catch (e) { nativePlay(); }
      } else {
        nativePlay();
      }

      watchdog = setTimeout(function () {
        if (my !== seq) return;
        var started = (v.readyState >= 2) || (v.currentTime > 0.1);
        if (!started) fail();
      }, 10000);
    }

    sel.addEventListener('change', function () { load(parseInt(sel.value, 10) || 0); });
    load(0);
  }

  function fallbackNative(list) {
    var v = document.getElementById('cp-v');
    var sel = document.getElementById('cp-src');
    if (!v) return;
    var cur = 0;
    function play(i) {
      if (!list[i]) return;
      cur = i;
      try { v.pause(); } catch (e) {}
      v.src = list[i].url;
      try { v.load(); } catch (e) {}
      var p = v.play();
      if (p && p.catch) p.catch(function () {});
    }
    v.addEventListener('error', function () {
      if (cur + 1 < list.length) play(cur + 1);
    });
    sel.addEventListener('change', function () { play(parseInt(sel.value, 10) || 0); });
    play(0);
  }
})();
