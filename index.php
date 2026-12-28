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


function cpIsPublicIp($ip) {
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}
function cpAssertPublicUrl($url) {
    $p = parse_url((string)$url);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http','https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
        throw new RuntimeException('URL not allowed');
    }
    $host = strtolower(trim($p['host'], '[]'));
    if ($host === 'localhost' || substr($host, -10) === '.localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
        throw new RuntimeException('Private host blocked');
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (!cpIsPublicIp($host)) throw new RuntimeException('Private IP blocked');
        return true;
    }
    $ips = [];
    $a = @gethostbynamel($host);
    if (is_array($a)) $ips = array_merge($ips, $a);
    if (function_exists('dns_get_record')) {
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) foreach ($aaaa as $row) if (!empty($row['ipv6'])) $ips[] = $row['ipv6'];
    }
    if (!$ips) throw new RuntimeException('DNS lookup failed');
    foreach (array_unique($ips) as $ip) if (!cpIsPublicIp($ip)) throw new RuntimeException('Non-public DNS target blocked');
    return true;
}
function cpHlsAbsUrl($u, $base) {
    $raw = normUrl($u);
    $abs = absUrl($raw, $base);
    $isRelative = !preg_match('#^(?:[a-z][a-z0-9+.-]*:)?//#i', $raw) && !preg_match('#^https?://#i', $raw);
    if (!$isRelative) return $abs;
    $bq = parse_url($base, PHP_URL_QUERY) ?: '';
    $aq = parse_url($abs, PHP_URL_QUERY) ?: '';
    if ($bq === '') return $abs;
    $present = [];
    foreach (explode('&', $aq) as $part) {
        if ($part === '') continue;
        $key = explode('=', $part, 2)[0];
        $present[rawurldecode($key)] = true;
    }
    $inherit = [];
    foreach (explode('&', $bq) as $part) {
        if ($part === '') continue;
        $key = explode('=', $part, 2)[0];
        if (!isset($present[rawurldecode($key)])) $inherit[] = $part;
    }
    if (!$inherit) return $abs;
    $hash = strpos($abs, '#');
    $fragment = $hash === false ? '' : substr($abs, $hash);
    if ($hash !== false) $abs = substr($abs, 0, $hash);
    $sep = strpos($abs, '?') === false ? '?' : '&';
    return $abs . $sep . implode('&', $inherit) . $fragment;
}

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
    $host = $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if (strpos($u, '//') === 0) return $scheme . ':' . $u;
    if (strpos($u, '/') === 0) return $scheme . '://' . $host . $u;
    $path = $b['path'] ?? '/';
    // استعلام/جزء فقط: ?x=1 أو #frag
    if ($u !== '' && ($u[0] === '?' || $u[0] === '#')) return $scheme . '://' . $host . $path . $u;
    $dir = substr($path, 0, strrpos($path, '/') + 1);
    $full = $dir . $u;
    // تطبيع مقاطع ./ و ../
    $parts = [];
    foreach (explode('/', $full) as $seg) {
        if ($seg === '..') { if (count($parts) > 1) array_pop($parts); }
        elseif ($seg !== '.' && $seg !== '') $parts[] = $seg;
    }
    $norm = '/' . implode('/', $parts);
    if (strpos($full, '/', 1) !== false && substr($full, -1) === '/') $norm .= '/';
    return $scheme . '://' . $host . $norm;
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
                if (!is_array($o)) return;
                // json_decode(..., true) maps JSON objects to associative arrays and JSON lists to indexed arrays.
                if (function_exists('array_is_list') ? array_is_list($o) : (array_keys($o) === range(0, count($o) - 1))) {
                    foreach ($o as $v) $walk($v);
                    return;
                }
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

/** يراعي NO_PROXY حتى لا تمر طلبات المضيفات المحلية عبر بروكسي البيئة */
function proxyForUrl($url) {
    $p = outboundProxy();
    if ($p === '') return '';
    $np = (string)(getenv('NO_PROXY') ?: getenv('no_proxy') ?: '');
    $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
    if ($host !== '' && $np !== '') {
        foreach (preg_split('/\s*,\s*/', $np) as $item) {
            $item = strtolower(trim($item, " .\t\n"));
            if ($item === '') continue;
            if ($item === '*' || $host === $item || substr($host, -strlen($item) - 1) === '.' . $item) return '';
        }
    }
    return $p;
}

