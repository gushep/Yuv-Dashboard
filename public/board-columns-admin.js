/**
 * Configurações › Colunas dos quadros: uma aba por quadro (Funil, Backlog, Tarefas) com as colunas fixas e as
 * personalizadas. Cria, renomeia, troca o tipo (quando os valores se convertem), edita opções e cores, reordena,
 * oculta e arquiva. API: /api/board-columns. As fixas só mudam nome, ordem e ocultar.
 */
(() => {
  'use strict';
  const el = id => document.getElementById(id);
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const state = {board:'tarefas', columns:[], types:[], boards:[], canEdit:false, editing:null, loading:false, showArchived:false};

  async function request(url, method = 'GET', data) {
    const response = await fetch(url, {method, credentials:'same-origin', headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''}, ...(data === undefined ? {} : {body:JSON.stringify(data)})});
    if (response.status === 401) { location.assign('/login'); throw new Error('Entre novamente para continuar.'); }
    const result = await response.json().catch(() => ({}));
    if (response.status === 403) throw new Error('Você não tem permissão para alterar as colunas deste quadro.');
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Não foi possível salvar a coluna.');
    return result;
  }

  function message(text, error = false) {
    const box = el('board-columns-status');
    box.textContent = text;
    box.className = `settings-message ${error ? 'error' : 'success'}`;
  }

  const typeInfo = value => state.types.find(type => type.value === value) || {value, label:value, hasOptions:false};

  function optionsHtml(options) {
    return (options || []).map(option => `<span class="bc-option"><span class="bc-dot" style="background:${escape(option.color || '#c4c4c4')}"></span>${escape(option.label)}</span>`).join(' ');
  }

  function render() {
    el('board-columns-tabs').innerHTML = state.boards.map(board => `<button type="button" role="tab" class="bc-tab ${board.value === state.board ? 'active' : ''}" aria-selected="${board.value === state.board}" data-bc-board="${escape(board.value)}">${escape(board.label)}</button>`).join('');
    const visible = state.columns.filter(column => state.showArchived || !column.archivedAt);
    const can = state.canEdit;
    el('board-columns-rows').innerHTML = visible.length ? visible.map((column, index) => `<tr class="${column.archivedAt ? 'bc-archived' : ''}">
        <td>${can ? `<button type="button" class="bc-move" data-bc-up="${column.id}" ${index === 0 ? 'disabled' : ''} aria-label="Subir ${escape(column.label)}">▲</button><button type="button" class="bc-move" data-bc-down="${column.id}" ${index === visible.length - 1 ? 'disabled' : ''} aria-label="Descer ${escape(column.label)}">▼</button>` : ''}</td>
        <td><b>${escape(column.label)}</b><br><small><code>${escape(column.key)}</code></small></td>
        <td>${escape(column.typeLabel)}${column.system ? ' <span class="bc-badge">fixa</span>' : ''}${column.mondayColumnId ? ' <span class="bc-badge">Monday</span>' : ''}</td>
        <td>${optionsHtml(column.options)}</td>
        <td>${column.archivedAt ? 'Arquivada' : column.hidden ? 'Oculta' : 'Visível'}${column.valuesCount ? `<br><small>${column.valuesCount} task(s) preenchida(s)</small>` : ''}</td>
        <td>${can ? `<button type="button" data-bc-edit="${column.id}">Editar</button> <button type="button" data-bc-hide="${column.id}">${column.hidden ? 'Mostrar' : 'Ocultar'}</button>${column.system ? '' : ` <button type="button" data-bc-archive="${column.id}">${column.archivedAt ? 'Restaurar' : 'Arquivar'}</button>`}` : ''}</td>
      </tr>`).join('') : '<tr><td colspan="6">Nenhuma coluna neste quadro.</td></tr>';
    el('board-columns-form').hidden = !can;
    el('board-columns-readonly').hidden = can;
    renderForm();
  }

  function renderForm() {
    const column = state.columns.find(item => item.id === state.editing);
    const type = el('board-column-type');
    type.innerHTML = state.types.map(item => `<option value="${escape(item.value)}">${escape(item.label)}</option>`).join('');
    type.disabled = Boolean(column?.system);
    if (column && column.system) type.innerHTML = `<option value="${escape(column.type)}">${escape(column.typeLabel)}</option>`;
    if (column) type.value = column.type;
    toggleOptions();
  }

  function toggleOptions() {
    const column = state.columns.find(item => item.id === state.editing);
    el('board-column-options-wrap').hidden = Boolean(column?.system) || !typeInfo(el('board-column-type').value).hasOptions;
  }

  /** Opções digitadas uma por linha, no formato "Rótulo" ou "Rótulo #RRGGBB". */
  function parseOptions(text) {
    return text.split('\n').map(line => line.trim()).filter(Boolean).map(line => {
      const match = line.match(/^(.*?)\s+(#[0-9a-f]{6})$/i);
      return match ? {label:match[1].trim(), color:match[2]} : {label:line, color:null};
    });
  }

  const formatOptions = options => (options || []).map(option => option.color ? `${option.label} ${option.color}` : option.label).join('\n');

  function resetForm() {
    state.editing = null;
    el('board-columns-form').reset();
    el('board-column-save').textContent = 'Adicionar coluna';
    el('board-column-cancel').hidden = true;
    renderForm();
  }

  async function load() {
    if (state.loading || !el('board-columns-card')) return;
    state.loading = true;
    try {
      const result = await request(`/api/board-columns?board=${encodeURIComponent(state.board)}`);
      Object.assign(state, {columns:result.columns || [], types:result.types || [], boards:result.boards || [], canEdit:Boolean(result.canEdit)});
      render();
    } catch (error) { message(error.message, true); }
    finally { state.loading = false; }
  }

  async function act(work, done) {
    try { await work(); await load(); message(done); }
    catch (error) { message(error.message, true); }
  }

  function move(id, step) {
    const ids = state.columns.map(column => column.id);
    const index = ids.indexOf(id);
    const target = index + step;
    if (index < 0 || target < 0 || target >= ids.length) return;
    [ids[index], ids[target]] = [ids[target], ids[index]];
    act(() => request('/api/board-columns/reorder', 'POST', {board:state.board, ids}), 'Ordem salva.');
  }

  const previousEnter = window.enterMondaySettings;
  window.enterMondaySettings = function () {
    previousEnter?.();
    load();
  };

  document.addEventListener('DOMContentLoaded', () => {
    if (!el('board-columns-card')) return;
    el('board-columns-tabs').addEventListener('click', event => {
      const tab = event.target.closest('[data-bc-board]');
      if (!tab || tab.dataset.bcBoard === state.board) return;
      state.board = tab.dataset.bcBoard;
      resetForm();
      load();
    });
    el('board-columns-archived').addEventListener('change', event => { state.showArchived = event.target.checked; render(); });
    el('board-column-type').addEventListener('change', toggleOptions);
    el('board-column-cancel').addEventListener('click', resetForm);
    el('board-columns-form').addEventListener('submit', event => {
      event.preventDefault();
      const column = state.columns.find(item => item.id === state.editing);
      const payload = {label:el('board-column-label').value.trim()};
      if (!column?.system) {
        payload.type = el('board-column-type').value;
        if (typeInfo(payload.type).hasOptions) payload.options = parseOptions(el('board-column-options').value);
      }
      el('board-column-save').disabled = true;
      act(() => column ? request(`/api/board-columns/${column.id}`, 'PATCH', payload) : request('/api/board-columns', 'POST', {...payload, board:state.board}),
        column ? 'Coluna salva.' : 'Coluna criada.').then(() => { el('board-column-save').disabled = false; if (!el('board-columns-status').classList.contains('error')) resetForm(); });
    });
    el('board-columns-rows').addEventListener('click', event => {
      const button = event.target.closest('button');
      if (!button) return;
      const id = Number(button.dataset.bcEdit || button.dataset.bcHide || button.dataset.bcArchive || button.dataset.bcUp || button.dataset.bcDown);
      const column = state.columns.find(item => item.id === id);
      if (!column) return;
      if (button.dataset.bcUp) { move(id, -1); return; }
      if (button.dataset.bcDown) { move(id, 1); return; }
      if (button.dataset.bcHide) { act(() => request(`/api/board-columns/${id}`, 'PATCH', {hidden:!column.hidden}), column.hidden ? 'Coluna visível.' : 'Coluna oculta.'); return; }
      if (button.dataset.bcArchive) {
        if (!column.archivedAt && !confirm(`Arquivar a coluna "${column.label}"? Os valores ficam guardados e voltam ao restaurar.`)) return;
        act(() => request(`/api/board-columns/${id}/archive`, 'POST', {archived:!column.archivedAt}), column.archivedAt ? 'Coluna restaurada.' : 'Coluna arquivada; os valores foram preservados.');
        return;
      }
      state.editing = id;
      el('board-column-label').value = column.label;
      renderForm();
      el('board-column-options').value = formatOptions(column.options);
      el('board-column-save').textContent = 'Salvar coluna';
      el('board-column-cancel').hidden = false;
      el('board-column-label').focus();
    });
    if (typeof currentPage !== 'undefined' && currentPage === 'settings') load();
  });
})();
