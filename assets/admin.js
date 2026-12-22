document.addEventListener('click',async e=>{
  const del=e.target.closest('[data-mwd-delete]');
  if(del){
    const lang=del.dataset.mwdLang==='ca'?'ca':'es';
    const question=lang==='ca'?'Eliminar definitivament aquest informe?':'¿Eliminar definitivamente este informe?';
    if(!confirm(question))return;
    const body=new URLSearchParams({action:'mwd_admin_delete_report',nonce:MWD_ADMIN.nonce,id:del.dataset.mwdDelete});
    const r=await fetch(MWD_ADMIN.ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body});
    const j=await r.json(); if(j.success)location.href='admin.php?page=mwd-reports'; return;
  }
  const test=e.target.closest('[data-mwd-test-engine]');
  if(test){
    const result=document.querySelector('[data-mwd-engine-result]');
    test.disabled=true; if(result){result.textContent='Comprobando…';result.className='mwd-engine-test';}
    try{
      const body=new URLSearchParams({action:'mwd_test_browser_engine',nonce:MWD_ADMIN.nonce});
      const r=await fetch(MWD_ADMIN.ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body});
      const j=await r.json();
      if(!j.success)throw new Error(j?.data?.message||'No se pudo conectar.');
      if(result){result.textContent='✓ '+j.data.message;result.className='mwd-engine-test ok';}
    }catch(err){if(result){result.textContent='✕ '+err.message;result.className='mwd-engine-test bad';}}
    finally{test.disabled=false;}
  }
});
