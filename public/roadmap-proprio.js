/* Roadmap próprio: épicos das tabelas do Metrics na linha do tempo, com as sprints no topo, o progresso de cada épico
 * e as tasks dele. Nenhum link leva ao Monday: a task abre o modal dela na tela Tarefas (/tarefas?task=ID, id da task). */
window.RoadmapProprio = (() => {
  const state = {epics:[], sprints:[], open:new Set(), editing:null, canEdit:Boolean(window.ROADMAP_CAN_EDIT)};
  const el = id => document.getElementById(id);
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const DAY = 86400000;
  const MONTHS = ['jan','fev','mar','abr','mai','jun','jul','ago','set','out','nov','dez'];
  const parse = value => new Date(`${value}T00:00:00`);
  const brDate = value => value ? value.split('-').reverse().join('/') : '—';
  const hours = value => `${Number(value || 0).toLocaleString('pt-BR', {maximumFractionDigits:1})}h`;

  async function request(url, method = 'GET', body) {
    const response = await fetch(url, {
      method,
      headers: {'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''},
      body: body === undefined ? undefined : JSON.stringify(body)
    });
    if (response.redirected && new URL(response.url).pathname === '/login') { location.assign('/login'); throw new Error('Sessão encerrada. Faça login novamente.'); }
    const result = await response.json().catch(() => ({}));
    if (response.status === 403) throw new Error('Você não tem permissão para esta ação.');
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Falha na comunicação com o servidor.');
    return result;
  }

  function showError(text) {
    el('rm-error').textContent = text;
    el('rm-error').hidden = !text;
  }

  /** Período coberto pela linha do tempo: do começo do primeiro mês ao fim do último, entre épicos e sprints. */
  function range(dated) {
    const dates = [...dated.flatMap(epic => [epic.startsOn, epic.endsOn]), ...state.sprints.flatMap(sprint => [sprint.startsOn, sprint.endsOn])].filter(Boolean).map(parse);
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const min = dates.length ? new Date(Math.min(...dates)) : today;
    const max = dates.length ? new Date(Math.max(...dates)) : today;
    return {start:new Date(min.getFullYear(), min.getMonth(), 1), end:new Date(max.getFullYear(), max.getMonth() + 1, 0), today};
  }

  function position(period, from, to) {
    const total = (period.end - period.start) / DAY + 1;
    const left = Math.max(0, (parse(from) - period.start) / DAY);
    const width = Math.max(.5, (parse(to) - parse(from)) / DAY + 1);
    return {left:left / total * 100, width:Math.min(width, total - left) / total * 100};
  }

  function months(period) {
    const total = (period.end - period.start) / DAY + 1;
    const items = [];
    for (let day = new Date(period.start); day <= period.end; day = new Date(day.getFullYear(), day.getMonth() + 1, 1)) {
      const last = new Date(day.getFullYear(), day.getMonth() + 1, 0);
      const width = ((last - day) / DAY + 1) / total * 100;
      items.push(`<div class="rm-month" style="width:${width}%">${MONTHS[day.getMonth()]} ${String(day.getFullYear()).slice(2)}</div>`);
    }
    return items.join('');
  }

  function detail(epic) {
    const tasks = epic.tasks.length
      ? `<ul class="rm-tasks">${epic.tasks.map(task => `<li><span class="pill ${SprintRules.isDone(task.status) ? 'ok' : ''}">${escape(task.status || 'Sem status')}</span><a href="/tarefas?task=${encodeURIComponent(task.id)}">${escape(task.name)}</a>${task.estimateHours !== null ? `<small class="pill">${hours(task.estimateHours)}</small>` : ''}</li>`).join('')}</ul>`
      : '<div class="empty">Nenhuma task vinculada a este épico.</div>';
    const actions = state.canEdit ? `<div class="rm-edit">
        <button type="button" class="btn link" data-action="edit" data-id="${epic.id}">Editar</button>
        <button type="button" class="btn link" data-action="${epic.archivedAt ? 'unarchive' : 'archive'}" data-id="${epic.id}">${epic.archivedAt ? 'Desarquivar' : 'Arquivar'}</button>
        <button type="button" class="btn danger" data-action="delete" data-id="${epic.id}">Excluir</button>
      </div>` : '';
    const p = epic.progress;
    return `<div class="rm-detail" id="rm-detail-${epic.id}">
      ${epic.description ? `<p>${escape(epic.description)}</p>` : ''}
      <div class="rm-stats"><span><b>${p.done}</b> de <b>${p.total}</b> tasks implementadas (${p.percent}%)</span><span>Estimado <b>${hours(p.estimateHours)}</b></span><span>Real <b>${hours(p.realHours)}</b></span><span>${brDate(epic.startsOn)} a ${brDate(epic.endsOn)}</span></div>
      ${tasks}${actions}
    </div>`;
  }

  function label(epic) {
    const expanded = state.open.has(epic.id);
    return `<div class="rm-label"><button type="button" data-action="toggle" data-id="${epic.id}" aria-expanded="${expanded}" aria-controls="rm-detail-${epic.id}" title="${escape(epic.name)}">${expanded ? '▾' : '▸'} ${escape(epic.name)}</button>
      <small>${epic.archivedAt ? 'Arquivado · ' : ''}${escape(epic.status || 'Sem status')} · ${epic.progress.done}/${epic.progress.total} tasks</small></div>`;
  }

  function render() {
    const dated = state.epics.filter(epic => epic.startsOn && epic.endsOn);
    const undated = state.epics.filter(epic => !(epic.startsOn && epic.endsOn));
    const period = range(dated);
    const todayLeft = position(period, period.today.toISOString().slice(0, 10), period.today.toISOString().slice(0, 10)).left;
    const todayLine = period.today >= period.start && period.today <= period.end ? `<div class="rm-today" style="left:${todayLeft}%" title="Hoje"></div>` : '';
    const sprints = state.sprints.filter(sprint => sprint.startsOn && sprint.endsOn).map(sprint => {
      const box = position(period, sprint.startsOn, sprint.endsOn);
      const kind = sprint.isCurrent ? 'current' : sprint.completedAt ? 'done' : '';
      return `<div class="rm-sprint ${kind}" style="left:${box.left}%;width:${box.width}%" title="${escape(sprint.name)}: ${brDate(sprint.startsOn)} a ${brDate(sprint.endsOn)}">${escape(sprint.name)}</div>`;
    }).join('');
    const rows = dated.map(epic => {
      const box = position(period, epic.startsOn, epic.endsOn);
      const done = epic.progress.total > 0 && epic.progress.done === epic.progress.total;
      return `<div class="rm-row">${label(epic)}<div class="rm-track">${todayLine}<div class="rm-bar ${done ? 'done' : ''}" style="left:${box.left}%;width:${box.width}%" title="${escape(epic.name)}: ${brDate(epic.startsOn)} a ${brDate(epic.endsOn)} · ${epic.progress.percent}%"><i style="width:${epic.progress.percent}%"></i><span>${epic.progress.percent}%</span></div></div></div>${state.open.has(epic.id) ? detail(epic) : ''}`;
    }).join('');
    el('rm-grid').innerHTML = dated.length
      ? `<div class="rm-months">${months(period)}</div>${sprints ? `<div class="rm-sprints" aria-label="Sprints">${sprints}</div>` : ''}${rows}`
      : '<div class="empty">Nenhum épico com período definido.</div>';
    el('rm-undated').innerHTML = undated.length
      ? undated.map(epic => `<div class="rm-row">${label(epic)}</div>${state.open.has(epic.id) ? detail(epic) : ''}`).join('')
      : '<div class="empty">Todos os épicos têm período.</div>';
  }

  async function load() {
    try {
      showError('');
      const [epics, sprints] = await Promise.all([
        request(`/api/epics${el('rm-archived').checked ? '?archived=1' : ''}`),
        request('/api/sprints').catch(() => ({sprints:[]})),
      ]);
      state.epics = epics.epics;
      state.sprints = sprints.sprints;
      render();
    } catch (error) {
      showError(error.message);
    }
  }

  function openForm(epic = null) {
    state.editing = epic;
    const form = el('rm-form');
    el('rm-dialog-title').textContent = epic ? 'Editar épico' : 'Novo épico';
    form.name.value = epic?.name || '';
    form.starts_on.value = epic?.startsOn || '';
    form.ends_on.value = epic?.endsOn || '';
    form.status.value = epic?.status || '';
    form.description.value = epic?.description || '';
    el('rm-form-error').hidden = true;
    el('rm-dialog').showModal();
  }

  async function save(event) {
    event.preventDefault();
    const form = el('rm-form');
    const body = {name:form.name.value, starts_on:form.starts_on.value || null, ends_on:form.ends_on.value || null, status:form.status.value || null, description:form.description.value || null};
    try {
      await request(state.editing ? `/api/epics/${state.editing.id}` : '/api/epics', state.editing ? 'PUT' : 'POST', body);
      el('rm-dialog').close();
      await load();
    } catch (error) {
      el('rm-form-error').textContent = error.message;
      el('rm-form-error').hidden = false;
    }
  }

  async function act(action, id) {
    const epic = state.epics.find(item => item.id === id);
    if (action === 'toggle') { state.open.has(id) ? state.open.delete(id) : state.open.add(id); render(); return; }
    if (action === 'edit') { openForm(epic); return; }
    if (action === 'delete' && !confirm(`Excluir o épico "${epic.name}"? As tasks continuam existindo, só deixam de estar ligadas a ele.`)) return;
    try {
      if (action === 'delete') await request(`/api/epics/${id}`, 'DELETE');
      else await request(`/api/epics/${id}/${action}`, 'POST');
      await load();
    } catch (error) {
      showError(error.message);
    }
  }

  document.addEventListener('click', event => {
    const target = event.target.closest('[data-action]');
    if (target) act(target.dataset.action, Number(target.dataset.id));
  });
  el('rm-archived').addEventListener('change', load);
  if (state.canEdit) {
    el('rm-new').addEventListener('click', () => openForm());
    el('rm-cancel').addEventListener('click', () => el('rm-dialog').close());
    el('rm-form').addEventListener('submit', save);
  }
  load();

  return {load};
})();
