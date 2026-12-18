document.addEventListener('click',e=>{const t=e.target.closest('button[data-tag]');if(t){const a=document.querySelector('textarea[name="body"]');if(!a)return;const tag=t.dataset.tag;if(!['strong','em','h2','p','blockquote'].includes(tag))return;const start=a.selectionStart,end=a.selectionEnd;const selection=a.value.slice(start,end);a.setRangeText('<'+tag+'>'+selection+'</'+tag+'>',start,end,'end');a.dispatchEvent(new Event('input',{bubbles:true}));a.focus();}const b=e.target.closest('button[data-confirm]');if(b&&b.dataset.confirm&&!window.confirm(b.dataset.confirm))e.preventDefault();});
(() => {
  const title = document.querySelector('input[name="title"]');
  const logo = document.querySelector('input[name="admin_logo"]');
  if (!logo || !title) return;
  const brand = document.querySelector('.admin-brand-copy strong');
  const original = brand?.textContent;
  title.addEventListener('input', () => {
    if (brand) brand.textContent = title.value.trim() || original;
  });
  const image = document.querySelector('.admin-logo-preview') || document.createElement('img');
  image.className = 'admin-logo-preview';
  image.alt = 'Предпросмотр логотипа панели';
  if (!image.isConnected) logo.parentElement.after(image);
  const preview = () => {
    image.hidden = true;
    image.removeAttribute('src');
    if (!logo.value.trim()) return;
    try {
      const url = new URL(logo.value.trim(), location.origin);
      if (url.protocol !== 'https:' || url.username || url.password) return;
      image.onload = () => { image.hidden = false; };
      image.src = url.href;
    } catch {}
  };
  logo.addEventListener('change', preview);
  preview();
})();
