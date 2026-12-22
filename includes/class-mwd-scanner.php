<?php
if (!defined('ABSPATH')) { exit; }

final class MWD_Scanner {
    public static function create_report($url, $lang = 'es') {
        $lang = MWD_I18n::normalize_lang($lang);
        $host = MWD_Utils::host($url);
        $id = wp_insert_post([
            'post_type' => 'mwd_report',
            'post_status' => 'private',
            'post_title' => sprintf('%s — %s', $host ?: $url, wp_date('d/m/Y H:i')),
        ], true);
        if (is_wp_error($id)) { return $id; }
        $token = wp_generate_password(32, false, false);
        update_post_meta($id, '_mwd_token_hash', wp_hash_password($token));
        update_post_meta($id, '_mwd_url', esc_url_raw($url));
        update_post_meta($id, '_mwd_lang', $lang);
        update_post_meta($id, '_mwd_created', time());
        update_post_meta($id, '_mwd_status', 'running');
        update_post_meta($id, '_mwd_findings', []);
        update_post_meta($id, '_mwd_pages', []);
        update_post_meta($id, '_mwd_metrics', []);
        update_post_meta($id, '_mwd_stages', []);
        update_post_meta($id, '_mwd_source_hash', MWD_Utils::client_ip_hash());
        update_post_meta($id, '_mwd_user_agent', sanitize_text_field(substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250)));
        return ['id'=>$id, 'token'=>$token];
    }

    public static function validate_job($id, $token) {
        $post = get_post((int)$id);
        if (!$post || $post->post_type !== 'mwd_report') { return new WP_Error('job', 'Análisis no encontrado.'); }
        $hash = (string)get_post_meta($id, '_mwd_token_hash', true);
        if (!$hash || !wp_check_password((string)$token, $hash)) { return new WP_Error('job_token', 'Token de análisis no válido.'); }
        $created = (int)get_post_meta($id, '_mwd_created', true);
        if ($created && (time() - $created) > 2 * HOUR_IN_SECONDS) { return new WP_Error('job_expired', 'Este análisis ha caducado. Inicia uno nuevo.'); }
        return true;
    }

    public static function run_stage($id, $stage) {
        $allowed = ['homepage','site','browser_mobile','browser_desktop','psi_mobile','psi_desktop','crux','finalize'];
        if (!in_array($stage, $allowed, true)) { return new WP_Error('stage', 'Fase de análisis no válida.'); }
        $states = (array)get_post_meta($id, '_mwd_stages', true);
        $order=['homepage','site','browser_mobile','browser_desktop','psi_mobile','psi_desktop','crux','finalize'];
        $idx=array_search($stage,$order,true);
        if ($idx>0) { $prev=$order[$idx-1]; if (($states[$prev]['status']??'')!=='done') return new WP_Error('stage_order','El análisis debe completarse en orden.'); }
        if (($states[$stage]['status'] ?? '') === 'done') { return ['ok'=>true,'cached'=>true]; }
        if (($states[$stage]['status'] ?? '') === 'running' && (time() - (int)($states[$stage]['time'] ?? 0)) < 90) {
            return new WP_Error('stage_busy', 'Esta fase del análisis ya está en ejecución.');
        }
        $states[$stage] = ['status'=>'running','time'=>time()];
        update_post_meta($id, '_mwd_stages', $states);
        $url = (string)get_post_meta($id, '_mwd_url', true);
        switch ($stage) {
            case 'homepage': $result = self::scan_homepage($id, $url); break;
            case 'site': $result = self::scan_site($id, $url); break;
            case 'browser_mobile': $result = self::scan_browser($id, $url, 'mobile'); break;
            case 'browser_desktop': $result = self::scan_browser($id, $url, 'desktop'); break;
            case 'psi_mobile': $result = self::scan_psi($id, $url, 'mobile'); break;
            case 'psi_desktop': $result = self::scan_psi($id, $url, 'desktop'); break;
            case 'crux': $result = self::scan_crux_stage($id, $url); break;
            case 'finalize': $result = self::finalize($id, $url); break;
            default: $result = new WP_Error('stage', 'Fase de análisis no válida.');
        }
        $states = (array)get_post_meta($id, '_mwd_stages', true);
        $states[$stage] = ['status'=>is_wp_error($result)?'error':'done','time'=>time()];
        update_post_meta($id, '_mwd_stages', $states);
        return $result;
    }

    private static function add_findings($id, $new) {
        $all = (array)get_post_meta($id, '_mwd_findings', true);
        foreach ((array)$new as $f) { if (is_array($f)) { $all[] = $f; } }
        update_post_meta($id, '_mwd_findings', $all);
    }

    private static function merge_metrics($id, $new) {
        $all = (array)get_post_meta($id, '_mwd_metrics', true);
        $all = array_replace_recursive($all, (array)$new);
        update_post_meta($id, '_mwd_metrics', $all);
    }

    private static function scan_homepage($id, $url) {
        $t0 = microtime(true);
        $res = MWD_Utils::safe_get($url);
        $elapsed = round((microtime(true) - $t0) * 1000);
        if (is_wp_error($res)) {
            self::add_findings($id, [MWD_Utils::finding('performance','critical','La página principal no responde correctamente', $res->get_error_message(), 'Revisar DNS, SSL, servidor y disponibilidad antes de cualquier optimización.', 'La web presenta un problema grave de disponibilidad.')]);
            self::merge_metrics($id, ['homepage'=>['fetch_ms'=>$elapsed,'status'=>0]]);
            return ['ok'=>true];
        }
        $code = (int)wp_remote_retrieve_response_code($res);
        $body = (string)wp_remote_retrieve_body($res);
        $headers = wp_remote_retrieve_headers($res);
        $final_url = $url;
        $findings = [];
        if ($code < 200 || $code >= 400) {
            $findings[] = MWD_Utils::finding('performance','critical','Código HTTP problemático', 'La portada respondió con HTTP ' . $code . '.', 'Corregir el estado HTTP y asegurar una respuesta 200 para la URL canónica.', 'La respuesta del servidor necesita atención prioritaria.');
        }
        if ($elapsed > 2500) $findings[] = MWD_Utils::finding('performance','high','Respuesta inicial muy lenta', 'La descarga HTML desde el servidor tardó aproximadamente ' . $elapsed . ' ms.', 'Revisar hosting, caché de página, backend y dependencias externas. Confirmar después con Lighthouse/CrUX.', 'La velocidad inicial de respuesta tiene un margen importante de mejora.');
        elseif ($elapsed > 1200) $findings[] = MWD_Utils::finding('performance','medium','Respuesta inicial mejorable', 'La descarga HTML tardó aproximadamente ' . $elapsed . ' ms.', 'Optimizar caché, backend y entrega del documento principal.', 'La respuesta inicial puede optimizarse.');

        $content_type = (string)$headers['content-type'];
        if (stripos($content_type, 'text/html') === false) {
            $findings[] = MWD_Utils::finding('quality','high','El destino no devuelve HTML', 'Content-Type: ' . $content_type, 'Revisar la URL analizada y la respuesta del servidor.', 'La URL no se está entregando como una página web HTML normal.');
        }
        $header_findings = self::analyze_headers($url, $headers);
        $findings = array_merge($findings, $header_findings);

        $analysis = self::analyze_html($url, $body, true);
        $findings = array_merge($findings, $analysis['findings']);

        self::add_findings($id, $findings);
        self::merge_metrics($id, [
            'homepage'=>[
                'fetch_ms'=>$elapsed,
                'status'=>$code,
                'html_bytes'=>strlen($body),
                'content_type'=>$content_type,
                'content_encoding'=>(string)($headers['content-encoding'] ?? ''),
                'cache_control'=>(string)($headers['cache-control'] ?? ''),
                'server'=>(string)($headers['server'] ?? ''),
                'dom_elements'=>$analysis['metrics']['dom_elements'] ?? null,
                'dom_depth'=>$analysis['metrics']['dom_depth'] ?? null,
                'scripts'=>$analysis['metrics']['scripts'] ?? null,
                'stylesheets'=>$analysis['metrics']['stylesheets'] ?? null,
                'images'=>$analysis['metrics']['images'] ?? null,
                'third_party_domains'=>$analysis['metrics']['third_party_domains'] ?? null,
            ],
            'discovered_links'=>$analysis['links'],
            'resource_urls'=>$analysis['resources'],
            'checks'=>['homepage'=>$analysis['checks'] ?? []],
        ]);

        // Deeper CSS/JS inspection from a small same-origin sample.
        $resource_findings = self::analyze_resources($url, $analysis['resources']);
        self::add_findings($id, $resource_findings);
        return ['ok'=>true];
    }

    private static function analyze_headers($url, $headers) {
        $f = [];
        $scheme = strtolower((string)wp_parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'https') {
            $f[] = MWD_Utils::finding('security','critical','La web no usa HTTPS', 'La URL analizada utiliza HTTP.', 'Forzar HTTPS en todo el sitio y redirigir HTTP a HTTPS.', 'La conexión segura HTTPS debe corregirse.');
        }
        $needed = [
            'strict-transport-security' => ['medium','HSTS no detectado','Activar Strict-Transport-Security cuando todo el sitio funcione exclusivamente por HTTPS.'],
            'content-security-policy' => ['low','CSP no detectada','Valorar una Content-Security-Policy compatible con el sitio para reducir el impacto de inyecciones.'],
            'x-content-type-options' => ['low','X-Content-Type-Options no detectado','Añadir X-Content-Type-Options: nosniff.'],
            'referrer-policy' => ['low','Referrer-Policy no detectada','Definir una política de referrer apropiada.'],
            'permissions-policy' => ['low','Permissions-Policy no detectada','Limitar APIs del navegador no necesarias mediante Permissions-Policy.'],
            'cross-origin-opener-policy' => ['low','Cross-Origin-Opener-Policy no detectada','Valorar COOP cuando sea compatible con integraciones y ventanas externas.'],
        ];
        foreach ($needed as $h=>$cfg) {
            if (empty($headers[$h])) $f[] = MWD_Utils::finding('security',$cfg[0],$cfg[1],'No aparece la cabecera HTTP ' . $h . '.',$cfg[2],'Las cabeceras de protección del navegador pueden reforzarse.');
        }
        $cache = (string)($headers['cache-control'] ?? '');
        if (!$cache) $f[] = MWD_Utils::finding('performance','medium','Política de caché del documento no visible','No se detecta Cache-Control en la respuesta HTML.','Configurar caché apropiada para HTML teniendo en cuenta usuarios autenticados y contenido dinámico.','La política de caché puede mejorarse.');
        if (!empty($headers['server'])) $f[] = MWD_Utils::finding('security','info','Servidor identificado en cabeceras','Server: ' . (string)$headers['server'],'No es un fallo crítico, pero puede minimizarse la exposición de información de infraestructura.','');
        return $f;
    }

    private static function analyze_html($url, $html, $collect_links = false) {
        $findings=[]; $links=[]; $resources=['css'=>[],'js'=>[],'images'=>[],'fonts'=>[]];
        $metrics=['dom_elements'=>0,'dom_depth'=>0,'scripts'=>0,'stylesheets'=>0,'images'=>0,'third_party_domains'=>0];
        $checks=[
            'title'=>['present'=>false,'length'=>0],
            'description'=>['present'=>false,'length'=>0],
            'schema'=>['count'=>0,'valid'=>0,'invalid'=>0,'types'=>[]],
            'alt'=>['total'=>0,'with_alt'=>0,'coverage'=>100],
            'agentic_markup'=>false,
        ];
        if ($html === '') return compact('findings','links','resources','metrics','checks');
        if (strlen($html) > 700000) $findings[] = MWD_Utils::finding('performance','medium','HTML excesivamente pesado','El documento HTML pesa aproximadamente ' . size_format(strlen($html),1) . '.','Reducir HTML generado, componentes repetidos y marcado innecesario.','La página entrega más código HTML del recomendable.');

        if (!class_exists('DOMDocument')) {
            $findings[] = MWD_Utils::finding('quality','info','Extensión DOM no disponible en el servidor Meridian','El servidor que ejecuta Website Doctor no dispone de DOMDocument.','Activar la extensión PHP DOM/XML para enriquecer el análisis nativo.','');
            return compact('findings','links','resources','metrics','checks');
        }
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        @$doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        $xp = new DOMXPath($doc);
        $nodes = $xp->query('//*');
        $metrics['dom_elements'] = $nodes ? $nodes->length : 0;
        $metrics['dom_depth'] = self::max_dom_depth($doc->documentElement, 0);
        if ($metrics['dom_elements'] > 2200) $findings[] = MWD_Utils::finding('quality','high','DOM muy grande','Se han detectado aproximadamente ' . $metrics['dom_elements'] . ' elementos HTML.','Simplificar contenedores, widgets, plantillas y componentes repetidos.','La estructura de la página es más pesada de lo aconsejable.');
        elseif ($metrics['dom_elements'] > 1400) $findings[] = MWD_Utils::finding('quality','medium','DOM grande','Se han detectado aproximadamente ' . $metrics['dom_elements'] . ' elementos HTML.','Reducir anidación y elementos no esenciales.','La estructura HTML puede simplificarse.');
        if ($metrics['dom_depth'] > 24) $findings[] = MWD_Utils::finding('quality','medium','DOM excesivamente profundo','Profundidad máxima aproximada: ' . $metrics['dom_depth'] . ' niveles.','Reducir contenedores anidados y revisar constructores visuales en zonas complejas.','La estructura HTML tiene una anidación elevada.');

        $htmlEl = $doc->getElementsByTagName('html')->item(0);
        if (!$htmlEl || !$htmlEl->getAttribute('lang')) $findings[] = MWD_Utils::finding('accessibility','medium','Idioma de página no declarado','No se detecta atributo lang en <html>.','Declarar correctamente el idioma principal del documento.','La accesibilidad semántica puede mejorar.');
        $viewport = $xp->query('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="viewport"]');
        if (!$viewport || !$viewport->length) $findings[] = MWD_Utils::finding('quality','high','Viewport móvil no definido','No se detecta meta viewport.','Añadir un viewport responsive correcto.','La adaptación móvil necesita atención.');

        $titleNode = $doc->getElementsByTagName('title')->item(0);
        $title = $titleNode ? trim($titleNode->textContent) : '';
        $title_len = $title !== '' ? (function_exists('mb_strlen') ? mb_strlen($title) : strlen($title)) : 0;
        $checks['title']=['present'=>$title!=='','length'=>$title_len];
        if ($title === '') $findings[] = MWD_Utils::finding('seo','high','Falta el título SEO','No se detecta <title>.','Añadir un título único y descriptivo.','La página necesita reforzar su información SEO principal.');
        elseif ($title_len < 20 || $title_len > 65) $findings[] = MWD_Utils::finding('seo','low','Longitud del título mejorable','Título detectado: ' . $title_len . ' caracteres.','Ajustar el título para que sea descriptivo, natural y manejable en resultados de búsqueda.','El título puede optimizarse.');
        $desc='';
        foreach ($xp->query('//meta') as $m) if (strtolower($m->getAttribute('name'))==='description') { $desc=trim($m->getAttribute('content')); break; }
        $desc_len = $desc !== '' ? (function_exists('mb_strlen') ? mb_strlen($desc) : strlen($desc)) : 0;
        $checks['description']=['present'=>$desc!=='','length'=>$desc_len];
        if ($desc==='') $findings[] = MWD_Utils::finding('seo','medium','Falta meta description','No se detecta meta description.','Añadir una descripción única, útil y orientada a la intención de búsqueda.','La presentación de la página en buscadores puede mejorarse.');
        elseif ($desc_len < 70 || $desc_len > 180) $findings[] = MWD_Utils::finding('seo','low','Longitud de meta description mejorable','Descripción detectada: ' . $desc_len . ' caracteres.','Revisar la descripción para comunicar mejor el contenido y propuesta de valor.','La descripción SEO puede afinarse.');
        $h1 = $doc->getElementsByTagName('h1')->length;
        if ($h1===0) $findings[] = MWD_Utils::finding('seo','medium','No se detecta H1','La página no contiene encabezado H1.','Añadir un H1 principal claro y coherente con el contenido.','La jerarquía de contenidos puede reforzarse.');
        elseif ($h1>1) $findings[] = MWD_Utils::finding('seo','low','Múltiples H1','Se detectan ' . $h1 . ' encabezados H1.','Revisar la jerarquía; varios H1 no son necesariamente inválidos, pero deben responder a una estructura semántica clara.','La jerarquía de encabezados merece una revisión.');
        $canonical = $xp->query('//link[translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="canonical"]');
        if (!$canonical || !$canonical->length) $findings[] = MWD_Utils::finding('seo','medium','Canonical no detectado','No aparece <link rel="canonical">.','Definir la URL canónica de la página.','La señal canónica de la página puede mejorarse.');

        $robotsNoindex=false;
        foreach ($xp->query('//meta') as $m) {
            if (strtolower($m->getAttribute('name'))==='robots' && stripos($m->getAttribute('content'),'noindex')!==false) $robotsNoindex=true;
        }
        if ($robotsNoindex) $findings[] = MWD_Utils::finding('seo','critical','La página solicita no indexarse','Se detecta meta robots noindex.','Confirmar si el noindex es intencionado; si no lo es, retirarlo.','La visibilidad en buscadores está bloqueada en esta página.');

        $schemaCount=0; $schemaBad=0; $schemaTypes=[];
        foreach ($xp->query('//script[@type="application/ld+json"]') as $s) {
            $schemaCount++; $json=trim($s->textContent); $decoded=json_decode($json,true);
            if ($decoded===null && json_last_error()!==JSON_ERROR_NONE) { $schemaBad++; continue; }
            self::collect_schema_types($decoded,$schemaTypes);
        }
        $microNodes=$xp->query('//*[@itemscope or @itemtype]');
        $rdfaNodes=$xp->query('//*[@typeof or @vocab]');
        $microCount=$microNodes?$microNodes->length:0;
        $rdfaCount=$rdfaNodes?$rdfaNodes->length:0;
        $schemaPresent=($schemaCount+$microCount+$rdfaCount)>0;
        $checks['schema']=[
            'count'=>$schemaCount,
            'valid'=>max(0,$schemaCount-$schemaBad),
            'invalid'=>$schemaBad,
            'microdata'=>$microCount,
            'rdfa'=>$rdfaCount,
            'present'=>$schemaPresent,
            'types'=>array_values(array_keys($schemaTypes)),
        ];
        if (!$schemaPresent) $findings[] = MWD_Utils::finding('seo','low','Schema.org Markup no detectado','No se han detectado JSON-LD, Microdata ni RDFa de schema.org.','Valorar schema.org apropiado para la entidad y el contenido, sin inventar información.','Los datos estructurados pueden reforzarse.');
        if ($schemaBad) $findings[] = MWD_Utils::finding('seo','high','JSON-LD con errores de sintaxis','Bloques JSON-LD inválidos: ' . $schemaBad . '.','Corregir el JSON-LD y validarlo con herramientas de datos estructurados.','Hay datos estructurados que necesitan corrección.');

        $images=$doc->getElementsByTagName('img'); $metrics['images']=$images->length;
        $missingAlt=0; $missingDims=0; $notLazy=0; $legacyFmt=0;
        foreach ($images as $img) {
            if (!$img->hasAttribute('alt')) $missingAlt++;
            if (!$img->getAttribute('width') || !$img->getAttribute('height')) $missingDims++;
            $loading=strtolower($img->getAttribute('loading')); if ($loading!=='lazy') $notLazy++;
            $src=$img->getAttribute('src'); if ($src) {
                $abs=MWD_Utils::absolutize($url,$src); if ($abs) $resources['images'][]=$abs;
                $path=strtolower((string)wp_parse_url($src,PHP_URL_PATH));
                if (preg_match('/\.(jpe?g|png)$/',$path)) $legacyFmt++;
            }
        }
        $checks['alt']=[
            'total'=>$metrics['images'],
            'with_alt'=>max(0,$metrics['images']-$missingAlt),
            'coverage'=>$metrics['images']>0?round((($metrics['images']-$missingAlt)/$metrics['images'])*100):100,
        ];
        if ($missingAlt) $findings[] = MWD_Utils::finding('accessibility',$missingAlt>5?'high':'medium','Imágenes sin atributo alt','Se detectan ' . $missingAlt . ' imágenes sin atributo alt.','Añadir textos alternativos útiles a imágenes informativas y alt vacío a las puramente decorativas.','Hay imágenes cuya accesibilidad puede mejorarse.');
        if ($missingDims>2) $findings[] = MWD_Utils::finding('performance','medium','Imágenes sin dimensiones declaradas','Se detectan ' . $missingDims . ' imágenes sin width/height explícitos.','Declarar dimensiones o aspect-ratio para reservar espacio y reducir desplazamientos de diseño.','La estabilidad visual puede mejorarse.');
        if ($legacyFmt>3) $findings[] = MWD_Utils::finding('performance','medium','Uso relevante de JPEG/PNG','Se detectan al menos ' . $legacyFmt . ' imágenes JPEG/PNG en el HTML.','Servir AVIF/WebP cuando aporte ahorro real y mantener dimensiones adecuadas.','La optimización de imágenes tiene margen de mejora.');

        $scripts=$doc->getElementsByTagName('script'); $metrics['scripts']=$scripts->length; $blocking=0; $inlineJs=0; $third=[]; $mixed=0;
        foreach ($scripts as $s) {
            $src=$s->getAttribute('src');
            if ($src) {
                $abs=MWD_Utils::absolutize($url,$src); if ($abs) $resources['js'][]=$abs;
                if (!$s->hasAttribute('async') && !$s->hasAttribute('defer') && strtolower($s->getAttribute('type'))!=='module' && self::node_in_head($s)) $blocking++;
                if ($abs && !MWD_Utils::same_origin($url,$abs)) $third[MWD_Utils::host($abs)]=1;
                if (stripos($url,'https://')===0 && stripos($abs,'http://')===0) $mixed++;
            } else { $inlineJs += strlen($s->textContent); }
        }
        if ($blocking>2) $findings[] = MWD_Utils::finding('performance',$blocking>6?'high':'medium','JavaScript potencialmente bloqueante','Scripts en <head> sin async/defer/module: ' . $blocking . '.','Revisar dependencias y diferir solo los scripts que sea seguro retrasar; validar funcionalidad tras cada cambio.','Hay JavaScript que podría retrasar el renderizado inicial.');
        if ($inlineJs>120000) $findings[] = MWD_Utils::finding('quality','medium','JavaScript inline voluminoso','JavaScript inline aproximado: ' . size_format($inlineJs,1) . '.','Reducir scripts inline generados y evitar datos/configuración excesivos en el documento.','La cantidad de JavaScript embebido puede reducirse.');

        $styles=$xp->query('//link[contains(concat(" ", normalize-space(@rel), " "), " stylesheet ")]');
        $metrics['stylesheets']=$styles?$styles->length:0; $cssCount=0;
        if ($styles) foreach ($styles as $l) {
            $href=$l->getAttribute('href'); $abs=MWD_Utils::absolutize($url,$href); if ($abs) $resources['css'][]=$abs;
            if ($abs && !MWD_Utils::same_origin($url,$abs)) $third[MWD_Utils::host($abs)]=1;
            $cssCount++;
        }
        if ($cssCount>12) $findings[] = MWD_Utils::finding('performance','medium','Demasiadas hojas de estilo','Se detectan ' . $cssCount . ' hojas CSS enlazadas.','Reducir fragmentación cuando sea razonable y eliminar CSS que no se use en la página.','La entrega de estilos puede simplificarse.');
        $inlineCss=0; foreach ($doc->getElementsByTagName('style') as $st) $inlineCss += strlen($st->textContent);
        if ($inlineCss>180000) $findings[] = MWD_Utils::finding('quality','medium','CSS inline muy voluminoso','CSS inline aproximado: ' . size_format($inlineCss,1) . '.','Revisar CSS generado por constructores/plugins y reducir estilos repetidos o no utilizados.','El volumen de CSS puede optimizarse.');

        foreach ($xp->query('//iframe') as $ifr) { $src=MWD_Utils::absolutize($url,$ifr->getAttribute('src')); if ($src && !MWD_Utils::same_origin($url,$src)) $third[MWD_Utils::host($src)]=1; }
        foreach ($xp->query('//link[@rel="preconnect" or @rel="dns-prefetch"]') as $l) { $href=MWD_Utils::absolutize($url,$l->getAttribute('href')); if ($href && !MWD_Utils::same_origin($url,$href)) $third[MWD_Utils::host($href)]=1; }
        $metrics['third_party_domains']=count(array_filter(array_keys($third)));
        if ($metrics['third_party_domains']>8) $findings[] = MWD_Utils::finding('performance','high','Demasiados dominios de terceros','Se detectan recursos asociados a aproximadamente ' . $metrics['third_party_domains'] . ' dominios externos.','Eliminar integraciones innecesarias, cargar terceros bajo interacción cuando proceda y priorizar recursos propios.','Las dependencias externas están penalizando la complejidad de carga.');
        elseif ($metrics['third_party_domains']>4) $findings[] = MWD_Utils::finding('performance','medium','Dependencias externas elevadas','Dominios de terceros detectados: aproximadamente ' . $metrics['third_party_domains'] . '.','Auditar etiquetas, fuentes, mapas, vídeos, chats, píxeles y widgets de terceros.','Conviene revisar las dependencias externas.');
        if ($mixed) $findings[] = MWD_Utils::finding('security','critical','Contenido mixto detectado','Recursos HTTP dentro de una página HTTPS: ' . $mixed . '.','Servir todos los recursos mediante HTTPS.','La seguridad de carga de recursos necesita corrección inmediata.');

        $labels=[]; foreach ($doc->getElementsByTagName('label') as $label) { $for=$label->getAttribute('for'); if ($for) $labels[$for]=1; }
        $unlabelled=0; foreach ($xp->query('//input[not(@type="hidden")]|//textarea|//select') as $field) {
            $id=$field->getAttribute('id'); $aria=$field->getAttribute('aria-label'); $labelled=$field->getAttribute('aria-labelledby');
            if ((!$id || empty($labels[$id])) && !$aria && !$labelled) $unlabelled++;
        }
        if ($unlabelled) $findings[] = MWD_Utils::finding('accessibility',$unlabelled>3?'high':'medium','Campos de formulario sin etiqueta detectable','Campos potencialmente sin label/aria: ' . $unlabelled . '.','Asociar cada control con una etiqueta visible o un nombre accesible equivalente.','Los formularios pueden ser más accesibles.');
        $emptyButtons=0; foreach ($xp->query('//button|//a[@role="button"]') as $b) {
            $txt=trim(preg_replace('/\s+/',' ',$b->textContent));
            if ($txt==='' && !$b->getAttribute('aria-label') && !$b->getAttribute('title')) $emptyButtons++;
        }
        if ($emptyButtons) $findings[] = MWD_Utils::finding('accessibility','medium','Botones sin nombre accesible','Controles sin texto/aria-label detectados: ' . $emptyButtons . '.','Añadir nombres accesibles claros a todos los controles interactivos.','Hay controles que pueden resultar difíciles de interpretar con tecnologías de asistencia.');

        $ids=[]; $duplicateIds=0;
        foreach ($xp->query('//*[@id]') as $el) { $v=trim($el->getAttribute('id')); if($v==='')continue; if(isset($ids[$v]))$duplicateIds++; else $ids[$v]=1; }
        if ($duplicateIds) $findings[] = MWD_Utils::finding('quality','medium','IDs HTML duplicados','Se han detectado aproximadamente ' . $duplicateIds . ' IDs repetidos.','Corregir IDs duplicados para evitar conflictos de JavaScript, estilos, anclas y accesibilidad.','La estructura HTML contiene conflictos que conviene corregir.');

        $headingSkips=0; $lastLevel=0;
        foreach ($xp->query('//h1|//h2|//h3|//h4|//h5|//h6') as $h) { $level=(int)substr(strtolower($h->nodeName),1); if($lastLevel && $level>$lastLevel+1)$headingSkips++; $lastLevel=$level; }
        if ($headingSkips>1) $findings[] = MWD_Utils::finding('accessibility','low','Saltos en la jerarquía de encabezados','Se han detectado ' . $headingSkips . ' saltos de nivel entre encabezados.','Revisar H1-H6 para que la estructura represente correctamente las secciones del contenido.','La jerarquía semántica puede ser más clara.');

        $iframesNoTitle=0; $iframesNoLazy=0;
        foreach ($xp->query('//iframe') as $ifr) { if(!$ifr->getAttribute('title') && !$ifr->getAttribute('aria-label'))$iframesNoTitle++; if(strtolower($ifr->getAttribute('loading'))!=='lazy')$iframesNoLazy++; }
        if ($iframesNoTitle) $findings[] = MWD_Utils::finding('accessibility','medium','Iframes sin título accesible','Iframes sin title/aria-label: ' . $iframesNoTitle . '.','Asignar un título accesible y descriptivo a cada iframe relevante.','Algunos contenidos incrustados pueden ser difíciles de interpretar.');
        if ($iframesNoLazy>1) $findings[] = MWD_Utils::finding('performance','low','Iframes sin lazy-loading','Iframes sin loading=lazy: ' . $iframesNoLazy . '.','Aplicar lazy-loading a incrustaciones fuera de la zona inicial cuando sea compatible.','Las incrustaciones pueden cargarse de forma más eficiente.');

        $emptyLinks=0; foreach ($xp->query('//a[@href]') as $a) { $txt=trim(preg_replace('/\s+/',' ',$a->textContent)); if($txt==='' && !$a->getAttribute('aria-label') && !$a->getAttribute('title') && !$a->getElementsByTagName('img')->length)$emptyLinks++; }
        if ($emptyLinks) $findings[] = MWD_Utils::finding('accessibility','medium','Enlaces sin nombre accesible','Enlaces vacíos o sin etiqueta detectable: ' . $emptyLinks . '.','Añadir texto visible o nombre accesible a los enlaces interactivos.','Hay enlaces que pueden resultar ambiguos para tecnologías de asistencia.');

        $insecureForms=0; if (stripos($url,'https://')===0) foreach ($xp->query('//form[@action]') as $form) { $act=MWD_Utils::absolutize($url,$form->getAttribute('action')); if($act && stripos($act,'http://')===0)$insecureForms++; }
        if ($insecureForms) $findings[] = MWD_Utils::finding('security','critical','Formularios enviados por HTTP','Formularios HTTPS con destino HTTP detectados: ' . $insecureForms . '.','Enviar todos los formularios exclusivamente mediante HTTPS.','Hay formularios que podrían exponer datos durante el envío.');

        $lowerHtml=strtolower($html);
        $checks['agentic_markup'] = (
            strpos($lowerHtml,'webmcp')!==false ||
            strpos($lowerHtml,'navigator.modelcontext')!==false ||
            strpos($lowerHtml,'modelcontext')!==false ||
            strpos($lowerHtml,'data-mcp-')!==false
        );

        if ($collect_links) {
            $seen=[]; foreach ($doc->getElementsByTagName('a') as $a) {
                $href=MWD_Utils::absolutize($url,$a->getAttribute('href'));
                if (!$href || !MWD_Utils::same_origin($url,$href)) continue;
                $clean=preg_replace('/#.*$/','',$href); if (!$clean || isset($seen[$clean])) continue;
                if (preg_match('/\.(pdf|jpg|jpeg|png|gif|webp|avif|svg|zip|mp4|mp3|docx?|xlsx?)($|\?)/i',$clean)) continue;
                $seen[$clean]=1; $links[]=$clean;
                if (count($links)>=30) break;
            }
        }
        $resources=array_map(function($arr){return array_values(array_unique(array_filter($arr)));},$resources);
        return compact('findings','links','resources','metrics','checks');
    }

    private static function node_in_head($node) {
        $p=$node->parentNode; while ($p) { if (strtolower($p->nodeName)==='head') return true; if (strtolower($p->nodeName)==='body') return false; $p=$p->parentNode; } return false;
    }

    private static function max_dom_depth($node, $depth) {
        if (!$node || !$node->hasChildNodes()) return $depth;
        $max=$depth;
        foreach ($node->childNodes as $child) if ($child->nodeType===XML_ELEMENT_NODE) $max=max($max,self::max_dom_depth($child,$depth+1));
        return $max;
    }

    private static function collect_schema_types($data, &$types) {
        if (!is_array($data)) return;
        if (isset($data['@type'])) {
            foreach ((array)$data['@type'] as $t) if (is_scalar($t)) $types[(string)$t]=1;
        }
        foreach ($data as $v) if (is_array($v)) self::collect_schema_types($v,$types);
    }

    private static function analyze_resources($base, $resources) {
        $f=[];
        $css=array_values(array_filter((array)($resources['css']??[]),fn($u)=>MWD_Utils::same_origin($base,$u)));
        $js=array_values(array_filter((array)($resources['js']??[]),fn($u)=>MWD_Utils::same_origin($base,$u)));
        $cssTotal=0; $jsTotal=0; $important=0; $complex=0; $breakpoints=[]; $fontFaces=0; $fontDisplay=0; $domOps=0;
        foreach (array_slice($css,0,4) as $u) {
            $r=MWD_Utils::safe_get($u,['timeout'=>8,'limit_response_size'=>700000,'headers'=>['Accept'=>'text/css,*/*;q=0.5']]); if(is_wp_error($r))continue;
            $b=(string)wp_remote_retrieve_body($r); $cssTotal+=strlen($b); $important+=substr_count($b,'!important'); $fontFaces+=substr_count(strtolower($b),'@font-face'); $fontDisplay+=substr_count(strtolower($b),'font-display');
            if (preg_match_all('/@(media)[^{]*\((?:min|max)-(?:device-)?width\s*:\s*([0-9.]+)(px|em|rem)/i',$b,$m,PREG_SET_ORDER)) foreach($m as $x)$breakpoints[$x[2].$x[3]]=1;
            if (preg_match_all('/([^{}]+)\{[^{}]*\}/s',$b,$rules,PREG_SET_ORDER)) foreach(array_slice($rules,0,5000) as $rule){$sel=$rule[1]; foreach(explode(',',$sel) as $s){ if (preg_match_all('/[#\.\[\]:>+~ ]+/',trim($s),$mm) && count($mm[0])>=4)$complex++; }}
        }
        foreach (array_slice($js,0,4) as $u) {
            $r=MWD_Utils::safe_get($u,['timeout'=>8,'limit_response_size'=>900000,'headers'=>['Accept'=>'application/javascript,text/javascript,*/*;q=0.5']]); if(is_wp_error($r))continue;
            $b=(string)wp_remote_retrieve_body($r); $jsTotal+=strlen($b);
            foreach(['querySelector','querySelectorAll','getElementById','getElementsByClassName','getElementsByTagName','appendChild','insertBefore','addEventListener'] as $needle) $domOps+=substr_count($b,$needle);
            if (strpos($b,'document.write(')!==false) $f[]=MWD_Utils::finding('quality','medium','Uso de document.write en JavaScript','Se ha encontrado document.write() en un recurso JavaScript propio.','Eliminar document.write y utilizar APIs DOM modernas.','Hay JavaScript legado que conviene modernizar.');
            if (preg_match('/\beval\s*\(/',$b)) $f[]=MWD_Utils::finding('security','medium','Uso de eval() detectado','Se ha encontrado eval() en un recurso JavaScript propio analizado.','Revisar el origen y eliminar eval() cuando sea viable; puede complicar CSP y aumentar riesgo.','Conviene revisar una práctica JavaScript de riesgo.');
        }
        if ($cssTotal>650000) $f[]=MWD_Utils::finding('performance','high','CSS propio muy pesado','En una muestra de hojas propias se han descargado al menos '.size_format($cssTotal,1).'.','Reducir CSS generado, dividir por contexto y eliminar reglas no utilizadas.','El peso de los estilos tiene un margen importante de mejora.');
        elseif($cssTotal>350000) $f[]=MWD_Utils::finding('performance','medium','CSS propio pesado','Muestra CSS analizada: al menos '.size_format($cssTotal,1).'.','Revisar CSS no utilizado y estilos generados por plugins/constructores.','El peso de los estilos puede reducirse.');
        if ($jsTotal>900000) $f[]=MWD_Utils::finding('performance','high','JavaScript propio muy pesado','En una muestra de scripts propios se han descargado al menos '.size_format($jsTotal,1).'.','Reducir bundles, eliminar código no utilizado y cargar funcionalidad solo donde se necesite.','La cantidad de JavaScript puede afectar notablemente a la respuesta de la página.');
        elseif($jsTotal>500000) $f[]=MWD_Utils::finding('performance','medium','JavaScript propio pesado','Muestra JavaScript analizada: al menos '.size_format($jsTotal,1).'.','Auditar bundles y scripts cargados globalmente.','La cantidad de JavaScript puede optimizarse.');
        if ($important>120) $f[]=MWD_Utils::finding('quality','medium','Uso elevado de !important en CSS','En la muestra CSS se detectan aproximadamente '.$important.' declaraciones !important.','Reducir conflictos de especificidad y simplificar la arquitectura CSS.','Los estilos muestran signos de complejidad acumulada.');
        if ($complex>180) $f[]=MWD_Utils::finding('quality','low','Selectores CSS complejos','Se estiman más de '.$complex.' selectores complejos en la muestra analizada.','Simplificar selectores y evitar cadenas de alta especificidad cuando sea posible.','La mantenibilidad y eficiencia del CSS pueden mejorar.');
        if (count($breakpoints)>10) $f[]=MWD_Utils::finding('quality','low','Demasiados breakpoints CSS distintos','Breakpoints aproximados en la muestra: '.count($breakpoints).'.','Unificar criterios responsive y favorecer layouts fluidos.','El sistema responsive puede simplificarse.');
        if ($fontFaces>0 && $fontDisplay<$fontFaces) $f[]=MWD_Utils::finding('performance','medium','Fuentes sin font-display detectable','@font-face detectados: '.$fontFaces.'; font-display detectados: '.$fontDisplay.'.','Definir font-display apropiado en cada fuente web para evitar texto invisible durante la carga.','La carga tipográfica puede optimizarse.');
        if ($domOps>1500) $f[]=MWD_Utils::finding('quality','medium','JavaScript con mucha interacción DOM','Referencias aproximadas a APIs DOM en la muestra: '.$domOps.'.','Revisar scripts con manipulación intensiva del DOM y evitar listeners/consultas redundantes.','La ejecución JavaScript puede simplificarse.');
        return $f;
    }

    private static function scan_site($id, $url) {
        $settings=MWD_Utils::settings(); $max=max(2,min(8,(int)$settings['max_pages']));
        $metrics=(array)get_post_meta($id,'_mwd_metrics',true); $links=(array)($metrics['discovered_links']??[]);
        $pages=[]; $findings=[]; $tested=0; $broken=0;
        $priority=[];
        foreach($links as $l){ $path=(string)wp_parse_url($l,PHP_URL_PATH); $score=0; foreach(['contact','contacto','servicios','services','productos','products','blog','nosotros','about'] as $needle) if(stripos($path,$needle)!==false)$score+=10; $priority[]=['u'=>$l,'s'=>$score]; }
        usort($priority,fn($a,$b)=>$b['s']<=>$a['s']);
        foreach(array_slice($priority,0,$max-1) as $item){
            $page=$item['u']; $t0=microtime(true); $r=MWD_Utils::safe_get($page,['timeout'=>10]); $ms=round((microtime(true)-$t0)*1000); $tested++;
            if(is_wp_error($r)){ $broken++; $pages[]=['url'=>$page,'status'=>0,'ms'=>$ms]; continue; }
            $code=(int)wp_remote_retrieve_response_code($r); $body=(string)wp_remote_retrieve_body($r); $pages[]=['url'=>$page,'status'=>$code,'ms'=>$ms,'bytes'=>strlen($body)];
            if($code>=400){$broken++; continue;}
            $a=self::analyze_html($page,$body,false);
            foreach($a['findings'] as $ff){ if(in_array($ff['severity'],['critical','high'],true)){$ff['evidence']='Página: '.$page.' — '.$ff['evidence'];$findings[]=$ff;} }
        }
        if($broken) $findings[]=MWD_Utils::finding('seo',$broken>2?'high':'medium','Páginas internas con error durante la muestra','Errores en '.$broken.' de '.$tested.' páginas internas muestreadas.','Revisar enlaces internos, redirecciones y códigos HTTP de páginas relevantes.','Se han detectado páginas internas que requieren revisión.');
        // Robots and sitemap.
        $origin=(wp_parse_url($url,PHP_URL_SCHEME)?:'https').'://'.wp_parse_url($url,PHP_URL_HOST);
        $robotsUrl=$origin.'/robots.txt'; $rr=MWD_Utils::safe_get($robotsUrl,['timeout'=>7,'limit_response_size'=>250000]);
        $robotsBody=!is_wp_error($rr)?(string)wp_remote_retrieve_body($rr):''; $robotsCode=!is_wp_error($rr)?(int)wp_remote_retrieve_response_code($rr):0;
        if($robotsCode!==200 || trim($robotsBody)==='') $findings[]=MWD_Utils::finding('seo','low','robots.txt no disponible o vacío','Respuesta robots.txt: HTTP '.$robotsCode.'.','Publicar un robots.txt coherente con la estrategia de rastreo y enlazar el sitemap cuando proceda.','La configuración de rastreo puede completarse.');
        if(preg_match('/Disallow:\s*\/\s*$/mi',$robotsBody)) $findings[]=MWD_Utils::finding('seo','critical','robots.txt podría bloquear todo el sitio','Se detecta una directiva Disallow: / potencialmente global.','Verificar inmediatamente la sección User-agent correspondiente y retirar el bloqueo si no es intencionado.','El rastreo por buscadores podría estar bloqueado.');
        $sitemaps=[]; if(preg_match_all('/^\s*Sitemap:\s*(\S+)/mi',$robotsBody,$m))$sitemaps=array_slice($m[1],0,3);
        if(!$sitemaps)$sitemaps=[$origin.'/sitemap_index.xml',$origin.'/sitemap.xml',$origin.'/wp-sitemap.xml'];
        $sitemapOk=false; foreach($sitemaps as $sm){$sr=MWD_Utils::safe_get($sm,['timeout'=>7,'limit_response_size'=>600000,'headers'=>['Accept'=>'application/xml,text/xml,*/*;q=0.5']]); if(!is_wp_error($sr)&&wp_remote_retrieve_response_code($sr)===200&&preg_match('/<(urlset|sitemapindex)\b/i',(string)wp_remote_retrieve_body($sr))){$sitemapOk=true;break;}}
        if(!$sitemapOk)$findings[]=MWD_Utils::finding('seo','medium','Sitemap XML no confirmado','No se ha podido confirmar un sitemap XML válido en robots.txt ni ubicaciones habituales.','Publicar un sitemap XML válido y referenciarlo desde robots.txt.','La arquitectura de descubrimiento de URLs puede mejorarse.');

        // Agentic navigation / AI-facing discovery signals.
        $homeChecks=(array)($metrics['checks']['homepage']??[]);
        $agentic=[
            'webmcp'=>!empty($homeChecks['agentic_markup']),
            'ai_catalog'=>false,
            'llms_txt'=>false,
            'llms_full_txt'=>false,
            'score'=>0,
        ];
        $llms=self::probe_text_endpoint($origin.'/llms.txt', 300000);
        if($llms['ok'] && preg_match('/(^|\n)#{1,3}\s|\[[^\]]+\]\([^\)]+\)/m',$llms['body'])) $agentic['llms_txt']=true;
        $llmsFull=self::probe_text_endpoint($origin.'/llms-full.txt', 700000);
        if($llmsFull['ok'] && strlen(trim($llmsFull['body']))>80) $agentic['llms_full_txt']=true;
        $catalog=self::probe_text_endpoint($origin.'/ai-catalog.json', 500000);
        if($catalog['ok']){
            $catalogJson=json_decode($catalog['body'],true);
            if(is_array($catalogJson) && json_last_error()===JSON_ERROR_NONE && !empty($catalogJson)) $agentic['ai_catalog']=true;
        }
        $agentic['score']=($agentic['webmcp']?45:0)+($agentic['ai_catalog']?25:0)+($agentic['llms_txt']?15:0)+($agentic['llms_full_txt']?15:0);
        if($agentic['score']<35){
            $findings[]=MWD_Utils::finding('seo','low','Navegación agéntica no confirmada','No se han confirmado suficientes señales públicas orientadas a agentes (WebMCP/model context, ai-catalog.json o archivos llms).','Añadir una capa de navegación agéntica coherente y verificable, sin exponer acciones sensibles.','La navegación para agentes de IA puede reforzarse.');
        } elseif($agentic['score']<70){
            $findings[]=MWD_Utils::finding('seo','low','Navegación agéntica parcial','Se detectan algunas señales orientadas a agentes, pero la cobertura es incompleta.','Completar las señales públicas de navegación agéntica y comprobar su coherencia entre WebMCP, ai-catalog y documentación llms.','La navegación para agentes de IA puede completarse.');
        }

        self::add_findings($id,$findings); update_post_meta($id,'_mwd_pages',$pages); self::merge_metrics($id,[
            'site'=>['sampled_pages'=>$tested,'broken_pages'=>$broken,'robots_status'=>$robotsCode,'sitemap_ok'=>$sitemapOk],
            'agentic'=>$agentic,
        ]);
        return ['ok'=>true];
    }

    private static function probe_text_endpoint($url, $limit=300000) {
        $r=MWD_Utils::safe_get($url,['timeout'=>4,'limit_response_size'=>$limit,'headers'=>['Accept'=>'text/plain,application/json,text/markdown,*/*;q=0.5']]);
        if(is_wp_error($r)) return ['ok'=>false,'code'=>0,'body'=>''];
        $code=(int)wp_remote_retrieve_response_code($r);
        $body=(string)wp_remote_retrieve_body($r);
        return ['ok'=>$code>=200&&$code<300&&trim($body)!=='','code'=>$code,'body'=>$body];
    }

    private static function scan_browser($id, $url, $mode) {
        $result = MWD_Browser_Engine::analyze($id, $url, $mode);
        self::merge_metrics($id, ['browser'=>[$mode=>$result]]);
        if (empty($result['available'])) {
            if (empty($result['skipped']) && $mode === 'mobile') {
                self::add_findings($id, [MWD_Utils::finding('performance','info','Motor Chrome real no disponible en este análisis', 'La capa de navegador real no respondió correctamente: '.sanitize_text_field((string)($result['error'] ?? 'sin detalle')).'.', 'Revisar la URL, secreto y disponibilidad del servicio Meridian Browser Engine.', '')]);
            }
            return ['ok'=>true,'available'=>false];
        }

        $f=[];
        $tim=(array)($result['timings']??[]); $net=(array)($result['network']??[]); $cov=(array)($result['coverage']??[]); $mt=(array)($result['main_thread']??[]); $con=(array)($result['console']??[]);
        $requests=(int)($net['requestCount']??0); $bytes=(int)($net['totalTransferBytes']??0); $failed=(int)($net['failedRequests']??0); $third=(int)($net['thirdPartyRequests']??0);
        if($requests>150) $f[]=MWD_Utils::finding('performance','high','Demasiadas peticiones en navegador real ('.$mode.')','Chrome registró '.$requests.' solicitudes de red.','Reducir recursos, consolidar dependencias y cargar funcionalidades solo donde sean necesarias.','La página realiza demasiadas peticiones durante la carga.');
        elseif($requests>95) $f[]=MWD_Utils::finding('performance','medium','Número elevado de peticiones ('.$mode.')','Chrome registró '.$requests.' solicitudes de red.','Revisar scripts, estilos, fuentes, iconos y terceros cargados de forma global.','La página realiza muchas peticiones durante la carga.');
        if($bytes>4500000) $f[]=MWD_Utils::finding('performance','high','Transferencia total muy pesada ('.$mode.')','Chrome transfirió aproximadamente '.size_format($bytes,1).'.','Priorizar imágenes, vídeo, fuentes, JavaScript y caché; reducir bytes antes de microoptimizaciones.','El peso total descargado es demasiado alto.');
        elseif($bytes>2500000) $f[]=MWD_Utils::finding('performance','medium','Transferencia total pesada ('.$mode.')','Chrome transfirió aproximadamente '.size_format($bytes,1).'.','Reducir los recursos de mayor peso y mejorar formatos/compresión.','El peso descargado tiene margen de mejora.');
        if($failed>0) $f[]=MWD_Utils::finding('quality',$failed>4?'high':'medium','Recursos fallidos en navegador real ('.$mode.')','Chrome detectó '.$failed.' peticiones fallidas durante la carga.','Revisar el waterfall y corregir 4xx/5xx, bloqueos CORS, DNS o recursos eliminados.','Hay recursos que no cargan correctamente.');
        if($third>35) $f[]=MWD_Utils::finding('performance','medium','Dependencia elevada de terceros ('.$mode.')','Se registraron '.$third.' peticiones a dominios externos.','Auditar etiquetas, widgets, mapas, píxeles, fuentes y scripts de terceros; retrasar los no esenciales.','La web depende mucho de servicios externos durante la carga.');
        $lt=(float)($mt['longTaskTotalMs']??0); $lc=(int)($mt['longTaskCount']??0); $longest=(float)($mt['longestTaskMs']??0);
        if($lt>700 || $longest>350) $f[]=MWD_Utils::finding('performance','high','Tareas largas de JavaScript ('.$mode.')','Chrome registró '.$lc.' tareas largas, '.round($lt).' ms acumulados; la más larga duró '.round($longest).' ms.','Dividir trabajo JavaScript, retrasar terceros, reducir bundles y evitar trabajo síncrono prolongado.','El hilo principal queda bloqueado durante demasiado tiempo.');
        elseif($lt>300 || $longest>180) $f[]=MWD_Utils::finding('performance','medium','Trabajo prolongado en el hilo principal ('.$mode.')','Chrome registró '.$lc.' tareas largas y '.round($lt).' ms acumulados.','Revisar las tareas largas y reducir JavaScript ejecutado al inicio.','La ejecución JavaScript puede afectar a la respuesta de la página.');
        $js=(array)($cov['js']??[]); $css=(array)($cov['css']??[]);
        if((int)($js['totalBytes']??0)>250000 && (float)($js['unusedPct']??0)>55) $f[]=MWD_Utils::finding('performance','high','Mucho JavaScript no utilizado ('.$mode.')','Cobertura Chrome: '.round((float)$js['unusedPct']).'% no utilizado sobre '.size_format((int)$js['totalBytes'],1).' analizados.','Dividir bundles, descargar scripts por página/función y eliminar dependencias que no se ejecutan.','Una parte importante del JavaScript descargado no se utiliza.');
        elseif((int)($js['totalBytes']??0)>180000 && (float)($js['unusedPct']??0)>35) $f[]=MWD_Utils::finding('performance','medium','JavaScript no utilizado relevante ('.$mode.')','Cobertura Chrome: '.round((float)$js['unusedPct']).'% no utilizado.','Cargar scripts bajo demanda y revisar recursos globales de plugins/tema.','Se descarga JavaScript que no aporta trabajo útil en esta vista.');
        if((int)($css['totalBytes']??0)>120000 && (float)($css['unusedPct']??0)>65) $f[]=MWD_Utils::finding('performance','medium','CSS no utilizado elevado ('.$mode.')','Cobertura Chrome: '.round((float)$css['unusedPct']).'% no utilizado sobre '.size_format((int)$css['totalBytes'],1).' analizados.','Generar CSS más específico por página y reducir hojas globales del constructor/plugins.','Se descargan muchos estilos que esta página no utiliza.');
        $errors=count((array)($con['errors']??[]))+count((array)($con['pageErrors']??[]));
        if($errors>0) $f[]=MWD_Utils::finding('quality',$errors>5?'high':'medium','Errores de consola en navegador real ('.$mode.')','Se registraron '.$errors.' errores JavaScript/consola durante la carga.','Revisar el panel de consola del informe privado y resolver primero los errores repetidos o funcionales.','La página genera errores en el navegador.');
        if(isset($tim['lcpMs']) && $tim['lcpMs']!==null && (float)$tim['lcpMs']>4000) $f[]=MWD_Utils::finding('performance','high','LCP lento en Chrome real ('.$mode.')','LCP observado: '.round((float)$tim['lcpMs']).' ms. Elemento: '.sanitize_text_field((string)($result['lcp']['selector']??'no identificado')).'.','Optimizar el elemento LCP concreto, su prioridad, tamaño y cadena de descubrimiento.','El contenido principal tarda demasiado en aparecer.');
        elseif(isset($tim['lcpMs']) && $tim['lcpMs']!==null && (float)$tim['lcpMs']>2500) $f[]=MWD_Utils::finding('performance','medium','LCP mejorable en Chrome real ('.$mode.')','LCP observado: '.round((float)$tim['lcpMs']).' ms. Elemento: '.sanitize_text_field((string)($result['lcp']['selector']??'no identificado')).'.','Reducir TTFB y optimizar específicamente el recurso/elemento LCP detectado.','La aparición del contenido principal puede acelerarse.');
        if($f) self::add_findings($id,$f);
        return ['ok'=>true,'available'=>true];
    }

    private static function scan_psi($id, $url, $strategy) {
        $settings=MWD_Utils::settings(); $key=trim((string)$settings['google_api_key']);
        $lang=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));
        $endpoint='https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url='.rawurlencode($url).'&strategy='.rawurlencode($strategy).'&locale='.rawurlencode($lang).'&category=performance&category=accessibility&category=best-practices&category=seo';
        if($key!=='')$endpoint.='&key='.rawurlencode($key);
        $res=wp_safe_remote_get($endpoint,['timeout'=>28,'redirection'=>2,'user-agent'=>'MeridianWebsiteDoctor/'.MWD_VERSION,'limit_response_size'=>6000000,'reject_unsafe_urls'=>true]);
        if(is_wp_error($res) || wp_remote_retrieve_response_code($res)!==200){
            $msg=is_wp_error($res)?$res->get_error_message():'HTTP '.wp_remote_retrieve_response_code($res);
            self::merge_metrics($id,['psi'=>[$strategy=>['available'=>false,'error'=>$msg]]]);
            if($strategy==='mobile') self::add_findings($id,[MWD_Utils::finding('performance','info','PageSpeed/Lighthouse no disponible en este análisis','La consulta externa no respondió correctamente: '.$msg,'Configurar una clave de Google PageSpeed API en Website Doctor si se desea garantizar esta capa de datos.','')]);
            return ['ok'=>true,'available'=>false];
        }
        $data=json_decode((string)wp_remote_retrieve_body($res),true); if(!is_array($data)){self::merge_metrics($id,['psi'=>[$strategy=>['available'=>false]]]);return ['ok'=>true,'available'=>false];}
        $lh=$data['lighthouseResult']??[]; $cats=$lh['categories']??[]; $aud=$lh['audits']??[];
        $score=function($k)use($cats){return isset($cats[$k]['score'])?round($cats[$k]['score']*100):null;};
        $num=function($k)use($aud){return isset($aud[$k]['numericValue'])?(float)$aud[$k]['numericValue']:null;};
        $psi=[
            'available'=>true,
            'performance'=>$score('performance'), 'accessibility'=>$score('accessibility'), 'best_practices'=>$score('best-practices'), 'seo'=>$score('seo'),
            'fcp_ms'=>$num('first-contentful-paint'), 'lcp_ms'=>$num('largest-contentful-paint'), 'cls'=>$num('cumulative-layout-shift'), 'tbt_ms'=>$num('total-blocking-time'), 'speed_index_ms'=>$num('speed-index'),
        ];
        $findings=[];
        if($psi['performance']!==null && $psi['performance']<50)$findings[]=MWD_Utils::finding('performance','high','Lighthouse Performance bajo ('.$strategy.')','Puntuación Lighthouse: '.$psi['performance'].'/100.','Priorizar los diagnósticos de mayor impacto: LCP, recursos bloqueantes, JavaScript, imágenes y respuesta del servidor.','El rendimiento medido en laboratorio necesita una mejora importante.');
        elseif($psi['performance']!==null && $psi['performance']<75)$findings[]=MWD_Utils::finding('performance','medium','Lighthouse Performance mejorable ('.$strategy.')','Puntuación Lighthouse: '.$psi['performance'].'/100.','Resolver primero las oportunidades con mayor ahorro estimado.','El rendimiento medido en laboratorio tiene margen de mejora.');
        if($psi['lcp_ms']!==null && $psi['lcp_ms']>4000)$findings[]=MWD_Utils::finding('performance','high','LCP de laboratorio lento ('.$strategy.')','LCP aproximado: '.round($psi['lcp_ms']).' ms.','Identificar el elemento LCP y optimizar su descubrimiento, prioridad, tamaño y dependencias bloqueantes.','El contenido principal tarda demasiado en aparecer.');
        elseif($psi['lcp_ms']!==null && $psi['lcp_ms']>2500)$findings[]=MWD_Utils::finding('performance','medium','LCP de laboratorio mejorable ('.$strategy.')','LCP aproximado: '.round($psi['lcp_ms']).' ms.','Optimizar el recurso LCP, TTFB y ruta crítica de renderizado.','La aparición del contenido principal puede acelerarse.');
        if($psi['cls']!==null && $psi['cls']>0.25)$findings[]=MWD_Utils::finding('performance','high','CLS elevado ('.$strategy.')','CLS de laboratorio: '.round($psi['cls'],3).'.','Reservar espacio para imágenes/iframes/banners y evitar inserciones tardías que desplacen contenido.','La estabilidad visual necesita una mejora importante.');
        elseif($psi['cls']!==null && $psi['cls']>0.1)$findings[]=MWD_Utils::finding('performance','medium','CLS mejorable ('.$strategy.')','CLS de laboratorio: '.round($psi['cls'],3).'.','Revisar dimensiones de medios, fuentes y elementos inyectados tras la carga.','La estabilidad visual puede mejorar.');
        if($psi['tbt_ms']!==null && $psi['tbt_ms']>600)$findings[]=MWD_Utils::finding('performance','high','Bloqueo del hilo principal elevado ('.$strategy.')','TBT aproximado: '.round($psi['tbt_ms']).' ms.','Reducir JavaScript, tareas largas y scripts de terceros; dividir trabajo y cargar código bajo demanda.','La página puede responder lentamente por exceso de trabajo JavaScript.');
        elseif($psi['tbt_ms']!==null && $psi['tbt_ms']>300)$findings[]=MWD_Utils::finding('performance','medium','TBT mejorable ('.$strategy.')','TBT aproximado: '.round($psi['tbt_ms']).' ms.','Reducir tareas largas y scripts no esenciales.','La capacidad de respuesta puede mejorarse.');
        if($psi['accessibility']!==null && $psi['accessibility']<85)$findings[]=MWD_Utils::finding('accessibility','medium','Puntuación de accesibilidad mejorable ('.$strategy.')','Lighthouse Accessibility: '.$psi['accessibility'].'/100.','Revisar los fallos Lighthouse de contraste, nombres accesibles, etiquetas, jerarquía y navegación.','La accesibilidad presenta oportunidades claras de mejora.');
        if($psi['seo']!==null && $psi['seo']<90)$findings[]=MWD_Utils::finding('seo','medium','Puntuación Lighthouse SEO mejorable ('.$strategy.')','Lighthouse SEO: '.$psi['seo'].'/100.','Corregir los checks técnicos fallidos y contrastarlos con el análisis semántico de Website Doctor.','La base SEO técnica puede reforzarse.');
        if($psi['best_practices']!==null && $psi['best_practices']<85)$findings[]=MWD_Utils::finding('quality','medium','Best Practices mejorables ('.$strategy.')','Lighthouse Best Practices: '.$psi['best_practices'].'/100.','Revisar errores de navegador, librerías, seguridad de recursos y prácticas obsoletas señaladas por Lighthouse.','Hay prácticas técnicas que conviene actualizar.');

        // Extract high-impact Lighthouse audits for admin, not public details.
        $impactAudits=['render-blocking-resources','unused-javascript','unused-css-rules','modern-image-formats','uses-optimized-images','uses-responsive-images','uses-text-compression','uses-long-cache-ttl','server-response-time','third-party-summary','mainthread-work-breakdown','bootup-time','dom-size','font-display','legacy-javascript'];
        $opportunities=[];
        foreach($impactAudits as $aid){
            if(empty($aud[$aid]) || !isset($aud[$aid]['score']) || $aud[$aid]['score']===null || $aud[$aid]['score']>=0.9)continue;
            $title=$aud[$aid]['title']??$aid; $display=$aud[$aid]['displayValue']??''; $desc=wp_strip_all_tags($aud[$aid]['description']??'');
            $savingsMs=(float)($aud[$aid]['details']['overallSavingsMs']??0); $savingsBytes=(float)($aud[$aid]['details']['overallSavingsBytes']??0);
            $opportunities[]=['id'=>$aid,'title'=>sanitize_text_field($title),'display'=>sanitize_text_field($display),'score'=>$aud[$aid]['score'],'savings_ms'=>round($savingsMs),'savings_bytes'=>round($savingsBytes)];
            $findings[]=MWD_Utils::finding('performance',($aud[$aid]['score']<0.5?'high':'medium'),'Lighthouse: '.$title,trim($display.' '.$desc),'Aplicar la recomendación solo después de validar impacto funcional y medir antes/después.','Se han detectado oportunidades adicionales de rendimiento.');
        }
        usort($opportunities,function($a,$b){return (($b['savings_ms']??0)+(($b['savings_bytes']??0)/1000)) <=> (($a['savings_ms']??0)+(($a['savings_bytes']??0)/1000));});
        $psi['opportunities']=array_slice($opportunities,0,10);
        $psi['lighthouse_version']=sanitize_text_field((string)($lh['lighthouseVersion']??''));
        $psi['fetch_time']=sanitize_text_field((string)($lh['fetchTime']??''));
        self::add_findings($id,$findings); self::merge_metrics($id,['psi'=>[$strategy=>$psi]]);
        return ['ok'=>true,'available'=>true];
    }

    private static function scan_crux_stage($id, $url) {
        $settings = MWD_Utils::settings();
        $key = trim((string)($settings['crux_api_key'] ?: $settings['google_api_key']));
        if ($key === '') {
            self::merge_metrics($id, ['crux'=>['available'=>false,'reason'=>'API key no configurada']]);
            return ['ok'=>true,'available'=>false];
        }
        self::scan_crux($id, $url, $key);
        return ['ok'=>true,'available'=>!empty(((array)get_post_meta($id,'_mwd_metrics',true))['crux']['available'])];
    }

    private static function scan_crux($id, $url, $key) {
        $endpoint = 'https://chromeuxreport.googleapis.com/v1/records:queryRecord?key=' . rawurlencode($key);
        $query = function($payload) use ($endpoint) {
            return wp_safe_remote_post($endpoint, [
                'timeout' => 18, 'redirection' => 0, 'reject_unsafe_urls' => true,
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body' => wp_json_encode($payload),
            ]);
        };
        $source='url'; $res=$query(['url'=>$url]);
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            $origin=MWD_Utils::origin($url); $source='origin'; $res=$origin?$query(['origin'=>$origin]):$res;
        }
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            $err=is_wp_error($res)?$res->get_error_message():'HTTP '.wp_remote_retrieve_response_code($res);
            self::merge_metrics($id, ['crux' => ['available' => false,'error'=>$err]]);
            return;
        }
        $data = json_decode((string)wp_remote_retrieve_body($res), true);
        $m = $data['record']['metrics'] ?? [];
        $p75 = function($name) use ($m) {
            if (!isset($m[$name]['percentiles']['p75'])) return null;
            return is_numeric($m[$name]['percentiles']['p75']) ? (float)$m[$name]['percentiles']['p75'] : null;
        };
        $crux = [
            'available' => true, 'source'=>$source,
            'lcp_ms' => $p75('largest_contentful_paint'),
            'inp_ms' => $p75('interaction_to_next_paint'),
            'cls' => $p75('cumulative_layout_shift'),
            'fcp_ms' => $p75('first_contentful_paint'),
            'ttfb_ms' => $p75('time_to_first_byte'),
            'collection_period'=>$data['record']['collectionPeriod']??[],
        ];
        $crux['passes_cwv'] = ($crux['lcp_ms']===null || $crux['lcp_ms']<=2500) && ($crux['inp_ms']===null || $crux['inp_ms']<=200) && ($crux['cls']===null || $crux['cls']<=0.1);
        self::merge_metrics($id, ['crux' => $crux]);
        $f = [];
        if ($crux['lcp_ms'] !== null && $crux['lcp_ms'] > 4000) $f[] = MWD_Utils::finding('performance','high','LCP real de usuarios lento','CrUX p75 LCP: ' . round($crux['lcp_ms']) . ' ms.','Priorizar TTFB, recurso LCP y ruta crítica; medir de nuevo tras cambios.','Los usuarios reales están experimentando una carga principal lenta.');
        elseif ($crux['lcp_ms'] !== null && $crux['lcp_ms'] > 2500) $f[] = MWD_Utils::finding('performance','medium','LCP real de usuarios mejorable','CrUX p75 LCP: ' . round($crux['lcp_ms']) . ' ms.','Optimizar el recurso principal y su cadena de descubrimiento/carga.','La velocidad percibida por usuarios reales puede mejorar.');
        if ($crux['inp_ms'] !== null && $crux['inp_ms'] > 500) $f[] = MWD_Utils::finding('performance','high','INP real de usuarios lento','CrUX p75 INP: ' . round($crux['inp_ms']) . ' ms.','Reducir tareas largas, JavaScript y trabajo de interacción en el hilo principal.','La respuesta a las interacciones de usuarios reales necesita una mejora importante.');
        elseif ($crux['inp_ms'] !== null && $crux['inp_ms'] > 200) $f[] = MWD_Utils::finding('performance','medium','INP real de usuarios mejorable','CrUX p75 INP: ' . round($crux['inp_ms']) . ' ms.','Auditar JavaScript y manejadores de eventos que bloquean interacciones.','La respuesta a las interacciones puede mejorar.');
        if ($crux['cls'] !== null && $crux['cls'] > 0.25) $f[] = MWD_Utils::finding('performance','high','CLS real de usuarios elevado','CrUX p75 CLS: ' . round($crux['cls'],3) . '.','Corregir cambios de layout causados por medios, fuentes, banners y contenido tardío.','Los usuarios reales están sufriendo desplazamientos visuales.');
        elseif ($crux['cls'] !== null && $crux['cls'] > 0.1) $f[] = MWD_Utils::finding('performance','medium','CLS real de usuarios mejorable','CrUX p75 CLS: ' . round($crux['cls'],3) . '.','Reservar espacio y estabilizar elementos que cambian tras la carga.','La estabilidad visual real puede mejorar.');
        if ($crux['ttfb_ms'] !== null && $crux['ttfb_ms'] > 1800) $f[] = MWD_Utils::finding('performance','high','TTFB real elevado','CrUX p75 TTFB: ' . round($crux['ttfb_ms']) . ' ms.','Revisar caché de página, backend, red y proximidad del servidor/CDN.','La respuesta del servidor experimentada por usuarios reales es lenta.');
        elseif ($crux['ttfb_ms'] !== null && $crux['ttfb_ms'] > 800) $f[] = MWD_Utils::finding('performance','medium','TTFB real mejorable','CrUX p75 TTFB: ' . round($crux['ttfb_ms']) . ' ms.','Optimizar caché, backend y entrega del documento principal.','La respuesta real del servidor puede mejorar.');
        if ($f) self::add_findings($id, $f);
    }

    private static function quantize_score($value, $step=5) {
        if ($value === null || $value === '') return null;
        $v=max(0,min(100,(float)$value));
        return (int)(round($v / $step) * $step);
    }

    private static function stable_score_from_findings($findings, $category) {
        $penalty=0;
        foreach((array)$findings as $f){
            if(($f['category']??'')!==$category) continue;
            $title=(string)($f['title']??'');
            if($category==='performance' && preg_match('/^(Respuesta inicial|LCP |CLS |TBT |INP |TTFB |Lighthouse|PageSpeed\/Lighthouse|Demasiadas peticiones en navegador|Número elevado de peticiones|Transferencia total|Dependencia elevada de terceros|Tareas largas|Trabajo prolongado|Mucho JavaScript no utilizado|JavaScript no utilizado relevante|CSS no utilizado elevado|Motor Chrome real)/iu',$title)){
                continue;
            }
            if($category==='seo' && preg_match('/^(Falta el título SEO|Longitud del título|Falta meta description|Longitud de meta description|Datos estructurados JSON-LD|Schema\.org Markup no detectado|JSON-LD con errores|Sitemap XML no confirmado|Navegación agéntica)/iu',$title)){
                continue;
            }
            $penalty += MWD_Utils::severity_weight($f['severity']??'info');
        }
        return max(0,min(100,100-$penalty));
    }

    private static function build_technical_checks($metrics, $lang='es') {
        $lang=MWD_I18n::normalize_lang($lang);
        $home=(array)($metrics['checks']['homepage']??[]);
        $site=(array)($metrics['site']??[]);
        $agentic=(array)($metrics['agentic']??[]);

        $title=(array)($home['title']??[]);
        $titlePresent=!empty($title['present']);
        $titleLen=(int)($title['length']??0);
        $titleScore=$titlePresent?(($titleLen>=20&&$titleLen<=65)?100:75):0;

        $desc=(array)($home['description']??[]);
        $descPresent=!empty($desc['present']);
        $descLen=(int)($desc['length']??0);
        $descScore=$descPresent?(($descLen>=70&&$descLen<=180)?100:75):0;

        $schema=(array)($home['schema']??[]);
        $schemaCount=(int)($schema['count']??0);
        $schemaValid=(int)($schema['valid']??0);
        $schemaInvalid=(int)($schema['invalid']??0);
        $schemaMicro=(int)($schema['microdata']??0);
        $schemaRdfa=(int)($schema['rdfa']??0);
        $schemaPresent=!empty($schema['present']) || ($schemaCount+$schemaMicro+$schemaRdfa)>0;
        $schemaScore=0;
        if($schemaPresent && $schemaInvalid===0) $schemaScore=100;
        elseif($schemaValid>0 || $schemaMicro>0 || $schemaRdfa>0) $schemaScore=65;
        elseif($schemaCount>0) $schemaScore=25;

        $alt=(array)($home['alt']??[]);
        $altTotal=(int)($alt['total']??0);
        $altWith=(int)($alt['with_alt']??0);
        $altScore=max(0,min(100,(int)($alt['coverage']??($altTotal?round($altWith/$altTotal*100):100))));

        $sitemapScore=!empty($site['sitemap_ok'])?100:0;
        $agenticScore=max(0,min(100,(int)($agentic['score']??0)));

        $state=function($score,$good=90,$partial=60){
            if($score>=$good)return 'good';
            if($score>=$partial)return 'improvable';
            if($score>0)return 'partial';
            return 'missing';
        };

        $types=array_values(array_filter((array)($schema['types']??[]),'is_scalar'));
        $schemaParts=[];
        if($schemaCount>0)$schemaParts[]=sprintf('JSON-LD %d/%d',$schemaValid,$schemaCount);
        if($schemaMicro>0)$schemaParts[]='Microdata '.$schemaMicro;
        if($schemaRdfa>0)$schemaParts[]='RDFa '.$schemaRdfa;
        $schemaDetail=$schemaParts?implode(' · ',$schemaParts):($lang==='ca'?'No detectat':'No detectado');
        if($types) $schemaDetail.=' · '.implode(', ',array_slice(array_map('strval',$types),0,3));

        $signals=0;
        foreach(['webmcp','ai_catalog','llms_txt','llms_full_txt'] as $sig) if(!empty($agentic[$sig]))$signals++;

        $checks=[
            'schema'=>['score'=>$schemaScore,'state'=>$state($schemaScore,90,50),'detail'=>$schemaDetail],
            'sitemap'=>['score'=>$sitemapScore,'state'=>$sitemapScore===100?'good':'missing','detail'=>$sitemapScore===100?($lang==='ca'?'Sitemap XML vàlid':'Sitemap XML válido'):($lang==='ca'?'No confirmat':'No confirmado')],
            'title'=>['score'=>$titleScore,'state'=>$titleScore===100?'good':($titleScore>0?'improvable':'missing'),'detail'=>$titlePresent?sprintf($lang==='ca'?'%d caràcters':'%d caracteres',$titleLen):($lang==='ca'?'No detectat':'No detectado')],
            'description'=>['score'=>$descScore,'state'=>$descScore===100?'good':($descScore>0?'improvable':'missing'),'detail'=>$descPresent?sprintf($lang==='ca'?'%d caràcters':'%d caracteres',$descLen):($lang==='ca'?'No detectada':'No detectada')],
            'alt'=>['score'=>$altScore,'state'=>$state($altScore,95,80),'detail'=>$altTotal?sprintf($lang==='ca'?'%d/%d imatges':'%d/%d imágenes',$altWith,$altTotal):($lang==='ca'?'Sense imatges':'Sin imágenes')],
            'agentic'=>['score'=>$agenticScore,'state'=>$state($agenticScore,70,35),'detail'=>sprintf($lang==='ca'?'%d/4 senyals':'%d/4 señales',$signals)],
        ];
        $checkScore=round(
            $schemaScore*.20+
            $sitemapScore*.15+
            $titleScore*.15+
            $descScore*.15+
            $altScore*.15+
            $agenticScore*.20
        );
        return [$checks,$checkScore];
    }

    private static function finalize($id, $url) {
        $lang=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));
        $findings=(array)get_post_meta($id,'_mwd_findings',true); $metrics=(array)get_post_meta($id,'_mwd_metrics',true);

        // De-duplicate near-identical findings.
        $unique=[]; foreach($findings as $f){$key=md5(($f['category']??'').'|'.($f['severity']??'').'|'.preg_replace('/\s*\((mobile|desktop)\)$/i','',$f['title']??'')); if(!isset($unique[$key]))$unique[$key]=$f;}
        $findings=array_values($unique);
        $scoreFindings=$findings; // Keep source-language titles for deterministic scoring rules.
        if($lang==='ca'){foreach($findings as &$finding){$finding=MWD_I18n::translate_finding($finding,$lang);}unset($finding);}
        update_post_meta($id,'_mwd_findings',$findings);

        // Stable score model v2: structural checks + quantized mobile Lighthouse.
        // Desktop Lighthouse and a single server timing no longer move the score.
        [$technicalChecks,$seoChecklistScore]=self::build_technical_checks($metrics,$lang);
        $psiMobile=(array)($metrics['psi']['mobile']??[]);
        $basePerformance=self::stable_score_from_findings($scoreFindings,'performance');
        $baseSeo=self::stable_score_from_findings($scoreFindings,'seo');
        $baseAccessibility=self::stable_score_from_findings($scoreFindings,'accessibility');
        $baseSecurity=self::stable_score_from_findings($scoreFindings,'security');
        $baseQuality=self::stable_score_from_findings($scoreFindings,'quality');

        $mobilePerformance=!empty($psiMobile['available'])?self::quantize_score($psiMobile['performance']??null,5):null;
        $mobileAccessibility=!empty($psiMobile['available'])?self::quantize_score($psiMobile['accessibility']??null,5):null;
        $mobileSeo=!empty($psiMobile['available'])?self::quantize_score($psiMobile['seo']??null,5):null;
        $mobileBest=!empty($psiMobile['available'])?self::quantize_score($psiMobile['best_practices']??null,5):null;

        $scores=[];
        $scores['performance']=$mobilePerformance!==null?round($basePerformance*.45+$mobilePerformance*.55):$basePerformance;
        $scores['seo']=round($seoChecklistScore*.75+$baseSeo*.20+($mobileSeo!==null?$mobileSeo:100)*.05);
        $scores['accessibility']=$mobileAccessibility!==null?round($baseAccessibility*.70+$mobileAccessibility*.30):$baseAccessibility;
        $scores['security']=$baseSecurity;
        $scores['quality']=$mobileBest!==null?round($baseQuality*.80+$mobileBest*.20):$baseQuality;

        foreach($scores as $k=>$v)$scores[$k]=max(0,min(100,(int)$v));
        $overall=round($scores['performance']*.30+$scores['seo']*.25+$scores['accessibility']*.15+$scores['security']*.15+$scores['quality']*.15);

        $counts=['critical'=>0,'high'=>0,'medium'=>0,'low'=>0]; foreach($findings as $f)if(isset($counts[$f['severity']]))$counts[$f['severity']]++;
        $public=[]; foreach(['critical','high','medium'] as $sev){foreach($findings as $f){if(($f['severity']??'')!==$sev||empty($f['public']))continue;$key=strtolower($f['public']);if(!in_array($key,array_map('strtolower',$public),true))$public[]=$f['public'];if(count($public)>=5)break 2;}}

        $engines=['native'=>true,'browser_mobile'=>!empty($metrics['browser']['mobile']['available']),'browser_desktop'=>!empty($metrics['browser']['desktop']['available']),'lighthouse_mobile'=>!empty($metrics['psi']['mobile']['available']),'lighthouse_desktop'=>!empty($metrics['psi']['desktop']['available']),'crux'=>!empty($metrics['crux']['available'])];
        $coverage=40+($engines['browser_mobile']?12:0)+($engines['browser_desktop']?8:0)+($engines['lighthouse_mobile']?14:0)+($engines['lighthouse_desktop']?12:0)+($engines['crux']?14:0);
        $coverage_label=$coverage>=90?MWD_I18n::ui('coverage_very_high',$lang):($coverage>=68?MWD_I18n::ui('coverage_high',$lang):MWD_I18n::ui('coverage_standard',$lang));

        $home=(array)($metrics['homepage']??[]);
        $public_metrics=[
            'fetch_ms'=>isset($home['fetch_ms'])?(int)$home['fetch_ms']:null,
            'html_bytes'=>isset($home['html_bytes'])?(int)$home['html_bytes']:null,
            'dom_elements'=>isset($home['dom_elements'])?(int)$home['dom_elements']:null,
            'scripts'=>isset($home['scripts'])?(int)$home['scripts']:null,
            'stylesheets'=>isset($home['stylesheets'])?(int)$home['stylesheets']:null,
            'images'=>isset($home['images'])?(int)$home['images']:null,
            'third_party_domains'=>isset($home['third_party_domains'])?(int)$home['third_party_domains']:null,
            'content_encoding'=>!empty($home['content_encoding'])?(string)$home['content_encoding']:MWD_I18n::ui('not_confirmed',$lang),
        ];
        $public_psi_mobile=['available'=>!empty($psiMobile['available'])];
        if($public_psi_mobile['available']){
            foreach(['performance','accessibility','best_practices','seo'] as $key){
                if(isset($psiMobile[$key]))$public_psi_mobile[$key]=$psiMobile[$key];
            }
        }

        $summary=[
            'lang'=>$lang,
            'score_model'=>'stable-v2',
            'overall'=>$overall,
            'scores'=>$scores,
            'score_inputs'=>[
                'base_performance'=>$basePerformance,
                'mobile_performance_quantized'=>$mobilePerformance,
                'seo_checklist'=>$seoChecklistScore,
            ],
            'technical_checks'=>$technicalChecks,
            'counts'=>$counts,
            'public_findings'=>array_slice($public,0,4),
            'url'=>$url,
            'host'=>MWD_Utils::host($url),
            'completed'=>time(),
            'coverage'=>$coverage,
            'coverage_label'=>$coverage_label,
            'engines'=>$engines,
            'public_metrics'=>$public_metrics,
            'psi_mobile'=>$public_psi_mobile
        ];
        update_post_meta($id,'_mwd_summary',$summary); update_post_meta($id,'_mwd_status','complete'); update_post_meta($id,'_mwd_completed',time());
        return $summary;
    }

    public static function public_summary($id) {
        $summary=(array)get_post_meta($id,'_mwd_summary',true); if(!$summary){$lang=MWD_I18n::normalize_lang(get_post_meta($id,'_mwd_lang',true));return new WP_Error('summary',MWD_I18n::ui('report_not_ready',$lang));}
        return $summary;
    }
}
