<?php
if (!defined('ABSPATH')) { exit; }

final class MWD_Utils {
    public static function settings() {
        $defaults = [
                                        'max_pages' => 6,
            'rate_limit_hourly' => 6,
            'rate_limit_daily' => 10,
            'global_daily_limit' => 200,
            'domain_cooldown_minutes' => 10,
            'google_api_key' => '',
            'crux_api_key' => '',
            'brand_label' => 'Galimany Website Doctor',
            'browser_engine_enabled' => 0,
            'browser_engine_url' => '',
            'browser_engine_secret' => '',
            'browser_engine_mode' => 'mobile',
            'browser_engine_timeout' => 45,
        ];
        $saved = (array)get_option('mwd_settings', []);
        // Upgrade legacy v1.0 option transparently.
        if (isset($saved['rate_limit']) && !isset($saved['rate_limit_hourly'])) {
            $saved['rate_limit_hourly'] = max(1, (int)$saved['rate_limit']);
        }
        return wp_parse_args($saved, $defaults);
    }

    public static function normalize_url($raw, $lang = 'es') {
        $lang = MWD_I18n::normalize_lang($lang);
        $raw = trim((string)$raw);
        if ($raw === '') { return new WP_Error('empty_url', MWD_I18n::ui('intro_url',$lang)); }
        if (!preg_match('#^https?://#i', $raw)) { $raw = 'https://' . $raw; }
        $url = esc_url_raw($raw, ['http', 'https']);
        if (!$url) { return new WP_Error('bad_url', MWD_I18n::ui('bad_url',$lang)); }
        $p = wp_parse_url($url);
        if (empty($p['host'])) { return new WP_Error('bad_host', MWD_I18n::ui('bad_host',$lang)); }
        if (!empty($p['user']) || !empty($p['pass'])) { return new WP_Error('credentials', MWD_I18n::ui('credentials',$lang)); }
        if (!empty($p['port']) && !in_array((int)$p['port'], [80, 443], true)) { return new WP_Error('bad_port', MWD_I18n::ui('bad_port',$lang)); }
        $host = strtolower(rtrim($p['host'], '.'));
        if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -9) === '.internal') {
            return new WP_Error('private_host', MWD_I18n::ui('private_host',$lang));
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::is_public_ip($host)) { return new WP_Error('private_ip', MWD_I18n::ui('private_ip',$lang)); }
        } else {
            $ips = @gethostbynamel($host);
            if (!$ips || !is_array($ips)) { return new WP_Error('dns', MWD_I18n::ui('dns',$lang)); }
            foreach ($ips as $ip) {
                if (!self::is_public_ip($ip)) { return new WP_Error('private_dns', MWD_I18n::ui('private_dns',$lang)); }
            }
        }
        return $url;
    }

    private static function is_public_ip($ip) {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    public static function safe_get($url, $args = []) {
        $valid = self::normalize_url($url);
        if (is_wp_error($valid)) { return $valid; }
        $defaults = [
            'timeout' => 12,
            'redirection' => 4,
            'user-agent' => 'GalimanyWebsiteDoctor/' . MWD_VERSION . ' (+https://meridianset.com/)',
            'headers' => ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.7'],
            'limit_response_size' => 3500000,
            'reject_unsafe_urls' => true,
        ];
        return wp_safe_remote_get($valid, wp_parse_args($args, $defaults));
    }

    public static function safe_head($url, $args = []) {
        $valid = self::normalize_url($url);
        if (is_wp_error($valid)) { return $valid; }
        $defaults = [
            'timeout' => 7,
            'redirection' => 3,
            'user-agent' => 'GalimanyWebsiteDoctor/' . MWD_VERSION . ' (+https://meridianset.com/)',
            'reject_unsafe_urls' => true,
        ];
        return wp_safe_remote_head($valid, wp_parse_args($args, $defaults));
    }

    public static function same_origin($a, $b) {
        $pa = wp_parse_url($a); $pb = wp_parse_url($b);
        return !empty($pa['host']) && !empty($pb['host']) && strtolower($pa['host']) === strtolower($pb['host']);
    }

    public static function origin($url) {
        $p = wp_parse_url($url);
        if (!$p || empty($p['host'])) { return ''; }
        return (!empty($p['scheme']) ? $p['scheme'] : 'https') . '://' . $p['host'] . (!empty($p['port']) ? ':' . (int)$p['port'] : '');
    }

    public static function absolutize($base, $rel) {
        $rel = trim((string)$rel);
        if ($rel === '' || $rel[0] === '#' || preg_match('#^(mailto|tel|javascript|data|blob):#i', $rel)) { return ''; }
        if (preg_match('#^https?://#i', $rel)) { return esc_url_raw($rel); }
        $bp = wp_parse_url($base);
        if (!$bp || empty($bp['host'])) { return ''; }
        $scheme = !empty($bp['scheme']) ? $bp['scheme'] : 'https';
        if (strpos($rel, '//') === 0) { return esc_url_raw($scheme . ':' . $rel); }
        $origin = $scheme . '://' . $bp['host'] . (!empty($bp['port']) ? ':' . $bp['port'] : '');
        if ($rel[0] === '/') { return esc_url_raw($origin . $rel); }
        $path = !empty($bp['path']) ? $bp['path'] : '/';
        $dir = preg_replace('#/[^/]*$#', '/', $path);
        $full = $origin . $dir . $rel;
        $parts = wp_parse_url($full);
        if (!$parts) { return ''; }
        $segments = [];
        foreach (explode('/', $parts['path'] ?? '/') as $seg) {
            if ($seg === '' || $seg === '.') { continue; }
            if ($seg === '..') { array_pop($segments); } else { $segments[] = $seg; }
        }
        return esc_url_raw($origin . '/' . implode('/', $segments) . (!empty($parts['query']) ? '?' . $parts['query'] : ''));
    }

    public static function host($url) {
        return strtolower((string)wp_parse_url($url, PHP_URL_HOST));
    }

    public static function finding($category, $severity, $title, $evidence, $recommendation, $public = '') {
        return [
            'category' => sanitize_key($category),
            'severity' => in_array($severity, ['critical','high','medium','low','info'], true) ? $severity : 'info',
            'title' => sanitize_text_field($title),
            'evidence' => sanitize_textarea_field($evidence),
            'recommendation' => sanitize_textarea_field($recommendation),
            'public' => sanitize_text_field($public ?: $title),
        ];
    }

    public static function severity_weight($sev) {
        return ['critical'=>18,'high'=>10,'medium'=>5,'low'=>2,'info'=>0][$sev] ?? 0;
    }

    public static function score_from_findings($findings, $category = null) {
        $penalty = 0;
        foreach ((array)$findings as $f) {
            if ($category && ($f['category'] ?? '') !== $category) { continue; }
            $penalty += self::severity_weight($f['severity'] ?? 'info');
        }
        return max(0, min(100, 100 - $penalty));
    }

    public static function client_ip_hash() {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        return substr(hash_hmac('sha256', $ip, wp_salt('nonce')), 0, 24);
    }

    private static function hourly_key() { return 'mwd_rl_h_' . self::client_ip_hash(); }
    private static function daily_key() { return 'mwd_rl_d_' . gmdate('Ymd') . '_' . self::client_ip_hash(); }
    private static function global_daily_key() { return 'mwd_rl_global_' . gmdate('Ymd'); }
    private static function domain_key($url) { return 'mwd_rl_domain_' . substr(hash('sha256', self::host($url)), 0, 24); }

    public static function can_scan($url = '', $lang = 'es') {
        $lang = MWD_I18n::normalize_lang($lang);
        if (current_user_can('manage_options')) { return true; }
        $s = self::settings();
        $hourly = max(1, min(60, (int)$s['rate_limit_hourly']));
        $daily = max($hourly, min(200, (int)$s['rate_limit_daily']));
        $global = max(1, min(5000, (int)$s['global_daily_limit']));

        $h = (int)get_transient(self::hourly_key());
        if ($h >= $hourly) { return new WP_Error('rate_hour', MWD_I18n::ui('rate_hour',$lang)); }
        $d = (int)get_transient(self::daily_key());
        if ($d >= $daily) { return new WP_Error('rate_day', MWD_I18n::ui('rate_day',$lang)); }
        $g = (int)get_transient(self::global_daily_key());
        if ($g >= $global) { return new WP_Error('rate_global', MWD_I18n::ui('rate_global',$lang)); }

        $cooldown = max(0, min(120, (int)$s['domain_cooldown_minutes']));
        if ($url && $cooldown > 0 && get_transient(self::domain_key($url))) {
            return new WP_Error('domain_cooldown', MWD_I18n::ui('domain_cooldown',$lang));
        }
        return true;
    }

    public static function bump_rate($url = '') {
        if (current_user_can('manage_options')) { return; }
        $s = self::settings();
        $hkey = self::hourly_key(); $dkey = self::daily_key(); $gkey = self::global_daily_key();
        set_transient($hkey, (int)get_transient($hkey) + 1, HOUR_IN_SECONDS);
        set_transient($dkey, (int)get_transient($dkey) + 1, DAY_IN_SECONDS + HOUR_IN_SECONDS);
        set_transient($gkey, (int)get_transient($gkey) + 1, DAY_IN_SECONDS + HOUR_IN_SECONDS);
        $cooldown = max(0, min(120, (int)$s['domain_cooldown_minutes']));
        if ($url && $cooldown > 0) { set_transient(self::domain_key($url), 1, $cooldown * MINUTE_IN_SECONDS); }
    }

    public static function quota_snapshot() {
        $s = self::settings();
        return [
            'hourly_limit' => (int)$s['rate_limit_hourly'],
            'daily_limit' => (int)$s['rate_limit_daily'],
            'global_daily_limit' => (int)$s['global_daily_limit'],
            'global_today' => (int)get_transient(self::global_daily_key()),
        ];
    }
}
