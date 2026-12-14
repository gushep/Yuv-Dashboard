/* Colunas da tabela da tela Quadros, num único lugar para a tabela (public/kanban.js), os filtros avançados e as
 * células editáveis (public/board-cells.js). Este arquivo é o dono do formato; mantenha-o estável.
 *
 * Campos de cada coluna:
 *   key        chave da coluna = chave da task no JSON de /api/tasks e coluna do filtro no servidor
 *              (App\Support\TaskFilter). Na lista única, `custom:<quadro>:<key>` distingue colunas de quadros diferentes.
 *   label      título mostrado.
 *   type       text | status | option | people | person | sprint | epic | number | date | datetime | checkbox | board
 *              (personalizadas podem trazer outro tipo; o filtro trata como texto).
 *   options    opções da coluna (personalizadas de opção): lista de {label, color?} ou strings.
 *   option     campo de TaskFieldOption de onde vêm as opções (status, type, priority, planned).
 *   field      nome no PATCH /api/tasks/{id} (snake_case); personalizadas usam a própria key.
 *   width      largura em px na tabela.
 *   system     true nas colunas fixas da Task; false nas personalizadas.
 *   hidden     oculta por padrão no quadro (vem do servidor); cada visualização guarda as ocultas em config.hiddenColumns.
 *   editable   pode ser editada na célula (= !readonly); BoardCells ainda confere task.can.edit.
 *   readonly   calculada/automática (Código, Quadro, Criado por, Criado em, Atualizado em).
 *   fixed      sempre visível (Nome).
 *   position   ordem vinda do servidor.
 *   sortable / groupable / filterable  o que a tabela permite fazer com ela.
 *   unit       sufixo do número (ex.: "h").
 *
 * Quando /api/task-field-options devolve `columns` ({key, label, type, options, system, hidden, position}),
 * BoardColumns.useOptions(options) troca a lista local por ela, mantendo os detalhes das colunas conhecidas; sem
 * `columns`, vale a lista fixa abaixo. */