function httpGet($url, $referer, $UA, $timeout = 20, $extraHeaders = [], $method = 'GET', $accept = '*/*', $redirects = 0) {
    if ($redirects > 8) return ['status' => 0, 'url' => $url, 'contentType' => '', 'body' => '', 'err' => 'too many redirects', 'headers' => [], 'setCookie' => []];
    try { cpAssertPublicUrl($url); } catch (Throwable $e) { return ['status' => 0, 'url' => $url, 'contentType' => '', 'body' => '', 'err' => $e->getMessage(), 'headers' => [], 'setCookie' => []]; }
    $headers = ['Accept: ' . $accept, 'Accept-Language: ar,en;q=0.9'];
    $initialOrigin = originOfUrl($url);
    if ($referer) {
        $headers[] = 'Referer: ' . $referer;
        $o = originOfUrl($referer);
        if ($o) $headers[] = 'Origin: ' . $o;
    }
    foreach ($extraHeaders as $h) $headers[] = $h;
    $proxy = proxyForUrl($url);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $respHeaders = [];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => $UA,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING => '',
        ];
        if ($method === 'HEAD') $opts[CURLOPT_NOBODY] = true;
        if ($proxy) $opts[CURLOPT_PROXY] = $proxy;
        $opts[CURLOPT_HEADERFUNCTION] = function ($ch, $line) use (&$respHeaders) {
            $len = strlen($line);
            if (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))][] = trim($v);
            }
            return $len;
        };
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $res = [
            'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'url' => curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url,
            'contentType' => (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
            'body' => $body === false ? '' : $body,
            'err' => $body === false ? (curl_error($ch) ?: 'curl error') : '',
            'headers' => $respHeaders,
            'setCookie' => $respHeaders['set-cookie'] ?? [],
        ];
        curl_close($ch);
        if ($res['status'] >= 300 && $res['status'] < 400 && !empty($respHeaders['location'][0])) {
            $next = absUrl($respHeaders['location'][0], $url);
            $nextHeaders = $extraHeaders;
            if (originOfUrl($next) !== $initialOrigin) {
                $nextHeaders = array_values(array_filter($nextHeaders, function ($h) { return stripos($h, 'Cookie:') !== 0; }));
            }
            return httpGet($next, $referer, $UA, $timeout, $nextHeaders, $method, $accept, $redirects + 1);
        }
        return $res;
    }

    // بديل بدون curl: file_get_contents + متابعة التحويلات يدوياً
    $cur = $url;
    $lastErr = '';
    for ($i = 0; $i < 8; $i++) {
        $httpOpts = [
            'method' => $method,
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
        $status = 0; $loc = ''; $ct = ''; $hdr = [];
        foreach ($respHeaders as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $status = (int)$m[1];
            elseif (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
            else {
                if (strpos($h, ':') !== false) {
                    [$k, $v] = explode(':', $h, 2);
                    $hdr[strtolower(trim($k))][] = trim($v);
                }
            }
        }
        $ct = $hdr['content-type'][0] ?? '';
        if ($status >= 300 && $status < 400 && $loc) {
            $cur = absUrl($loc, $cur);
            try { cpAssertPublicUrl($cur); } catch (Throwable $e) { return ['status'=>0,'url'=>$cur,'contentType'=>'','body'=>'','err'=>$e->getMessage(),'headers'=>[],'setCookie'=>[]]; }
            if (originOfUrl($cur) !== $initialOrigin) $headers = array_values(array_filter($headers, function ($h) { return stripos($h, 'Cookie:') !== 0; }));
            continue;
        }
        return [
            'status' => $status, 'url' => $cur, 'contentType' => $ct,
            'body' => $body === false ? '' : $body, 'err' => '',
            'headers' => $hdr, 'setCookie' => $hdr['set-cookie'] ?? [],
        ];
    }
    return ['status' => 0, 'url' => $cur, 'contentType' => '', 'body' => '', 'err' => $lastErr ?: 'too many redirects', 'headers' => [], 'setCookie' => []];
}

function originOfUrl($u) {
    $p = parse_url($u);
    if (empty($p['host'])) return '';
    return (($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
}

function fetchPage($url, $referer, $UA) {
    $st = cpStateLoad();
    $host = parse_url($url, PHP_URL_HOST) ?: '';
    $extra = [];
    $ck = (string)($st['cookies'][$host] ?? '');
    if ($ck !== '') $extra[] = 'Cookie: ' . $ck;
    $r = httpGet($url, $referer, $UA, 20, $extra, 'GET', 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8');
    if ($host !== '') {
        cpAbsorbCookies($host, $st, $r['setCookie'] ?? []);
        cpStateSave($st);
    }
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
 *  بروكسي HLS — v3
 *  أنماط Referer تلقائية (رابط الصفحة → أصل المضيف → بدون) + كوكيز + Range
 * ------------------------------------------------------------------ */
function cpStateFile() {
    $dir = sys_get_temp_dir();
    if (!$dir || !is_dir($dir) || !is_writable($dir)) $dir = __DIR__;
    return rtrim($dir, '/') . '/.clean-player-state.json';
}

function cpStateLoad() {
    $j = @json_decode((string)@file_get_contents(cpStateFile()), true);
    if (!is_array($j)) return ['policy' => [], 'cookies' => []];
    return ['policy' => (array)($j['policy'] ?? []), 'cookies' => (array)($j['cookies'] ?? [])];
}

function cpStateSave($st) {
    if (count($st['policy']) > 200) $st['policy'] = array_slice($st['policy'], -100, null, true);
    if (count($st['cookies']) > 200) $st['cookies'] = array_slice($st['cookies'], -100, null, true);
    @file_put_contents(cpStateFile(), json_encode($st), LOCK_EX);
}

function cpRefFor($mode, $target, $pageRef) {
    if ($mode === 'page') return (string)$pageRef;
    if ($mode === 'self') return originOfUrl($target) . '/';
    return '';
}

function cpAbsorbCookies($host, &$st, $setCookies) {
    if (!$setCookies) return;
    $jar = [];
    foreach (explode(';', (string)($st['cookies'][$host] ?? '')) as $kv) {
        if (strpos($kv, '=') !== false) {
            [$k, $v] = explode('=', trim($kv), 2);
            if ($k !== '') $jar[$k] = $v;
        }
    }
    foreach ($setCookies as $sc) {
        $first = explode(';', (string)$sc)[0];
        if (strpos($first, '=') !== false) {
            [$k, $v] = explode('=', trim($first), 2);
            if ($k !== '') $jar[$k] = $v;
        }
    }
    $parts = [];
    foreach (array_slice($jar, -30, null, true) as $k => $v) $parts[] = $k . '=' . $v;
    $st['cookies'][$host] = implode('; ', $parts);
}

function upstreamFetch($target, $pageRef, $UA, $range = '', $method = 'GET', $timeout = 25) {
    $host = parse_url($target, PHP_URL_HOST) ?: '';
    $st = cpStateLoad();
    $all = ['page', 'self', 'none'];
    $order = $all;
    $known = $st['policy'][$host] ?? '';
    if ($known && in_array($known, $all, true)) $order = array_merge([$known], array_values(array_diff($all, [$known])));

    $last = null; $lastMode = '';
    foreach ($order as $mode) {
        $ref = cpRefFor($mode, $target, $pageRef);
        $extra = [];
        if ($range !== '') $extra[] = 'Range: ' . $range;
        $ck = (string)($st['cookies'][$host] ?? '');
        if ($ck !== '') $extra[] = 'Cookie: ' . $ck;

        $r = httpGet($target, $ref, $UA, $timeout, $extra, $method);
        cpAbsorbCookies($host, $st, $r['setCookie'] ?? []);

        $okBody = ($method === 'HEAD') || ($r['body'] !== '');
        if (!$r['err'] && $r['status'] >= 200 && $r['status'] < 400 && $okBody) {
            $st['policy'][$host] = $mode;
            cpStateSave($st);
            $r['mode'] = $mode;
            return $r;
        }
        $last = $r; $lastMode = $mode;
        if ($r['err'] || !in_array($r['status'], [400, 401, 403, 451], true)) break;
    }

    if (!$last) {
        return ['status' => 0, 'url' => $target, 'contentType' => '', 'body' => '', 'err' => 'upstream failed', 'headers' => [], 'setCookie' => [], 'mode' => ''];
    }
    $last['mode'] = $lastMode;
    return $last;
}

function rewritePlaylist($text, $base, $prox) {
    $out = [];
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $s = trim($line);
        if ($s === '') { $out[] = $line; continue; }
        if ($s[0] === '#') {
            $line = preg_replace_callback('/URI="([^"]+)"/', function ($m) use ($prox) { return 'URI="' . $prox($m[1]) . '"'; }, $line);
            $line = preg_replace_callback("/URI='([^']+)'/", function ($m) use ($prox) { return "URI='" . $prox($m[1]) . "'"; }, $line);
            $out[] = $line;
        } else {
            $out[] = $prox($s);
        }
    }
    return implode("\n", $out);
}

if (isset($_GET['proxy'])) {
    while (ob_get_level()) @ob_end_clean();
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: *');
    header('Access-Control-Allow-Methods: GET,HEAD,OPTIONS');

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'OPTIONS') { http_response_code(204); exit; }
    if ($method !== 'GET' && $method !== 'HEAD') $method = 'GET';

    $target = $_GET['u'] ?? '';
    if (!preg_match('#^https?://#i', $target)) { http_response_code(400); exit('bad url'); }

    $pageRef = $_GET['r'] ?? '';
    $range = $_SERVER['HTTP_RANGE'] ?? '';

    $r = upstreamFetch($target, $pageRef, $UA, $range, $method, 25);
    $status = (int)($r['status'] ?? 0);

    if (($_GET['info'] ?? '') === '1') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'target' => $target,
            'finalUrl' => $r['url'] ?: $target,
            'status' => $status,
            'contentType' => (string)($r['contentType'] ?? ''),
            'mode' => (string)($r['mode'] ?? ''),
            'range' => $range !== '',
        ]);
        exit;
    }

    if ($status < 200 || $status >= 400) {
        http_response_code($status >= 400 ? $status : 502);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'upstream ' . $status . ($r['err'] ? ' — ' . $r['err'] : '');
        exit;
    }

    $body = (string)$r['body'];
    $ct = strtolower((string)($r['contentType'] ?? ''));
    $finalUrl = $r['url'] ?: $target;

    $isM3u8 = (strncmp(ltrim($body), '#EXTM3U', 7) === 0)
        || strpos($ct, 'mpegurl') !== false
        || preg_match('/\.m3u8(\?|#|$)/i', $finalUrl)
        || preg_match('/\.m3u8(\?|#|$)/i', $target);

    if ($method === 'HEAD') { http_response_code($status); exit; }

    if ($isM3u8) {
        header('Content-Type: application/vnd.apple.mpegurl');
        header('Cache-Control: no-store');
        $prox = function ($u) use ($finalUrl, $pageRef) {
            $abs = cpHlsAbsUrl($u, $finalUrl);
            return '?proxy=1&u=' . rawurlencode($abs) . ($pageRef !== '' ? '&r=' . rawurlencode($pageRef) : '');
        };
        echo rewritePlaylist($body, $finalUrl, $prox);
        exit;
    }

    http_response_code($status);
    header('Content-Type: ' . ($r['contentType'] ?: 'application/octet-stream'));
    header('Cache-Control: public, max-age=600');
    if (!empty($r['headers']['content-range'][0])) header('Content-Range: ' . $r['headers']['content-range'][0]);
    if (!empty($r['headers']['accept-ranges'][0])) header('Accept-Ranges: ' . $r['headers']['accept-ranges'][0]);
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}

