# Galimany Website Doctor

![WordPress](https://img.shields.io/badge/WordPress-6.4%2B-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white)
![Version](https://img.shields.io/badge/Version-1.4.0-success)
![Languages](https://img.shields.io/badge/Languages-ES%20%2F%20CA-06b6d4)
![License](https://img.shields.io/badge/License-GPL--2.0--or--later-blue)
![Website](https://img.shields.io/badge/Website-meridianset.com-0f172a)

[English](#english) · [Español](#español)

![Galimany Website Doctor — Public Audit Report](docs/diagnostico-publico.png)
*Public diagnostic report ("Diagnóstico completado") — bilingual ES / CA output with full technical report stored privately in WordPress.*

---

## English

**Galimany Website Doctor** is a bilingual (**Spanish / Catalan**) external website audit plugin for WordPress. It analyzes performance, Core Web Vitals, technical SEO, accessibility, security, frontend quality, and agentic discovery without installing anything on the target site.

Visitors receive a polished executive summary designed to convert leads, while the complete technical diagnosis stays private inside WordPress Admin.

> **Note:** Automated external audits provide a technical snapshot rather than a full internal review; always test and back up your site before applying optimizations.

### Key Features

- **Multi-Engine Audit Architecture**
  - **Native remote auditor:** Inspects HTML, DOM structure, CSS, JS, images, forms, HTTP headers, `robots.txt`, XML sitemaps, structured data, accessibility, and external security signals.
  - **Google PageSpeed Insights API:** Runs mobile and desktop Lighthouse measurements (requested with the matching `ES`/`CA` locale).
  - **Chrome UX Report API (CrUX):** Pulls real-user p75 experience data when sufficient field data is available (with automatic URL-to-origin fallback).
  - **Optional External Browser Engine (real Chrome / Puppeteer):** Captures network waterfall, failed requests, third-party domains, console errors, JS/CSS code coverage, Long Tasks, exact LCP selector, CLS, and loading filmstrip.
- **Bilingual (Spanish & Catalan) End-to-End**
  - Dedicated shortcodes: `[galimany_website_doctor_es]` and `[galimany_website_doctor_ca]` (plus short alias `[galimany_website_doctor]`).
  - Localized progress stages, error messages, public reports, admin technical reports, and Google PageSpeed locales.
  - Optional customizable CTA / contact form via `cta_shortcode` & `cta_title` attributes (compatible with any form plugin) or the `gwd_cta_html` filter.
  - Stores the origin language on each report and tags entries as `ES` or `CA` in the admin list.
- **SEO & Agentic Discovery Checks (v1.4.0)**
  - Evaluates **Schema.org Markup** (JSON-LD / Microdata / RDFa), **XML Sitemap** (including WordPress core sitemaps), **Title Tag**, **Meta Description**, **ALT Attributes**, and **Agentic Navigation** signals (`WebMCP`, `ai-catalog`, `llms`).
- **Stable Scoring Model v2**
  - Eliminates Lighthouse double-weighting, ignores transient server timing spikes for the headline score, and uses quantized mobile Lighthouse scoring.
- **Security & Anti-Abuse Controls**
  - Dual SSRF protection (inside WordPress and again inside the Chrome engine), blocking `localhost`, private/reserved IP ranges, and non-web ports.
  - Requests to the external Chrome engine are signed with **HMAC-SHA256**, timestamp, and anti-replay nonce.
  - Configurable rate limits per IP/hour, IP/day, global/day, plus domain cooldown.
  - Sequential, idempotent scan stages with expiring session tokens and daily cleanup (`mwd_daily_cleanup`).
- **Commercial Privacy Split**
  - **Public report:** Overall & category scores, coverage indicator, core metrics, SEO & agentic checks, mobile Lighthouse scores, and top priorities.
  - **Private admin report (`Website Doctor > Informes`):** Waterfall, console errors, filmstrip, technical URLs, detailed evidence, prioritized recommendations, Lighthouse opportunities, and JSON / print-PDF export.

### Installation & Usage

1. Upload this plugin folder to `wp-content/plugins/` (or install the release ZIP via **Plugins > Add New > Upload Plugin**).
2. Activate **Galimany Website Doctor**.
3. Open **Website Doctor > Configuración** to configure rate limits, Google PageSpeed / CrUX API keys, and (optionally) an external **Browser Engine** over HTTPS.
4. Embed `[galimany_website_doctor_es]` on your Spanish page or `[galimany_website_doctor_ca]` on your Catalan page.
   - Optionally append a contact form: `[galimany_website_doctor_es cta_shortcode='[your_form_shortcode]' cta_title="Need help improving your site?"]` (or hook into the `gwd_cta_html` filter).
5. Review full private technical reports under **Website Doctor > Informes**.

### Requirements

- **WordPress:** 6.4 or higher
- **PHP:** 7.4 or higher
- **Optional:** Google PageSpeed Insights / CrUX API key, any form shortcode plugin for the optional CTA block, and an external Browser Engine (HTTPS) for real Chrome telemetry.

### Official Website & Support

For documentation, updates, and custom WordPress / AI consulting, visit **[meridianset.com](https://meridianset.com)**.

### License

This project is licensed under the **GNU General Public License v2.0 or later (`GPL-2.0-or-later`)** — see the [`LICENSE`](LICENSE) file for details.

---

## Español

**Galimany Website Doctor** es un plugin bilingüe (**castellano / catalán**) de auditoría web externa para WordPress. Evalúa rendimiento, Core Web Vitals, SEO técnico, accesibilidad, seguridad, calidad frontend y navegación agéntica sin instalar nada en la web analizada.

El visitante recibe un informe comercial resumido pensado para captar oportunidades, mientras que el diagnóstico técnico completo permanece privado dentro del panel de WordPress.

> **Aviso:** Las auditorías externas automatizadas ofrecen una fotografía técnica inicial, no una auditoría interna completa; haz siempre copia de seguridad antes de aplicar cambios.

### Características principales

- **Arquitectura multimotor**
  - **Auditor nativo remoto:** analiza HTML, DOM, CSS, JS, imágenes, formularios, cabeceras HTTP, `robots.txt`, sitemap XML, datos estructurados, accesibilidad y seguridad externa.
  - **Google PageSpeed Insights API:** Lighthouse móvil y escritorio con el locale correspondiente (`ES` / `CA`).
  - **Chrome UX Report API (CrUX):** experiencia real p75 cuando Google dispone de datos (con fallback automático de URL a origen).
  - **Browser Engine externo opcional (Chrome real / Puppeteer):** waterfall de red, peticiones fallidas, dominios de terceros, errores de consola, cobertura JS/CSS, tareas largas, selector exacto de LCP, CLS y filmstrip de carga.
- **Bilingüe completo (castellano y catalán)**
  - Shortcodes dedicados: `[galimany_website_doctor_es]` y `[galimany_website_doctor_ca]` (además del alias corto `[galimany_website_doctor]`).
  - Interfaz, progreso, errores, informe público e informe técnico privado adaptados al idioma.
  - Bloque CTA / formulario de contacto opcional y personalizable mediante los atributos `cta_shortcode` y `cta_title` (compatible con cualquier plugin de formularios) o el filtro `gwd_cta_html`.
  - Cada informe guarda su idioma y aparece identificado como `ES` o `CA` en el listado del administrador.
- **Comprobaciones SEO y descubrimiento agéntico (v1.4.0)**
  - Evalúa **Schema.org Markup** (JSON-LD / Microdata / RDFa), **XML Sitemap** (incluyendo sitemaps nativos de WordPress), **Title Tag**, **Meta Description**, **ALT Attributes** y señales de **Navegación agéntica** (`WebMCP`, `ai-catalog`, `llms`).
- **Modelo de puntuación estable v2**
  - Elimina la doble ponderación de Lighthouse, ignora picos puntuales del servidor en la nota global y cuantiza la puntuación de Lighthouse móvil.
- **Seguridad y control de cuota**
  - Protección SSRF doble (en WordPress y en el motor Chrome), bloqueando `localhost`, redes privadas/reservadas y puertos no web.
  - Comunicación firmada con **HMAC-SHA256**, timestamp y nonce anti-replay.
  - Límites configurables por IP/hora, IP/día, global/día y *cooldown* por dominio.
  - Fases secuenciales idempotentes con tokens temporales y limpieza diaria automática (`mwd_daily_cleanup`).
- **Privacidad comercial**
  - **Visitante:** puntuación global y por categorías, cobertura, métricas principales, comprobaciones SEO/agénticas, Lighthouse móvil y prioridades resumidas.
  - **Administrador (`Website Doctor > Informes`):** waterfall, consola, filmstrip, URLs técnicas, evidencias, recomendaciones, oportunidades Lighthouse y exportación JSON / PDF.

### Instalación y uso

1. Sube la carpeta del plugin a `wp-content/plugins/` (o instala el ZIP desde **Plugins > Añadir nuevo > Subir plugin**).
2. Activa **Galimany Website Doctor**.
3. En **Website Doctor > Configuración** define límites, APIs de Google (PageSpeed / CrUX) y, si procede, el motor Chrome real externo por HTTPS.
4. Añade `[galimany_website_doctor_es]` en tu página en castellano o `[galimany_website_doctor_ca]` en tu página en catalán.
   - Si quieres mostrar un formulario de contacto al final del informe: `[galimany_website_doctor_es cta_shortcode='[tu_shortcode_de_formulario]' cta_title="¿Te ayudo a mejorar tu web?"]`.
5. Consulta el diagnóstico técnico completo en **Website Doctor > Informes**.

### Web oficial y soporte

Para soporte, actualizaciones y más recursos de WordPress, visita **[meridianset.com](https://meridianset.com)**.

### Licencia

Este proyecto se distribuye bajo la licencia **GNU General Public License v2.0 or later (`GPL-2.0-or-later`)**. Consulta el archivo [`LICENSE`](LICENSE) para más detalles.

---

**Francesc Galimany** · [meridianset.com](https://meridianset.com) · 657 833 081
