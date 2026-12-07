/*
 * Sininho e menu da conta na barra superior. O contador de não lidas é atualizado a cada minuto; a lista das 10 mais
 * recentes é carregada ao abrir o sininho. Clicar num aviso abre o card no modal de tarefas do Metrics (ou a tela da
 * cerimônia) e marca como lido; o botão ao lado alterna entre lido e não lido.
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
    const toggleLabel = notice.read ? 'Marcar como não lida' : 'Marcar como lida';
    return `<div class="tb-notif${notice.read ? '' : ' unread'}">
      <a class="tb-notif-main" href="${escape(notice.openUrl)}" data-notice-open="${escape(notice.id)}" data-item-id="${escape(notice.itemId || '')}" data-task-id="${escape(notice.taskId || '')}" data-read-url="${escape(notice.readUrl)}">
        <span class="dot" aria-hidden="true"></span>
        <span class="tb-notif-body"><strong>${escape(notice.title)}</strong>${notice.subject ? `: <span class="tb-notif-subject">${escape(notice.subject)}</span>` : ''}
          ${change}${text}
          <span class="tb-notif-meta">${notice.actor ? `${escape(notice.actor)} · ` : ''}${escape(notice.ago)}${notice.read ? ' · lida' : ''}</span>
        </span>
      </a>
      <button type="button" class="tb-notif-toggle" data-notice-toggle="${escape(notice.read ? notice.unreadUrl : notice.readUrl)}" title="${toggleLabel}" aria-label="${toggleLabel}">
        ${notice.read
          ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="5"/></svg>'
          : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M5 12l5 5L20 7"/></svg>'}
      </button>
    </div>`;
  }

  const post = url => fetch(url, {method: 'POST', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrf()}});

  /**
   * Clique no aviso: marca como lido e abre no modal de tarefas do Metrics a task própria (taskId) ou o card do Monday
   * (itemId). Cerimônias vão para a tela delas.
   */
  async function openNotice(link, event) {
    const {itemId, taskId} = link.dataset;
    if ((!itemId && !taskId) || !window.ItemDetail?.canOpen() || !document.getElementById('item-modal')) return;
    event.preventDefault();
    close();
    if (taskId) window.ItemDetail.openTask(taskId);
    else window.ItemDetail.open(itemId);
    await post(link.dataset.readUrl).catch(() => null);
    load();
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
    $('tb-notif-list')?.addEventListener('click', async event => {
      const toggleButton = event.target.closest('[data-notice-toggle]');
      if (toggleButton) {
        event.stopPropagation();
        toggleButton.disabled = true;
        await post(toggleButton.dataset.noticeToggle).catch(() => null);
        load();
        return;
      }
      const link = event.target.closest('[data-notice-open]');
      if (link) openNotice(link, event);
    });
    document.addEventListener('click', event => { if (!event.target.closest('.tb-pop')) close(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') close(); });
    load();
    setInterval(() => { if (!document.hidden) load(); }, POLL_MS);
  });

  return {close, load};
})();
