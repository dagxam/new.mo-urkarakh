(() => {
  'use strict';
  const script = document.currentScript;
  const running = script?.dataset.khaibRelease;
  const valid = value => /^[a-f0-9]{40}$/.test(value || '');
  if (!valid(running) || !document.body) return;

  let busy = false, lastCheck = -Infinity, offered = '', dismissed = '', armed = false;
  let dirty = script.dataset.postPage === 'true';
  const watch = event => {
    const field = event.target;
    if (field.closest?.('form[method="post" i]') && field.matches('input:not([type="hidden"]),textarea,select')) {
      dirty = true;
      if (armed) {
        armed = false;
        update.textContent = 'Обновить';
        note.textContent = defaultNote;
      }
    }
  };
  document.addEventListener('input', watch, true);
  document.addEventListener('change', watch, true);

  const defaultNote = 'Новая версия готова. Обновите страницу, чтобы увидеть изменения.';
  const el = (tag, cls, content) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (content) node.textContent = content;
    return node;
  };
  const box = el('section', 'khaib-release');
  box.setAttribute('aria-label', 'Обновление сайта');
  box.setAttribute('role','region');
  box.hidden = true;
  const heading = el('h2', '', 'Доступно обновление');
  const note = el('p', '', defaultNote);
  note.setAttribute('role', 'status');
  const buttons = el('div', 'khaib-release-actions');
  const update = el('button', 'khaib-release-primary', 'Обновить');
  const later = el('button', 'khaib-release-secondary', 'Позже');
  update.type = later.type = 'button';
  buttons.append(update, later);
  box.append(heading, note, buttons);
  document.body.append(box);

  later.addEventListener('click', () => {
    dismissed = offered;
    box.hidden = true;
  });
  update.addEventListener('click', () => {
    if (!valid(offered) || offered === running) return;
    if (dirty && !armed) {
      armed = true;
      note.textContent = 'Есть несохранённые изменения. Сначала сохраните их или подтвердите обновление без сохранения.';
      update.textContent = 'Обновить без сохранения';
      return;
    }
    const url = new URL(location.href);
    url.searchParams.set('_cms', offered.slice(0, 12));
    location.replace(url.href);
  });

  async function check() {
    if (busy || document.hidden || Date.now() - lastCheck < 4000) return;
    busy = true;
    lastCheck = Date.now();
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 8000);
    try {
      const probe = new URL('/deploy-version.txt', location.origin);
      probe.searchParams.set('_check', String(lastCheck));
      const response = await fetch(probe.href, {
        cache: 'no-store', credentials: 'same-origin', redirect: 'error', signal: controller.signal
      });
      if (!response.ok) return;
      const next = (await response.text()).trim();
      if (!valid(next)) return;
      if (next === running) { offered = ''; box.hidden = true; return; }
      if (next === offered) return;
      offered = next;
      if (offered === dismissed) return;
      armed = false;
      note.textContent = defaultNote;
      update.textContent = 'Обновить';
      box.hidden = false;
      note.textContent = defaultNote + ' Версия ' + next.slice(0,7) + '.';
    } catch {
      // A failure to check does not interrupt the page or imply an update.
    } finally {
      clearTimeout(timer);
      busy = false;
    }
  }
  window.addEventListener('focus', check);
  window.addEventListener('online', check);
  window.addEventListener('pageshow', check);
  document.addEventListener('visibilitychange', check);
  setInterval(check, 45000);
  check();
})();
