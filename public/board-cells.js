/* Células editáveis da tabela de tasks, como no Monday: clicar na célula abre o editor do tipo dela e salvar grava
 * na hora (PATCH /api/tasks/{id}); Esc cancela, Enter ou sair do campo salva, e um erro de validação volta o valor e
 * aparece num aviso. Só edita quem pode editar a task (task.can.edit). A coluna "Rastreamento de tempo" mostra o total
 * e o botão ▶/■ do cronômetro, com o tempo correndo ao vivo (POST /api/tasks/{id}/timer/start|stop).
 *
 * Uso: BoardCells.render(task, column, {editable}) devolve o HTML da célula; BoardCells.bind(container, onSaved) liga
 * os eventos (delegação) e chama onSaved(taskAtualizada) depois de cada gravação. As colunas são as de
 * window.BoardColumns.all() (public/board-columns.js); da coluna usa key, label, type, field, option, unit e readonly.
 * A key é a propriedade da task no JSON, ou "custom:<chave>" para colunas personalizadas (valor em task.custom[chave],
 * gravado com {custom: {chave: valor}} e opções em column.options). O rastreamento de tempo é a coluna
 * BoardCells.TIME_TRACKING_COLUMN (key timeTracking, type time_tracking). As opções dos campos e as
 * pessoas vêm de /api/task-field-options (BoardCells.setOptions/preload) e as sprints de /api/sprints. */
