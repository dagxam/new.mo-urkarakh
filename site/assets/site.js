(()=> {
  const root=document.documentElement;
  const panel=document.getElementById('access');
  const size=document.getElementById('access-size');
  const contrast=document.getElementById('access-contrast');
  const reset=document.getElementById('access-reset');
  const sizes=['100','150','200'];
  let state={size:'100',contrast:false};
  try {
    const saved=JSON.parse(localStorage.getItem('khaib_access_v2')||'null');
    if(saved&&sizes.includes(saved.size))state={size:saved.size,contrast:saved.contrast===true};
    else if(localStorage.getItem('khaib_access')==='1')state={size:'150',contrast:true};
  } catch {}
  const apply=(save=false)=>{
    root.dataset.textScale=state.size;
    root.classList.toggle('high-contrast',state.contrast);
    if(size)size.value=state.size;
    if(contrast)contrast.checked=state.contrast;
    if(save)try{localStorage.setItem('khaib_access_v2',JSON.stringify(state));}catch{}
  };
  apply();
  size?.addEventListener('change',()=>{if(sizes.includes(size.value)){state.size=size.value;apply(true);}});
  contrast?.addEventListener('change',()=>{state.contrast=contrast.checked;apply(true);});
  reset?.addEventListener('click',()=>{state={size:'100',contrast:false};apply(true);size?.focus();});
  panel?.addEventListener('keydown',e=>{if(e.key==='Escape'&&panel.open){panel.open=false;panel.querySelector('summary')?.focus();}});
  if(panel instanceof HTMLButtonElement) {
    panel.setAttribute('aria-pressed',String(state.contrast));
    panel.addEventListener('click',()=>{const on=!state.contrast;state={size:on?'200':'100',contrast:on};apply(true);panel.setAttribute('aria-pressed',String(on));});
  }
})();
