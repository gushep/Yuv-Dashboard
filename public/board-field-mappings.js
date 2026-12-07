/**
 * Configurações › Mapeamento entre quadros: correspondências salvas entre as opções de dois quadros (ex.: status
 * "Em andamento" de Tarefas vira "Em análise" no Backlog), aplicadas automaticamente ao mover tasks (MoveBoard).
 */
(() => {
  'use strict';
  const el = id => document.getElementById(id);
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const BOARDS = {funil:'Funil de Demandas', backlog:'Backlog', tarefas:'Tarefas'};
  const FIELDS = {status:'Status', type:'Tipo', priority:'Prioridade', planned:'Planejamento'};
  const state = {mappings:[], options:[], editing:null, loading:false};

  async function request(url, method = 'GET', data) {
    const response = await fetch(url, {method, credentials:'same-origin', headers:{Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''}, ...(data === undefined ? {} : {body:JSON.stringify(data)})});
    if (response.status === 401) { location.assign('/login'); throw new Error('Entre novamente para continuar.'); }
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Não foi possível salvar o mapeamento.');
    return result;
  }

  function message(text, error = false) {
    el('board-mapping-status').textContent = text;
    el('board-mapping-status').className = `settings-message ${error ? 'error' : 'success'}`;
  }

  /** Opções ativas do campo no quadro: as do quadro ou, sem elas, as gerais (mesma regra do servidor). */
  function labels(field, board) {
    const active = state.options.filter(option => option.field === field && !option.archivedAt);
    const own = active.filter(option => option.board === board);
    return (own.length ? own : active.filter(option => !option.board)).map(option => option.label);
  }

  function fillChoices() {
    const field = el('board-mapping-field').value;
    el('board-mapping-from-options').innerHTML = labels(field, el('board-mapping-from').value).map(label => `<option value="${escape(label)}"></option>`).join('');
    const current = el('board-mapping-to-value').value;
    const targets = labels(field, el('board-mapping-to').value);
    el('board-mapping-to-value').innerHTML = `<option value="">Deixar vazio</option>${targets.map(label => `<option value="${escape(label)}" ${label === current ? 'selected' : ''}>${escape(label)}</option>`).join('')}`;
  }

  function render() {
    el('board-mapping-rows').innerHTML = state.mappings.length
      ? state.mappings.map(mapping => `<tr><td>${escape(BOARDS[mapping.fromBoard])} → ${escape(BOARDS[mapping.toBoard])}</td><td>${escape(FIELDS[mapping.field])}</td><td>${escape(mapping.fromValue)}</td><td>${mapping.toValue === null ? '<em>vazio</em>' : escape(mapping.toValue)}</td><td><button type="button" data-mapping-edit="${mapping.id}">Editar</button> <button type="button" data-mapping-delete="${mapping.id}">Excluir</button></td></tr>`).join('')
      : '<tr><td colspan="5">Nenhum mapeamento salvo. Sem mapeamento, o mesmo rótulo (ou um equivalente, sem acento e maiúsculas) é usado.</td></tr>';
  }

  function reset() {
    state.editing = null;
    el('board-mapping-form').reset();
    el('board-mapping-to').value = 'backlog';
    el('board-mapping-save').textContent = 'Salvar mapeamento';
    el('board-mapping-cancel').hidden = true;
    fillChoices();
  }

  async function load() {
    if (state.loading || !el('board-mapping-form')) return;
    state.loading = true;
    try {
      const [mappings, options] = await Promise.all([request('/api/settings/board-field-mappings'), request('/api/settings/task-field-options')]);
      state.mappings = mappings.mappings || [];
      state.options = options.options || [];
      render();
      fillChoices();
    } catch (error) { message(error.message, true); }
    finally { state.loading = false; }
  }

  const previousEnter = window.enterMondaySettings;
  window.enterMondaySettings = function () {
    previousEnter?.();
    load();
  };

  document.addEventListener('DOMContentLoaded', () => {
    if (!el('board-mapping-form')) return;
    ['board-mapping-from', 'board-mapping-to', 'board-mapping-field'].forEach(id => el(id).addEventListener('change', fillChoices));
    el('board-mapping-cancel').addEventListener('click', reset);
    el('board-mapping-form').addEventListener('submit', async event => {
      event.preventDefault();
      el('board-mapping-save').disabled = true;
      const payload = {from_board:el('board-mapping-from').value, to_board:el('board-mapping-to').value, field:el('board-mapping-field').value, from_value:el('board-mapping-from-value').value.trim(), to_value:el('board-mapping-to-value').value || null};
      try {
        await request(`/api/settings/board-field-mappings${state.editing ? `/${state.editing}` : ''}`, state.editing ? 'PATCH' : 'POST', payload);
        reset();
        await load();
        message('Mapeamento salvo; vale para os próximos movimentos entre esses quadros.');
      } catch (error) { message(error.message, true); }
      finally { el('board-mapping-save').disabled = false; }
    });
    el('board-mapping-rows').addEventListener('click', async event => {
      const button = event.target.closest('button');
      const mapping = state.mappings.find(item => item.id === Number(button?.dataset.mappingEdit || button?.dataset.mappingDelete));
      if (!mapping) return;
      if (button.dataset.mappingEdit) {
        state.editing = mapping.id;
        el('board-mapping-from').value = mapping.fromBoard; el('board-mapping-to').value = mapping.toBoard; el('board-mapping-field').value = mapping.field;
        el('board-mapping-from-value').value = mapping.fromValue;
        fillChoices();
        el('board-mapping-to-value').value = mapping.toValue ?? '';
        el('board-mapping-save').textContent = 'Salvar alteração'; el('board-mapping-cancel').hidden = false; el('board-mapping-from-value').focus();
        return;
      }
      if (!confirm(`Excluir o mapeamento de “${mapping.fromValue}”?`)) return;
      button.disabled = true;
      try { await request(`/api/settings/board-field-mappings/${mapping.id}`, 'DELETE'); await load(); message('Mapeamento excluído.'); }
      catch (error) { message(error.message, true); button.disabled = false; }
    });
  });
})();
