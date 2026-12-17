/* Tela Tarefas: tabela e Kanban da lista única de tasks do próprio Metrics. Demandas, backlog e execução ficam na mesma
 * lista; a etapa guardada em `tasks.board` serve só aos indicadores e não aparece aqui.
 * - Abas de visualização: cada aba guarda modo (Tabela/Kanban), filtros, colunas ocultas, agrupamento, ordenação e
 *   grupos vazios (/api/task-saved-views).
 *   Primeiro as visões padrão, da equipe, na ordem combinada (só quem tem "Gerenciar visões padrão" cria e altera);
 *   depois as pessoais (👤), só de quem criou. Qualquer visão pode ser duplicada como pessoal.
 * - O servidor lembra de cada pessoa: a visão que abre sempre (📌 "Abrir sempre nesta visão"), a última usada e os
 *   ajustes não salvos de cada visão (rascunho, gravado com espera). A aba com ajustes ganha "•" e oferece Restaurar,
 *   Salvar (na pessoal; na padrão só quem gerencia) ou Salvar como visão pessoal.
 * - Filtros no servidor (/api/tasks): filtro avançado `filter` (Onde coluna/operador/valor, E/OU e grupos), pessoas,
 *   busca, arquivadas e o filtro pronto "Sprint ativo". O contador de cada grupo vem do servidor (`group_by`).
 * - Tabela: grupos com contador, seleção em massa, colunas de public/board-columns.js. As células usam
 *   window.BoardCells.render/bind (public/board-cells.js, edição na célula) quando existirem; senão mostram o valor.
 * - Kanban: colunas = status; arrastar muda o status (PATCH).
 * - Grupo por sprint: datas e, na sprint atual, "Concluir sprint" (POST /api/sprints/{id}/complete, levando pendentes).
 * Nada leva ao Monday: o nome da task abre o detalhe padrão (ItemDetail). */
