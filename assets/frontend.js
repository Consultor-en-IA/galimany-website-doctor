(function(){
  const $=(s,r=document)=>r.querySelector(s);
  const esc=s=>String(s??'').replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
  const tone=n=>n>=90?'excellent':n>=75?'good':n>=55?'warn':'poor';
  const bytes=n=>{n=Number(n);if(!Number.isFinite(n)||n<0)return '—';if(n<1024)return Math.round(n)+' B';if(n<1048576)return (n/1024).toFixed(n<10240?1:0)+' KB';return (n/1048576).toFixed(1)+' MB';};
  const ms=n=>Number.isFinite(Number(n))?Math.round(Number(n))+' ms':'—';
  const metric=(label,value,sub='')=>`<div class="mwd-public-metric"><span>${esc(label)}</span><strong>${esc(value)}</strong>${sub?`<small>${esc(sub)}</small>`:''}</div>`;
  const checkCard=(label,obj,t)=>{
    const score=Number(obj?.score??0);
    const state=obj?.state||'missing';
    const status=state==='good'?t.status_good:(state==='partial'?t.status_partial:(state==='improvable'?t.status_improvable:t.status_missing));
    const detail=obj?.detail||'';
    return `<div class="mwd-check-card ${esc(state)}"><div><span>${esc(label)}</span><strong>${esc(status)}</strong></div><i><b style="width:${Math.max(0,Math.min(100,score))}%"></b></i>${detail?`<small>${esc(detail)}</small>`:''}</div>`;
  };

  document.querySelectorAll('[data-mwd-root]').forEach(root=>{
    const lang=(root.dataset.mwdLang==='ca')?'ca':'es';
    const t=(MWD_DATA.i18n&&MWD_DATA.i18n[lang])?MWD_DATA.i18n[lang]:MWD_DATA.i18n.es;
    const labels={performance:t.performance,seo:t.seo,accessibility:t.accessibility,security:t.security,quality:t.quality};
    const form=$('[data-mwd-form]',root),input=$('[data-mwd-url]',root),progress=$('[data-mwd-progress]',root),stageEl=$('[data-mwd-stage]',root),pct=$('[data-mwd-percent]',root),bar=$('[data-mwd-bar]',root),err=$('[data-mwd-error]',root),report=$('[data-mwd-report]',root),contact=$('[data-mwd-contact-form]',root);
    const steps=[
      ['homepage',t.stage_homepage,20],
      ['site',t.stage_site,30],
      ['browser_mobile',t.stage_browser_mobile,45],
      ['browser_desktop',t.stage_browser_desktop,56],
      ['psi_mobile',t.stage_psi_mobile,70],
      ['psi_desktop',t.stage_psi_desktop,82],
      ['crux',t.stage_crux,92],
      ['finalize',t.stage_finalize,100]
    ];
    async function call(data){
      const body=new URLSearchParams({...data,lang,action:'mwd_scan_stage',nonce:MWD_DATA.nonce});
      const res=await fetch(MWD_DATA.ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body});
      const json=await res.json().catch(()=>null);
      if(!json||!json.success)throw new Error(json?.data?.message||t.generic_error);
      return json.data;
    }
    form.addEventListener('submit',async e=>{
      e.preventDefault();err.hidden=true;report.hidden=true;if(contact)contact.hidden=true;progress.hidden=false;form.classList.add('is-running');stageEl.textContent=t.validating;pct.textContent='5%';bar.style.width='5%';
      try{
        const start=await call({stage:'start',url:input.value});let final=null;
        for(const [st,label,p] of steps){stageEl.textContent=label;pct.textContent=p+'%';bar.style.width=p+'%';const d=await call({stage:st,id:start.id,token:start.token});if(st==='finalize')final=d.summary;}
        render(final);progress.hidden=true;form.classList.remove('is-running');report.hidden=false;if(contact)contact.hidden=false;report.scrollIntoView({behavior:'smooth',block:'start'});
      }catch(ex){progress.hidden=true;form.classList.remove('is-running');err.textContent=ex.message;err.hidden=false;}
    });
    function render(s){
      const scores=s.scores||{},findings=(s.public_findings||[]).slice(0,4),overall=Number(s.overall||0),pm=s.public_metrics||{},psi=s.psi_mobile||{},checks=s.technical_checks||{};
      const mainMetrics=[
        [t.response_html,ms(pm.fetch_ms)],[t.html,bytes(pm.html_bytes)],[t.dom_elements,pm.dom_elements??'—'],[t.scripts,pm.scripts??'—'],
        [t.css,pm.stylesheets??'—'],[t.images,pm.images??'—'],[t.third_party,pm.third_party_domains??'—'],[t.compression,pm.content_encoding||t.not_confirmed]
      ];
      const psiHtml=psi.available?`<div class="mwd-public-metrics-grid mwd-psi-grid">
        ${metric(t.performance,(psi.performance??'—')+'/100')}${metric(t.accessibility,(psi.accessibility??'—')+'/100')}${metric(t.best_practices,(psi.best_practices??'—')+'/100')}${metric('SEO',(psi.seo??'—')+'/100')}
      </div>`:`<div class="mwd-metric-unavailable"><strong>${esc(t.psi_unavailable)}</strong><p>${esc(t.psi_unavailable_text)}</p></div>`;
      const checkDefs=[
        ['schema',t.schema_markup],['sitemap',t.xml_sitemap],['title',t.title_tag],['description',t.meta_description],['alt',t.alt_attributes],['agentic',t.agentic_navigation]
      ];
      const checksHtml=checkDefs.map(([k,l])=>checkCard(l,checks[k]||{},t)).join('');
      report.innerHTML=`
        <div class="mwd-result-head">
          <div><span class="mwd-result-kicker">${esc(t.diagnostic_complete)}</span><h3>${esc(s.host)}</h3><p>${esc(t.assessment)}</p></div>
          <div class="mwd-ring ${tone(overall)}" style="--score:${overall}"><div><strong>${overall}</strong><span>/100</span></div></div>
        </div>
        <div class="mwd-coverage"><span>${esc(t.coverage)}</span><strong>${esc(s.coverage_label||t.coverage_standard)}</strong><i><b style="width:${Number(s.coverage||0)}%"></b></i></div>
        <div class="mwd-scorecards">${Object.entries(labels).map(([k,l])=>{const v=Number(scores[k]??0);return `<div class="mwd-scorecard"><div><span>${esc(l)}</span><strong>${v}</strong></div><i><b class="${tone(v)}" style="width:${v}%"></b></i></div>`}).join('')}</div>
        <section class="mwd-public-metrics"><div class="mwd-section-heading"><h4>${esc(t.main_metrics)}</h4></div><div class="mwd-public-metrics-grid">${mainMetrics.map(m=>metric(m[0],m[1])).join('')}</div></section>
        <section class="mwd-public-metrics"><div class="mwd-section-heading"><h4>${esc(t.technical_checks)}</h4></div><div class="mwd-check-grid">${checksHtml}</div></section>
        <section class="mwd-public-metrics"><div class="mwd-section-heading"><span>${esc(t.mobile_lab)}</span><h4>${esc(t.psi_mobile)}</h4></div>${psiHtml}</section>
        <div class="mwd-public-findings"><h4>${esc(t.priorities)}</h4>${findings.length?`<div class="mwd-find-list">${findings.map(f=>`<div><i></i><p>${esc(f)}</p></div>`).join('')}</div>`:`<p class="mwd-clean">${esc(t.clean)}</p>`}</div>`;
    }
  });
})();
