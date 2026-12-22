=== Galimany Website Doctor ===
Contributors: francescgaly
Tags: performance, pagespeed, lighthouse, crux, chrome, waterfall, seo, accessibility, security, audit, catalan, spanish
Requires at least: 6.4
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Auditoría externa bilingüe (castellano/catalán) de rendimiento, Core Web Vitals, SEO técnico, accesibilidad, seguridad y navegación agéntica sin instalar nada en la web analizada.

== Uso ==
1. Activa el plugin.
2. En Website Doctor > Configuración define límites, APIs y, si procede, el motor Chrome externo.
3. Usa [galimany_website_doctor_es] para la versión en castellano.
4. Usa [galimany_website_doctor_ca] para la versión en catalán.
5. Opcionalmente añade un formulario o CTA al final del informe con los atributos cta_shortcode y cta_title o mediante el filtro gwd_cta_html.
5. El idioma del shortcode queda guardado en cada análisis y se conserva en el informe técnico del administrador.
6. Los visitantes reciben un diagnóstico resumido; el detalle técnico completo queda en Website Doctor > Informes.

== Idiomas ==
* Castellano: interfaz, progreso, errores, informe público, formulario de contacto e informe técnico privado.
* Català: interfície, progrés, errors, informe públic, formulari de contacte i informe tècnic privat.
* PageSpeed se solicita con el locale correspondiente para mantener la coherencia del informe cuando Google ofrece traducción.
* El listado del administrador identifica cada informe como ES o CA.

== Motores ==
* Auditor nativo remoto: HTML, DOM, CSS, JS, imágenes, formularios, headers, robots.txt, sitemap, schema, accesibilidad y seguridad externa.
* Browser Engine externo opcional: Chrome real móvil/escritorio, waterfall, recursos fallidos, terceros, consola, cobertura JS/CSS, tareas largas, LCP exacto, CLS y filmstrip.
* Google PageSpeed Insights API: Lighthouse móvil y escritorio.
* Chrome UX Report API (CrUX): experiencia real p75 cuando Google dispone de datos suficientes.

== Seguridad y control de cuota ==
* Protección SSRF en WordPress y de nuevo dentro del motor Chrome.
* El motor externo usa HMAC-SHA256, timestamp y nonce anti-replay.
* Bloqueo de localhost, redes privadas/reservadas y puertos no web.
* Límites configurables por IP/hora, IP/día y global/día.
* Cooldown configurable por dominio.
* Fases secuenciales, con token temporal e idempotencia.
* Limpieza diaria de análisis incompletos y de capturas al eliminar informes.

== Privacidad comercial ==
El visitante ve puntuaciones, cobertura, métricas principales, PageSpeed/Lighthouse móvil y prioridades resumidas. Waterfall, consola, URLs técnicas, capturas, evidencias, recomendaciones y oportunidades detalladas quedan solo en el administrador.

== Changelog ==
= 1.4.0 =
* CTA final opcional y configurable mediante los atributos cta_shortcode / cta_title o el filtro gwd_cta_html.
* Informe público simplificado: sin badges de motores, sin etiqueta “Datos del análisis” y Lighthouse móvil reducido a Performance, Accesibilidad, Best Practices y SEO.
* Nuevo bloque público de comprobaciones: Schema.org Markup, XML Sitemap, Title Tag, Meta Description, ALT Attributes y Navegación agéntica.
* Nuevo modelo de puntuación estable v2: elimina la doble ponderación de Lighthouse, ignora timings puntuales del servidor para la nota y usa Lighthouse móvil cuantizado.
* Detección de sitemap WordPress, JSON-LD/Microdata/RDFa y señales WebMCP/ai-catalog/llms.

= 1.3.0 =
* Dos shortcodes públicos: castellano y catalán.
* Botón principal cambiado a “Analizar web en 1 minuto” / “Analitzar web en 1 minut”.
* El idioma se guarda en cada análisis y se conserva en el informe privado.
* Informe público, mensajes de progreso, errores y CTA bilingües.
* Informe técnico del administrador adaptado al idioma de origen.
* CTA configurable por separado en castellano y catalán.
* PageSpeed solicitado con locale ES/CA.
* Columna ES/CA en el listado privado de informes.

= 1.2.1 =
* Métricas principales y PageSpeed/Lighthouse móvil añadidos al informe público.
* Ajustes de textos y contraste del CTA.

= 1.2.0 =
* Integración opcional con un Browser Engine externo basado en Chrome/Puppeteer.
* Análisis móvil y/o escritorio con navegador real.
* Waterfall privado, cobertura JS/CSS, Long Tasks, consola, LCP, CLS y filmstrip.
* Autenticación HMAC-SHA256 con timestamp y nonce anti-replay entre WordPress y el motor.

= 1.1.0 =
* CrUX separado de PageSpeed y fallback de URL a origen.
* Límites antiabuso por hora, día, global y dominio.
* Fases idempotentes y ordenadas; tokens de análisis con caducidad.
* Exportación JSON privada del informe técnico.

= 1.0.0 =
* Primera versión pública.
