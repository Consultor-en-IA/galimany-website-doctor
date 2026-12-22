<?php
if (!defined('ABSPATH')) { exit; }

final class MWD_Admin {
    public static function init() {
        add_action('admin_menu',[__CLASS__,'menu']);
        add_action('admin_init',[__CLASS__,'register_settings']);
    }

    public static function menu() {
        add_menu_page('Galimany Website Doctor','Website Doctor','manage_options','mwd-reports',[__CLASS__,'reports_page'],'dashicons-heart','58.4');
        add_submenu_page('mwd-reports','Informes','Informes','manage_options','mwd-reports',[__CLASS__,'reports_page']);
        add_submenu_page('mwd-reports','Configuración','Configuración','manage_options','mwd-settings',[__CLASS__,'settings_page']);
    }

    public static function register_settings() {
        register_setting('mwd_settings_group','mwd_settings',['sanitize_callback'=>[__CLASS__,'sanitize_settings']]);
    }

    public static function sanitize_settings($in) {
        $old=MWD_Utils::settings(); $out=[];
        $out['max_pages']=max(2,min(8,absint($in['max_pages']??6)));
        $out['rate_limit_hourly']=max(1,min(60,absint($in['rate_limit_hourly']??6)));
        $out['rate_limit_daily']=max($out['rate_limit_hourly'],min(200,absint($in['rate_limit_daily']??10)));
        $out['global_daily_limit']=max(1,min(5000,absint($in['global_daily_limit']??200)));
        $out['domain_cooldown_minutes']=max(0,min(120,absint($in['domain_cooldown_minutes']??10)));
        $out['google_api_key']=sanitize_text_field($in['google_api_key']??'');
        $out['crux_api_key']=sanitize_text_field($in['crux_api_key']??'');
        $out['brand_label']=sanitize_text_field($in['brand_label']??$old['brand_label']);
        $out['browser_engine_enabled']=!empty($in['browser_engine_enabled'])?1:0;
        $engine_url=esc_url_raw(trim((string)($in['browser_engine_url']??$old['browser_engine_url'])));
        if($engine_url && stripos($engine_url,'https://')!==0){ add_settings_error('mwd_settings','browser_https','La URL del motor Chrome debe utilizar HTTPS.','error'); $engine_url=$old['browser_engine_url']; }
        $out['browser_engine_url']=rtrim($engine_url,'/');
        $secret=trim((string)($in['browser_engine_secret']??''));
        $out['browser_engine_secret']=$secret!==''?sanitize_text_field($secret):(string)$old['browser_engine_secret'];
        $mode=sanitize_key($in['browser_engine_mode']??'mobile');
        $out['browser_engine_mode']=in_array($mode,['mobile','desktop','both'],true)?$mode:'mobile';
        $out['browser_engine_timeout']=max(20,min(55,absint($in['browser_engine_timeout']??45)));
        return $out;
    }

