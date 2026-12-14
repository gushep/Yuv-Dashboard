/* Automações dos quadros (tela Quadros): painel com as regras do quadro ("quando X, se Y, faça Z") e um construtor em
 * frases com selects dependentes. Os dados vêm de /api/board-automations (lista, vocabulário do construtor e permissão);
 * ligar/desligar, editar, duplicar e excluir só aparecem para quem pode gerenciar (Configurações ou editar o quadro).
 * Uso: window.BoardAutomations.open('tarefas', quadrosVisiveis). */
window.BoardAutomations = (() => {
  const API = '/api/board-automations';
  const state = {board:null, boards:[], data:null, editing:null, overlay:null, load:0};

  // ── Utilidades ──────────────────────────────────────────────────────────────
  function h(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    Object.entries(attrs).forEach(([key, value]) => {
      if (value === undefined || value === null || value === false) return;
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else node.setAttribute(key, value === true ? '' : value);
    });
    [].concat(children).forEach(child => { if (child !== null && child !== undefined) node.append(child); });
    return node;
  }

  function select(options, value, attrs = {}) {
    const node = h('select', {class:'ba-select', ...attrs});
    options.forEach(option => node.append(h('option', {value:option.value, text:option.label, selected:String(option.value) === String(value ?? '')})));
    return node;
  }

  async function request(url, method = 'GET', body) {
    const response = await fetch(url, {
      method,
      headers:{'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''},
      body:body === undefined ? undefined : JSON.stringify(body),
    });
    const result = await response.json().catch(() => ({}));
    if (response.status === 403) throw new Error('Você não tem permissão para gerenciar as automações deste quadro.');
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Falha na comunicação com o servidor.');
    return result;
  }

  const catalog = () => state.data.catalog;
  const field = name => catalog().fields.find(each => each.value === name);
  const label = (list, value) => (list.find(each => String(each.value) === String(value)) || {}).label || value;
  const userName = id => (catalog().users.find(user => user.id === Number(id)) || {}).name || 'pessoa removida';
  const boardInfo = value => catalog().boards.find(board => board.value === value);
  const brDateTime = iso => iso ? new Date(iso).toLocaleString('pt-BR', {day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit'}) : '';

  function showValue(name, value) {
    if (value === null || value === undefined || value === '') return 'vazio';
    const info = field(name);
    if (info?.type === 'bool') return value === true || value === 'true' ? 'sim' : 'não';
    if (info?.type === 'date') return value === '@today' ? 'hoje' : String(value).split('-').reverse().join('/');
    return String(value);
  }

  // ── Frase de cada regra ─────────────────────────────────────────────────────
  function triggerText(trigger) {
    const base = label(catalog().triggers, trigger.type);
    if (trigger.type === 'status_changed') return `${base} ${(trigger.to || []).join(' ou ')}${trigger.on_create ? ' (também na criação)' : ''}`;
    if (trigger.type === 'field_changed') {
      let text = `${field(trigger.field)?.label || trigger.field} mudar`;
      if (trigger.from !== null && trigger.from !== undefined && trigger.from !== '') text += ` de ${showValue(trigger.field, trigger.from)}`;
      if (trigger.to !== null && trigger.to !== undefined && trigger.to !== '') text += ` para ${showValue(trigger.field, trigger.to)}`;
      return text;
    }
    if (trigger.type === 'assignee_added') return trigger.user_id ? `${userName(trigger.user_id)} for atribuída` : base;
    if (trigger.type === 'date_arrives') return `a ${field(trigger.field)?.label || 'data'} chegar`;
    return base;
  }

  function conditionText(condition) {
    const operator = label(catalog().operators, condition.operator);
    const value = ['empty', 'not_empty'].includes(condition.operator) ? '' : ` ${showValue(condition.field, condition.value)}`;
    return `${field(condition.field)?.label || condition.field} ${operator}${value}`;
  }

  function peopleText(action, extra = []) {
    const names = (action.users || []).map(userName);
    if (action.actor) names.push('quem fez a mudança');
    if (action.assignees) names.push('os responsáveis');
    return [...names, ...extra].join(', ') || 'ninguém';
  }

  function actionText(action) {
    const name = field(action.field)?.label || action.field;
    switch (action.type) {
      case 'set_field': return `definir ${name} para ${showValue(action.field, action.value)}`;
      case 'clear_field': return `limpar ${name}`;
      case 'assign': return `atribuir ${peopleText(action)}`;
      case 'unassign': return action.all ? 'remover todos os responsáveis' : `remover ${peopleText(action)}`;
      case 'move_board': return `mover para ${boardInfo(action.board)?.label || action.board}${action.status ? ` com status ${action.status}` : ''}`;
      case 'derive': return `criar task derivada em ${boardInfo(action.board)?.label || action.board}${action.status ? ` com status ${action.status}` : ''}`;
      case 'notify': return `notificar ${peopleText(action)}`;
      case 'comment': return `comentar "${String(action.text || '').split('\n')[0].slice(0, 60)}"`;
      default: return label(catalog().actions, action.type);
    }
  }

  function sentence(rule) {
    const conditions = rule.conditions.length ? `, se ${rule.conditions.map(conditionText).join(' e ')}` : '';
    return `Quando ${triggerText(rule.trigger)}${conditions}, ${rule.actions.map(actionText).join(' e ')}.`;
  }

  // ── Painel ──────────────────────────────────────────────────────────────────
  async function open(board = 'tarefas', boards = []) {
    const load = ++state.load;
    state.board = board;
    state.boards = boards;
    state.data = null;
    state.editing = null;
    ensureOverlay();
    state.overlay.hidden = false;
    document.body.classList.add('ba-open');
    document.getElementById('ba-title').textContent = 'Automações';
    document.getElementById('ba-sub').textContent = '';
    renderBoardPicker();
    renderMessage('Carregando…');
    try {
      const data = await request(`${API}?board=${encodeURIComponent(board)}`);
      if (load !== state.load) return;
      state.data = data;
      render();
    } catch (error) {
      if (load === state.load) renderMessage(error.message, true);
    }
  }

  function close() {
    if (!state.overlay) return;
    ++state.load;
    state.overlay.hidden = true;
    document.body.classList.remove('ba-open');
  }

  function ensureOverlay() {
    if (state.overlay) return;
    state.overlay = h('div', {class:'ba-overlay', hidden:true, onclick:event => { if (event.target === state.overlay) close(); }}, [
      h('aside', {class:'ba-panel', role:'dialog', 'aria-modal':'true', 'aria-labelledby':'ba-title'}, [
        h('header', {class:'ba-head'}, [
          h('div', {}, [h('h2', {id:'ba-title', text:'Automações'}), h('p', {class:'ba-sub', id:'ba-sub'}), h('div', {id:'ba-board-picker'})]),
          h('button', {type:'button', class:'ba-close', 'aria-label':'Fechar', text:'×', onclick:close}),
        ]),
        h('div', {class:'ba-body', id:'ba-body'}),
      ]),
    ]);
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !state.overlay.hidden) close(); });
    document.body.append(state.overlay);
  }

  function renderMessage(text, isError = false) {
    document.getElementById('ba-body').replaceChildren(h('div', {class:isError ? 'ba-error' : 'ba-empty', role:isError ? 'alert' : null, text}));
  }

  function renderBoardPicker() {
    const picker = document.getElementById('ba-board-picker');
    picker.replaceChildren();
    if (state.boards.length < 2) return;
    const input = select(state.boards, state.board, {'aria-label':'Quadro das automações', disabled:Boolean(state.editing)});
    input.addEventListener('change', () => open(input.value, state.boards));
    picker.append(h('label', {class:'ba-board-picker'}, [h('span', {text:'Quadro das automações'}), input]));
  }

  function render() {
    renderBoardPicker();
    document.getElementById('ba-title').textContent = `Automações · ${state.data.boardLabel}`;
    document.getElementById('ba-sub').textContent = 'Quando algo acontece numa task deste quadro, o Metrics faz o que a regra manda. As regras rodam na ordem da lista.';
    const body = document.getElementById('ba-body');
    if (state.editing) { body.replaceChildren(builder(state.editing)); return; }
    const toolbar = h('div', {class:'ba-toolbar'}, [
      h('span', {class:'ba-count', text:`${state.data.automations.length} regra(s)`}),
      state.data.canManage ? h('button', {type:'button', class:'kb-btn kb-primary', id:'ba-new', text:'+ Nova automação', onclick:() => edit(null)}) : h('span', {class:'ba-muted', text:'Só leitura: gerenciar exige Configurações ou editar o quadro.'}),
    ]);
    const list = state.data.automations.length
      ? h('ul', {class:'ba-list'}, state.data.automations.map(item))
      : h('div', {class:'ba-empty', text:'Nenhuma automação neste quadro.'});
    body.replaceChildren(h('div', {class:'ba-error', id:'ba-list-error', role:'alert', hidden:true}), toolbar, list);
  }

  function item(rule) {
    const manage = state.data.canManage;
    const meta = [`${rule.runsCount} execução(ões)`];
    if (rule.lastRunAt) meta.push(`última em ${brDateTime(rule.lastRunAt)}`);
    return h('li', {class:`ba-item${rule.enabled ? '' : ' ba-off'}`, 'data-id':rule.id}, [
      h('label', {class:'ba-switch', title:rule.enabled ? 'Ligada' : 'Desligada'}, [
        h('input', {type:'checkbox', checked:rule.enabled, disabled:!manage, 'aria-label':`Ligar ou desligar ${rule.name}`, onchange:event => toggle(rule, event.target.checked)}),
        h('span', {class:'ba-slider'}),
      ]),
      h('div', {class:'ba-info'}, [
        h('strong', {class:'ba-name', text:rule.name}),
        h('p', {class:'ba-sentence', text:sentence(rule)}),
        h('span', {class:'ba-meta', text:meta.join(' · ')}),
        rule.lastError ? h('span', {class:'ba-last-error', text:`Último erro (${brDateTime(rule.lastError.ranAt)}): ${rule.lastError.message}`}) : null,
      ]),
      manage ? h('div', {class:'ba-item-actions'}, [
        h('button', {type:'button', class:'kb-btn', text:'Editar', onclick:() => edit(rule)}),
        h('button', {type:'button', class:'kb-btn', text:'Duplicar', onclick:() => duplicate(rule)}),
        h('button', {type:'button', class:'kb-btn kb-danger', text:'Excluir', onclick:() => remove(rule)}),
      ]) : null,
    ]);
  }

  function listError(text) {
    const node = document.getElementById('ba-list-error');
    if (node) { node.textContent = text; node.hidden = !text; }
  }

  async function toggle(rule, enabled) {
    const data = state.data;
    try {
      const result = await request(`${API}/${rule.id}`, 'PATCH', {enabled});
      Object.assign(rule, result.automation);
      if (state.data === data) render();
    } catch (error) { if (state.data === data) { render(); listError(error.message); } }
  }

  async function duplicate(rule) {
    const data = state.data;
    try {
      const result = await request(`${API}/${rule.id}/duplicate`, 'POST');
      data.automations.push({...result.automation, lastError:null});
      if (state.data === data) render();
    } catch (error) { if (state.data === data) listError(error.message); }
  }

  async function remove(rule) {
    if (!confirm(`Excluir a automação "${rule.name}"? O registro das execuções também é apagado.`)) return;
    const data = state.data;
    try {
      await request(`${API}/${rule.id}`, 'DELETE');
      data.automations = data.automations.filter(each => each.id !== rule.id);
      if (state.data === data) render();
    } catch (error) { if (state.data === data) listError(error.message); }
  }

  // ── Construtor em frases ────────────────────────────────────────────────────
  function edit(rule) {
    state.editing = rule
      ? {id:rule.id, name:rule.name, trigger:{...rule.trigger}, conditions:rule.conditions.map(c => ({...c})), actions:rule.actions.map(a => ({...a}))}
      : {id:null, name:'', trigger:{type:'status_changed', to:[], on_create:false}, conditions:[], actions:[{type:'set_field', field:'status', value:null}]};
    render();
  }

  /** Campo de valor no tipo do campo da task: opções do quadro, sim/não, número, data (com "hoje") ou texto. */
  function valueInput(name, value, {allowAny = false, statuses = null} = {}) {
    const info = field(name) || {type:'text', options:[]};
    const any = allowAny ? [{value:'', label:'qualquer valor'}] : [];
    if (info.type === 'option' || statuses) {
      const options = (statuses || info.options).map(option => ({value:option, label:option}));
      if (value && !options.some(option => option.value === value)) options.push({value, label:value});
      return select([...(allowAny ? any : [{value:'', label:'escolha…'}]), ...options], value ?? '', {'data-value':''});
    }
    if (info.type === 'bool') return select([...any, {value:'true', label:'sim'}, {value:'false', label:'não'}], value === null || value === undefined ? (allowAny ? '' : 'true') : String(value), {'data-value':''});
    if (info.type === 'date') {
      const wrap = h('span', {class:'ba-date', 'data-value':'', 'data-kind':'date'});
      const mode = select([...any, {value:'@today', label:'hoje'}, {value:'date', label:'a data'}], value === '@today' || (!value && !allowAny) ? '@today' : (value ? 'date' : ''));
      const date = h('input', {type:'date', class:'ba-input', value:value && value !== '@today' ? value : ''});
      date.hidden = mode.value !== 'date';
      mode.addEventListener('change', () => { date.hidden = mode.value !== 'date'; });
      wrap.append(mode, date);
      return wrap;
    }
    return h('input', {class:'ba-input', type:info.type === 'number' ? 'number' : 'text', min:info.type === 'number' ? '0' : null, step:info.type === 'number' ? '0.5' : null, value:value ?? '', placeholder:allowAny ? 'qualquer valor' : 'valor', 'data-value':''});
  }

  function readValue(container) {
    const node = container.matches('[data-value]') ? container : container.querySelector('[data-value]');
    if (!node) return null;
    if (node.dataset.kind === 'date') {
      const [mode, date] = node.children;
      return mode.value === 'date' ? (date.value || null) : (mode.value || null);
    }
    return node.value === '' ? null : node.value;
  }

  function peopleSelect(action, {withAll = false, withAssignees = false} = {}) {
    const options = [{value:'actor', label:'quem fez a mudança'}];
    if (withAssignees) options.unshift({value:'assignees', label:'os responsáveis'});
    if (withAll) options.push({value:'all', label:'todos os responsáveis'});
    catalog().users.forEach(user => options.push({value:`u${user.id}`, label:user.name}));
    const current = action.all ? 'all' : action.assignees ? 'assignees' : action.actor ? 'actor' : (action.users || []).length ? `u${action.users[0]}` : options[0].value;
    return select(options, current, {'data-people':'', 'aria-label':'Pessoa'});
  }

  function readPeople(node, action) {
    const value = node.value;
    action.users = value.startsWith('u') ? [Number(value.slice(1))] : [];
    action.actor = value === 'actor';
    if ('assignees' in action || value === 'assignees') action.assignees = value === 'assignees';
    if (action.type === 'unassign') action.all = value === 'all';
  }

  function builder(draft) {
    const form = h('form', {class:'ba-builder', novalidate:true});
    const triggerRow = h('div', {class:'ba-row', 'data-part':'trigger'});
    const conditionsBox = h('div', {class:'ba-rows'});
    const actionsBox = h('div', {class:'ba-rows'});
    const error = h('div', {class:'ba-error', role:'alert', hidden:true});
    const name = h('input', {class:'ba-input ba-name-input', maxlength:'120', value:draft.name, placeholder:'Nome da automação (ex.: QA aprovado vai para CR)', 'aria-label':'Nome da automação'});

    function drawTrigger() {
      const trigger = draft.trigger;
      const type = select(catalog().triggers, trigger.type, {'aria-label':'Gatilho'});
      type.addEventListener('change', () => { syncTrigger(); draft.trigger = {type:type.value}; if (type.value === 'status_changed') draft.trigger.to = []; if (['field_changed', 'date_arrives'].includes(type.value)) draft.trigger.field = type.value === 'date_arrives' ? 'starts_on' : 'status'; drawTrigger(); });
      const parts = [h('span', {class:'ba-word', text:'Quando'}), type];
      if (trigger.type === 'status_changed') {
        const statuses = field('status').options;
        const chosen = new Set(trigger.to || []);
        [...chosen].forEach(status => { if (!statuses.includes(status)) statuses.push(status); });
        parts.push(h('span', {class:'ba-chips', 'data-statuses':''}, statuses.map(status => h('label', {class:'ba-chip'}, [h('input', {type:'checkbox', value:status, checked:chosen.has(status)}), status]))));
        parts.push(h('label', {class:'ba-check'}, [h('input', {type:'checkbox', 'data-on-create':'', checked:Boolean(trigger.on_create)}), 'também ao criar a task com esse status']));
      }
      if (trigger.type === 'field_changed') {
        const fieldSelect = select(catalog().fields, trigger.field, {'data-field':'', 'aria-label':'Campo do gatilho'});
        fieldSelect.addEventListener('change', () => { draft.trigger = {type:'field_changed', field:fieldSelect.value, on_create:Boolean(triggerRow.querySelector('[data-on-create]')?.checked)}; drawTrigger(); });
        parts.push(fieldSelect, h('span', {class:'ba-word', text:'de'}), h('span', {'data-from':''}, valueInput(trigger.field, trigger.from, {allowAny:true})),
          h('span', {class:'ba-word', text:'para'}), h('span', {'data-to':''}, valueInput(trigger.field, trigger.to, {allowAny:true})),
          h('label', {class:'ba-check'}, [h('input', {type:'checkbox', 'data-on-create':'', checked:Boolean(trigger.on_create)}), 'também na criação']));
      }
      if (trigger.type === 'assignee_added') {
        parts.push(select([{value:'', label:'qualquer pessoa'}, ...catalog().users.map(user => ({value:user.id, label:user.name}))], trigger.user_id ?? '', {'data-user':'', 'aria-label':'Pessoa'}));
      }
      if (trigger.type === 'date_arrives') {
        parts.push(select(catalog().fields.filter(each => each.type === 'date'), trigger.field, {'data-field':'', 'aria-label':'Campo de data'}));
        parts.push(h('span', {class:'ba-muted', text:'(verificado todo dia às 7h)'}));
      }
      triggerRow.replaceChildren(...parts);
    }

    function syncTrigger() {
      const trigger = {type:draft.trigger.type};
      const fieldNode = triggerRow.querySelector('[data-field]');
      if (fieldNode) trigger.field = fieldNode.value;
      if (trigger.type === 'status_changed') {
        trigger.to = [...triggerRow.querySelectorAll('[data-statuses] input:checked')].map(input => input.value);
        trigger.on_create = Boolean(triggerRow.querySelector('[data-on-create]')?.checked);
      }
      if (trigger.type === 'field_changed') {
        trigger.from = readValue(triggerRow.querySelector('[data-from]'));
        trigger.to = readValue(triggerRow.querySelector('[data-to]'));
        trigger.on_create = Boolean(triggerRow.querySelector('[data-on-create]')?.checked);
      }
      if (trigger.type === 'assignee_added') { const value = triggerRow.querySelector('[data-user]').value; trigger.user_id = value ? Number(value) : null; }
      draft.trigger = trigger;
    }

    function drawConditions() {
      conditionsBox.replaceChildren(...draft.conditions.map((condition, index) => {
        const row = h('div', {class:'ba-row'});
        const fieldSelect = select(catalog().fields, condition.field, {'aria-label':'Campo da condição'});
        const operator = select(catalog().operators, condition.operator, {'aria-label':'Operador'});
        const valueBox = h('span', {}, ['empty', 'not_empty'].includes(condition.operator) ? [] : valueInput(condition.field, condition.value));
        fieldSelect.addEventListener('change', () => { syncConditions(); draft.conditions[index] = {field:fieldSelect.value, operator:operator.value, value:null}; drawConditions(); });
        operator.addEventListener('change', () => { syncConditions(); drawConditions(); });
        row.append(h('span', {class:'ba-word', text:index ? 'e' : 'Se'}), fieldSelect, operator, valueBox,
          h('button', {type:'button', class:'ba-remove', 'aria-label':'Remover condição', text:'×', onclick:() => { syncConditions(); draft.conditions.splice(index, 1); drawConditions(); }}));
        row._read = () => ({field:fieldSelect.value, operator:operator.value, value:readValue(valueBox)});
        return row;
      }));
    }

    function syncConditions() {
      draft.conditions = [...conditionsBox.children].map(row => row._read());
    }

    function drawActions() {
      actionsBox.replaceChildren(...draft.actions.map((action, index) => {
        const row = h('div', {class:'ba-row'});
        const type = select(catalog().actions, action.type, {'aria-label':'Ação'});
        type.addEventListener('change', () => { syncActions(); draft.actions[index] = defaultAction(type.value); drawActions(); });
        const parts = [h('span', {class:'ba-word', text:index ? 'e' : 'Então'}), type];
        let read = () => ({type:action.type});
        if (action.type === 'set_field' || action.type === 'clear_field') {
          const fields = action.type === 'clear_field' ? catalog().fields.filter(each => each.value !== 'name') : catalog().fields;
          const fieldSelect = select(fields, action.field, {'aria-label':'Campo'});
          fieldSelect.addEventListener('change', () => { syncActions(); draft.actions[index] = {type:action.type, field:fieldSelect.value, value:null}; drawActions(); });
          parts.push(fieldSelect);
          if (action.type === 'set_field') {
            const valueBox = h('span', {}, valueInput(action.field, action.value));
            parts.push(h('span', {class:'ba-word', text:'para'}), valueBox);
            read = () => ({type:'set_field', field:fieldSelect.value, value:readValue(valueBox)});
          } else {
            read = () => ({type:'clear_field', field:fieldSelect.value});
          }
        } else if (['assign', 'unassign', 'notify'].includes(action.type)) {
          const people = peopleSelect(action, {withAll:action.type === 'unassign', withAssignees:action.type === 'notify'});
          parts.push(people);
          let message = null;
          if (action.type === 'notify') { message = h('input', {class:'ba-input', maxlength:'500', value:action.message ?? '', placeholder:'mensagem do aviso (opcional)', 'aria-label':'Mensagem'}); parts.push(message); }
          read = () => { const result = {type:action.type, users:[], actor:false}; if (action.type === 'notify') result.assignees = false; readPeople(people, result); if (message) result.message = message.value || null; return result; };
        } else if (action.type === 'move_board' || action.type === 'derive') {
          const boards = catalog().boards.filter(board => action.type === 'derive' || board.value !== state.board);
          const boardSelect = select(boards, action.board, {'aria-label':'Quadro de destino'});
          const statusBox = h('span', {}, valueInput('status', action.status, {allowAny:true, statuses:boardInfo(boardSelect.value)?.statuses || []}));
          statusBox.firstChild.options[0].textContent = 'status padrão';
          boardSelect.addEventListener('change', () => { syncActions(); draft.actions[index] = {type:action.type, board:boardSelect.value, status:null}; drawActions(); });
          parts.push(boardSelect, h('span', {class:'ba-word', text:'com'}), statusBox);
          read = () => ({type:action.type, board:boardSelect.value, status:readValue(statusBox)});
        } else if (action.type === 'comment') {
          const text = h('textarea', {class:'ba-input ba-textarea', maxlength:'5000', rows:'3', placeholder:'texto do comentário', 'aria-label':'Comentário'}, action.text ?? '');
          parts.push(text);
          read = () => ({type:'comment', text:text.value});
        }
        parts.push(h('button', {type:'button', class:'ba-remove', 'aria-label':'Remover ação', text:'×', onclick:() => { syncActions(); draft.actions.splice(index, 1); drawActions(); }}));
        row.append(...parts);
        row._read = read;
        return row;
      }));
    }

    function syncActions() {
      draft.actions = [...actionsBox.children].map(row => row._read());
    }

    function defaultAction(type) {
      if (type === 'set_field') return {type, field:'status', value:null};
      if (type === 'clear_field') return {type, field:'impediment'};
      if (type === 'move_board') return {type, board:catalog().boards.find(board => board.value !== state.board).value, status:null};
      if (type === 'derive') return {type, board:catalog().boards[0].value, status:null};
      if (type === 'assign' || type === 'unassign') return {type, users:[], actor:true};
      if (type === 'notify') return {type, users:[], assignees:true, actor:false, message:null};
      if (type === 'comment') return {type, text:''};
      return {type};
    }

    async function save(event) {
      event.preventDefault();
      syncTrigger(); syncConditions(); syncActions();
      const body = {name:name.value.trim() || sentence({trigger:draft.trigger, conditions:draft.conditions, actions:draft.actions}).slice(0, 120), trigger:draft.trigger, conditions:draft.conditions, actions:draft.actions};
      error.hidden = true;
      const data = state.data;
      try {
        if (draft.id) {
          const result = await request(`${API}/${draft.id}`, 'PATCH', body);
          const index = data.automations.findIndex(each => each.id === draft.id);
          data.automations[index] = {...data.automations[index], ...result.automation};
        } else {
          const result = await request(API, 'POST', {...body, board:state.board});
          data.automations.push({...result.automation, lastError:null});
        }
        if (state.data !== data || state.editing !== draft) return;
        state.editing = null;
        render();
      } catch (failure) {
        error.textContent = failure.message;
        error.hidden = false;
      }
    }

    drawTrigger(); drawConditions(); drawActions();
    form.addEventListener('submit', save);
    form.append(
      h('h3', {class:'ba-builder-title', text:draft.id ? 'Editar automação' : 'Nova automação'}),
      h('label', {class:'ba-label', text:'Nome'}), name,
      h('div', {class:'ba-section', text:'Gatilho'}), triggerRow,
      h('div', {class:'ba-section', text:'Condições (opcional)'}), conditionsBox,
      h('button', {type:'button', class:'kb-btn ba-add', text:'+ Condição', onclick:() => { syncConditions(); draft.conditions.push({field:'type', operator:'equals', value:null}); drawConditions(); }}),
      h('div', {class:'ba-section', text:'Ações'}), actionsBox,
      h('button', {type:'button', class:'kb-btn ba-add', text:'+ Ação', onclick:() => { syncActions(); draft.actions.push(defaultAction('set_field')); drawActions(); }}),
      error,
      h('div', {class:'ba-form-actions'}, [
        h('button', {type:'button', class:'kb-btn', text:'Cancelar', onclick:() => { state.editing = null; render(); }}),
        h('button', {type:'submit', class:'kb-btn kb-primary', text:'Salvar automação'}),
      ]),
    );
    return form;
  }

  return {open, close, sentence:rule => sentence(rule)};
})();