window.BoardColumns = (() => {
  /** Operadores de cada tipo, com o rótulo mostrado no filtro. "value: false" = o operador não pede valor. */
  const OPERATORS = {
    text: [['contains', 'contém'], ['not_contains', 'não contém'], ['is', 'é'], ['is_not', 'não é'], ['empty', 'está vazio', false], ['not_empty', 'não está vazio', false]],
    option: [['is', 'é'], ['is_not', 'não é'], ['empty', 'está vazio', false], ['not_empty', 'não está vazio', false]],
    people: [['is', 'é'], ['is_not', 'não é'], ['empty', 'está vazio', false], ['not_empty', 'não está vazio', false]],
    number: [['eq', '='], ['neq', '≠'], ['gt', 'maior que'], ['gte', 'maior ou igual a'], ['lt', 'menor que'], ['lte', 'menor ou igual a'], ['empty', 'está vazio', false], ['not_empty', 'não está vazio', false]],
    date: [['is', 'é'], ['before', 'antes de'], ['after', 'depois de'], ['empty', 'está vazio', false], ['not_empty', 'não está vazio', false]],
    checkbox: [['checked', 'está verificado', false], ['unchecked', 'não está verificado', false]],
  };
  /** Família de operadores de cada tipo de coluna. */
  const FAMILY = {text:'text', status:'option', option:'option', board:'option', people:'people', person:'people', sprint:'people', epic:'people', number:'number', date:'date', datetime:'date', checkbox:'checkbox'};

  /** Horas na tabela: pt-BR com até 2 casas e " hora" / " horas". */
  function formatHours(value) {
    if (value === null || value === undefined || value === '') return '';
    const amount = Number(value);
    if (!Number.isFinite(amount)) return '';
    const formatted = amount.toLocaleString('pt-BR', {maximumFractionDigits:2});
    return `${formatted}${amount < 2 ? ' hora' : ' horas'}`;
  }

  const FIXED = [
    {key:'id', label:'Código', type:'number', width:80, readonly:true},
    {key:'name', label:'Nome', type:'text', width:320, field:'name', fixed:true},
    {key:'assignees', label:'Responsáveis', type:'people', width:140, field:'assignees', groupable:true},
    {key:'status', label:'Status', type:'status', width:150, field:'status', option:'status', groupable:true},
    {key:'type', label:'Tipo', type:'option', width:130, field:'type', option:'type', groupable:true},
    {key:'priority', label:'Prioridade', type:'option', width:120, field:'priority', option:'priority', groupable:true},
    {key:'planned', label:'Planejada', type:'option', width:120, field:'planned', option:'planned', groupable:true},
    {key:'estimateHours', label:'Tempo estimado', type:'number', width:110, field:'estimate_hours', unit:'h'},
    {key:'realHours', label:'Tempo real', type:'number', width:100, field:'real_hours', unit:'h'},
    {key:'rework', label:'Retrabalho', type:'checkbox', width:100, field:'rework'},
    {key:'productionBug', label:'Bug produção', type:'checkbox', width:100, field:'production_bug'},
    {key:'client', label:'Cliente', type:'text', width:150, field:'client', groupable:true},
    {key:'sprints', label:'Sprint', type:'sprint', width:130, field:'sprints', groupable:true},
    {key:'epic', label:'Épico', type:'epic', width:170, field:'epic_id', groupable:true},
    {key:'remainingHours', label:'Tempo restante', type:'number', width:110, field:'remaining_hours', unit:'h'},
    {key:'module', label:'Módulo', type:'text', width:140, field:'module', groupable:true},
    {key:'impediment', label:'Impedimento', type:'text', width:180, field:'impediment'},
    {key:'startsOn', label:'Data início', type:'date', width:110, field:'starts_on'},
    {key:'completedOn', label:'Data de conclusão', type:'date', width:120, field:'completed_on'},
    {key:'newFeature', label:'Nova funcionalidade', type:'checkbox', width:120, field:'new_feature'},
    {key:'board', label:'Quadro', type:'board', width:110, groupable:true, readonly:true},
    {key:'createdBy', label:'Criado por', type:'person', width:140, groupable:true, readonly:true},
    {key:'createdAt', label:'Criado em', type:'datetime', width:120, readonly:true},
    {key:'updatedAt', label:'Atualizado em', type:'datetime', width:120, readonly:true},
  ].map(column => ({sortable:true, filterable:true, groupable:false, readonly:false, system:true, hidden:false, ...column}))
    .map(column => ({...column, editable:!column.readonly}));

  let list = FIXED;

  const family = column => FAMILY[column?.type] || 'text';
  const get = key => list.find(column => column.key === key) || FIXED.find(column => column.key === key) || null;
  const isCustom = key => String(key).startsWith('custom:');

  /** Valor cru da coluna na task (como veio de /api/tasks). */
  function value(task, key) {
    if (isCustom(key)) {
      const column = get(key);
      if (column?.sourceBoard && column.sourceBoard !== task.board) return null;
      return task.custom?.[column?.customKey ?? key.slice(7)] ?? null;
    }
    if (key === 'demand') return task.demandId ? `#${task.demandId}` : null;
    return task[key] ?? null;
  }

  const brDate = text => text ? String(text).slice(0, 10).split('-').reverse().join('/') : '';

  /** Valor em texto, para quando a célula editável (BoardCells) não existe e para buscas/ordenação no navegador. */
  function text(task, key) {
    const column = get(key);
    const raw = value(task, key);
    if (key === 'assignees') {
      const names = (raw || []).map(person => person.name);
      return (names.length ? names : task.historicalAssignees || []).join(', ');
    }
    if (key === 'sprints') return (raw || []).map(sprint => sprint.name || `Sprint ${sprint.number}`).join(', ');
    if (key === 'epic' || key === 'createdBy') return raw?.name || '';
    if (key === 'board') return task.boardLabel || raw || '';
    if (raw === null || raw === undefined || raw === '') return '';
    switch (column?.type) {
      case 'number': return column.unit === 'h' ? formatHours(raw) : `${Number(raw).toLocaleString('pt-BR', {maximumFractionDigits:2})}${column.unit || ''}`;
      case 'date': case 'datetime': return brDate(raw);
      case 'checkbox': return raw ? '✓' : '';
      default: return Array.isArray(raw) ? raw.join(', ') : String(raw);
    }
  }

  /** Lista vinda do servidor (`columns` de /api/task-field-options), mesclada com os detalhes das colunas fixas. */
  function unifiedColumns(options) {
    const system = new Map((options.columns || []).filter(column => column.system).map(column => [column.key, column]));
    const custom = [];
    for (const board of options.boards || []) {
      for (const column of options.boardOptions?.[board.value]?.columns || []) {
        if (column.system) {
          if (!system.has(column.key)) system.set(column.key, column);
        } else {
          custom.push({
            ...column, sourceBoard:board.value, key:`custom:${board.value}:${column.customKey}`,
            label:`${column.label} · ${board.label}`,
          });
        }
      }
    }
    return [...[...system.values()].map(column => ({...column, unified:true})), ...custom];
  }

  function useOptions(options, unified = false) {
    const remote = unified && options?.boardOptions ? unifiedColumns(options) : options?.columns;
    if (!remote || !remote.length) { list = FIXED; return list; }
    const known = remote.map(column => {
      const base = FIXED.find(item => item.key === column.key);
      const type = column.type || base?.type || 'text';
      const merged = {
        sortable:true, filterable:true, groupable:['status', 'option', 'people', 'person', 'board', 'sprint', 'epic'].includes(type), readonly:false, width:140,
        ...base, ...column, type, label:column.label || base?.label || column.key,
        system:column.system ?? !isCustom(column.key), hidden:Boolean(column.hidden),
        field:base?.field || (isCustom(column.key) ? column.key : column.field),
      };
      const detailsOnly = ['description', 'requirements', 'demand'].includes(column.key);
      return {...merged, ...(detailsOnly ? {filterable:false, sortable:false, groupable:false, readonly:true} : {}),
        editable:!detailsOnly && (column.editable ?? !merged.readonly)};
    }).sort((a, b) => Number(Boolean(a.sourceBoard)) - Number(Boolean(b.sourceBoard)) || (a.position ?? 0) - (b.position ?? 0));
    // Coluna fixa que o servidor não mandou continua disponível (ex.: Código, Criado em).
    list = [...known, ...FIXED.filter(base => !known.some(column => column.key === base.key))];
    return list;
  }

  /** Acrescenta a coluna de rastreamento de tempo das células editáveis (public/board-cells.js), quando ela existir. */
  function withTimeTracking(columns) {
    const time = window.BoardCells?.TIME_TRACKING_COLUMN;
    if (!time || columns.some(column => column.key === time.key)) return columns;
    return [...columns, {sortable:false, filterable:false, groupable:false, readonly:false, width:170, ...time}];
  }

  return {
    OPERATORS, FIXED,
    all: () => withTimeTracking(list.filter(column => column.key !== 'board')),
    get, family, value, text, formatHours, isCustom, useOptions,
    operators: column => OPERATORS[family(typeof column === 'string' ? get(column) : column)],
    needsValue: (column, operator) => (OPERATORS[family(typeof column === 'string' ? get(column) : column)] || []).find(item => item[0] === operator)?.[2] !== false,
  };
})();
