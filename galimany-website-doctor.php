<?php
/**
 * Plugin Name: Galimany Website Doctor
 * Plugin URI: https://meridianset.com/
 * Description: Auditoría externa premium bilingüe (castellano/catalán) de rendimiento, Core Web Vitals, SEO técnico, accesibilidad, seguridad, calidad frontend y navegación agéntica. Muestra un informe comercial resumido al visitante y conserva el diagnóstico técnico completo en WordPress.
 * Version: 1.4.0
 * Author: Francesc Galimany
 * Author URI: https://meridianset.com/
 * Text Domain: galimany-website-doctor
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) { exit; }

define('MWD_VERSION', '1.4.0');
define('MWD_FILE', __FILE__);
define('MWD_DIR', plugin_dir_path(__FILE__));
define('MWD_URL', plugin_dir_url(__FILE__));

require_once MWD_DIR . 'includes/class-mwd-i18n.php';
require_once MWD_DIR . 'includes/class-mwd-utils.php';
require_once MWD_DIR . 'includes/class-mwd-browser-engine.php';
require_once MWD_DIR . 'includes/class-mwd-scanner.php';
require_once MWD_DIR . 'includes/class-mwd-admin.php';
require_once MWD_DIR . 'includes/class-mwd-frontend.php';

final class Galimany_Website_Doctor {
    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) { self::$instance = new self(); }
        return self::$instance;
    }

    private function __construct() {
        add_action('init', [$this, 'register_report_type']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
        add_action('wp_ajax_mwd_scan_stage', ['MWD_Frontend', 'ajax_scan_stage']);
        add_action('wp_ajax_nopriv_mwd_scan_stage', ['MWD_Frontend', 'ajax_scan_stage']);
        add_action('wp_ajax_mwd_admin_delete_report', ['MWD_Admin', 'ajax_delete_report']);
        add_action('wp_ajax_mwd_test_browser_engine', ['MWD_Admin', 'ajax_test_browser_engine']);
        add_action('before_delete_post', [$this, 'cleanup_report_files']);
        add_action('admin_post_mwd_export_report', ['MWD_Admin', 'export_report']);
        add_action('mwd_daily_cleanup', [$this, 'daily_cleanup']);

        MWD_Admin::init();
        MWD_Frontend::init();
    }

    public function register_report_type() {
        register_post_type('mwd_report', [
            'labels' => ['name' => 'Website Doctor Reports', 'singular_name' => 'Website Doctor Report'],
            'public' => false,
            'show_ui' => false,
            'show_in_menu' => false,
            'supports' => ['title'],
            'capability_type' => 'post',
            'map_meta_cap' => true,
        ]);
    }

    public function register_assets() {
        wp_register_style('mwd-frontend', MWD_URL . 'assets/frontend.css', [], MWD_VERSION);
        wp_register_script('mwd-frontend', MWD_URL . 'assets/frontend.js', [], MWD_VERSION, true);
    }

    public function daily_cleanup() {
        $cutoff = time() - DAY_IN_SECONDS;
        $q = new WP_Query([
            'post_type' => 'mwd_report', 'post_status' => 'private', 'posts_per_page' => 100,
            'fields' => 'ids', 'meta_query' => [[
                'key' => '_mwd_status', 'value' => 'running', 'compare' => '='
            ]], 'date_query' => [['before' => gmdate('Y-m-d H:i:s', $cutoff)]],
        ]);
        foreach ((array)$q->posts as $id) { wp_delete_post($id, true); }
    }

    public function cleanup_report_files($post_id) {
        $post = get_post($post_id);
        if ($post && $post->post_type === 'mwd_report') { MWD_Browser_Engine::cleanup_report_files($post_id); }
    }

    public function admin_assets($hook) {
        if (strpos((string)$hook, 'mwd-') === false && strpos((string)$hook, 'website-doctor') === false) { return; }
        wp_enqueue_style('mwd-admin', MWD_URL . 'assets/admin.css', [], MWD_VERSION);
        wp_enqueue_script('mwd-admin', MWD_URL . 'assets/admin.js', [], MWD_VERSION, true);
        wp_localize_script('mwd-admin', 'MWD_ADMIN', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('mwd_admin'),
        ]);
    }
}

register_activation_hook(__FILE__, function () {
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
    if (!get_option('mwd_settings')) { add_option('mwd_settings', $defaults, '', false); }
    if (!wp_next_scheduled('mwd_daily_cleanup')) { wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mwd_daily_cleanup'); }
});

register_deactivation_hook(__FILE__, function () {
    $ts = wp_next_scheduled('mwd_daily_cleanup');
    if ($ts) { wp_unschedule_event($ts, 'mwd_daily_cleanup'); }
});

Galimany_Website_Doctor::instance();
