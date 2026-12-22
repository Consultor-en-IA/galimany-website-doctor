<?php
if (!defined('ABSPATH')) { exit; }

final class MWD_Frontend {
    public static function init() {
        add_shortcode('galimany_website_doctor_es',[__CLASS__,'shortcode_es']);
        add_shortcode('galimany_website_doctor_ca',[__CLASS__,'shortcode_ca']);
        // Alias corto para páginas que omiten el sufijo de idioma.
        add_shortcode('galimany_website_doctor',[__CLASS__,'shortcode_es']);
    }

    public static function shortcode_es($atts=[]) { return self::shortcode('es',$atts); }
    public static function shortcode_ca($atts=[]) { return self::shortcode('ca',$atts); }

    private static function shortcode($lang='es',$atts=[]) {
        $lang=MWD_I18n::normalize_lang($lang);
        $settings=MWD_Utils::settings();
        wp_enqueue_style('mwd-frontend');
        wp_enqueue_script('mwd-frontend');

        $keys=[
            'validating','stage_homepage','stage_site','stage_browser_mobile','stage_browser_desktop','stage_psi_mobile','stage_psi_desktop','stage_crux','stage_finalize','generic_error',
            'diagnostic_complete','assessment','coverage','coverage_standard','coverage_high','coverage_very_high','performance','seo','accessibility','security','quality','main_metrics','response_html','html','dom_elements','scripts','css','images','third_party','compression','not_confirmed','mobile_lab','psi_mobile','best_practices','psi_unavailable','psi_unavailable_text','priorities','clean',
            'technical_checks','schema_markup','xml_sitemap','title_tag','meta_description','alt_attributes','agentic_navigation','status_good','status_improvable','status_missing','status_partial'
        ];
        $i18n=[];
        foreach(['es','ca'] as $l){ foreach($keys as $key){ $i18n[$l][$key]=MWD_I18n::ui($key,$l); } }
        wp_localize_script('mwd-frontend','MWD_DATA',[
            'ajaxUrl'=>admin_url('admin-ajax.php'),
            'nonce'=>wp_create_nonce('mwd_public_scan'),
            'i18n'=>$i18n,
        ]);
        $atts = shortcode_atts(['cta_shortcode' => '', 'cta_title' => ''], (array)$atts);
        $cta_title = trim((string)$atts['cta_title']);
        if ($cta_title === '') {
            $cta_title = $lang === 'ca' ? "T'ajudo a millorar la teva web?" : '¿Te ayudo a mejorar tu web?';
        }
        $cta_shortcode = trim((string)$atts['cta_shortcode']);
        $cta_html = $cta_shortcode !== '' ? do_shortcode($cta_shortcode) : '';
        $cta_html = (string)apply_filters('gwd_cta_html', $cta_html, $lang);
        ob_start(); ?>
        <section class="mwd-shell" data-mwd-root data-mwd-lang="<?php echo esc_attr($lang); ?>">
          <div class="mwd-ambient mwd-ambient-a"></div><div class="mwd-ambient mwd-ambient-b"></div>
          <div class="mwd-inner">
            <div class="mwd-eyebrow"><span class="mwd-pulse"></span><?php echo esc_html($settings['brand_label']); ?></div>
            <h2><?php echo esc_html(MWD_I18n::ui('headline',$lang)); ?></h2>
            <p class="mwd-lead"><?php echo esc_html(MWD_I18n::ui('lead',$lang)); ?></p>
            <form class="mwd-form" data-mwd-form>
              <div class="mwd-urlbox"><span class="mwd-url-icon">↗</span><input type="text" inputmode="url" autocomplete="url" placeholder="https://tuweb.com" aria-label="<?php echo esc_attr(MWD_I18n::ui('url_aria',$lang)); ?>" data-mwd-url required><button type="submit"><?php echo esc_html(MWD_I18n::ui('analyze_button',$lang)); ?></button></div>
            </form>
            <div class="mwd-progress" data-mwd-progress hidden>
              <div class="mwd-progress-head"><strong data-mwd-stage><?php echo esc_html(MWD_I18n::ui('preparing',$lang)); ?></strong><span data-mwd-percent>0%</span></div>
              <div class="mwd-track"><i data-mwd-bar></i></div>
              <div class="mwd-steps"><span><?php echo esc_html(MWD_I18n::ui('step_server',$lang)); ?></span><span><?php echo esc_html(MWD_I18n::ui('step_frontend',$lang)); ?></span><span><?php echo esc_html(MWD_I18n::ui('step_chrome',$lang)); ?></span><span><?php echo esc_html(MWD_I18n::ui('step_lighthouse',$lang)); ?></span><span><?php echo esc_html(MWD_I18n::ui('step_crux',$lang)); ?></span><span><?php echo esc_html(MWD_I18n::ui('step_report',$lang)); ?></span></div>
            </div>
            <div class="mwd-error" data-mwd-error hidden></div>
            <div class="mwd-report" data-mwd-report hidden></div>
            <?php if ($cta_html !== '') : ?>
            <section class="mwd-formidable-cta" data-mwd-contact-form hidden>
              <h3><?php echo esc_html($cta_title); ?></h3>
              <div class="mwd-formidable-wrap"><?php echo $cta_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
            </section>
            <?php endif; ?>
          </div>
        </section>
        <?php return ob_get_clean();
    }

    public static function ajax_scan_stage() {
        check_ajax_referer('mwd_public_scan','nonce');
        $stage=sanitize_key($_POST['stage']??'');
        $lang=MWD_I18n::normalize_lang(sanitize_key($_POST['lang']??'es'));
        if($stage==='start'){
            $url=MWD_Utils::normalize_url(wp_unslash($_POST['url']??''),$lang);
            if(is_wp_error($url)) wp_send_json_error(['message'=>$url->get_error_message()],400);
            $can=MWD_Utils::can_scan($url,$lang);
            if(is_wp_error($can)) wp_send_json_error(['message'=>$can->get_error_message()],429);
            MWD_Utils::bump_rate($url);
            $job=MWD_Scanner::create_report($url,$lang);
            if(is_wp_error($job)) wp_send_json_error(['message'=>MWD_I18n::ui('create_failed',$lang)],500);
            wp_send_json_success(['id'=>$job['id'],'token'=>$job['token'],'url'=>$url,'lang'=>$lang]);
        }
        $id=absint($_POST['id']??0);
        $token=sanitize_text_field(wp_unslash($_POST['token']??''));
        $valid=MWD_Scanner::validate_job($id,$token);
        if(is_wp_error($valid)){
            $saved=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));
            $msg=$saved==='ca'?MWD_I18n::to_ca($valid->get_error_message()):$valid->get_error_message();
            wp_send_json_error(['message'=>$msg],403);
        }
        $lang=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));
        $allowed=['homepage','site','browser_mobile','browser_desktop','psi_mobile','psi_desktop','crux','finalize'];
        if(!in_array($stage,$allowed,true)) wp_send_json_error(['message'=>MWD_I18n::ui('invalid_stage',$lang)],400);
        $result=MWD_Scanner::run_stage($id,$stage);
        if(is_wp_error($result)){
            $msg=$lang==='ca'?MWD_I18n::to_ca($result->get_error_message()):$result->get_error_message();
            wp_send_json_error(['message'=>$msg],500);
        }
        if($stage==='finalize'){
            $summary=MWD_Scanner::public_summary($id);
            if(is_wp_error($summary)) wp_send_json_error(['message'=>MWD_I18n::ui('report_not_ready',$lang)],500);
            wp_send_json_success(['summary'=>$summary]);
        }
        wp_send_json_success(['done'=>true]);
    }
}
