/*
 * Sininho e menu da conta na barra superior. O contador de não lidas é atualizado a cada minuto; a lista das 10 mais
 * recentes é carregada ao abrir o sininho. Clicar num aviso abre o card ou a cerimônia e marca como lido no servidor.
 */
window.AccountMenu = (() => {
  const POLL_MS = 60000;
  const $ = id => document.getElementById(id);
  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));
  const pairs = [['tb-bell', 'tb-notifs'], ['tb-avatar-btn', 'tb-menu']];

  function setBadge(count) {
    const badge = $('tb-badge');
    if (!badge) return;
    badge.hidden = !count;
    badge.textContent = count > 9 ? '9+' : String(count);
    $('tb-bell')?.setAttribute('aria-label', count ? `Notificações, ${count} não lida${count > 1 ? 's' : ''}` : 'Notificações');
    const readAll = $('tb-read-all');
    if (readAll) readAll.disabled = !count;
  }

  function item(notice) {
    const change = notice.from || notice.to
      ? `<div class="tb-notif-change"><span class="tb-pill">${escape(notice.from || '—')}</span><span aria-hidden="true">→</span><span class="tb-pill to">${escape(notice.to || '—')}</span></div>` : '';
    const text = !change && notice.text ? `<div class="tb-notif-text">${escape(notice.text)}</div>` : '';
    return `<a class="tb-notif${notice.read ? '' : ' unread'}" href="${escape(notice.openUrl)}">
      <span class="dot" aria-hidden="true"></span>
      <span class="tb-notif-body"><strong>${escape(notice.title)}</strong>${notice.subject ? `: <span class="tb-notif-subject">${escape(notice.subject)}</span>` : ''}
        ${change}${text}
        <span class="tb-notif-meta">${notice.actor ? `${escape(notice.actor)} · ` : ''}${escape(notice.ago)}${notice.read ? ' · lida' : ''}</span>
      </span></a>`;
  }

  async function load() {
    try {
      const response = await fetch('/api/notifications', {headers: {Accept: 'application/json'}});
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const data = await response.json();
      setBadge(data.unread);
      const list = $('tb-notif-list');
      if (list) list.innerHTML = data.items.length ? data.items.map(item).join('') : '<p class="tb-empty">Nenhuma notificação por enquanto. Escolha o que receber em <a href="/perfil/notificacoes">Preferências</a>.</p>';
    } catch (error) {
      const list = $('tb-notif-list');
      if (list && !list.querySelector('.tb-notif')) list.innerHTML = '<p class="tb-empty">Não foi possível carregar as notificações.</p>';
    }
  }

  async function readAll() {
    const response = await fetch('/notificacoes/lidas', {method: 'POST', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf()}});
    if (response.ok) load();
  }

  function close() {
    for (const [buttonId, panelId] of pairs) {
      const panel = $(panelId);
      if (panel) panel.hidden = true;
      $(buttonId)?.setAttribute('aria-expanded', 'false');
    }
  }

  function toggle(buttonId, panelId) {
    const panel = $(panelId);
    const opening = panel.hidden;
    close();
    if (!opening) return;
    panel.hidden = false;
    $(buttonId).setAttribute('aria-expanded', 'true');
    if (panelId === 'tb-notifs') load();
  }

  document.addEventListener('DOMContentLoaded', () => {
    for (const [buttonId, panelId] of pairs) $(buttonId)?.addEventListener('click', event => { event.stopPropagation(); toggle(buttonId, panelId); });
    $('tb-read-all')?.addEventListener('click', event => { event.stopPropagation(); readAll(); });
    document.addEventListener('click', event => { if (!event.target.closest('.tb-pop')) close(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') close(); });
    load();
    setInterval(() => { if (!document.hidden) load(); }, POLL_MS);
  });

  return {close, load};
})();
