/**
 * Lista da tela Sprints (/sprints): cada sprint com datas, situação, tasks e % concluído, e o 👁 que abre os
 * indicadores daquela sprint (/sprints/{n}, a visão que já existia).
 * - Modo 'metrics': lê /api/sprints (SprintController) e, com "Atualizar cards", cria, edita datas, conclui
 *   (levando ou não as pendentes para a próxima) e reabre.
 * - Modo 'monday': só leitura, montada com as sprints sincronizadas do dashboard (SPRINTS, MONDAY_SPRINT_DATES, DATA).
 */
window.SprintList = (() => {
  const state = { sprints: [], loading: false, error: '', editing: null, creating: false, completing: null, suggestedNumber: null };
  const root = () => document.getElementById('sprint-list');
  const page = () => document.getElementById('page-sprint');
  const isMetrics = () => page()?.dataset.tasksSource === 'metrics';
  const canManage = () => isMetrics() && typeof CAN_UPDATE_ITEMS !== 'undefined' && CAN_UPDATE_ITEMS;
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
  const today = () => (window.SprintRules?.today?.() ?? new Date().toISOString().slice(0, 10));
  const formatDate = iso => iso ? iso.split('-').reverse().join('/') : '—';

  async function request(url, method = 'GET', body) {
    const response = await fetch(url, {
      method,
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
      throw new Error(first || data.message || 'Não foi possível concluir a ação.');
    }
    return data;
  }

  /** Situação exibida: encerrada, atual, futura ou aberta (já começou, não é a atual e não foi concluída). */
  function situation(sprint) {
    if (sprint.completed) return ['Encerrada', 'sl-done'];
    if (sprint.isCurrent) return ['Atual', 'sl-current'];
    if (sprint.startsOn && sprint.startsOn > today()) return ['Futura', 'sl-future'];
    return ['Aberta', 'sl-open'];
  }

  function fromMonday() {
    const dates = window.MONDAY_SPRINT_DATES || {};
    const current = typeof defaultSprint === 'function' ? defaultSprint() : null;
    const list = [...new Set([...(typeof SPRINTS !== 'undefined' ? SPRINTS : []), ...Object.keys(dates).map(Number)])]
      .filter(number => Number.isInteger(number) && number > 0).sort((a, b) => b - a);
    return list.map(number => {
      const rows = typeof filtSp === 'function' ? filtSp(number) : [];
      const end = dates[number]?.end || null;
      return {
        id: number, number, name: `Sprint ${number}`, startsOn: dates[number]?.start || null, endsOn: end,
        isCurrent: number === current, completed: number !== current && Boolean(end && end < today()),
        tasks: rows.length, done: rows.filter(row => !SprintRules.isOpen(row.Status)).length,
      };
    });
  }

  async function load() {
    if (!isMetrics()) {
      state.sprints = fromMonday();
      render();
      return;
    }
    state.loading = true;
    render();
    try {
      const data = await request('/api/sprints');
      state.sprints = data.sprints.map(sprint => ({ ...sprint, completed: Boolean(sprint.completedAt), done: sprint.tasks - sprint.openTasks }));
      state.suggestedNumber = data.suggestedNumber;
      state.error = '';
    } catch (error) {
      state.error = error.message;
    }
    state.loading = false;
    render();
  }

  function formRow(sprint) {
    const number = sprint?.number ?? state.suggestedNumber ?? '';
    return `<form class="sl-form" data-form="${sprint ? sprint.id : 'new'}">
      <label>Número <input type="number" name="number" min="1" value="${escape(number)}"></label>
      <label>Nome <input type="text" name="name" maxlength="255" value="${escape(sprint?.name ?? '')}" placeholder="Sprint ${escape(number)}"></label>
      <label>Início <input type="date" name="starts_on" required value="${escape(sprint?.startsOn ?? '')}"></label>
      <label>Fim <input type="date" name="ends_on" required value="${escape(sprint?.endsOn ?? '')}"></label>
      <button type="submit" class="sl-btn sl-primary">Salvar</button>
      <button type="button" class="sl-btn" data-action="cancel">Cancelar</button>
    </form>`;
  }

  function completeRow(sprint) {
    return `<div class="sl-form" data-complete="${sprint.id}">
      <span>Concluir a ${escape(sprint.name)}?</span>
      <label class="sl-check"><input type="checkbox" name="carry" ${sprint.tasks - sprint.done > 0 ? 'checked' : ''}> Levar as ${sprint.tasks - sprint.done} pendentes para a próxima sprint</label>
      <button type="button" class="sl-btn sl-primary" data-action="confirm-complete" data-id="${sprint.id}">Concluir</button>
      <button type="button" class="sl-btn" data-action="cancel">Cancelar</button>
    </div>`;
  }

  function row(sprint) {
    const [label, css] = situation(sprint);
    const percent = sprint.tasks ? Math.round((sprint.done / sprint.tasks) * 100) : 0;
    const actions = canManage() ? `
      <button type="button" class="sl-btn" data-action="edit" data-id="${sprint.id}">Editar</button>
      ${sprint.completed
        ? `<button type="button" class="sl-btn" data-action="reopen" data-id="${sprint.id}">Reabrir</button>`
        : `<button type="button" class="sl-btn" data-action="complete" data-id="${sprint.id}">Concluir</button>`}` : '';
    const main = `<tr class="${sprint.isCurrent ? 'sl-row-current' : ''}">
      <td><strong>${escape(sprint.name)}</strong>${sprint.name !== `Sprint ${sprint.number}` ? ` <span class="sl-muted">#${sprint.number}</span>` : ''}</td>
      <td>${formatDate(sprint.startsOn)} – ${formatDate(sprint.endsOn)}</td>
      <td><span class="sl-badge ${css}">${label}</span></td>
      <td>${sprint.tasks}</td>
      <td><div class="sl-progress" title="${sprint.done} de ${sprint.tasks} concluídas"><span style="width:${percent}%"></span></div> ${percent}%</td>
      <td class="sl-actions">
        <button type="button" class="sl-btn sl-eye" data-action="open" data-number="${sprint.number}" title="Ver indicadores da ${escape(sprint.name)}" aria-label="Ver indicadores da ${escape(sprint.name)}">👁</button>${actions}
      </td>
    </tr>`;
    if (state.editing === sprint.id) {
      return main + `<tr class="sl-sub"><td colspan="6">${formRow(sprint)}</td></tr>`;
    }
    if (state.completing === sprint.id) {
      return main + `<tr class="sl-sub"><td colspan="6">${completeRow(sprint)}</td></tr>`;
    }
    return main;
  }

  function render() {
    const node = root();
    if (!node) {
      return;
    }
    const head = `<div class="sl-head">
      <p class="sl-muted">${isMetrics() ? 'Sprints do Metrics.' : 'Sprints sincronizadas do Monday (somente leitura; a gestão fica no modo Metrics).'} Clique no 👁 para ver os indicadores.</p>
      ${canManage() ? '<button type="button" class="sl-btn sl-primary" data-action="new">+ Nova sprint</button>' : ''}
    </div>`;
    const message = state.error ? `<p class="sl-error" role="alert">${escape(state.error)}</p>` : '';
    const form = state.creating ? formRow(null) : '';
    const body = state.loading && !state.sprints.length
      ? '<tr><td colspan="6" class="sl-muted">Carregando sprints...</td></tr>'
      : state.sprints.map(row).join('') || '<tr><td colspan="6" class="sl-muted">Nenhuma sprint cadastrada.</td></tr>';
    node.innerHTML = `${head}${message}${form}<div class="tcard"><table class="sl-table">
      <thead><tr><th>Sprint</th><th>Período</th><th>Situação</th><th>Tasks</th><th>% concluído</th><th scope="col">Ações</th></tr></thead>
      <tbody>${body}</tbody></table></div>`;
  }

  async function act(run) {
    try {
      await run();
      state.error = '';
      state.editing = state.completing = null;
      state.creating = false;
      await load();
    } catch (error) {
      state.error = error.message;
      render();
    }
  }

  document.addEventListener('click', event => {
    const button = event.target.closest('#sprint-list [data-action]');
    if (!button) {
      return;
    }
    const id = Number(button.dataset.id);
    const action = button.dataset.action;
    if (!['open', 'cancel'].includes(action) && !canManage()) {
      return;
    }
    if (action === 'open') {
      navigate('sprint', Number(button.dataset.number));
    } else if (action === 'new') {
      state.creating = true; state.editing = state.completing = null; render();
    } else if (action === 'edit') {
      state.editing = id; state.creating = false; state.completing = null; render();
    } else if (action === 'complete') {
      state.completing = id; state.creating = false; state.editing = null; render();
    } else if (action === 'cancel') {
      state.creating = false; state.editing = state.completing = null; render();
    } else if (action === 'confirm-complete') {
      const carry = Boolean(root().querySelector(`[data-complete="${id}"] input[name=carry]`)?.checked);
      act(() => request(`/api/sprints/${id}/complete`, 'POST', { carry_over: carry }));
    } else if (action === 'reopen') {
      act(() => request(`/api/sprints/${id}/reopen`, 'POST'));
    }
  });

  document.addEventListener('submit', event => {
    const form = event.target.closest('#sprint-list form[data-form]');
    if (!form) {
      return;
    }
    event.preventDefault();
    if (!canManage()) {
      return;
    }
    const values = Object.fromEntries(new FormData(form));
    const payload = { number: values.number ? Number(values.number) : null, name: values.name || null, starts_on: values.starts_on, ends_on: values.ends_on };
    const target = form.dataset.form;
    act(() => target === 'new' ? request('/api/sprints', 'POST', payload) : request(`/api/sprints/${target}`, 'PUT', payload));
  });

  /** Chamado por navigate(): true mostra a lista, false mostra os indicadores da sprint escolhida. */
  function toggle(showList) {
    if (!root() || !page()) {
      return;
    }
    root().hidden = !showList;
    page().querySelector('[data-sprint-detail]').hidden = showList;
    if (showList) {
      load();
    }
  }

  /** As datas chegam depois das linhas do snapshot; redesenha a lista legada com o período atualizado. */
  function onDataUpdated() {
    if (root() && !root().hidden && !isMetrics()) {
      load();
    }
  }

  return { toggle, load, onDataUpdated };
})();
