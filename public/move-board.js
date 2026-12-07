/**
 * Mover tasks para outro quadro comparando as colunas, como o "mover para o quadro" do Monday. Uso:
 *   MoveBoard.open(ids, fromBoard, {to}) → Promise com o resumo do movimento ({moved, skipped, summary}) ou null se cancelar.
 * O diálogo pede o quadro de destino, busca a prévia (/api/tasks/move-preview), mostra cada valor atual dos campos de
 * opção ao lado do valor no destino (igual, equivalente, mapeamento salvo ou "não existe no destino" com sugestão) e move
 * em massa (/api/tasks/move-bulk). Cada task movida dispara `metrics:task-changed`; o lote inteiro, `metrics:tasks-moved`.
 */
(() => {
  'use strict';
  const BOARDS = {funil:'Funil de Demandas', backlog:'Backlog', tarefas:'Tarefas'};
  const MATCH = {
    equal:['Igual', 'ok'], equivalent:['Equivalente', 'ok'], saved:['Mapeamento salvo', 'saved'],
    missing:['Não existe no destino', 'warn'], free:['Texto livre no destino', 'ok'],
  };
  const KEEP = '__keep__';
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  let state = null;

  async function request(url, method = 'GET', body) {
    const headers = {Accept:'application/json', 'X-CSRF-TOKEN':csrf()};
    const options = {method, headers, credentials:'same-origin'};
    if (body !== undefined) { headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(body); }
    const response = await fetch(url, options);
    if (response.redirected && new URL(response.url).pathname === '/login') { location.assign('/login'); throw new Error('Sessão encerrada. Faça login novamente.'); }
    const result = await response.json().catch(() => null);
    if (!response.ok) {
      const validation = Object.values(result?.errors || {}).flat()[0];
      if (validation) throw new Error(validation);
      if (response.status === 403) throw new Error('Você não tem permissão para esta ação.');
      throw new Error(result?.message || 'Falha na comunicação com o servidor.');
    }
    return result;
  }

  function dialog() {
    let node = document.getElementById('move-board-dialog');
    if (!node) {
      node = document.createElement('dialog');
      node.id = 'move-board-dialog';
      node.className = 'kpi-modal mb-dialog';
      node.setAttribute('aria-label', 'Mover para outro quadro');
      node.addEventListener('click', onClick);
      node.addEventListener('change', onChange);
      node.addEventListener('cancel', event => { event.preventDefault(); close(); });
      document.body.appendChild(node);
    }
    return node;
  }

  /**
   * @param {number[]} ids tasks selecionadas
   * @param {string} fromBoard quadro de origem (sai da lista de destinos)
   * @param {{to?: string}} options destino já escolhido (ex.: item do menu "Mover para")
   */
  function open(ids, fromBoard, options = {}) {
    const list = [...new Set((ids || []).map(Number).filter(Boolean))];
    if (!list.length) return Promise.resolve(null);
    if (state) close();
    return new Promise(resolve => {
      const targets = Object.keys(BOARDS).filter(board => board !== fromBoard);
      state = {ids:list, fromBoard, targets, to:options.to && targets.includes(options.to) ? options.to : '', preview:null, choices:{}, loading:false, busy:false, error:'', result:null, resolve};
      const node = dialog();
      render();
      if (!node.open) node.showModal();
      if (state.to) loadPreview();
    });
  }

  function close() {
    if (!state) return;
    const {resolve, result} = state;
    state = null;
    const node = document.getElementById('move-board-dialog');
    if (node?.open) node.close();
    resolve(result);
  }

  async function loadPreview() {
    const current = state;
    current.loading = true; current.error = ''; current.preview = null; current.choices = {};
    render();
    try {
      const query = new URLSearchParams();
      current.ids.forEach(id => query.append('ids[]', id));
      query.set('to', current.to);
      const preview = await request(`/api/tasks/move-preview?${query}`);
      if (state !== current) return;
      current.preview = preview;
      preview.fields.forEach(field => {
        if (field.free) return;
        current.choices[field.field] = {};
        field.values.forEach(row => { current.choices[field.field][row.value] = row.match === 'missing' ? (row.suggestion ?? '') : (row.target ?? ''); });
      });
    } catch (error) {
      if (state === current) current.error = error.message;
    }
    if (state !== current) return;
    current.loading = false;
    render();
  }

  const movable = () => (state.preview?.tasks || []).filter(task => task.allowed);

  function render() {
    const node = dialog();
    const count = state.ids.length;
    const title = state.result ? 'Resultado do movimento' : `Mover ${count === 1 ? 'a task' : `${count} tasks`} para outro quadro`;
    node.innerHTML = `<div class="kpi-modal-head">
        <div><div class="kpi-modal-title">${escape(title)}</div>
        <div class="kpi-modal-sub">Compare as colunas: cada valor atual vai para a opção escolhida no quadro de destino. O histórico de cada task registra a mudança.</div></div>
        <button type="button" class="kpi-modal-close" aria-label="Fechar" data-mb-close>✕</button>
      </div>
      <div class="kpi-modal-body mb-body">${state.result ? resultHtml() : formHtml()}</div>
      <div class="mb-foot">${footHtml()}</div>`;
  }

  function formHtml() {
    const targets = state.targets.map(board => `<option value="${board}" ${board === state.to ? 'selected' : ''}>${escape(BOARDS[board])}</option>`).join('');
    let body = '';
    if (state.error) body = `<div class="mb-message error">${escape(state.error)}</div>`;
    else if (state.loading) body = '<div class="mb-message">Comparando as colunas...</div>';
    else if (state.preview) body = previewHtml();
    else body = '<div class="mb-message">Escolha o quadro de destino para ver como as colunas ficam.</div>';
    return `<label class="mb-target">Quadro de destino
        <select data-mb-target ${state.busy ? 'disabled' : ''}><option value="">Escolha...</option>${targets}</select></label>
      ${body}`;
  }

  function previewHtml() {
    const preview = state.preview;
    const blocked = preview.tasks.filter(task => !task.allowed);
    const fields = preview.fields.filter(field => field.values.length);
    const rows = fields.map(field => field.values.map((row, index) => {
      const [label, tone] = MATCH[row.match] || [row.match, ''];
      const from = row.boards.length > 1 || row.boards[0] !== state.fromBoard ? ` <span class="mb-muted">(${row.boards.map(board => escape(BOARDS[board] || board)).join(', ')})</span>` : '';
      return `<tr>
          ${index === 0 ? `<th scope="rowgroup" rowspan="${field.values.length}">${escape(field.label)}</th>` : ''}
          <td><span class="mb-value">${escape(row.value)}</span>${from} <span class="mb-muted">· ${row.count} ${row.count === 1 ? 'task' : 'tasks'}</span></td>
          <td class="mb-arrow" aria-hidden="true">→</td>
          <td>${field.free ? `<span class="mb-value">${escape(row.value)}</span>` : targetSelect(field, row)}</td>
          <td><span class="mb-badge ${tone}">${escape(label)}</span>${row.match === 'missing' && row.suggestion ? '<span class="mb-muted"> sugestão aplicada</span>' : ''}</td>
        </tr>`;
    }).join('')).join('');
    const table = rows
      ? `<div class="mb-table-wrap"><table class="mb-table" aria-label="Mapeamento das colunas"><thead><tr><th>Coluna</th><th>Valor atual</th><th></th><th>No destino (${escape(preview.toLabel)})</th><th>Situação</th></tr></thead><tbody>${rows}</tbody></table></div>`
      : '<div class="mb-message">As tasks não têm status, tipo, prioridade nem planejada preenchidos: nada a mapear.</div>';
    const only = preview.boardOnly.length
      ? `<div class="mb-note"><strong>Campos que só valem em outro quadro</strong><ul>${preview.boardOnly.map(item => `<li>${escape(item.label)} (${item.count} ${item.count === 1 ? 'task' : 'tasks'}): ${escape(item.message)}</li>`).join('')}</ul></div>`
      : '';
    const skipped = blocked.length
      ? `<div class="mb-note warn"><strong>${blocked.length === 1 ? '1 task não vai ser movida' : `${blocked.length} tasks não vão ser movidas`}</strong><ul>${blocked.map(task => `<li>#${escape(task.id)}${task.name ? ` ${escape(task.name)}` : ''}: ${escape(task.message)}</li>`).join('')}</ul></div>`
      : '';
    return `${table}${only}${skipped}<p class="mb-muted mb-hint">Mapeamentos usados sempre entre dois quadros ficam em Configurações › Mapeamento entre quadros.</p>`;
  }

  function targetSelect(field, row) {
    const chosen = state.choices[field.field]?.[row.value] ?? '';
    const inOptions = field.options.some(option => option.label === row.value);
    const options = field.options.map(option => `<option value="${escape(option.label)}" ${option.label === chosen ? 'selected' : ''}>${escape(option.label)}</option>`).join('');
    const keep = inOptions ? '' : `<option value="${KEEP}" ${chosen === row.value ? 'selected' : ''}>Manter “${escape(row.value)}” (fora das opções)</option>`;
    return `<select data-mb-field="${escape(field.field)}" data-mb-value="${escape(row.value)}" aria-label="${escape(field.label)} ${escape(row.value)} no destino" ${state.busy ? 'disabled' : ''}>
        ${options}<option value="" ${chosen === '' ? 'selected' : ''}>Deixar vazio</option>${keep}</select>`;
  }

  function resultHtml() {
    const {summary, skipped} = state.result;
    return `<div class="mb-message success">${summary.moved === 1 ? '1 task movida' : `${summary.moved} tasks movidas`} para ${escape(BOARDS[state.to] || state.to)}${summary.skipped ? `; ${summary.skipped} ${summary.skipped === 1 ? 'pulada' : 'puladas'}` : ''}.</div>
      ${skipped.length ? `<div class="mb-note warn"><strong>Puladas</strong><ul>${skipped.map(task => `<li>#${escape(task.id)}${task.name ? ` ${escape(task.name)}` : ''}: ${escape(task.message)}</li>`).join('')}</ul></div>` : ''}`;
  }

  function footHtml() {
    if (state.result) return '<button type="button" class="mb-primary" data-mb-close>Fechar</button>';
    const total = state.preview ? movable().length : 0;
    const label = state.busy ? 'Movendo...' : `Mover ${total === 1 ? '1 task' : `${total} tasks`}`;
    return `<button type="button" class="mb-secondary" data-mb-close ${state.busy ? 'disabled' : ''}>Cancelar</button>
      <button type="button" class="mb-primary" data-mb-submit ${!total || state.busy || state.loading ? 'disabled' : ''}>${label}</button>`;
  }

  async function submit() {
    const current = state;
    if (!current?.preview || current.busy) return;
    const mapping = {};
    Object.entries(current.choices).forEach(([field, pairs]) => {
      mapping[field] = {};
      Object.entries(pairs).forEach(([from, to]) => { mapping[field][from] = to; });
    });
    current.busy = true; current.error = '';
    render();
    try {
      const result = await request('/api/tasks/move-bulk', 'POST', {ids:current.ids, to:current.to, mapping, keep_unmapped:false});
      if (state !== current) return;
      current.result = result;
      result.moved.forEach(task => document.dispatchEvent(new CustomEvent('metrics:task-changed', {detail:{task, deleted:false}})));
      document.dispatchEvent(new CustomEvent('metrics:tasks-moved', {detail:{...result, to:current.to, from:current.fromBoard}}));
    } catch (error) {
      if (state === current) current.error = error.message;
    }
    if (state !== current) return;
    current.busy = false;
    render();
  }

  function onClick(event) {
    if (!state) return;
    if (event.target === event.currentTarget || event.target.closest('[data-mb-close]')) { if (!state.busy) close(); return; }
    if (event.target.closest('[data-mb-submit]')) submit();
  }

  function onChange(event) {
    if (!state) return;
    const target = event.target;
    if (target.matches('[data-mb-target]')) {
      state.to = target.value;
      if (state.to) loadPreview(); else { state.preview = null; render(); }
      return;
    }
    if (target.matches('[data-mb-field]')) {
      const {mbField:field, mbValue:value} = target.dataset;
      state.choices[field][value] = target.value === KEEP ? value : target.value;
    }
  }

  window.MoveBoard = {open, close};
})();