    public static function reports_page() {
        if(!current_user_can('manage_options'))return;
        $view=isset($_GET['report'])?absint($_GET['report']):0;
        echo '<div class="wrap mwd-admin">';
        if($view){self::report_detail($view);echo '</div>';return;}
        $q=new WP_Query(['post_type'=>'mwd_report','post_status'=>'private','posts_per_page'=>50,'orderby'=>'date','order'=>'DESC']);
        $quota=MWD_Utils::quota_snapshot();
        echo '<div class="mwd-admin-head"><div><h1>Galimany Website Doctor <small>v'.esc_html(MWD_VERSION).'</small></h1><p>Auditoría externa pública con diagnóstico técnico privado.</p></div><div class="mwd-shortcode"><span>Shortcodes</span><code>[galimany_website_doctor_es]</code><code>[galimany_website_doctor_ca]</code></div></div>';
        echo '<div class="mwd-admin-kpis">';
        self::kpi('Análisis hoy',$quota['global_today'].' / '.$quota['global_daily_limit']);
        self::kpi('Límite por IP',$quota['hourly_limit'].'/hora · '.$quota['daily_limit'].'/día');
        self::kpi('PageSpeed',MWD_Utils::settings()['google_api_key']?'Configurado':'Sin clave');
        self::kpi('CrUX',(MWD_Utils::settings()['crux_api_key']||MWD_Utils::settings()['google_api_key'])?'Configurado':'Sin clave');
        self::kpi('Chrome real',MWD_Browser_Engine::configured()?'Conectado':'Sin configurar');
        echo '</div>';
        echo '<div class="mwd-panel"><table class="widefat fixed striped"><thead><tr><th>Dominio</th><th>Idioma</th><th>Estado</th><th>Puntuación</th><th>Críticos / Altos</th><th>Cobertura</th><th>Fecha</th><th></th></tr></thead><tbody>';
        if(!$q->have_posts())echo '<tr><td colspan="8">Todavía no hay informes.</td></tr>';
        while($q->have_posts()){$q->the_post();$id=get_the_ID();$url=get_post_meta($id,'_mwd_url',true);$status=get_post_meta($id,'_mwd_status',true);$sum=(array)get_post_meta($id,'_mwd_summary',true);$score=$sum['overall']??'—';$c=$sum['counts']['critical']??0;$h=$sum['counts']['high']??0;$lang=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));
            echo '<tr><td><strong>'.esc_html(MWD_Utils::host($url)).'</strong><br><small>'.esc_html($url).'</small></td><td><strong>'.esc_html(strtoupper($lang)).'</strong></td><td><span class="mwd-status '.esc_attr($status).'">'.esc_html($status==='complete'?MWD_I18n::ui('complete',$lang):MWD_I18n::ui('in_process',$lang)).'</span></td><td><strong>'.esc_html($score).($score!=='—'?'/100':'').'</strong></td><td>'.esc_html($c).' / '.esc_html($h).'</td><td>'.esc_html($sum['coverage_label']??'—').'</td><td>'.esc_html(get_the_date('d/m/Y H:i')).'</td><td><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=mwd-reports&report='.$id)).'">'.esc_html(MWD_I18n::ui('open_report',$lang)).'</a></td></tr>';
        }wp_reset_postdata(); echo '</tbody></table></div></div>';
    }

    private static function tr($es,$ca,$lang){ return MWD_I18n::normalize_lang($lang)==='ca'?$ca:$es; }

    private static function report_detail($id) {
        $p=get_post($id);
        if(!$p||$p->post_type!=='mwd_report'){echo '<div class="notice notice-error"><p>Informe no encontrado.</p></div>';return;}
        $lang=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));
        $url=get_post_meta($id,'_mwd_url',true);
        $sum=(array)get_post_meta($id,'_mwd_summary',true);
        $metrics=(array)get_post_meta($id,'_mwd_metrics',true);
        $findings=(array)get_post_meta($id,'_mwd_findings',true);
        $pages=(array)get_post_meta($id,'_mwd_pages',true);
        if($lang==='ca'){foreach($findings as &$ff){$ff=MWD_I18n::translate_finding($ff,$lang);}unset($ff);}
        usort($findings,function($a,$b){$w=['critical'=>5,'high'=>4,'medium'=>3,'low'=>2,'info'=>1];return($w[$b['severity']]??0)<=>($w[$a['severity']]??0);});

        echo '<p><a href="'.esc_url(admin_url('admin.php?page=mwd-reports')).'">← '.esc_html(self::tr('Volver a informes','Tornar als informes',$lang)).'</a></p>';
        echo '<div class="mwd-admin-head"><div><h1>'.esc_html(MWD_Utils::host($url)).'</h1><p><a target="_blank" rel="noopener" href="'.esc_url($url).'">'.esc_html($url).'</a> · '.esc_html(self::tr('Cobertura','Cobertura',$lang)).' '.esc_html($sum['coverage_label']??'—').' ('.esc_html($sum['coverage']??'—').'%) · '.esc_html(strtoupper($lang)).'</p></div><div class="mwd-score-big">'.esc_html($sum['overall']??'—').'<span>/100</span></div></div>';
        $scores=$sum['scores']??[];
        echo '<div class="mwd-score-grid">';
        foreach(['performance','seo','accessibility','security','quality'] as $k){echo '<div><span>'.esc_html(MWD_I18n::category($k,$lang)).'</span><strong>'.esc_html($scores[$k]??'—').'</strong><i style="width:'.esc_attr((int)($scores[$k]??0)).'%"></i></div>';}
        echo '</div>';
        $export=wp_nonce_url(admin_url('admin-post.php?action=mwd_export_report&report='.$id),'mwd_export_report_'.$id);
        echo '<div class="mwd-admin-actions"><a class="button" href="'.esc_url($export).'">'.esc_html(self::tr('Exportar JSON técnico','Exportar JSON tècnic',$lang)).'</a><button class="button" onclick="window.print()">'.esc_html(self::tr('Imprimir / Guardar PDF','Imprimir / Desar PDF',$lang)).'</button><button class="button button-link-delete" data-mwd-delete="'.esc_attr($id).'" data-mwd-lang="'.esc_attr($lang).'">'.esc_html(self::tr('Eliminar informe','Eliminar informe',$lang)).'</button></div>';

        echo '<div class="mwd-panel"><h2>'.esc_html(self::tr('Cobertura del análisis','Cobertura de l’anàlisi',$lang)).'</h2><div class="mwd-engine-grid">';
        $eng=$sum['engines']??[];
        self::engine(self::tr('Auditor nativo','Auditor natiu',$lang),!empty($eng['native']),$lang);
        self::engine(self::tr('Chrome real móvil','Chrome real mòbil',$lang),!empty($eng['browser_mobile']),$lang);
        self::engine(self::tr('Chrome real escritorio','Chrome real escriptori',$lang),!empty($eng['browser_desktop']),$lang);
        self::engine(self::tr('Lighthouse móvil','Lighthouse mòbil',$lang),!empty($eng['lighthouse_mobile']),$lang);
        self::engine(self::tr('Lighthouse escritorio','Lighthouse escriptori',$lang),!empty($eng['lighthouse_desktop']),$lang);
        self::engine(self::tr('CrUX usuarios reales','CrUX usuaris reals',$lang),!empty($eng['crux']),$lang);
        echo '</div></div>';

        echo '<div class="mwd-panel"><h2>'.esc_html(MWD_I18n::ui('main_metrics',$lang)).'</h2><div class="mwd-metric-grid">';
        $home=$metrics['homepage']??[];
        self::metric(MWD_I18n::ui('response_html',$lang),isset($home['fetch_ms'])?$home['fetch_ms'].' ms':'—');
        self::metric('HTML',isset($home['html_bytes'])?size_format($home['html_bytes'],1):'—');
        self::metric(MWD_I18n::ui('dom_elements',$lang),$home['dom_elements']??'—');
        self::metric(self::tr('Profundidad DOM','Profunditat DOM',$lang),$home['dom_depth']??'—');
        self::metric('Scripts',$home['scripts']??'—');self::metric('CSS',$home['stylesheets']??'—');
        self::metric(MWD_I18n::ui('images',$lang),$home['images']??'—');
        self::metric(MWD_I18n::ui('third_party',$lang),$home['third_party_domains']??'—');
        self::metric(MWD_I18n::ui('compression',$lang),$home['content_encoding']?:MWD_I18n::ui('not_confirmed',$lang));
        self::metric('Cache-Control',$home['cache_control']?:self::tr('No detectado','No detectat',$lang));
        echo '</div></div>';

        $checks=(array)($sum['technical_checks']??[]);
        if($checks){
            echo '<div class="mwd-panel"><h2>'.esc_html(MWD_I18n::ui('technical_checks',$lang)).'</h2><div class="mwd-metric-grid">';
            $checkLabels=[
                'schema'=>MWD_I18n::ui('schema_markup',$lang),
                'sitemap'=>MWD_I18n::ui('xml_sitemap',$lang),
                'title'=>MWD_I18n::ui('title_tag',$lang),
                'description'=>MWD_I18n::ui('meta_description',$lang),
                'alt'=>MWD_I18n::ui('alt_attributes',$lang),
                'agentic'=>MWD_I18n::ui('agentic_navigation',$lang),
            ];
            foreach($checkLabels as $ck=>$label){
                $item=(array)($checks[$ck]??[]);
                $state=(string)($item['state']??'missing');
                $status=$state==='good'?MWD_I18n::ui('status_good',$lang):($state==='partial'?MWD_I18n::ui('status_partial',$lang):($state==='improvable'?MWD_I18n::ui('status_improvable',$lang):MWD_I18n::ui('status_missing',$lang)));
                $detail=trim((string)($item['detail']??''));
                self::metric($label,$status.($detail!==''?' · '.$detail:''));
            }
            echo '</div></div>';
        }

        foreach(['mobile'=>MWD_I18n::ui('mobile',$lang),'desktop'=>MWD_I18n::ui('desktop',$lang)] as $k=>$lab){
            $psi=$metrics['psi'][$k]??[]; if(empty($psi['available']))continue;
            echo '<div class="mwd-panel"><h2>PageSpeed / Lighthouse — '.esc_html($lab).'</h2><div class="mwd-metric-grid">';
            self::metric(MWD_I18n::ui('performance',$lang),$psi['performance'].'/100');self::metric(MWD_I18n::ui('accessibility',$lang),$psi['accessibility'].'/100');self::metric(MWD_I18n::ui('best_practices',$lang),$psi['best_practices'].'/100');self::metric('SEO',$psi['seo'].'/100');
            self::metric('LCP',isset($psi['lcp_ms'])?round($psi['lcp_ms']).' ms':'—');self::metric('CLS',isset($psi['cls'])?round($psi['cls'],3):'—');self::metric('TBT',isset($psi['tbt_ms'])?round($psi['tbt_ms']).' ms':'—');self::metric('Speed Index',isset($psi['speed_index_ms'])?round($psi['speed_index_ms']).' ms':'—');
            echo '</div>';self::render_opportunities($psi['opportunities']??[],$lang);echo '</div>';
        }
        $crux=$metrics['crux']??[];
        if(!empty($crux['available'])){
            $source=($crux['source']??'url')==='origin'?self::tr('datos agregados del origen','dades agregades de l’origen',$lang):self::tr('URL concreta','URL concreta',$lang);
            $cwv=!empty($crux['passes_cwv'])?self::tr('aprobados','aprovats',$lang):self::tr('requieren mejora','requereixen millora',$lang);
            echo '<div class="mwd-panel"><h2>CrUX — '.esc_html(self::tr('experiencia real de usuarios','experiència real d’usuaris',$lang)).' (p75)</h2><p>'.esc_html(self::tr('Fuente','Font',$lang)).': '.esc_html($source).' · Core Web Vitals: <strong>'.esc_html($cwv).'</strong></p><div class="mwd-metric-grid">';
            self::metric('LCP',isset($crux['lcp_ms'])?round($crux['lcp_ms']).' ms':'—');self::metric('INP',isset($crux['inp_ms'])?round($crux['inp_ms']).' ms':'—');self::metric('CLS',isset($crux['cls'])?round($crux['cls'],3):'—');self::metric('FCP',isset($crux['fcp_ms'])?round($crux['fcp_ms']).' ms':'—');self::metric('TTFB',isset($crux['ttfb_ms'])?round($crux['ttfb_ms']).' ms':'—');echo '</div></div>';
        }
        foreach(['mobile'=>MWD_I18n::ui('mobile',$lang),'desktop'=>MWD_I18n::ui('desktop',$lang)] as $browser_mode=>$browser_label){$browser=$metrics['browser'][$browser_mode]??[];if(!empty($browser['available']))self::render_browser_panel($browser,$browser_label,$lang);}

        echo '<div class="mwd-panel"><h2>'.esc_html(self::tr('Diagnóstico técnico detallado','Diagnòstic tècnic detallat',$lang)).'</h2><p>'.esc_html(self::tr('Ordenado por prioridad. Este detalle nunca se muestra al visitante.','Ordenat per prioritat. Aquest detall no es mostra mai al visitant.',$lang)).'</p><div class="mwd-findings">';
        if(!$findings)echo '<p>'.esc_html(self::tr('No se han registrado incidencias.','No s’han registrat incidències.',$lang)).'</p>';
        foreach($findings as $f){echo '<article class="mwd-finding sev-'.esc_attr($f['severity']).'"><div class="mwd-finding-top"><span>'.esc_html(strtoupper(MWD_I18n::severity($f['severity'],$lang))).'</span><em>'.esc_html(self::cat_label($f['category'],$lang)).'</em></div><h3>'.esc_html($f['title']).'</h3><p><strong>'.esc_html(self::tr('Evidencia','Evidència',$lang)).':</strong> '.esc_html($f['evidence']).'</p><p><strong>'.esc_html(self::tr('Recomendación','Recomanació',$lang)).':</strong> '.esc_html($f['recommendation']).'</p></article>';}
        echo '</div></div>';
        if($pages){echo '<div class="mwd-panel"><h2>'.esc_html(self::tr('Páginas internas muestreadas','Pàgines internes mostrejades',$lang)).'</h2><table class="widefat striped"><thead><tr><th>URL</th><th>HTTP</th><th>'.esc_html(self::tr('Respuesta','Resposta',$lang)).'</th><th>HTML</th></tr></thead><tbody>';foreach($pages as $pg){echo '<tr><td>'.esc_html($pg['url']).'</td><td>'.esc_html($pg['status']??'—').'</td><td>'.esc_html(($pg['ms']??'—').' ms').'</td><td>'.esc_html(isset($pg['bytes'])?size_format($pg['bytes'],1):'—').'</td></tr>';}echo '</tbody></table></div>';}
    }

    private static function render_browser_panel($b,$label,$lang){
        $tim=(array)($b['timings']??[]);$net=(array)($b['network']??[]);$cov=(array)($b['coverage']??[]);$mt=(array)($b['main_thread']??[]);$con=(array)($b['console']??[]);$lcp=(array)($b['lcp']??[]);
        echo '<div class="mwd-panel"><h2>Chrome real — '.esc_html($label).'</h2><p>'.esc_html(self::tr('Medición directa en navegador controlado. Permite localizar recursos, errores y trabajo JavaScript que una auditoría HTML no puede observar.','Mesura directa en navegador controlat. Permet localitzar recursos, errors i feina JavaScript que una auditoria HTML no pot observar.',$lang)).'</p><div class="mwd-metric-grid">';
        self::metric('LCP',isset($tim['lcpMs'])&&$tim['lcpMs']!==null?round($tim['lcpMs']).' ms':'—');self::metric('FCP',isset($tim['fcpMs'])&&$tim['fcpMs']!==null?round($tim['fcpMs']).' ms':'—');self::metric('CLS',isset($tim['cls'])&&$tim['cls']!==null?round($tim['cls'],3):'—');self::metric('TTFB',isset($tim['ttfbMs'])&&$tim['ttfbMs']!==null?round($tim['ttfbMs']).' ms':'—');
        self::metric(self::tr('Peticiones','Peticions',$lang),$net['requestCount']??'—');self::metric(self::tr('Transferido','Transferit',$lang),isset($net['totalTransferBytes'])?size_format($net['totalTransferBytes'],1):'—');self::metric(self::tr('Terceros','Tercers',$lang),$net['thirdPartyRequests']??'—');self::metric(self::tr('Fallidas','Fallides',$lang),$net['failedRequests']??'—');
        self::metric(self::tr('JS no usado','JS no utilitzat',$lang),isset($cov['js']['unusedPct'])?round($cov['js']['unusedPct']).'%':'—');self::metric(self::tr('CSS no usado','CSS no utilitzat',$lang),isset($cov['css']['unusedPct'])?round($cov['css']['unusedPct']).'%':'—');self::metric(self::tr('Tareas largas','Tasques llargues',$lang),$mt['longTaskCount']??'—');self::metric(self::tr('Bloqueo acumulado','Bloqueig acumulat',$lang),isset($mt['longTaskTotalMs'])?round($mt['longTaskTotalMs']).' ms':'—');echo '</div>';
        if(!empty($lcp['selector']))echo '<div class="mwd-tech-callout"><strong>'.esc_html(self::tr('Elemento LCP','Element LCP',$lang)).':</strong> <code>'.esc_html($lcp['selector']).'</code>'.(!empty($lcp['url'])?' <span>· '.esc_html($lcp['url']).'</span>':'').'</div>';
        echo '<div class="mwd-browser-subgrid"><div><h3>'.esc_html(self::tr('Cobertura de código','Cobertura de codi',$lang)).'</h3><p><strong>JavaScript:</strong> '.esc_html(isset($cov['js']['totalBytes'])?size_format((int)$cov['js']['totalBytes'],1):'—').' '.esc_html(self::tr('analizados','analitzats',$lang)).' · '.esc_html(isset($cov['js']['unusedPct'])?round($cov['js']['unusedPct']).'% '.self::tr('sin uso','sense ús',$lang):'—').'</p><p><strong>CSS:</strong> '.esc_html(isset($cov['css']['totalBytes'])?size_format((int)$cov['css']['totalBytes'],1):'—').' '.esc_html(self::tr('analizados','analitzats',$lang)).' · '.esc_html(isset($cov['css']['unusedPct'])?round($cov['css']['unusedPct']).'% '.self::tr('sin uso','sense ús',$lang):'—').'</p></div>';
        echo '<div><h3>'.esc_html(self::tr('Hilo principal','Fil principal',$lang)).'</h3><p><strong>Script:</strong> '.esc_html(isset($mt['scriptDurationMs'])?round($mt['scriptDurationMs']).' ms':'—').' · <strong>Task:</strong> '.esc_html(isset($mt['taskDurationMs'])?round($mt['taskDurationMs']).' ms':'—').'</p><p><strong>'.esc_html(self::tr('Nodos','Nodes',$lang)).':</strong> '.esc_html($mt['nodes']??'—').' · <strong>Heap JS:</strong> '.esc_html(isset($mt['jsHeapUsedBytes'])?size_format((int)$mt['jsHeapUsedBytes'],1):'—').'</p></div></div>';
        if(!empty($b['screenshots'])){echo '<h3>'.esc_html(self::tr('Filmstrip de carga','Filmstrip de càrrega',$lang)).'</h3><div class="mwd-filmstrip">';foreach($b['screenshots'] as $shot){echo '<figure><img src="'.esc_url($shot['url']).'" alt="'.esc_attr($shot['label']).'"><figcaption>'.esc_html($shot['label']).' · '.esc_html($shot['atMs']).' ms</figcaption></figure>';}echo '</div>';}
        if(!empty($net['thirdPartyDomains'])){echo '<h3>'.esc_html(self::tr('Dominios de terceros','Dominis de tercers',$lang)).'</h3><div class="mwd-domain-chips">';foreach(array_slice($net['thirdPartyDomains'],0,20) as $host)echo '<code>'.esc_html($host).'</code>';echo '</div>';}
        if(!empty($mt['longTasks'])){echo '<h3>'.esc_html(self::tr('Tareas largas principales','Tasques llargues principals',$lang)).'</h3><table class="widefat striped mwd-longtasks"><thead><tr><th>'.esc_html(self::tr('Inicio','Inici',$lang)).'</th><th>'.esc_html(self::tr('Duración','Durada',$lang)).'</th><th>'.esc_html(self::tr('Tipo','Tipus',$lang)).'</th></tr></thead><tbody>';foreach(array_slice($mt['longTasks'],0,12) as $task)echo '<tr><td>'.esc_html(round((float)($task['startMs']??0))).' ms</td><td><strong>'.esc_html(round((float)($task['durationMs']??0))).' ms</strong></td><td>'.esc_html($task['name']??'longtask').'</td></tr>';echo '</tbody></table>';}
        $console_count=count((array)($con['errors']??[]))+count((array)($con['pageErrors']??[]));if($console_count){echo '<h3>'.esc_html(self::tr('Errores de consola','Errors de consola',$lang)).'</h3><div class="mwd-console-list">';foreach(array_slice(array_merge((array)($con['pageErrors']??[]),(array)($con['errors']??[])),0,12) as $msg)echo '<code>'.esc_html($msg).'</code>';echo '</div>';}
        $wf=(array)($net['waterfall']??[]);if($wf){usort($wf,function($a,$b){return($a['startMs']??0)<=>($b['startMs']??0);});$maxEnd=1;foreach($wf as $r)$maxEnd=max($maxEnd,(float)($r['startMs']??0)+(float)($r['durationMs']??0));echo '<h3>Waterfall '.esc_html(self::tr('de red','de xarxa',$lang)).'</h3><div class="mwd-table-scroll"><table class="widefat striped mwd-waterfall"><thead><tr><th>'.esc_html(self::tr('Inicio','Inici',$lang)).'</th><th>'.esc_html(self::tr('Duración','Durada',$lang)).'</th><th>HTTP</th><th>'.esc_html(self::tr('Tipo','Tipus',$lang)).'</th><th>'.esc_html(self::tr('Transferencia','Transferència',$lang)).'</th><th>Timeline</th><th>'.esc_html(self::tr('Recurso','Recurs',$lang)).'</th></tr></thead><tbody>';foreach(array_slice($wf,0,80) as $r){$cls=!empty($r['failed'])?' class="mwd-row-failed"':'';$left=min(99,max(0,((float)($r['startMs']??0)/$maxEnd)*100));$width=min(100-$left,max(.8,((float)($r['durationMs']??0)/$maxEnd)*100));echo '<tr'.$cls.'><td>'.esc_html(round((float)($r['startMs']??0))).' ms</td><td>'.esc_html(round((float)($r['durationMs']??0))).' ms</td><td>'.esc_html($r['status']??'—').'</td><td>'.esc_html($r['type']??'').'</td><td>'.esc_html(isset($r['transferBytes'])?size_format((int)$r['transferBytes'],1):'—').'</td><td><div class="mwd-wf-track"><i style="left:'.esc_attr(round($left,2)).'%;width:'.esc_attr(round($width,2)).'%"></i></div></td><td><code>'.esc_html($r['url']??'').'</code></td></tr>';}echo '</tbody></table></div>';}
        echo '</div>';
    }

    private static function render_opportunities($items,$lang='es'){
        if(!$items)return;
        echo '<h3>'.esc_html(self::tr('Oportunidades Lighthouse priorizadas','Oportunitats Lighthouse prioritzades',$lang)).'</h3><table class="widefat striped mwd-opps"><thead><tr><th>'.esc_html(self::tr('Oportunidad','Oportunitat',$lang)).'</th><th>'.esc_html(self::tr('Indicador','Indicador',$lang)).'</th><th>'.esc_html(self::tr('Ahorro estimado','Estalvi estimat',$lang)).'</th></tr></thead><tbody>';
        foreach(array_slice($items,0,10) as $o){$save=[];if(!empty($o['savings_ms']))$save[]=number_format_i18n($o['savings_ms']).' ms';if(!empty($o['savings_bytes']))$save[]=size_format($o['savings_bytes'],1);$title=$o['title']??$o['id'];$display=$o['display']??'';if($lang==='ca'){$title=MWD_I18n::to_ca($title);$display=MWD_I18n::to_ca($display);}echo '<tr><td><strong>'.esc_html($title).'</strong></td><td>'.esc_html($display).'</td><td>'.esc_html($save?implode(' · ',$save):'—').'</td></tr>';}
        echo '</tbody></table>';
    }
    private static function metric($label,$value){echo '<div class="mwd-metric"><span>'.esc_html($label).'</span><strong>'.esc_html($value).'</strong></div>';}
    private static function kpi($label,$value){echo '<div><span>'.esc_html($label).'</span><strong>'.esc_html($value).'</strong></div>';}
    private static function engine($label,$ok,$lang='es'){echo '<div class="'.($ok?'ok':'off').'"><i></i><span>'.esc_html($label).'</span><strong>'.esc_html($ok?MWD_I18n::ui('active',$lang):MWD_I18n::ui('unavailable',$lang)).'</strong></div>';}
    private static function cat_label($c,$lang='es'){return MWD_I18n::category($c,$lang);}

    public static function settings_page() {
        if(!current_user_can('manage_options'))return;$s=MWD_Utils::settings();$q=MWD_Utils::quota_snapshot();
        echo '<div class="wrap mwd-admin"><h1>Configuración — Website Doctor</h1><form method="post" action="options.php">';settings_fields('mwd_settings_group');
        echo '<div class="mwd-panel mwd-settings"><h2>Experiencia pública</h2>';
        self::field('brand_label','Marca / etiqueta',$s['brand_label']);
        echo '<p class="description">Opcionalmente puedes mostrar un formulario o CTA al final del informe pasando el atributo <code>cta_shortcode</code> al shortcode o usando el filtro <code>gwd_cta_html</code>.</p>';
        echo '<h2>Profundidad y protección antiabuso</h2>'; self::field('max_pages','Máximo de páginas internas (2–8)',$s['max_pages'],'number',2,8); self::field('rate_limit_hourly','Análisis por IP y hora',$s['rate_limit_hourly'],'number',1,60); self::field('rate_limit_daily','Análisis por IP y día',$s['rate_limit_daily'],'number',1,200); self::field('global_daily_limit','Límite global diario',$s['global_daily_limit'],'number',1,5000); self::field('domain_cooldown_minutes','Minutos antes de repetir el mismo dominio',$s['domain_cooldown_minutes'],'number',0,120);
        echo '<p class="description">Hoy se han iniciado '.esc_html($q['global_today']).' análisis de un máximo global de '.esc_html($q['global_daily_limit']).'. Los administradores no consumen estos límites.</p>';
        echo '<h2>APIs de Google</h2>';self::field('google_api_key','PageSpeed Insights API key',$s['google_api_key'],'password');self::field('crux_api_key','Chrome UX Report API key (opcional)',$s['crux_api_key'],'password');
        echo '<p class="description">Puedes dejar CrUX vacío para reutilizar la misma API key de Google, siempre que esa clave tenga habilitada también Chrome UX Report API. PageSpeed aporta Lighthouse de laboratorio; CrUX aporta experiencia real cuando Google dispone de suficientes datos.</p>';
        echo '<hr><h2>Motor Chrome real (opcional, recomendado)</h2><p>Conecta Website Doctor con un Browser Engine externo (Chrome/Puppeteer) para obtener waterfall, consola, cobertura JS/CSS, tareas largas, elemento LCP y capturas reales.</p>';
        echo '<label class="mwd-setting mwd-check"><input type="checkbox" name="mwd_settings[browser_engine_enabled]" value="1" '.checked(!empty($s['browser_engine_enabled']),true,false).'> <span>Activar motor Chrome real</span></label>';
        self::field('browser_engine_url','URL HTTPS del motor',$s['browser_engine_url'],'url');
        self::password_field('browser_engine_secret','Secreto compartido HMAC',!empty($s['browser_engine_secret']));
        self::select_field('browser_engine_mode','Dispositivos',['mobile'=>'Solo móvil (recomendado)','desktop'=>'Solo escritorio','both'=>'Móvil + escritorio'],$s['browser_engine_mode']);
        self::field('browser_engine_timeout','Timeout por análisis (20–55 s)',$s['browser_engine_timeout'],'number',20,55);
        echo '<p><button type="button" class="button" data-mwd-test-engine>Probar conexión con Chrome</button> <span data-mwd-engine-result></span></p>';
        echo '<p class="description">El análisis público seguirá funcionando aunque este motor esté apagado. Para seguridad, el servicio debe estar aislado y usar HTTPS.</p></div>';submit_button('Guardar configuración');echo '</form></div>';
    }
    private static function field($name,$label,$value,$type='text',$min=null,$max=null){$extra='';if($type==='number'){if($min!==null)$extra.=' min="'.esc_attr($min).'"';if($max!==null)$extra.=' max="'.esc_attr($max).'"';}echo '<label class="mwd-setting"><span>'.esc_html($label).'</span><input type="'.esc_attr($type).'" name="mwd_settings['.esc_attr($name).']" value="'.esc_attr($value).'"'.$extra.'></label>';}
    private static function textarea($name,$label,$value){echo '<label class="mwd-setting"><span>'.esc_html($label).'</span><textarea name="mwd_settings['.esc_attr($name).']" rows="4">'.esc_textarea($value).'</textarea></label>';}
    private static function password_field($name,$label,$configured=false){echo '<label class="mwd-setting"><span>'.esc_html($label).'</span><input type="password" name="mwd_settings['.esc_attr($name).']" value="" autocomplete="new-password" placeholder="'.($configured?'Configurado — deja vacío para conservarlo':'Introduce un secreto largo y aleatorio').'"></label>';}
    private static function select_field($name,$label,$options,$value){echo '<label class="mwd-setting"><span>'.esc_html($label).'</span><select name="mwd_settings['.esc_attr($name).']">';foreach($options as $k=>$v)echo '<option value="'.esc_attr($k).'" '.selected($value,$k,false).'>'.esc_html($v).'</option>';echo '</select></label>';}

    public static function ajax_test_browser_engine(){check_ajax_referer('mwd_admin','nonce');if(!current_user_can('manage_options'))wp_send_json_error(['message'=>'No autorizado.'],403);$r=MWD_Browser_Engine::healthcheck();if(is_wp_error($r))wp_send_json_error(['message'=>$r->get_error_message()]);wp_send_json_success(['message'=>'Motor disponible · '.sanitize_text_field((string)($r['version']??'versión no indicada'))]);}

    public static function ajax_delete_report(){check_ajax_referer('mwd_admin','nonce');if(!current_user_can('manage_options'))wp_send_json_error();$id=absint($_POST['id']??0);$p=get_post($id);if(!$p||$p->post_type!=='mwd_report')wp_send_json_error();wp_delete_post($id,true);wp_send_json_success();}

    public static function export_report(){
        if(!current_user_can('manage_options'))wp_die('No autorizado.');$id=absint($_GET['report']??0);check_admin_referer('mwd_export_report_'.$id);$p=get_post($id);if(!$p||$p->post_type!=='mwd_report')wp_die('Informe no encontrado.');
        $data=['version'=>MWD_VERSION,'lang'=>MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true)),'url'=>get_post_meta($id,'_mwd_url',true),'created'=>get_post_meta($id,'_mwd_created',true),'completed'=>get_post_meta($id,'_mwd_completed',true),'summary'=>get_post_meta($id,'_mwd_summary',true),'metrics'=>get_post_meta($id,'_mwd_metrics',true),'pages'=>get_post_meta($id,'_mwd_pages',true),'findings'=>get_post_meta($id,'_mwd_findings',true)];
        nocache_headers();header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="website-doctor-'.sanitize_file_name(MWD_Utils::host($data['url'])).'-'.$id.'.json"');echo wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);exit;
    }
}