window.Kanban = (() => {
  const el = id => document.getElementById(id);
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const brDate = value => value ? value.slice(0, 10).split('-').reverse().join('/') : '—';
  const NO_STATUS = '__none__';
  const NONE = '__none__';
  const PAGE_SIZE = 200;
  const MAX_PAGES = 10;
  const ROWS_PER_GROUP = 100;
  /** Agrupamentos com contador calculado no servidor (TaskController::GROUPS). */
  const SERVER_GROUPS = ['status', 'type', 'priority', 'planned', 'client', 'module', 'epic', 'createdBy', 'assignees', 'sprints'];
  const CURRENT_SPRINT_RULE = {column:'sprints', operator:'is', value:['current']};
  const AVATAR_COLORS = ['#2563eb', '#7c3aed', '#db2777', '#ea580c', '#059669', '#0891b2', '#4f46e5', '#ca8a04'];
  const GROUP_COLORS = ['#579bfc', '#a25ddc', '#00c875', '#fdab3d', '#e2445c', '#037f4c', '#0086c0', '#9cd326', '#ff642e', '#784bd1'];

  const Columns = () => window.BoardColumns;
  /**
   * Configuração base das visões (sem visão salva: todas as colunas, agrupadas por status). `allBoards` fica sempre
   * true: é a chave antiga das visões, que o servidor ainda guarda.
   */
  const defaultConfig = ({hidden = true, groupBy = 'sprints'} = {}) => ({
    filter:{conjunction:'and', rules:[]}, people:[], search:'', groupBy,
    hiddenColumns:hidden ? (window.BoardColumns?.all() || []).filter(column => column.hidden && !column.fixed).map(column => column.key) : [],
    sort:{key:'position', direction:'asc'}, showEmptyGroups:false, archived:'active', columnOrder:[], collapsedColumns:[], columnWidths:{}, allBoards:true,
  });
  /**
   * Filtro de arquivadas: 'active' (só as não arquivadas, o padrão), 'only' ou 'all'. O booleano das visões antigas vale
   * 'only' (true) ou 'active'.
   */
  const archivedMode = value => ['active', 'only', 'all'].includes(value) ? value : value === true || value === 1 || value === '1' || value === 'true' ? 'only' : 'active';
  /** Mapa slug do endereço => nome da visão padrão (DashboardController::TASK_TABS); este é o reserva sem o servidor. */
  const TASK_TABS = () => window.TASK_TABS || {visao360:'Visão 360°', triagem:'Triagem', roadmap:'Roadmap', backlog:'Backlog', 'sprint-atual':'Sprint atual', suporte:'Suporte'};
  /** Visões padrão cujo seletor de status só oferece os status de sprint (TaskStatuses::SPRINT). */
  const SPRINT_VIEWS = ['Sprint atual', 'Suporte'];
  /** Espera (ms) antes de gravar no servidor os ajustes não salvos da visão. */
  const DRAFT_DELAY = 800;

  let sprintCollapsePeopleSig = '';

  const state = {
    active:false, started:false, mode:'list', config:defaultConfig(),
    options:null, tasks:[], total:0, groupCounts:null, sprints:[], sprintMeta:{}, sprintGroups:null, views:[], viewId:'', baseline:'',
    selected:new Set(), collapsed:new Set(), groupLimits:{}, pop:null, dragging:null, loading:false, request:0,
    searchTimer:null, filterTimer:null, cellsBound:false, completing:null, dragColumn:null, columnAdmin:null, optionsRequest:0,
    overrides:new Map(), editSeq:0,
    preferences:{defaultViewId:null, lastViewId:null}, drafts:new Map(), draftSig:'', draftTimer:null, canManageDefaultViews:false, initialViewId:null,
  };

  // ── Comunicação ─────────────────────────────────────────────────────────────
  async function request(url, method = 'GET', body) {
    return readResponse(await send(url, method, body));
  }

  function send(url, method = 'GET', body) {
    return fetch(url, {
      method,
      headers:{'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''},
      body:body === undefined ? undefined : JSON.stringify(body),
    });
  }

  /**
   * Muda o status de uma task. Se o status escolhido tira o card da sprint, o servidor responde 409 (leaves_sprint) e o
   * window.SprintExit (public/sprint-exit.js) avisa e reenvia com confirm_leave_sprint; devolve null se a pessoa cancelar.
   * Sem o SprintExit carregado, o pedido vai uma vez e o 409 aparece como erro.
   */
  async function requestSprintChange(url, method, body, task = null) {
    const exit = window.SprintExit?.request ?? (fn => fn({}));
    const response = await exit(extra => send(url, method, {...body, ...(extra || {})}), task, body.status ?? (body.field === 'status' ? body.value : null));
    if (response === null || response === undefined || response.sprintExitCanceled) return null;
    return response instanceof Response ? readResponse(response) : response;
  }

  async function patchStatus(task, status) {
    return requestSprintChange(`/api/tasks/${task.id}`, 'PATCH', {status}, task);
  }

  async function readResponse(response) {
    if (response.redirected && new URL(response.url).pathname === '/login') { location.assign('/login'); throw new Error('Sessão encerrada. Faça login novamente.'); }
    const result = await response.json().catch(() => ({}));
    if (response.status === 403) throw new Error('Você não tem permissão para esta ação.');
    if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Falha na comunicação com o servidor.');
    return result;
  }

  function toast(text, kind = '') {
    if (window.TaskViews?.toast) { window.TaskViews.toast(text, kind); return; }
    showError(kind === 'error' ? text : '');
  }

  function showError(text) {
    el('kb-error').textContent = text;
    el('kb-error').hidden = !text;
  }

  // ── Permissões ──────────────────────────────────────────────────────────────
  const can = action => Boolean(state.options?.can?.[action]);
  const canManageSprints = () => Boolean(state.options?.canManageSprints);

  // ── Configuração da visualização ────────────────────────────────────────────
  const clone = value => JSON.parse(JSON.stringify(value));

  /** Larguras por coluna ({chave: px}); o servidor devolve [] quando está vazio, e valor inválido é descartado. */
  const cleanWidths = widths => Object.fromEntries(Object.entries(widths && !Array.isArray(widths) ? widths : {})
    .filter(([, width]) => Number.isFinite(Number(width)) && Number(width) > 0).map(([key, width]) => [key, Math.round(Number(width))]));

  /**
   * Configuração de uma aba salva (ou dos ajustes não salvos dela); as visões antigas (só com `filters`) viram condições
   * do filtro avançado. Ordenar ou agrupar pelo antigo "Quadro" volta ao padrão.
   */
  function configFromView(view) {
    const base = defaultConfig();
    const saved = view.config || {};
    if (Object.keys(saved).length) {
      return {
        ...base, ...clone(saved),
        filter:saved.filter?.rules ? clone(saved.filter) : base.filter,
        sort:saved.sort?.key && saved.sort.key !== 'board' ? {key:saved.sort.key, direction:saved.sort.direction === 'desc' ? 'desc' : 'asc'} : base.sort,
        people:(saved.people || []).map(Number), hiddenColumns:saved.hiddenColumns || [],
        groupBy:saved.groupBy === 'board' ? 'status' : saved.groupBy ?? '', showEmptyGroups:Boolean(saved.showEmptyGroups), archived:archivedMode(saved.archived), search:saved.search || '',
        columnOrder:saved.columnOrder || [], collapsedColumns:saved.collapsedColumns || [], columnWidths:cleanWidths(saved.columnWidths), allBoards:true,
      };
    }
    const legacy = view.filters || {};
    const rules = [];
    if (legacy.type) rules.push({column:'type', operator:'is', value:[legacy.type]});
    if (legacy.priority) rules.push({column:'priority', operator:'is', value:[legacy.priority]});
    if (legacy.sprint) rules.push({column:'sprints', operator:'is', value:[Number(legacy.sprint)]});
    if (legacy.epic) rules.push({column:'epic', operator:'is', value:[Number(legacy.epic)]});
    return {
      ...base, filter:{conjunction:'and', rules}, people:legacy.assignee ? [Number(legacy.assignee)] : [], search:legacy.search || '',
      archived:archivedMode(legacy.archived), groupBy:view.mode === 'list' ? '' : base.groupBy,
      sort:legacy.sort && legacy.sort !== 'board' ? {key:legacy.sort, direction:legacy.direction === 'desc' ? 'desc' : 'asc'} : base.sort,
    };
  }

  /** Retrato comparável da tela (modo + configuração), para saber se ela difere da aba salva. */
  function snapshot(mode = state.mode, config = state.config) {
    return JSON.stringify({
      mode, filter:config.filter, people:[...config.people].sort(), search:config.search.trim(), hiddenColumns:[...config.hiddenColumns].sort(),
      groupBy:config.groupBy || '', sort:config.sort, showEmptyGroups:Boolean(config.showEmptyGroups), archived:archivedMode(config.archived),
      columnOrder:config.columnOrder || [], collapsedColumns:[...(config.collapsedColumns || [])].sort(),
      columnWidths:Object.fromEntries(Object.entries(cleanWidths(config.columnWidths)).sort()),
    });
  }

  const currentView = () => state.views.find(view => String(view.id) === String(state.viewId)) || null;
  const viewOrder = (a, b) => a.position - b.position || a.name.localeCompare(b.name, 'pt-BR');
  /** Ordem das abas: as visões padrão (ordem da equipe) e depois as pessoais (ordem da pessoa). */
  const sortedViews = () => [...state.views.filter(view => view.shared).sort(viewOrder), ...state.views.filter(view => !view.shared).sort(viewOrder)];
  const firstDefaultView = () => sortedViews()[0] || null;
  const isPinned = view => Boolean(view) && String(state.preferences.defaultViewId) === String(view.id);
  const isDirty = () => snapshot() !== state.baseline;

  function configPayload() {
    const config = state.config;
    return {
      filter:config.filter, people:config.people, search:config.search.trim(), hiddenColumns:config.hiddenColumns,
      groupBy:config.groupBy || null, sort:config.sort, showEmptyGroups:config.showEmptyGroups, archived:archivedMode(config.archived),
      columnOrder:config.columnOrder || [], collapsedColumns:config.collapsedColumns || [], columnWidths:cleanWidths(config.columnWidths), allBoards:true,
    };
  }

  // ── Filtro avançado ─────────────────────────────────────────────────────────
  const hasValue = value => Array.isArray(value) ? value.length > 0 && value.every(item => item !== '' && item !== null) : value !== '' && value !== null && value !== undefined;
  const ruleComplete = rule => rule.column && rule.operator && (!Columns().needsValue(rule.column, rule.operator) || hasValue(rule.value));

  /** Só as condições completas vão para o servidor; as que a pessoa ainda está montando ficam na tela. */
  function cleanFilter(filter) {
    const rules = filter.rules.map(rule => {
      if (rule.rules) {
        const inner = rule.rules.filter(ruleComplete).map(item => ({column:item.column, operator:item.operator, ...(Columns().needsValue(item.column, item.operator) ? {value:item.value} : {})}));
        return inner.length ? {conjunction:rule.conjunction || 'and', rules:inner} : null;
      }
      return ruleComplete(rule) ? {column:rule.column, operator:rule.operator, ...(Columns().needsValue(rule.column, rule.operator) ? {value:rule.value} : {})} : null;
    }).filter(Boolean);
    return {conjunction:filter.conjunction || 'and', rules};
  }

  const countRules = filter => filter.rules.reduce((total, rule) => total + (rule.rules ? rule.rules.filter(ruleComplete).length : ruleComplete(rule) ? 1 : 0), 0);
  const isCurrentSprintRule = rule => rule.column === 'sprints' && rule.operator === 'is' && Array.isArray(rule.value) && rule.value.length === 1 && rule.value[0] === 'current';
  const currentSprintOn = () => state.config.filter.rules.some(isCurrentSprintRule);

  function hasFilters() {
    const config = state.config;
    return countRules(config.filter) > 0 || config.people.length > 0 || config.search.trim() !== '' || archivedMode(config.archived) !== 'active';
  }

  /** Com filtro de responsável na tabela por sprint (fora do catálogo lazy), recolhe tudo exceto a sprint vigente. */
  function maybeInitSprintCollapseForPeople() {
    if (groupBy() !== 'sprints' || usesSprintGroups()) {
      return;
    }
    if (!state.config.people.length) {
      sprintCollapsePeopleSig = '';
      return;
    }
    const sig = `${state.config.people.slice().sort((a, b) => a - b).join(',')}@${state.sprintMeta.currentId ?? ''}`;
    if (sprintCollapsePeopleSig === sig) {
      return;
    }
    sprintCollapsePeopleSig = sig;
    const current = state.sprintMeta.currentId == null ? null : String(state.sprintMeta.currentId);
    state.collapsed.clear();
    orderedSprints().forEach(sprint => {
      const key = String(sprint.id);
      if (key !== current) {
        state.collapsed.add(key);
      }
    });
    if (current !== NONE) {
      state.collapsed.add(NONE);
    }
  }

  // ── Carregamento ────────────────────────────────────────────────────────────
  const groupBy = () => state.mode === 'list' ? (state.config.groupBy || '') : '';
  /** Sem visão aberta, agrupada por sprint e sem filtros: os grupos vêm do catálogo de sprints e só os abertos pedem linhas. */
  const usesSprintGroups = () => !state.viewId && groupBy() === 'sprints' && !hasFilters();
  const filterCount = () => state.loading ? '' : state.sprintGroups && usesSprintGroups()
    ? `${state.tasks.length} task(s) carregada(s)` : `Mostrando ${state.total} task(s)`;

  function query(page) {
    const config = state.config;
    const params = new URLSearchParams({per_page:String(PAGE_SIZE), page:String(page)});
    if (state.mode === 'list') params.set('previews', '1');
    if (config.search.trim()) params.set('search', config.search.trim());
    if (archivedMode(config.archived) !== 'active') params.set('archived', archivedMode(config.archived));
    config.people.forEach(id => params.append('people[]', String(id)));
    const filter = cleanFilter(config.filter);
    if (filter.rules.length) params.set('filter', JSON.stringify(filter));
    if (page === 1 && SERVER_GROUPS.includes(groupBy())) params.set('group_by', groupBy());
    return params;
  }

  /**
   * Edições já gravadas no servidor (arrastar, modal) que uma carga iniciada antes delas ainda traz com os dados
   * velhos: ficam por cima das tasks carregadas até chegar uma carga que começou depois delas.
   * `{removed:true}` tira a task da tela (excluída ou fora do filtro).
   */
  function rememberLocal(id, patch) {
    state.editSeq += 1;
    state.overrides.set(id, {patch:{...(state.overrides.get(id)?.patch || {}), ...patch}, seq:state.editSeq});
  }

  function applyLocal(tasks) {
    if (!state.overrides.size) return tasks;
    return tasks.filter(task => !state.overrides.get(task.id)?.patch.removed)
      .map(task => state.overrides.has(task.id) ? {...task, ...state.overrides.get(task.id).patch} : task);
  }

  /** Tira de vez da tela as tasks que saíram da lista (excluídas ou fora do filtro) e redesenha. */
  function removeLocally(ids) {
    const shown = state.tasks.filter(task => ids.includes(task.id)).length;
    ids.forEach(id => { rememberLocal(id, {removed:true}); state.selected.delete(id); });
    state.tasks = applyLocal(state.tasks);
    state.total = Math.max(0, state.total - shown);
    renderBody();
  }

  /** Tabela principal sem filtros: o catálogo fornece os grupos; só grupos abertos pedem linhas. */
  async function loadSprintTable(ticket, since, catalog) {
    const previous = state.sprintGroups;
    const session = {current:null, expanded:new Set(), groups:new Map()};
    state.sprintGroups = session;
    state.tasks = [];
    state.groupCounts = null;
    state.total = 0;
    renderBody();
    const ready = await (catalog ?? loadSprints());
    if (ticket !== state.request || !usesSprintGroups()) return;
    state.loading = false;
    if (!ready) {
      showError('Não foi possível carregar as sprints.');
      renderBody();
      return;
    }

    state.overrides.forEach((entry, id) => { if (entry.seq <= since) state.overrides.delete(id); });
    session.current = state.sprintMeta.currentId;
    session.expanded = previous && previous.current === session.current ? previous.expanded
      : new Set(session.current == null ? [] : [String(session.current)]);
    const keys = new Set([NONE, ...state.sprints.map(sprint => String(sprint.id))]);
    showError('');
    renderBody();
    await Promise.all([...session.expanded].filter(key => keys.has(key)).map(key => loadSprintGroup(session, key)));
    if (state.sprintGroups !== session || !usesSprintGroups()) return;
    const ids = new Set(state.tasks.map(task => task.id));
    state.selected.forEach(id => { if (!ids.has(id)) state.selected.delete(id); });
    renderBody();
  }

  async function loadSprintGroup(session, key) {
    const cached = session.groups.get(key);
    if (cached?.loading || cached?.count != null) return;
    const group = {loading:true, count:null, error:null};
    session.groups.set(key, group);
    const active = () => state.sprintGroups === session && usesSprintGroups();
    const loadPage = page => {
      const params = new URLSearchParams({per_page:String(PAGE_SIZE), page:String(page), previews:'1'});
      if (key === NONE) params.set('filter', JSON.stringify({conjunction:'and', rules:[{column:'sprints', operator:'empty'}]}));
      else params.set('sprint', key);
      return request(`/api/tasks?${params}`);
    };
    renderBody();
    try {
      const first = await loadPage(1);
      if (!active()) return;
      const pages = Math.min(first.pagination.lastPage, MAX_PAGES);
      const rest = await Promise.all(Array.from({length:pages - 1}, (_, index) => loadPage(index + 2)));
      if (!active()) return;
      const tasks = new Map(state.tasks.map(task => [task.id, task]));
      applyLocal([first, ...rest].flatMap(result => result.tasks)).forEach(task => tasks.set(task.id, task));
      state.tasks = [...tasks.values()];
      group.count = first.pagination.total;
    } catch (error) {
      group.error = error.message;
    } finally {
      group.loading = false;
      if (active()) renderBody();
    }
  }

  /**
   * As páginas depois da primeira vêm em paralelo; na primeira carga, a primeira página já aparece enquanto as demais
   * chegam. A lista final passa pelas edições locais feitas enquanto carregava.
   */
  async function loadTasks(catalog) {
    const ticket = ++state.request;
    const since = state.editSeq;
    state.loading = true;
    if (usesSprintGroups()) return loadSprintTable(ticket, since, catalog);
    if (state.sprintGroups) {
      state.sprintGroups = null;
      state.tasks = [];
    }
    renderBody();
    try {
      const first = await request(`/api/tasks?${query(1)}`);
      if (ticket !== state.request) return;
      const pages = Math.min(first.pagination.lastPage, MAX_PAGES);
      state.total = first.pagination.total;
      state.groupCounts = first.groups || null;
      let tasks = first.tasks;
      if (pages > 1) {
        // Na primeira carga a tela está vazia: mostra já a primeira página. Nas recargas a lista atual fica até o fim.
        if (!state.tasks.length) { state.tasks = applyLocal(tasks); renderBody(); }
        const rest = await Promise.all(Array.from({length:pages - 1}, (_, index) => request(`/api/tasks?${query(index + 2)}`)));
        if (ticket !== state.request) return;
        const seen = new Set(tasks.map(task => task.id));
        tasks = [...tasks, ...rest.flatMap(result => result.tasks).filter(task => !seen.has(task.id) && seen.add(task.id))];
      }
      state.overrides.forEach((entry, id) => { if (entry.seq <= since) state.overrides.delete(id); });
      state.tasks = applyLocal(tasks);
      const ids = new Set(tasks.map(task => task.id));
      state.selected.forEach(id => { if (!ids.has(id)) state.selected.delete(id); });
      showError('');
    } catch (error) {
      if (ticket !== state.request) return;
      state.tasks = [];
      state.total = 0;
      state.groupCounts = null;
      showError(error.message);
    } finally {
      if (ticket === state.request) {
        state.loading = false;
        maybeInitSprintCollapseForPeople();
        renderBody();
      }
    }
  }

  /** Mudança de filtro: espera a pessoa parar de digitar/escolher e recarrega do servidor. */
  function scheduleLoad(delay = 350) {
    clearTimeout(state.filterTimer);
    state.filterTimer = setTimeout(loadTasks, delay);
    renderToolbarState();
  }

  async function loadScreen() {
    const ticket = ++state.optionsRequest;
    ++state.request;
    const catalog = loadSprints();
    try {
      const [options, views] = await Promise.all([
        request('/api/task-field-options'),
        request('/api/task-saved-views'),
      ]);
      if (ticket !== state.optionsRequest) return;
      setOptions(options);
      state.views = views.views;
      state.preferences = {defaultViewId:views.preferences?.defaultViewId ?? null, lastViewId:views.preferences?.lastViewId ?? null};
      state.drafts = new Map((views.drafts || []).map(draft => [String(draft.viewId), draft]));
      state.canManageDefaultViews = Boolean(views.canManageDefaultViews);
      state.initialViewId = views.preferences?.initialViewId ?? null;
      showError('');
    } catch (error) {
      if (ticket !== state.optionsRequest) return;
      state.options = null;
      state.loading = false;
      showError(error.message);
      renderBody();
      return;
    }
    // Abre a aba pedida no endereço (/tarefas/sprint-atual); senão a que o servidor indicou (a fixada, senão a última
    // usada, senão a primeira padrão).
    const route = takeRoute();
    const routed = route ? state.views.find(view => view.shared && view.name === route.view) : null;
    applyView(routed || state.views.find(view => String(view.id) === String(state.initialViewId)) || firstDefaultView(), false);
    if (routed) {
      rememberLastView(routed);
      // ?pessoa=<e-mail>: abre filtrada pela pessoa, sem gravar o filtro no rascunho (só vira ajuste se a pessoa mexer de novo).
      if (route.person) { state.config.people = [Number(route.person)]; state.draftSig = snapshot(); }
    }
    renderToolbar();
    await loadTasks(catalog);
  }

  /** Catálogo único (opções, colunas, pessoas, épicos e permissões), o mesmo para qualquer task. */
  function setOptions(options) {
    state.options = options;
    window.BoardCells?.setOptions?.(options);
  }

  async function loadSprints() {
    try {
      const result = await request('/api/sprints');
      state.sprints = result.sprints;
      state.sprintMeta = {currentId:result.currentId, suggestedNumber:result.suggestedNumber};
    } catch (error) {
      state.sprints = [];
      state.sprintMeta = {};
      toast(error.message, 'error');
      return false;
    }
    if (state.options && !state.loading) renderBody();
    return true;
  }

  // ── Itens das listas ────────────────────────────────────────────────────────
  function optionsHtml(items, empty, selected) {
    return `${empty === null ? '' : `<option value="">${escape(empty)}</option>`}${items.map(item => `<option value="${escape(item.value)}" ${String(item.value) === String(selected) ? 'selected' : ''}>${escape(item.label)}</option>`).join('')}`;
  }

  /** Opções de status, tipo, prioridade e planejada: um catálogo só, que vale para todas as tasks. */
  const fieldOptions = field => state.options?.fields?.[field] || [];

  /** Status que um card em sprint pode ter (TaskStatuses::SPRINT, no data-sprint-statuses da tela). */
  function sprintStatuses() {
    try { return JSON.parse(document.querySelector('.kb-page')?.dataset.sprintStatuses || '[]'); } catch { return []; }
  }

  /** Nas visões padrão Sprint atual e Suporte, o seletor de status só oferece os status de sprint; nas outras, todos. */
  function statusScope() {
    const view = currentView();
    const scope = view?.shared && SPRINT_VIEWS.includes(view.name) ? sprintStatuses() : [];
    return scope.length ? scope : null;
  }

  /** Valores da condição de status que não estão nas opções (status descontinuado, ex.: visões pessoais antigas). */
  function outdatedStatusValues(filter) {
    const options = fieldOptions('status');
    if (!options.length || !filter?.rules) return [];
    const labels = new Set(options.map(option => option.label));
    const rules = filter.rules.flatMap(rule => rule.rules ? rule.rules : [rule]);
    return [...new Set(rules.filter(rule => rule.column === 'status' && Array.isArray(rule.value)).flatMap(rule => rule.value).filter(value => value && !labels.has(value)))];
  }

  function canSetStatus(task, status) {
    if (!task.can?.edit || task.archivedAt) return false;
    const scope = statusScope();
    if (status !== null && scope && !scope.includes(status)) return false;
    if (status === null) return true;
    const options = fieldOptions('status');
    return !options.length || options.some(option => option.label === status);
  }

  /** Opções do campo e os valores antigos que ainda aparecem nas tasks carregadas (fora das opções). */
  function viewFieldOptions(field) {
    const labels = new Map(fieldOptions(field).map(option => [option.label, option]));
    for (const task of state.tasks) {
      if (task[field] && !labels.has(task[field])) labels.set(task[field], {label:task[field], color:null});
    }
    return [...labels.values()];
  }
  const userItems = () => (state.options?.users || []).map(user => ({value:user.id, label:user.name}));
  const epicItems = () => (state.options?.epics || []).map(epic => ({value:epic.id, label:epic.name}));
  const sprintItems = () => state.sprints.map(sprint => ({value:sprint.id, label:`${sprint.name}${sprint.isCurrent ? ' (atual)' : sprint.completedAt ? ' (encerrada)' : ''}`}));
  const userName = id => (state.options?.users || []).find(user => user.id === Number(id))?.name;

  /** Valores possíveis de uma coluna nos filtros (opções do catálogo, pessoas, sprints, épicos ou opções personalizadas). */
  function valueItems(column) {
    switch (column.type) {
      case 'status': case 'option': {
        if (column.option) return viewFieldOptions(column.option).map(option => ({value:option.label, label:option.label}));
        return (column.options || []).map(option => typeof option === 'string' ? {value:option, label:option} : {value:option.label ?? option.value, label:option.label ?? option.value});
      }
      case 'people': case 'person': return [{value:'me', label:'Eu (quem está logado)'}, ...userItems()];
      case 'sprint': return [{value:'current', label:'Sprint atual'}, ...sprintItems()];
      case 'epic': return epicItems();
      default: return [];
    }
  }

  // ── Barra de ferramentas ────────────────────────────────────────────────────
  function renderToolbar() {
    const options = state.options;
    if (!options) return;
    Columns().useOptions(options);
    el('kb-f-search').value = state.config.search;
    el('kb-f-archived').value = archivedMode(state.config.archived);
    const automation = el('kb-automations');
    automation.hidden = typeof window.BoardAutomations?.open !== 'function';
    renderTabs();
    renderToolbarState();
  }

  /** Partes da barra que mudam a cada filtro: rótulos com contador, botões ativos e "Salvar a esta visualização". */
  function renderToolbarState() {
    if (!state.options) return;
    const config = state.config;
    document.querySelectorAll('[data-kb-mode]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.kbMode === state.mode)));
    document.querySelectorAll('.kb-page .kb-table-only').forEach(button => { button.hidden = state.mode !== 'list'; });
    const filters = countRules(config.filter);
    setTool('kb-tool-filter', `⏷ Filtro${filters ? ` / ${filters}` : ''}`, filters > 0);
    setTool('kb-tool-people', config.people.length ? `👤 Pessoa / ${config.people.length}` : '👤 Pessoa', config.people.length > 0);
    const sortColumn = config.sort.key !== 'position' ? Columns().get(config.sort.key) : null;
    setTool('kb-tool-sort', sortColumn ? `⇅ ${sortColumn.label} ${config.sort.direction === 'desc' ? '↓' : '↑'}` : '⇅ Classificar', Boolean(sortColumn));
    const hidden = config.hiddenColumns.filter(key => Columns().get(key)).length;
    setTool('kb-tool-hide', hidden ? `◌ Ocultar / ${hidden}` : '◌ Ocultar', hidden > 0);
    const group = config.groupBy ? Columns().get(config.groupBy) : null;
    setTool('kb-tool-group', group ? `▤ Agrupar: ${group.label}` : '▤ Agrupar por', Boolean(group));
    el('kb-tool-current').setAttribute('aria-pressed', String(currentSprintOn()));
    el('kb-tool-current').classList.toggle('on', currentSprintOn());
    el('kb-clear').hidden = !hasFilters();
    const view = currentView();
    const dirty = isDirty();
    const save = el('kb-view-save');
    const restore = el('kb-view-restore');
    if (view && view.can?.edit) {
      save.textContent = 'Salvar a esta visualização';
      save.title = view.shared ? 'Grava na visão padrão: toda a equipe passa a ver assim.' : 'Grava na sua visão pessoal.';
    } else if (view) {
      save.textContent = 'Salvar como visão pessoal';
      save.title = 'A visão padrão é da equipe: guarde estes ajustes numa visão só sua.';
    } else {
      save.textContent = 'Salvar como nova visualização';
      save.title = 'Cria uma aba com o que está na tela.';
    }
    save.hidden = !dirty;
    if (restore) restore.hidden = !(dirty && view);
    document.querySelectorAll('#kb-view-tabs [data-view-tab]').forEach(tab => {
      const marked = dirty && tab.getAttribute('aria-selected') === 'true';
      tab.classList.toggle('dirty', marked);
      if (marked) tab.title = 'Com ajustes não salvos (só seus). Use Restaurar visão ou Salvar.';
    });
    scheduleDraftSave();
  }

  function setTool(id, label, active) {
    const button = el(id);
    button.textContent = label;
    button.classList.toggle('on', active);
  }

  // ── Abas de visualização ────────────────────────────────────────────────────
  function renderTabs() {
    const modeIcon = mode => mode === 'board' ? '▦' : '☰';
    const tab = view => {
      const selected = String(view.id) === String(state.viewId);
      const draggable = Boolean(view.can?.edit);
      const title = view.shared
        ? `Visão padrão da equipe${view.owner ? ` — criada por ${view.owner.name}` : ''}${draggable ? ' · arraste para mudar a ordem' : ''}`
        : `Visão pessoal: só você vê${draggable ? ' · arraste para mudar a ordem' : ''}`;
      const draftFilter = state.drafts.get(String(view.id))?.config?.filter;
      const outdated = outdatedStatusValues(view.config?.filter).length || outdatedStatusValues(draftFilter).length;
      const warning = outdated ? ' <span class="kb-tab-own" role="img" aria-label="Filtro usa status descontinuado; revise" title="Filtro usa status descontinuado; revise">⚠</span>' : '';
      const label = `${modeIcon(view.mode)} ${escape(view.name)}${warning}${view.shared ? '' : ' <span class="kb-tab-own" aria-label="pessoal">👤</span>'}${isPinned(view) ? ' <span class="kb-tab-own" aria-label="abre sempre nesta visão" title="Abre sempre nesta visão">📌</span>' : ''}`;
      return `<div class="kb-tab-wrap ${selected ? 'active' : ''}"${draggable ? ` draggable="true" data-drag-view="${escape(view.id)}" data-view-group="${view.shared ? 'shared' : 'personal'}"` : ''}>
          <button type="button" role="tab" class="kb-tab" data-view-tab="${escape(view.id)}" aria-selected="${selected}" title="${escape(title)}">${label}</button>
          ${selected ? '<button type="button" class="kb-tab-menu" data-kb-pop="tab-menu" aria-label="Opções da visualização">⋯</button>' : ''}
        </div>`;
    };
    el('kb-view-tabs').innerHTML = [
      ...sortedViews().map(tab),
      '<button type="button" class="kb-tab kb-tab-add" data-kb-pop="new-view" aria-label="Nova visualização" title="Nova visualização">+</button>',
    ].join('');
  }

  /** Troca de aba pela pessoa: guarda já os ajustes pendentes da aba que sai e lembra a nova como última usada. */
  function chooseView(id) {
    closePop();
    const view = state.views.find(item => String(item.id) === String(id));
    if (!view || String(view.id) === String(state.viewId)) return;
    persistDraft();
    applyView(view);
    rememberLastView(view);
  }

  /** Aba e pessoa pedidas no endereço da página (window.TASK_ROUTE, do servidor); valem só na primeira abertura. */
  function takeRoute() {
    const route = window.TASK_ROUTE || null;
    window.TASK_ROUTE = null;
    return route;
  }

  /**
   * Endereço da aba aberta: as abas padrão com slug (window.TASK_TABS) ficam em /tarefas/<slug>, as outras em /tarefas.
   * Troca o endereço sem nova entrada no histórico e mantém ?task=ID e ?sprint=; o ?pessoa= já foi aplicado e sai.
   */
  function syncTabUrl() {
    const view = currentView();
    const tabs = TASK_TABS();
    const slug = view?.shared ? Object.keys(tabs).find(key => tabs[key] === view.name) || null : null;
    window.TASK_TAB_SLUG = slug;
    if (!/^\/tarefas(\/|$)/.test(location.pathname)) return;
    const params = new URLSearchParams(location.search);
    params.delete('pessoa');
    const url = `/tarefas${slug ? `/${slug}` : ''}${params.toString() ? `?${params}` : ''}`;
    if (url !== location.pathname + location.search) history.replaceState(history.state, '', url);
  }

  /** Aplica a aba salva e, por cima, os ajustes não salvos que a pessoa deixou nela. */
  function applyView(view, reload = true) {
    if (state.options) Columns().useOptions(state.options);
    state.viewId = String(view?.id ?? '');
    state.config = view ? configFromView(view) : defaultConfig({hidden:false, groupBy:'status'});
    state.mode = view?.mode === 'board' ? 'board' : 'list';
    state.baseline = snapshot();
    const draft = view ? state.drafts.get(String(view.id)) : null;
    if (draft) {
      state.config = configFromView({config:draft.config});
      state.mode = draft.mode === 'board' ? 'board' : 'list';
    }
    state.draftSig = snapshot();
    state.selected.clear();
    window.BoardCells?.setStatusScope?.(statusScope());
    syncTabUrl();
    if (!reload) return;
    renderToolbar();
    loadTasks();
  }

  function rememberLastView(view) {
    if (String(state.preferences.lastViewId) === String(view.id)) return;
    state.preferences.lastViewId = view.id;
    request('/api/task-view-preferences', 'PUT', {lastViewId:view.id}).catch(() => {});
  }

  // ── Ajustes não salvos (rascunho por pessoa e visão, no servidor) ───────────
  /** Cada mudança na tela agenda a gravação; só grava quando a tela difere do que já está no servidor. */
  function scheduleDraftSave() {
    if (!currentView() || snapshot() === state.draftSig) return;
    clearTimeout(state.draftTimer);
    state.draftTimer = setTimeout(persistDraft, DRAFT_DELAY);
  }

  /** Grava agora os ajustes da aba atual (ou apaga o rascunho, se a tela voltou a ser igual à visão salva). */
  async function persistDraft() {
    clearTimeout(state.draftTimer);
    state.draftTimer = null;
    const view = currentView();
    const sig = snapshot();
    if (!view || sig === state.draftSig) return;
    const id = String(view.id);
    state.draftSig = sig;
    try {
      if (sig === state.baseline) {
        state.drafts.delete(id);
        await request(`/api/task-saved-views/${id}/draft`, 'DELETE');
        return;
      }
      const draft = {mode:state.mode, config:clone({...configPayload(), filter:cleanFilter(state.config.filter)})};
      state.drafts.set(id, {viewId:view.id, ...draft});
      await request(`/api/task-saved-views/${id}/draft`, 'PUT', draft);
    } catch (error) { toast(`Não foi possível guardar os ajustes da visão: ${error.message}`, 'error'); }
  }

  /** "Restaurar visão": descarta os ajustes da pessoa e volta ao que está salvo na aba. */
  async function restoreView() {
    const view = currentView();
    if (!view) return;
    closePop();
    clearTimeout(state.draftTimer);
    state.drafts.delete(String(view.id));
    applyView(view);
    try {
      await request(`/api/task-saved-views/${view.id}/draft`, 'DELETE');
      toast(`Visão "${view.name}" restaurada.`, 'success');
    } catch (error) { toast(error.message, 'error'); }
  }

  async function createView(form) {
    const data = new FormData(form);
    const name = String(data.get('name') || '').trim();
    if (!name) { form.querySelector('.kb-error').textContent = 'Dê um nome para a visualização.'; return; }
    const mode = data.get('mode') === 'board' ? 'board' : 'list';
    const previous = currentView();
    const leftDraft = previous && isDirty();
    try {
      const result = await request('/api/task-saved-views', 'POST', {name, mode, shared:data.get('shared') === '1', config:configPayload()});
      // Os ajustes viraram a visão nova: a aba de onde vieram volta a ficar como está salva.
      if (leftDraft) {
        clearTimeout(state.draftTimer);
        state.drafts.delete(String(previous.id));
        request(`/api/task-saved-views/${previous.id}/draft`, 'DELETE').catch(() => {});
      }
      state.views = [...state.views, result.view];
      state.mode = mode;
      applyView(result.view, false);
      rememberLastView(result.view);
      closePop();
      renderToolbar();
      renderBody();
      toast(`Visualização "${result.view.name}" criada${result.view.shared ? ' como visão padrão da equipe' : ' (só você vê)'}.`, 'success');
    } catch (error) { form.querySelector('.kb-error').textContent = error.message; }
  }

  /** Grava os ajustes na aba (pessoal, ou padrão para quem gerencia); sem poder alterar a aba, cria uma pessoal. */
  async function saveToView() {
    const view = currentView();
    if (!view || !view.can?.edit) { openPop('new-view', el('kb-view-save')); return; }
    try {
      const result = await request(`/api/task-saved-views/${view.id}`, 'PATCH', {mode:state.mode, config:configPayload()});
      clearTimeout(state.draftTimer);
      state.drafts.delete(String(view.id));
      state.views = state.views.map(item => item.id === view.id ? result.view : item);
      state.baseline = snapshot();
      state.draftSig = state.baseline;
      renderToolbarState();
      toast(`Visualização "${view.name}" salva${view.shared ? ' para toda a equipe' : ''}.`, 'success');
    } catch (error) { toast(error.message, 'error'); }
  }

  async function viewAction(action) {
    const view = currentView();
    if (!view) return;
    closePop();
    try {
      if (action === 'restore') { await restoreView(); return; }
      if (action === 'save') { await saveToView(); return; }
      if (action === 'save-personal') { openPop('new-view', el('kb-view-save')); return; }
      if (action === 'pin' || action === 'unpin') {
        const defaultViewId = action === 'pin' ? view.id : null;
        await request('/api/task-view-preferences', 'PUT', {defaultViewId});
        state.preferences.defaultViewId = defaultViewId;
        toast(action === 'pin' ? `A tela Tarefas vai abrir sempre em "${view.name}".` : 'A tela Tarefas volta a abrir na última visão usada.', 'success');
      } else if (action === 'duplicate') {
        const result = await request(`/api/task-saved-views/${view.id}/duplicate`, 'POST');
        state.views = [...state.views, result.view];
        persistDraft();
        applyView(result.view);
        rememberLastView(result.view);
        toast(`Cópia pessoal "${result.view.name}" criada (só você vê).`, 'success');
        return;
      } else if (action === 'rename') {
        const name = prompt('Novo nome da visualização', view.name);
        if (!name || !name.trim() || name.trim() === view.name) return;
        const result = await request(`/api/task-saved-views/${view.id}`, 'PATCH', {name:name.trim()});
        state.views = state.views.map(item => item.id === view.id ? result.view : item);
        toast('Visualização renomeada.', 'success');
      } else if (action === 'share') {
        if (!confirm(`Tornar "${view.name}" uma visão padrão? Toda a equipe passa a vê-la, e quem gerencia as visões padrão também pode alterá-la.`)) return;
        const result = await request(`/api/task-saved-views/${view.id}`, 'PATCH', {shared:true});
        state.views = state.views.map(item => item.id === view.id ? result.view : item);
        toast('Visualização agora é uma visão padrão da equipe.', 'success');
      } else if (action === 'delete') {
        if (!confirm(`Excluir a visualização "${view.name}"${view.shared ? ' para toda a equipe' : ''}?`)) return;
        await request(`/api/task-saved-views/${view.id}`, 'DELETE');
        clearTimeout(state.draftTimer);
        state.drafts.delete(String(view.id));
        state.views = state.views.filter(item => item.id !== view.id);
        if (isPinned(view)) state.preferences.defaultViewId = null;
        if (String(state.preferences.lastViewId) === String(view.id)) state.preferences.lastViewId = null;
        toast('Visualização excluída.', 'success');
        applyView(firstDefaultView());
        return;
      } else if (action === 'left' || action === 'right') {
        const siblings = reorderableViews(view.shared);
        const index = siblings.findIndex(item => item.id === view.id);
        const target = index + (action === 'left' ? -1 : 1);
        if (index === -1 || target < 0 || target >= siblings.length) return;
        [siblings[index], siblings[target]] = [siblings[target], siblings[index]];
        await saveTabOrder(siblings);
      }
      renderTabs();
      renderToolbarState();
    } catch (error) { toast(error.message, 'error'); }
  }

  /** Abas que mudam de ordem entre si: as visões padrão, ou as pessoais. */
  const reorderableViews = shared => state.views.filter(view => view.shared === shared).sort(viewOrder);

  /** Grava a nova ordem (POST /api/task-saved-views/reorder) e a aplica na tela. */
  async function saveTabOrder(ordered) {
    await request('/api/task-saved-views/reorder', 'POST', {ids:ordered.map(item => item.id)});
    ordered.forEach((item, position) => { item.position = position; });
  }

  /**
   * Arrastar uma aba e soltar sobre outra do mesmo grupo (padrão, para quem gerencia; ou pessoal, a própria): ela passa
   * a ficar no lugar da outra.
   */
  function bindTabDrag(tabs) {
    let dragged = null;
    const clear = () => tabs.querySelectorAll('.kb-tab-wrap.drop-before, .kb-tab-wrap.drop-after').forEach(item => item.classList.remove('drop-before', 'drop-after'));
    const targetOf = event => {
      const wrap = event.target.closest?.('[data-drag-view]');
      if (!wrap || dragged === null || wrap.dataset.dragView === dragged) return null;
      if (wrap.dataset.viewGroup !== tabs.querySelector(`[data-drag-view="${CSS.escape(dragged)}"]`)?.dataset.viewGroup) return null;
      const box = wrap.getBoundingClientRect();
      return {wrap, after:event.clientX > box.left + box.width / 2};
    };
    tabs.addEventListener('dragstart', event => {
      const wrap = event.target.closest?.('[data-drag-view]');
      if (!wrap) return;
      dragged = wrap.dataset.dragView;
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', dragged);
      wrap.classList.add('dragging');
    });
    tabs.addEventListener('dragend', event => { event.target.closest?.('.kb-tab-wrap')?.classList.remove('dragging'); clear(); dragged = null; });
    tabs.addEventListener('dragover', event => {
      const target = targetOf(event);
      if (!target) return;
      event.preventDefault();
      clear();
      target.wrap.classList.add(target.after ? 'drop-after' : 'drop-before');
    });
    tabs.addEventListener('drop', async event => {
      const target = targetOf(event);
      const id = dragged;
      clear();
      dragged = null;
      if (!target) return;
      event.preventDefault();
      const siblings = reorderableViews(target.wrap.dataset.viewGroup === 'shared');
      const moving = siblings.find(item => String(item.id) === id);
      if (!moving) return;
      const rest = siblings.filter(item => item !== moving);
      const index = rest.findIndex(item => String(item.id) === target.wrap.dataset.dragView);
      rest.splice(index + (target.after ? 1 : 0), 0, moving);
      if (rest.every((item, position) => item === siblings[position])) return;
      try {
        await saveTabOrder(rest);
        renderTabs();
        renderToolbarState();
      } catch (error) { toast(error.message, 'error'); }
    });
  }

  // ── Janelinhas da barra (pessoa, filtro, classificar, ocultar, agrupar, nova aba) ─
  function closePop() {
    state.pop = null;
    el('kb-pop').hidden = true;
    el('kb-pop').innerHTML = '';
    document.querySelectorAll('.kb-page [data-kb-pop][aria-expanded="true"]').forEach(button => button.setAttribute('aria-expanded', 'false'));
  }

  function openPop(name, anchor) {
    const key = anchor.dataset.colKey || '';
    if (state.pop?.name === name && (state.pop.key || '') === key) { closePop(); return; }
    closePop();
    state.pop = {name, anchor, key, view:'menu', after:name === 'col-add' ? key : ''};
    anchor.setAttribute('aria-expanded', 'true');
    renderPop();
    const pop = el('kb-pop');
    pop.hidden = false;
    positionPop();
    pop.querySelector('input:not([type=checkbox]), select')?.focus();
  }

  /**
   * A janelinha é `position:fixed` (kanban.css), fora do corte de overflow do contêiner da tabela: a posição vem do botão
   * âncora e é refeita ao rolar ou redimensionar. Se o botão sair da tela, ela fecha.
   */
  function positionPop() {
    const pop = el('kb-pop');
    const anchor = state.pop?.anchor;
    if (!state.pop || pop.hidden || !anchor?.isConnected) return;
    const box = anchor.getBoundingClientRect();
    if (box.bottom < 0 || box.top > window.innerHeight || box.right < 0 || box.left > window.innerWidth) { closePop(); return; }
    const top = Math.min(box.bottom + 6, window.innerHeight - 120);
    pop.style.maxHeight = `${Math.max(160, Math.min(window.innerHeight * 0.7, window.innerHeight - top - 12))}px`;
    pop.style.left = `${Math.max(8, Math.min(box.left, window.innerWidth - pop.offsetWidth - 8))}px`;
    pop.style.top = `${top}px`;
  }

  function renderPop() {
    if (!state.pop) return;
    const pop = el('kb-pop');
    const render = {people:popPeople, filter:popFilter, sort:popSort, hide:popHide, group:popGroup, 'new-view':popNewView, 'tab-menu':popTabMenu, 'col-menu':popColumnMenu, 'col-add':popColumnAdd}[state.pop.name];
    pop.dataset.pop = state.pop.name;
    pop.innerHTML = render ? render() : '';
  }

  function popPeople() {
    const users = state.options?.users || [];
    return `<h4>Filtro rápido por pessoa</h4>
      <p class="tv-muted">Mostra as tasks em que a pessoa é responsável.</p>
      <div class="kb-people-pick">${users.map(user => {
        const on = state.config.people.includes(user.id);
        return `<button type="button" class="kb-person ${on ? 'on' : ''}" data-person="${user.id}" aria-pressed="${on}" title="${escape(user.name)}">${avatar(user)}<span>${escape(user.name.split(' ')[0])}</span></button>`;
      }).join('') || '<span class="tv-muted">Nenhuma pessoa cadastrada.</span>'}</div>
      ${state.config.people.length ? '<button type="button" class="raw-clear" data-pop-action="people-clear">Limpar pessoas</button>' : ''}`;
  }

  function columnSelect(rule) {
    const columns = Columns().all().filter(column => column.filterable !== false);
    return `<select class="kb-select" data-part="column" aria-label="Coluna">${optionsHtml(columns.map(column => ({value:column.key, label:column.label})), 'Coluna', rule.column)}</select>`;
  }

  function operatorSelect(rule) {
    const column = Columns().get(rule.column);
    const operators = column ? Columns().operators(column) : [];
    return `<select class="kb-select" data-part="operator" aria-label="Condição" ${column ? '' : 'disabled'}>${optionsHtml(operators.map(([value, label]) => ({value, label})), column ? null : 'Condição', rule.operator)}</select>`;
  }

  function valueControl(rule) {
    const column = Columns().get(rule.column);
    if (!column || !rule.operator || !Columns().needsValue(column, rule.operator)) return '<span class="kb-rule-novalue"></span>';
    const family = Columns().family(column);
    const current = Array.isArray(rule.value) ? rule.value[0] : rule.value;
    if (family === 'option' || family === 'people') {
      // Status descontinuado (fora das opções): fica destacado na condição até a pessoa trocar.
      const outdated = rule.column === 'status' ? outdatedStatusValues({rules:[rule]}) : [];
      const items = [...valueItems(column), ...outdated.filter(value => !valueItems(column).some(item => item.value === value)).map(value => ({value, label:`⚠ ${value}`}))];
      const warning = outdated.length
        ? `<span class="kb-rule-outdated" style="color:#b91c1c;font-weight:600" title="Filtro usa status descontinuado; revise">⚠ ${escape(outdated.join(', '))}</span>` : '';
      return `<select class="kb-select" data-part="value" aria-label="Valor"${outdated.includes(current) ? ' style="border-color:#b91c1c;color:#b91c1c"' : ''}>${optionsHtml(items, 'Valor', current ?? '')}</select>${warning}`;
    }
    const type = family === 'number' ? 'number' : family === 'date' ? 'date' : 'text';
    return `<input class="tsrch kb-rule-input" type="${type}" ${type === 'number' ? 'step="any"' : ''} data-part="value" value="${escape(current ?? '')}" placeholder="Valor" aria-label="Valor">`;
  }

  function conjunctionCell(group, index, path) {
    if (index === 0) return '<span class="kb-where">Onde</span>';
    if (index === 1) return `<select class="kb-select kb-conj" data-part="conjunction" data-group-path="${path}" aria-label="E ou Ou">${optionsHtml([{value:'and', label:'E'}, {value:'or', label:'Ou'}], null, group.conjunction || 'and')}</select>`;
    return `<span class="kb-where">${group.conjunction === 'or' ? 'Ou' : 'E'}</span>`;
  }

  function ruleRow(rule, group, index, path, groupPath) {
    return `<div class="kb-rule" data-rule="${path}">
        ${conjunctionCell(group, index, groupPath)}${columnSelect(rule)}${operatorSelect(rule)}${valueControl(rule)}
        <button type="button" class="kb-icon" data-part="remove" aria-label="Remover condição">✕</button>
      </div>`;
  }

  function popFilter() {
    const filter = state.config.filter;
    const rows = filter.rules.map((rule, index) => {
      if (!rule.rules) return ruleRow(rule, filter, index, String(index), 'root');
      return `<div class="kb-rule kb-rule-group-row" data-rule="${index}">
          ${conjunctionCell(filter, index, 'root')}
          <div class="kb-rule-group">
            ${rule.rules.map((inner, innerIndex) => ruleRow(inner, rule, innerIndex, `${index}.${innerIndex}`, String(index))).join('')}
            <div class="kb-filter-actions"><button type="button" class="kb-link" data-pop-action="add-rule" data-group="${index}">+ Nova condição no grupo</button>
            <button type="button" class="kb-link kb-danger" data-part="remove" aria-label="Remover grupo">Remover grupo</button></div>
          </div>
        </div>`;
    }).join('');
    return `<h4>Filtro avançado <span class="tv-muted">${filterCount()}</span></h4>
      <div class="kb-quick">Filtros prontos:
        <button type="button" class="kb-chip ${currentSprintOn() ? 'on' : ''}" data-kb-quick="current-sprint">Sprint ativo</button>
        <button type="button" class="kb-chip" data-pop-action="quick-mine">Minhas tasks</button>
        <button type="button" class="kb-chip" data-pop-action="quick-no-owner">Sem responsável</button>
      </div>
      <div class="kb-rules">${rows || '<p class="tv-muted">Nenhuma condição. Adicione uma para filtrar as tasks.</p>'}</div>
      <div class="kb-filter-actions">
        <button type="button" class="kb-btn" data-pop-action="add-rule">+ Nova condição</button>
        <button type="button" class="kb-btn" data-pop-action="add-group">+ Novo grupo</button>
        ${filter.rules.length ? '<button type="button" class="raw-clear" data-pop-action="filter-clear">Limpar tudo</button>' : ''}
      </div>`;
  }

  function popSort() {
    const columns = Columns().all().filter(column => column.sortable !== false);
    const sort = state.config.sort;
    return `<h4>Classificar por</h4>
      <div class="kb-pop-row">
        <select class="kb-select" data-pop-field="sort-key" aria-label="Coluna">${optionsHtml([{value:'position', label:'Ordem manual'}, ...columns.map(column => ({value:column.key, label:column.label}))], null, sort.key)}</select>
        <select class="kb-select" data-pop-field="sort-direction" aria-label="Direção" ${sort.key === 'position' ? 'disabled' : ''}>${optionsHtml([{value:'asc', label:'Crescente'}, {value:'desc', label:'Decrescente'}], null, sort.direction)}</select>
      </div>`;
  }

  function popHide() {
    const columns = Columns().all().filter(column => !column.fixed);
    const hidden = new Set(state.config.hiddenColumns);
    const visible = columns.filter(column => !hidden.has(column.key)).length;
    return `<h4>Mostrar colunas <span class="tv-muted">${visible} de ${columns.length}</span></h4>
      <input class="tsrch" type="search" data-pop-field="hide-search" placeholder="Pesquisar coluna" aria-label="Pesquisar coluna">
      <label class="tv-check kb-all"><input type="checkbox" data-pop-field="hide-all" ${visible === columns.length ? 'checked' : ''}> Todas as colunas</label>
      <div class="kb-hide-list">${columns.map(column => `<label class="tv-check" data-column-label="${escape(column.label.toLowerCase())}"><input type="checkbox" data-hide="${escape(column.key)}" ${hidden.has(column.key) ? '' : 'checked'}> ${escape(column.label)}</label>`).join('')}</div>`;
  }

  function popGroup() {
    const columns = Columns().all().filter(column => column.groupable);
    return `<h4>Agrupar por</h4>
      <select class="kb-select" data-pop-field="group-by" aria-label="Agrupar por">${optionsHtml(columns.map(column => ({value:column.key, label:column.label})), 'Sem agrupamento', state.config.groupBy)}</select>
      <label class="tv-check"><input type="checkbox" data-pop-field="empty-groups" ${state.config.showEmptyGroups ? 'checked' : ''} ${state.config.groupBy ? '' : 'disabled'}> Mostrar grupos vazios</label>`;
  }

  function popNewView() {
    return `<h4>Nova visualização</h4>
      <form class="kb-pop-form" data-pop-form="new-view">
        <p class="tv-muted">Guarda o modo, os filtros, as colunas, o agrupamento e a ordenação que estão na tela.</p>
        <input class="tsrch" name="name" maxlength="80" placeholder="Nome (ex.: Sprint ativo, QA, Suporte)" aria-label="Nome da visualização" required>
        <div class="raw-views" role="radiogroup" aria-label="Modo">
          <label><input type="radio" name="mode" value="list" ${state.mode === 'list' ? 'checked' : ''}> ☰ Tabela</label>
          <label><input type="radio" name="mode" value="board" ${state.mode === 'board' ? 'checked' : ''}> ▦ Kanban</label>
        </div>
        ${state.canManageDefaultViews ? '<label class="tv-check"><input type="checkbox" name="shared" value="1"> Visão padrão da equipe (todos veem)</label><p class="tv-muted">Desmarcada, a visão fica só para você.</p>' : '<p class="tv-muted">Ela fica só para você (visão pessoal).</p>'}
        <p class="kb-error" role="alert"></p>
        <div class="kb-form-actions"><button type="button" class="kb-btn" data-pop-action="close">Cancelar</button><button type="submit" class="kb-btn kb-primary">Criar visualização</button></div>
      </form>`;
  }

  function popTabMenu() {
    const view = currentView();
    if (!view) return '';
    const dirty = isDirty();
    const siblings = reorderableViews(view.shared).length;
    const items = [
      dirty ? ['restore', 'Restaurar visão (descartar os seus ajustes)'] : null,
      dirty && view.can?.edit ? ['save', view.shared ? 'Salvar na visão padrão (para todos)' : 'Salvar'] : null,
      dirty ? ['save-personal', 'Salvar como visão pessoal'] : null,
      isPinned(view) ? ['unpin', '📌 Deixar de abrir sempre nesta visão'] : ['pin', '📌 Abrir sempre nesta visão'],
      ['duplicate', 'Duplicar como pessoal'],
      view.can?.edit ? ['rename', 'Renomear'] : null,
      !view.shared && state.canManageDefaultViews ? ['share', 'Tornar visão padrão da equipe'] : null,
      view.can?.edit && siblings > 1 ? ['left', '◀ Mover para a esquerda'] : null,
      view.can?.edit && siblings > 1 ? ['right', 'Mover para a direita ▶'] : null,
      view.can?.delete ? ['delete', 'Excluir'] : null,
    ].filter(Boolean);
    const about = view.shared ? `Visão padrão da equipe${view.owner ? ` · criada por ${escape(view.owner.name)}` : ''}` : 'Pessoal: só você vê';
    return `<h4>${escape(view.name)}</h4>
      <p class="tv-muted">${about}${dirty ? ' · com ajustes não salvos (só seus)' : ''}</p>
      <div class="kb-menu">${items.map(([action, label]) => `<button type="button" class="kb-menu-item ${action === 'delete' ? 'kb-danger' : ''}" data-view-action="${action}">${label}</button>`).join('')}</div>`;
  }

  // ── Colunas na própria tabela (cabeçalho: arrastar, "+", menu ⋯) ────────────
  /** Tipos do botão "+" (nome mostrado, tipo da API e opções iniciais); Prioridade é um status com as opções de sempre. */
  const NEW_COLUMN_TYPES = [
    {id:'status', label:'Status', type:'status', icon:'▣', options:[{label:'Feito', color:'#00c875'}, {label:'Trabalhando nisso', color:'#fdab3d'}, {label:'Parado', color:'#e2445c'}]},
    {id:'text', label:'Texto', type:'text', icon:'T'},
    {id:'people', label:'Pessoas', type:'people', icon:'👤'},
    {id:'tags', label:'Lista suspensa (etiquetas)', type:'tags', icon:'☰', options:[{label:'Opção 1', color:'#579bfc'}, {label:'Opção 2', color:'#a25ddc'}]},
    {id:'date', label:'Data', type:'date', icon:'📅'},
    {id:'number', label:'Números', type:'number', icon:'#'},
    {id:'timeline', label:'Cronograma', type:'timeline', icon:'⟷'},
    {id:'checkbox', label:'Caixa de seleção', type:'checkbox', icon:'☑'},
    {id:'link', label:'Link', type:'link', icon:'🔗'},
    {id:'email', label:'E-mail', type:'email', icon:'@'},
    {id:'phone', label:'Telefone', type:'phone', icon:'☎'},
    {id:'long_text', label:'Texto longo', type:'long_text', icon:'¶'},
    {id:'priority', label:'Prioridade', type:'status', icon:'⚑', options:[{label:'Crítica', color:'#333333'}, {label:'Alta', color:'#401694'}, {label:'Média', color:'#5559df'}, {label:'Baixa', color:'#579bfc'}]},
  ];
  const TYPE_NAMES = Object.fromEntries(NEW_COLUMN_TYPES.filter(item => item.id !== 'priority').map(item => [item.type, item.label]));
  /** Fixas que não viram coluna personalizada (sem campo simples na task). */
  const NOT_DUPLICABLE = ['id', 'assignees', 'sprints', 'epic'];
  /** Colunas formam um conjunto só: fixas e personalizadas pedem a mesma permissão de gerenciar colunas. */
  const canManageColumns = () => Boolean(state.options?.canManageColumns);
  const canManageColumn = column => Boolean(column.id) && canManageColumns();

  /** Todas as colunas na ordem da visualização (config.columnOrder); as que não estão na lista ficam depois da anterior. */
  function orderedColumns() {
    const all = Columns().all();
    const order = state.config.columnOrder || [];
    if (!order.length) return all;
    const rank = new Map(order.map((key, index) => [key, index]));
    let last = -1;
    return all.map((column, index) => {
      if (rank.has(column.key)) last = rank.get(column.key);
      return {column, rank:rank.has(column.key) ? last : last + 0.5, index};
    }).sort((a, b) => a.rank - b.rank || a.index - b.index).map(item => item.column);
  }

  /** Recarrega as colunas e opções (depois de criar, renomear, excluir ou mudar etiquetas). */
  async function reloadColumns() {
    const ticket = ++state.optionsRequest;
    const options = await request('/api/task-field-options');
    if (ticket !== state.optionsRequest) return;
    setOptions(options);
    Columns().useOptions(options);
    renderToolbarState();
    renderBody();
  }

  function popColumnMenu() {
    const column = Columns().get(state.pop.key);
    if (!column) return '';
    const manage = canManageColumn(column);
    const item = (action, label, extra = '') => `<button type="button" class="kb-menu-item ${extra}" data-col-action="${action}">${label}</button>`;
    if (state.pop.view === 'duplicate') {
      return `<h4>Duplicar "${escape(column.label)}"</h4><div class="kb-menu">${item('duplicate-structure', 'Só a estrutura (nome, tipo e opções)')}${item('duplicate-values', 'Estrutura e valores')}${item('back', '◀ Voltar')}</div>`;
    }
    if (state.pop.view === 'type') {
      const admin = state.columnAdmin;
      if (!admin) return `<h4>Alterar tipo</h4><p class="tv-muted">Carregando…</p>`;
      const current = admin.columns.find(each => each.id === column.id);
      const type = admin.types.find(each => each.value === column.type);
      const allowed = current?.valuesCount ? (type?.convertsTo || []) : admin.types.map(each => each.value).filter(value => value !== column.type);
      return `<h4>Alterar tipo de "${escape(column.label)}"</h4>
        <p class="tv-muted">${current?.valuesCount ? `Com ${current.valuesCount} task(s) preenchida(s), só as trocas que preservam os valores.` : 'Coluna vazia: qualquer tipo.'}</p>
        <div class="kb-menu">${allowed.map(value => `<button type="button" class="kb-menu-item" data-col-action="type" data-col-type="${escape(value)}">${escape(TYPE_NAMES[value] || value)}</button>`).join('') || '<span class="tv-muted">Nenhuma troca segura para este tipo.</span>'}${item('back', '◀ Voltar')}</div>`;
    }
    const collapsed = (state.config.collapsedColumns || []).includes(column.key);
    const items = [
      column.filterable !== false ? item('filter', '⏷ Filtrar') : '',
      column.sortable !== false ? item('sort-asc', '↑ Ordenar crescente') + item('sort-desc', '↓ Ordenar decrescente') : '',
      column.fixed ? '' : item('collapse', collapsed ? '↔ Expandir' : '⇤ Recolher'),
      column.groupable ? item('group', '▤ Agrupar por esta coluna') : '',
      manage && column.type !== 'time_tracking' ? '<hr class="kb-menu-sep">' : '',
      manage && (!column.system || !NOT_DUPLICABLE.includes(column.key)) ? item('duplicate-menu', '⧉ Duplicar coluna ▸') : '',
      canManageColumns() ? item('add-right', '＋ Adicionar coluna à direita') : '',
      manage && !column.system ? item('type-menu', '⇄ Alterar tipo ▸') : '',
      manage ? item('rename', '✎ Renomear') : '',
      column.fixed ? '' : item('hide', '◌ Ocultar coluna'),
      manage && !column.system ? item('delete', '🗑 Excluir', 'kb-danger') : '',
      manage && column.system ? '<p class="tv-muted kb-menu-note">Coluna fixa: não se exclui, só se oculta.</p>' : '',
    ].join('');
    return `<h4>${escape(column.label)}</h4><div class="kb-menu">${items}</div>`;
  }

  function popColumnAdd() {
    const after = state.pop.after ? Columns().get(state.pop.after) : null;
    return `<h4>Nova coluna${after ? ` <span class="tv-muted">à direita de ${escape(after.label)}</span>` : ''}</h4>
      <input class="tsrch" type="search" data-pop-field="col-type-search" placeholder="Pesquisar tipo de coluna" aria-label="Pesquisar tipo de coluna">
      <div class="kb-col-types">${NEW_COLUMN_TYPES.map(item => `<button type="button" class="kb-col-type" data-col-new="${item.id}" data-type-label="${escape(item.label.toLowerCase())}"><span aria-hidden="true">${item.icon}</span>${escape(item.label)}</button>`).join('')}</div>`;
  }

  /** Coloca `key` logo depois de `after` na ordem da visualização. */
  function placeAfter(key, after) {
    const order = orderedColumns().map(column => column.key).filter(each => each !== key);
    const index = order.indexOf(after);
    order.splice(index === -1 ? order.length : index + 1, 0, key);
    state.config.columnOrder = order;
  }

  async function createColumn(id) {
    const item = NEW_COLUMN_TYPES.find(each => each.id === id);
    if (!item) return;
    const after = state.pop?.after || '';
    closePop();
    try {
      const result = await request('/api/board-columns', 'POST', {label:item.label, type:item.type, ...(item.options ? {options:item.options} : {})});
      if (after) placeAfter(result.column.key, after);
      await reloadColumns();
      toast(`Coluna "${result.column.label}" criada. Dê um nome a ela.`, 'success');
      startRename(result.column.key);
    } catch (error) { toast(error.message, 'error'); }
  }

  async function columnAction(action, button) {
    const column = Columns().get(state.pop?.key);
    if (!column) return;
    const key = column.key;
    const config = state.config;
    switch (action) {
      case 'back': state.pop.view = 'menu'; renderPop(); return;
      case 'duplicate-menu': state.pop.view = 'duplicate'; renderPop(); return;
      case 'type-menu':
        state.pop.view = 'type';
        state.columnAdmin = null;
        renderPop();
        try { state.columnAdmin = await request('/api/board-columns'); } catch (error) { toast(error.message, 'error'); closePop(); return; }
        renderPop();
        return;
      case 'add-right': state.pop = {...state.pop, name:'col-add', after:key}; renderPop(); el('kb-pop').querySelector('input')?.focus(); return;
      case 'filter': {
        closePop();
        const operator = Columns().operators(column)?.[0]?.[0] || '';
        config.filter.rules.push({column:key, operator, value:null});
        openPop('filter', el('kb-tool-filter'));
        return;
      }
      default:
    }
    closePop();
    if (action === 'sort-asc' || action === 'sort-desc') { config.sort = {key, direction:action === 'sort-asc' ? 'asc' : 'desc'}; afterLocalChange(); return; }
    if (action === 'collapse') {
      const collapsed = new Set(config.collapsedColumns || []);
      if (collapsed.has(key)) collapsed.delete(key); else collapsed.add(key);
      config.collapsedColumns = [...collapsed];
      afterLocalChange();
      return;
    }
    if (action === 'group') { config.groupBy = key; state.collapsed.clear(); if (state.mode !== 'list') state.mode = 'list'; scheduleLoad(0); return; }
    if (action === 'hide') { config.hiddenColumns = [...new Set([...config.hiddenColumns, key])]; afterLocalChange(); toast(`Coluna "${column.label}" oculta nesta visualização. Volte a mostrar em "Ocultar".`); return; }
    if (action === 'rename') { startRename(key); return; }
    try {
      if (action === 'duplicate-structure' || action === 'duplicate-values') {
        const result = await request(`/api/board-columns/${column.id}/duplicate`, 'POST', {withValues:action === 'duplicate-values'});
        placeAfter(result.column.key, key);
        await reloadColumns();
        if (action === 'duplicate-values') await loadTasks();
        toast(`Coluna "${result.column.label}" criada.`, 'success');
      } else if (action === 'type') {
        await request(`/api/board-columns/${column.id}`, 'PATCH', {type:button.dataset.colType});
        await reloadColumns();
        await loadTasks();
        toast(`"${column.label}" agora é do tipo ${TYPE_NAMES[button.dataset.colType] || button.dataset.colType}.`, 'success');
      } else if (action === 'delete') {
        if (!confirm(`Excluir a coluna "${column.label}" para todos? Os valores ficam guardados e a coluna pode ser restaurada em Configurações.`)) return;
        await request(`/api/board-columns/${column.id}/archive`, 'POST', {archived:true});
        config.columnOrder = (config.columnOrder || []).filter(each => each !== key);
        await reloadColumns();
        toast(`Coluna "${column.label}" excluída.`, 'success');
      }
    } catch (error) { toast(error.message, 'error'); }
  }

  /** Renomear no próprio cabeçalho: Enter ou sair do campo grava (PATCH /api/board-columns/{id}); Esc cancela. */
  function startRename(key) {
    const column = Columns().get(key);
    const th = el('kb-body').querySelector(`th[data-col-key="${CSS.escape(key)}"]`);
    if (!column?.id || !th) return;
    th.removeAttribute('draggable');
    th.innerHTML = `<input class="kb-col-rename" maxlength="120" value="${escape(column.label)}" aria-label="Nome da coluna">`;
    const input = th.querySelector('input');
    let done = false;
    const finish = async save => {
      if (done) return;
      done = true;
      const label = input.value.trim();
      if (!save || !label || label === column.label) { renderBody(); return; }
      try {
        await request(`/api/board-columns/${column.id}`, 'PATCH', {label});
        await reloadColumns();
      } catch (error) { toast(error.message, 'error'); renderBody(); }
    };
    input.addEventListener('keydown', event => {
      if (event.key === 'Enter') { event.preventDefault(); finish(true); }
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); finish(false); }
    });
    input.addEventListener('blur', () => finish(true));
    input.addEventListener('click', event => event.stopPropagation());
    input.focus();
    input.select();
  }

  const MIN_COLUMN_WIDTH = 60, MAX_COLUMN_WIDTH = 800;
  /** Largura da coluna na tabela: a da visualização (config.columnWidths) ou a padrão da coluna. */
  const columnWidth = column => Number(state.config.columnWidths?.[column.key]) || Number(column.width) || 140;

  /**
   * Alça na borda direita do cabeçalho: arrastar muda a largura da coluna em todos os grupos na hora; ao soltar, a
   * largura vai para a visualização (config.columnWidths), como a ordem das colunas. Não dispara o arrastar de reordenar.
   */
  function bindColumnResize(body) {
    // O clique ao soltar a alça não pode ordenar a coluna nem abrir menu.
    body.addEventListener('click', event => { if (event.target.closest?.('.kb-col-resize')) event.stopPropagation(); });
    body.addEventListener('mousedown', event => {
      const handle = event.target.closest?.('.kb-col-resize');
      if (!handle || event.button !== 0) return;
      event.preventDefault();
      const th = handle.closest('th');
      const key = handle.dataset.colResize;
      const cols = [...body.querySelectorAll('col[data-col-width]')].filter(col => col.dataset.colWidth === key);
      const startX = event.clientX;
      const startWidth = th.getBoundingClientRect().width;
      let width = startWidth;
      // Sem isso o navegador começaria a arrastar o cabeçalho (reordenar) em vez de redimensionar.
      body.querySelectorAll('th[draggable="true"]').forEach(each => each.removeAttribute('draggable'));
      document.body.classList.add('kb-resizing');
      const move = moveEvent => {
        width = Math.min(MAX_COLUMN_WIDTH, Math.max(MIN_COLUMN_WIDTH, Math.round(startWidth + moveEvent.clientX - startX)));
        cols.forEach(col => { col.style.width = `${width}px`; });
      };
      const finish = () => {
        document.removeEventListener('mousemove', move);
        document.removeEventListener('mouseup', finish);
        document.body.classList.remove('kb-resizing');
        if (Math.round(width) === Math.round(startWidth)) { renderBody(); return; }
        state.config.columnWidths = {...cleanWidths(state.config.columnWidths), [key]:width};
        afterLocalChange();
      };
      document.addEventListener('mousemove', move);
      document.addEventListener('mouseup', finish);
    });
  }

  /** Arrastar o cabeçalho: a nova ordem fica na visualização atual (Salvar a esta visualização grava). */
  function bindColumnDrag(body) {
    const clear = () => body.querySelectorAll('.kb-col-drop-before, .kb-col-drop-after, .kb-col-dragging').forEach(th => th.classList.remove('kb-col-drop-before', 'kb-col-drop-after', 'kb-col-dragging'));
    const targetOf = event => {
      const th = event.target.closest?.('th[data-col-key]');
      if (!th || th.dataset.colKey === state.dragColumn || th.dataset.colKey === 'name') return null;
      const box = th.getBoundingClientRect();
      return {th, key:th.dataset.colKey, after:event.clientX > box.left + box.width / 2};
    };
    body.addEventListener('dragstart', event => {
      const th = event.target.closest?.('th[draggable="true"][data-col-key]');
      if (!th) return;
      state.dragColumn = th.dataset.colKey;
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', `column:${th.dataset.colKey}`);
      th.classList.add('kb-col-dragging');
    });
    body.addEventListener('dragover', event => {
      if (!state.dragColumn) return;
      const target = targetOf(event);
      if (!target) return;
      event.preventDefault();
      body.querySelectorAll('.kb-col-drop-before, .kb-col-drop-after').forEach(th => th.classList.remove('kb-col-drop-before', 'kb-col-drop-after'));
      target.th.classList.add(target.after ? 'kb-col-drop-after' : 'kb-col-drop-before');
    });
    body.addEventListener('drop', event => {
      if (!state.dragColumn) return;
      const target = targetOf(event);
      const dragged = state.dragColumn;
      state.dragColumn = null;
      clear();
      if (!target) return;
      event.preventDefault();
      const order = orderedColumns().map(column => column.key).filter(key => key !== dragged);
      const index = order.indexOf(target.key);
      order.splice(target.after ? index + 1 : index, 0, dragged);
      state.config.columnOrder = order;
      afterLocalChange();
    });
    body.addEventListener('dragend', () => { if (state.dragColumn) { state.dragColumn = null; clear(); } });
  }

  /** Condição (ou grupo) pelo caminho "i" ou "i.j" dentro do filtro. */
  function ruleAt(path) {
    const [outer, inner] = String(path).split('.').map(Number);
    const parent = inner === undefined ? state.config.filter : state.config.filter.rules[outer];
    return {parent, index:inner === undefined ? outer : inner, rule:parent.rules[inner === undefined ? outer : inner]};
  }

  function changeRule(path, part, value) {
    const {rule} = ruleAt(path);
    if (part === 'column') {
      rule.column = value;
      const operators = value ? Columns().operators(value) : [];
      rule.operator = operators[0]?.[0] || '';
      rule.value = null;
      renderPop();
    } else if (part === 'operator') {
      rule.operator = value;
      if (!Columns().needsValue(rule.column, value)) rule.value = null;
      renderPop();
    } else if (part === 'value') {
      const family = Columns().family(Columns().get(rule.column));
      if (family === 'option') rule.value = value === '' ? null : [value];
      else if (family === 'people') rule.value = value === '' ? null : [/^\d+$/.test(value) ? Number(value) : value];
      else if (family === 'number') rule.value = value === '' ? null : Number(value);
      else rule.value = value;
    }
    scheduleLoad();
  }

  function toggleCurrentSprint() {
    const rules = state.config.filter.rules;
    const index = rules.findIndex(isCurrentSprintRule);
    if (index === -1) rules.push(clone(CURRENT_SPRINT_RULE)); else rules.splice(index, 1);
    if (state.pop?.name === 'filter') renderPop();
    scheduleLoad(0);
  }

  function popAction(action, button) {
    const filter = state.config.filter;
    switch (action) {
      case 'close': closePop(); return;
      case 'people-clear': state.config.people = []; sprintCollapsePeopleSig = ''; state.collapsed.clear(); renderPop(); scheduleLoad(0); return;
      case 'add-rule': {
        const target = button.dataset.group === undefined ? filter : filter.rules[Number(button.dataset.group)];
        target.rules.push({column:'', operator:'', value:null});
        renderPop();
        return;
      }
      case 'add-group': filter.rules.push({conjunction:'and', rules:[{column:'', operator:'', value:null}]}); renderPop(); return;
      case 'filter-clear': filter.rules = []; renderPop(); scheduleLoad(0); return;
      case 'quick-mine': filter.rules.push({column:'assignees', operator:'is', value:['me']}); renderPop(); scheduleLoad(0); return;
      case 'quick-no-owner': filter.rules.push({column:'assignees', operator:'empty', value:null}); renderPop(); scheduleLoad(0); return;
      default:
    }
  }

  function bindPop() {
    const pop = el('kb-pop');
    // A janelinha se redesenha durante o próprio clique: o evento não sobe para a tela (o alvo já saiu do DOM).
    ['click', 'change', 'input'].forEach(type => pop.addEventListener(type, event => event.stopPropagation()));
    pop.addEventListener('click', event => {
      const person = event.target.closest('[data-person]');
      if (person) {
        const id = Number(person.dataset.person);
        const people = state.config.people;
        state.config.people = people.includes(id) ? people.filter(item => item !== id) : [...people, id];
        renderPop();
        scheduleLoad(0);
        return;
      }
      const quick = event.target.closest('[data-kb-quick]');
      if (quick) { toggleCurrentSprint(); return; }
      const action = event.target.closest('[data-pop-action]');
      if (action) { popAction(action.dataset.popAction, action); return; }
      const viewAction_ = event.target.closest('[data-view-action]');
      if (viewAction_) { viewAction(viewAction_.dataset.viewAction); return; }
      const colAction = event.target.closest('[data-col-action]');
      if (colAction) { columnAction(colAction.dataset.colAction, colAction); return; }
      const colNew = event.target.closest('[data-col-new]');
      if (colNew) { createColumn(colNew.dataset.colNew); return; }
      const remove = event.target.closest('[data-part="remove"]');
      if (remove) {
        const {parent, index} = ruleAt(remove.closest('[data-rule]').dataset.rule);
        parent.rules.splice(index, 1);
        // Grupo que ficou vazio some junto.
        state.config.filter.rules = state.config.filter.rules.filter(rule => !rule.rules || rule.rules.length);
        renderPop();
        scheduleLoad(0);
      }
    });
    pop.addEventListener('change', event => {
      const target = event.target;
      const part = target.dataset.part;
      if (part === 'conjunction') {
        const group = target.dataset.groupPath === 'root' ? state.config.filter : state.config.filter.rules[Number(target.dataset.groupPath)];
        group.conjunction = target.value;
        renderPop();
        scheduleLoad(0);
        return;
      }
      if (part === 'column' || part === 'operator' || part === 'value') { changeRule(target.closest('[data-rule]').dataset.rule, part, target.value); return; }
      const field = target.dataset.popField;
      if (field === 'sort-key') { state.config.sort = {key:target.value, direction:state.config.sort.direction}; renderPop(); afterLocalChange(); return; }
      if (field === 'sort-direction') { state.config.sort.direction = target.value; afterLocalChange(); return; }
      if (field === 'group-by') { state.config.groupBy = target.value; state.collapsed.clear(); renderPop(); scheduleLoad(0); return; }
      if (field === 'empty-groups') { state.config.showEmptyGroups = target.checked; afterLocalChange(); return; }
      if (field === 'hide-all') { state.config.hiddenColumns = target.checked ? [] : Columns().all().filter(column => !column.fixed).map(column => column.key); renderPop(); afterLocalChange(); return; }
      if (target.dataset.hide) {
        const key = target.dataset.hide;
        const hidden = new Set(state.config.hiddenColumns);
        if (target.checked) hidden.delete(key); else hidden.add(key);
        state.config.hiddenColumns = [...hidden];
        const all = pop.querySelector('[data-pop-field="hide-all"]');
        if (all) all.checked = state.config.hiddenColumns.length === 0;
        afterLocalChange();
      }
    });
    pop.addEventListener('input', event => {
      const target = event.target;
      if (target.dataset.part === 'value' && target.tagName === 'INPUT') { changeRule(target.closest('[data-rule]').dataset.rule, 'value', target.value); return; }
      if (target.dataset.popField === 'hide-search') {
        const term = target.value.trim().toLowerCase();
        pop.querySelectorAll('[data-column-label]').forEach(label => { label.hidden = term !== '' && !label.dataset.columnLabel.includes(term); });
      }
      if (target.dataset.popField === 'col-type-search') {
        const term = target.value.trim().toLowerCase();
        pop.querySelectorAll('[data-type-label]').forEach(button => { button.hidden = term !== '' && !button.dataset.typeLabel.includes(term); });
      }
    });
    pop.addEventListener('submit', event => {
      const form = event.target.closest('[data-pop-form="new-view"]');
      if (!form) return;
      event.preventDefault();
      createView(form);
    });
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && state.pop) closePop(); });
    window.addEventListener('resize', positionPop);
    // Rolagem da página ou do corpo da tabela; a rolagem dentro da própria janelinha não reposiciona.
    window.addEventListener('scroll', event => { if (state.pop && !(event.target instanceof Element && event.target.closest('#kb-pop'))) positionPop(); }, true);
    document.addEventListener('mousedown', event => {
      if (!state.pop) return;
      if (event.target.closest('#kb-pop') || event.target.closest('[data-kb-pop]')) return;
      closePop();
    });
  }

  /** Mudança que não pede dados novos (ordenação, colunas, grupos vazios): só redesenha. */
  function afterLocalChange() {
    renderToolbarState();
    renderBody();
  }

  // ── Visual das tasks ────────────────────────────────────────────────────────
  function initials(name) { return String(name).split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase() || '?'; }
  function avatarColor(name) { let hash = 0; for (const char of String(name)) hash = (hash * 31 + char.charCodeAt(0)) >>> 0; return AVATAR_COLORS[hash % AVATAR_COLORS.length]; }
  function avatar(person) {
    const inner = window.Avatars ? Avatars.inner(person.name, initials(person.name)) : escape(initials(person.name));
    return `<span class="tv-avatar" style="background:${avatarColor(person.name)}" title="${escape(person.name)}">${inner}</span>`;
  }
  function priority(value) {
    if (!value) return '';
    return typeof window.prioBadge === 'function' ? window.prioBadge(value) : `<span class="b bo">${escape(value)}</span>`;
  }
  const optionColor = (field, label) => fieldOptions(field).find(item => item.label === label)?.color || null;
  const statusColor = status => optionColor('status', status) || '#94a3b8';
  function statusChip(status) {
    return `<span class="tv-status" style="--st:${escape(statusColor(status))}">${escape(status || 'Sem status')}</span>`;
  }
  const sprintLabel = task => task.sprints.map(sprint => `S${sprint.number}`).join(', ');
  const historicalNames = task => task.assignees.length ? [] : (task.historicalAssignees || []);

  /** Responsáveis da task; sem conta vinculada, os nomes que vieram do Monday em texto discreto (como no modal). */
  function peopleHtml(task, empty) {
    if (task.assignees.length) return task.assignees.map(avatar).join('');
    const historical = historicalNames(task);
    if (historical.length) {
      return `<span class="tv-muted" title="Responsáveis no Monday, ainda sem conta vinculada no Metrics">${escape(historical.join(', '))}</span>`;
    }
    return `<span class="tv-muted">${escape(empty)}</span>`;
  }

  /** Valor da célula quando a edição na célula (BoardCells) não está disponível. */
  function textCell(task, column) {
    const value = Columns().value(task, column.key);
    switch (column.key) {
      case 'status': return statusChip(task.status);
      case 'priority': return priority(task.priority) || '';
      case 'assignees': return `<span class="tv-people">${peopleHtml(task, '')}</span>`;
      case 'createdBy': return task.createdBy ? `<span class="tv-people">${avatar(task.createdBy)}</span> ${escape(task.createdBy.name)}` : '';
      case 'sprints': return escape(task.sprints.map(sprint => sprint.name).join(', '));
      case 'id': return `<span class="kb-code">#${task.id}</span>`;
      default:
    }
    if (column.option && value) {
      const color = optionColor(column.option, value);
      return color ? `<span class="kb-option" style="--oc:${escape(color)}">${escape(value)}</span>` : escape(value);
    }
    if (column.type === 'checkbox') return value ? '<span class="kb-checked" aria-label="Sim">✓</span>' : '';
    return escape(Columns().text(task, column.key));
  }

  function cellHtml(task, column) {
    if (typeof window.BoardCells?.render === 'function') {
      try {
        const html = window.BoardCells.render(task, column, {editable:Boolean(task.can?.edit) && !column.readonly && !task.archivedAt});
        if (typeof html === 'string') return html;
      } catch (error) { console.error('BoardCells.render', error); }
    }
    return textCell(task, column);
  }

  function card(task) {
    const draggable = !task.archivedAt && Boolean(task.can?.edit);
    const meta = [
      task.type ? `<span class="b bo">${escape(task.type)}</span>` : '',
      priority(task.priority),
      task.sprints.length ? `<span class="b bo" title="Sprint">${escape(sprintLabel(task))}</span>` : '',
      task.archivedAt ? '<span class="b bo">Arquivada</span>' : '',
    ].join('');
    const effort = task.estimateHours !== null || task.realHours !== null
      ? `<span class="tv-hours" title="Real / Estimado">${task.realHours ?? 0}h / ${task.estimateHours ?? '—'}h</span>` : '';
    return `<article class="tv-card" data-task="${task.id}" ${draggable ? 'draggable="true"' : ''}>
        <button type="button" class="tv-card-title" data-open="${task.id}"><span class="kb-code">#${task.id}</span> ${escape(task.name)}</button>
        ${meta ? `<div class="tv-card-meta">${meta}</div>` : ''}
        ${task.epic ? `<div class="tv-client" title="Épico">◈ ${escape(task.epic.name)}</div>` : ''}
        <div class="tv-card-foot"><span class="tv-people">${peopleHtml(task, 'Sem responsável')}</span>${effort}</div>
      </article>`;
  }

  // ── Ordenação ───────────────────────────────────────────────────────────────
  const byPosition = (a, b) => a.position - b.position || a.id - b.id;

  function sortValue(task, key) {
    if (key === 'position') return task.position;
    const column = Columns().get(key);
    const value = Columns().value(task, key);
    if (column?.option) {
      const order = fieldOptions(column.option).map(option => option.label);
      const index = order.indexOf(value);
      return index === -1 ? order.length : index;
    }
    switch (column?.type) {
      case 'number': return value === null ? Number.NEGATIVE_INFINITY : Number(value);
      case 'checkbox': return value ? 1 : 0;
      case 'sprint': return task.sprints.length ? Math.max(...task.sprints.map(sprint => sprint.number)) : -1;
      case 'date': case 'datetime': return value || '';
      default: return Columns().text(task, key).toLowerCase();
    }
  }

  function sortTasks(tasks) {
    const {key, direction} = state.config.sort;
    if (key === 'position') return [...tasks].sort(byPosition);
    const sign = direction === 'desc' ? -1 : 1;
    if (key === 'priority') {
      // Criticidade (Crítica → Baixa); vazio e rótulo desconhecido ficam no fim nos dois sentidos.
      return [...tasks].sort((a, b) => {
        const left = Columns().priorityRank(a.priority), right = Columns().priorityRank(b.priority);
        if (left === null || right === null) return left === right ? byPosition(a, b) : left === null ? 1 : -1;
        return left === right ? byPosition(a, b) : (left - right) * sign;
      });
    }
    return [...tasks].sort((a, b) => {
      const left = sortValue(a, key), right = sortValue(b, key);
      if (left < right) return -sign;
      if (left > right) return sign;
      return byPosition(a, b);
    });
  }

  // ── Grupos da tabela ────────────────────────────────────────────────────────
  function groupKeys(task, by) {
    switch (by) {
      case 'assignees': return task.assignees.length ? task.assignees.map(person => String(person.id)) : [NONE];
      case 'sprints': return task.sprints.length ? task.sprints.map(sprint => String(sprint.id)) : [NONE];
      case 'epic': return [task.epic ? String(task.epic.id) : NONE];
      case 'createdBy': return [task.createdBy ? String(task.createdBy.id) : NONE];
      default: {
        const value = Columns().value(task, by);
        if (value === null || value === undefined || value === '' || (Array.isArray(value) && !value.length)) return [NONE];
        return Array.isArray(value) ? value.map(String) : [String(value)];
      }
    }
  }

  /** Sprints da mais nova para a mais antiga, independentemente de estarem abertas ou encerradas. */
  function orderedSprints() {
    return [...state.sprints].sort((a, b) => b.number - a.number);
  }

  /** Todos os grupos possíveis do agrupamento, na ordem certa (para a ordem e para "Mostrar grupos vazios"). */
  function groupDomain(by) {
    const column = Columns().get(by);
    if (column?.option) return viewFieldOptions(column.option).map(option => ({key:option.label, label:option.label, color:option.color}));
    switch (by) {
      case 'assignees': case 'createdBy': return (state.options?.users || []).map(user => ({key:String(user.id), label:user.name, person:user}));
      case 'sprints': return orderedSprints().map(sprint => ({key:String(sprint.id), label:sprint.name, sprint}));
      case 'epic': return (state.options?.epics || []).map(epic => ({key:String(epic.id), label:epic.name}));
      default: return valueItems(column || {}).map(item => ({key:String(item.value), label:item.label}));
    }
  }

  function buildGroups() {
    const by = groupBy();
    const tasks = sortTasks(state.tasks);
    if (!by) return [{key:'all', label:'Todas as tasks', tasks, color:GROUP_COLORS[0]}];
    const buckets = new Map();
    tasks.forEach(task => groupKeys(task, by).forEach(key => {
      if (!buckets.has(key)) buckets.set(key, []);
      buckets.get(key).push(task);
    }));
    const domain = groupDomain(by);
    if (state.sprintGroups && usesSprintGroups()) {
      const session = state.sprintGroups;
      return [...domain, {key:NONE, label:'Sem sprint', color:'#c4c4c4'}].map((group, index) => {
        const loaded = session.groups.get(group.key);
        return {...group, ...loaded, color:group.color || GROUP_COLORS[index % GROUP_COLORS.length],
          count:loaded?.count ?? group.sprint?.tasks, tasks:loaded?.count != null ? buckets.get(group.key) || [] : []};
      });
    }
    const known = new Set(domain.map(item => item.key));
    const extra = [...buckets.keys()].filter(key => key !== NONE && !known.has(key)).sort((a, b) => a.localeCompare(b, 'pt-BR'))
      .map(key => {
        const sample = buckets.get(key)[0];
        const label = by === 'assignees' ? sample.assignees.find(person => String(person.id) === key)?.name
          : by === 'sprints' ? sample.sprints.find(sprint => String(sprint.id) === key)?.name
          : by === 'epic' ? sample.epic?.name : by === 'createdBy' ? sample.createdBy?.name : key;
        return {key, label:label || key, outdated:true, number:by === 'sprints' ? sample.sprints.find(sprint => String(sprint.id) === key)?.number : undefined};
      });
    const counts = new Map((state.groupCounts || []).map(group => [group.key === null ? NONE : String(group.key), group.count]));
    const noneLabel = {status:'Sem status', assignees:'Sem responsável', sprints:'Sem sprint', epic:'Sem épico', createdBy:'Sem autor'}[by] || 'Sem valor';
    const ordered = [...domain, ...extra];
    if (by === 'sprints') ordered.sort((a, b) => (b.sprint?.number ?? b.number ?? -1) - (a.sprint?.number ?? a.number ?? -1));
    return [...ordered, {key:NONE, label:noneLabel, color:'#c4c4c4'}]
      .map((group, index) => ({...group, color:group.color || GROUP_COLORS[index % GROUP_COLORS.length], tasks:buckets.get(group.key) || [], count:counts.get(group.key)}))
      .filter(group => group.tasks.length || group.count || (state.config.showEmptyGroups && group.key !== NONE));
  }

  function visibleColumns() {
    const hidden = new Set(state.config.hiddenColumns);
    return orderedColumns().filter(column => column.fixed || !hidden.has(column.key));
  }

  function sprintHeader(sprint) {
    const dates = `<span class="kb-group-dates">${brDate(sprint.startsOn)} – ${brDate(sprint.endsOn)}</span>`;
    if (sprint.completedAt) return `${dates}<span class="b bo">Encerrada</span>`;
    if (!sprint.isCurrent) return `${dates}<span class="b bw">Aberta</span>`;
    const complete = canManageSprints() ? `<button type="button" class="kb-btn kb-complete" data-complete-sprint="${sprint.id}">✓ Concluir sprint</button>` : '';
    return `${dates}<span class="b bval">Sprint atual</span>${complete}`;
  }

  /** Barra horizontal de % por opção (status, tipo, prioridade, planejada), nas cores do catálogo; tooltip com rótulo, quantidade e %. */
  function optionBar(tasks, column, note) {
    const counts = new Map();
    tasks.forEach(task => { const label = Columns().value(task, column.key) || ''; counts.set(label, (counts.get(label) || 0) + 1); });
    const known = fieldOptions(column.option).map(option => option.label);
    const labels = [...known.filter(label => counts.has(label)), ...[...counts.keys()].filter(label => label && !known.includes(label)), ...(counts.has('') ? [''] : [])];
    const segments = labels.map(label => {
      const count = counts.get(label);
      const share = count / tasks.length * 100;
      const color = label ? optionColor(column.option, label) || 'var(--muted)' : 'var(--border)';
      const text = `${label || 'Sem valor'}: ${count} (${share.toLocaleString('pt-BR', {maximumFractionDigits:1})}%)${note}`;
      return `<span class="kb-bar-seg" style="width:${share}%;background:${escape(color)}" title="${escape(text)}"></span>`;
    }).join('');
    return `<div class="kb-bar" role="img" aria-label="Distribuição de ${escape(column.label)} no grupo">${segments}</div>`;
  }

  /**
   * Rodapé do grupo, só com as tasks carregadas dele (`partial`: o grupo tem mais tasks no servidor): barra de % nas colunas de
   * opção, total nas de número (horas em "101,5 horas") e "Sim N · Não M" nas caixas de seleção. As demais ficam vazias.
   */
  function sumCell(tasks, column, partial = false) {
    const note = partial ? ' · só as tasks carregadas' : '';
    if (!tasks.length) return '';
    if (column.option) return optionBar(tasks, column, note);
    if (column.type === 'checkbox') {
      const yes = tasks.filter(task => Columns().value(task, column.key)).length;
      return `<span class="kb-foot-count" title="Tasks marcadas e não marcadas no grupo${note}">Sim ${yes} · Não ${tasks.length - yes}</span>`;
    }
    if (column.type !== 'number' || column.key === 'id') return '';
    const values = tasks.map(task => Columns().value(task, column.key)).filter(value => value !== null && value !== undefined && value !== '');
    if (!values.length) return '';
    const total = values.reduce((sum, value) => sum + Number(value), 0);
    const text = column.unit === 'h' ? Columns().formatHours(total) : `${total.toLocaleString('pt-BR', {maximumFractionDigits:1})}${column.unit || ''}`;
    return `<span title="Soma do grupo${note}">${text}</span>`;
  }

  /** Colunas visíveis, recolhidas e a célula final (coluna "+") da tabela: o que renderTable e updateSavedTask usam. */
  function tableLayout() {
    const narrow = new Set(state.config.collapsedColumns || []);
    const addColumn = canManageColumns();
    return {columns:visibleColumns(), addColumn, isCollapsed:column => !column.fixed && narrow.has(column.key), tail:addColumn ? '<td class="kb-col-add-cell"></td>' : ''};
  }

  function tableRow(task, {columns, isCollapsed, tail}) {
    return `<tr data-task="${task.id}" class="${state.selected.has(task.id) ? 'selected' : ''} ${task.archivedAt ? 'archived' : ''}">
        <td class="kb-check"><input type="checkbox" data-select="${task.id}" ${state.selected.has(task.id) ? 'checked' : ''} aria-label="Selecionar #${task.id}"></td>
        ${columns.map(column => column.key === 'name'
          ? `<td class="kb-sticky kb-cell-name" data-col="name"><div class="kb-name-wrap"><button type="button" class="tv-row-title" data-open="${task.id}" title="${escape(task.name)}">${escape(task.name)}</button>${task.commentsCount ? `<span class="kb-comments" title="Comentários">💬 ${task.commentsCount}</span>` : ''}</div></td>`
          : isCollapsed(column) ? '<td class="kb-cell kb-col-collapsed"></td>'
          : `<td class="kb-cell kb-type-${escape(column.type)}" data-col="${escape(column.key)}">${cellHtml(task, column)}</td>`).join('')}${tail}
      </tr>`;
  }

  /** Linha de somas do grupo (colunas de número). */
  function groupFoot(group, {columns, isCollapsed, tail}) {
    return `<tr><td></td>${columns.map(column => `<td class="kb-sum">${isCollapsed(column) ? '' : sumCell(group.tasks, column, group.count > group.tasks.length)}</td>`).join('')}${tail}</tr>`;
  }

  const countLabel = count => `${count} task${count === 1 ? '' : 's'}`;

  /**
   * Célula salva: troca só as linhas da task (ela aparece em mais de um grupo quando tem várias sprints ou pessoas) e as
   * somas dos grupos. Se o valor salvo muda o grupo da task, tira a linha do grupo antigo, põe no novo e acerta os
   * contadores. Só redesenha tudo quando o grupo novo ainda não está na tela.
   */
  function updateSavedTask(previous, saved) {
    const body = el('kb-body');
    const by = groupBy();
    const before = by ? groupKeys(previous, by) : ['all'];
    const after = by ? groupKeys(saved, by) : ['all'];
    const moved = before.some(key => !after.includes(key)) || after.some(key => !before.includes(key));
    if (usesSprintGroups() && state.sprintGroups) {
      if (moved) loadTasks(); else renderBody();
      return;
    }
    const groups = new Map(buildGroups().map(group => [group.key, group]));
    const touched = [...new Set([...before, ...after])];
    if (touched.some(key => !body.querySelector(`.kb-group[data-group="${CSS.escape(key)}"]`) && groups.has(key))) { renderBody(); return; }
    if (moved && state.groupCounts) {
      state.groupCounts = state.groupCounts.map(group => {
        const key = group.key === null ? NONE : String(group.key);
        return {...group, count:group.count - Number(before.includes(key) && !after.includes(key)) + Number(after.includes(key) && !before.includes(key))};
      });
      after.filter(key => !before.includes(key) && !state.groupCounts.some(group => (group.key === null ? NONE : String(group.key)) === key))
        .forEach(key => state.groupCounts.push({key:key === NONE ? null : key, count:1}));
    }
    const layout = tableLayout();
    touched.forEach(key => {
      const section = body.querySelector(`.kb-group[data-group="${CSS.escape(key)}"]`);
      if (!section) return;
      const group = groups.get(key);
      if (!group) { section.remove(); return; }
      section.querySelector('.kb-group-count').textContent = countLabel(group.count ?? group.tasks.length);
      const tbody = section.querySelector('tbody');
      if (!tbody) return;
      if (moved) {
        const limit = state.groupLimits[key] || ROWS_PER_GROUP;
        tbody.innerHTML = group.tasks.slice(0, limit).map(task => tableRow(task, layout)).join('')
          || `<tr><td colspan="${layout.columns.length + 1 + (layout.addColumn ? 1 : 0)}" class="tv-empty">Nenhuma task neste grupo.</td></tr>`;
      } else {
        tbody.querySelectorAll(`tr[data-task="${saved.id}"]`).forEach(row => { row.outerHTML = tableRow(saved, layout); });
      }
      const foot = section.querySelector('tfoot');
      if (foot) foot.innerHTML = groupFoot(group, layout);
    });
    renderBulk();
  }

  function renderTable() {
    const groups = buildGroups();
    const {key:sortKey, direction} = state.config.sort;
    const layout = tableLayout();
    const {columns, isCollapsed, addColumn, tail} = layout;
    const colgroup = `<colgroup><col style="width:36px">${columns.map(column => `<col data-col-width="${escape(column.key)}" style="width:${isCollapsed(column) ? 40 : columnWidth(column)}px">`).join('')}${addColumn ? '<col style="width:44px">' : ''}</colgroup>`;
    const head = groupKey => `<thead><tr><th class="kb-check" scope="col"><input type="checkbox" data-select-group="${escape(groupKey)}" aria-label="Selecionar todas do grupo"></th>${columns.map(column => {
      const key = escape(column.key);
      const menu = `<button type="button" class="kb-col-menu" data-kb-pop="col-menu" data-col-key="${key}" aria-label="Opções da coluna ${escape(column.label)}" title="Opções da coluna">⋯</button>`;
      if (isCollapsed(column)) {
        return `<th scope="col" class="kb-col-collapsed" data-col-key="${key}" title="${escape(column.label)} (recolhida)">${menu}</th>`;
      }
      const sorted = column.key === sortKey;
      const aria = sorted ? (direction === 'asc' ? 'ascending' : 'descending') : 'none';
      const drag = column.key === 'name' ? '' : ' draggable="true"';
      return `<th scope="col" aria-sort="${aria}" class="${column.fixed ? 'kb-sticky' : ''}" data-col-key="${key}"${drag}><div class="kb-th"><button type="button" class="kb-sort" data-sort="${key}" title="Classificar por ${escape(column.label)}${drag ? ' · arraste para mudar a ordem' : ''}">${escape(column.label)}${sorted ? (direction === 'asc' ? ' ▲' : ' ▼') : ''}</button>${menu}</div><span class="kb-col-resize" data-col-resize="${key}" draggable="false" aria-hidden="true"></span></th>`;
    }).join('')}${addColumn ? '<th scope="col" class="kb-col-add-cell"><button type="button" class="kb-col-add" data-kb-pop="col-add" aria-label="Adicionar coluna" title="Adicionar coluna">+</button></th>' : ''}</tr></thead>`;
    const row = task => tableRow(task, layout);

    const html = groups.map(group => {
      const lazy = usesSprintGroups() && state.sprintGroups;
      const collapsed = lazy ? !lazy.expanded.has(group.key) : state.collapsed.has(group.key);
      const limit = state.groupLimits[group.key] || ROWS_PER_GROUP;
      const shown = group.tasks.slice(0, limit);
      const count = group.count ?? (lazy ? null : group.tasks.length);
      const extra = group.sprint ? sprintHeader(group.sprint) : '';
      const person = group.person ? avatar(group.person) : '';
      const colSpan = columns.length + 1 + (addColumn ? 1 : 0);
      const collapseBtn = key => `<button type="button" class="kb-collapse" data-collapse="${escape(key)}" aria-expanded="${!collapsed}" aria-label="${collapsed ? 'Abrir' : 'Recolher'} o grupo">${collapsed ? '▸' : '▾'}</button>`;
      const headTitle = `${person}<h3 title="${escape(group.label)}${group.outdated ? ' (fora das opções)' : ''}">${escape(group.label)}</h3>
            ${count === null ? '' : `<span class="kb-group-count">${countLabel(count)}</span>`}
            ${extra}`;
      const lines = collapsed
        ? `<div class="kb-grid-wrap"><table class="kb-table kb-grid">${colgroup}<tbody><tr class="kb-group-collapsed-row">
            <td class="kb-check">${collapseBtn(group.key)}</td>
            <td colspan="${colSpan - 1}" class="kb-group-head-cell"><div class="kb-group-head">${headTitle}</div></td>
          </tr></tbody></table></div>`
        : group.loading ? '<p class="tv-muted kb-partial" role="status">Carregando…</p>'
        : group.error ? `<p class="tv-muted kb-partial" role="status">${escape(group.error)} Recolha e reabra o grupo para tentar novamente.</p>`
        : `<header class="kb-group-head">
            ${collapseBtn(group.key)}
            ${headTitle}
          </header>
          <div class="kb-grid-wrap"><table class="kb-table kb-grid">${colgroup}${head(group.key)}
            <tbody>${shown.map(row).join('') || `<tr><td colspan="${colSpan}" class="tv-empty">Nenhuma task neste grupo.</td></tr>`}</tbody>
            ${shown.length ? `<tfoot>${groupFoot(group, layout)}</tfoot>` : ''}
          </table></div>
          ${group.tasks.length > limit ? `<button type="button" class="kb-link kb-more" data-more="${escape(group.key)}">Mostrar mais ${Math.min(ROWS_PER_GROUP, group.tasks.length - limit)} de ${group.tasks.length - limit} restantes</button>` : ''}
          ${count > group.tasks.length ? `<p class="tv-muted kb-partial">${count - group.tasks.length} task(s) deste grupo não foram carregadas; refine os filtros para vê-las.</p>` : ''}`;
      return `<section class="kb-group ${collapsed ? 'collapsed' : ''}" data-group="${escape(group.key)}" style="--gc:${escape(group.color)}">
          ${lines}
        </section>`;
    }).join('');
    return `<div class="kb-groups">${html || '<div class="tv-empty">Nenhuma task com esses filtros.</div>'}</div>`;
  }

  // ── Kanban ──────────────────────────────────────────────────────────────────
  /** Status da condição "Status é um de" do filtro "E" da raiz (ex.: visão Triagem); null sem essa condição. */
  function filteredStatuses() {
    const filter = state.config.filter;
    if ((filter.conjunction || 'and') !== 'and') return null;
    const rule = filter.rules.find(item => !item.rules && item.column === 'status' && item.operator === 'is' && Array.isArray(item.value) && item.value.length);
    return rule ? rule.value : null;
  }

  /**
   * Colunas do Kanban: os status do catálogo (só os do filtro "Status é um de", quando a visão tem), na ordem do
   * catálogo, mais "Sem status" e os status fora do catálogo que ainda têm tasks.
   */
  function columns() {
    const only = filteredStatuses();
    const catalog = fieldOptions('status');
    const configured = (only ? catalog.filter(option => only.includes(option.label)) : catalog)
      .map(option => ({key:option.label, label:option.label, color:option.color || '#94a3b8'}));
    const known = new Set(catalog.map(option => option.label));
    const extra = [...new Set(state.tasks.map(task => task.status).filter(status => status && !known.has(status)))]
      .map(status => ({key:status, label:status, color:'#94a3b8', outdated:true}));
    const none = state.tasks.some(task => !task.status) || configured.length === 0 ? [{key:NO_STATUS, label:'Sem status', color:'#cbd5e1'}] : [];
    return [...none, ...configured, ...extra];
  }

  const columnOf = task => task.status || NO_STATUS;

  function renderBoard() {
    const hint = can('edit') ? 'Arraste um cartão para outra coluna para mudar o status.'
      : 'Você pode ver as tasks; mudar o status pelo Kanban depende da permissão de editar.';
    const list = columns();
    const sorted = sortTasks(state.tasks);
    return `<div class="tv-toolbar"><span class="tv-muted">${hint}</span></div>
      <div class="tv-board kb-board">${list.map(column => {
        const tasks = sorted.filter(task => columnOf(task) === column.key);
        return `<section class="tv-column" data-column="${escape(column.key)}" style="--stage:${escape(column.color)}">
          <header><span class="tv-dot" style="background:${escape(column.color)}"></span><h3 title="${escape(column.label)}${column.outdated ? ' (fora das opções)' : ''}">${escape(column.label)}</h3><span class="tv-count">${tasks.length}</span></header>
          <div class="tv-cards">${tasks.map(card).join('') || '<div class="tv-empty">Nenhuma task</div>'}</div>
        </section>`;
      }).join('')}</div>`;
  }

  function renderBody() {
    const body = el('kb-body');
    if (!state.options) { body.innerHTML = state.loading ? '<div class="tv-empty">Carregando…</div>' : ''; return; }
    el('kb-count').textContent = usesSprintGroups() && state.sprintGroups ? `${state.tasks.length} task(s) carregada(s)`
      : state.loading ? (state.tasks.length && state.total > state.tasks.length ? `Carregando… ${state.tasks.length} de ${state.total}` : '') : state.total > state.tasks.length
      ? `${state.tasks.length} de ${state.total} task(s) carregadas` : `${state.total} task(s)`;
    if (state.loading && !state.tasks.length) { body.innerHTML = '<div class="tv-empty">Carregando…</div>'; renderBulk(); return; }
    body.innerHTML = state.mode === 'list' ? renderTable() : renderBoard();
    if (state.mode === 'list') bindCells();
    renderBulk();
    if (state.pop?.name === 'filter') {
      const counter = el('kb-pop').querySelector('h4 .tv-muted');
      if (counter) counter.textContent = filterCount();
    }
  }

  /** Liga a edição na célula (public/board-cells.js) uma única vez ao corpo da tabela, se ela existir. */
  function bindCells() {
    if (state.cellsBound || typeof window.BoardCells?.bind !== 'function') return;
    state.cellsBound = true;
    window.BoardCells.bind(el('kb-body'), saved => {
      if (saved && saved.id) {
        const index = state.tasks.findIndex(task => task.id === saved.id);
        if (index === -1) return;
        const previous = state.tasks[index];
        state.tasks[index] = {...previous, ...saved};
        if (hasFilters() || previous.status !== saved.status) {
          rememberLocal(saved.id, saved);
          loadTasks();
        } else if (state.mode === 'list') updateSavedTask(previous, state.tasks[index]);
        else renderBody();
      } else {
        loadTasks();
      }
    });
  }

  // ── Seleção em massa ────────────────────────────────────────────────────────
  function renderBulk() {
    const bar = el('kb-bulk');
    const count = state.selected.size;
    bar.hidden = state.mode !== 'list' || count === 0;
    if (bar.hidden) { bar.innerHTML = ''; closeBulkEdit(); return; }
    const selected = state.tasks.filter(task => state.selected.has(task.id));
    const statusOptions = viewFieldOptions('status').filter(option => selected.some(task => canSetStatus(task, option.label)))
      .map(option => ({value:option.label, label:option.label}));
    const archivable = selected.filter(task => task.can?.archive && !task.archivedAt).length;
    bar.innerHTML = `<strong>${count} task(s) selecionada(s)</strong>
      <select class="kb-select" id="kb-bulk-status" aria-label="Mudar status das selecionadas" ${statusOptions.length ? '' : 'disabled'}>${optionsHtml(statusOptions, 'Mudar status…', '')}</select>
      <button type="button" class="kb-btn" data-bulk="archive" ${archivable ? '' : 'disabled'}>Arquivar (${archivable})</button>
      <button type="button" class="kb-btn" data-bulk="field" ${selected.some(task => task.can?.edit) ? '' : 'disabled'} aria-expanded="${Boolean(state.bulkEdit)}">Alterar campo</button>
      <button type="button" class="kb-btn" data-bulk="clear">Limpar seleção</button>`;
  }

  // ── Alterar campo em massa (POST /api/tasks/bulk-update) ────────────────────
  /** Tipos de coluna com várias escolhas: o valor é uma lista e dá para substituir, adicionar ou remover. */
  const LIST_TYPES = ['people', 'sprint', 'tags'];
  const bulkColumns = () => Columns().all().filter(column => column.editable !== false && !column.readonly && !['id', 'name'].includes(column.key)
    && !['timeline', 'datetime', 'person', 'readonly'].includes(column.type) && column.key !== window.BoardCells?.TIME_TRACKING_COLUMN?.key);

  /** Opções de uma coluna de escolha (status/etiquetas), com as cores do catálogo. */
  function choiceItems(column) {
    if (column.option || ['status', 'priority', 'type', 'planned'].includes(column.key)) {
      return viewFieldOptions(column.option || column.key).map(option => ({value:option.label, label:option.label, color:option.color}));
    }
    return (column.options || []).map(option => typeof option === 'string' ? {value:option, label:option} : {value:option.label ?? option.value, label:option.label ?? option.value, color:option.color});
  }

  function bulkPanel() {
    let panel = el('kb-bulk-edit');
    if (!panel) {
      panel = document.createElement('div');
      panel.id = 'kb-bulk-edit';
      panel.className = 'kb-bulk-edit';
      panel.hidden = true;
      el('kb-bulk').after(panel);
      panel.addEventListener('change', event => { if (event.target.name === 'field') { state.bulkEdit = {field:event.target.value}; renderBulkEdit(); } });
      panel.addEventListener('click', event => {
        if (event.target.closest('[data-bulk-cancel]')) closeBulkEdit();
        if (event.target.closest('[data-bulk-apply]')) applyBulkEdit();
      });
    }
    return panel;
  }

  function closeBulkEdit() {
    state.bulkEdit = null;
    const panel = el('kb-bulk-edit');
    if (panel) { panel.hidden = true; panel.innerHTML = ''; }
    el('kb-bulk')?.querySelector('[data-bulk=field]')?.setAttribute('aria-expanded', 'false');
  }

  /** Editor do valor conforme o tipo da coluna escolhida. */
  function bulkEditor(column) {
    const list = LIST_TYPES.includes(column.type);
    const checks = items => `<div class="kb-bulk-choices">${items.map(item => `<label class="tv-check"><input type="checkbox" name="value" value="${escape(item.value)}"> ${item.color ? `<span class="kb-option" style="--oc:${escape(item.color)}">${escape(item.label)}</span>` : escape(item.label)}</label>`).join('')}</div>`;
    const mode = list ? `<select class="kb-select" name="mode" aria-label="Como aplicar"><option value="replace">Substituir</option><option value="add">Adicionar</option><option value="remove">Remover</option></select>` : '';
    switch (column.type) {
      case 'status': case 'option': {
        const items = choiceItems(column);
        if (!items.length) return '<input class="tsrch" name="value" type="text" maxlength="80" placeholder="Valor">';
        return `<div class="kb-bulk-choices">${items.map((item, index) => `<label class="tv-check"><input type="radio" name="value" value="${escape(item.value)}" ${index === 0 ? 'checked' : ''}> <span class="kb-option" style="--oc:${escape(item.color || '#94a3b8')}">${escape(item.label)}</span></label>`).join('')}</div>`;
      }
      case 'people': return `${mode}${checks(userItems())}`;
      case 'sprint': return `${mode}${checks(sprintItems())}`;
      case 'tags': return `${mode}${checks(choiceItems(column))}`;
      case 'epic': return `<select class="kb-select" name="value">${optionsHtml(epicItems(), null, '')}</select>`;
      case 'date': return '<input class="tsrch" name="value" type="date">';
      case 'number': return '<input class="tsrch" name="value" type="number" step="any" min="0">';
      case 'checkbox': return '<select class="kb-select" name="value"><option value="1">Sim (marcar)</option><option value="0">Não (desmarcar)</option></select>';
      case 'long_text': return '<textarea class="tsrch" name="value" rows="3"></textarea>';
      default: return `<input class="tsrch" name="value" type="${{link:'url', email:'email', phone:'tel'}[column.type] || 'text'}" maxlength="2000">`;
    }
  }

  function renderBulkEdit() {
    const panel = bulkPanel();
    const columns = bulkColumns();
    const field = state.bulkEdit?.field || columns[0]?.key || '';
    const column = Columns().get(field);
    panel.innerHTML = `<form class="kb-pop-form" onsubmit="return false">
        <h4>Alterar campo de ${state.selected.size} task(s)</h4>
        <select class="kb-select" name="field" aria-label="Campo">${columns.map(item => `<option value="${escape(item.key)}" ${item.key === field ? 'selected' : ''}>${escape(item.label)}</option>`).join('')}</select>
        ${column ? bulkEditor(column) : ''}
        <label class="tv-check"><input type="checkbox" name="clear"> Limpar campo</label>
        <p class="tv-muted">As permissões são conferidas para cada tarefa selecionada.</p>
        <p class="kb-error" role="alert"></p>
        <div class="kb-filter-actions"><button type="button" class="kb-btn kb-primary" data-bulk-apply>Aplicar</button><button type="button" class="kb-btn" data-bulk-cancel>Cancelar</button></div>
      </form>`;
    state.bulkEdit = {field};
    panel.hidden = false;
  }

  function bulkValue(form, column) {
    if (form.elements.clear.checked) return null;
    const checked = [...form.querySelectorAll('input[name=value]:checked')].map(input => input.value);
    const single = form.elements.value?.value ?? '';
    switch (column.type) {
      case 'people': case 'sprint': return checked.map(Number);
      case 'tags': return checked;
      case 'status': case 'option': return form.querySelector('input[name=value][type=radio]') ? (checked[0] ?? null) : (single || null);
      case 'epic': return single === '' ? null : Number(single);
      case 'number': return single === '' ? null : Number(single);
      case 'checkbox': return single === '1';
      default: return single === '' ? null : single;
    }
  }

  async function applyBulkEdit() {
    const form = el('kb-bulk-edit').querySelector('form');
    const column = Columns().get(form.elements.field.value);
    if (!column) return;
    const value = bulkValue(form, column);
    const ids = state.tasks.filter(task => state.selected.has(task.id) && task.can?.edit).map(task => task.id);
    const skippedHere = state.selected.size - ids.length;
    if (!ids.length) {
      form.querySelector('.kb-error').textContent = 'Nenhuma tarefa selecionada pode receber esse campo.';
      return;
    }
    const button = form.querySelector('[data-bulk-apply]');
    button.disabled = true;
    try {
      const result = await requestSprintChange('/api/tasks/bulk-update', 'POST', {ids, field:column.key, value, mode:form.elements.mode?.value || 'replace'});
      if (result === null) return;
      const skipped = result.summary.skipped + skippedHere;
      const reasons = result.skipped.slice(0, 3).map(item => `#${item.id}: ${item.message}`).join('; ');
      toast(`${column.label}: ${result.summary.updated} task(s) atualizada(s)${skipped ? `; ${skipped} pulada(s)${reasons ? ` — ${reasons}` : ''}` : ''}.`, skipped ? 'error' : 'success');
      closeBulkEdit();
      state.selected.clear();
      await loadTasks();
    } catch (error) {
      form.querySelector('.kb-error').textContent = error.message;
    } finally {
      button.disabled = false;
    }
  }

  async function bulkStatus(status) {
    if (!status) return;
    const targets = state.tasks.filter(task => state.selected.has(task.id) && canSetStatus(task, status));
    if (!targets.length || !confirm(`Mudar o status de ${targets.length} task(s) para "${status}"?`)) { renderBulk(); return; }
    try {
      const result = await requestSprintChange('/api/tasks/bulk-update', 'POST', {ids:targets.map(task => task.id), field:'status', value:status, mode:'replace'});
      if (result === null) { renderBulk(); return; }
      state.selected.clear();
      const skipped = result.summary.skipped;
      toast(`Status alterado para "${status}": ${result.summary.updated} task(s)${skipped ? `; ${skipped} pulada(s)` : ''}.`, skipped ? 'error' : 'success');
      document.dispatchEvent(new CustomEvent('metrics:task-changed'));
      await loadTasks();
    } catch (error) {
      toast(error.message, 'error');
      renderBulk();
    }
  }

  async function bulkArchive() {
    const targets = state.tasks.filter(task => state.selected.has(task.id) && task.can?.archive && !task.archivedAt);
    if (!targets.length || !confirm(`Arquivar ${targets.length} task(s)?`)) return;
    await runBulk(targets, task => request(`/api/tasks/${task.id}/archive`, 'POST'), 'Arquivada(s)');
  }

  async function runBulk(targets, action, done) {
    let ok = 0;
    const failures = [];
    for (const task of targets) {
      try { await action(task); ok++; } catch (error) { failures.push(`#${task.id}: ${error.message}`); }
    }
    state.selected.clear();
    toast(failures.length ? `${done}: ${ok}. Falharam ${failures.length} — ${failures.slice(0, 3).join('; ')}` : `${done}: ${ok} task(s).`, failures.length ? 'error' : 'success');
    document.dispatchEvent(new CustomEvent('metrics:task-changed'));
    await loadTasks();
  }

  function toggleSelection(ids, on) {
    ids.forEach(id => { if (on) state.selected.add(id); else state.selected.delete(id); });
    renderBody();
  }

  // ── Concluir sprint ─────────────────────────────────────────────────────────
  function openCompleteSprint(id) {
    const sprint = state.sprints.find(item => item.id === id);
    if (!sprint) return;
    state.completing = sprint;
    el('kb-complete-title').textContent = `Concluir a ${sprint.name}`;
    el('kb-complete-text').textContent = `${brDate(sprint.startsOn)} a ${brDate(sprint.endsOn)} · ${sprint.tasks} task(s), ${sprint.openTasks} pendente(s). Depois de concluída, ela deixa de ser a sprint atual.`;
    const carry = el('kb-complete-carry');
    carry.checked = sprint.openTasks > 0;
    carry.disabled = sprint.openTasks === 0;
    el('kb-complete-carry-label').textContent = sprint.openTasks
      ? `Levar as ${sprint.openTasks} task(s) pendentes para a próxima sprint`
      : 'Nenhuma task pendente para levar';
    el('kb-complete-error').textContent = '';
    el('kb-complete-dialog').showModal();
  }

  async function confirmCompleteSprint(event) {
    event.preventDefault();
    const sprint = state.completing;
    if (!sprint) return;
    const carry = el('kb-complete-carry').checked;
    const button = el('kb-complete-confirm');
    button.disabled = true;
    try {
      const result = await request(`/api/sprints/${sprint.id}/complete`, 'POST', {carry_over:carry});
      el('kb-complete-dialog').close();
      state.completing = null;
      toast(carry ? `${sprint.name} concluída; ${result.carriedOver} task(s) levada(s) para a próxima sprint.` : `${sprint.name} concluída.`, 'success');
      if (!usesSprintGroups()) await loadSprints();
      loadTasks();
    } catch (error) {
      el('kb-complete-error').textContent = error.message;
    } finally {
      button.disabled = false;
    }
  }

  // ── Arrastar (Kanban) ───────────────────────────────────────────────────────
  function dropTarget(event) {
    const column = event.target.closest?.('.tv-column[data-column]');
    if (!column) return null;
    const task = state.tasks.find(item => item.id === state.dragging);
    const status = column.dataset.column === NO_STATUS ? null : column.dataset.column;
    if (!task || (task.status || null) === status || !canSetStatus(task, status)) return null;
    const cards = [...column.querySelectorAll('.tv-card[data-task]')].filter(item => item.dataset.task !== String(state.dragging));
    const before = cards.find(item => { const box = item.getBoundingClientRect(); return event.clientY < box.top + box.height / 2; });
    return {column, before:before ? Number(before.dataset.task) : null};
  }

  function clearMarkers() {
    document.querySelectorAll('#kb-body .tv-column.over').forEach(column => column.classList.remove('over'));
    document.querySelectorAll('#kb-body .kb-marker').forEach(marker => marker.remove());
  }

  function showMarker(target) {
    clearMarkers();
    target.column.classList.add('over');
    const marker = document.createElement('div');
    marker.className = 'kb-marker';
    const list = target.column.querySelector('.tv-cards');
    const before = target.before === null ? null : list.querySelector(`.tv-card[data-task="${target.before}"]`);
    list.insertBefore(marker, before);
  }

  /** Soltar o cartão em outra coluna muda o status da task (PATCH). */
  async function drop(taskId, target) {
    const task = state.tasks.find(item => item.id === taskId);
    if (!task) return;
    const status = target.column.dataset.column === NO_STATUS ? null : target.column.dataset.column;
    if ((task.status || null) === status) return;
    if (!canSetStatus(task, status)) { toast('Este status não está disponível para esta tarefa.', 'error'); return; }

    const snapshotTasks = state.tasks.map(item => ({...item}));
    task.status = status;
    renderBody();

    try {
      const result = await patchStatus(task, status);
      if (result === null) { state.tasks = snapshotTasks; renderBody(); return; }
      rememberLocal(task.id, {...result.task, position:task.position});
      // Uma carga que estava em andamento pode ter trocado a lista: a tela segue o que foi gravado.
      state.tasks = applyLocal(state.tasks);
      toast(`Status alterado para "${status || 'Sem status'}".`, 'success');
    } catch (error) {
      state.tasks = snapshotTasks;
      toast(error.message, 'error');
    }
    if (hasFilters()) await loadTasks(); else renderBody();
  }

  // ── Detalhe ─────────────────────────────────────────────────────────────────
  function openTask(id) {
    const task = state.tasks.find(item => item.id === id);
    if (typeof window.ItemDetail?.openTask === 'function') { window.ItemDetail.openTask(id); return; }
    if (task?.mondayItemId && typeof window.ItemDetail?.open === 'function') { window.ItemDetail.open(String(task.mondayItemId)); return; }
    toast('O detalhe das tasks do Metrics ainda não está disponível nesta versão.', 'error');
  }

  // ── Entrada na tela ─────────────────────────────────────────────────────────
  /** Entrar de novo na tela já aberta (ex.: voltar do link ?task= do modal) não recarrega tudo por cima do que está na tela. */
  function enter() {
    if (state.active && state.started) return;
    state.active = true;
    state.started = true;
    loadScreen();
  }

  function leave() { state.active = false; closePop(); window.BoardCells?.setStatusScope?.(null); }

  function bind() {
    const page = document.querySelector('.kb-page');
    if (!page || !window.BoardColumns) return;
    // Mudança feita no modal da task (ItemDetail.openTask): a lista se atualiza sem recarregar a página.
    // A task que veio no aviso já entra na tela (ou sai, se foi excluída ou arquivada), sem esperar a carga.
    document.addEventListener('metrics:task-changed', event => {
      const changed = event.detail?.task;
      if (changed?.id && state.started) {
        const archived = archivedMode(state.config.archived);
        const gone = event.detail.deleted || ('archivedAt' in changed && archived !== 'all' && Boolean(changed.archivedAt) !== (archived === 'only'));
        if (gone) removeLocally([changed.id]);
        else if (state.tasks.some(task => task.id === changed.id)) { rememberLocal(changed.id, changed); state.tasks = applyLocal(state.tasks); renderBody(); }
      }
      if (state.active && state.started && !state.loading) loadTasks();
    });
    // Etiquetas editadas na célula (BoardCells): as opções mudam e os valores renomeados nas tasks também.
    document.addEventListener('metrics:board-labels-changed', event => {
      if (!state.active) return;
      // Mostra os nomes novos na hora; depois confirma com o servidor (opções e tasks).
      const renames = event.detail.renames || {};
      const key = event.detail.column;
      if (key && Object.keys(renames).length) {
        const rename = value => Array.isArray(value) ? value.map(item => renames[item] ?? item) : (renames[value] ?? value);
        const customKey = Columns().get(key)?.customKey ?? key.slice(7);
        state.tasks = state.tasks.map(task => Columns().isCustom(key)
          ? {...task, custom:{...(task.custom || {}), [customKey]: rename(task.custom?.[customKey] ?? null)}}
          : {...task, [key]: rename(task[key] ?? null)});
      }
      reloadColumns().then(loadTasks).catch(error => toast(error.message, 'error'));
    });
    bindPop();
    bindTabDrag(el('kb-view-tabs'));
    page.addEventListener('click', event => {
      const viewTab = event.target.closest('[data-view-tab]');
      if (viewTab) { chooseView(viewTab.dataset.viewTab); return; }
      const pop = event.target.closest('[data-kb-pop]');
      if (pop && !event.target.closest('#kb-pop')) { openPop(pop.dataset.kbPop, pop); return; }
      const quick = event.target.closest('[data-kb-quick]');
      if (quick && !event.target.closest('#kb-pop')) { toggleCurrentSprint(); return; }
      const mode = event.target.closest('[data-kb-mode]');
      if (mode) { state.mode = mode.dataset.kbMode; renderToolbarState(); loadTasks(); return; }
      const open = event.target.closest('[data-open]');
      if (open) { openTask(Number(open.dataset.open)); return; }
      const sort = event.target.closest('[data-sort]');
      if (sort) {
        const key = sort.dataset.sort;
        state.config.sort = {key, direction:state.config.sort.key === key && state.config.sort.direction === 'asc' ? 'desc' : 'asc'};
        afterLocalChange();
        return;
      }
      const collapse = event.target.closest('[data-collapse]');
      if (collapse) {
        const key = collapse.dataset.collapse;
        const lazy = usesSprintGroups() && state.sprintGroups;
        if (lazy) {
          if (lazy.expanded.has(key)) lazy.expanded.delete(key);
          else { lazy.expanded.add(key); loadSprintGroup(lazy, key); }
          renderBody();
          return;
        }
        if (state.collapsed.has(key)) state.collapsed.delete(key); else state.collapsed.add(key);
        renderBody();
        return;
      }
      const more = event.target.closest('[data-more]');
      if (more) { state.groupLimits[more.dataset.more] = (state.groupLimits[more.dataset.more] || ROWS_PER_GROUP) + ROWS_PER_GROUP; renderBody(); return; }
      const complete = event.target.closest('[data-complete-sprint]');
      if (complete) { openCompleteSprint(Number(complete.dataset.completeSprint)); return; }
      const bulk = event.target.closest('[data-bulk]');
      if (bulk) {
        if (bulk.dataset.bulk === 'clear') { state.selected.clear(); renderBody(); }
        if (bulk.dataset.bulk === 'archive') bulkArchive();
        if (bulk.dataset.bulk === 'field') { if (state.bulkEdit) closeBulkEdit(); else { renderBulkEdit(); bulk.setAttribute('aria-expanded', 'true'); } }
        return;
      }
    });
    page.addEventListener('change', event => {
      const target = event.target;
      if (target.dataset.select) { toggleSelection([Number(target.dataset.select)], target.checked); return; }
      if (target.dataset.selectGroup !== undefined) {
        const group = buildGroups().find(item => item.key === target.dataset.selectGroup);
        toggleSelection((group?.tasks || []).map(task => task.id), target.checked);
        return;
      }
      if (target.id === 'kb-bulk-status') bulkStatus(target.value);
    });
    el('kb-f-search').addEventListener('input', event => {
      clearTimeout(state.searchTimer);
      state.searchTimer = setTimeout(() => { state.config.search = event.target.value; scheduleLoad(0); }, 300);
    });
    el('kb-f-archived').addEventListener('change', event => { state.config.archived = archivedMode(event.target.value); scheduleLoad(0); });
    el('kb-clear').addEventListener('click', () => {
      Object.assign(state.config, {filter:{conjunction:'and', rules:[]}, people:[], search:'', archived:'active'});
      el('kb-f-search').value = '';
      el('kb-f-archived').value = 'active';
      if (state.pop) renderPop();
      scheduleLoad(0);
    });
    el('kb-view-save').addEventListener('click', saveToView);
    el('kb-view-restore')?.addEventListener('click', restoreView);
    el('kb-automations').addEventListener('click', () => {
      window.BoardAutomations?.open?.();
    });
    el('kb-complete-form').addEventListener('submit', confirmCompleteSprint);
    el('kb-complete-cancel').addEventListener('click', () => { el('kb-complete-dialog').close(); state.completing = null; });

    const body = el('kb-body');
    bindColumnDrag(body);
    bindColumnResize(body);
    body.addEventListener('dragstart', event => {
      const cardEl = event.target.closest?.('.tv-card[draggable="true"]');
      if (!cardEl) return;
      state.dragging = Number(cardEl.dataset.task);
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', cardEl.dataset.task);
      cardEl.classList.add('dragging');
    });
    body.addEventListener('dragend', event => {
      event.target.closest?.('.tv-card')?.classList.remove('dragging');
      clearMarkers();
      state.dragging = null;
    });
    body.addEventListener('dragover', event => {
      if (state.dragging === null) return;
      const target = dropTarget(event);
      if (!target) { clearMarkers(); return; }
      event.preventDefault();
      event.dataTransfer.dropEffect = 'move';
      showMarker(target);
    });
    body.addEventListener('drop', event => {
      if (state.dragging === null) return;
      const target = dropTarget(event);
      if (!target) return;
      event.preventDefault();
      const id = state.dragging;
      clearMarkers();
      state.dragging = null;
      drop(id, target);
    });
  }

  document.addEventListener('DOMContentLoaded', bind);

  return {enter, leave, openTask};
})();
