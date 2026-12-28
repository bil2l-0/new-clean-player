<?php
/**
 * Clean Player — نسخة PHP للاستضافة المشتركة
 * ارفع index.php إلى موقعك وافتحه.
 *
 * تدعم بنية SirTV الحالية (data-url / data-mobile-url)
 * والبنية القديمة (data-path / data-mobile-path)
 * + blob المشفّر XOR (tabsConfig).
 */

$UA = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
$MATCH_ORIGIN = 'https://siretv.kora-live.app/?m=';

/* ------------------------------------------------------------------ */

function normUrl($u) {
    $u = html_entity_decode(trim((string)$u), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $u = str_replace(['\\/', '\\u0026', '\\u003d'], ['/', '&', '='], $u);
    $u = trim($u);
    if (strpos($u, '//') === 0) $u = 'https:' . $u;
    return $u;
}

function absUrl($u, $base) {
    $u = normUrl($u);
    if (preg_match('#^https?://#i', $u)) return $u;
    $b = parse_url($base);
    if (!$b || empty($b['host'])) return $u;
    $scheme = $b['scheme'] ?? 'https';
    if (strpos($u, '//') === 0) return $scheme . ':' . $u;
    if (strpos($u, '/') === 0) return $scheme . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '') . $u;
    $path = $b['path'] ?? '/';
    $dir = substr($path, 0, strrpos($path, '/') + 1);
    return $scheme . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '') . $dir . $u;
}

function parseAttrs($tag) {
    $out = [];
    if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $val = $m[3] !== '' ? $m[3] : ($m[4] !== '' ? $m[4] : ($m[5] ?? ''));
            $out[strtolower($m[1])] = normUrl($val);
        }
    }
    return $out;
}

function looksStream($u) {
    return (bool)preg_match('/\.m3u8|m3u8|playlist|chunklist|\/hls\/|brightcove|\.mpd/i', (string)$u);
}

function extractSources($html, $pageUrl) {
    $out = [];
    $seen = [];
    $push = function ($u, $name = '', $type = '', $mobile = false) use (&$out, &$seen, $pageUrl) {
        $u = normUrl($u);
        if ($u === '') return;
        if (!preg_match('#^https?://#i', $u)) $u = absUrl($u, $pageUrl);
        if (!preg_match('#^https?://#i', $u)) return;
        if (preg_match('/\.(css|js|png|jpe?g|gif|svg|ico|woff2?)(\?|#|$)/i', $u)) return;
        if (isset($seen[$u])) return;
        $seen[$u] = true;
        $out[] = ['url' => $u, 'name' => trim($name), 'type' => trim($type), 'mobile' => (bool)$mobile];
    };

    $DESKTOP = ['data-url','data-path','data-src','data-stream','data-hls','data-link','data-file','data-video','data-play','data-play-url','data-src-hls','data-m3u8','data-desktop-url','data-url-desktop','data-desktop-path'];
    $MOBILE  = ['data-mobile-url','data-mobile-path','data-mobile-src','data-mobile-link','data-mobile-stream','data-mobile-hls','data-mobile-file','data-mobile-video','data-mob-url','data-mob-path','data-m-url'];

    // 1) وسوم فيها data-*
    if (preg_match_all('/<[a-z][^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE)) {
        foreach ($tags[0] as $t) {
            $tag = $t[0];
            if (strlen($tag) > 6000) continue;
            $a = parseAttrs($tag);
            $after = substr($html, $t[1] + strlen($tag), 120);
            $after = preg_replace('/<[^>]*>[\s\S]*$/', '', $after);
            $label = (strlen(trim($after)) && strlen(trim($after)) <= 40) ? trim($after) : '';
            $name = $a['data-name'] ?? $a['data-title'] ?? $a['data-quality'] ?? $a['data-label'] ?? $a['title'] ?? $label;
            $type = $a['data-type'] ?? '';
            $isTab = isset($a['data-type']) || preg_match('/tablinks|player|server|quality/i', $a['class'] ?? '');

            foreach ($DESKTOP as $k) if (isset($a[$k]) && $a[$k] !== '' && ($isTab || looksStream($a[$k]))) $push($a[$k], $name, $type, false);
            foreach ($MOBILE as $k)  if (isset($a[$k]) && $a[$k] !== '' && ($isTab || looksStream($a[$k]))) $push($a[$k], $name, $type, true);
            foreach ($a as $k => $v) {
                if (strpos($k, 'data-') !== 0) continue;
                if (in_array($k, $DESKTOP, true) || in_array($k, $MOBILE, true)) continue;
                if (preg_match('/\.m3u8/i', $v)) $push($v, $name, $type, (bool)preg_match('/mob|mobile/i', $k));
            }
        }
    }

    // 2) blob مشفّر XOR → tabsConfig
    if (preg_match_all('/<script[^>]*>([\s\S]*?)<\/script>/i', $html, $scripts)) {
        foreach ($scripts[1] as $code) {
            if (!preg_match('/_0x\s*=\s*["\']([A-Za-z0-9+\/=]{40,})["\']/', $code, $bm)) continue;
            if (!preg_match('/(?:var\s+)?(?:k|key|_k)\s*=\s*["\']([^"\']{1,64})["\']/', $code, $km)) continue;
            $raw = base64_decode($bm[1]);
            if ($raw === false) continue;
            $key = $km[1];
            $dec = '';
            $kl = strlen($key);
            for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
                $dec .= chr(ord($raw[$i]) ^ ord($key[$i % $kl]));
            }
            $json = json_decode($dec, true);
            if (!$json) continue;
            $walk = function ($o) use (&$walk, $push) {
                if (is_array($o)) {
                    foreach ($o as $v) $walk($v);
                    return;
                }
                if (!is_array($o)) return;
                $u  = $o['url'] ?? $o['path'] ?? $o['link'] ?? $o['stream'] ?? $o['src'] ?? null;
                $mu = $o['mobile_url'] ?? $o['mobileUrl'] ?? $o['mobile_path'] ?? $o['mobilePath'] ?? $o['murl'] ?? null;
                $nm = $o['name'] ?? $o['title'] ?? $o['label'] ?? $o['quality'] ?? '';
                $ty = $o['type'] ?? '';
                if (is_string($u) && preg_match('#^(https?:)?/#', $u)) $push($u, $nm, $ty, false);
                if (is_string($mu) && preg_match('#^(https?:)?/#', $mu)) $push($mu, $nm, $ty, true);
                foreach ($o as $v) $walk($v);
            };
            $walk($json);
        }
    }

    // 3) روابط m3u8 ظاهرة
    if (preg_match_all('/https?:(?:\\\\?\/){2}[^\s"\'<>]{5,700}?\.m3u8(?:\?[^\s"\'<>]*)?/i', $html, $raws)) {
        foreach ($raws[0] as $u) $push($u);
    }

    usort($out, function ($a, $b) { return (looksStream($b['url']) ? 1 : 0) - (looksStream($a['url']) ? 1 : 0); });
    return $out;
}

