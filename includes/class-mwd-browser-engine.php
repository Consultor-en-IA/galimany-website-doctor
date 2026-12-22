<?php
if (!defined('ABSPATH')) { exit; }

final class MWD_Browser_Engine {
    public static function configured() {
        $s = MWD_Utils::settings();
        return !empty($s['browser_engine_enabled']) && !empty($s['browser_engine_url']) && !empty($s['browser_engine_secret']);
    }

    public static function mode_enabled($mode) {
        $s = MWD_Utils::settings();
        $configured = (string)($s['browser_engine_mode'] ?? 'mobile');
        if ($configured === 'both') return true;
        return $configured === $mode;
    }

    public static function healthcheck() {
        $s = MWD_Utils::settings();
        $base = rtrim((string)($s['browser_engine_url'] ?? ''), '/');
        $secret = (string)($s['browser_engine_secret'] ?? '');
        if (!$base) return new WP_Error('engine_url', 'Configura la URL del motor Chrome.');
        if (!$secret) return new WP_Error('engine_secret', 'Configura el secreto compartido del motor Chrome.');
        $body = '{}'; $timestamp = (string)time(); $nonce = wp_generate_password(20, false, false);
        $signature = hash_hmac('sha256', $timestamp . "\n" . $nonce . "\n" . $body, $secret);
        $res = wp_safe_remote_post($base . '/v1/ping', [
            'timeout' => 12, 'redirection' => 0, 'reject_unsafe_urls' => true, 'body' => $body,
            'headers' => [
                'Content-Type'=>'application/json','Accept'=>'application/json','User-Agent'=>'MeridianWebsiteDoctor/'.MWD_VERSION,
                'X-MWD-Timestamp'=>$timestamp,'X-MWD-Nonce'=>$nonce,'X-MWD-Signature'=>$signature,
            ],
        ]);
        if (is_wp_error($res)) return $res;
        $code = (int)wp_remote_retrieve_response_code($res);
        $data = json_decode((string)wp_remote_retrieve_body($res), true);
        if ($code !== 200 || !is_array($data) || empty($data['ok'])) {
            $msg = is_array($data) && !empty($data['error']) ? sanitize_text_field($data['error']) : 'HTTP '.$code;
            return new WP_Error('engine_http', 'No se ha podido autenticar con el motor: '.$msg);
        }
        return $data;
    }

    public static function analyze($report_id, $url, $mode) {
        if (!self::configured()) return ['available'=>false,'skipped'=>true,'reason'=>'Motor Chrome no configurado'];
        if (!self::mode_enabled($mode)) return ['available'=>false,'skipped'=>true,'reason'=>'Modo desactivado'];

        $s = MWD_Utils::settings();
        $base = rtrim((string)$s['browser_engine_url'], '/');
        $secret = (string)$s['browser_engine_secret'];
        $payload = [
            'url' => $url,
            'mode' => $mode,
            'screenshots' => true,
            'maxRequests' => 160,
            'timeoutMs' => max(20000, min(55000, (int)($s['browser_engine_timeout'] ?? 45000) * 1000)),
        ];
        $body = wp_json_encode($payload, JSON_UNESCAPED_SLASHES);
        $timestamp = (string)time();
        $nonce = wp_generate_password(20, false, false);
        $signature = hash_hmac('sha256', $timestamp . "\n" . $nonce . "\n" . $body, $secret);

        $res = wp_safe_remote_post($base . '/v1/analyze', [
            'timeout' => max(25, min(65, (int)($s['browser_engine_timeout'] ?? 45) + 10)),
            'redirection' => 0,
            'reject_unsafe_urls' => true,
            'limit_response_size' => 8500000,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-MWD-Timestamp' => $timestamp,
                'X-MWD-Nonce' => $nonce,
                'X-MWD-Signature' => $signature,
                'User-Agent' => 'MeridianWebsiteDoctor/' . MWD_VERSION,
            ],
            'body' => $body,
        ]);

        if (is_wp_error($res)) {
            return ['available'=>false,'error'=>$res->get_error_message()];
        }
        $code = (int)wp_remote_retrieve_response_code($res);
        $raw = (string)wp_remote_retrieve_body($res);
        $data = json_decode($raw, true);
        if ($code !== 200 || !is_array($data) || empty($data['ok'])) {
            $msg = is_array($data) && !empty($data['error']) ? sanitize_text_field($data['error']) : 'HTTP ' . $code;
            return ['available'=>false,'error'=>$msg];
        }

