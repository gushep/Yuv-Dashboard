(() => {
  'use strict';
  const el = id => document.getElementById(id);
  const isLocal = () => el('page-settings')?.dataset.tasksSource === 'metrics';
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const state = { options: [], editing: null, loading: false };
  const labels = {status:'Status',type:'Tipo',priority:'Prioridade',planned:'Planejamento'};
  const boards = {'':'Geral',funil:'Funil de Demandas',backlog:'Backlog',tarefas:'Tarefas'};
  async function request(url, method = 'GET', data) {
    const response = await fetch(url, {method, credentials:'same-origin', headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''}, ...(data === undefined ? {} : {body:JSON.stringify(data)})});
    if (response.status === 401) { location.assign('/login'); throw new Error('Entre novamente para continuar.'); }
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Não foi possível carregar as configurações.');
    return result;
  }
  function message(text, error = false) {
    el('task-option-status').textContent = text;
    el('task-option-status').className = `settings-message ${error ? 'error' : 'success'}`;
  }
  function render() {
    el('task-option-rows').innerHTML = state.options.length ? state.options.map(option => `<tr><td>${escape(boards[option.board || ''])}</td><td>${escape(labels[option.field])}</td><td>${escape(option.label)}</td><td>${option.archivedAt ? 'Arquivada' : 'Ativa'}</td><td><button type="button" data-edit="${option.id}">Editar</button> <button type="button" data-archive="${option.id}">${option.archivedAt ? 'Restaurar' : 'Arquivar'}</button></td></tr>`).join('') : '<tr><td colspan="5">Nenhuma opção cadastrada.</td></tr>';
  }
  function reset() {
    state.editing = null; el('task-option-form').reset();
    el('task-option-save').textContent = 'Adicionar opção'; el('task-option-cancel').hidden = true;
  }
  async function load() {
    if (state.loading) return;
    state.loading = true;
    try {
      const [source, options] = await Promise.all([request('/api/settings-source'), request('/api/settings/task-field-options')]);
      el('legacy-monday-settings').hidden = !source.showMondayIntegration;
      if (source.source === 'metrics') {
        el('settings-source-description').textContent = `As tasks, sprints e responsáveis são do Metrics.${source.mirrorEnabled ? ' A integração do Monday abaixo é usada somente pelo espelho de transição.' : ''}`;
        el('settings-people-review').textContent = source.unresolvedPeople.length ? `Confira as pessoas sem conta antes de salvar os times: ${source.unresolvedPeople.map(person => person.name).join(', ')}. Nenhuma conta foi criada automaticamente.` : '';
      }
      state.options = options.options || []; render();
    } catch (error) { message(error.message, true); }
    finally { state.loading = false; }
  }
  const previousEnter = window.enterMondaySettings;
  window.enterMondaySettings = function () {
    if (isLocal()) loadTeamUsers();
    else previousEnter?.();
    load();
  };
  document.addEventListener('DOMContentLoaded', () => {
    if (!el('task-option-form')) return;
    el('task-option-cancel').addEventListener('click', reset);
    el('task-option-form').addEventListener('submit', async event => {
      event.preventDefault(); el('task-option-save').disabled = true;
      const payload = {board:el('task-option-board').value || null, field:el('task-option-field').value, label:el('task-option-label').value.trim(), color:el('task-option-color').value, position:Number(el('task-option-position').value)};
      try { await request(`/api/settings/task-field-options${state.editing ? `/${state.editing}` : ''}`, state.editing ? 'PATCH' : 'POST', payload); reset(); await load(); message('Opção salva.'); }
      catch (error) { message(error.message, true); }
      finally { el('task-option-save').disabled = false; }
    });
    el('task-option-rows').addEventListener('click', async event => {
      const button = event.target.closest('button');
      const option = state.options.find(item => item.id === Number(button?.dataset.edit || button?.dataset.archive));
      if (!option) return;
      if (button.dataset.edit) {
        state.editing = option.id; el('task-option-board').value = option.board || ''; el('task-option-field').value = option.field;
        el('task-option-label').value = option.label; el('task-option-color').value = /^#[a-f0-9]{6}$/i.test(option.color || '') ? option.color : '#579bfc'; el('task-option-position').value = option.position;
        el('task-option-save').textContent = 'Salvar opção'; el('task-option-cancel').hidden = false; el('task-option-label').focus();
      } else {
        button.disabled = true;
        try { await request(`/api/settings/task-field-options/${option.id}/archive`, 'POST', {archived:!option.archivedAt}); await load(); message('Opção atualizada; as tasks e o histórico foram preservados.'); }
        catch (error) { message(error.message, true); button.disabled = false; }
      }
    });
    if (typeof currentPage !== 'undefined' && currentPage === 'settings') window.enterMondaySettings();
  });
})();