function candidates($html, $baseUrl, $matchId) {
    $out = [];
    $add = function ($u) use (&$out, $baseUrl) {
        if (!$u) return;
        $full = absUrl($u, $baseUrl);
        if (preg_match('#^https?://#i', $full)) $out[] = $full;
    };

    // 1) صفحة المباراة: PLAYER_HOST + /hard/<prefix> + pid + .html?match=
    if (preg_match('/PLAYER_HOST\s*=\s*["\']([^"\']+)["\']/', $html, $h) &&
        preg_match('/\/hard\/([A-Za-z0-9]+)/', $html, $p)) {
        $pid = '';
        if (preg_match('/\bpid\s*=\s*["\']([A-Za-z0-9]+)["\']/', $html, $pd)) $pid = $pd[1];
        $add('https://' . $h[1] . '/hard/' . $p[1] . $pid . '.html' . ($matchId ? '?match=' . $matchId : ''));
    }

    // 2) APP_PLAYER
    if (preg_match('/APP_PLAYER\s*=\s*["\']([^"\']+)["\']/', $html, $ap) && stripos($ap[1], 'playerv') !== false) {
        $add(str_replace('{m}', rawurlencode((string)$matchId), $ap[1]));
    }

    // 3) window.__playerSrc = '...' + encodeURIComponent(m) + '...'
    if (preg_match('/__playerSrc\s*=\s*([^;\n]+)/', $html, $ps)) {
        preg_match_all('/\'([^\']*)\'|"([^"]*)"/', $ps[1], $lm, PREG_SET_ORDER);
        $lits = [];
        foreach ($lm as $m) $lits[] = ($m[1] !== '' ? $m[1] : ($m[2] ?? ''));
        if ($lits) {
            $full = $lits[0];
            if (count($lits) > 1) $full .= (string)$matchId . implode('', array_slice($lits, 1));
            if (preg_match('/playerv|player/i', $full)) $add($full);
        }
    }

    // 4) روابط playervX.php
    if (preg_match_all('/(?:https?:)?\/\/[^\s"\'<>]*playerv[a-z0-9]*\.php[^\s"\'<>]*/i', $html, $m)) foreach ($m[0] as $u) $add($u);
    if (preg_match_all('/playerv[a-z0-9]*\.php\?[^\s"\'<>]+/i', $html, $m)) foreach ($m[0] as $u) $add($u);

    // 5) iframe / src / href فيها player
    if (preg_match_all('/(?:src|href)\s*=\s*["\']([^"\']*player[^"\']*)["\']/i', $html, $m)) foreach ($m[1] as $u) $add($u);

    // 6) meta refresh
    if (preg_match_all('/<meta[^>]*>/i', $html, $m)) {
        foreach ($m[0] as $tag) {
            if (stripos($tag, 'refresh') === false) continue;
            if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $tag, $c) && preg_match('/url\s*=\s*([^;\'"]+)/i', $c[1], $u)) {
                $add(trim($u[1]));
            }
        }
    }

    // 7) location.replace / location.href
    if (preg_match_all('/location\.(?:replace|assign)\(\s*[\'"]([^\'"]+)[\'"]\s*\)/i', $html, $m)) foreach ($m[1] as $u) $add($u);
    if (preg_match_all('/location\.href\s*=\s*[\'"]([^\'"]+)[\'"]/i', $html, $m)) foreach ($m[1] as $u) $add($u);

    $out = array_values(array_unique($out));
    usort($out, function ($a, $b) {
        $p = function ($u) { return preg_match('/playerv/i', $u) ? 0 : (preg_match('/\/hard\//i', $u) ? 1 : (preg_match('/kora-live|sirtv|siiir|sir-tv/i', $u) ? 2 : 3)); };
        return $p($a) - $p($b);
    });
    return $out;
}