/* ------------------------------------------------------------------ *
 *  الصفحة
 * ------------------------------------------------------------------ */
function esc($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function renderPlayer($info, $self) {
    $pageRef = (string)($info['pageUrl'] ?? '');
    $sources = [];
    foreach ($info['sources'] as $i => $s) {
        $sources[] = [
            'url' => $self . '?proxy=1&u=' . rawurlencode($s['url']) . '&r=' . rawurlencode($pageRef),
            'raw' => $s['url'],
            'ref' => $pageRef,
            'label' => ($s['name'] !== '' ? $s['name'] : 'سيرفر ' . ($i + 1)) . ($s['mobile'] ? ' · موبايل' : ''),
        ];
    }
    $opts = '';
    foreach ($sources as $i => $s) $opts .= '<option value="' . $i . '">' . esc($s['label']) . '</option>';
    $json = json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $orig = esc($pageRef);

    $tpl = <<<'HTML'
<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>Clean Player</title>
<style>
*{box-sizing:border-box}html,body{margin:0;height:100%;background:#0b0b16;color:#eee;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Tahoma,sans-serif}
.bar{display:flex;gap:10px;align-items:center;padding:10px 14px;background:#14142a;border-bottom:1px solid #26264a;flex-wrap:wrap}
.brand{font-weight:800;color:#8b5cf6}
select{background:#1d1d3a;color:#fff;border:1px solid #33335c;border-radius:8px;padding:6px 10px;font-size:14px}
button#tog{background:#1d1d3a;color:#fff;border:1px solid #33335c;border-radius:8px;padding:6px 10px;font-size:14px;cursor:pointer}
.bar a{color:#9aa;font-size:12px;text-decoration:none;margin-inline-start:auto}
.wrap{height:calc(100% - 52px);display:flex;align-items:center;justify-content:center;background:#000}
video{width:100%;height:100%;background:#000}
#msg{position:fixed;inset:auto 0 0 0;padding:10px;text-align:center;font-size:13px;color:#f88;background:#1a0f16;display:none}
</style></head><body>
<div class="bar"><span class="brand">Clean Player ✓</span><select id="src">__OPTS__</select>
<button id="tog" type="button">بروكسي</button>
<a href="__ORIG__" target="_blank" rel="noopener">الصفحة الأصلية</a></div>
<div class="wrap"><video id="v" controls autoplay playsinline></video></div><div id="msg"></div>
<script src="https://cdn.jsdelivr.net/npm/hls.js@1/dist/hls.min.js"></script>
<script>
var SOURCES = __JSON__;
var v=document.getElementById("v"),sel=document.getElementById("src"),msg=document.getElementById("msg"),tog=document.getElementById("tog");
var hls=null,curIdx=-1,triedProxy=false;
function say(t){if(!t){msg.style.display="none";return}msg.textContent=t;msg.style.display="block"}
function diag(s,cb){fetch(s.url+"&info=1").then(function(r){return r.json()}).then(cb).catch(function(){cb(null)})}
function nativeLoad(idx,useProxy){
  var s=SOURCES[idx];if(!s)return;
  var sourceUrl=useProxy?s.url:s.raw;
  var onError=function(){
    v.removeEventListener("error",onError);
    if(!useProxy)load(idx,true);
    else if(idx+1<SOURCES.length)load(idx+1,false);
    else say("تعذّر تشغيل البث — "+s.label);
  };
  v.addEventListener("error",onError);
  v.src=sourceUrl;v.load();v.play().catch(function(){});
}
function load(idx,useProxy){
  curIdx=idx;var s=SOURCES[idx];if(!s)return;
  triedProxy=!!useProxy;say("");
  tog.textContent=triedProxy?"مباشر":"بروكسي";
  if(hls){try{hls.destroy()}catch(e){}hls=null}
  var url=useProxy?s.url:s.raw;
  if(window.Hls&&Hls.isSupported()){
    hls=new Hls({lowLatencyMode:true});hls.loadSource(url);hls.attachMedia(v);
    hls.on(Hls.Events.MANIFEST_PARSED,function(){v.play().catch(function(){})});
    hls.on(Hls.Events.ERROR,function(_,d){
      if(!d||!d.fatal)return;
      if(!triedProxy){load(idx,true);return}
      if(idx+1<SOURCES.length){load(idx+1,false);return}
      diag(s,function(j){
        if(j&&j.status>=400)say("المصدر رفض الطلب ("+j.status+") — "+s.label);
        else say("تعذّر تشغيل البث — "+s.label);
      });
    });
  } else if(!window.__hlsTried){
    window.__hlsTried=1;
    var sc=document.createElement("script");
    sc.src="https://unpkg.com/hls.js@1/dist/hls.min.js";
    sc.onload=function(){load(idx,useProxy)};
    sc.onerror=function(){nativeLoad(idx,useProxy)};
    document.head.appendChild(sc);
  } else { nativeLoad(idx,useProxy) }
}
tog.addEventListener("click",function(){if(curIdx>=0)load(curIdx,!triedProxy)});
sel.addEventListener("change",function(){load(parseInt(sel.value,10)||0,false)});
if(SOURCES.length)load(0,false);else say("ما لقيت مصدر بث بهذه الصفحة.");
</script></body></html>
HTML;

    echo str_replace(['__OPTS__', '__ORIG__', '__JSON__'], [$opts, $orig, $json], $tpl);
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