        $out = self::sanitize_result($data);
        if (!empty($data['screenshots']) && is_array($data['screenshots'])) {
            $out['screenshots'] = self::store_screenshots($report_id, $mode, $data['screenshots']);
        }
        $out['available'] = true;
        return $out;
    }

    private static function clean_url($url) {
        $url = esc_url_raw((string)$url);
        if (!$url) return '';
        $p = wp_parse_url($url);
        if (!$p || empty($p['host'])) return '';
        $scheme = !empty($p['scheme']) ? $p['scheme'] : 'https';
        $path = !empty($p['path']) ? $p['path'] : '/';
        return $scheme . '://' . strtolower($p['host']) . $path;
    }

    private static function sanitize_result($d) {
        $num = function($v, $min = 0, $max = 1000000000) {
            if (!is_numeric($v)) return null;
            return max($min, min($max, (float)$v));
        };
        $out = [
            'engine_version' => sanitize_text_field((string)($d['version'] ?? '')),
            'mode' => in_array(($d['mode'] ?? ''), ['mobile','desktop'], true) ? $d['mode'] : '',
            'final_url' => self::clean_url($d['finalUrl'] ?? ''),
            'browser' => [], 'timings' => [], 'network' => [], 'coverage' => [], 'main_thread' => [], 'console' => [], 'lcp' => [], 'cls' => [],
        ];
        if (!empty($d['browser']) && is_array($d['browser'])) {
            $out['browser'] = [
                'product' => sanitize_text_field((string)($d['browser']['product'] ?? '')),
                'user_agent' => sanitize_text_field(substr((string)($d['browser']['userAgent'] ?? ''), 0, 320)),
                'viewport' => [
                    'width' => absint($d['browser']['viewport']['width'] ?? 0),
                    'height' => absint($d['browser']['viewport']['height'] ?? 0),
                    'deviceScaleFactor' => $num($d['browser']['viewport']['deviceScaleFactor'] ?? 1, 0, 10),
                ],
            ];
        }
        foreach (['ttfbMs','fcpMs','lcpMs','cls','domContentLoadedMs','loadMs'] as $k) {
            $out['timings'][$k] = $num($d['timings'][$k] ?? null, 0, $k === 'cls' ? 20 : 120000);
        }
        $net = is_array($d['network'] ?? null) ? $d['network'] : [];
        $out['network'] = [
            'requestCount' => absint($net['requestCount'] ?? 0),
            'failedRequests' => absint($net['failedRequests'] ?? 0),
            'totalTransferBytes' => absint($net['totalTransferBytes'] ?? 0),
            'thirdPartyRequests' => absint($net['thirdPartyRequests'] ?? 0),
            'cacheHits' => absint($net['cacheHits'] ?? 0),
            'thirdPartyDomains' => [], 'byType' => [], 'waterfall' => [],
        ];
        foreach (array_slice((array)($net['thirdPartyDomains'] ?? []), 0, 30) as $host) {
            $host = strtolower(sanitize_text_field((string)$host)); if ($host) $out['network']['thirdPartyDomains'][] = $host;
        }
        foreach ((array)($net['byType'] ?? []) as $type => $vals) {
            $key = sanitize_key($type); if (!$key) continue;
            $out['network']['byType'][$key] = ['count'=>absint($vals['count'] ?? 0),'bytes'=>absint($vals['bytes'] ?? 0)];
        }
        foreach (array_slice((array)($net['waterfall'] ?? []), 0, 160) as $r) {
            if (!is_array($r)) continue;
            $out['network']['waterfall'][] = [
                'url' => self::clean_url($r['url'] ?? ''),
                'host' => strtolower(sanitize_text_field((string)($r['host'] ?? ''))),
                'type' => sanitize_text_field((string)($r['type'] ?? '')),
                'status' => absint($r['status'] ?? 0),
                'startMs' => $num($r['startMs'] ?? 0, 0, 120000),
                'durationMs' => $num($r['durationMs'] ?? 0, 0, 120000),
                'transferBytes' => absint($r['transferBytes'] ?? 0),
                'protocol' => sanitize_text_field((string)($r['protocol'] ?? '')),
                'priority' => sanitize_text_field((string)($r['priority'] ?? '')),
                'cache' => !empty($r['cache']),
                'failed' => !empty($r['failed']),
            ];
        }
        foreach (['js','css'] as $kind) {
            $c = is_array($d['coverage'][$kind] ?? null) ? $d['coverage'][$kind] : [];
            $out['coverage'][$kind] = [
                'totalBytes'=>absint($c['totalBytes'] ?? 0),
                'usedBytes'=>absint($c['usedBytes'] ?? 0),
                'unusedPct'=>$num($c['unusedPct'] ?? 0, 0, 100),
            ];
        }
        $mt = is_array($d['mainThread'] ?? null) ? $d['mainThread'] : [];
        $out['main_thread'] = [
            'longTaskCount'=>absint($mt['longTaskCount'] ?? 0),
            'longTaskTotalMs'=>$num($mt['longTaskTotalMs'] ?? 0, 0, 120000),
            'longestTaskMs'=>$num($mt['longestTaskMs'] ?? 0, 0, 120000),
            'scriptDurationMs'=>$num($mt['scriptDurationMs'] ?? 0, 0, 120000),
            'taskDurationMs'=>$num($mt['taskDurationMs'] ?? 0, 0, 120000),
            'nodes'=>absint($mt['nodes'] ?? 0),
            'jsHeapUsedBytes'=>absint($mt['jsHeapUsedBytes'] ?? 0),
            'longTasks'=>[],
        ];
        foreach (array_slice((array)($mt['longTasks'] ?? []), 0, 20) as $t) {
            $out['main_thread']['longTasks'][] = [
                'startMs'=>$num($t['startMs'] ?? 0,0,120000),
                'durationMs'=>$num($t['durationMs'] ?? 0,0,120000),
                'name'=>sanitize_text_field((string)($t['name'] ?? 'longtask')),
            ];
        }
        $con = is_array($d['console'] ?? null) ? $d['console'] : [];
        foreach (['errors','warnings','pageErrors'] as $k) {
            $out['console'][$k] = [];
            foreach (array_slice((array)($con[$k] ?? []), 0, 30) as $msg) {
                $out['console'][$k][] = sanitize_text_field(substr((string)$msg,0,500));
            }
        }
        $l = is_array($d['lcp'] ?? null) ? $d['lcp'] : [];
        $out['lcp'] = [
            'selector'=>sanitize_text_field(substr((string)($l['selector'] ?? ''),0,500)),
            'tag'=>sanitize_key((string)($l['tag'] ?? '')),
            'id'=>sanitize_text_field((string)($l['id'] ?? '')),
            'classes'=>sanitize_text_field(substr((string)($l['classes'] ?? ''),0,350)),
            'url'=>self::clean_url($l['url'] ?? ''),
            'size'=>$num($l['size'] ?? 0,0,1000000000),
            'renderTime'=>$num($l['renderTime'] ?? 0,0,120000),
            'loadTime'=>$num($l['loadTime'] ?? 0,0,120000),
        ];
        $cl = is_array($d['cls'] ?? null) ? $d['cls'] : [];
        $out['cls'] = ['total'=>$num($cl['total'] ?? 0,0,20),'topShifts'=>[]];
        foreach (array_slice((array)($cl['topShifts'] ?? []), 0, 12) as $shift) {
            $out['cls']['topShifts'][] = [
                'value'=>$num($shift['value'] ?? 0,0,20),
                'startMs'=>$num($shift['startMs'] ?? 0,0,120000),
                'sources'=>array_slice(array_map(function($s){return sanitize_text_field(substr((string)$s,0,300));}, (array)($shift['sources'] ?? [])),0,6),
            ];
        }
        return $out;
    }

    private static function store_screenshots($report_id, $mode, $shots) {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return [];
        $sub = 'mwd-browser/' . absint($report_id);
        $dir = trailingslashit($upload['basedir']) . $sub;
        $urlbase = trailingslashit($upload['baseurl']) . $sub;
        if (!wp_mkdir_p($dir)) return [];
        if (!file_exists($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
        $stored=[]; $i=0;
        foreach (array_slice((array)$shots,0,5) as $shot) {
            if (!is_array($shot) || empty($shot['base64'])) continue;
            $mime = (string)($shot['mime'] ?? 'image/webp');
            if (!in_array($mime, ['image/webp','image/png','image/jpeg'], true)) continue;
            $bin = base64_decode((string)$shot['base64'], true);
            if ($bin === false || strlen($bin) > 800000) continue;
            $ext = $mime === 'image/png' ? 'png' : ($mime === 'image/jpeg' ? 'jpg' : 'webp');
            $i++; $file = sanitize_file_name($mode . '-' . $i . '.' . $ext);
            if (@file_put_contents($dir . '/' . $file, $bin) === false) continue;
            $stored[] = [
                'label'=>sanitize_text_field((string)($shot['label'] ?? ('Captura '.$i))),
                'atMs'=>max(0,min(120000,(int)($shot['atMs'] ?? 0))),
                'url'=>esc_url_raw($urlbase . '/' . $file),
            ];
        }
        return $stored;
    }

    public static function cleanup_report_files($report_id) {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return;
        $dir = trailingslashit($upload['basedir']) . 'mwd-browser/' . absint($report_id);
        if (!is_dir($dir)) return;
        $items = @scandir($dir);
        if (is_array($items)) foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_file($path)) @unlink($path);
        }
        @rmdir($dir);
    }
}