function outboundProxy() {
    foreach (['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy'] as $k) {
        $v = getenv($k);
        if ($v) return trim($v);
    }
    return '';
}

function httpGet($url, $referer, $UA, $timeout = 20) {
    $headers = ['Accept: text/html,application/xhtml+xml,*/*;q=0.8', 'Accept-Language: ar,en;q=0.9'];
    if ($referer) $headers[] = 'Referer: ' . $referer;
    $proxy = outboundProxy();

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => $UA,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($proxy) $opts[CURLOPT_PROXY] = $proxy;
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $res = [
            'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'url' => curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url,
            'contentType' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
            'body' => $body === false ? '' : $body,
            'err' => $body === false ? (curl_error($ch) ?: 'curl error') : '',
        ];
        curl_close($ch);
        return $res;
    }

    // بديل بدون curl: file_get_contents + متابعة التحويلات يدوياً
    $cur = $url;
    $lastErr = '';
    for ($i = 0; $i < 8; $i++) {
        $httpOpts = [
            'method' => 'GET',
            'header' => implode("\r\n", $headers),
            'user_agent' => $UA,
            'timeout' => $timeout,
            'follow_location' => 0,
            'ignore_errors' => true,
        ];
        if ($proxy) {
            $httpOpts['proxy'] = preg_replace('#^https?://#i', 'tcp://', $proxy);
            $httpOpts['request_fulluri'] = true;
        }
        $ctx = stream_context_create([
            'http' => $httpOpts,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($cur, false, $ctx);
        $respHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?: [])
            : (isset($http_response_header) ? $http_response_header : []);
        if ($body === false && empty($respHeaders)) { $lastErr = 'request failed'; break; }
        $status = 0; $loc = ''; $ct = '';
        foreach ($respHeaders as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $status = (int)$m[1];
            elseif (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
            elseif (stripos($h, 'Content-Type:') === 0) $ct = trim(substr($h, 13));
        }
        if ($status >= 300 && $status < 400 && $loc) { $cur = absUrl($loc, $cur); continue; }
        return ['status' => $status, 'url' => $cur, 'contentType' => $ct, 'body' => $body === false ? '' : $body, 'err' => ''];
    }
    return ['status' => 0, 'url' => $cur, 'contentType' => '', 'body' => '', 'err' => $lastErr ?: 'too many redirects'];
}

function fetchPage($url, $referer, $UA) {
    $r = httpGet($url, $referer, $UA, 20);
    return ['text' => $r['body'], 'url' => $r['url'], 'err' => $r['err'], 'status' => $r['status']];
}

function resolveSources($startUrl, $matchId, $UA) {
    $chain = [];
    $seen = [];
    $cur = $startUrl;
    for ($hop = 0; $hop < 8; $hop++) {
        if (!$cur || isset($seen[$cur])) break;
        $seen[$cur] = true;
        $p = fetchPage($cur, end($chain) ?: '', $UA);
        $chain[] = $p['err'] ? ($cur . '  ✗ ' . $p['err']) : $p['url'];
        if ($p['err'] || $p['text'] === '') break;

        $isPlayer = (bool)preg_match('/player/i', $p['url']) ||
                    (bool)preg_match('/tablinks|tabsConfig|albaplayer|data-mobile-url|data-mobile-path|data-path=/i', $p['text']);

        if ($isPlayer) {
            $src = extractSources($p['text'], $p['url']);
            if ($src) return ['ok' => true, 'pageUrl' => $p['url'], 'sources' => $src, 'chain' => $chain];
        }

        $next = candidates($p['text'], $p['url'], $matchId);
        $next = array_values(array_filter($next, function ($u) use ($seen) { return !isset($seen[$u]); }));
        if (!$next) break;
        $cur = $next[0];
    }
    return ['ok' => false, 'pageUrl' => $cur, 'sources' => [], 'chain' => $chain];
}

/* ------------------------------------------------------------------ *
 *  بروكسي HLS
 * ------------------------------------------------------------------ */
if (isset($_GET['proxy'])) {
    $target = $_GET['u'] ?? '';
    if (!preg_match('#^https?://#i', $target)) { http_response_code(400); exit('bad url'); }
    $referer = $_GET['r'] ?? 'https://912acsss8af382.siiir.online/';
    $r = httpGet($target, $referer, $UA, 25);
    if ($r['err'] || $r['body'] === '') { http_response_code(502); exit('proxy error'); }
    $body = $r['body'];
    $ct = $r['contentType'];
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: no-cache');
    $isM3u8 = stripos($ct, 'mpegurl') !== false || preg_match('/\.m3u8(\?|$)/i', $target);
    if (!$isM3u8) {
        header('Content-Type: ' . ($ct ?: 'application/octet-stream'));
        echo $body;
        exit;
    }
    header('Content-Type: application/vnd.apple.mpegurl');
    $base = $target;
    $prox = function ($u) use ($base, $referer) {
        return '?proxy=1&u=' . rawurlencode(absUrl($u, $base)) . '&r=' . rawurlencode($referer);
    };
    $lines = preg_split('/\r?\n/', $body);
    foreach ($lines as $line) {
        $s = trim($line);
        if ($s === '') { echo $line, "\n"; continue; }
        if ($s[0] === '#') {
            echo preg_replace_callback('/URI="([^"]+)"/', function ($m) use ($prox) { return 'URI="' . $prox($m[1]) . '"'; }, $line), "\n";
        } else {
            echo $prox($s), "\n";
        }
    }
    exit;
}

/* ------------------------------------------------------------------ *
 *  الصفحة
 * ------------------------------------------------------------------ */
function esc($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function renderPlayer($info, $self) {
    $sources = [];
    foreach ($info['sources'] as $i => $s) {
        $sources[] = [
            'url' => $self . '?proxy=1&u=' . rawurlencode($s['url']),
            'raw' => $s['url'],
            'label' => ($s['name'] !== '' ? $s['name'] : 'سيرفر ' . ($i + 1)) . ($s['mobile'] ? ' · موبايل' : ''),
        ];
    }
    $opts = '';
    foreach ($sources as $i => $s) $opts .= '<option value="' . $i . '">' . esc($s['label']) . '</option>';
    $json = json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $orig = esc($info['pageUrl']);

    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">',
         '<meta name="viewport" content="width=device-width,initial-scale=1"><title>Clean Player</title>',
         '<style>*{box-sizing:border-box}html,body{margin:0;height:100%;background:#0b0b16;color:#eee;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Tahoma,sans-serif}',
         '.bar{display:flex;gap:10px;align-items:center;padding:10px 14px;background:#14142a;border-bottom:1px solid #26264a;flex-wrap:wrap}',
         '.brand{font-weight:800;color:#8b5cf6}select{background:#1d1d3a;color:#fff;border:1px solid #33335c;border-radius:8px;padding:6px 10px;font-size:14px}',
         '.bar a{color:#9aa;font-size:12px;text-decoration:none;margin-inline-start:auto}',
         '.wrap{height:calc(100% - 52px);display:flex;align-items:center;justify-content:center;background:#000}',
         'video{width:100%;height:100%;background:#000}',
         '#msg{position:fixed;inset:auto 0 0 0;padding:10px;text-align:center;font-size:13px;color:#f88;background:#1a0f16;display:none}</style></head><body>',
         '<div class="bar"><span class="brand">Clean Player ✓</span><select id="src">', $opts, '</select>',
         '<a href="', $orig, '" target="_blank" rel="noopener">الصفحة الأصلية</a></div>',
         '<div class="wrap"><video id="v" controls autoplay playsinline></video></div><div id="msg"></div>',
         '<script src="https://cdn.jsdelivr.net/npm/hls.js@1/dist/hls.min.js"></script><script>',
         'var SOURCES = ', $json, ';',
         'var v=document.getElementById("v"),sel=document.getElementById("src"),msg=document.getElementById("msg"),hls=null,triedProxy=false;',
         'function say(t){if(!t){msg.style.display="none";return}msg.textContent=t;msg.style.display="block"}',
         'function load(idx,useProxy){var s=SOURCES[idx];if(!s)return;triedProxy=!!useProxy;say("");if(hls){hls.destroy();hls=null}',
         'var url=useProxy?s.url:s.raw;',
         'if(window.Hls&&Hls.isSupported()){hls=new Hls({lowLatencyMode:true});hls.loadSource(url);hls.attachMedia(v);',
         'hls.on(Hls.Events.MANIFEST_PARSED,function(){v.play().catch(function(){})});',
         'hls.on(Hls.Events.ERROR,function(_,d){if(d&&d.fatal){if(!triedProxy){load(idx,true);return}if(idx+1<SOURCES.length){load(idx+1,false);return}say("تعذّر تشغيل البث — جرّب تحديث الصفحة.")}})}',
         'else{v.src=url;v.play().catch(function(){})}}',
         'sel.addEventListener("change",function(){load(parseInt(sel.value,10)||0,false)});',
         'if(SOURCES.length)load(0,false);else say("ما لقيت مصدر بث بهذه الصفحة.");',
         '</script></body></html>';
}

function renderError($info, $startUrl) {
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
         '<title>Clean Player</title><style>body{background:#0b0b16;color:#eee;font-family:sans-serif;padding:20px;line-height:1.7}a{color:#8b5cf6}code{font-size:12px;color:#9aa}li{word-break:break-all;font-size:12px;color:#9aa}</style></head><body>',
         '<h3>ما لقيت مصدر بث بهذه الصفحة</h3><p>الرابط اللي جربته: <code>', esc($startUrl), '</code></p><p>جربت هذه الصفحات:</p><ol>';
    foreach ($info['chain'] as $c) echo '<li>', esc($c), '</li>';
    echo '</ol><p>تأكد إن المباراة لسا مباشرة.</p><p><a href="?">رجوع</a></p></body></html>';
}

function renderForm() {
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Clean Player</title>',
         '<style>body{background:#0b0b16;color:#eee;font-family:sans-serif;padding:24px;max-width:640px;margin:auto}',
         'input{width:100%;padding:12px;border-radius:10px;border:1px solid #33335c;background:#1d1d3a;color:#fff;font-size:15px;margin:10px 0}',
         'button{padding:12px 22px;border:0;border-radius:10px;background:linear-gradient(135deg,#7c3aed,#ec4899);color:#fff;font-size:15px;font-weight:700}</style></head><body>',
         '<h2>Clean Player 🎯</h2><p>الصق رابط المباراة (أو رابط المشغّل، أو رقم المباراة فقط):</p>',
         '<form method="get"><input name="u" placeholder="https://.../playerv5.php?match=123"><button type="submit">تشغيل</button></form></body></html>';
}

/* ------------------------------------------------------------------ *
 *  التوجيه
 * ------------------------------------------------------------------ */
$self = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
$input = $_GET['u'] ?? $_GET['url'] ?? $_GET['m'] ?? $_GET['match'] ?? '';

if ($input === '') {
    if (isset($_GET['api'])) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'error' => 'missing ?u= or ?m=']); exit; }
    renderForm();
    exit;
}

$isId = (bool)preg_match('/^[A-Za-z0-9_-]+$/', $input) && !preg_match('/^https?:/', $input);
$startUrl = $isId ? ($MATCH_ORIGIN . rawurlencode($input)) : $input;
$matchId = $isId ? $input : ($_GET['match'] ?? '');

$info = resolveSources($startUrl, $matchId, $UA);

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $info['ok'], 'pageUrl' => $info['pageUrl'], 'chain' => $info['chain'], 'sources' => $info['sources']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

if (!$info['ok']) {
    http_response_code(404);
    renderError($info, $startUrl);
    exit;
}
renderPlayer($info, $self);