window.BoardCells = (() => {
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const brDate = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : '';
  const normalize = text => String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const AVATAR_COLORS = ['#2563eb', '#7c3aed', '#db2777', '#ea580c', '#059669', '#0891b2', '#4f46e5', '#ca8a04'];
  const NEUTRAL = '#c4c4c4';

  /** Campos fixos da task: propriedade no JSON → campo da API (PATCH), tipo de editor e, nas opções, o campo delas. */
  const FIXED = {
    name:{api:'name', kind:'text', max:500, required:true},
    client:{api:'client', kind:'text', max:255}, module:{api:'module', kind:'text', max:255}, impediment:{api:'impediment', kind:'text', max:255},
    estimateHours:{api:'estimate_hours', kind:'hours'}, realHours:{api:'real_hours', kind:'hours'}, remainingHours:{api:'remaining_hours', kind:'hours'},
    startsOn:{api:'starts_on', kind:'date'}, completedOn:{api:'completed_on', kind:'date'},
    status:{api:'status', kind:'option', field:'status'}, type:{api:'type', kind:'option', field:'type'},
    priority:{api:'priority', kind:'option', field:'priority'}, planned:{api:'planned', kind:'option', field:'planned'},
    assignees:{api:'assignees', kind:'people'}, sprints:{api:'sprints', kind:'sprints'}, epic:{api:'epic_id', kind:'epic'},
    productionBug:{api:'production_bug', kind:'checkbox'}, rework:{api:'rework', kind:'checkbox'}, newFeature:{api:'new_feature', kind:'checkbox'},
    timeTracking:{kind:'timer'}, id:{kind:'id'},
  };
  Object.entries(FIXED).forEach(([prop, spec]) => { spec.prop = prop; });
  /** Mesmos campos pelo nome da API (estimate_hours, epic_id...), caso a lista de colunas use esse formato. */
  const BY_API = Object.fromEntries(Object.values(FIXED).filter(spec => spec.api && spec.api !== spec.prop).map(spec => [spec.api, spec]));
  /** Tipo da coluna (column.type) → editor, para as colunas personalizadas. */
  const TYPE_KINDS = {
    text:'text', long_text:'longtext', number:'number', numbers:'number', hours:'hours', date:'date', status:'option', option:'option', dropdown:'option',
    people:'people', person:'people', checkbox:'checkbox', link:'link', email:'email', phone:'phone', timeline:'timeline', tags:'tags',
    sprint:'sprints', sprints:'sprints', epic:'epic', time_tracking:'timer', id:'id',
  };
  /** Coluna do rastreamento de tempo, no formato de window.BoardColumns, para a tabela incluir na lista dela. */
  const TIME_TRACKING_COLUMN = {key:'timeTracking', label:'Rastreamento de tempo', type:'time_tracking', width:150, sortable:false, filterable:false, groupable:false, readonly:false};
  /** Colunas da tabela: window.BoardColumns.all() (public/board-columns.js, da tela Tarefas) ou uma lista simples. */
  const columnList = () => (typeof window.BoardColumns?.all === 'function' ? window.BoardColumns.all() : Array.isArray(window.BoardColumns) ? window.BoardColumns : []);
  const INLINE = ['text', 'longtext', 'number', 'hours', 'date', 'link', 'email', 'phone'];

  const tasks = new Map();
  const columns = new Map();
  /** Catálogo único das tasks (/api/task-field-options): opções dos campos, pessoas, épicos e permissão de colunas. */
  let catalog = null;
  let pending = null;
  let sprintsPromise = null;
  let sprints = null;
  let editing = null;
  let ticker = null;
  /** Status oferecidos no seletor da célula de status (null = todos). A tela Tarefas limita nas visões de sprint. */
  let statusScope = null;
  function setStatusScope(statuses) { statusScope = Array.isArray(statuses) && statuses.length ? statuses : null; }

  // ── Dados de apoio (opções, pessoas, épicos, sprints) ────────────────────────
  async function request(url, method = 'GET', body) {
    return readResponse(await send(url, method, body));
  }

  function send(url, method = 'GET', body) {
    return fetch(url, {
      method,
      headers:{'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''},
      body:body === undefined ? undefined : JSON.stringify(body),
    });
  }

  /**
   * PATCH da task. A troca de status que tira o card da sprint volta 409 (leaves_sprint): o window.SprintExit
   * (public/sprint-exit.js) avisa e reenvia com confirm_leave_sprint. Devolve null se a pessoa cancelar.
   */
  async function patchTask(task, body) {
    const url = `/api/tasks/${encodeURIComponent(task.id)}`;
    if (!('status' in body)) return request(url, 'PATCH', body);
    const exit = window.SprintExit?.request ?? (fn => fn({}));
    const response = await exit(extra => send(url, 'PATCH', {...body, ...(extra || {})}), task, body.status);
    if (response === null || response === undefined || response.sprintExitCanceled) return null;
    return response instanceof Response ? readResponse(response) : response;
  }

  async function readResponse(response) {
    if (response.redirected && new URL(response.url).pathname === '/login') { location.assign('/login'); throw new Error('Sessão encerrada. Faça login novamente.'); }
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      const validation = Object.values(result.errors || {}).flat()[0];
      if (validation) throw new Error(validation);
      if (response.status === 403) throw new Error(result.message && result.message !== 'This action is unauthorized.' ? result.message : 'Você não tem permissão para esta ação.');
      if (response.status === 404) throw new Error('Task não encontrada (pode ter sido excluída).');
      throw new Error(result.message || 'Falha na comunicação com o servidor.');
    }
    return result;
  }

  /** Catálogo já carregado por quem usa as células (ex.: a tela Tarefas), para não buscar de novo. */
  function setOptions(data) {
    if (!data) return;
    const first = catalog === null;
    catalog = data;
    pending = null;
    if (first) refreshOptionCells();
  }

  /** Busca (uma vez) o catálogo único (opções, pessoas, épicos) e as sprints; as células são redesenhadas com as cores. */
  function preload() {
    const jobs = [loadSprints()];
    if (catalog === null) {
      if (!pending) {
        pending = request('/api/task-field-options')
          .then(data => { setOptions(data); return data; })
          .catch(error => { pending = null; throw error; });
      }
      jobs.push(pending);
    }
    return Promise.all(jobs).then(() => catalog);
  }

  function loadSprints() {
    if (!sprintsPromise) {
      sprintsPromise = request('/api/sprints').then(result => { sprints = result.sprints || []; return sprints; })
        .catch(error => { sprintsPromise = null; throw error; });
    }
    return sprintsPromise;
  }

  const users = () => catalog?.users || [];

  // ── Colunas e valores ───────────────────────────────────────────────────────
  /**
   * Como a célula mostra e edita a coluna. Da coluna usa: key, type, field (campo do PATCH), option (campo das opções
   * do catálogo), unit ("h" = horas), readonly e, nas personalizadas (custom:<chave>), options.
   */
  function specOf(column) {
    const key = String(column?.key ?? '');
    const readonly = Boolean(column?.readonly);
    if (key.startsWith('custom:')) return {custom:column.customKey ?? key.slice(7), kind:TYPE_KINDS[column.type] || 'text', max:column.type === 'long_text' ? 5000 : 255, readonly};
    const base = FIXED[key] || BY_API[key];
    if (!base) return {prop:key, kind:column?.type === 'time_tracking' ? 'timer' : 'readonly', readonly:true};
    const kind = base.kind === 'number' && column?.unit === 'h' ? 'hours' : base.kind;
    return {...base, kind, api:column?.field || base.api, field:column?.option || base.field, readonly:readonly || !base.api};
  }

  function valueOf(task, spec) {
    if (spec.custom !== undefined) return task.custom?.[spec.custom] ?? null;
    return task[spec.prop] ?? null;
  }

  /** Opções de um campo com cor: as do catálogo (campos fixos) ou as da coluna personalizada. */
  function optionsOf(task, spec, column) {
    const list = spec.custom !== undefined ? (column.options || []) : (catalog?.fields?.[spec.field] || []);
    return list.map(option => (typeof option === 'string' ? {label:option, color:null} : {label:option.label ?? option.name ?? String(option.value ?? ''), color:option.color || null}));
  }

  const colorOf = (task, spec, column, label) => optionsOf(task, spec, column).find(option => option.label === label)?.color || NEUTRAL;

  function initials(name) { return String(name).split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase() || '?'; }
  function avatarColor(name) { let hash = 0; for (const char of String(name)) hash = (hash * 31 + char.charCodeAt(0)) >>> 0; return AVATAR_COLORS[hash % AVATAR_COLORS.length]; }
  function avatar(person) {
    const name = person.name || '?';
    const inner = person.avatarUrl ? `<img class="av-photo" src="${escape(person.avatarUrl)}" alt="" loading="lazy">`
      : window.Avatars ? Avatars.inner(name, initials(name)) : escape(initials(name));
    return `<span class="bc-avatar" style="background:${avatarColor(name)}" title="${escape(name)}">${inner}</span>`;
  }

  /** Pessoas da célula: objetos {id, name} ou ids (colunas personalizadas), resolvidos pela lista de pessoas. */
  function peopleOf(task, value) {
    return (Array.isArray(value) ? value : []).map(entry => {
      const id = typeof entry === 'object' && entry !== null ? entry.id : entry;
      const known = users().find(user => String(user.id) === String(id));
      return {id:Number(id), name:known?.name || entry?.name || `#${id}`, avatarUrl:known?.avatarUrl || null};
    });
  }

  const peopleIds = value => (Array.isArray(value) ? value : []).map(entry => Number(typeof entry === 'object' && entry !== null ? entry.id : entry));
  const sprintIds = value => (Array.isArray(value) ? value : []).map(entry => Number(typeof entry === 'object' && entry !== null ? entry.id : entry));
  const numberText = (value, digits = 2) => Number(value).toLocaleString('pt-BR', {maximumFractionDigits:digits});
  const formatHours = value => (typeof window.BoardColumns?.formatHours === 'function'
    ? window.BoardColumns.formatHours(value)
    : `${numberText(value)} horas`);
  const linkUrl = value => (value && typeof value === 'object' ? value.url : value) || '';
  const linkText = value => (value && typeof value === 'object' ? value.text || value.url : value) || '';
  const timelineEnds = value => {
    if (!value || typeof value !== 'object') return {start:'', end:'', keys:['start', 'end']};
    const keys = 'from' in value || 'to' in value ? ['from', 'to'] : ['start', 'end'];
    return {start:value[keys[0]] || '', end:value[keys[1]] || '', keys};
  };

  // ── Duração (rastreamento de tempo) ─────────────────────────────────────────
  const pad = number => String(number).padStart(2, '0');
  /** Relógio do cronômetro: 1:05:09. */
  function formatClock(seconds) {
    const total = Math.max(0, Math.floor(seconds));
    return `${Math.floor(total / 3600)}:${pad(Math.floor(total % 3600 / 60))}:${pad(total % 60)}`;
  }
  /** Total encerrado: 1h 05m, 25m, 40s. */
  function formatDuration(seconds) {
    const total = Math.max(0, Math.floor(seconds || 0));
    if (!total) return '';
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor(total % 3600 / 60);
    if (!hours && !minutes) return `${total}s`;
    return hours ? `${hours}h ${pad(minutes)}m` : `${minutes}m`;
  }
  /** Duração digitada em minutos: "1h30", "1h 30m", "90m", "1:30" ou horas decimais ("1,5"). */
  function parseDuration(text) {
    const value = String(text || '').trim().toLowerCase().replace(/\s+/g, '');
    if (!value) return null;
    let match;
    let minutes = null;
    if ((match = value.match(/^(\d{1,3}):(\d{1,2})$/))) minutes = Number(match[1]) * 60 + Number(match[2]);
    else if ((match = value.match(/^(\d{1,3})h(\d{1,2})$/))) minutes = Number(match[1]) * 60 + Number(match[2]);
    else if ((match = value.match(/^(?:(\d{1,3}(?:[.,]\d+)?)h)?(?:(\d{1,4})m(?:in)?)?$/)) && (match[1] || match[2])) minutes = Number(String(match[1] || 0).replace(',', '.')) * 60 + Number(match[2] || 0);
    else if (/^\d{1,3}(?:[.,]\d+)?$/.test(value)) minutes = Number(value.replace(',', '.')) * 60;
    return minutes === null || !Number.isFinite(minutes) || minutes <= 0 ? null : Math.round(minutes);
  }

  function elapsedSince(iso) { return Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000); }

  /** Atualiza a cada segundo os cronômetros rodando na página (células e modal): data-bc-tick-since + base. */
  function tick() {
    document.querySelectorAll('[data-bc-tick-since]').forEach(node => {
      node.textContent = formatClock(Number(node.dataset.bcTickBase || 0) + elapsedSince(node.dataset.bcTickSince));
    });
  }
  function ensureTicker() { if (!ticker) ticker = setInterval(tick, 1000); }

  /** Total e cronômetro da task, para a célula e o modal. */
  function timerHtml(tracking, canTrack) {
    const seconds = Number(tracking?.seconds || 0);
    const since = tracking?.runningSince || null;
    if (since) ensureTicker();
    const total = since ? formatClock(seconds + elapsedSince(since)) : formatDuration(seconds);
    const button = canTrack
      ? `<button type="button" class="bc-timer-btn" data-bc-timer="${since ? 'stop' : 'start'}" title="${since ? 'Parar o cronômetro' : 'Iniciar o cronômetro'}" aria-label="${since ? 'Parar o cronômetro' : 'Iniciar o cronômetro'}">${since ? '■' : '▶'}</button>` : '';
    return `<span class="bc-timer ${since ? 'running' : ''}">${button}<span class="bc-timer-total" data-bc-tick-base="${seconds}" ${since ? `data-bc-tick-since="${escape(since)}"` : ''}>${escape(total)}</span></span>`;
  }

  // ── Desenho ─────────────────────────────────────────────────────────────────
  function display(task, spec, column) {
    const value = valueOf(task, spec);
    const empty = value === null || value === '' || (Array.isArray(value) && !value.length);
    switch (spec.kind) {
      case 'id': return `<span class="bc-code">#${escape(task.id)}</span>`;
      case 'timer': return timerHtml(task.timeTracking, Boolean(task.can?.edit) && !task.deletedAt);
      case 'checkbox': return `<span class="bc-check ${value ? 'on' : ''}" role="checkbox" aria-checked="${Boolean(value)}">${value ? '✓' : ''}</span>`;
      case 'option': return empty ? '<span class="bc-chip bc-chip-empty"></span>'
        : `<span class="bc-chip" style="--bc:${escape(colorOf(task, spec, column, value))}">${escape(value)}</span>`;
      default: break;
    }
    if (spec.kind === 'people' && empty) {
      const historical = spec.prop === 'assignees' ? task.historicalAssignees || [] : [];
      return historical.length ? `<span class="bc-muted" title="Responsáveis no Monday, ainda sem conta vinculada no Metrics">${escape(historical.join(', '))}</span>` : '<span class="bc-avatar bc-avatar-empty" aria-hidden="true"></span>';
    }
    if (empty) return '';
    switch (spec.kind) {
      case 'people': {
        const people = peopleOf(task, value);
        const extra = people.length > 3 ? `<span class="bc-avatar bc-avatar-more">+${people.length - 3}</span>` : '';
        return `<span class="bc-people" title="${escape(people.map(person => person.name).join(', '))}">${people.slice(0, 3).map(avatar).join('')}${extra}</span>`;
      }
      case 'sprints': return `<span class="bc-text">${escape(value.map(sprint => (typeof sprint === 'object' ? (sprint.number ? `S${sprint.number}` : sprint.name) : `#${sprint}`)).join(', '))}</span>`;
      case 'epic': return `<span class="bc-text">◈ ${escape(typeof value === 'object' ? value.name : value)}</span>`;
      case 'hours': return `<span class="bc-num">${escape(formatHours(value))}</span>`;
      case 'number': return `<span class="bc-num">${escape(numberText(value, 4))}</span>`;
      case 'date': return `<span class="bc-text">${escape(brDate(value))}</span>`;
      case 'link': {
        const url = linkUrl(value);
        return /^https?:\/\//i.test(url) ? `<a class="bc-link" href="${escape(url)}" target="_blank" rel="noopener">${escape(linkText(value))}</a>` : `<span class="bc-text">${escape(linkText(value))}</span>`;
      }
      case 'email': return `<a class="bc-link" href="mailto:${escape(value)}">${escape(value)}</a>`;
      case 'phone': return `<a class="bc-link" href="tel:${escape(String(value).replace(/[^\d+]/g, ''))}">${escape(value)}</a>`;
      case 'timeline': {
        const {start, end} = timelineEnds(value);
        return start || end ? `<span class="bc-timeline">${escape([brDate(start).slice(0, 5), brDate(end).slice(0, 5)].filter(Boolean).join(' – '))}</span>` : '';
      }
      case 'tags': return `<span class="bc-tags">${value.map(tag => `<span class="bc-tag">${escape(typeof tag === 'object' ? tag.label ?? tag.name : tag)}</span>`).join('')}</span>`;
      case 'longtext': return `<span class="bc-text" title="${escape(value)}">${escape(String(value).replace(/\s+/g, ' '))}</span>`;
      case 'readonly': {
        const text = typeof window.BoardColumns?.text === 'function' ? window.BoardColumns.text(task, column.key) : (typeof value === 'object' ? value.name ?? JSON.stringify(value) : value);
        return `<span class="bc-text" title="${escape(text)}">${escape(text)}</span>`;
      }
      default: return `<span class="bc-text" title="${escape(value)}">${escape(typeof value === 'object' ? JSON.stringify(value) : value)}</span>`;
    }
  }

  /** HTML da célula. `editable: false` força só leitura; senão vale a permissão da task (task.can.edit). */
  function render(task, column, {editable = true} = {}) {
    if (!task || !column) return '';
    tasks.set(String(task.id), task);
    columns.set(String(column.key), column);
    const spec = specOf(column);
    const canEdit = editable !== false && Boolean(task.can?.edit) && !task.deletedAt && !spec.readonly && !['id', 'readonly', 'timer'].includes(spec.kind);
    if (catalog === null && ['option', 'people'].includes(spec.kind) && spec.custom === undefined) preload().catch(() => {});
    return `<div class="bc-cell bc-${spec.kind} ${canEdit ? 'bc-editable' : ''}" data-bc-task="${escape(task.id)}" data-bc-col="${escape(column.key)}" data-bc-editable="${editable === false ? '0' : '1'}"${canEdit ? ` tabindex="0" title="${escape(column.label || '')}: clique para alterar"` : ''}>${display(task, spec, column)}</div>`;
  }

  function rerender(cell, task = tasks.get(cell.dataset.bcTask)) {
    const column = columns.get(cell.dataset.bcCol);
    if (!task || !column || !cell.isConnected) return;
    const holder = document.createElement('div');
    holder.innerHTML = render(task, column, {editable:cell.dataset.bcEditable !== '0'});
    const fresh = holder.firstElementChild;
    cell.replaceWith(fresh);
    return fresh;
  }

  /** Redesenha todas as células da task na página (ex.: o tempo real muda junto com o cronômetro). */
  function updateTask(task) {
    tasks.set(String(task.id), task);
    document.querySelectorAll(`.bc-cell[data-bc-task="${CSS.escape(String(task.id))}"]`).forEach(cell => { if (editing?.cell !== cell) rerender(cell, task); });
  }

  function refreshOptionCells() {
    document.querySelectorAll('.bc-cell').forEach(cell => {
      if (editing?.cell !== cell && (cell.classList.contains('bc-option') || cell.classList.contains('bc-people'))) rerender(cell);
    });
  }

  // ── Avisos ──────────────────────────────────────────────────────────────────
  function toast(text, kind = '') {
    if (window.TaskViews?.toast) { window.TaskViews.toast(text, kind); return; }
    let box = document.getElementById('bc-toast');
    if (!box) { box = document.createElement('div'); box.id = 'bc-toast'; box.setAttribute('role', 'status'); document.body.appendChild(box); }
    box.textContent = text;
    box.className = `bc-toast show ${kind}`;
    clearTimeout(box.hideTimer);
    box.hideTimer = setTimeout(() => { box.className = 'bc-toast'; }, 3500);
  }

  // ── Gravação ────────────────────────────────────────────────────────────────
  const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

  function comparable(spec, value) {
    if (spec.kind === 'people') return peopleIds(value).sort();
    if (spec.kind === 'sprints') return sprintIds(value).sort();
    if (spec.kind === 'epic') return value && typeof value === 'object' ? value.id : value;
    if (['hours', 'number'].includes(spec.kind)) return value === null || value === '' ? null : Number(value);
    return value === '' ? null : value;
  }

  async function save(cell, value) {
    const task = tasks.get(cell.dataset.bcTask);
    const column = columns.get(cell.dataset.bcCol);
    const spec = specOf(column);
    const onSaved = cell.closest('[data-bc-bound]')?.bcOnSaved;
    closeEditor(false);
    if (same(comparable(spec, valueOf(task, spec)), comparable(spec, value))) { rerender(cell); return; }
    const body = spec.custom !== undefined ? {custom:{[spec.custom]: value}} : {[spec.api]: value};
    // Mostra o novo valor enquanto grava; se o servidor recusar, volta o anterior.
    const preview = spec.custom !== undefined ? {...task, custom:{...(task.custom || {}), [spec.custom]: value}}
      : {...task, [spec.prop]: spec.kind === 'people' ? peopleOf(task, value) : spec.kind === 'epic' ? (catalog?.epics || []).find(epic => epic.id === value) || null
        : spec.kind === 'sprints' ? (sprints || []).filter(sprint => value.includes(sprint.id)) : value};
    const shown = rerender(cell, preview);
    shown?.classList.add('bc-saving');
    tasks.set(String(task.id), task);
    try {
      const result = await patchTask(task, body);
      if (result === null) { updateTask(task); return; }
      updateTask(result.task);
      if (typeof onSaved === 'function') onSaved(result.task);
    } catch (error) {
      updateTask(task);
      toast(error.message, 'error');
    }
  }

  async function timer(cell, action) {
    const task = tasks.get(cell.dataset.bcTask);
    if (!task) return;
    const onSaved = cell.closest('[data-bc-bound]')?.bcOnSaved;
    cell.querySelector('[data-bc-timer]')?.setAttribute('disabled', '');
    try {
      const result = await request(`/api/tasks/${encodeURIComponent(task.id)}/timer/${action}`, 'POST');
      [result.task, ...(result.stoppedTasks || [])].forEach(changed => {
        updateTask(changed);
        if (typeof onSaved === 'function') onSaved(changed);
      });
      document.dispatchEvent(new CustomEvent('metrics:timer-changed', {detail:{task:result.task, stoppedTasks:result.stoppedTasks || []}}));
      if (action === 'start' && result.stoppedTasks?.length) toast(`Cronômetro de #${result.stoppedTasks.map(other => other.id).join(', #')} parado; agora rodando em #${task.id}.`, 'success');
    } catch (error) {
      updateTask(task);
      toast(error.message, 'error');
    }
  }

  // ── Editores ────────────────────────────────────────────────────────────────
  function closeEditor(restore = true) {
    const current = editing;
    if (!current) return;
    editing = null;
    current.popover?.remove();
    document.removeEventListener('mousedown', current.outside, true);
    if (restore) rerender(current.cell);
  }

  /** Valor digitado no editor em linha, no formato da API; `undefined` quando inválido (aviso já mostrado). */
  function readInline(spec, input) {
    const raw = input.value.trim();
    if (spec.required && !raw) { toast('Informe o nome da task.', 'error'); return undefined; }
    if (!raw) return null;
    if (['hours', 'number'].includes(spec.kind)) {
      const number = Number(raw.replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.'));
      if (!Number.isFinite(number)) { toast('Informe um número.', 'error'); return undefined; }
      return number;
    }
    if (spec.kind === 'link') {
      const original = valueOf(tasks.get(editing.cell.dataset.bcTask), spec);
      return original && typeof original === 'object' ? {...original, url:raw, text:original.text && original.text !== original.url ? original.text : raw} : raw;
    }
    return raw;
  }

  function openInline(cell, spec) {
    const task = tasks.get(cell.dataset.bcTask);
    const value = valueOf(task, spec);
    const attrs = `class="bc-input" aria-label="${escape(columns.get(cell.dataset.bcCol)?.label || '')}"`;
    let field;
    if (spec.kind === 'longtext') field = `<textarea ${attrs} rows="3" maxlength="${spec.max}">${escape(value || '')}</textarea>`;
    else if (spec.kind === 'date') field = `<input ${attrs} type="date" value="${escape(value || '')}">`;
    else if (['hours', 'number'].includes(spec.kind)) field = `<input ${attrs} type="text" inputmode="decimal" value="${value === null ? '' : escape(String(value).replace('.', ','))}">`;
    else {
      const type = {email:'email', phone:'tel', link:'url'}[spec.kind] || 'text';
      field = `<input ${attrs} type="${type}" maxlength="${spec.max || 255}" value="${escape(spec.kind === 'link' ? linkUrl(value) : value || '')}">`;
    }
    cell.classList.add('bc-editing');
    cell.innerHTML = field;
    const input = cell.querySelector('.bc-input');
    editing = {cell, spec, input};
    input.focus();
    if (input.select && input.type !== 'date') input.select();
    input.addEventListener('keydown', event => {
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeEditor(); return; }
      if (event.key === 'Enter' && !(spec.kind === 'longtext' && event.shiftKey)) { event.preventDefault(); commitInline(); }
    });
    input.addEventListener('blur', () => { if (editing?.input === input) commitInline(); });
  }

  function commitInline() {
    const {cell, spec, input} = editing;
    const value = readInline(spec, input);
    if (value === undefined) { closeEditor(); return; }
    save(cell, value);
  }

  function placePopover(popover, cell) {
    const rect = cell.getBoundingClientRect();
    document.body.appendChild(popover);
    const width = popover.offsetWidth;
    const height = popover.offsetHeight;
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
    const below = rect.bottom + 4 + height <= window.innerHeight - 8;
    popover.style.left = `${left}px`;
    popover.style.top = `${below ? rect.bottom + 4 : Math.max(8, rect.top - height - 4)}px`;
  }

  /** Editor em balão (opções, pessoas, sprints, épico, tags, período): Esc cancela; clicar fora salva as escolhas múltiplas. */
  async function openPopover(cell, spec) {
    const task = tasks.get(cell.dataset.bcTask);
    const column = columns.get(cell.dataset.bcCol);
    const popover = document.createElement('div');
    popover.className = `bc-pop bc-pop-${spec.kind}`;
    popover.setAttribute('role', 'dialog');
    popover.setAttribute('aria-label', column.label || '');
    popover.innerHTML = '<div class="bc-pop-note">Carregando opções...</div>';
    const state = {cell, spec, popover, selection:null};
    state.outside = event => { if (!popover.contains(event.target) && !cell.contains(event.target)) commitPopover(); };
    editing = state;
    cell.classList.add('bc-editing');
    placePopover(popover, cell);
    document.addEventListener('mousedown', state.outside, true);
    popover.addEventListener('keydown', event => {
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeEditor(); cell.focus?.(); }
      if (event.key === 'Enter' && state.labels) { event.preventDefault(); return; }
      if (event.key === 'Enter' && event.target.matches('input:not([type=checkbox])') && !event.target.matches('[data-bc-search]')) { event.preventDefault(); commitPopover(); }
    });
    popover.addEventListener('click', event => popoverClick(event, state));
    popover.addEventListener('input', event => {
      if (state.labels && event.target.matches('[data-bc-label]')) { state.labels[Number(event.target.dataset.bcLabel)].label = event.target.value; return; }
      if (!event.target.matches('[data-bc-search]')) return;
      const query = normalize(event.target.value);
      popover.querySelectorAll('[data-bc-person]').forEach(row => { row.hidden = !normalize(row.textContent).includes(query); });
    });
    try {
      if (spec.custom === undefined || spec.kind === 'people') await preload();
      else if (spec.kind === 'sprints') await loadSprints();
    } catch (error) {
      if (editing === state) { closeEditor(); toast(error.message, 'error'); }
      return;
    }
    if (editing !== state) return;
    popover.innerHTML = popoverBody(task, spec, column, state);
    placePopover(popover, cell);
    popover.querySelector('[data-bc-search], input, button')?.focus();
  }

  function popoverBody(task, spec, column, state) {
    const value = valueOf(task, spec);
    switch (spec.kind) {
      case 'option': {
        const scoped = spec.custom === undefined && spec.field === 'status' && statusScope;
        const options = optionsOf(task, spec, column).filter(option => !scoped || statusScope.includes(option.label));
        return `<div class="bc-options" role="listbox">${options.map(option => `<button type="button" role="option" class="bc-option-btn" data-bc-pick="${escape(option.label)}" aria-selected="${option.label === value}" style="--bc:${escape(option.color || NEUTRAL)}">${escape(option.label)}</button>`).join('')
          || '<div class="bc-pop-note">Nenhuma opção cadastrada.</div>'}</div>
          ${value ? '<button type="button" class="bc-pop-clear" data-bc-pick="">Limpar</button>' : ''}${editLabelsButton(task, spec, column)}`;
      }
      case 'people': {
        state.selection = new Set(peopleIds(value));
        return `<input class="bc-input" type="search" placeholder="Buscar pessoa" aria-label="Buscar pessoa" data-bc-search>
          <div class="bc-person-list">${users().map(user => `<label class="bc-person" data-bc-person><input type="checkbox" value="${escape(user.id)}" ${state.selection.has(Number(user.id)) ? 'checked' : ''}>${avatar(user)}<span>${escape(user.name)}</span></label>`).join('') || '<div class="bc-pop-note">Nenhuma pessoa.</div>'}</div>
          <div class="bc-pop-actions"><button type="button" class="bc-pop-save" data-bc-save>Salvar</button><button type="button" class="bc-pop-clear" data-bc-cancel>Cancelar</button></div>`;
      }
      case 'sprints': {
        state.selection = new Set(sprintIds(value));
        const list = [...(sprints || [])].sort((a, b) => b.number - a.number);
        return `<div class="bc-person-list">${list.map(sprint => `<label class="bc-person"><input type="checkbox" value="${escape(sprint.id)}" ${state.selection.has(sprint.id) ? 'checked' : ''}><span>${escape(sprint.name || `Sprint ${sprint.number}`)}${sprint.isCurrent ? ' · atual' : sprint.completedAt ? ' · encerrada' : ''}</span></label>`).join('') || '<div class="bc-pop-note">Nenhuma sprint cadastrada.</div>'}</div>
          <div class="bc-pop-actions"><button type="button" class="bc-pop-save" data-bc-save>Salvar</button><button type="button" class="bc-pop-clear" data-bc-cancel>Cancelar</button></div>`;
      }
      case 'epic': {
        const epics = [...(catalog?.epics || [])];
        if (value && typeof value === 'object' && !epics.some(epic => epic.id === value.id)) epics.unshift(value);
        const current = value && typeof value === 'object' ? value.id : value;
        return `<div class="bc-options" role="listbox">${epics.map(epic => `<button type="button" role="option" class="bc-option-btn bc-option-plain" data-bc-pick="${escape(epic.id)}" aria-selected="${epic.id === current}">◈ ${escape(epic.name)}</button>`).join('') || '<div class="bc-pop-note">Nenhum épico.</div>'}</div>
          ${current ? '<button type="button" class="bc-pop-clear" data-bc-pick="">Sem épico</button>' : ''}`;
      }
      case 'tags': {
        const tags = (Array.isArray(value) ? value : []).map(tag => (typeof tag === 'object' ? tag.label ?? tag.name : tag));
        state.selection = new Set(tags);
        const known = [...new Set([...optionsOf(task, spec, column).map(option => option.label), ...tags])];
        return `<div class="bc-person-list">${known.map(tag => `<label class="bc-person"><input type="checkbox" value="${escape(tag)}" ${state.selection.has(tag) ? 'checked' : ''}><span class="bc-tag">${escape(tag)}</span></label>`).join('')}</div>
          <input class="bc-input" type="text" maxlength="60" placeholder="Nova tag (Enter)" aria-label="Nova tag" data-bc-new-tag>
          <div class="bc-pop-actions"><button type="button" class="bc-pop-save" data-bc-save>Salvar</button><button type="button" class="bc-pop-clear" data-bc-cancel>Cancelar</button></div>${editLabelsButton(task, spec, column)}`;
      }
      case 'timeline': {
        const {start, end} = timelineEnds(value);
        return `<label class="bc-pop-field">Início<input class="bc-input" type="date" name="start" value="${escape(start)}"></label>
          <label class="bc-pop-field">Fim<input class="bc-input" type="date" name="end" value="${escape(end)}"></label>
          <div class="bc-pop-actions"><button type="button" class="bc-pop-save" data-bc-save>Salvar</button><button type="button" class="bc-pop-clear" data-bc-pick="">Limpar</button></div>`;
      }
      default: return '';
    }
  }

  // ── Editor de etiquetas (status e etiquetas) ─────────────────────────────────
  /** Paleta das etiquetas, nas cores do Monday. */
  const PALETTE = ['#00c875', '#9cd326', '#cab641', '#ffcb00', '#fdab3d', '#ff642e', '#e2445c', '#ff158a', '#ff5ac4', '#784bd1',
    '#a25ddc', '#0086c0', '#579bfc', '#66ccff', '#037f4c', '#bb3354', '#7f5347', '#401694', '#5559df', '#c4c4c4', '#808080', '#333333'];
  const LABEL_FIELDS = ['status', 'type', 'priority', 'planned'];

  /** Quem gerencia as colunas edita as etiquetas: das fixas com opções (status, tipo, prioridade, planejada) e das personalizadas de status/etiquetas. */
  function canEditLabels(task, spec, column) {
    if (!column?.id || !catalog?.canManageColumns) return false;
    return spec.custom !== undefined ? ['status', 'tags'].includes(column.type) : LABEL_FIELDS.includes(spec.field);
  }

  function editLabelsButton(task, spec, column) {
    return canEditLabels(task, spec, column) ? '<button type="button" class="bc-pop-edit" data-bc-edit-labels>✎ Editar etiquetas</button>' : '';
  }

  function labelsEditorHtml(state) {
    return `<div class="bc-pop-title">Editar etiquetas</div>
      <div class="bc-label-list">${state.labels.map((label, index) => `<div class="bc-label-row">
          <button type="button" class="bc-label-color" data-bc-color="${index}" style="--bc:${escape(label.color || NEUTRAL)}" aria-label="Cor de ${escape(label.label)}" title="Trocar a cor"></button>
          <input class="bc-input" data-bc-label="${index}" maxlength="80" value="${escape(label.label)}" aria-label="Nome da etiqueta">
          <button type="button" class="bc-label-btn" data-bc-move="${index}" data-dir="-1" aria-label="Subir" ${index === 0 ? 'disabled' : ''}>↑</button>
          <button type="button" class="bc-label-btn" data-bc-move="${index}" data-dir="1" aria-label="Descer" ${index === state.labels.length - 1 ? 'disabled' : ''}>↓</button>
          <button type="button" class="bc-label-btn" data-bc-remove="${index}" aria-label="Remover etiqueta" title="Remover (as tasks mantêm o valor)">✕</button>
        </div>${state.paletteFor === index ? `<div class="bc-palette">${PALETTE.map(color => `<button type="button" class="bc-swatch" data-bc-swatch="${color}" style="--bc:${color}" aria-label="Cor ${color}"></button>`).join('')}</div>` : ''}`).join('')}</div>
      <button type="button" class="bc-pop-clear bc-label-add" data-bc-add-label>+ Nova etiqueta</button>
      <div class="bc-pop-note">Renomear troca também o valor em todas as tasks.</div>
      <div class="bc-pop-actions"><button type="button" class="bc-pop-save" data-bc-apply>Aplicar</button><button type="button" class="bc-pop-clear" data-bc-cancel>Cancelar</button></div>`;
  }

  function renderLabelsEditor(state, focusIndex) {
    state.popover.innerHTML = labelsEditorHtml(state);
    state.popover.classList.add('bc-pop-labels');
    placePopover(state.popover, state.cell);
    if (focusIndex !== undefined) state.popover.querySelector(`[data-bc-label="${focusIndex}"]`)?.focus();
  }

  /** Grava a lista (POST /api/board-columns/{id}/labels) e avisa a tela para recarregar opções e tasks. */
  async function applyLabels(state) {
    const column = columns.get(state.cell.dataset.bcCol);
    const options = state.labels.map(label => ({label:label.label.trim(), color:label.color || null, from:label.from || null})).filter(label => label.label);
    state.popover.querySelector('[data-bc-apply]')?.setAttribute('disabled', '');
    try {
      const result = await request(`/api/board-columns/${encodeURIComponent(column.id)}/labels`, 'POST', {options});
      if (state.spec.custom !== undefined) column.options = result.options;
      else if (catalog?.fields) catalog.fields[state.spec.field] = result.options;
      closeEditor();
      toast('Etiquetas salvas.', 'success');
      const renames = Object.fromEntries(options.filter(label => label.from && label.from !== label.label).map(label => [label.from, label.label]));
      document.dispatchEvent(new CustomEvent('metrics:board-labels-changed', {detail:{column:column.key, renames}}));
    } catch (error) {
      state.popover.querySelector('[data-bc-apply]')?.removeAttribute('disabled');
      toast(error.message, 'error');
    }
  }

  /** Cliques no modo de edição de etiquetas; devolve true quando tratou o clique. */
  function labelsClick(event, state) {
    const target = event.target;
    if (target.closest('[data-bc-edit-labels]')) {
      const task = tasks.get(state.cell.dataset.bcTask);
      state.labels = optionsOf(task, state.spec, columns.get(state.cell.dataset.bcCol)).map(option => ({label:option.label, color:option.color, from:option.label}));
      state.paletteFor = null;
      renderLabelsEditor(state);
      return true;
    }
    if (!state.labels) return false;
    const color = target.closest('[data-bc-color]');
    const swatch = target.closest('[data-bc-swatch]');
    const move = target.closest('[data-bc-move]');
    const remove = target.closest('[data-bc-remove]');
    if (color) { const index = Number(color.dataset.bcColor); state.paletteFor = state.paletteFor === index ? null : index; renderLabelsEditor(state); }
    else if (swatch && state.paletteFor !== null) { state.labels[state.paletteFor].color = swatch.dataset.bcSwatch; state.paletteFor = null; renderLabelsEditor(state); }
    else if (move) {
      const index = Number(move.dataset.bcMove);
      const to = index + Number(move.dataset.dir);
      if (to >= 0 && to < state.labels.length) [state.labels[index], state.labels[to]] = [state.labels[to], state.labels[index]];
      state.paletteFor = null;
      renderLabelsEditor(state);
    } else if (remove) {
      if (state.labels.length <= 1) { toast('Mantenha pelo menos uma etiqueta.', 'error'); return true; }
      state.labels.splice(Number(remove.dataset.bcRemove), 1);
      state.paletteFor = null;
      renderLabelsEditor(state);
    } else if (target.closest('[data-bc-add-label]')) {
      state.labels.push({label:'Nova etiqueta', color:PALETTE[state.labels.length % PALETTE.length], from:null});
      renderLabelsEditor(state, state.labels.length - 1);
      state.popover.querySelector(`[data-bc-label="${state.labels.length - 1}"]`)?.select();
    } else if (target.closest('[data-bc-apply]')) applyLabels(state);
    else if (target.closest('[data-bc-cancel]')) closeEditor();
    return true;
  }

  function popoverClick(event, state) {
    if (labelsClick(event, state)) return;
    const pick = event.target.closest('[data-bc-pick]');
    if (pick) {
      const raw = pick.dataset.bcPick;
      save(state.cell, raw === '' ? null : state.spec.kind === 'epic' ? Number(raw) : raw);
      return;
    }
    if (event.target.closest('[data-bc-save]')) { commitPopover(); return; }
    if (event.target.closest('[data-bc-cancel]')) closeEditor();
  }

  /** Grava o que foi escolhido no balão (escolhas múltiplas e período); balões de escolha única só fecham. */
  function commitPopover() {
    const state = editing;
    if (!state?.popover) return;
    // No editor de etiquetas só "Aplicar" grava; clicar fora descarta.
    if (state.labels) { closeEditor(); return; }
    const {cell, spec, popover} = state;
    const checked = () => [...popover.querySelectorAll('.bc-person-list input:checked')].map(input => input.value);
    if (spec.kind === 'people' || spec.kind === 'sprints') { save(cell, checked().map(Number)); return; }
    if (spec.kind === 'tags') {
      const typed = popover.querySelector('[data-bc-new-tag]')?.value.trim();
      save(cell, [...new Set([...checked(), ...(typed ? [typed] : [])])]);
      return;
    }
    if (spec.kind === 'timeline') {
      const start = popover.querySelector('[name=start]').value;
      const end = popover.querySelector('[name=end]').value;
      if (start && end && end < start) { toast('O fim do período não pode ser antes do início.', 'error'); return; }
      const {keys} = timelineEnds(valueOf(tasks.get(cell.dataset.bcTask), spec));
      save(cell, start || end ? {[keys[0]]: start || null, [keys[1]]: end || null} : null);
      return;
    }
    closeEditor();
  }

  function openEditor(cell) {
    if (editing?.cell === cell) return;
    if (editing) {
      if (editing.input) commitInline(); else commitPopover();
    }
    const column = columns.get(cell.dataset.bcCol);
    const task = tasks.get(cell.dataset.bcTask);
    if (!column || !task?.can?.edit) return;
    const spec = specOf(column);
    if (spec.kind === 'checkbox') { save(cell, !valueOf(task, spec)); return; }
    if (INLINE.includes(spec.kind)) openInline(cell, spec);
    else openPopover(cell, spec);
  }

  // ── Eventos ─────────────────────────────────────────────────────────────────
  /** Liga as células de um contêiner (delegação): pode ser chamado de novo para trocar o onSaved. */
  function bind(container, onSaved) {
    if (!container) return;
    container.bcOnSaved = onSaved;
    if (container.dataset.bcBound) return;
    container.dataset.bcBound = '1';
    container.addEventListener('click', event => {
      const timerButton = event.target.closest('[data-bc-timer]');
      if (timerButton && container.contains(timerButton)) {
        event.preventDefault();
        event.stopPropagation();
        timer(timerButton.closest('.bc-cell'), timerButton.dataset.bcTimer);
        return;
      }
      if (event.target.closest('a')) return;
      const cell = event.target.closest('.bc-cell.bc-editable');
      if (!cell || !container.contains(cell) || cell.classList.contains('bc-editing')) return;
      event.stopPropagation();
      openEditor(cell);
    });
    container.addEventListener('keydown', event => {
      const cell = event.target.closest?.('.bc-cell.bc-editable');
      if (!cell || event.target !== cell || !['Enter', ' ', 'F2'].includes(event.key)) return;
      event.preventDefault();
      openEditor(cell);
    });
  }

  return {render, bind, setOptions, setStatusScope, preload, updateTask, timerHtml, formatClock, formatDuration, parseDuration, toast,
    columns: columnList, TIME_TRACKING_COLUMN};
})();
