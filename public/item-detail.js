/*
 * Detalhe do card no estilo ClickUp: campos e comentários à esquerda; novo comentário com anexos e histórico à direita.
 * O mesmo modal abre os cards do Monday (ItemDetail.open, ?item=ID) e as tasks próprias do Metrics (ItemDetail.openTask,
 * ?task=ID), que são lidas e editadas pelas APIs /api/tasks.
 */
window.ItemDetail = (() => {
  const state = {id:null, item:null, activity:null, activityError:'', showEmpty:false, saving:false, request:0,
    draft:'', files:[], sending:false, preparing:false, pendingUpdateId:null, composerMessage:'', composerKind:'',
    editing:null, editSaving:false, options:{}, fresh:false};
  /** Qual conteúdo o modal mostra: card do Monday ('item') ou task própria do Metrics ('task'). */
  let mode = 'item';
  /** Últimos detalhes vistos de cada card: reabrir mostra na hora e atualiza com o Monday em seguida. */
  const recent = new Map();
  const MAX_RECENT = 50;
  function remember(item) {
    recent.delete(item.id);
    recent.set(item.id, item);
    if (recent.size > MAX_RECENT) recent.delete(recent.keys().next().value);
  }
  /** Campos que a tela já tem do card, mostrados enquanto o Monday responde. */
  const PREVIEW_FIELDS = [['Status', 'Status'], ['Responsavel', 'Responsável'], ['Prioridade', 'Prioridade'], ['Tipo', 'Tipo'], ['Sprint', 'Sprint'],
    ['Epico', 'Épico'], ['Planejada', 'Planejada'], ['Cliente', 'Cliente'], ['EstH', 'Tempo estimado (h)'], ['RealH', 'Tempo real (h)'],
    ['Origem', 'Origem'], ['Modulo', 'Módulo'], ['Esforco', 'Esforço'], ['Solicitante', 'Solicitante']];
  const MAX_FILES = 10;
  const el = id => document.getElementById(id);
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const dateTime = value => value ? new Date(value).toLocaleString('pt-BR', {day:'2-digit', month:'2-digit', year:'numeric', hour:'2-digit', minute:'2-digit'}) : '—';
  const AVATAR_COLORS = ['#2563eb', '#7c3aed', '#db2777', '#ea580c', '#059669', '#0891b2', '#4f46e5', '#ca8a04'];
  const EVENTS = {
    create_pulse:'criou o card', update_name:'renomeou o card', move_pulse_into_group:'moveu o card de grupo',
    move_pulse_into_board:'moveu o card para este quadro', move_pulse_from_board:'moveu o card de quadro', duplicate_pulse:'duplicou o card',
    archive_pulse:'arquivou o card', restore_pulse:'restaurou o card', delete_pulse:'excluiu o card', subscribe:'passou a seguir o card',
    create_subitem:'criou um subitem'
  };
  /** Campos que o dashboard já destaca no topo, na ordem do ClickUp. */
  const HIGHLIGHT_TYPES = ['status', 'people', 'date', 'timeline', 'numbers', 'time_tracking'];

  /** Linhas já carregadas na tela: tarefas das sprints e itens das abas Roadmap e Backlog. */
  function knownRows() { return [...DATA, ...Object.values(window.RAW_BOARDS || {}).flatMap(board => board.rows)]; }

  function initials(name) { return String(name).split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase() || '?'; }
  function avatarColor(name) { let hash = 0; for (const char of String(name)) hash = (hash * 31 + char.charCodeAt(0)) >>> 0; return AVATAR_COLORS[hash % AVATAR_COLORS.length]; }
  function avatar(name, size = '') { return `<span class="td-avatar ${size}" style="background:${avatarColor(name)}" title="${escape(name)}">${Avatars.inner(name, initials(name))}</span>`; }
  function people(text) {
    const names = String(text || '').split(',').map(name => name.trim()).filter(Boolean);
    return names.length ? `<span class="td-people">${names.map(name => `<span class="td-person">${avatar(name)}${escape(name)}</span>`).join('')}</span>` : '<span class="td-empty">Vazio</span>';
  }
  function pill(label, color) {
    return label ? `<span class="td-pill" style="--pill:${escape(color || '#94a3b8')}">${escape(label)}</span>` : '<span class="td-empty">Vazio</span>';
  }
  function links(text) {
    return escape(text).replace(/https?:\/\/[^\s,]+/g, url => `<a href="${url}" target="_blank" rel="noopener">${url}</a>`);
  }

  const FILE_ICONS = {pdf:'📄', html:'🌐', htm:'🌐', mp4:'🎬', mov:'🎬', webm:'🎬', zip:'🗜️', rar:'🗜️', xls:'📊', xlsx:'📊', csv:'📊', doc:'📝', docx:'📝', txt:'📝', json:'🧾', log:'🧾'};
  const VIDEO = ['mp4', 'webm', 'mov'];

  /**
   * Arquivo do card (do Monday, do bucket ou da task): imagem vira miniatura (abre ampliada); demais arquivos, um item com ícone, tamanho e link.
   * `file.extra` (só nas tasks do Metrics) traz botões a mais, como baixar e excluir.
   */
  function attachment(file) {
    if (file.image) {
      const thumb = `<button type="button" class="td-thumb" data-preview="${escape(file.id)}" title="${escape(file.name)}"><img src="${escape(file.url)}" alt="${escape(file.name)}" loading="lazy"></button>`;
      return file.extra ? `<div class="td-thumb-wrap">${thumb}<span class="td-thumb-tools">${file.extra}</span></div>` : thumb;
    }
    const icon = FILE_ICONS[file.extension] || '📎';
    const preview = VIDEO.includes(file.extension) ? `data-preview="${escape(file.id)}"` : '';
    return `<span class="td-file-chip">
        <span class="td-file-icon">${icon}</span>
        <span class="td-file-info"><b title="${escape(file.name)}">${escape(file.name)}</b><small>${escape((file.extension || 'arquivo').toUpperCase())}${file.size ? ` · ${Attachments.fileSize(file.size)}` : ''}</small></span>
        ${preview ? `<button type="button" class="td-file-open" ${preview}>Ver</button>` : ''}
        <a class="td-file-open" href="${escape(file.url)}" target="_blank" rel="noopener">Abrir ↗</a>${file.extra || ''}
      </span>`;
  }

  function attachmentList(files) {
    const images = files.filter(file => file.image);
    const others = files.filter(file => !file.image);
    return `${images.length ? `<div class="td-gallery">${images.map(file => attachment(file)).join('')}</div>` : ''}${others.length ? `<div class="td-file-list">${others.map(file => attachment(file)).join('')}</div>` : ''}`;
  }

  /** Arquivos que o visualizador pode abrir: os do card do Monday ou os da task (soltos e dos comentários). */
  function previewFiles() {
    if (mode === 'task') return [...(ts.attachments || []), ...(ts.comments || []).flatMap(entry => entry.attachments || [])].map(file => taskFile(file));
    return state.item?.attachments || [];
  }

  /** Visualizador dentro do modal para imagens e vídeos; outros arquivos abrem em nova aba. */
  function preview(id) {
    const file = previewFiles().find(entry => entry.id === id);
    if (!file) return;
    const box = document.createElement('div');
    box.className = 'td-lightbox';
    box.innerHTML = `<div class="td-lightbox-bar"><span>${escape(file.name)}</span><a href="${escape(file.url)}" target="_blank" rel="noopener">Abrir em nova aba ↗</a><button type="button" data-lightbox-close aria-label="Fechar">✕</button></div>
      ${file.image ? `<img src="${escape(file.url)}" alt="${escape(file.name)}">` : `<video src="${escape(file.url)}" controls autoplay></video>`}`;
    el('item-modal').appendChild(box);
  }

  function display(column) {
    if (column.type === 'status') return pill(column.text, column.color);
    if (column.type === 'people') return people(column.text);
    if (!column.text) return '<span class="td-empty">Vazio</span>';
    if (column.type === 'file' && column.files?.length) return attachmentList(column.files);
    if (column.type === 'file' || column.type === 'link') return `<span class="td-text">${links(column.text)}</span>`;
    return `<span class="td-text">${escape(column.text)}</span>`;
  }

  /** Quem pode atualizar cards altera os campos que o Monday deixa gravar; os calculados (espelho, fórmula...) ficam só leitura. */
  const canEdit = column => Boolean(state.item.canUpdateItems && column.editable);

  function value(column) {
    if (column.type === 'status' && column.id === state.item.statusColumnId && state.item.canUpdateItems) return statusPicker(column);
    if (!canEdit(column)) return display(column);
    if (state.editing === column.id) return editor(column);
    // Checkbox grava ao marcar, sem abrir editor.
    if (column.type === 'checkbox') return `<label class="td-check-field"><input type="checkbox" data-check="${escape(column.id)}" ${column.current ? 'checked' : ''} ${state.editSaving ? 'disabled' : ''}> ${column.current ? 'Marcado' : 'Desmarcado'}</label>`;
    return `<div class="td-editable" data-edit="${escape(column.id)}" role="button" tabindex="0" title="Clique para alterar no Monday">${display(column)}<span class="td-edit-icon" aria-hidden="true">✎</span></div>`;
  }

  const editButtons = (clear = true) => `<div class="td-editor-actions">
      <button type="submit" class="td-send" ${state.editSaving ? 'disabled' : ''}>${state.editSaving ? 'Salvando...' : 'Salvar'}</button>
      <button type="button" class="td-link-btn" data-cancel-edit ${state.editSaving ? 'disabled' : ''}>Cancelar</button>
      ${clear ? `<button type="button" class="td-link-btn td-clear" data-clear-edit ${state.editSaving ? 'disabled' : ''}>Limpar campo</button>` : ''}
    </div>`;

  /** Lista marcável com busca (dropdown, pessoas, Sprint, Épico...); as marcadas aparecem primeiro. */
  function checklist(options, selected) {
    const sorted = [...options].sort((a, b) => Number(selected.includes(b.value)) - Number(selected.includes(a.value)));
    return `${options.length > 8 ? '<input type="search" class="td-input" data-option-search placeholder="Buscar..." aria-label="Buscar opção">' : ''}
      <div class="td-options">${sorted.map(option => `<label><input type="checkbox" name="v" value="${escape(option.value)}" ${selected.includes(option.value) ? 'checked' : ''}>${escape(option.label)}</label>`).join('') || '<span class="td-empty">Nenhuma opção</span>'}</div>`;
  }

  /** Editor de cada tipo de campo; o valor sai em collect() no mesmo formato que o servidor espera. */
  function editor(column) {
    const current = column.current;
    let body;
    switch (column.type) {
      case 'status':
        return `<div class="td-editor"><div class="td-status-menu td-inline-menu" role="listbox" aria-label="${escape(column.title)}">
            ${(column.options || []).map(option => `<button type="button" role="option" data-pick="${escape(option.label)}" aria-selected="${option.label === current}" ${state.editSaving ? 'disabled' : ''}>
              <span class="td-dot" style="background:${escape(option.color || '#94a3b8')}"></span>${escape(option.label)}${option.label === current ? ' <span class="td-check">✓</span>' : ''}</button>`).join('')}
          </div><div class="td-editor-actions"><button type="button" class="td-link-btn" data-cancel-edit>Cancelar</button>${current ? '<button type="button" class="td-link-btn td-clear" data-clear-edit>Limpar campo</button>' : ''}</div></div>`;
      case 'dropdown':
        body = checklist((column.options || []).map(option => ({value:option.label, label:option.label})), current || []);
        break;
      case 'people':
      case 'board_relation': {
        const loaded = state.options[column.id];
        if (!loaded) return '<div class="td-editor"><span class="td-empty">Carregando opções do Monday...</span></div>';
        if (loaded.error) return `<div class="td-editor"><span class="td-empty">${escape(loaded.error)}</span><div class="td-editor-actions"><button type="button" class="td-link-btn" data-cancel-edit>Fechar</button></div></div>`;
        body = checklist(loaded.map(option => ({value:option.id, label:option.name})), current || []);
        break;
      }
      case 'long_text':
        body = `<textarea class="td-input" name="v" rows="6">${escape(current)}</textarea>`;
        break;
      case 'date':
        body = `<input class="td-input" type="date" name="v" value="${escape(current)}">`;
        break;
      case 'timeline':
        body = `<div class="td-editor-row"><input class="td-input" type="date" name="from" value="${escape(current.from)}" aria-label="Início"><span>até</span><input class="td-input" type="date" name="to" value="${escape(current.to)}" aria-label="Fim"></div>`;
        break;
      case 'link':
        body = `<input class="td-input" type="url" name="url" value="${escape(current.url)}" placeholder="https://..." aria-label="Link">
          <input class="td-input" type="text" name="text" value="${escape(current.text)}" placeholder="Texto do link (opcional)" aria-label="Texto do link">`;
        break;
      default:
        body = `<input class="td-input" type="${column.type === 'email' ? 'email' : 'text'}" ${column.type === 'numbers' ? 'inputmode="decimal"' : ''} name="v" value="${escape(current)}">`;
    }
    return `<form class="td-editor" data-editor="${escape(column.id)}">${body}${editButtons()}</form>`;
  }

  /** Valor do editor aberto, no formato do tipo do campo. */
  function collect(form, type) {
    if (['dropdown', 'people', 'board_relation'].includes(type)) return [...form.querySelectorAll('input[name="v"]:checked')].map(input => input.value);
    if (type === 'timeline') return {from:form.elements.from.value, to:form.elements.to.value};
    if (type === 'link') return {url:form.elements.url.value, text:form.elements.text.value};
    return form.elements.v.value;
  }

  const emptyValue = type => (['dropdown', 'people', 'board_relation'].includes(type) ? [] : type === 'timeline' ? {from:'', to:''} : type === 'link' ? {url:'', text:''} : '');

  function refreshMain() {
    const main = el('item-modal').querySelector('.td-main');
    if (main && state.item) main.innerHTML = renderMain();
    el('item-modal').querySelector('.td-editor input:not([type=checkbox]):not([type=search]), .td-editor textarea')?.focus();
  }

  async function startEdit(columnId) {
    if (state.editSaving) return;
    // Só edita sobre a versão atual do Monday, para não gravar por cima de uma alteração feita por outra pessoa.
    if (!state.fresh) { message('Aguarde um instante: atualizando o card com o Monday antes de editar.'); return; }
    state.editing = columnId;
    refreshMain();
    const column = state.item.columns.find(entry => entry.id === columnId);
    if (!column || !['people', 'board_relation'].includes(column.type) || state.options[columnId]) return;
    const request = state.request;
    try {
      const result = await mondayRequest(`/api/items/${encodeURIComponent(state.id)}/columns/${encodeURIComponent(columnId)}/options`);
      if (request !== state.request) return;
      state.options[columnId] = result.options;
    } catch (error) {
      if (request !== state.request) return;
      state.options[columnId] = {error:error.message};
    }
    if (state.editing === columnId) refreshMain();
  }

  function cancelEdit() {
    state.editing = null;
    refreshMain();
  }

  /** Grava no Monday e recarrega o card, para o campo mostrar o valor como o Monday guardou. */
  async function saveColumn(columnId, newValue) {
    if (state.editSaving) return;
    const request = state.request;
    const title = columnId === 'name' ? 'Nome' : state.item.columns.find(column => column.id === columnId)?.title || 'Campo';
    state.editSaving = true;
    // Só trava o editor: redesenhar agora apagaria o que foi digitado, caso o Monday recuse.
    const controls = [...el('item-modal').querySelectorAll('.td-editor button, .td-editor input, .td-editor textarea, [data-check]')];
    controls.forEach(control => { control.disabled = true; });
    message(`Salvando “${title}” no Monday...`);
    try {
      await mondayRequest(`/api/items/${encodeURIComponent(state.id)}/columns`, {column:columnId, value:newValue});
      const item = await mondayRequest(`/api/items/${encodeURIComponent(state.id)}`).catch(() => null);
      if (request !== state.request) return;
      if (item) { state.item = item; remember(item); }
      state.editing = null;
      state.editSaving = false;
      refreshMain();
      message(`“${title}” alterado no Monday.`, 'success');
      state.activity = null;
      loadActivity(request);
      // As telas buscam o card atualizado: o servidor já marcou os dados como desatualizados.
      if (typeof syncMonday === 'function') syncMonday(false);
    } catch (error) {
      if (request !== state.request) return;
      state.editSaving = false;
      controls.forEach(control => { control.disabled = false; });
      message(error.message, 'error');
    }
  }

  function statusPicker(column) {
    const options = state.item.statusOptions.map(option => `<button type="button" role="option" data-status="${escape(option.label)}" aria-selected="${option.label === column.text}">
        <span class="td-dot" style="background:${escape(option.color || '#94a3b8')}"></span>${escape(option.label)}${option.label === column.text ? ' <span class="td-check">✓</span>' : ''}</button>`).join('');
    return `<details class="td-status-picker">
        <summary title="Alterar status no Monday">${pill(column.text || 'Sem status', column.color)}<span class="td-caret">▾</span></summary>
        <div class="td-status-menu" role="listbox" aria-label="Alterar status">${options}</div>
      </details>`;
  }

  function field(column) {
    return `<div class="td-field"><div class="td-field-label" title="${escape(column.title)}">${escape(column.title)}</div><div class="td-field-value">${value(column)}</div></div>`;
  }

  /** Título do card: quem pode atualizar cards renomeia clicando nele. */
  function renderTitle(item) {
    if (!item.canUpdateItems) return `<h2 class="td-title">${escape(item.name)}</h2>`;
    if (state.editing === 'name') {
      return `<form class="td-editor td-title-editor" data-editor="name"><input class="td-input td-title-input" name="v" value="${escape(item.name)}" maxlength="255" aria-label="Nome do card">${editButtons(false)}</form>`;
    }
    return `<h2 class="td-title td-editable" data-edit="name" role="button" tabindex="0" title="Clique para renomear no Monday">${escape(item.name)}<span class="td-edit-icon" aria-hidden="true">✎</span></h2>`;
  }

  /** Textos longos (Descrição, Requisitos...) preenchidos ganham seção própria, editável pelo botão Editar. */
  function renderDescription(column) {
    const editing = state.editing === column.id;
    return `<section class="td-section"><div class="td-section-title">${escape(column.title)}
        ${canEdit(column) && !editing ? `<button type="button" class="td-link-btn td-section-edit" data-edit="${escape(column.id)}">✎ Editar</button>` : ''}</div>
      ${editing ? editor(column) : `<div class="td-description">${links(column.text)}</div>`}</section>`;
  }

  function renderMain() {
    const item = state.item;
    // Texto longo vazio fica entre os campos vazios, para poder ser preenchido; preenchido, vira seção abaixo.
    const columns = item.columns.filter(column => column.type !== 'long_text' || !column.text);
    const isFilled = column => column.text !== '';
    const status = columns.find(column => column.id === item.statusColumnId);
    const ordered = [...columns].sort((a, b) => {
      if (a === status) return -1;
      if (b === status) return 1;
      const rank = column => { const index = HIGHLIGHT_TYPES.indexOf(column.type); return index < 0 ? HIGHLIGHT_TYPES.length : index; };
      return rank(a) - rank(b);
    });
    // O campo em edição continua visível mesmo vazio.
    const filled = ordered.filter(column => column === status || isFilled(column) || column.id === state.editing);
    const empty = ordered.filter(column => column !== status && !isFilled(column) && column.id !== state.editing);
    const descriptions = item.columns.filter(column => column.type === 'long_text' && column.text);
    const done = item.subitems.filter(subitem => /feito|conclu|done|finaliz|entreg/i.test(subitem.status)).length;
    const assets = item.attachments || [];

    return `${renderTitle(item)}
      <div class="td-meta-line">Criado por ${escape(item.creator || '—')} em ${dateTime(item.createdAt)} · Atualizado em ${dateTime(item.updatedAt)}</div>
      <div class="td-message" id="td-message" aria-live="polite"></div>
      <section class="td-fields">${filled.map(field).join('')}
        ${state.showEmpty ? empty.map(field).join('') : ''}
      </section>
      ${empty.length ? `<button type="button" class="td-link-btn" data-toggle-empty>${state.showEmpty ? 'Ocultar campos vazios' : `Mostrar ${empty.length} campo(s) vazio(s)`}</button>` : ''}
      ${descriptions.map(renderDescription).join('')}
      ${item.subitems.length ? `<section class="td-section">
        <div class="td-section-title">Subitens <span class="td-count">${done}/${item.subitems.length}</span></div>
        <div class="td-progress"><span style="width:${Math.round(done / item.subitems.length * 100)}%"></span></div>
        <div class="td-subitems">${item.subitems.map(subitem => `<div class="td-subitem">
            <span class="td-dot" style="background:${escape(subitem.color || '#94a3b8')}"></span>
            <span class="td-subitem-name">${escape(subitem.name)}</span>
            ${subitem.status ? pill(subitem.status, subitem.color) : ''}
            ${subitem.people ? `<span class="td-avatars">${subitem.people.split(',').map(name => avatar(name.trim(), 'sm')).join('')}</span>` : ''}
          </div>`).join('')}</div>
      </section>` : ''}
      ${assets.length ? `<section class="td-section"><div class="td-section-title">Anexos <span class="td-count">${assets.length}</span></div>
        ${attachmentList(assets)}</section>` : ''}
      <section class="td-section"><div class="td-section-title">Comentários <span class="td-count">${item.updates.length}</span></div>
        <div class="td-comments">${item.updates.map(entry => comment(entry)).join('') || '<div class="td-feed-note">Nenhum comentário neste card.</div>'}</div>
      </section>`;
  }

  function comment(entry, reply = false) {
    return `<div class="td-comment ${reply ? 'reply' : ''}">
        <div class="td-comment-head">${avatar(entry.author, 'sm')}<b>${escape(entry.author)}</b><span>${dateTime(entry.createdAt)}</span></div>
        <div class="td-comment-text">${entry.text ? links(entry.text) : '<span class="td-empty">(sem texto)</span>'}</div>
        ${entry.images?.length || entry.assets?.length ? attachmentList([...(entry.images || []), ...(entry.assets || [])]) : ''}
        ${(entry.replies || []).map(item => comment(item, true)).join('')}
      </div>`;
  }

  function historyLine(entry) {
    const action = entry.column ? `alterou <b>${escape(entry.column)}</b>` : escape(EVENTS[entry.event] || entry.event.replaceAll('_', ' '));
    const change = entry.column && (entry.from || entry.to)
      ? `<div class="td-change"><span class="from">${escape(entry.from || 'vazio')}</span> → <span class="to">${escape(entry.to || 'vazio')}</span></div>` : '';
    return `<div class="td-history"><span class="td-history-dot"></span><div><div class="td-history-text"><b>${escape(entry.author)}</b> ${action}<span>${dateTime(entry.createdAt)}</span></div>${change}</div></div>`;
  }

  const fileSize = bytes => Attachments.fileSize(bytes);

  /** Estado do comentário em digitação (texto, anexos, envio): o do card do Monday ou o da task, conforme o modal aberto. */
  const composerState = () => (mode === 'task' ? ts : state);

  function renderFiles() {
    return composerState().files.map(({file, error}, index) => `<div class="td-file ${file.size > uploadLimit() || error ? 'too-big' : ''}" title="${escape(error)}">
        <span class="td-file-name" title="${escape(file.name)}">📎 ${escape(file.name)}</span><span class="td-file-size">${fileSize(file.size)}</span>
        <button type="button" data-remove-file="${index}" aria-label="Remover ${escape(file.name)}">✕</button>
      </div>`).join('');
  }

  /** Campo para comentar e anexar evidências; só aparece para quem pode atualizar cards. */
  function renderComposer() {
    if (!state.item.canUpdateItems) return '<div class="td-composer-locked">Você pode ver os comentários, mas não tem permissão para comentar ou anexar arquivos.</div>';
    const retrying = Boolean(state.pendingUpdateId);
    const busy = state.sending || state.preparing;
    return `<form class="td-composer" data-composer>
        <div class="td-composer-title">${retrying ? 'Anexos pendentes' : 'Novo comentário'}</div>
        ${retrying
          ? '<div class="td-composer-note">O comentário já foi publicado. Reenvie os anexos que falharam ou descarte-os.</div>'
          : `<textarea name="text" rows="5" placeholder="Escreva o resultado do teste, passos, observações... (Ctrl+Enter envia)" ${busy ? 'disabled' : ''}>${escape(state.draft)}</textarea>`}
        <label class="td-drop" data-drop>
          <input type="file" multiple hidden data-file-input ${busy ? 'disabled' : ''}>
          <span>Arraste arquivos, cole um print (Ctrl+V) ou <u>clique para anexar</u></span>
          <small>Até ${MAX_FILES} arquivos · ${fileSize(uploadLimit())} cada · imagens grandes são reduzidas automaticamente</small>
        </label>
        <div class="td-files" data-files>${renderFiles()}</div>
        <div class="td-composer-foot">
          <span class="td-composer-msg ${state.composerKind}" aria-live="polite">${escape(state.composerMessage)}</span>
          ${retrying ? `<button type="button" class="td-link-btn" data-discard ${busy ? 'disabled' : ''}>Descartar</button>` : ''}
          <button type="submit" class="td-send" ${busy ? 'disabled' : ''}>${state.sending ? 'Enviando...' : retrying ? 'Reenviar anexos' : 'Comentar'}</button>
        </div>
      </form>`;
  }

  function renderHistory() {
    const history = state.activity || [];
    const waiting = state.activity === null
      ? `<div class="td-feed-note">${state.activityError ? escape(`Histórico indisponível: ${state.activityError}`) : 'Carregando histórico...'}</div>` : '';
    return `<div class="td-activity-head">Histórico${state.activity ? ` <span class="td-count">${history.length}</span>` : ''}</div>
      <div class="td-feed">${waiting}${history.map(historyLine).join('') || (waiting ? '' : '<div class="td-feed-note">Nenhuma alteração registrada.</div>')}</div>`;
  }

  function renderActivity() {
    return `${renderComposer()}<div class="td-history-box" data-history>${renderHistory()}</div>`;
  }

  function refreshActivity() {
    if (mode === 'task') { refreshSection('composer'); return; }
    const aside = el('item-modal').querySelector('.td-activity');
    if (!aside || !state.item) return;
    aside.innerHTML = renderActivity();
  }

  /** Maior arquivo que o servidor aceita por envio (limite do PHP ou o do card/task). */
  function uploadLimit() { return (mode === 'task' ? ts.task?.maxUploadBytes : state.item?.maxUploadBytes) || Attachments.DEFAULT_LIMIT; }

  function tooBigMessage(files) { return Attachments.tooBigMessage(files, uploadLimit()); }

  async function addFiles(list) {
    if (!list.length) return;
    const request = state.request;
    const composer = composerState();
    composer.preparing = true;
    composerMessage('Preparando anexos...');
    updateFileList();
    const prepared = await Attachments.prepare(list, uploadLimit());
    if (request !== state.request) return;
    composer.preparing = false;
    composer.files = [...composer.files, ...prepared.map(file => ({file, error:''}))].slice(0, MAX_FILES);
    const tooBig = composer.files.map(entry => entry.file).filter(file => file.size > uploadLimit());
    composerMessage(tooBig.length ? tooBigMessage(tooBig) : '', 'error');
    updateFileList();
  }

  /** Atualiza só a lista de anexos e o botão, sem tirar o foco do texto em digitação. */
  function updateFileList() {
    const modal = el('item-modal');
    const composer = composerState();
    const list = modal.querySelector('[data-files]');
    if (list) list.innerHTML = renderFiles();
    const send = modal.querySelector('[data-composer] .td-send');
    if (send) send.disabled = composer.sending || composer.preparing;
  }

  function composerMessage(text, kind = '') {
    const composer = composerState();
    composer.composerMessage = text;
    composer.composerKind = kind;
    const target = el('item-modal').querySelector('.td-composer-msg');
    if (target) { target.textContent = text; target.className = `td-composer-msg ${kind}`; }
  }

  function uploadFile(updateId, file) {
    return Attachments.upload(`/api/items/${encodeURIComponent(state.id)}/comments/${encodeURIComponent(updateId)}/files`, file);
  }

  async function sendComment() {
    if (state.sending || state.preparing) return;
    const text = state.draft.trim();
    if (!text && !state.files.length) { composerMessage('Escreva um comentário ou anexe um arquivo.', 'error'); return; }
    const tooBig = state.files.map(entry => entry.file).filter(file => file.size > uploadLimit());
    if (tooBig.length) { composerMessage(tooBigMessage(tooBig), 'error'); return; }
    const request = state.request;
    state.sending = true;
    composerMessage(state.pendingUpdateId ? '' : 'Publicando comentário...');
    refreshActivity();
    try {
      if (!state.pendingUpdateId) {
        const result = await mondayRequest(`/api/items/${encodeURIComponent(state.id)}/comments`, {text, hasAttachments:state.files.length > 0});
        if (request !== state.request) return;
        state.pendingUpdateId = result.updateId;
        state.draft = '';
      }
      const total = state.files.length;
      for (const [index, entry] of state.files.entries()) {
        composerMessage(`Enviando anexo ${index + 1} de ${total}: ${entry.file.name}...`);
        try { await uploadFile(state.pendingUpdateId, entry.file); entry.done = true; entry.error = ''; }
        catch (error) { entry.error = error.message; }
        if (request !== state.request) return;
      }
      state.files = state.files.filter(entry => !entry.done);
      if (state.files.length) {
        composerMessage(`Comentário publicado, mas ${state.files.length} anexo(s) falharam: ${state.files.map(entry => `${entry.file.name} (${entry.error})`).join('; ')}.`, 'error');
      } else {
        state.pendingUpdateId = null;
        composerMessage(total ? `Comentário publicado no Monday e ${total} anexo(s) guardados no Metrics.` : 'Comentário publicado no Monday.', 'success');
      }
      // Recarrega o card para mostrar o comentário novo; se falhar, o comentário já está no Monday.
      const item = await mondayRequest(`/api/items/${encodeURIComponent(state.id)}`).catch(() => null);
      if (request !== state.request) return;
      state.sending = false;
      if (item) { state.item = item; remember(item); render(); }
    } catch (error) {
      if (request !== state.request) return;
      composerMessage(error.message, 'error');
    } finally {
      if (request === state.request) { state.sending = false; refreshActivity(); }
    }
  }

  function render() {
    const modal = el('item-modal');
    const row = knownRows().find(entry => entry.Id === state.id) || {};
    const item = state.item;
    const group = item?.group;
    modal.innerHTML = `<div class="td-head">
        <div class="td-crumbs">${escape(item?.board || (usesOwnTasks() ? 'Metrics' : 'Monday'))} <span>›</span> ${group ? `<span class="td-dot" style="background:${escape(group.color || '#94a3b8')}"></span>${escape(group.title)}` : `Sprint ${escape(row.Sprint ?? '—')}`} <span>›</span> <code>#${escape(state.id)}</code></div>
        <div class="td-head-actions">
          <button type="button" class="kpi-modal-close" aria-label="Fechar" data-close>✕</button>
        </div>
      </div>
      <div class="td-body">
        <div class="td-main">${item ? renderMain() : renderPreview(row)}</div>
        <aside class="td-activity">${item ? renderActivity() : state.error && usesOwnTasks() ? '' : '<div class="td-feed-note">Carregando comentários e histórico do Monday...</div>'}</aside>
      </div>`;
  }

  /** Enquanto o Monday responde: os campos que a tela já tem do card, só para leitura. */
  function renderPreview(row) {
    const fields = PREVIEW_FIELDS.map(([key, label]) => [label, clean(row[key])]).filter(([, text]) => text !== '');
    const description = clean(row.Descricao);
    return `<h2 class="td-title">${escape(row.Nome || 'Card')}</h2>
      <div class="td-message ${state.error ? 'error' : ''}" id="td-message">${state.error ? escape(state.error) : 'Carregando todos os campos, anexos e comentários do Monday...'}</div>
      <section class="td-fields">${fields.map(([label, text]) => `<div class="td-field"><div class="td-field-label">${escape(label)}</div><div class="td-field-value">${
        label === 'Status' ? stBadge(text) : label === 'Responsável' ? people(text) : label === 'Sprint' ? `Sprint ${escape(text)}` : `<span class="td-text">${escape(text)}</span>`}</div></div>`).join('')}</section>
      ${description ? `<section class="td-section"><div class="td-section-title">Descrição</div><div class="td-description">${links(description)}</div></section>` : ''}`;
  }

  function message(text, kind = '') {
    const target = el('td-message');
    if (!target) return;
    target.textContent = text;
    target.className = `td-message ${kind}`;
  }

  async function loadActivity(request) {
    try {
      const result = await mondayRequest(`/api/items/${encodeURIComponent(state.id)}/activity`);
      if (request !== state.request) return;
      state.activity = result.activity;
    } catch (error) {
      if (request !== state.request) return;
      state.activityError = error.message;
    }
    // Só o bloco do histórico é refeito: o comentário em digitação não perde o foco.
    const box = el('item-modal').querySelector('[data-history]');
    if (box) box.innerHTML = renderHistory();
  }

  /** Abre o modal, ou o mantém aberto quando um card leva a outro. */
  function showModal() {
    const modal = el('item-modal');
    if (!modal.open) modal.showModal();
  }

  /**
   * Endereço compartilhável: com o modal aberto a URL mostra ?task=ID (task própria) ou ?item=ID (card do Monday), para
   * encaminhar o link; ao fechar, o parâmetro sai. Abrir pelo próprio link não cria entrada nova no histórico.
   */
  function setModalUrl(key, id) {
    const params = new URLSearchParams(location.search);
    const already = params.get(key) === String(id);
    params.delete('task');
    params.delete('item');
    params.set(key, String(id));
    const url = `${location.pathname}?${params}${location.hash}`;
    if (already) history.replaceState(history.state, '', url);
    else history.pushState({...(history.state || {}), modal: {key, id: String(id)}}, '', url);
  }

  function clearModalUrl() {
    const params = new URLSearchParams(location.search);
    if (!params.has('task') && !params.has('item')) return;
    // Aberto por clique (entrada própria no histórico): fechar volta uma entrada, sem deixar endereço repetido.
    if (history.state?.modal) { history.back(); return; }
    params.delete('task');
    params.delete('item');
    history.replaceState({...(history.state || {}), modal: null}, '', `${location.pathname}${params.toString() ? `?${params}` : ''}${location.hash}`);
  }

  /**
   * Id da task própria quando o id recebido é de uma linha do snapshot que já veio do Metrics (source=metrics: Id e
   * TaskId são o id local; MondayId é o legado). Linhas do Monday devolvem null.
   */
  function metricsTaskId(id) {
    if (id === undefined || id === null || id === '' || typeof DATA === 'undefined') return null;
    const row = knownRows().find(entry => String(entry.Id) === String(id));
    if (!row || (row.source !== 'metrics' && (row.TaskId === undefined || row.TaskId === null))) return null;
    return String(row.TaskId ?? row.Id);
  }

  /** Tasks próprias como fonte (METRICS_TASKS_SOURCE=metrics): nenhum card é lido do Monday. */
  const usesOwnTasks = () => (typeof mondayTasksSource !== 'undefined' && mondayTasksSource === 'metrics') || el('page-settings')?.dataset.tasksSource === 'metrics';

  /**
   * Card antigo do Monday (link ?item=ID, notificação, id do Monday) com as tasks próprias como fonte: o servidor
   * devolve a task do Metrics ligada a ele e o modal abre a task, sem consultar o Monday.
   */
  async function openLinkedTask(id) {
    const request = ++state.request;
    try {
      const result = await mondayRequest(`/api/items/${encodeURIComponent(id)}`);
      if (request !== state.request) return;
      if (result.taskId) return openTask(String(result.taskId));
      throw new Error('Este card do Monday não tem task correspondente no Metrics.');
    } catch (error) {
      if (request !== state.request) return;
      mode = 'item';
      Object.assign(state, {id, item:null, activity:[], activityError:'', error:error.message, showEmpty:false, draft:'', files:[], sending:false, preparing:false, pendingUpdateId:null, composerMessage:'', composerKind:'',
        editing:null, editSaving:false, options:{}, fresh:false});
      render();
      showModal();
    }
  }

  async function open(id) {
    // Linha que já é uma task do Metrics abre o modal da task, não o card do Monday.
    const ownTask = metricsTaskId(id);
    if (ownTask) return openTask(ownTask);
    if (usesOwnTasks()) return openLinkedTask(id);
    const request = ++state.request;
    mode = 'item';
    // Abre na hora: com a última versão vista do card ou com os campos que a tela já tem; o Monday completa em seguida.
    const seen = recent.get(String(id)) || null;
    Object.assign(state, {id, item:seen, activity:null, activityError:'', error:'', showEmpty:false, draft:'', files:[], sending:false, preparing:false, pendingUpdateId:null, composerMessage:'', composerKind:'',
      editing:null, editSaving:false, options:{}, fresh:false});
    render();
    showModal();
    if (seen) message('Atualizando com o Monday...');
    loadActivity(request);
    try {
      const item = await mondayRequest(`/api/items/${encodeURIComponent(id)}`);
      if (request !== state.request) return;
      state.item = item;
      state.fresh = true;
      remember(item);
    } catch (error) {
      if (request !== state.request) return;
      state.error = error.message;
      if (seen) { message(`Mostrando a última versão vista: ${error.message}`, 'error'); return; }
    }
    // Com o card já na tela, refaz só os campos: o comentário em digitação não perde o foco.
    if (seen && state.item) { refreshMain(); return; }
    render();
  }

  async function changeStatus(label) {
    const item = state.item;
    const column = item.columns.find(entry => entry.id === item.statusColumnId);
    if (state.saving || !column || label === column.text) return;
    state.saving = true;
    message(`Alterando status para “${label}” no Monday...`);
    try {
      await mondayRequest(`/api/items/${encodeURIComponent(state.id)}/status`, {status:label});
      column.text = label;
      column.color = item.statusOptions.find(option => option.label === label)?.color || null;
      // Atualiza a tabela na hora; a próxima sincronização traz o card já com o novo status.
      knownRows().filter(row => row.Id === state.id).forEach(row => { row.Status = label; });
      if (currentPage === 'raw') renderRaw();
      else if (currentPage === 'dashboard') renderDashboard();
      else if (currentPage === 'sprint') renderSprint(currentSprint);
      render();
      message(`Status alterado para “${label}”.`, 'success');
      state.activity = null;
      loadActivity(state.request);
    } catch (error) {
      render();
      message(error.message, 'error');
    } finally {
      state.saving = false;
    }
  }

  /* ===================== Tasks próprias do Metrics (Funil, Backlog e Tarefas) ===================== */

  const BOARD_LABELS = {funil:'Funil', backlog:'Backlog', tarefas:'Tarefas'};
  const SOURCE_LABELS = {form:'Formulário', import:'Importação', automation:'Automação', monday:'Monday'};
  const FIELD_LABELS = {assignees:'Responsáveis', sprints:'Sprints', checklist:'Checklist'};
  const TASK_EVENTS = {created:'criou a task', deleted:'excluiu a task', restored:'restaurou a task'};
  const FLAG_FIELDS = ['production_bug', 'rework', 'new_feature'];
  /** Campos da task no modal: chave da API (PATCH), rótulo, tipo de editor e propriedade no JSON. */
  const TASK_FIELDS = [
    {key:'status', label:'Status', kind:'option', prop:'status'},
    {key:'assignees', label:'Responsáveis', kind:'users'},
    {key:'priority', label:'Prioridade', kind:'option', prop:'priority'},
    {key:'type', label:'Tipo', kind:'option', prop:'type'},
    {key:'sprints', label:'Sprints', kind:'sprints'},
    {key:'epic_id', label:'Épico', kind:'epic'},
    {key:'estimate_hours', label:'Tempo estimado (h)', kind:'number', prop:'estimateHours'},
    {key:'real_hours', label:'Tempo real (h)', kind:'number', prop:'realHours'},
    {key:'remaining_hours', label:'Esforço restante (h)', kind:'number', prop:'remainingHours'},
    {key:'impediment', label:'Impedimento', kind:'text', prop:'impediment'},
    {key:'module', label:'Módulo', kind:'text', prop:'module'},
    {key:'starts_on', label:'Data início', kind:'date', prop:'startsOn'},
    {key:'completed_on', label:'Data de conclusão', kind:'date', prop:'completedOn'},
    {key:'planned', label:'Planejada', kind:'option', prop:'planned'},
    {key:'client', label:'Cliente', kind:'text', prop:'client'},
    {key:'production_bug', label:'Bug produção', kind:'flag', prop:'productionBug'},
    {key:'rework', label:'Retrabalho', kind:'flag', prop:'rework'},
    {key:'new_feature', label:'Nova funcionalidade', kind:'flag', prop:'newFeature'},
  ];
  /** Editores que dependem de listas carregadas à parte (pessoas, sprints, épicos). */
  const LIST_FIELDS = ['assignees', 'sprints', 'epic_id'];
  const RICH_FIELDS = {description:'Descrição', requirements:'Requisitos'};
  const RICH_TOOLS = [['bold', '<b>B</b>', 'Negrito (Ctrl+B)'], ['italic', '<i>I</i>', 'Itálico (Ctrl+I)'], ['insertUnorderedList', '• Lista', 'Lista com marcadores'],
    ['insertOrderedList', '1. Lista', 'Lista numerada'], ['link', '🔗 Link', 'Inserir link'], ['code', '&lt;/&gt; Código', 'Código']];
  const MAX_CHECKLIST_BODY = 500;

  /** Estado do modal quando ele mostra uma task própria. */
  const ts = {};
  /** Opções dos campos de cada quadro (com pessoas e épicos) e as sprints: buscadas uma vez por página. */
  const taskCache = {boards:new Map(), sprints:null};

  function resetTaskState(id) {
    Object.assign(ts, {id:String(id), task:null, error:'', deleted:false, busy:false, saving:false, editing:null, richEditing:null,
      options:null, columns:null, people:null, epics:null, sprints:null, comments:null, commentsRequest:0, commentsError:'', commentEditing:null, attachments:null, attachmentsError:'',
      uploading:'', checklist:null, checklistError:'', checklistEditing:null, time:null, timeError:'', timeBusy:false, history:[], historyPage:0, historyLastPage:1, historyTotal:0,
      historyLoading:false, historyError:'', choosing:null, mention:null, quickOpen:{}, feedKeepBottom:false,
      draft:'', files:[], sending:false, preparing:false, pendingUpdateId:null, composerMessage:'', composerKind:''});
  }
  resetTaskState('');

  const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  const taskApi = (suffix = '') => `/api/tasks/${encodeURIComponent(ts.id)}${suffix}`;
  const normalize = text => String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const brDate = date => date ? date.split('-').reverse().join('/') : '';
  const sprintLabel = sprint => sprint.name || `Sprint ${sprint.number}`;
  const emptyValueHtml = '<span class="td-empty">Vazio</span>';

  /** Ícones de linha (traço) ao lado do rótulo de cada campo e nos atalhos do modal, como no ClickUp. */
  const ICON_PATHS = {
    status:'<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/>',
    users:'<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    flag:'<path d="M5 21V4h11l-2 4 2 4H5"/>',
    tag:'<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
    repeat:'<path d="m17 2 4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15"/><path d="m7 22-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
    zap:'<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
    hourglass:'<path d="M6 2h12M6 22h12M7 2v4l5 6 5-6V2M7 22v-4l5-6 5 6v4"/>',
    clock:'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    alert:'<path d="M12 3 2 21h20z"/><path d="M12 10v4M12 17.5v.5"/>',
    box:'<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5M12 13v8"/>',
    calendar:'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    building:'<rect x="4" y="3" width="16" height="18" rx="1"/><path d="M9 8h1M14 8h1M9 12h1M14 12h1M10 21v-4h4v4"/>',
    check:'<rect x="3" y="3" width="18" height="18" rx="3"/><path d="m8 12 3 3 5-6"/>',
    bug:'<rect x="8" y="6" width="8" height="14" rx="4"/><path d="M12 6V3M4 13h4M16 13h4M5 7l3 2M19 7l-3 2M5 19l3-2M19 19l-3-2"/>',
    text:'<path d="M4 6h16M4 12h16M4 18h10"/>',
    link:'<path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1"/><path d="M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1"/>',
    mail:'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
    hash:'<path d="M5 9h14M5 15h14M10 3 8 21M16 3l-2 18"/>',
    list:'<path d="M10 6h10M10 12h10M10 18h10"/><path d="m3 6 1.5 1.5L7 5M3 12l1.5 1.5L7 11M3 18l1.5 1.5L7 17"/>',
    clip:'<path d="m21 11-8.5 8.5a5 5 0 0 1-7-7L14 4a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L15 7"/>',
    timer:'<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M10 2h4"/>',
    doc:'<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4M9 13h6M9 17h6"/>',
    target:'<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
    chat:'<path d="M21 12a8 8 0 0 1-11.5 7.2L4 21l1.8-5.5A8 8 0 1 1 21 12z"/>',
  };
  const icon = name => `<svg class="td-icon" viewBox="0 0 24 24" aria-hidden="true">${ICON_PATHS[name] || ICON_PATHS.text}</svg>`;
  const FIELD_ICONS = {status:'status', assignees:'users', priority:'flag', type:'tag', sprints:'repeat', epic_id:'zap', estimate_hours:'hourglass',
    real_hours:'clock', remaining_hours:'clock', impediment:'alert', module:'box', starts_on:'calendar', completed_on:'calendar', planned:'target',
    client:'building', production_bug:'bug', rework:'repeat', new_feature:'zap'};
  const CUSTOM_ICONS = {status:'status', tags:'tag', people:'users', number:'hash', date:'calendar', timeline:'calendar', link:'link', email:'mail', checkbox:'check'};
  const fieldLabel = (label, iconName) => `<div class="td-field-label" title="${escape(label)}">${icon(iconName)}<span>${escape(label)}</span></div>`;

  /** Dia (no fuso do navegador) de um instante, para agrupar o feed de atividade por data como no ClickUp. */
  const dayKey = value => { const date = new Date(value); return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`; };
  function dayLabel(value) {
    const today = new Date();
    const yesterday = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1);
    if (dayKey(value) === dayKey(today)) return 'Hoje';
    if (dayKey(value) === dayKey(yesterday)) return 'Ontem';
    const label = new Date(value).toLocaleDateString('pt-BR', {weekday:'long', day:'numeric', month:'long', year:'numeric'});
    return label.charAt(0).toUpperCase() + label.slice(1);
  }
  const timeOnly = value => value ? new Date(value).toLocaleTimeString('pt-BR', {hour:'2-digit', minute:'2-digit'}) : '';

  /** Chamada às APIs das tasks: JSON ou FormData; erros de validação e de permissão viram mensagem em português. */
  async function taskRequest(path, method = 'GET', body) {
    const headers = {Accept:'application/json', 'X-CSRF-TOKEN':csrf()};
    const options = {method, headers};
    if (body instanceof FormData) options.body = body;
    else if (body !== undefined) { headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(body); }
    const response = await fetch(path, options);
    if (response.redirected && new URL(response.url).pathname === '/login') { location.assign('/login'); throw new Error('Sessão encerrada. Faça login novamente.'); }
    const result = await response.json().catch(() => null);
    if (!response.ok) {
      const validation = Object.values(result?.errors || {}).flat()[0];
      if (validation) throw new Error(validation);
      if (response.status === 403) throw new Error(result?.message && result.message !== 'This action is unauthorized.' ? result.message : 'Você não tem permissão para esta ação.');
      if (response.status === 404) throw new Error('Task não encontrada (pode ter sido excluída).');
      if (response.status === 413) throw new Error('O servidor recusou o tamanho do arquivo (limite de upload do PHP).');
      throw new Error(result?.message || 'Falha na comunicação com o servidor.');
    }
    return result || {};
  }

  /** Opções dos campos do quadro, pessoas e épicos (o mesmo endpoint da tela Quadros). */
  function boardData(board) {
    if (!taskCache.boards.has(board)) {
      taskCache.boards.set(board, taskRequest(`/api/task-field-options?board=${encodeURIComponent(board)}`)
        .catch(error => { taskCache.boards.delete(board); throw error; }));
    }
    return taskCache.boards.get(board);
  }

  function sprintList() {
    if (!taskCache.sprints) taskCache.sprints = taskRequest('/api/sprints').then(result => result.sprints || []).catch(error => { taskCache.sprints = null; throw error; });
    return taskCache.sprints;
  }

  /** Avisa as telas (Kanban, listas) que a task mudou, para se atualizarem sem recarregar a página. */
  function taskChanged(task = ts.task, deleted = ts.deleted) {
    document.dispatchEvent(new CustomEvent('metrics:task-changed', {detail:{task, deleted}}));
  }

  const canEditTask = () => Boolean(ts.task?.can?.edit) && !ts.deleted;
  const optionsFor = key => ts.options?.[key] || [];
  const optionColor = (key, label) => optionsFor(key).find(option => option.label === label)?.color || null;

  /** HTML rico já limpo pelo servidor; texto puro (tasks importadas) vira texto com quebras de linha. */
  function richHtml(text) {
    if (!text) return '';
    return /<[a-z][^>]*>/i.test(text) ? text : escape(text).replace(/\n/g, '<br>');
  }

  /** Texto do comentário: links clicáveis e menções @[Nome](user:ID) como @Nome destacado. */
  function commentHtml(body) {
    return escape(body)
      .replace(/https?:\/\/[^\s,<]+/g, url => `<a href="${url}" target="_blank" rel="noopener">${url}</a>`)
      .replace(/@\[([^\]\n]{1,120})\]\(user:(\d{1,20})\)/g, (match, name) => `<span class="td-mention">@${name}</span>`);
  }

  /** Anexo da task no formato dos arquivos do modal (miniatura, ícone, visualizador). */
  function taskFile(file, deletable = false) {
    const extension = (String(file.name).match(/\.([a-z0-9]{1,8})$/i)?.[1] || '').toLowerCase();
    const download = file.isImage ? `<a class="td-file-open" href="${escape(file.url)}" download title="Baixar" aria-label="Baixar ${escape(file.name)}">⬇</a>` : '';
    const remove = deletable ? `<button type="button" class="td-file-open td-file-remove" data-task-attachment-delete="${escape(file.id)}" title="Excluir anexo" aria-label="Excluir ${escape(file.name)}">✕</button>` : '';
    return {id:`t${file.id}`, name:file.name, url:file.url, image:Boolean(file.isImage), extension, size:file.size, extra:download + remove};
  }

  function taskFileList(files, deletable) { return attachmentList(files.map(file => taskFile(file, deletable))); }

  function setTask(task) {
    ts.task = task;
    ts.history = task.history || [];
    ts.historyPage = 0;
    ts.historyTotal = task.eventsCount ?? ts.history.length;
    ts.historyError = '';
  }

  /** Seções redesenhadas sozinhas, para não apagar o que está sendo digitado em outra parte do modal. */
  const SECTIONS = {
    title: () => taskTitle(), choose: () => chooseSection(), fields: () => fieldsSection(), custom: () => customSection(), links: () => linksSection(),
    description: () => richSection('description'), requirements: () => richSection('requirements'), checklist: () => checklistSection(),
    time: () => timeSection(), attachments: () => attachmentsSection(), composer: () => composerSection(), history: () => historySection(), quick: () => quickSection(),
    fieldsToggle: () => fieldsToggleSection(), tracked: () => trackedField(),
  };
  /** Comentários e histórico formam um só feed na coluna da direita (como no ClickUp). */
  const SECTION_ALIASES = {comments:'history'};
  /** Seções que, vazias, viram atalho no bloco "quick" abaixo da descrição. */
  const QUICK_SECTIONS = ['requirements', 'checklist', 'time', 'attachments'];

  function refreshSection(name) {
    if (mode !== 'task' || !ts.task) return;
    name = SECTION_ALIASES[name] || name;
    const modal = el('item-modal');
    const node = modal.querySelector(`[data-task-section="${name}"]`);
    if (!node) return;
    const feed = name === 'history' ? modal.querySelector('.td-feed') : null;
    const atBottom = feed ? feed.scrollHeight - feed.scrollTop - feed.clientHeight < 40 : false;
    const fromBottom = feed ? feed.scrollHeight - feed.scrollTop : 0;
    const top = feed ? feed.scrollTop : 0;
    node.outerHTML = SECTIONS[name]();
    if (feed) {
      const fresh = modal.querySelector('.td-feed');
      // No fim do feed, continua no fim (o mais novo); ao carregar os antigos no topo, mantém o que estava à vista.
      if (fresh) fresh.scrollTop = atBottom ? fresh.scrollHeight : ts.feedKeepBottom ? fresh.scrollHeight - fromBottom : top;
    }
    if (QUICK_SECTIONS.includes(name)) refreshSection('quick');
    if (name === 'time') refreshSection('tracked');
  }

  function scrollFeedToEnd() {
    const feed = el('item-modal').querySelector('.td-feed');
    if (feed) feed.scrollTop = feed.scrollHeight;
  }

  function refreshSections(names) { names.forEach(refreshSection); }

  function focusEditor() {
    el('item-modal').querySelector('[data-task-editor] input:not([type=checkbox]):not([type=search]), [data-task-editor] select, [data-check-edit] input, [data-comment-form] textarea')?.focus();
  }

  function renderTask() {
    const task = ts.task;
    el('item-modal').innerHTML = `<div class="td-head">
        <div class="td-crumbs">Metrics <span>›</span> ${escape(task ? task.boardLabel : 'Task')} <span>›</span> <code>#${escape(ts.id)}</code>${task?.archivedAt ? ' <span class="td-tag">Arquivada</span>' : ''}${ts.deleted ? ' <span class="td-tag danger">Excluída</span>' : ''}</div>
        <div class="td-head-actions">${task ? taskActions() : ''}<button type="button" class="kpi-modal-close" aria-label="Fechar" data-close>✕</button></div>
      </div>
      <div class="td-body">
        <div class="td-main">${task ? taskMain() : `<h2 class="td-title">Task #${escape(ts.id)}</h2><div class="td-message ${ts.error ? 'error' : ''}" id="td-message">${escape(ts.error || 'Carregando a task...')}</div>`}</div>
        <aside class="td-activity">${task ? `${historySection()}${composerSection()}` : '<div class="td-feed-note">Carregando comentários e histórico...</div>'}</aside>
      </div>`;
    requestAnimationFrame(scrollFeedToEnd);
  }

  /** Ações da task no topo do modal, só as que a pessoa pode fazer (objeto `can` calculado pela TaskPolicy). */
  function taskActions() {
    const task = ts.task;
    const can = task.can || {};
    const button = (action, label, extra = '', title = '') => `<button type="button" class="td-btn ${extra}" data-task-action="${action}" ${title ? `title="${title}"` : ''} ${ts.busy ? 'disabled' : ''}>${label}</button>`;
    if (ts.deleted) return can.delete ? button('restore', 'Restaurar', 'td-btn-primary') : '';
    const actions = [];
    if (!task.archivedAt) {
      if (can.approve) actions.push(button('approve', 'Aprovar', 'td-btn-primary', 'Aprova a demanda e cria o item no Backlog'));
      if (can.reject) actions.push(button('reject', 'Recusar', '', 'Recusa a demanda; o motivo vira comentário'));
      if (can.plan) actions.push(button('plan', 'Planejar na sprint', 'td-btn-primary', 'Cria em Tarefas a task da sprint escolhida'));
      if (can.generate && !can.approve && !can.plan) actions.push(button('generate', 'Gerar task', '', 'Gera em Tarefas a task que vai executar esta demanda'));
    }
    if (can.move && task.moveTargets?.length) {
      actions.push(`<details class="td-status-picker td-move-picker"><summary class="td-btn" title="Levar a task para outro quadro">Mover para <span class="td-caret">▾</span></summary>
        <div class="td-status-menu td-menu-right" role="menu">${task.moveTargets.map(board => `<button type="button" role="menuitem" data-task-move="${escape(board.value)}">${escape(board.label)}</button>`).join('')}</div></details>`);
    }
    const more = [];
    if (can.generate && (can.approve || can.plan) && !task.archivedAt) more.push(['generate', 'Gerar task em Tarefas']);
    if (can.duplicate) more.push(['duplicate', 'Duplicar']);
    if (can.archive) more.push([task.archivedAt ? 'unarchive' : 'archive', task.archivedAt ? 'Desarquivar' : 'Arquivar']);
    if (can.delete) more.push(['delete', 'Excluir']);
    if (more.length) {
      actions.push(`<details class="td-status-picker td-move-picker"><summary class="td-btn" title="Mais ações">⋯</summary>
        <div class="td-status-menu td-menu-right" role="menu">${more.map(([action, label]) => `<button type="button" role="menuitem" class="${action === 'delete' ? 'td-danger' : ''}" data-task-action="${action}">${label}</button>`).join('')}</div></details>`);
    }
    return actions.join('');
  }

  function taskMain() {
    const task = ts.task;
    const requester = task.requester ? [task.requester.name, task.requester.email].filter(Boolean).join(' · ') : '';
    return `<div class="td-kind">${icon('status')}${escape(task.boardLabel || 'Task')}</div>
      ${taskTitle()}
      <div class="td-meta-line">Criada por ${escape(task.createdBy?.name || '—')} em ${dateTime(task.createdAt)} · Atualizada em ${dateTime(task.updatedAt)}${requester ? ` · Solicitante: ${escape(requester)}` : ''}</div>
      <div class="td-message" id="td-message" aria-live="polite"></div>
      ${ts.deleted ? '<div class="td-message error">Esta task foi excluída. Quem tem permissão pode restaurá-la pelo botão “Restaurar”.</div>' : ''}
      ${chooseSection()}
      ${fieldsSection()}
      ${customSection()}
      ${fieldsToggleSection()}
      ${richSection('description')}
      ${linksSection()}
      ${richSection('requirements')}
      ${checklistSection()}
      ${timeSection()}
      ${attachmentsSection()}
      ${quickSection()}`;
  }

  /**
   * Atalhos para o que ainda está vazio, como no rodapé do ClickUp ("Criar checklist", "Anexar arquivo"...):
   * a seção correspondente só aparece inteira quando tem conteúdo ou quando a pessoa clica no atalho.
   */
  function quickSection() {
    if (!canEditTask()) return '<div data-task-section="quick"></div>';
    const links = [];
    const button = (key, iconName, label) => `<button type="button" class="td-quick-link" data-task-quick="${key}">${icon(iconName)}${label}</button>`;
    if (!ts.task.requirements && ts.richEditing !== 'requirements') links.push(button('requirements', 'doc', 'Adicionar requisitos'));
    if (ts.checklist && !ts.checklist.length && !ts.quickOpen?.checklist) links.push(button('checklist', 'list', 'Criar checklist'));
    if (ts.attachments && !ts.attachments.length) {
      links.push(`<label class="td-quick-link" data-task-drop>${icon('clip')}${ts.uploading ? escape(ts.uploading) : 'Anexar arquivo'}<input type="file" multiple hidden data-task-attach ${ts.uploading ? 'disabled' : ''}></label>`);
    }
    return `<div class="td-quick" data-task-section="quick">${links.join('')}</div>`;
  }

  /** Seção vazia que fica escondida atrás de um atalho do bloco "quick" (só para quem pode editar). */
  const hiddenUntilQuick = (key, empty) => empty && canEditTask() && !ts.quickOpen?.[key];

  function taskTitle() {
    const name = ts.task.name;
    if (!canEditTask()) return `<h2 class="td-title" data-task-section="title">${escape(name)}</h2>`;
    if (ts.editing === 'name') {
      return `<form class="td-editor td-title-editor" data-task-section="title" data-task-editor="name"><input class="td-input td-title-input" name="v" value="${escape(name)}" maxlength="500" aria-label="Nome da task">${taskEditButtons(false)}</form>`;
    }
    return `<h2 class="td-title td-editable" data-task-section="title" data-task-edit="name" role="button" tabindex="0" title="Clique para renomear">${escape(name)}<span class="td-edit-icon" aria-hidden="true">✎</span></h2>`;
  }

  const taskEditButtons = (clear = true) => `<div class="td-editor-actions">
      <button type="submit" class="td-send" ${ts.saving ? 'disabled' : ''}>${ts.saving ? 'Salvando...' : 'Salvar'}</button>
      <button type="button" class="td-link-btn" data-task-cancel ${ts.saving ? 'disabled' : ''}>Cancelar</button>
      ${clear ? `<button type="button" class="td-link-btn td-clear" data-task-clear ${ts.saving ? 'disabled' : ''}>Limpar campo</button>` : ''}
    </div>`;

  /**
   * Escolha que uma ação pede antes de seguir: o status no quadro de destino (mover para um quadro onde o status atual
   * não existe) ou a sprint (planejar o item do Backlog).
   */
  function chooseSection() {
    const choosing = ts.choosing;
    if (!choosing) return '<div data-task-section="choose"></div>';
    const intro = choosing.kind === 'move'
      ? `O status “${escape(ts.task.status || 'vazio')}” não existe em ${escape(BOARD_LABELS[choosing.board] || choosing.board)}. Escolha o status da task lá:`
      : 'Em qual sprint a task vai ser feita?';
    const buttons = choosing.kind === 'move'
      ? choosing.statuses.map(option => `<button type="button" class="td-choose-option" data-choose="${escape(option.label)}"><span class="td-dot" style="background:${escape(option.color || '#94a3b8')}"></span>${escape(option.label)}</button>`)
      : choosing.sprints.map(sprint => `<button type="button" class="td-choose-option" data-choose="${escape(sprint.id)}">${escape(sprintLabel(sprint))}${sprint.isCurrent ? ' · atual' : ''}</button>`);
    return `<div class="td-choose-box" data-task-section="choose">
        <div>${intro}</div>
        <div class="td-choose-options">${buttons.join('') || '<span class="td-empty">Nenhuma sprint aberta. Crie uma na tela Quadros.</span>'}
          <button type="button" class="td-link-btn" data-choose-cancel>Cancelar</button></div>
      </div>`;
  }

  function taskFieldValue(field) {
    const task = ts.task;
    const text = value => `<span class="td-text">${escape(value)}</span>`;
    switch (field.kind) {
      case 'option': return pill(task[field.prop], optionColor(field.key, task[field.prop]));
      case 'users': return task.assignees.length ? `<span class="td-people">${task.assignees.map(user => `<span class="td-person">${avatar(user.name)}${escape(user.name)}</span>`).join('')}</span>` : emptyValueHtml;
      case 'sprints': return task.sprints.length ? text(task.sprints.map(sprintLabel).join(', ')) : emptyValueHtml;
      case 'epic': return task.epic ? text(task.epic.name) : emptyValueHtml;
      case 'number': return task[field.prop] === null ? emptyValueHtml : text(`${Number(task[field.prop]).toLocaleString('pt-BR', {maximumFractionDigits:2})} h`);
      case 'date': return task[field.prop] ? text(brDate(task[field.prop])) : emptyValueHtml;
      default: return task[field.prop] ? text(task[field.prop]) : emptyValueHtml;
    }
  }

  function optionPicker(field) {
    const current = ts.task[field.prop];
    return `<details class="td-status-picker">
        <summary title="Alterar ${escape(field.label.toLowerCase())}">${pill(current, optionColor(field.key, current))}<span class="td-caret">▾</span></summary>
        <div class="td-status-menu" role="listbox" aria-label="${escape(field.label)}">${optionsFor(field.key).map(option => `<button type="button" role="option" data-task-pick="${field.key}" data-value="${escape(option.label)}" aria-selected="${option.label === current}" ${ts.saving ? 'disabled' : ''}>
          <span class="td-dot" style="background:${escape(option.color || '#94a3b8')}"></span>${escape(option.label)}${option.label === current ? ' <span class="td-check">✓</span>' : ''}</button>`).join('')}
          ${current && !(field.key === 'planned' && ts.task.sprints.length) ? `<button type="button" role="option" data-task-pick="${field.key}" data-value="" ${ts.saving ? 'disabled' : ''}><span class="td-dot"></span>Limpar</button>` : ''}
        </div>
      </details>`;
  }

  function taskEditor(field) {
    const task = ts.task;
    const loading = '<div class="td-editor"><span class="td-empty">Carregando opções...</span><div class="td-editor-actions"><button type="button" class="td-link-btn" data-task-cancel>Fechar</button></div></div>';
    let body;
    switch (field.kind) {
      case 'users':
        if (ts.people === null) return loading;
        body = checklist(ts.people.map(user => ({value:String(user.id), label:user.name})), task.assignees.map(user => String(user.id)));
        break;
      case 'sprints':
        if (ts.sprints === null) return loading;
        body = checklist(ts.sprints.map(sprint => ({value:String(sprint.id), label:`${sprintLabel(sprint)}${sprint.completedAt ? ' (encerrada)' : ''}`})), task.sprints.map(sprint => String(sprint.id)));
        break;
      case 'epic': {
        if (ts.epics === null) return loading;
        const epics = [...ts.epics];
        if (task.epic && !epics.some(epic => epic.id === task.epic.id)) epics.unshift(task.epic);
        body = `<select class="td-input" name="v" aria-label="Épico"><option value="">Sem épico</option>${epics.map(epic => `<option value="${escape(epic.id)}" ${epic.id === task.epic?.id ? 'selected' : ''}>${escape(epic.name)}</option>`).join('')}</select>`;
        break;
      }
      case 'number':
        body = `<input class="td-input" type="text" inputmode="decimal" name="v" value="${task[field.prop] === null ? '' : escape(String(task[field.prop]).replace('.', ','))}" aria-label="${escape(field.label)}">`;
        break;
      case 'date':
        body = `<input class="td-input" type="date" name="v" value="${escape(task[field.prop] || '')}" aria-label="${escape(field.label)}">`;
        break;
      default:
        body = `<input class="td-input" type="text" name="v" maxlength="${field.kind === 'option' ? 80 : 255}" value="${escape(task[field.prop] || '')}" aria-label="${escape(field.label)}">`;
    }
    return `<form class="td-editor" data-task-editor="${field.key}">${body}${taskEditButtons()}</form>`;
  }

  function taskField(field) {
    const task = ts.task;
    const can = canEditTask();
    let body;
    if (field.kind === 'flag') {
      body = `<label class="td-check-field"><input type="checkbox" data-task-flag="${field.key}" ${task[field.prop] ? 'checked' : ''} ${!can || ts.saving ? 'disabled' : ''}> ${task[field.prop] ? 'Sim' : 'Não'}</label>`;
    } else if (!can || (field.kind === 'option' && ts.options === null)) {
      body = taskFieldValue(field);
    } else if (field.kind === 'option' && optionsFor(field.key).length) {
      body = optionPicker(field);
    } else if (ts.editing === field.key) {
      body = taskEditor(field);
    } else {
      body = `<div class="td-editable" data-task-edit="${field.key}" role="button" tabindex="0" title="Clique para alterar">${taskFieldValue(field)}<span class="td-edit-icon" aria-hidden="true">✎</span></div>`;
    }
    return `<div class="td-field">${fieldLabel(field.label, FIELD_ICONS[field.key])}<div class="td-field-value">${body}</div></div>`;
  }

  /* ---- Outros campos: colunas personalizadas do quadro (columns de /api/task-field-options; valor em task.custom[key]) ---- */

  const CUSTOM_PREFIX = 'custom:';
  const isCustomKey = key => String(key || '').startsWith(CUSTOM_PREFIX);
  /** Colunas personalizadas visíveis do quadro da task, como campos do modal. */
  const customFields = () => (ts.columns || []).filter(column => !column.system && !column.hidden)
    .map(column => ({key:column.key, label:column.label, kind:'custom', type:column.type, options:column.options || [], customKey:column.customKey}));
  const customField = key => customFields().find(field => field.key === key);
  const customValueOf = field => (ts.task.custom || {})[field.customKey] ?? null;
  const personName = id => (ts.people || []).find(user => user.id === Number(id))?.name || `Pessoa #${id}`;

  function customValueHtml(field) {
    const value = customValueOf(field);
    const text = content => `<span class="td-text">${escape(content)}</span>`;
    if (value === null || value === '' || (Array.isArray(value) && !value.length)) return emptyValueHtml;
    switch (field.type) {
      case 'status': return pill(value, field.options.find(option => option.label === value)?.color);
      case 'tags': return value.map(label => pill(label, field.options.find(option => option.label === label)?.color)).join(' ');
      case 'people': return `<span class="td-people">${value.map(id => `<span class="td-person">${avatar(personName(id))}${escape(personName(id))}</span>`).join('')}</span>`;
      case 'number': return text(Number(value).toLocaleString('pt-BR', {maximumFractionDigits:4}));
      case 'date': return text(brDate(value));
      case 'timeline': return text(`${brDate(value.from)} – ${brDate(value.to)}`);
      case 'link': return `<a href="${escape(value)}" target="_blank" rel="noopener">${escape(value)}</a>`;
      case 'email': return `<a href="mailto:${escape(value)}">${escape(value)}</a>`;
      case 'long_text': return `<span class="td-text">${escape(value).replace(/\n/g, '<br>')}</span>`;
      default: return text(value);
    }
  }

  function customEditor(field) {
    const value = customValueOf(field);
    const input = (type, extra = '') => `<input class="td-input" type="${type}" name="v" value="${escape(value ?? '')}" aria-label="${escape(field.label)}" ${extra}>`;
    let body;
    switch (field.type) {
      case 'long_text': body = `<textarea class="td-input" name="v" rows="4" maxlength="100000" aria-label="${escape(field.label)}">${escape(value ?? '')}</textarea>`; break;
      case 'number': body = `<input class="td-input" type="text" inputmode="decimal" name="v" value="${value === null ? '' : escape(String(value).replace('.', ','))}" aria-label="${escape(field.label)}">`; break;
      case 'date': body = input('date'); break;
      case 'link': body = input('url', 'placeholder="https://"'); break;
      case 'email': body = input('email'); break;
      case 'phone': body = input('tel'); break;
      case 'tags': body = checklist(field.options.map(option => ({value:option.label, label:option.label})), value || []); break;
      case 'people':
        if (ts.people === null) return '<div class="td-editor"><span class="td-empty">Carregando pessoas...</span></div>';
        body = checklist(ts.people.map(user => ({value:String(user.id), label:user.name})), (value || []).map(String));
        break;
      case 'timeline':
        body = `<input class="td-input" type="date" name="from" value="${escape(value?.from || '')}" aria-label="${escape(field.label)}: início"> <input class="td-input" type="date" name="to" value="${escape(value?.to || '')}" aria-label="${escape(field.label)}: fim">`;
        break;
      default: body = input('text', 'maxlength="2000"');
    }
    return `<form class="td-editor" data-task-editor="${escape(field.key)}">${body}${taskEditButtons()}</form>`;
  }

  function customPicker(field) {
    const current = customValueOf(field);
    return `<details class="td-status-picker">
        <summary title="Alterar ${escape(field.label.toLowerCase())}">${pill(current, field.options.find(option => option.label === current)?.color)}<span class="td-caret">▾</span></summary>
        <div class="td-status-menu" role="listbox" aria-label="${escape(field.label)}">${field.options.map(option => `<button type="button" role="option" data-task-pick="${escape(field.key)}" data-value="${escape(option.label)}" aria-selected="${option.label === current}" ${ts.saving ? 'disabled' : ''}>
          <span class="td-dot" style="background:${escape(option.color || '#94a3b8')}"></span>${escape(option.label)}${option.label === current ? ' <span class="td-check">✓</span>' : ''}</button>`).join('')}
          ${current ? `<button type="button" role="option" data-task-pick="${escape(field.key)}" data-value="" ${ts.saving ? 'disabled' : ''}><span class="td-dot"></span>Limpar</button>` : ''}
        </div>
      </details>`;
  }

  function customFieldHtml(field) {
    const can = canEditTask();
    const value = customValueOf(field);
    let body;
    if (field.type === 'checkbox') {
      body = `<label class="td-check-field"><input type="checkbox" data-task-flag="${escape(field.key)}" ${value ? 'checked' : ''} ${!can || ts.saving ? 'disabled' : ''}> ${value ? 'Sim' : 'Não'}</label>`;
    } else if (!can) {
      body = customValueHtml(field);
    } else if (field.type === 'status') {
      body = customPicker(field);
    } else if (ts.editing === field.key) {
      body = customEditor(field);
    } else {
      body = `<div class="td-editable" data-task-edit="${escape(field.key)}" role="button" tabindex="0" title="Clique para alterar">${customValueHtml(field)}<span class="td-edit-icon" aria-hidden="true">✎</span></div>`;
    }
    return `<div class="td-field">${fieldLabel(field.label, CUSTOM_ICONS[field.type])}<div class="td-field-value">${body}</div></div>`;
  }

  function customSection() {
    const fields = customFields();
    if (!fields.length) return '<section data-task-section="custom" hidden></section>';
    return `<section class="td-section td-custom-fields" data-task-section="custom" ${showAllFields() ? '' : 'hidden'}><div class="td-section-title">Campos personalizados</div>
        <div class="td-fields">${fields.map(customFieldHtml).join('')}</div></section>`;
  }

  /** Valor digitado no editor de uma coluna personalizada, no formato que o PATCH espera. */
  function collectCustom(form, field) {
    if (field.type === 'tags') return [...form.querySelectorAll('input[name="v"]:checked')].map(input => input.value);
    if (field.type === 'people') return [...form.querySelectorAll('input[name="v"]:checked')].map(input => Number(input.value));
    if (field.type === 'timeline') {
      const from = form.elements.from.value;
      const to = form.elements.to.value;
      return from || to ? {from, to} : null;
    }
    const raw = String(form.elements.v.value).trim();
    if (raw === '') return null;
    if (field.type === 'number') return Number(raw.replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.'));
    return raw;
  }

  const saveCustom = (field, value) => saveTask({custom:{[field.customKey]: value}}, field.label);

  /**
   * Campos à vista, como no ClickUp, em três linhas: Status, Responsáveis e Prioridade; Sprints, Tipo e Planejada;
   * Tempo estimado e Tempo rastreado (com o cronômetro). O resto fica atrás de "Mostrar outros campos", para a tela
   * não ficar poluída; os campos escondidos continuam no DOM (com `hidden`), prontos para abrir na hora.
   */
  const PRIMARY_FIELDS = ['status', 'assignees', 'priority', 'sprints', 'type', 'planned', 'estimate_hours', 'tracked'];
  const SHOW_ALL_KEY = 'metrics.taskDetail.showAllFields';
  const showAllFields = () => localStorage.getItem(SHOW_ALL_KEY) === '1';

  /** Nas linhas principais o valor já mostra a unidade (1 h): o rótulo sai sem o (h), para caber sem cortar. */
  const primaryField = key => { const field = TASK_FIELDS.find(entry => entry.key === key); return {...field, label:field.label.replace(/ \(h\)$/, '')}; };

  function fieldsSection() {
    const historical = ts.task.historicalAssignees || [];
    const primary = PRIMARY_FIELDS.map(key => (key === 'tracked' ? trackedField() : taskField(primaryField(key)))).join('');
    const others = TASK_FIELDS.filter(field => !PRIMARY_FIELDS.includes(field.key)).map(taskField).join('');
    return `<section class="td-fields-block" data-task-section="fields">
        <div class="td-fields td-fields-primary">${primary}</div>
        <div class="td-fields td-fields-primary td-fields-other" ${showAllFields() ? '' : 'hidden'}>${others}
          ${historical.length ? `<div class="td-field">${fieldLabel('Responsáveis no Monday', 'users')}
            <div class="td-field-value">${escape(historical.join(', '))}</div></div>` : ''}
        </div>
      </section>`;
  }

  /** Botão que mostra ou esconde os campos fora das três linhas principais (preferência guardada no navegador). */
  function fieldsToggleSection() {
    const open = showAllFields();
    return `<div class="td-fields-toggle-row" data-task-section="fieldsToggle"><button type="button" class="td-quick-link td-fields-toggle" data-fields-toggle aria-expanded="${open}">
        <span class="td-caret-icon ${open ? 'open' : ''}" aria-hidden="true">›</span>${open ? 'Ocultar outros campos' : 'Mostrar outros campos'}</button></div>`;
  }

  function toggleAllFields() {
    localStorage.setItem(SHOW_ALL_KEY, showAllFields() ? '0' : '1');
    refreshSections(['fields', 'custom', 'fieldsToggle']);
  }

  /**
   * Tempo rastreado: o total dos lançamentos com o botão do cronômetro (o mesmo da célula do quadro) e um botão para
   * ver ou lançar tempo à mão. Fica numa seção própria para atualizar sem redesenhar os outros campos.
   */
  function trackedField() {
    const time = ts.time;
    const cells = window.BoardCells;
    const can = canEditTask();
    let body;
    if (time === null) {
      body = `<span class="td-empty">${ts.timeError ? 'Indisponível' : 'Carregando...'}</span>`;
    } else {
      const tracking = {seconds:time.totalSeconds, runningSince:time.runningSince};
      const total = cells ? cells.timerHtml(tracking, can && !ts.timeBusy) : escape(`${Math.round(time.totalSeconds / 60)}m`);
      const entries = time.entries.length;
      body = `<span class="td-tracked">${total}<button type="button" class="td-tracked-list" data-task-quick="time" aria-expanded="${Boolean(ts.quickOpen?.time)}" title="${entries} ${entries === 1 ? 'lançamento' : 'lançamentos'}${can ? ' · lançar tempo à mão' : ''}" aria-label="Lançamentos de tempo (${entries})">${icon('list')}${entries || (can ? '+' : '0')}</button></span>
        ${ts.quickOpen?.time ? timePopover() : ''}`;
    }
    return `<div class="td-field" data-task-section="tracked">${fieldLabel('Tempo rastreado', 'timer')}<div class="td-field-value td-tracked-cell">${body}</div></div>`;
  }

  /**
   * Painel pequeno ancorado no "Tempo rastreado": iniciar ou parar o cronômetro, lançar tempo à mão e ver os
   * lançamentos, sem sair do lugar. Fecha no ✕, no Esc ou clicando fora.
   */
  function timePopover() {
    const time = ts.time;
    const can = canEditTask();
    const cells = window.BoardCells;
    const duration = seconds => (cells ? cells.formatDuration(seconds) : `${Math.round(seconds / 60)}m`) || '0m';
    const running = Boolean(time.runningSince);
    const timer = can ? `<div class="td-time-pop-timer ${running ? 'running' : ''}">
        ${cells ? cells.timerHtml({seconds:time.totalSeconds, runningSince:time.runningSince}, !ts.timeBusy) : ''}
        <button type="button" class="td-link-btn" data-bc-timer="${running ? 'stop' : 'start'}" ${ts.timeBusy ? 'disabled' : ''}>${running ? 'Parar cronômetro' : 'Iniciar cronômetro'}</button>
      </div>` : '';
    const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    const form = can ? `<form class="td-time-pop-form" data-time-add>
        <div class="td-time-pop-row">
          <input class="td-input" name="duration" placeholder="Duração (1h30, 45m)" aria-label="Duração" required>
          <input class="td-input" type="date" name="date" value="${today}" max="${today}" aria-label="Data" required>
        </div>
        <div class="td-time-pop-row">
          <input class="td-input" name="note" maxlength="255" placeholder="Observação (opcional)" aria-label="Observação">
          <button type="submit" class="td-send" ${ts.timeBusy ? 'disabled' : ''}>Lançar</button>
        </div>
      </form>` : '';
    const row = entry => `<div class="td-time-pop-entry">
        ${avatar(entry.user?.name || '?', 'sm')}
        <div><b>${entry.running ? 'rodando' : escape(duration(entry.seconds))}</b><small>${escape(entry.user?.name || '—')} · ${dateTime(entry.startedAt)}</small>${entry.note ? `<span title="${escape(entry.note)}">${escape(entry.note)}</span>` : ''}</div>
        ${entry.mine && can ? `<button type="button" data-time-delete="${entry.id}" title="Excluir lançamento" aria-label="Excluir lançamento" ${ts.timeBusy ? 'disabled' : ''}>✕</button>` : ''}
      </div>`;
    return `<div class="td-time-pop" role="dialog" aria-label="Tempo rastreado">
        <div class="td-time-pop-head"><b>Tempo rastreado</b><span class="td-count">${escape(duration(time.totalSeconds))}</span>
          <button type="button" class="td-time-pop-close" data-task-quick="time" aria-label="Fechar">✕</button></div>
        ${timer}${form}
        <div class="td-time-pop-label">Lançamentos</div>
        <div class="td-time-pop-list">${time.entries.map(row).join('') || '<div class="td-empty">Nenhum tempo lançado.</div>'}</div>
        <small class="td-hint">O cronômetro e os lançamentos somam no “Tempo real”.</small>
      </div>`;
  }

  /** Referência a outra task (demanda de origem ou derivada): abre no próprio modal. */
  function taskReference(reference) {
    return `<div class="td-task-ref"><button type="button" class="td-card-link" data-task-detail="${escape(reference.id)}">#${escape(reference.id)} ${escape(reference.name)}</button>
      <small>${escape(BOARD_LABELS[reference.board] || reference.board)}${reference.status ? ` · ${escape(reference.status)}` : ''}</small></div>`;
  }

  function linksSection() {
    const task = ts.task;
    const derived = task.derived || [];
    if (!task.demand && !task.demandId && !derived.length) return '<div data-task-section="links"></div>';
    const row = (label, content) => `<div class="td-field"><div class="td-field-label">${label}</div><div class="td-field-value">${content}</div></div>`;
    return `<section class="td-section" data-task-section="links"><div class="td-section-title">Vínculos</div>
        <div class="td-fields td-fields-single">
          ${task.demand ? row('Demanda de origem', taskReference(task.demand)) : task.demandId ? row('Demanda de origem', `<span class="td-empty">#${escape(task.demandId)} (sem acesso a este quadro)</span>`) : ''}
          ${derived.length ? row(`Tasks geradas <span class="td-count">${derived.length}</span>`, derived.map(taskReference).join('')) : ''}
        </div>
      </section>`;
  }

  function richSection(key) {
    const value = ts.task[key];
    const editing = ts.richEditing === key;
    if (!value && !editing && (!canEditTask() || key !== 'description')) return `<div data-task-section="${key}"></div>`;
    const content = editing ? richEditor(key) : value ? `<div class="td-description td-rich">${richHtml(value)}</div>`
      : `<button type="button" class="td-description-empty" data-task-rich="${key}">Adicionar descrição, critérios de aceite ou links...</button>`;
    return `<section class="td-section" data-task-section="${key}"><div class="td-section-title">${RICH_FIELDS[key]}
        ${canEditTask() && !editing && value ? `<button type="button" class="td-link-btn td-section-edit" data-task-rich="${key}">✎ Editar</button>` : ''}</div>
      ${content}</section>`;
  }

  function richEditor(key) {
    return `<div class="td-editor" data-rich-form="${key}">
        <div class="td-rich-toolbar" role="toolbar" aria-label="Formatação">${RICH_TOOLS.map(([command, label, title]) => `<button type="button" data-rich-command="${command}" title="${title}" aria-label="${title}">${label}</button>`).join('')}</div>
        <div class="td-input td-rich td-rich-editor" contenteditable="true" role="textbox" aria-multiline="true" aria-label="${RICH_FIELDS[key]}" data-rich-editor>${richHtml(ts.task[key])}</div>
        <div class="td-editor-actions">
          <button type="button" class="td-send" data-rich-save ${ts.saving ? 'disabled' : ''}>${ts.saving ? 'Salvando...' : 'Salvar'}</button>
          <button type="button" class="td-link-btn" data-rich-cancel ${ts.saving ? 'disabled' : ''}>Cancelar</button>
          <small class="td-hint">Ctrl+Enter salva</small>
        </div>
      </div>`;
  }

  function checklistRow(item, index, total, can) {
    const editing = ts.checklistEditing === item.id;
    const text = editing
      ? `<form class="td-check-edit" data-check-edit="${item.id}"><input class="td-input" name="body" maxlength="${MAX_CHECKLIST_BODY}" value="${escape(item.body)}" aria-label="Texto do item"><button type="submit" class="td-link-btn">Salvar</button><button type="button" class="td-link-btn" data-check-cancel>Cancelar</button></form>`
      : `<span class="td-subitem-name ${can ? 'td-check-text' : ''}" ${can ? `data-check-rename="${item.id}" role="button" tabindex="0" title="Clique para editar"` : ''}>${escape(item.body)}</span>`;
    return `<div class="td-subitem td-check-row ${item.done ? 'done' : ''}">
        <input type="checkbox" data-check-toggle="${item.id}" ${item.done ? 'checked' : ''} ${can ? '' : 'disabled'} aria-label="Concluído: ${escape(item.body)}">
        ${text}
        ${item.done && item.doneBy && !editing ? `<small class="td-check-who" title="${escape(dateTime(item.doneAt))}">${escape(item.doneBy.name)}</small>` : ''}
        ${can && !editing ? `<span class="td-check-tools">
          <button type="button" data-check-move="${item.id}" data-direction="-1" ${index === 0 ? 'disabled' : ''} title="Subir" aria-label="Subir item">↑</button>
          <button type="button" data-check-move="${item.id}" data-direction="1" ${index === total - 1 ? 'disabled' : ''} title="Descer" aria-label="Descer item">↓</button>
          <button type="button" data-check-delete="${item.id}" title="Excluir" aria-label="Excluir item">✕</button></span>` : ''}
      </div>`;
  }

  function checklistSection() {
    const items = ts.checklist;
    const can = canEditTask();
    if (items === null && !ts.checklistError) return '<div data-task-section="checklist"></div>';
    if (items === null) return `<section class="td-section" data-task-section="checklist"><div class="td-section-title">Checklist</div><div class="td-empty">${escape(ts.checklistError || 'Carregando checklist...')}</div></section>`;
    if (!items.length && (!can || hiddenUntilQuick('checklist', true))) return '<div data-task-section="checklist"></div>';
    const done = items.filter(item => item.done).length;
    return `<section class="td-section" data-task-section="checklist">
        <div class="td-section-title">Checklist ${items.length ? `<span class="td-count">${done}/${items.length}</span>` : ''}</div>
        ${items.length ? `<div class="td-progress"><span style="width:${Math.round(done / items.length * 100)}%"></span></div>
          <div class="td-subitems">${items.map((item, index) => checklistRow(item, index, items.length, can)).join('')}</div>` : ''}
        ${can ? `<form class="td-checklist-add" data-checklist-add><input class="td-input" name="body" maxlength="${MAX_CHECKLIST_BODY}" placeholder="Adicionar item ao checklist" aria-label="Novo item do checklist"><button type="submit" class="td-send">Adicionar</button></form>` : ''}
      </section>`;
  }

  /**
   * O rastreamento de tempo agora vive no painel do campo "Tempo rastreado" (timePopover). A seção fica vazia, só para
   * que recarregar o tempo continue redesenhando aquele campo.
   */
  function timeSection() {
    return '<div data-task-section="time"></div>';
  }

  function attachmentsSection() {
    const files = ts.attachments;
    const can = canEditTask();
    if (files === null && !ts.attachmentsError) return '<div data-task-section="attachments"></div>';
    if (files === null) return `<section class="td-section" data-task-section="attachments"><div class="td-section-title">Anexos</div><div class="td-empty">${escape(ts.attachmentsError || 'Carregando anexos...')}</div></section>`;
    if (!files.length) return '<div data-task-section="attachments"></div>';
    return `<section class="td-section" data-task-section="attachments">
        <div class="td-section-title">Anexos <span class="td-count">${files.length}</span></div>
        ${taskFileList(files, can)}
        ${can ? `<label class="td-drop td-drop-task" data-task-drop>
          <input type="file" multiple hidden data-task-attach ${ts.uploading ? 'disabled' : ''}>
          <span>${ts.uploading ? escape(ts.uploading) : 'Arraste arquivos aqui ou <u>clique para anexar</u> à task'}</span>
          <small>${fileSize(uploadLimit())} por arquivo · imagens grandes são reduzidas automaticamente</small>
        </label>` : ''}
      </section>`;
  }

  function taskComment(entry) {
    const editing = ts.commentEditing === entry.id;
    const actions = !editing && !ts.deleted && (entry.canEdit || entry.canDelete)
      ? `<div class="td-comment-actions">${entry.canEdit ? `<button type="button" class="td-link-btn" data-comment-edit="${entry.id}">Editar</button>` : ''}${entry.canDelete ? `<button type="button" class="td-link-btn td-danger" data-comment-delete="${entry.id}">Excluir</button>` : ''}</div>` : '';
    const body = editing
      ? `<form class="td-editor" data-comment-form="${entry.id}"><div class="td-mention-wrap"><textarea class="td-input" name="body" rows="4" maxlength="20000" data-mention aria-label="Editar comentário">${escape(entry.body)}</textarea><div class="td-mention-menu" data-mention-menu role="listbox" hidden></div></div>
          <div class="td-editor-actions"><button type="submit" class="td-send">Salvar</button><button type="button" class="td-link-btn" data-comment-cancel>Cancelar</button></div></form>`
      : `<div class="td-comment-text">${entry.body ? commentHtml(entry.body) : '<span class="td-empty">(sem texto)</span>'}</div>`;
    return `<div class="td-comment">
        <div class="td-comment-head">${avatar(entry.author.name, 'sm')}<b>${escape(entry.author.name)}</b><span title="${escape(dateTime(entry.createdAt))}">${timeOnly(entry.createdAt)}${entry.editedAt ? ' · editado' : ''}</span></div>
        ${body}
        ${entry.attachments?.length ? taskFileList(entry.attachments, false) : ''}
        ${actions}
      </div>`;
  }

  /** Novo comentário com @menções e anexos; mesmo visual (e as mesmas funções de anexo) do comentário nos cards do Monday. */
  function composerSection() {
    if (ts.deleted || !ts.task.can?.comment) {
      return `<div class="td-composer-locked" data-task-section="composer">${ts.deleted ? 'Task excluída: restaure-a para comentar.' : 'Você pode ver os comentários, mas não tem permissão para comentar nesta task.'}</div>`;
    }
    const retrying = Boolean(ts.pendingUpdateId);
    const busy = ts.sending || ts.preparing;
    return `<form class="td-composer td-composer-dock" data-task-section="composer" data-composer>
        <div class="td-composer-tabs"><span class="active">${retrying ? 'Anexos pendentes' : 'Comentário'}</span></div>
        ${retrying
          ? '<div class="td-composer-note">O comentário já foi publicado. Reenvie os anexos que falharam ou descarte-os.</div>'
          : `<div class="td-mention-wrap"><textarea name="text" rows="3" maxlength="20000" placeholder="Escreva um comentário. Digite @ para mencionar alguém (Ctrl+Enter envia)" data-mention ${busy ? 'disabled' : ''}>${escape(ts.draft)}</textarea><div class="td-mention-menu" data-mention-menu role="listbox" hidden></div></div>`}
        <div class="td-files" data-files>${renderFiles()}</div>
        <div class="td-composer-foot">
          <label class="td-drop td-drop-compact" data-drop title="Arraste arquivos, cole um print (Ctrl+V) ou clique. Até ${MAX_FILES} arquivos · ${escape(fileSize(uploadLimit()))} cada">
            <input type="file" multiple hidden data-file-input ${busy ? 'disabled' : ''}>${icon('clip')}<span>Anexar</span>
          </label>
          <span class="td-composer-msg ${ts.composerKind}" aria-live="polite">${escape(ts.composerMessage)}</span>
          ${retrying ? `<button type="button" class="td-link-btn" data-discard ${busy ? 'disabled' : ''}>Descartar</button>` : ''}
          <button type="submit" class="td-send" ${busy ? 'disabled' : ''}>${ts.sending ? 'Enviando...' : retrying ? 'Reenviar anexos' : 'Comentar'}</button>
        </div>
      </form>`;
  }

  function historyValue(event, value) {
    if (value === null || value === '') return 'vazio';
    if (isCustomKey(event.field)) {
      const type = (ts.columns || []).find(column => column.key === event.field)?.type;
      if (typeof value === 'boolean') return value ? 'Sim' : 'Não';
      if (type === 'people' && Array.isArray(value)) return value.map(personName).join(', ') || 'vazio';
      if (type === 'date' && typeof value === 'string') return brDate(value);
      if (Array.isArray(value)) return value.join(', ') || 'vazio';
      if (typeof value === 'object') return `${brDate(value.from || '')} – ${brDate(value.to || '')}`;
      return String(value);
    }
    if (event.field === 'board' || event.field === 'created') return BOARD_LABELS[value] || value;
    if (FLAG_FIELDS.includes(event.field)) return ['1', 'true'].includes(String(value)) ? 'Sim' : 'Não';
    return value;
  }

  function taskHistoryLine(event) {
    const who = event.user?.name || SOURCE_LABELS[event.source] || 'Metrics';
    let action;
    let change = '';
    if (TASK_EVENTS[event.field]) {
      action = TASK_EVENTS[event.field] + (event.field === 'created' && event.to ? ` em ${escape(historyValue(event, event.to))}` : '');
    } else if (event.field === 'comment') {
      action = event.to ? 'comentou' : 'excluiu um comentário';
    } else if (event.field === 'attachment') {
      action = event.to ? 'anexou um arquivo' : 'excluiu um anexo';
    } else if (event.field === 'archived_at') {
      action = event.to ? 'arquivou a task' : 'desarquivou a task';
    } else if (event.field === 'duplicated') {
      action = `duplicou a partir da #${escape(String(event.to))}`;
    } else if (event.field === 'flow' && event.toText) {
      action = `marcou como <b>${escape(event.toText)}</b>`;
    } else {
      const label = FIELD_LABELS[event.field] || TASK_FIELDS.find(field => field.key === event.field)?.label || event.label || event.field;
      action = `alterou <b>${escape(label)}</b>`;
      const text = (side) => event[side + 'Text'] ?? historyValue(event, event[side]);
      if (event.from || event.to) change = `<div class="td-change"><span class="from">${escape(text('from'))}</span> → <span class="to">${escape(text('to'))}</span></div>`;
    }
    return `<div class="td-history"><div class="td-history-text"><b>${escape(who)}</b> ${action}${change}</div><time title="${escape(dateTime(event.occurredAt))}">${timeOnly(event.occurredAt)}</time></div>`;
  }

  /**
   * Feed de atividade da direita, como no ClickUp: histórico e comentários juntos, do mais antigo ao mais novo, separados
   * por dia ("Hoje", "Ontem", "segunda-feira, 30 de outubro de 2023"). Com os comentários carregados, a linha "comentou"
   * do histórico sai, porque o próprio comentário já aparece no feed.
   */
  function historySection() {
    const list = ts.history || [];
    const comments = ts.comments || [];
    const more = ts.historyPage === 0 ? ts.historyTotal > list.length : ts.historyPage < ts.historyLastPage;
    const entries = [
      ...list.filter(event => !(ts.comments && event.field === 'comment' && event.to)).map(event => ({at:event.occurredAt, html:taskHistoryLine(event)})),
      ...comments.map(entry => ({at:entry.createdAt, html:taskComment(entry)})),
    ].sort((a, b) => new Date(a.at) - new Date(b.at));
    let lastDay = '';
    const feed = entries.map(entry => {
      const day = dayKey(entry.at);
      const separator = day !== lastDay ? `<div class="td-day"><span>${escape(dayLabel(entry.at))}</span></div>` : '';
      lastDay = day;
      return separator + entry.html;
    }).join('');
    return `<div class="td-history-box" data-task-section="history">
        <div class="td-activity-head">${icon('chat')}Atividade${ts.comments ? ` <span class="td-count" title="Comentários">${comments.length} ${comments.length === 1 ? 'comentário' : 'comentários'}</span>` : ''}</div>
        <div class="td-feed">
          ${more ? `<button type="button" class="td-link-btn td-more" data-history-more ${ts.historyLoading ? 'disabled' : ''}>${ts.historyLoading ? 'Carregando...' : 'Ver atividades anteriores'}</button>` : ''}
          ${feed || '<div class="td-feed-note">Nenhuma atividade registrada.</div>'}
          ${ts.comments === null ? `<div class="td-feed-note">${escape(ts.commentsError ? `Comentários indisponíveis: ${ts.commentsError}` : 'Carregando comentários...')}</div>` : ''}
          ${ts.historyError ? `<div class="td-feed-note">${escape(`Histórico indisponível: ${ts.historyError}`)}</div>` : ''}
        </div>
      </div>`;
  }

  /* ---- Carregamento ---- */

  async function openTask(id) {
    const request = ++state.request;
    mode = 'task';
    resetTaskState(id);
    renderTask();
    showModal();
    setModalUrl('task', id);
    await loadTask(request);
    if (request === state.request && ts.task) loadTaskExtras(request);
  }

  async function loadTask(request) {
    try {
      const result = await taskRequest(taskApi());
      if (request !== state.request) return;
      setTask(result.task);
    } catch (error) {
      if (request !== state.request) return;
      ts.error = error.message;
    }
    renderTask();
  }

  /** Comentários, anexos, checklist e opções dos campos chegam em paralelo; cada um redesenha só a sua seção. */
  function loadTaskExtras(request) {
    reloadComments(request);
    reloadAttachments(request);
    taskRequest(taskApi('/checklist')).then(result => {
      if (request !== state.request) return;
      ts.checklist = result.items;
      refreshSection('checklist');
    }, error => {
      if (request !== state.request) return;
      ts.checklistError = error.message;
      refreshSection('checklist');
    });
    reloadTime(request);
    loadBoardData(request);
    sprintList().then(sprints => {
      if (request !== state.request) return;
      ts.sprints = sprints;
      if (ts.editing === 'sprints') refreshSection('fields');
    }, () => { if (request === state.request) ts.sprints = []; });
  }

  function loadBoardData(request) {
    const board = ts.task.board;
    const apply = data => {
      if (request !== state.request || ts.task?.board !== board) return;
      ts.options = data.fields || {};
      ts.columns = data.columns || [];
      ts.people = data.users || [];
      ts.epics = data.epics || [];
      // Um campo em digitação não é redesenhado (perderia o texto); as opções aparecem ao fechar o editor.
      if (!ts.editing || LIST_FIELDS.includes(ts.editing)) refreshSection('fields');
      if (!ts.editing) refreshSection('custom');
    };
    boardData(board).then(apply, () => apply({}));
  }

  function reloadComments(request) {
    const revision = ++ts.commentsRequest;
    return taskRequest(taskApi('/comments')).then(result => {
      if (request !== state.request || revision !== ts.commentsRequest) return;
      ts.comments = result.comments;
      ts.commentsError = '';
      refreshSection('comments');
    }, error => {
      if (request !== state.request || revision !== ts.commentsRequest) return;
      ts.commentsError = error.message;
      refreshSection('comments');
    });
  }

  function reloadAttachments(request) {
    return taskRequest(taskApi('/attachments')).then(result => {
      if (request !== state.request) return;
      ts.attachments = result.attachments;
      ts.attachmentsError = '';
      refreshSection('attachments');
    }, error => {
      if (request !== state.request) return;
      ts.attachmentsError = error.message;
      refreshSection('attachments');
    });
  }

  /** Histórico desde o mais recente (primeira página), depois de comentar, anexar ou mexer no checklist. */
  async function reloadHistory(request) {
    try {
      const result = await taskRequest(taskApi('/events?page=1'));
      if (request !== state.request) return;
      ts.history = result.events;
      ts.historyPage = 1;
      ts.historyLastPage = result.pagination.lastPage;
      ts.historyTotal = result.pagination.total;
      ts.historyError = '';
    } catch (error) {
      if (request !== state.request) return;
      ts.historyError = error.message;
    }
    refreshSection('history');
  }

  async function loadMoreHistory() {
    if (ts.historyLoading) return;
    const request = state.request;
    const page = ts.historyPage + 1;
    ts.historyLoading = true;
    refreshSection('history');
    try {
      const result = await taskRequest(taskApi(`/events?page=${page}`));
      if (request !== state.request) return;
      // A primeira página substitui o resumo que veio com a task (as 20 mais recentes).
      ts.history = page === 1 ? result.events : [...ts.history, ...result.events];
      ts.historyPage = page;
      ts.historyLastPage = result.pagination.lastPage;
      ts.historyTotal = result.pagination.total;
      ts.historyError = '';
    } catch (error) {
      if (request !== state.request) return;
      ts.historyError = error.message;
    }
    ts.historyLoading = false;
    ts.feedKeepBottom = true;
    refreshSection('history');
    ts.feedKeepBottom = false;
  }

  /* ---- Edição dos campos e da descrição ---- */

  function startTaskEdit(key) {
    if (ts.saving || !canEditTask()) return;
    ts.editing = key;
    refreshSections(['title', 'fields', 'custom']);
    focusEditor();
  }

  function cancelTaskEdit() {
    ts.editing = null;
    refreshSections(['title', 'fields', 'custom']);
  }

  /** Grava campos da task (PATCH) e mostra a task como o servidor guardou, com o histórico atualizado. */
  async function saveTask(patch, label) {
    if (ts.saving) return;
    const request = state.request;
    ts.saving = true;
    const controls = [...el('item-modal').querySelectorAll('[data-task-editor] button, [data-task-editor] input, [data-task-editor] select, [data-task-flag], [data-rich-form] button, [data-task-pick]')];
    controls.forEach(control => { control.disabled = true; });
    message(`Salvando “${label}”...`);
    try {
      const result = await taskRequest(taskApi(), 'PATCH', patch);
      if (request !== state.request) return;
      ts.saving = false;
      ts.editing = null;
      if (Object.keys(patch).some(key => key in RICH_FIELDS)) ts.richEditing = null;
      setTask(result.task);
      refreshSections(['title', 'fields', 'custom', 'links', ...(ts.richEditing ? [] : ['description', 'requirements']), 'history']);
      message(`“${label}” salvo.`, 'success');
      taskChanged();
    } catch (error) {
      if (request !== state.request) return;
      ts.saving = false;
      controls.forEach(control => { control.disabled = false; });
      message(error.message, 'error');
    }
  }

  function collectTaskField(form, field) {
    if (field.kind === 'users' || field.kind === 'sprints') return [...form.querySelectorAll('input[name="v"]:checked')].map(input => Number(input.value));
    const raw = String(form.elements.v.value).trim();
    if (raw === '') return null;
    if (field.kind === 'epic') return Number(raw);
    if (field.kind === 'number') return Number(raw.replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.'));
    return raw;
  }

  function submitTaskEditor(form) {
    const key = form.dataset.taskEditor;
    if (key === 'name') {
      const name = form.elements.v.value.trim();
      if (!name) { message('Informe o nome da task.', 'error'); return; }
      saveTask({name}, 'Nome');
      return;
    }
    if (isCustomKey(key)) {
      const custom = customField(key);
      if (!custom) return;
      const value = collectCustom(form, custom);
      if (custom.type === 'number' && value !== null && !Number.isFinite(value)) { message(`${custom.label}: informe um número.`, 'error'); return; }
      saveCustom(custom, value);
      return;
    }
    const field = TASK_FIELDS.find(entry => entry.key === key);
    if (!field) return;
    const value = collectTaskField(form, field);
    if (field.kind === 'number' && value !== null && !Number.isFinite(value)) { message(`${field.label}: informe um número.`, 'error'); return; }
    saveTask({[key]: value}, field.label);
  }

  function clearTaskField() {
    const custom = customField(ts.editing);
    if (custom) { saveCustom(custom, null); return; }
    const field = TASK_FIELDS.find(entry => entry.key === ts.editing);
    if (field) saveTask({[field.key]: ['users', 'sprints'].includes(field.kind) ? [] : null}, field.label);
  }

  function startRichEdit(key) {
    if (ts.saving || !canEditTask()) return;
    ts.richEditing = key;
    refreshSections(['description', 'requirements']);
    const editor = el('item-modal').querySelector('[data-rich-editor]');
    if (!editor) return;
    editor.focus();
    // Cursor no fim do texto.
    const range = document.createRange();
    range.selectNodeContents(editor);
    range.collapse(false);
    getSelection().removeAllRanges();
    getSelection().addRange(range);
  }

  function cancelRichEdit() {
    ts.richEditing = null;
    refreshSections(['description', 'requirements']);
  }

  /** Grava o HTML do editor; o servidor limpa (RichTextSanitizer) e a tela mostra a versão limpa que ele devolve. */
  function saveRich() {
    const key = ts.richEditing;
    const editor = el('item-modal').querySelector('[data-rich-editor]');
    if (!key || !editor) return;
    const empty = !editor.textContent.trim() && !editor.querySelector('img');
    saveTask({[key]: empty ? null : editor.innerHTML.trim()}, RICH_FIELDS[key]);
  }

  /** Barra do editor: negrito, itálico, listas, link e código, sem biblioteca (execCommand no contenteditable). */
  function richCommand(command) {
    const editor = el('item-modal').querySelector('[data-rich-editor]');
    if (!editor) return;
    const selection = getSelection();
    if (!selection.rangeCount || !editor.contains(selection.anchorNode)) {
      editor.focus();
      const range = document.createRange();
      range.selectNodeContents(editor);
      range.collapse(false);
      selection.removeAllRanges();
      selection.addRange(range);
    }
    if (command === 'link') {
      const saved = selection.getRangeAt(0).cloneRange();
      const url = (prompt('Endereço do link (https://...)', 'https://') || '').trim();
      if (!url || url === 'https://') return;
      if (!/^(https?:\/\/[^\s/?#]+\S*|mailto:\S+)$/i.test(url)) { message('Use um link que comece com http://, https:// ou mailto:.', 'error'); return; }
      editor.focus();
      selection.removeAllRanges();
      selection.addRange(saved);
      if (saved.collapsed) document.execCommand('insertHTML', false, `<a href="${escape(url)}">${escape(url)}</a>`);
      else document.execCommand('createLink', false, url);
      return;
    }
    if (command === 'code') {
      const text = selection.toString();
      if (!text) { message('Selecione o trecho que deve virar código.'); return; }
      document.execCommand('insertHTML', false, `<code>${escape(text)}</code>`);
      return;
    }
    document.execCommand(command, false);
  }

  /* ---- Ações da task ---- */

  const ACTION_TEXTS = {
    archive:['Arquivando...', 'Task arquivada.'], unarchive:['Desarquivando...', 'Task desarquivada.'], restore:['Restaurando...', 'Task restaurada.'],
    duplicate:['Duplicando...', 'Cópia criada: você está vendo a nova task.'], generate:['Gerando a task em Tarefas...', 'gerada em Tarefas'],
    approve:['Aprovando a demanda...', 'criado no Backlog'], reject:['Recusando a demanda...', 'Demanda recusada; o motivo ficou nos comentários.'],
    plan:['Planejando na sprint...', 'criada em Tarefas'], delete:['Excluindo...', 'Task excluída. Use “Restaurar” para desfazer.'],
  };

  /** Arquivar, duplicar, excluir, restaurar e o fluxo Funil → Backlog → Sprint (aprovar, recusar, gerar, planejar). */
  async function taskAction(action, body = {}) {
    if (ts.busy || !ACTION_TEXTS[action]) return;
    if (action === 'delete' && !confirm(`Excluir a task “${ts.task.name}”? Ela vai para a lixeira e pode ser restaurada.`)) return;
    if (action === 'approve' && !confirm('Aprovar a demanda? Ela gera um item no Backlog.')) return;
    if (action === 'reject' && !body.reason) {
      const reason = (prompt('Motivo da recusa (vai como comentário na demanda):') || '').trim();
      if (!reason) return;
      body = {reason};
    }
    if (action === 'plan' && !body.sprint_id) { choosePlanSprint(); return; }
    const request = state.request;
    const [progress, done] = ACTION_TEXTS[action];
    ts.busy = true;
    ts.choosing = null;
    message(progress);
    try {
      const result = action === 'delete' ? await taskRequest(taskApi(), 'DELETE') : await taskRequest(taskApi(`/${action}`), 'POST', body);
      if (request !== state.request) return;
      ts.busy = false;
      if (action === 'duplicate') {
        taskChanged(result.task, false);
        await openTask(result.task.id);
        message(done, 'success');
        return;
      }
      if (action === 'delete') ts.deleted = true;
      else if (action === 'generate') {
        // A demanda continua aberta, agora com a task gerada entre os vínculos.
        const fresh = await taskRequest(taskApi()).catch(() => null);
        if (request !== state.request) return;
        if (fresh) setTask(fresh.task);
        taskChanged(result.task, false);
      } else {
        ts.deleted = false;
        setTask(result.task);
        if (result.created) taskChanged(result.created, false);
      }
      renderTask();
      const created = action === 'generate' ? result.task : result.created;
      message(created ? `${action === 'approve' ? 'Item' : 'Task'} #${created.id} ${done}. Aparece em “Vínculos”.` : done, 'success');
      loadBoardData(request);
      taskChanged();
    } catch (error) {
      if (request !== state.request) return;
      ts.busy = false;
      message(error.message, 'error');
    }
  }

  async function choosePlanSprint() {
    const request = state.request;
    try {
      const sprints = await sprintList();
      if (request !== state.request) return;
      ts.choosing = {kind:'plan', sprints:sprints.filter(sprint => !sprint.completedAt).sort((a, b) => a.number - b.number)};
      refreshSection('choose');
    } catch (error) {
      if (request === state.request) message(error.message, 'error');
    }
  }

  /** Move para outro quadro; se o status atual não existir lá, pede antes o status de destino. */
  async function moveTask(board, status) {
    if (ts.busy) return;
    const request = state.request;
    if (status === undefined) {
      try {
        const statuses = (await boardData(board)).fields?.status || [];
        if (request !== state.request) return;
        if (ts.task.status && statuses.length && !statuses.some(option => option.label === ts.task.status)) {
          ts.choosing = {kind:'move', board, statuses};
          refreshSection('choose');
          return;
        }
      } catch (error) {
        if (request !== state.request) return;
        message(error.message, 'error');
        return;
      }
    }
    ts.busy = true;
    ts.choosing = null;
    refreshSection('choose');
    message(`Movendo para ${BOARD_LABELS[board] || board}...`);
    try {
      const result = await taskRequest(taskApi('/move'), 'POST', status === undefined ? {board} : {board, status});
      if (request !== state.request) return;
      ts.busy = false;
      ts.options = null;
      ts.editing = null;
      setTask(result.task);
      renderTask();
      message(`Task movida para ${result.task.boardLabel}.`, 'success');
      loadBoardData(request);
      taskChanged();
    } catch (error) {
      if (request !== state.request) return;
      ts.busy = false;
      message(error.message, 'error');
    }
  }

  /**
   * "Mover para": abre o diálogo de mapeamento das colunas (public/move-board.js), que mostra a prévia e move; depois
   * recarrega a task. Sem o diálogo carregado, cai no movimento simples com a escolha de status.
   */
  async function moveWithMapping(board) {
    if (ts.busy) return;
    if (!window.MoveBoard) { moveTask(board); return; }
    const request = state.request;
    const id = ts.task.id;
    const result = await window.MoveBoard.open([id], ts.task.board, {to:board});
    if (request !== state.request || !result?.moved?.some(task => task.id === id)) return;
    try {
      const fresh = await taskRequest(taskApi());
      if (request !== state.request) return;
      ts.options = null;
      ts.editing = null;
      ts.choosing = null;
      setTask(fresh.task);
      renderTask();
      message(`Task movida para ${fresh.task.boardLabel}.`, 'success');
      loadBoardData(request);
      taskChanged();
    } catch (error) {
      if (request === state.request) message(error.message, 'error');
    }
  }

  function choose(value) {
    const choosing = ts.choosing;
    if (!choosing) return;
    if (choosing.kind === 'move') moveTask(choosing.board, value);
    else taskAction('plan', {sprint_id:Number(value)});
  }

  /* ---- Checklist ---- */

  async function checklistRequest(path, method, body) {
    const request = state.request;
    try {
      const result = await taskRequest(taskApi(`/checklist${path}`), method, body);
      if (request !== state.request) return false;
      ts.checklist = result.items;
      ts.checklistEditing = null;
      refreshSection('checklist');
      reloadHistory(request);
      taskChanged();
      return true;
    } catch (error) {
      if (request === state.request) { message(error.message, 'error'); refreshSection('checklist'); }
      return false;
    }
  }

  function moveChecklistItem(id, direction) {
    const ids = ts.checklist.map(item => item.id);
    const from = ids.indexOf(id);
    const to = from + direction;
    if (from < 0 || to < 0 || to >= ids.length) return;
    [ids[from], ids[to]] = [ids[to], ids[from]];
    checklistRequest('/reorder', 'POST', {ids});
  }

  /* ---- Rastreamento de tempo ---- */

  function reloadTime(request) {
    return taskRequest(taskApi('/time-entries')).then(result => {
      if (request !== state.request) return;
      ts.time = result;
      ts.timeError = '';
      refreshSection('time');
    }, error => {
      if (request !== state.request) return;
      ts.timeError = error.message;
      refreshSection('time');
    });
  }

  /**
   * Iniciar/parar o cronômetro, lançar e excluir: a resposta traz os lançamentos e a task (o tempo real muda). Iniciar
   * aqui para o cronômetro de outra task; as telas e as células do quadro recebem as duas tasks atualizadas.
   */
  async function timeRequest(path, method, body, done) {
    if (ts.timeBusy) return false;
    const request = state.request;
    ts.timeBusy = true;
    refreshSection('time');
    try {
      const result = await taskRequest(taskApi(path), method, body);
      if (request !== state.request) return false;
      ts.timeBusy = false;
      ts.time = {entries:result.entries, totalSeconds:result.totalSeconds, runningSince:result.runningSince};
      setTask(result.task);
      refreshSections(['fields', 'time', 'history']);
      [result.task, ...(result.stoppedTasks || [])].forEach(task => window.BoardCells?.updateTask(task));
      (result.stoppedTasks || []).forEach(task => taskChanged(task, false));
      taskChanged();
      if (done) message(done, 'success');
      return true;
    } catch (error) {
      if (request !== state.request) return false;
      ts.timeBusy = false;
      refreshSection('time');
      message(error.message, 'error');
      return false;
    }
  }

  function submitTimeEntry(form) {
    const minutes = window.BoardCells?.parseDuration(form.elements.duration.value);
    if (!minutes) { message('Duração inválida: use, por exemplo, 1h30, 45m ou 1,5.', 'error'); return; }
    timeRequest('/time-entries', 'POST', {minutes, date:form.elements.date.value, note:form.elements.note.value.trim() || null}, 'Tempo lançado.');
  }

  /** Cronômetro mexido fora do modal (célula do quadro): se envolve a task aberta, recarrega campos e lançamentos. */
  document.addEventListener('metrics:timer-changed', event => {
    if (mode !== 'task' || !ts.task || ts.timeBusy) return;
    const changed = [event.detail?.task, ...(event.detail?.stoppedTasks || [])].filter(Boolean);
    if (!changed.some(task => String(task.id) === ts.id)) return;
    const request = state.request;
    reloadTime(request);
    taskRequest(taskApi()).then(result => {
      if (request !== state.request || ts.editing) return;
      setTask(result.task);
      refreshSections(['fields', 'history']);
    }, () => {});
  });

  /* ---- Anexos da task ---- */

  async function uploadTaskFiles(list) {
    if (!list.length || ts.uploading || !canEditTask()) return;
    const request = state.request;
    ts.uploading = 'Preparando anexos...';
    refreshSection('attachments');
    const prepared = await Attachments.prepare(list, uploadLimit());
    if (request !== state.request) return;
    const failures = [];
    for (const [index, file] of prepared.entries()) {
      ts.uploading = `Enviando ${index + 1} de ${prepared.length}: ${file.name}...`;
      refreshSection('attachments');
      if (file.size > uploadLimit()) { failures.push(`${file.name} (maior que ${fileSize(uploadLimit())})`); continue; }
      try { await Attachments.upload(taskApi('/attachments'), file); }
      catch (error) { failures.push(`${file.name} (${error.message})`); }
      if (request !== state.request) return;
    }
    ts.uploading = '';
    await reloadAttachments(request);
    if (request !== state.request) return;
    const sent = prepared.length - failures.length;
    message(failures.length ? `Não foi possível anexar: ${failures.join('; ')}.` : `${sent} anexo(s) adicionado(s) à task.`, failures.length ? 'error' : 'success');
    if (sent) { reloadHistory(request); taskChanged(); }
  }

  async function deleteTaskAttachment(id) {
    const file = (ts.attachments || []).find(entry => String(entry.id) === String(id));
    if (!file || !confirm(`Excluir o anexo “${file.name}”?`)) return;
    const request = state.request;
    try {
      await taskRequest(`/api/task-attachments/${encodeURIComponent(id)}`, 'DELETE');
      if (request !== state.request) return;
      await reloadAttachments(request);
      message('Anexo excluído.', 'success');
      reloadHistory(request);
      taskChanged();
    } catch (error) {
      if (request === state.request) message(error.message, 'error');
    }
  }

  /* ---- Comentários e @menções ---- */

  function uploadCommentFile(commentId, file) {
    const form = new FormData();
    form.append('file', file, file.name);
    form.append('task_comment_id', String(commentId));
    return taskRequest(taskApi('/attachments'), 'POST', form);
  }

  /** Publica o comentário (com o primeiro anexo no mesmo envio) e manda os demais anexos um por vez, como nos cards do Monday. */
  async function sendTaskComment() {
    if (ts.sending || ts.preparing) return;
    const text = ts.draft.trim();
    if (!text && !ts.files.length) { composerMessage('Escreva um comentário ou anexe um arquivo.', 'error'); return; }
    const tooBig = ts.files.map(entry => entry.file).filter(file => file.size > uploadLimit());
    if (tooBig.length) { composerMessage(tooBigMessage(tooBig), 'error'); return; }
    const request = state.request;
    const total = ts.files.length;
    ts.sending = true;
    ts.mention = null;
    composerMessage(ts.pendingUpdateId ? '' : 'Publicando comentário...');
    refreshActivity();
    try {
      if (!ts.pendingUpdateId) {
        const form = new FormData();
        if (text) form.append('body', text);
        const first = ts.files[0];
        if (first) form.append('files[]', first.file, first.file.name);
        const result = await taskRequest(taskApi('/comments'), 'POST', form);
        if (request !== state.request) return;
        ts.pendingUpdateId = result.comment.id;
        ts.commentsRequest++;
        ts.comments = (ts.comments || []).filter(comment => comment.id !== result.comment.id);
        ts.comments.unshift(result.comment);
        refreshSection('comments');
        ts.draft = '';
        if (first) first.done = true;
      }
      const pending = ts.files.filter(entry => !entry.done);
      for (const [index, entry] of pending.entries()) {
        composerMessage(`Enviando anexo ${index + 1} de ${pending.length}: ${entry.file.name}...`);
        try { await uploadCommentFile(ts.pendingUpdateId, entry.file); entry.done = true; entry.error = ''; }
        catch (error) { entry.error = error.message; }
        if (request !== state.request) return;
      }
      ts.files = ts.files.filter(entry => !entry.done);
      if (ts.files.length) {
        composerMessage(`Comentário publicado, mas ${ts.files.length} anexo(s) falharam: ${ts.files.map(entry => `${entry.file.name} (${entry.error})`).join('; ')}.`, 'error');
      } else {
        ts.pendingUpdateId = null;
        composerMessage(total ? `Comentário e ${total} anexo(s) publicados.` : 'Comentário publicado.', 'success');
      }
      await reloadComments(request);
      if (request !== state.request) return;
      reloadHistory(request);
      taskChanged();
    } catch (error) {
      if (request !== state.request) return;
      composerMessage(error.message, 'error');
    } finally {
      if (request === state.request) { ts.sending = false; refreshActivity(); }
    }
  }

  async function saveCommentEdit(form) {
    const id = Number(form.dataset.commentForm);
    const body = form.elements.body.value.trim();
    if (!body) { message('O comentário não pode ficar vazio; para apagá-lo, use “Excluir”.', 'error'); return; }
    const request = state.request;
    form.querySelectorAll('button, textarea').forEach(control => { control.disabled = true; });
    try {
      await taskRequest(`/api/task-comments/${id}`, 'PATCH', {body});
      if (request !== state.request) return;
      ts.commentEditing = null;
      closeMentions();
      await reloadComments(request);
      message('Comentário editado.', 'success');
    } catch (error) {
      if (request !== state.request) return;
      form.querySelectorAll('button, textarea').forEach(control => { control.disabled = false; });
      message(error.message, 'error');
    }
  }

  async function deleteComment(id) {
    if (!confirm('Excluir este comentário? Os anexos dele deixam de aparecer.')) return;
    const request = state.request;
    try {
      await taskRequest(`/api/task-comments/${encodeURIComponent(id)}`, 'DELETE');
      if (request !== state.request) return;
      await reloadComments(request);
      message('Comentário excluído.', 'success');
      reloadHistory(request);
      taskChanged();
    } catch (error) {
      if (request === state.request) message(error.message, 'error');
    }
  }

  /** "@texto" logo antes do cursor, no início ou depois de um espaço: o trecho que a menção vai substituir. */
  function mentionQuery(textarea) {
    const caret = textarea.selectionStart;
    if (caret !== textarea.selectionEnd) return null;
    const match = textarea.value.slice(0, caret).match(/(^|\s)@([^\s@[\]()]{0,30})$/u);
    return match ? {start:caret - match[2].length - 1, end:caret, query:match[2]} : null;
  }

  function mentionMenu(textarea) { return textarea.parentElement.querySelector('[data-mention-menu]'); }

  function renderMentionMenu(menu) {
    if (!menu) return;
    const mention = ts.mention;
    menu.hidden = !mention;
    menu.innerHTML = mention ? mention.matches.map((user, index) => `<button type="button" role="option" data-mention-pick="${index}" aria-selected="${index === mention.index}">${avatar(user.name, 'sm')}${escape(user.name)}</button>`).join('') : '';
  }

  /** Autocomplete das menções: pessoas do Metrics cujo nome contém o que foi digitado depois do @. */
  function updateMentions(textarea) {
    const found = mentionQuery(textarea);
    const query = normalize(found?.query);
    const matches = found ? (ts.people || []).filter(user => normalize(user.name).includes(query)).slice(0, 8) : [];
    ts.mention = matches.length ? {textarea, ...found, matches, index:0} : null;
    renderMentionMenu(mentionMenu(textarea));
  }

  function closeMentions() {
    const textarea = ts.mention?.textarea;
    ts.mention = null;
    if (textarea?.isConnected) renderMentionMenu(mentionMenu(textarea));
  }

  /** Troca o "@texto" pela menção no formato que o servidor reconhece: @[Nome](user:ID). */
  function pickMention(index) {
    const mention = ts.mention;
    const user = mention?.matches[index];
    if (!user) return;
    const textarea = mention.textarea;
    const token = `@[${String(user.name).replace(/[[\]\n]/g, '').slice(0, 120)}](user:${user.id}) `;
    textarea.value = textarea.value.slice(0, mention.start) + token + textarea.value.slice(mention.end);
    const caret = mention.start + token.length;
    textarea.focus();
    textarea.setSelectionRange(caret, caret);
    if (textarea.matches('[data-composer] textarea')) ts.draft = textarea.value;
    closeMentions();
  }

  /** Há algo digitado que ainda não foi gravado (comentário, anexos escolhidos, texto rico ou comentário em edição). */
  function hasUnsaved() {
    const composer = composerState();
    return Boolean(composer.draft.trim() || composer.files.length || (mode === 'task' && (ts.richEditing || ts.commentEditing)));
  }

  /* ---- Eventos do modal no modo task ---- */

  function taskClick(event) {
    const target = event.target;
    const pick = target.closest('[data-mention-pick]');
    if (pick) { pickMention(Number(pick.dataset.mentionPick)); return; }
    if (ts.mention && !target.closest('[data-mention]')) closeMentions();
    if (ts.quickOpen?.time && !target.closest('[data-task-section="tracked"]')) closeTimePopover();
    const action = target.closest('[data-task-action]');
    if (action) { action.closest('details')?.removeAttribute('open'); taskAction(action.dataset.taskAction); return; }
    const move = target.closest('[data-task-move]');
    if (move) { move.closest('details')?.removeAttribute('open'); moveWithMapping(move.dataset.taskMove); return; }
    const chosen = target.closest('[data-choose]');
    if (chosen) { choose(chosen.dataset.choose); return; }
    if (target.closest('[data-choose-cancel]')) { ts.choosing = null; refreshSection('choose'); return; }
    const optionPick = target.closest('[data-task-pick]');
    if (optionPick) {
      optionPick.closest('details')?.removeAttribute('open');
      const value = optionPick.dataset.value || null;
      const custom = customField(optionPick.dataset.taskPick);
      if (custom) { if (value !== customValueOf(custom)) saveCustom(custom, value); return; }
      const field = TASK_FIELDS.find(entry => entry.key === optionPick.dataset.taskPick);
      if (field && value !== (ts.task[field.prop] || null)) saveTask({[field.key]: value}, field.label);
      return;
    }
    if (target.closest('[data-task-cancel]')) { cancelTaskEdit(); return; }
    if (target.closest('[data-task-clear]')) { clearTaskField(); return; }
    const edit = target.closest('[data-task-edit]');
    if (edit && !target.closest('a')) { startTaskEdit(edit.dataset.taskEdit); return; }
    const rich = target.closest('[data-task-rich]');
    if (rich) { startRichEdit(rich.dataset.taskRich); return; }
    const command = target.closest('[data-rich-command]');
    if (command) { richCommand(command.dataset.richCommand); return; }
    if (target.closest('[data-rich-save]')) { saveRich(); return; }
    if (target.closest('[data-rich-cancel]')) { cancelRichEdit(); return; }
    const rename = target.closest('[data-check-rename]');
    if (rename) { ts.checklistEditing = Number(rename.dataset.checkRename); refreshSection('checklist'); focusEditor(); return; }
    if (target.closest('[data-check-cancel]')) { ts.checklistEditing = null; refreshSection('checklist'); return; }
    const checkMove = target.closest('[data-check-move]');
    if (checkMove) { moveChecklistItem(Number(checkMove.dataset.checkMove), Number(checkMove.dataset.direction)); return; }
    const checkDelete = target.closest('[data-check-delete]');
    if (checkDelete) { if (confirm('Excluir este item do checklist?')) checklistRequest(`/${encodeURIComponent(checkDelete.dataset.checkDelete)}`, 'DELETE'); return; }
    const timerButton = target.closest('[data-bc-timer]');
    if (timerButton) { timeRequest(`/timer/${timerButton.dataset.bcTimer === 'stop' ? 'stop' : 'start'}`, 'POST', undefined, timerButton.dataset.bcTimer === 'stop' ? 'Cronômetro parado; o tempo entrou no “Tempo real”.' : 'Cronômetro iniciado.'); return; }
    const timeDelete = target.closest('[data-time-delete]');
    if (timeDelete) { if (confirm('Excluir este lançamento de tempo? As horas saem do “Tempo real”.')) timeRequest(`/time-entries/${encodeURIComponent(timeDelete.dataset.timeDelete)}`, 'DELETE', undefined, 'Lançamento excluído.'); return; }
    const attachmentDelete = target.closest('[data-task-attachment-delete]');
    if (attachmentDelete) { deleteTaskAttachment(attachmentDelete.dataset.taskAttachmentDelete); return; }
    const commentEdit = target.closest('[data-comment-edit]');
    if (commentEdit) { ts.commentEditing = Number(commentEdit.dataset.commentEdit); refreshSection('comments'); focusEditor(); return; }
    if (target.closest('[data-comment-cancel]')) { ts.commentEditing = null; closeMentions(); refreshSection('comments'); return; }
    const commentDelete = target.closest('[data-comment-delete]');
    if (commentDelete) { deleteComment(commentDelete.dataset.commentDelete); return; }
    if (target.closest('[data-fields-toggle]')) { toggleAllFields(); return; }
    const quick = target.closest('[data-task-quick]');
    if (quick) { openQuick(quick.dataset.taskQuick); return; }
    if (target.closest('[data-history-more]')) loadMoreHistory();
  }

  /** Atalho do bloco "quick": abre a seção vazia (requisitos no editor, checklist com o campo de novo item, tempo). */
  function closeTimePopover() {
    ts.quickOpen = {...ts.quickOpen, time:false};
    refreshSection('tracked');
  }

  function openQuick(key) {
    if (key === 'requirements') { startRichEdit('requirements'); return; }
    const opening = !(key === 'time' && ts.quickOpen?.time);
    ts.quickOpen = {...ts.quickOpen, [key]: opening};
    refreshSection(key);
    if (!opening) return;
    el('item-modal').querySelector(key === 'checklist' ? '[data-checklist-add] input' : '[data-time-add] input')?.focus();
  }

  function taskSubmit(event) {
    const form = event.target;
    if (form.matches('[data-composer]')) { event.preventDefault(); sendTaskComment(); return; }
    if (form.matches('[data-task-editor]')) { event.preventDefault(); submitTaskEditor(form); return; }
    if (form.matches('[data-checklist-add]')) {
      event.preventDefault();
      const body = form.elements.body.value.trim();
      if (!body) return;
      form.querySelectorAll('input, button').forEach(control => { control.disabled = true; });
      checklistRequest('', 'POST', {body}).then(ok => { if (ok) el('item-modal').querySelector('[data-checklist-add] input')?.focus(); });
      return;
    }
    if (form.matches('[data-time-add]')) { event.preventDefault(); submitTimeEntry(form); return; }
    if (form.matches('[data-check-edit]')) {
      event.preventDefault();
      const body = form.elements.body.value.trim();
      if (body) checklistRequest(`/${encodeURIComponent(form.dataset.checkEdit)}`, 'PATCH', {body});
      return;
    }
    if (form.matches('[data-comment-form]')) { event.preventDefault(); saveCommentEdit(form); }
  }

  function taskKeydown(event) {
    const target = event.target;
    if (target.matches('[data-mention]') && ts.mention?.textarea === target) {
      const mention = ts.mention;
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        mention.index = (mention.index + (event.key === 'ArrowDown' ? 1 : -1) + mention.matches.length) % mention.matches.length;
        renderMentionMenu(mentionMenu(target));
        return;
      }
      if ((event.key === 'Enter' && !event.ctrlKey && !event.metaKey) || event.key === 'Tab') { event.preventDefault(); pickMention(mention.index); return; }
      if (event.key === 'Escape') { event.preventDefault(); closeMentions(); return; }
    }
    const ctrlEnter = event.key === 'Enter' && (event.ctrlKey || event.metaKey);
    if (ctrlEnter && target.matches('[data-composer] textarea')) { event.preventDefault(); sendTaskComment(); return; }
    if (ctrlEnter && target.matches('[data-comment-form] textarea')) { event.preventDefault(); target.form.requestSubmit(); return; }
    if (ctrlEnter && target.matches('[data-rich-editor]')) { event.preventDefault(); saveRich(); return; }
    if ((event.key === 'Enter' || event.key === ' ') && target.matches('[data-task-edit], [data-check-rename]')) { event.preventDefault(); target.click(); return; }
    if (target.matches('[data-option-search]') && event.key === 'Enter') event.preventDefault();
  }

  /** Esc fecha primeiro o que estiver aberto (menção, escolha, campo, texto, item, comentário); só depois o modal. */
  function cancelTaskEditing() {
    if (ts.mention) { closeMentions(); return true; }
    if (ts.quickOpen?.time) { closeTimePopover(); return true; }
    if (ts.choosing) { ts.choosing = null; refreshSection('choose'); return true; }
    if (ts.editing) { if (!ts.saving) cancelTaskEdit(); return true; }
    if (ts.richEditing) { if (!ts.saving && confirm('Descartar as alterações do texto?')) cancelRichEdit(); return true; }
    if (ts.checklistEditing) { ts.checklistEditing = null; refreshSection('checklist'); return true; }
    if (ts.commentEditing) { ts.commentEditing = null; refreshSection('comments'); return true; }
    return false;
  }

  /* ===================== Links e abertura ===================== */

  /** Id do card do Monday a partir do link do Monday (…/pulses/ID) ou do link direto do Metrics (?item=ID). */
  function idFromUrl(url) {
    const text = String(url || '');
    const match = text.match(/\/pulses\/(\d+)/) || text.match(/[?&]item=(\d{1,20})(?=$|[&#])/);
    return match ? match[1] : null;
  }

  /** Id da task própria do Metrics a partir do link direto (?task=ID). */
  function taskIdFromUrl(url) {
    const match = String(url || '').match(/[?&]task=(\d{1,20})(?=$|[&#])/);
    return match ? match[1] : null;
  }

  /**
   * Quem pode abrir o detalhe: a API exige a tela Tarefas. Com um link, ele também precisa apontar para um card do
   * Monday (…/pulses/ID ou ?item=ID) ou para uma task do Metrics (?task=ID).
   */
  const canOpen = url => (typeof canAccessScreen !== 'function' || canAccessScreen('raw')) && (url === undefined || Boolean(idFromUrl(url) || taskIdFromUrl(url)));

  /**
   * Nome do card em qualquer tela: abre o detalhe aqui mesmo, no modal padrão de tarefas. Nada no Metrics leva ao Monday;
   * sem a tela Tarefas (exigida pela API do detalhe), fica só o nome. `taskId`/`TaskId`, `source: 'metrics'`, um link
   * ?task= ou o id de uma linha do snapshot que veio do Metrics abrem a task própria; senão `id` (ou o link do Monday)
   * abre o card do Monday.
   */
  function link({id, taskId, TaskId, source, name, url}) {
    const label = escape(name || 'Sem título');
    const ownTask = taskId || TaskId || taskIdFromUrl(url) || (source === 'metrics' ? id : null) || metricsTaskId(id);
    if (ownTask) return canOpen() ? `<button type="button" class="td-card-link" data-task-detail="${escape(ownTask)}">${label}</button>` : label;
    const itemId = id || idFromUrl(url);
    if (!itemId || !canOpen()) return label;
    return `<button type="button" class="td-card-link" data-item-detail="${escape(itemId)}">${label}</button>`;
  }

  document.addEventListener('click', event => {
    const taskTrigger = event.target.closest('[data-task-detail]');
    if (taskTrigger) { event.preventDefault(); openTask(taskTrigger.dataset.taskDetail); return; }
    const trigger = event.target.closest('[data-item-detail]');
    if (trigger) { event.preventDefault(); open(trigger.dataset.itemDetail); }
  });

  /**
   * Link direto, usado pelas notificações e pelos e-mails: ?task=ID abre a task própria do Metrics; ?item=ID, o card do
   * Monday. Os parâmetros são lidos já ao carregar o script, porque o painel reescreve a URL (só tela e sprint) no seu
   * próprio DOMContentLoaded, que roda antes deste; o detalhe abre assim que a página termina de carregar.
   */
  const linkParams = new URLSearchParams(location.search);
  document.addEventListener('DOMContentLoaded', () => {
    const valid = value => Boolean(value) && /^\d{1,20}$/.test(value);
    const taskId = linkParams.get('task');
    const itemId = linkParams.get('item');
    if (!(valid(taskId) || valid(itemId)) || !canOpen() || !el('item-modal')) return;
    // O painel tirou o parâmetro da URL; ele volta (sem nova entrada no histórico) para o link continuar compartilhável.
    const params = new URLSearchParams(location.search);
    params.delete('task');
    params.delete('item');
    if (valid(taskId)) params.set('task', taskId);
    else params.set('item', itemId);
    history.replaceState(history.state, '', `${location.pathname}?${params}${location.hash}`);
    if (valid(taskId)) openTask(taskId);
    else open(itemId);
  });

  /** Fechar o modal tira ?task= da URL; voltar no navegador fecha o modal e avançar reabre a task. */
  document.addEventListener('DOMContentLoaded', () => {
    const modal = el('item-modal');
    if (!modal) return;
    modal.addEventListener('close', clearModalUrl);
    window.addEventListener('popstate', () => {
      const taskId = new URLSearchParams(location.search).get('task');
      if (modal.open && !taskId) { modal.removeEventListener('close', clearModalUrl); modal.close(); modal.addEventListener('close', clearModalUrl); }
      else if (taskId && /^\d{1,20}$/.test(taskId) && (!modal.open || String(ts.id) !== taskId) && canOpen()) openTask(taskId);
    });
  });

  document.addEventListener('DOMContentLoaded', () => {
    const modal = el('item-modal');
    if (!modal) return;
    // Botões da barra do editor e da lista de menções não tiram o foco (nem a seleção) do texto.
    modal.addEventListener('mousedown', event => {
      if (mode === 'task' && event.target.closest('[data-rich-command], [data-mention-pick]')) event.preventDefault();
    });
    modal.addEventListener('click', event => {
      const lightbox = modal.querySelector('.td-lightbox');
      if (lightbox && (event.target === lightbox || event.target.closest('[data-lightbox-close]'))) { lightbox.remove(); return; }
      const previewButton = event.target.closest('[data-preview]');
      if (previewButton) { preview(previewButton.dataset.preview); return; }
      if (event.target === modal || event.target.closest('[data-close]')) {
        if (!hasUnsaved() || confirm('Descartar o que ainda não foi enviado ou salvo?')) modal.close();
        return;
      }
      modal.querySelectorAll('.td-status-picker[open]').forEach(picker => { if (!picker.contains(event.target)) picker.open = false; });
      const composer = composerState();
      const remove = event.target.closest('[data-remove-file]');
      if (remove && !composer.sending) {
        composer.files.splice(Number(remove.dataset.removeFile), 1);
        if (!composer.files.length && composer.pendingUpdateId) composer.pendingUpdateId = null;
        composerMessage('');
        refreshActivity();
        return;
      }
      if (event.target.closest('[data-discard]')) { composer.files = []; composer.pendingUpdateId = null; composerMessage(''); refreshActivity(); return; }
      if (mode === 'task') { taskClick(event); return; }
      if (event.target.closest('[data-toggle-empty]')) { state.showEmpty = !state.showEmpty; modal.querySelector('.td-main').innerHTML = renderMain(); return; }
      const option = event.target.closest('[data-status]');
      if (option) { option.closest('details').open = false; changeStatus(option.dataset.status); return; }
      // Edição dos campos: clicar no valor abre o editor; links dentro do valor continuam abrindo normalmente.
      if (event.target.closest('[data-cancel-edit]')) { cancelEdit(); return; }
      const column = state.item?.columns.find(entry => entry.id === state.editing);
      if (event.target.closest('[data-clear-edit]') && column) { saveColumn(column.id, emptyValue(column.type)); return; }
      const pick = event.target.closest('[data-pick]');
      if (pick) { saveColumn(state.editing, pick.dataset.pick); return; }
      const edit = event.target.closest('[data-edit]');
      if (edit && !event.target.closest('a') && !state.editSaving) startEdit(edit.dataset.edit);
    });
    modal.addEventListener('submit', event => {
      if (mode === 'task') { taskSubmit(event); return; }
      if (event.target.matches('[data-composer]')) { event.preventDefault(); sendComment(); return; }
      const form = event.target.closest('[data-editor]');
      if (!form) return;
      event.preventDefault();
      const columnId = form.dataset.editor;
      const type = columnId === 'name' ? 'text' : state.item.columns.find(entry => entry.id === columnId)?.type;
      saveColumn(columnId, collect(form, type));
    });
    modal.addEventListener('input', event => {
      if (event.target.matches('[data-composer] textarea')) composerState().draft = event.target.value;
      if (mode === 'task' && event.target.matches('[data-mention]')) updateMentions(event.target);
      if (event.target.matches('[data-option-search]')) {
        const query = event.target.value.toLowerCase();
        event.target.closest('.td-editor').querySelectorAll('.td-options label').forEach(label => { label.hidden = !label.textContent.toLowerCase().includes(query); });
      }
    });
    modal.addEventListener('keydown', event => {
      if (mode === 'task') { taskKeydown(event); return; }
      if (event.target.matches('[data-composer] textarea') && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); sendComment(); }
      if (event.target.matches('[data-edit]') && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); startEdit(event.target.dataset.edit); }
      // Ctrl+Enter salva textos longos; Enter na busca de opções não envia o editor.
      if (event.target.matches('.td-editor textarea') && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); event.target.form.requestSubmit(); }
      if (event.target.matches('[data-option-search]') && event.key === 'Enter') event.preventDefault();
    });
    modal.addEventListener('cancel', event => {
      // Esc fecha primeiro a imagem ampliada, depois o que estiver em edição e só então o card.
      const lightbox = modal.querySelector('.td-lightbox');
      if (lightbox) { event.preventDefault(); lightbox.remove(); return; }
      if (mode === 'task') {
        if (cancelTaskEditing()) { event.preventDefault(); return; }
      } else if (state.editing) {
        event.preventDefault();
        if (!state.editSaving) cancelEdit();
        return;
      }
      if (hasUnsaved() && !confirm('Descartar o que ainda não foi enviado ou salvo?')) event.preventDefault();
    });
    modal.addEventListener('change', event => {
      if (event.target.matches('[data-file-input]')) { addFiles(event.target.files); event.target.value = ''; return; }
      if (mode === 'task') {
        if (event.target.matches('[data-task-attach]')) { uploadTaskFiles([...event.target.files]); event.target.value = ''; return; }
        if (event.target.matches('[data-task-flag]')) {
          const custom = customField(event.target.dataset.taskFlag);
          if (custom) { saveCustom(custom, event.target.checked); return; }
          const field = TASK_FIELDS.find(entry => entry.key === event.target.dataset.taskFlag);
          if (field) saveTask({[field.key]: event.target.checked}, field.label);
          return;
        }
        if (event.target.matches('[data-check-toggle]')) checklistRequest(`/${encodeURIComponent(event.target.dataset.checkToggle)}/toggle`, 'POST', {done:event.target.checked});
        return;
      }
      if (event.target.matches('[data-check]')) saveColumn(event.target.dataset.check, event.target.checked);
    });
    // Prints colados no comentário viram anexos.
    modal.addEventListener('paste', event => {
      if (!event.target.closest('[data-composer]') || composerState().sending) return;
      const files = [...(event.clipboardData?.files || [])];
      if (files.length) { event.preventDefault(); addFiles(files); }
    });
    /** Área que recebe arquivos arrastados: o comentário ou, na task, a lista de anexos dela. */
    const dropZone = target => target.closest('[data-composer]') || (mode === 'task' ? target.closest('[data-task-drop]') : null);
    const dropHighlight = zone => (zone.matches('[data-task-drop]') ? zone : zone.querySelector('[data-drop]'));
    modal.addEventListener('dragover', event => {
      const zone = dropZone(event.target);
      if (!zone) return;
      event.preventDefault();
      dropHighlight(zone)?.classList.add('over');
    });
    modal.addEventListener('dragleave', event => {
      const zone = dropZone(event.target);
      if (zone && !zone.contains(event.relatedTarget)) dropHighlight(zone)?.classList.remove('over');
    });
    modal.addEventListener('drop', event => {
      const zone = dropZone(event.target);
      if (!zone) return;
      event.preventDefault();
      dropHighlight(zone)?.classList.remove('over');
      if (zone.matches('[data-task-drop]')) { uploadTaskFiles([...event.dataTransfer.files]); return; }
      if (!composerState().sending) addFiles(event.dataTransfer.files);
    });
    // O evento chega depois do fechamento: se outro card já foi aberto nesse meio-tempo, não apaga.
    modal.addEventListener('close', () => { if (!modal.open) { state.request++; modal.replaceChildren(); } });
  });

  return {open, openTask, link, idFromUrl, taskIdFromUrl, canOpen};
})();
