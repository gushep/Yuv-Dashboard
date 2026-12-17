/*
 * Daily Scrum (Daily Hub), pessoa por pessoa. Cards, status e horas vêm do Monday pela base sincronizada (DATA), com
 * as mesmas contas do Capacity; as responsabilidades que saem da Daily vêm da API /api/daily. O Kanban é só leitura:
 * concluir uma responsabilidade nunca muda o status do card.
 *
 * Regras de tendência e gamificação (também explicadas no tour e nas dicas da tela):
 * - Card aberto: real ÷ estimado; a partir de 80% "perto do limite", acima de 100% "estourou".
 * - Card finalizado: até 80% do estimado "adiantado", até 100% "no alvo", acima "acima do estimado".
 * - Tendência: horas que faltam nos cards abertos (o Restante do Monday, se preenchido; senão, não iniciado =
 *   estimado e os demais = estimado − real) contra a capacidade que resta (capacidade × dias úteis restantes,
 *   contando hoje, ÷ dias úteis da sprint): abaixo de 90% no prazo, até 100% apertado, acima risco de atraso.
 *   Na sprint, a mesma regra do sinal "Capacidade restante" da Torre de controle: Full stack (cards que não são só de
 *   Projetos) contra a capacidade Full stack descontada a reserva do Bombeiro; Projetos à parte. Na pessoa, a
 *   capacidade dela.
 * - XP: cada entrega vale 10; +5 no alvo; +8 adiantada.
 */
window.Daily = (() => {
  const el = id => document.getElementById(id);
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const normalize = value => window.SprintRules.normalize(value);
  const hours = minutes => window.Capacity.formatMinutes(Math.max(0, Math.round(minutes)));
  const minutesOf = value => window.Capacity.minutes(value);
  const day = value => value ? value.slice(0, 10).split('-').reverse().slice(0, 2).join('/') : '—';
  const dateTime = value => value ? new Date(value).toLocaleString('pt-BR', {day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo'}) : '—';
  const state = {active: false, data: null, sprint: null, date: null, dev: null, filter: 'pending', busy: false, error: '', request: 0, doneAction: null, previewTimer: null, people: [], retroDone: null, editingActionId: null, editDraft: '', editError: '', cardCombo: {open: false, highlight: -1, options: []}};

  /** Colunas do Kanban: o backlog (Próximos) primeiro, depois o que trava, o que anda, o que está em QA e o que terminou. */
  const COLUMNS = [['pending', '⏭️ Próximos'], ['blocked', '🔴 Impedidos'], ['progress', '🔵 Em andamento'], ['qa', '🧪 Em QA'], ['done', '✅ Finalizados']];
  /**
   * Além dos não iniciados (A fazer, Backlog), vão para Próximos os status de antes da sprint (Novo, Em análise,
   * Aguardando informações, Roadmap, Priorizado) e, no histórico, Pendente, Refinar, Falta Escopo, Escopo Tecnico e
   * Próx. Sprint.
   */
  const PENDING_EXTRA = ['novo', 'em analise', 'aguardando informacoes', 'roadmap', 'priorizado', 'pendente', 'refinar', 'falta escopo', 'escopo tecnico', 'prox. sprint'];
  /**
   * Status → coluna (nomes novos e antigos). Em QA são os status de QA (Em QA; no histórico, Testes, Reprovado e
   * Aprovado — a mesma regra dos painéis do Bombeiro e da Sprint); Finalizado é só Concluído/Implementado (Aguardando
   * Deploy segue em andamento); Bloqueado (e, no histórico, Pendente Samax) conta como impedido; cancelado,
   * descontinuado e despriorizado ficam fora.
   */
  function column(status) {
    const value = normalize(status);
    if (window.SprintRules.isRemoved(status)) return null;
    if (window.SprintRules.isBlocked(status)) return 'blocked';
    if (window.SprintRules.isDone(status)) return 'done';
    if (window.SprintRules.isInTest(status)) return 'qa';
    if (window.SprintRules.isNotStarted(status) || PENDING_EXTRA.includes(value)) return 'pending';
    return 'progress';
  }

  // ── Regras de horas, tendência e gamificação ─────────────────────────────────
  /** Indicador de horas de um card: real × estimado e o selo da entrega ou do risco. */
  function cardHours(row) {
    const estimate = minutesOf(row.EstH), real = minutesOf(row.RealH) ?? 0, done = column(row.Status) === 'done';
    if (estimate === null || estimate <= 0) return {estimate, real, ratio: null, level: 'none', badge: 'sem estimativa', points: done ? 10 : 0};
    const ratio = real / estimate;
    if (done) {
      if (ratio <= .8) return {estimate, real, ratio, level: 'great', badge: '⚡ adiantado', points: 18};
      if (ratio <= 1) return {estimate, real, ratio, level: 'good', badge: '🎯 no alvo', points: 15};
      return {estimate, real, ratio, level: 'over', badge: `🐢 +${Math.round((ratio - 1) * 100)}% do estimado`, points: 10};
    }
    if (ratio > 1) return {estimate, real, ratio, level: 'over', badge: `🔥 estourou +${hours(real - estimate)}`, points: 0};
    if (ratio >= .8) return {estimate, real, ratio, level: 'warn', badge: '⚠️ perto do limite', points: 0};
    return {estimate, real, ratio, level: 'ok', badge: '', points: 0};
  }
  /**
   * Horas que ainda faltam num card aberto, como na Torre de controle: o Restante do Monday, se preenchido; senão, não
   * iniciado = estimado inteiro e os demais = estimado − real. Entregue, Aguardando Deploy, QA - Aprovado e retirados = 0.
   */
  function remainingOf(row) {
    if (!window.SprintRules.isOpen(row.Status)) return 0;
    const revised = minutesOf(row.RemainingH);
    if (revised !== null) return Math.max(0, revised);
    const estimate = minutesOf(row.EstH);
    if (estimate === null || estimate <= 0) return 0;
    return window.SprintRules.isNotStarted(row.Status) ? estimate : Math.max(0, estimate - (minutesOf(row.RealH) ?? 0));
  }
  /** Tendência: o que falta contra a capacidade que resta na sprint (contando hoje). Mesmas faixas da Torre de controle. */
  function trend(remaining, capacity, dates, today) {
    const days = dates ? window.SprintRules.workingDays(dates.start, dates.end) : [];
    const left = days.filter(date => date >= today).length;
    const available = days.length ? capacity * left / days.length : 0;
    const ratio = available > 0 ? remaining / available : (remaining > 0 ? Infinity : 0);
    const level = ratio < .9 ? 'green' : ratio <= 1 ? 'yellow' : 'red';
    const label = {green: '🟢 No prazo', yellow: '🟡 Apertado', red: '🔴 Risco de atraso'}[level];
    return {level, label, remaining, available, left, total: days.length,
      detail: `faltam ${hours(remaining)} nos cards abertos para ${hours(available)} de capacidade nos ${left} dia(s) útil(eis) restantes`};
  }
  /**
   * Tendência da sprint com a regra do sinal "Capacidade restante" da Torre de controle: o Full stack (cards que não são
   * só de Projetos, inclusive sem responsável) contra a capacidade Full stack descontada a reserva do Bombeiro, que não
   * atende a sprint; Projetos aparece à parte. Antes de classificar os times, todos contam como Full stack, sem desconto.
   */
  function sprintTrend(cards, developers, sprint, dates, today) {
    const configured = window.SprintRules.teamsConfigured();
    const reserve = configured ? (window.HoursStrip?.reserveFor?.(sprint) ?? 0) : 0;
    const totals = window.Capacity.teamTotals(developers, reserve);
    const projectsOnly = row => { const teams = people(row.Responsavel).map(name => window.SprintRules.teamOf(name)); return teams.includes('projects') && !teams.includes('fullstack'); };
    const remaining = list => list.reduce((sum, row) => sum + remainingOf(row), 0);
    const fullstack = trend(remaining(cards.filter(row => !projectsOnly(row))), totals.fullstack.net, dates, today);
    if (!configured) return {...fullstack, detail: `${fullstack.detail} (times ainda não classificados: todos contam como Full stack, sem desconto do Bombeiro)`};
    const projects = trend(remaining(cards.filter(projectsOnly)), totals.projects.capacity, dates, today);
    const percent = Number.isFinite(fullstack.remaining / fullstack.available) ? ` · ${Math.round(fullstack.remaining / fullstack.available * 100)}%` : '';
    return {...fullstack, projects,
      detail: `Full stack: faltam ${hours(fullstack.remaining)} para ${hours(fullstack.available)} de capacidade (${hours(totals.fullstack.capacity)} − Bombeiro ${hours(reserve)}) nos ${fullstack.left} dia(s) útil(eis) restantes${percent}. Projetos: faltam ${hours(projects.remaining)} para ${hours(projects.available)}.`};
  }
  /** Placar de entregas de um conjunto de cards: entregues, no alvo, adiantadas e XP. */
  function score(rows) {
    const delivered = rows.filter(row => column(row.Status) === 'done').map(cardHours);
    const onTarget = delivered.filter(item => item.level === 'good' || item.level === 'great').length;
    return {delivered: delivered.length, onTarget, early: delivered.filter(item => item.level === 'great').length,
      xp: delivered.reduce((sum, item) => sum + item.points, 0), precision: delivered.length ? Math.round(onTarget / delivered.length * 100) : null};
  }

  const people = value => String(value ?? '').split(',').map(name => name.trim()).filter(Boolean);
  /** Cards da sprint (um por Id), sem os retirados do escopo. */
  function sprintCards(sprint) {
    const unique = new Map();
    for (const row of (typeof DATA === 'undefined' ? [] : DATA)) {
      if (Number(row.Sprint) !== Number(sprint) || row.AsOf) continue;
      const key = row.Id ? String(row.Id) : `${row.Nome}|${unique.size}`;
      if (!unique.has(key)) unique.set(key, row);
    }
    return [...unique.values()].filter(row => column(row.Status) !== null);
  }
  const cardLabel = row => `#${row.Id} · ${row.Nome}`;
  function cardComboGroups(cards) {
    if (!state.dev) return [{label: 'Outros cards da sprint', rows: cards}];
    const mine = cards.filter(row => ownedBy(row, state.dev));
    const others = cards.filter(row => !mine.includes(row));
    return [{label: `Cards de ${state.dev}`, rows: mine}, {label: 'Outros cards da sprint', rows: others}];
  }
  function cardMatchesQuery(row, query) {
    const trimmed = query.trim();
    if (!trimmed) return true;
    const lower = trimmed.toLowerCase();
    const id = String(row.Id ?? '');
    const idQuery = lower.startsWith('#') ? lower.slice(1) : lower;
    if (id && (id.includes(idQuery) || (`#${id}`).includes(lower))) return true;
    return String(row.Nome ?? '').toLowerCase().includes(lower);
  }
  function buildCardComboOptions(cards, query) {
    const options = [{value: '', label: 'Sem card', group: '', row: null}];
    for (const group of cardComboGroups(cards)) {
      const rows = group.rows.filter(row => cardMatchesQuery(row, query));
      if (!rows.length) continue;
      for (const row of rows) options.push({value: String(row.Id), label: cardLabel(row), group: group.label, row});
    }
    return options;
  }
  function setCardComboSelection(value, label) {
    const hidden = el('daily-new-item'), input = el('daily-new-item-input');
    if (!hidden || !input) return;
    hidden.value = value || '';
    input.value = label || (value ? `#${value}` : '');
    closeCardCombo();
    renderNewHint();
  }
  function clearCardCombo() {
    setCardComboSelection('', '');
    const input = el('daily-new-item-input');
    if (input) input.value = '';
  }
  function closeCardCombo() {
    state.cardCombo.open = false;
    state.cardCombo.highlight = -1;
    const list = el('daily-new-item-list'), input = el('daily-new-item-input');
    if (list) list.hidden = true;
    if (input) input.setAttribute('aria-expanded', 'false');
  }
  function renderCardComboList(cards) {
    const list = el('daily-new-item-list'), input = el('daily-new-item-input');
    if (!list || !input) return;
    const query = state.cardCombo.open ? input.value.trim() : '';
    state.cardCombo.options = buildCardComboOptions(cards, query);
    if (state.cardCombo.highlight >= state.cardCombo.options.length) state.cardCombo.highlight = Math.max(0, state.cardCombo.options.length - 1);
    const parts = [];
    let lastGroup = null;
    for (const [index, option] of state.cardCombo.options.entries()) {
      if (option.group && option.group !== lastGroup) {
        parts.push(`<div class="daily-card-combo-group-label" role="presentation">${escape(option.group)}</div>`);
        lastGroup = option.group;
      }
      parts.push(`<button type="button" class="daily-card-combo-option${index === state.cardCombo.highlight ? ' active' : ''}" role="option" data-card-index="${index}">${escape(option.label)}</button>`);
    }
    list.innerHTML = parts.join('') || '<div class="daily-card-combo-group-label">Nenhum card encontrado</div>';
    list.hidden = !state.cardCombo.open;
    input.setAttribute('aria-expanded', String(state.cardCombo.open));
  }
  function syncCardCombo(cards) {
    const hidden = el('daily-new-item'), input = el('daily-new-item-input');
    if (!hidden || !input) return;
    const current = hidden.value;
    if (current) {
      const row = cards.find(item => String(item.Id) === String(current));
      if (row && document.activeElement !== input) input.value = cardLabel(row);
    }
    renderCardComboList(cards);
  }
  function pickCardComboHighlight(delta) {
    if (!state.cardCombo.options.length) return;
    const max = state.cardCombo.options.length - 1;
    let next = state.cardCombo.highlight < 0 ? 0 : state.cardCombo.highlight + delta;
    if (next < 0) next = max;
    if (next > max) next = 0;
    state.cardCombo.highlight = next;
    const list = el('daily-new-item-list');
    list?.querySelector(`[data-card-index="${next}"]`)?.scrollIntoView({block: 'nearest'});
    renderCardComboList(sprintCards(state.sprint));
  }
  function chooseCardComboOption(index = state.cardCombo.highlight) {
    const option = state.cardCombo.options[index];
    if (!option) return;
    setCardComboSelection(option.value, option.value ? option.label : '');
  }
  const ownedBy = (row, name) => people(row.Responsavel).some(person => normalize(person) === normalize(name));
  const initials = name => name.split(/\s+/).filter(Boolean).map(part => part[0]).slice(0, 2).join('').toUpperCase();

  // ── API ──────────────────────────────────────────────────────────────────────
  async function load() {
    const request = ++state.request;
    try {
      const url = new URL(el('page-daily-scrum').dataset.url, location.href);
      if (state.sprint) url.searchParams.set('sprint', state.sprint);
      if (state.date) url.searchParams.set('date', state.date);
      const data = await mondayRequest(url.pathname + url.search);
      if (request !== state.request) return;
      state.data = data; state.sprint = data.sprint; state.date = data.date; state.error = ''; state.presenceAt = Date.now();
      window.rememberScreenSprint?.('daily-scrum', data.sprint);
    } catch (error) {
      if (request === state.request) state.error = error.message;
    }
    render();
  }

  async function dailyJson(path, body, method = 'POST') {
    const response = await fetch(path, {
      method,
      headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || ''},
      body: JSON.stringify(body),
    });
    if (response.redirected && new URL(response.url).pathname === '/login') { location.assign('/login'); throw new Error('Sessão encerrada. Faça login novamente.'); }
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || result.message || (result.errors?.description?.[0]) || 'Falha na comunicação com o servidor.');
    return result;
  }

  async function act(path, body) {
    if (state.busy) return false;
    state.busy = true; render();
    let ok = true;
    try {
      const base = el('page-daily-scrum').dataset.url.replace(/\/$/, '');
      state.data = await dailyJson(`${base}${path}`, {...body, date: state.date});
      state.error = ''; state.presenceAt = Date.now();
    } catch (error) {
      state.error = error.message; ok = false;
    } finally {
      state.busy = false; state.request++;
      render();
    }
    return ok;
  }

  async function patchAct(path, body) {
    if (state.busy) return false;
    state.busy = true; state.editError = ''; render();
    let ok = true;
    try {
      const base = el('page-daily-scrum').dataset.url.replace(/\/$/, '');
      state.data = await dailyJson(`${base}${path}`, {...body, date: state.date}, 'PATCH');
      state.error = ''; state.editingActionId = null; state.editDraft = ''; state.presenceAt = Date.now();
    } catch (error) {
      state.editError = error.message; ok = false;
    } finally {
      state.busy = false; state.request++;
      render();
    }
    return ok;
  }

  // ── Tela ─────────────────────────────────────────────────────────────────────
  function render() {
    if (!state.active) return;
    el('daily-error').textContent = state.error;
    el('daily-error').hidden = !state.error;
    const data = state.data;
    if (!data) { el('daily-macro').innerHTML = '<p class="pp-muted">Carregando a Daily...</p>'; return; }
    renderFilters(data);
    const dates = window.MONDAY_SPRINT_DATES?.[data.sprint] || null;
    const model = window.Capacity.model(typeof DATA === 'undefined' ? [] : DATA, data.sprint, dates, window.SprintRules.settings.capacityOverrides || {});
    const cards = sprintCards(data.sprint);
    const developers = model.developers.filter(dev => dev.capacity > 0 || cards.some(row => ownedBy(row, dev.name)));
    state.people = developers.map(dev => dev.name);
    if (!state.people.includes(state.dev)) state.dev = state.people[0] ?? null;
    renderMacro(data, dates, cards, developers);
    renderFaces(developers, cards);
    const dev = developers.find(item => item.name === state.dev);
    const mine = dev ? cards.filter(row => ownedBy(row, dev.name)) : [];
    renderPerson(dev, mine, dates, data);
    renderBoard(mine, data);
    renderTodo(data, cards);
    renderRetroActions(data);
    renderPresence(data);
    renderHistory(data);
  }

  // ── Presentes e tempo ────────────────────────────────────────────────────────
  const DAILY_MINUTES = 15;
  const PRESENCE_MS = 10000;
  const isToday = data => data.date === data.today;
  const liveSeconds = presence => (presence?.seconds || 0) + (presence?.live ? (Date.now() - state.presenceAt) / 1000 : 0);

  /**
   * Botões do tempo da Daily de hoje: Iniciar Daily começa a contar, Encerrar Daily para; depois de encerrada,
   * Retomar Daily volta a contar somando ao tempo já registrado.
   */
  function timerActions(presence) {
    const disabled = state.busy ? 'disabled' : '';
    if (presence?.status === 'running') return `<button type="button" class="pp-danger" data-daily-timer="close" ${disabled}>⏹ Encerrar Daily</button>`;
    if (presence?.status === 'ended') return `<span class="cer-state">✓ Daily encerrada</span><button type="button" class="pp-ghost" data-daily-timer="start" ${disabled}>▶ Retomar Daily</button>`;
    return `<span class="cer-state">Daily não iniciada</span><button type="button" class="pp-primary" data-daily-timer="start" ${disabled}>▶ Iniciar Daily</button>`;
  }

  /**
   * Hoje: quem está na tela, o tempo da Daily contra 15 min e os botões Iniciar e Encerrar. Dias anteriores: quem
   * esteve e quanto durou.
   */
  function renderPresence(data) {
    const box = el('daily-presence');
    if (!box || !window.Ceremony) return;
    const presence = data.presence;
    if (isToday(data) && presence) {
      box.innerHTML = Ceremony.barHtml({present: presence.present, seconds: liveSeconds(presence), label: 'Daily', targetMinutes: DAILY_MINUTES, live: true, actions: timerActions(presence)});
    } else if (presence) {
      box.innerHTML = `<div class="cer-bar">${Ceremony.attendanceHtml(presence.attendees, presence.seconds)}</div>`;
    } else {
      box.innerHTML = isToday(data) ? '' : '<div class="cer-bar"><span class="cer-attendance empty">Sem registro de presença nesta Daily</span></div>';
    }
  }

  /** Lista das Dailies da sprint, da mais recente para a mais antiga; clicar abre a Daily daquele dia. */
  function renderHistory(data) {
    const list = el('daily-history-list');
    if (!list || !window.Ceremony) return;
    const dailies = [...data.dailies].reverse();
    el('daily-history-count').textContent = dailies.length ? `${dailies.length} Daily(s)` : '';
    list.innerHTML = dailies.length ? `<ul class="daily-history-rows">${dailies.map(daily => `<li>
        <button type="button" class="daily-history-row ${daily.date === data.date ? 'selected' : ''}" data-daily-date="${daily.date}">
          <strong>${daily.date === data.today ? `Hoje (${day(daily.date)})` : day(daily.date)}</strong>
          ${Ceremony.attendanceHtml(daily.attendees || [], daily.seconds, {live: daily.live})}
          <span class="daily-history-actions">${daily.actions ? `${daily.actions} responsabilidade(s) · ${daily.done} resolvida(s)` : 'nenhuma responsabilidade aberta'}</span>
        </button>
        <button type="button" class="pp-ghost daily-minutes" data-daily-minutes="${daily.date}" title="Ata da Daily de ${day(daily.date)} em PDF">📄 Resumo</button></li>`).join('')}</ul>` : '<p class="daily-empty">Nenhuma Daily registrada nesta sprint.</p>';
  }

  /**
   * Resumo (ata em PDF) da Daily de um dia: por pessoa, os cards por situação e o que mudou desde a Daily anterior
   * (status, horas apontadas, estimativa e comentários), mais as responsabilidades. Na Daily de hoje, entram também os
   * cards impedidos agora no Monday e as ações das retros em aberto.
   */
  async function printMinutes(date, button) {
    button.disabled = true;
    try {
      const base = el('page-daily-scrum').dataset.url.replace(/\/$/, '');
      const query = `?sprint=${encodeURIComponent(state.sprint)}&date=${encodeURIComponent(date)}`;
      // A Daily do dia (responsabilidades e presença) e o que mudou nos cards desde a Daily anterior.
      const [data, changes] = await Promise.all([mondayRequest(`${base}${query}`), mondayRequest(`${base}/minutes${query}`)]);
      const impediments = data.date === data.today ? sprintCards(data.sprint).filter(row => column(row.Status) === 'blocked').map(row => {
        const age = data.statusAges?.[String(row.Id)];
        return {name: row.Nome, owner: row.Responsavel, status: row.Status, age: age?.since ? `${age.workingDays} dia(s) útil(eis), desde ${day(age.since)}` : 'sem histórico confiável'};
      }) : null;
      CeremonyMinutes.print(CeremonyMinutes.daily(data, {impediments, changes, columnOf: column, people: state.people}));
    } catch (error) {
      state.error = `Não foi possível gerar o resumo: ${error.message}`; render();
    } finally {
      button.disabled = false;
    }
  }

  /** Enquanto a Daily de hoje está aberta, avisa a presença e atualiza quem está na tela a cada 10 segundos. */
  async function pingPresence() {
    if (!state.active || !state.data || !isToday(state.data) || document.hidden) return;
    try {
      const base = el('page-daily-scrum').dataset.url.replace(/\/$/, '');
      const result = await mondayRequest(`${base}/presence`, {sprint: state.sprint});
      if (!state.data || !result.presence) return;
      state.data.presence = result.presence;
      state.presenceAt = Date.now();
      const today = state.data.dailies.find(daily => daily.date === state.data.today);
      if (today) Object.assign(today, result.presence); else state.data.dailies.push({date: state.data.today, actions: 0, done: 0, ...result.presence});
      renderPresence(state.data);
      renderHistory(state.data);
    } catch { /* a presença é só apoio; a Daily segue funcionando */ }
  }

  function tickPresence() {
    const clock = el('daily-presence')?.querySelector('[data-cer-clock]');
    if (clock && state.data?.presence?.live && isToday(state.data)) clock.textContent = Ceremony.clock(liveSeconds(state.data.presence));
  }

  /** Ações abertas das retrospectivas (de qualquer sprint), abaixo das responsabilidades; concluir pede o resultado. */
  function renderRetroActions(data) {
    const actions = data.retroActions || [];
    const late = actions.filter(action => action.late).length;
    el('daily-retro-count').textContent = actions.length ? `${actions.length} aberta(s)${late ? ` · ${late} atrasada(s)` : ''}` : '';
    el('daily-retro-actions').innerHTML = actions.length ? `<ul>${actions.map(action => {
      const finishing = state.retroDone === action.id;
      const blocked = `Só ${action.responsible ? `o responsável (${action.responsible.name})` : 'o responsável'} e o facilitador da retro${action.retro.facilitator ? ` (${action.retro.facilitator})` : ''} podem concluir`;
      return `<li class="daily-action daily-retro-action ${action.late ? 'late' : ''}">
        <div class="daily-action-main">
          <strong>${escape(action.description)}</strong>
          <span class="daily-action-meta">
            <span class="daily-tag">Retro da ${escape(action.retro.sprintName || `Sprint ${action.retro.sprint}`)}</span>
            <span>👤 ${escape(action.responsible?.name || 'Sem responsável')}</span>
            <span class="${action.late ? 'daily-late' : ''}">📅 ${action.dueDate ? day(action.dueDate) : 'sem prazo'}${action.late ? ` · ${action.lateDays} dia(s) atrasada` : ''}</span>
            ${action.signal ? `<span>🎯 ${escape(action.signal)}</span>` : ''}
          </span>
          ${finishing ? `<div class="daily-retro-form">
            <label>Resultado <textarea id="daily-retro-result" rows="2" maxlength="4000" placeholder="O que foi feito"></textarea></label>
            <label class="daily-publish-check"><input type="checkbox" id="daily-retro-signal"> O sinal de resultado foi atingido</label>
            <div class="daily-action-buttons row"><button type="button" class="pp-primary" data-retro-confirm="${action.id}" ${state.busy ? 'disabled' : ''}>Concluir</button><button type="button" class="pp-ghost" data-retro-cancel>Cancelar</button></div>
          </div>` : ''}
        </div>
        <div class="daily-action-buttons">${finishing ? '' : `<button type="button" class="pp-primary" data-retro-done="${action.id}" ${action.canManage && !state.busy ? '' : `disabled title="${escape(blocked)}"`}>Concluir</button>`}</div>
      </li>`;
    }).join('')}</ul>` : '<p class="daily-empty">Nenhuma ação de retrospectiva aberta.</p>';
  }

  async function completeRetroAction(id) {
    const result = (el('daily-retro-result')?.value || '').trim();
    if (!result) { state.error = 'Descreva o resultado para concluir a ação da retro.'; render(); el('daily-retro-result')?.focus(); return; }
    if (await act(`/retro-actions/${id}/complete`, {sprint: state.sprint, result, signal_reached: el('daily-retro-signal').checked})) state.retroDone = null;
    render();
  }

  function renderFilters(data) {
    el('daily-sprint').replaceChildren(...data.sprints.map(sprint => new Option(sprint.name, String(sprint.number))));
    el('daily-sprint').value = String(data.sprint);
    const dates = [...new Set([...data.dailies.map(daily => daily.date), data.today, data.date])].filter(Boolean).sort().reverse();
    el('daily-date').replaceChildren(...dates.map(date => new Option(date === data.today ? `Hoje (${day(date)})` : `${day(date)}${data.dailies.some(daily => daily.date === date) ? '' : ' (sem registro)'}`, date)));
    el('daily-date').value = data.date;
    el('daily-subtitle').textContent = `Daily de ${day(data.date)}${data.date === data.today ? ' · hoje' : ' · consulta'} · ${data.sprints.find(sprint => sprint.number === data.sprint)?.name || `Sprint ${data.sprint}`}`;
  }

  /** Indicador macro: objetivo, cards por situação, horas do time, tendência da sprint e XP das entregas. */
  function renderMacro(data, dates, cards, developers) {
    const count = key => cards.filter(row => column(row.Status) === key).length;
    const capacity = developers.reduce((sum, dev) => sum + dev.capacity, 0);
    const planned = developers.reduce((sum, dev) => sum + dev.totalEstimate, 0);
    const registered = developers.reduce((sum, dev) => sum + dev.registered, 0);
    const sprintTrendResult = sprintTrend(cards, developers, data.sprint, dates, data.today);
    const sprintScore = score(cards);
    const done = count('done');
    el('daily-macro').innerHTML = `
      <div class="daily-goal"><strong>🎯 Objetivo da Sprint</strong><p>${data.goal ? escape(data.goal) : '<em>Sem objetivo registrado. Ele é informado ao encerrar a Sprint Planning.</em>'}</p></div>
      <div class="daily-macro-grid">
        <div class="daily-stat"><span>⏭️ Próximos</span><strong>${count('pending')}</strong></div>
        <div class="daily-stat red"><span>🔴 Impedidos</span><strong>${count('blocked')}</strong></div>
        <div class="daily-stat blue"><span>🔵 Em andamento</span><strong>${count('progress')}</strong></div>
        <div class="daily-stat purple"><span>🧪 Em QA</span><strong>${count('qa')}</strong></div>
        <div class="daily-stat green"><span>✅ Finalizados</span><strong>${done} <small>de ${cards.length}</small></strong>
          <span class="daily-bar"><span style="width:${cards.length ? done / cards.length * 100 : 0}%"></span></span></div>
        <div class="daily-stat"><span>⏱️ Horas do time</span><strong>${hours(planned)} <small>planejadas de ${hours(capacity)}</small></strong><small>${hours(registered)} registradas</small></div>
        <div class="daily-stat trend-${sprintTrendResult.level}" title="${escape(`${sprintTrendResult.detail} Mesma regra do sinal Capacidade restante da Torre de controle.`)}"><span>📈 Tendência da sprint</span><strong>${sprintTrendResult.label}</strong><small>${escape(sprintTrendResult.detail)}</small></div>
        <div class="daily-stat xp" title="Cada entrega vale 10 XP; +5 no alvo do estimado; +8 adiantada (até 80% do estimado)"><span>⭐ XP da sprint</span><strong>${sprintScore.xp} XP</strong><small>${sprintScore.delivered ? `${sprintScore.onTarget} de ${sprintScore.delivered} entregas no alvo (${sprintScore.precision}%)` : 'nenhuma entrega ainda'}</small></div>
      </div>`;
  }

  /** Só os rostos e o time de cada pessoa; quem tem impedimento ganha a marcação vermelha. */
  function renderFaces(developers, cards) {
    el('daily-faces').innerHTML = developers.length ? `<button type="button" class="daily-face-nav" data-daily-step="-1" aria-label="Pessoa anterior">‹</button>
      ${developers.map((dev, index) => {
        const blocked = cards.filter(row => ownedBy(row, dev.name) && column(row.Status) === 'blocked').length;
        return `<button type="button" class="daily-face ${dev.name === state.dev ? 'selected' : ''}" data-daily-dev="${escape(dev.name)}" aria-pressed="${dev.name === state.dev}" title="${escape(dev.name)}${blocked ? ` · ${blocked} impedido(s)` : ''}">
          <span class="cap-avatar cap-avatar-${index % 4} daily-avatar">${Avatars.inner(dev.name, initials(dev.name))}${blocked ? `<i class="daily-face-alert">${blocked}</i>` : ''}</span>
          <span class="daily-face-name">${escape(dev.name.split(' ')[0])}</span>
          ${dev.team ? `<span class="team-badge ${escape(dev.team)}">${escape(window.SprintRules.teamLabel(dev.team))}</span>` : ''}
        </button>`;
      }).join('')}
      <button type="button" class="daily-face-nav" data-daily-step="1" aria-label="Próxima pessoa">›</button>` : '<p class="pp-muted">Nenhum desenvolvedor com capacidade ou cards nesta sprint.</p>';
  }

  /** Painel da pessoa na largura toda: horas na sprint, tendência e conquistas. */
  /**
   * Horas da pessoa na sprint, com os mesmos cards do Capacity (só os dela; cards compartilhados, em várias sprints ou
   * sem planejamento ficam de fora, como lá), numa conta que fecha a partir da capacidade:
   * - Capacidade: a da sprint (100%);
   * - Planejado: estimado dos cards (% da capacidade);
   * - Executado: tempo real apontado (% do planejado);
   * - Pendente: o que falta do planejado = planejado − executado (% do planejado; executado acima do planejado = 0);
   * - Saldo disponível: capacidade − planejado (% da capacidade): o espaço para encaixar mais algo na sprint;
   *   negativo = planejado acima da capacidade.
   * A tendência (ao lado) é outra leitura: o que falta nos cards abertos contra a capacidade dos dias que restam.
   */
  function personHours(dev, dates, today) {
    const personTrend = trend(dev.rows.reduce((sum, row) => sum + remainingOf(row), 0), dev.capacity, dates, today);
    const ofCapacity = value => dev.capacity > 0 ? Math.round(value / dev.capacity * 100) : null;
    const ofPlanned = value => dev.totalEstimate > 0 ? Math.round(value / dev.totalEstimate * 100) : null;
    const pending = Math.max(0, dev.totalEstimate - dev.registered);
    const overrun = Math.max(0, dev.registered - dev.totalEstimate);
    const balance = dev.capacity - dev.totalEstimate;
    return {pending, overrun, balance, trend: personTrend,
      percent: {planned: ofCapacity(dev.totalEstimate), executed: ofPlanned(dev.registered), pending: ofPlanned(pending), balance: ofCapacity(balance)}};
  }

  function renderPerson(dev, mine, dates, data) {
    const panel = el('daily-person');
    if (!dev) { panel.innerHTML = ''; return; }
    const numbers = personHours(dev, dates, data.today);
    const percent = numbers.percent.planned;
    const personTrend = numbers.trend;
    const signed = value => value < 0 ? `−${hours(-value)}` : hours(value);
    const pct = (value, of) => value === null ? '' : `${value}% ${of}`;
    const personScore = score(mine);
    const level = window.SprintRules.capacityLevel(dev.totalEstimate, dev.capacity);
    const burning = mine.filter(row => cardHours(row).level === 'over' && column(row.Status) !== 'done').length;
    const stat = (label, value, detail = '', kind = '') => `<div class="daily-person-stat ${kind}"><span>${label}</span><strong>${value}</strong>${detail ? `<small>${detail}</small>` : ''}</div>`;
    panel.innerHTML = `<header class="daily-person-head">
        <span class="cap-avatar cap-avatar-${Math.max(0, state.people.indexOf(dev.name)) % 4} daily-avatar large">${Avatars.inner(dev.name, initials(dev.name))}</span>
        <div><h2>${escape(dev.name)}</h2>${dev.team ? `<span class="team-badge ${escape(dev.team)}">${escape(window.SprintRules.teamLabel(dev.team))}</span>` : ''}</div>
        <div class="daily-person-trend trend-${personTrend.level}" title="${escape(personTrend.detail)}"><strong>${personTrend.label}</strong><small>${escape(personTrend.detail)}</small></div>
      </header>
      <div class="daily-person-grid">
        ${stat('Capacidade', hours(dev.capacity), dev.inheritedFrom ? `100% · herdada da Sprint ${dev.inheritedFrom}` : '100% · na sprint')}
        ${stat('Planejado', hours(dev.totalEstimate), pct(percent, 'da capacidade'), `level-${level}`)}
        ${stat('Executado', hours(dev.registered), `${pct(numbers.percent.executed, 'do planejado') || 'sem planejado'} · tempo real apontado`)}
        ${stat('Pendente', hours(numbers.pending), numbers.overrun ? `executado passou ${hours(numbers.overrun)} do planejado` : `${pct(numbers.percent.pending, 'do planejado') || 'sem planejado'} · planejado − executado`, numbers.overrun ? 'level-red' : '')}
        ${stat('Saldo disponível', signed(numbers.balance), `${numbers.percent.balance === null ? '' : `${numbers.percent.balance}% da capacidade · `}${numbers.balance < 0 ? 'planejado acima da capacidade' : 'capacidade − planejado'}`, numbers.balance < 0 ? 'level-red' : 'level-green')}
        ${stat('Estourados', String(burning), burning ? 'cards abertos acima do estimado' : 'nenhum card acima do estimado', burning ? 'level-red' : 'level-green')}
        ${stat('⭐ XP', `${personScore.xp}`, personScore.delivered ? `${personScore.delivered} entrega(s) · ${personScore.onTarget} no alvo${personScore.early ? ` · ${personScore.early} adiantada(s)` : ''}` : 'nenhuma entrega ainda', 'xp')}
      </div>
      ${personScore.delivered && personScore.precision >= 80 ? '<p class="daily-achievement">🏆 Precisão de estimativa acima de 80% nesta sprint</p>' : ''}`;
  }

  /** Há quanto tempo o card impedido está no status atual (histórico do Monday); sem histórico, não calcula. */
  function blockedTime(row, data) {
    const age = data.statusAges?.[String(row.Id)];
    if (!age?.since) return '<small class="daily-age">impedido · sem histórico confiável do início</small>';
    return `<small class="daily-age">⏳ impedido há ${age.workingDays} dia(s) útil(eis) · desde ${day(age.since)}</small>`;
  }

  /** Ordem dentro de cada coluna: da prioridade mais crítica para a mais baixa (sem prioridade por último), depois pelo nome. */
  const byPriority = (a, b) => window.KpiTable.priorityRank(a.Prioridade) - window.KpiTable.priorityRank(b.Prioridade) || String(a.Nome).localeCompare(String(b.Nome), 'pt-BR');

  /** Kanban da pessoa: cada card com criticidade, status do Monday, horas e o selo da tendência; colunas ordenadas pela prioridade. */
  function renderBoard(rows, data) {
    const board = el('daily-board');
    if (!state.dev) { board.innerHTML = '<p class="pp-muted">Escolha uma pessoa.</p>'; return; }
    const link = row => window.ItemDetail?.link({id: row.Id, name: row.Nome, url: row.Url}) || escape(row.Nome);
    const isToday = data.date === data.today;
    board.innerHTML = `<div class="daily-kanban">${COLUMNS.map(([key, label]) => {
      const items = rows.filter(row => column(row.Status) === key).sort(byPriority);
      return `<section class="daily-column daily-${key}" aria-label="${label}"><h3>${label} <span>${items.length}</span></h3>
        ${items.map(row => {
          const info = cardHours(row);
          const width = info.ratio === null ? 0 : Math.min(100, info.ratio * 100);
          return `<article class="daily-card hours-${info.level}">
            <span class="daily-card-title">${link(row)}</span>
            <span class="daily-card-tags">
              ${row.Prioridade ? `<span class="daily-priority p-${escape(normalize(row.Prioridade).replace(/[^a-z]/g, ''))}">${escape(row.Prioridade)}</span>` : ''}
              <span class="daily-card-status">${escape(row.Status || 'Sem status')}</span>
              <span class="daily-card-id">#${escape(row.Id)}</span>
            </span>
            <span class="daily-card-hours" title="Tempo real ÷ tempo estimado">
              <span>${hours(info.real)} <small>de ${info.estimate === null ? '—' : hours(info.estimate)}</small></span>
              <span class="daily-hours-bar"><span style="width:${width}%"></span></span>
            </span>
            ${info.badge ? `<span class="daily-card-badge">${info.badge}</span>` : ''}
            ${key === 'blocked' ? blockedTime(row, data) : ''}
            ${isToday && key !== 'done' ? `<button type="button" class="daily-card-action" data-daily-card-action="${escape(row.Id)}">＋ responsabilidade</button>` : ''}
          </article>`;
        }).join('') || '<p class="daily-empty">—</p>'}
      </section>`;
    }).join('')}</div>`;
  }

  /** Destino da publicação: o comentário vai para a task do Metrics ou para o card do Monday, conforme a fonte. */
  const publishTarget = () => typeof dataSourceName === 'function' && dataSourceName() === 'Metrics' ? 'na task' : 'no Monday';
  const PUBLISH = {get published() { return `Publicado ${publishTarget()}`; }, get failed() { return `Falha ao publicar ${publishTarget()}`; }, pending: 'Publicação pendente', sending: 'Publicando...'};
  const NOTICE = {published: '💬 Avisada no card', failed: 'Falha ao avisar no card', sending: 'Avisando no card...'};
  /** Responsabilidades que saíram da Daily, agrupadas por responsável. */
  function renderTodo(data, cards) {
    const isToday = data.date === data.today;
    const visible = data.actions.filter(action => state.filter === 'all' || action.status === state.filter);
    const pending = data.actions.filter(action => action.status === 'pending').length;
    el('daily-todo-count').textContent = `${pending} pendente(s) · ${data.actions.length - pending} concluída(s)`;
    document.querySelectorAll('#daily-filter [data-daily-filter]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.dailyFilter === state.filter)));
    el('daily-new').hidden = !isToday;
    el('daily-new-submit').disabled = state.busy;
    const responsible = el('daily-new-responsible'), chosenResponsible = responsible.value;
    responsible.replaceChildren(new Option('Sem responsável', ''), ...data.users.map(user => new Option(user.name, String(user.id))));
    responsible.value = chosenResponsible;
    syncCardCombo(cards);
    const groups = new Map();
    for (const action of visible) {
      const key = action.responsible?.name || 'Sem responsável';
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(action);
    }
    el('daily-actions').innerHTML = visible.length ? [...groups.entries()].sort(([a], [b]) => a.localeCompare(b, 'pt-BR')).map(([name, actions]) => `
      <section class="daily-owner"><h3>👤 ${escape(name)} <small>${actions.length}</small></h3>
        <ul>${actions.map(action => actionRow(action, data)).join('')}</ul>
      </section>`).join('') : `<p class="daily-empty">${state.filter === 'pending' ? 'Nenhuma responsabilidade pendente.' : 'Nenhuma responsabilidade.'}</p>`;
  }

  function actionRow(action, data) {
    const earlier = action.origin < data.date;
    const editing = action.status === 'pending' && state.editingActionId === action.id;
    const card = action.item ? (window.ItemDetail?.link({id: action.item.id, name: action.item.name, url: action.item.url}) || escape(action.item.name)) : '';
    const canRetry = action.status === 'done' && action.item && ['failed', 'pending'].includes(action.publishStatus) && data.canPublish;
    const canNotice = action.item && data.canPublish && [null, undefined, 'failed'].includes(action.noticeStatus);
    const notice = action.item && action.noticeStatus ? `<span class="daily-publish ${escape(action.noticeStatus)}">${NOTICE[action.noticeStatus] || ''}</span>` : '';
    const mainBody = editing
      ? `<div class="daily-action-edit">
          <textarea class="daily-action-edit-input" rows="3" maxlength="2000" data-daily-edit-input="${action.id}" ${state.busy ? 'disabled' : ''}>${escape(state.editDraft ?? action.description)}</textarea>
          ${state.editError ? `<p class="daily-action-edit-error">${escape(state.editError)}</p>` : ''}
        </div>`
      : `<strong>${escape(action.description)}</strong>`;
    return `<li class="daily-action ${action.status}">
      <div class="daily-action-main">
        ${mainBody}
        <span class="daily-action-meta" ${editing ? 'hidden' : ''}>
          <span class="daily-tag ${earlier ? 'earlier' : ''}">Daily de ${day(action.origin)}${earlier && action.status === 'pending' ? ' · pendente de Daily anterior' : ''}</span>
          ${card ? `<span>🔗 ${card}</span>` : ''}
          <span>📅 aberta ${dateTime(action.openedAt)}${action.openedBy ? ` por ${escape(action.openedBy)}` : ''}</span>
          ${action.reopened ? `<span class="daily-tag">reaberta ${action.reopened}x</span>` : ''}
          ${notice}
        </span>
        ${action.status === 'done' ? `<p class="daily-resolution">✅ ${escape(action.resolution)}<small>Concluída ${dateTime(action.closedAt)}${action.closedBy ? ` por ${escape(action.closedBy)}` : ''} · tempo de resolução ${escape(action.elapsed)}${action.publishStatus ? ` · <span class="daily-publish ${escape(action.publishStatus)}">${PUBLISH[action.publishStatus] || ''}</span>` : ''}</small></p>` : ''}
      </div>
      <div class="daily-action-buttons${action.status === 'pending' ? ' pending-actions' : ''}">
        ${editing
          ? `<button type="button" class="pp-primary" data-daily-save-edit="${action.id}" ${state.busy ? 'disabled' : ''}>Salvar</button><button type="button" class="pp-ghost" data-daily-cancel-edit ${state.busy ? 'disabled' : ''}>Cancelar</button>`
          : action.status === 'pending'
            ? `<button type="button" class="pp-ghost" data-daily-edit="${action.id}" ${state.busy ? 'disabled' : ''}>Editar</button><button type="button" class="pp-primary" data-daily-done="${action.id}" ${state.busy ? 'disabled' : ''}>Feito</button>`
            : `<button type="button" class="pp-ghost" data-daily-reopen="${action.id}" ${state.busy ? 'disabled' : ''}>Reabrir</button>`}
        ${canRetry ? `<button type="button" class="pp-ghost" data-daily-publish="${action.id}" ${state.busy ? 'disabled' : ''}>Publicar ${publishTarget()}</button>` : ''}
        ${canNotice ? `<button type="button" class="pp-ghost" data-daily-notice="${action.id}" ${state.busy ? 'disabled' : ''} title="Comenta no card que esta responsabilidade está pendente">Avisar no card</button>` : ''}
      </div>
    </li>`;
  }

  // ── Conclusão ────────────────────────────────────────────────────────────────
  function openDone(id) {
    const action = state.data.actions.find(item => item.id === id);
    if (!action) return;
    state.doneAction = action;
    el('daily-done-sub').textContent = action.description;
    el('daily-done-facts').innerHTML = `<div><dt>Responsável</dt><dd>${escape(action.responsible?.name || 'Sem responsável')}</dd></div>
      <div><dt>Abertura</dt><dd>${dateTime(action.openedAt)} · Daily de ${day(action.origin)}</dd></div>
      <div><dt>Card</dt><dd>${action.item ? escape(`#${action.item.id} · ${action.item.name}`) : 'Sem card vinculado'}</dd></div>`;
    el('daily-resolution').value = '';
    el('daily-done-message').textContent = '';
    el('daily-publish-box').hidden = !action.item;
    el('daily-publish').checked = Boolean(action.item && state.data.canPublish);
    el('daily-publish').disabled = !state.data.canPublish;
    el('daily-preview').innerHTML = state.data.canPublish ? '' : (publishTarget() === 'na task' ? '<p class="pp-muted">Publicar na task exige a permissão de comentar nas tasks. A responsabilidade é concluída e registrada só no Sprint Metrics.</p>' : '<p class="pp-muted">Publicar no Monday exige a permissão "Atualizar cards". A responsabilidade é concluída e registrada só no Sprint Metrics.</p>');
    el('daily-done-dialog').showModal();
    el('daily-resolution').focus();
    schedulePreview();
  }

  /** Prévia do comentário, montada pelo servidor com o mesmo modelo que vai para o card. */
  function schedulePreview() {
    clearTimeout(state.previewTimer);
    const action = state.doneAction;
    if (!action?.item || !el('daily-publish').checked) { if (state.data?.canPublish) el('daily-preview').innerHTML = ''; return; }
    state.previewTimer = setTimeout(async () => {
      try {
        const base = el('page-daily-scrum').dataset.url.replace(/\/$/, '');
        const result = await mondayRequest(`${base}/actions/${action.id}/preview`, {resolution: el('daily-resolution').value});
        el('daily-preview').innerHTML = `<span class="daily-preview-label">Prévia do comentário no card</span><div class="daily-preview-body">${result.html}</div>`;
      } catch { /* A prévia é só apoio; a conclusão segue funcionando. */ }
    }, 350);
  }

  async function submitDone(event) {
    event.preventDefault();
    const resolution = el('daily-resolution').value.trim();
    if (!resolution) { el('daily-done-message').textContent = 'Descreva a resolução para concluir.'; el('daily-resolution').focus(); return; }
    const publish = Boolean(state.doneAction?.item) && el('daily-publish').checked;
    if (!await act(`/actions/${state.doneAction.id}/complete`, {resolution, publish})) { el('daily-done-message').textContent = state.error; return; }
    el('daily-done-dialog').close();
    const saved = state.data.actions.find(item => item.id === state.doneAction.id);
    if (publish && saved?.publishStatus === 'failed') alert(`A responsabilidade foi concluída, mas o comentário não foi publicado. Use "Publicar ${publishTarget()}" para tentar de novo.`);
  }

  /** Abre a criação de responsabilidade já ligada ao card e à pessoa (quando ela tem login no app). */
  function prefillFromCard(id) {
    const row = sprintCards(state.sprint).find(item => String(item.Id) === String(id));
    setCardComboSelection(String(id), row ? cardLabel(row) : `#${id}`);
    const user = state.data.users.find(person => normalize(person.name) === normalize(state.dev));
    if (user) el('daily-new-responsible').value = String(user.id);
    el('daily-todo').scrollIntoView({behavior: 'smooth', block: 'start'});
    el('daily-new-description').focus();
  }

  function step(delta) {
    if (!state.people.length) return;
    const index = Math.max(0, state.people.indexOf(state.dev));
    state.dev = state.people[(index + delta + state.people.length) % state.people.length];
    render();
  }

  function onClick(event) {
    const target = event.target;
    if (target.closest('[data-close]')) { target.closest('dialog')?.close(); return; }
    const minutes = target.closest('[data-daily-minutes]');
    if (minutes) { printMinutes(minutes.dataset.dailyMinutes, minutes); return; }
    const timer = target.closest('[data-daily-timer]');
    if (timer) {
      if (timer.dataset.dailyTimer === 'close' && !confirm('Encerrar a Daily de hoje? O tempo para de contar e fica registrado no histórico.')) return;
      act(`/${timer.dataset.dailyTimer}`, {sprint: state.sprint});
      return;
    }
    const dev = target.closest('[data-daily-dev]');
    if (dev) { state.dev = dev.dataset.dailyDev; render(); return; }
    const pickDate = target.closest('[data-daily-date]');
    if (pickDate) { state.date = pickDate.dataset.dailyDate; load(); el('page-daily-scrum').scrollIntoView({behavior: 'smooth', block: 'start'}); return; }
    const move = target.closest('[data-daily-step]');
    if (move) { step(Number(move.dataset.dailyStep)); return; }
    const filter = target.closest('[data-daily-filter]');
    if (filter) { state.filter = filter.dataset.dailyFilter; render(); return; }
    const retroDone = target.closest('[data-retro-done]');
    if (retroDone) { state.retroDone = Number(retroDone.dataset.retroDone); render(); el('daily-retro-result')?.focus(); return; }
    if (target.closest('[data-retro-cancel]')) { state.retroDone = null; render(); return; }
    const retroConfirm = target.closest('[data-retro-confirm]');
    if (retroConfirm) { completeRetroAction(Number(retroConfirm.dataset.retroConfirm)); return; }
    const fromCard = target.closest('[data-daily-card-action]');
    if (fromCard) { prefillFromCard(fromCard.dataset.dailyCardAction); return; }
    const edit = target.closest('[data-daily-edit]');
    if (edit) {
      const action = state.data?.actions?.find(item => item.id === Number(edit.dataset.dailyEdit));
      if (!action) return;
      state.editingActionId = action.id;
      state.editDraft = action.description;
      state.editError = '';
      render();
      el('daily-actions')?.querySelector(`[data-daily-edit-input="${action.id}"]`)?.focus();
      return;
    }
    const saveEdit = target.closest('[data-daily-save-edit]');
    if (saveEdit) { saveActionDescription(Number(saveEdit.dataset.dailySaveEdit)); return; }
    const cancelEdit = target.closest('[data-daily-cancel-edit]');
    if (cancelEdit) { state.editingActionId = null; state.editDraft = ''; state.editError = ''; render(); return; }
    const cardPick = target.closest('[data-card-index]');
    if (cardPick) { chooseCardComboOption(Number(cardPick.dataset.cardIndex)); return; }
    const done = target.closest('[data-daily-done]');
    if (done) { openDone(Number(done.dataset.dailyDone)); return; }
    const reopen = target.closest('[data-daily-reopen]');
    if (reopen) { if (confirm('Reabrir esta responsabilidade? A conclusão atual fica no histórico e ela volta às pendências.')) act(`/actions/${reopen.dataset.dailyReopen}/reopen`, {}); return; }
    const publish = target.closest('[data-daily-publish]');
    if (publish) { act(`/actions/${publish.dataset.dailyPublish}/publish`, {}); return; }
    const notice = target.closest('[data-daily-notice]');
    if (notice) act(`/actions/${notice.dataset.dailyNotice}/notice`, {});
    if (!target.closest('#daily-new-item-wrap')) closeCardCombo();
  }

  async function saveActionDescription(id) {
    const field = el('daily-actions')?.querySelector(`[data-daily-edit-input="${id}"]`);
    const description = field?.value.trim() ?? '';
    if (!description) { state.editError = 'Descreva a ação ou a questão.'; render(); field?.focus(); return; }
    state.editDraft = description;
    await patchAct(`/actions/${id}`, {description});
  }

  /** Dica do formulário: com card escolhido, diz se a responsabilidade vai ser comentada no card como pendente. */
  function renderNewHint() {
    const hint = el('daily-new-hint');
    if (!hint || !state.data) return;
    const onTask = publishTarget() === 'na task';
    hint.textContent = !el('daily-new-item').value ? ''
      : state.data.canPublish ? `💬 Ao adicionar, a responsabilidade é comentada ${onTask ? 'na task' : 'no card do Monday'} como pendente; ao concluir, a resolução também vai para ${onTask ? 'a task' : 'o card'}.`
      : `Sem a permissão "Atualizar cards", a responsabilidade fica registrada só no Sprint Metrics, sem comentário ${onTask ? 'na task' : 'no card'}.`;
  }

  /** ← e → passam de pessoa durante a Daily (fora de campos de texto e de modais). */
  function onKey(event) {
    if (!state.active || (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight')) return;
    if (event.target.closest?.('input, textarea, select, dialog[open]')) return;
    event.preventDefault();
    step(event.key === 'ArrowLeft' ? -1 : 1);
  }

  async function submitNew(event) {
    event.preventDefault();
    const description = el('daily-new-description').value.trim();
    if (!description) { state.error = 'Descreva o que precisa ser feito.'; render(); el('daily-new-description').focus(); return; }
    const itemId = el('daily-new-item')?.value || '';
    const payload = {sprint: state.sprint, description, responsible_id: el('daily-new-responsible').value || null};
    if (itemId) payload.item_id = itemId;
    const ok = await act('/actions', payload);
    if (ok) {
      el('daily-new-description').value = '';
      clearCardCombo();
      const created = state.data.actions.at(-1);
      if (created?.noticeStatus === 'failed') alert('A responsabilidade foi registrada, mas o Monday recusou o comentário no card. Use "Avisar no card" para tentar de novo.');
    }
  }

  /**
   * Histórico das Dailies de uma sprint (modo leitura da Sprint Planning): por Daily, as responsabilidades abertas
   * nela, com responsável, card, resolução, tempo de resolução, reaberturas e publicações no Monday.
   */
  function historyHtml(dailies) {
    if (!dailies.length) return '<h2 class="pp-dailies-title">Dailies · nenhuma Daily registrada nesta sprint</h2>';
    const actions = dailies.flatMap(daily => daily.actions);
    const open = actions.filter(action => action.status === 'pending').length;
    return `<h2 class="pp-dailies-title">Dailies · ${dailies.length} Daily(s) · ${actions.length} responsabilidade(s) · ${open} pendente(s)</h2>
      <div class="pp-dailies">${dailies.map(daily => `<section class="pp-daily"><h3>Daily de ${day(daily.date)} <small>${daily.actions.length} responsabilidade(s)</small></h3>
        ${window.Ceremony && (daily.attendees?.length || daily.seconds) ? `<p class="pp-daily-attendance">${Ceremony.attendanceHtml(daily.attendees || [], daily.seconds, {live: daily.live})}</p>` : ''}
        <ul>${daily.actions.map(action => `<li class="${action.status}">
          <strong>${action.status === 'done' ? '✅' : '⏳'} ${escape(action.description)}</strong>
          <span>👤 ${escape(action.responsible?.name || 'Sem responsável')}${action.item ? ` · 🔗 ${escape(action.item.name)}` : ''}${action.status === 'done' ? ` · resolvida em ${escape(action.elapsed)}` : ' · pendente'}${action.reopened ? ` · reaberta ${action.reopened}x` : ''}${action.publishStatus === 'published' ? ' · publicada no Monday' : ''}</span>
          ${action.resolution ? `<em>${escape(action.resolution)}</em>` : ''}
        </li>`).join('') || '<li>Nenhuma responsabilidade.</li>'}</ul></section>`).join('')}</div>`;
  }

  function enter(hint = null) {
    state.active = true;
    if (Number.isInteger(hint)) { state.sprint = hint; state.date = null; }
    render();
    window.HoursStrip?.loadReserves().then(() => render());
    load();
    clearInterval(state.presenceTimer); clearInterval(state.clockTimer);
    state.presenceTimer = setInterval(pingPresence, PRESENCE_MS);
    state.clockTimer = setInterval(tickPresence, 1000);
  }
  function leave() { state.active = false; clearInterval(state.presenceTimer); clearInterval(state.clockTimer); el('daily-done-dialog')?.close(); }
  function onDataUpdated() { if (state.active) render(); }

  document.addEventListener('DOMContentLoaded', () => {
    const page = el('page-daily-scrum');
    if (!page) return;
    page.addEventListener('click', onClick);
    document.addEventListener('keydown', onKey);
    el('daily-sprint').addEventListener('change', event => { state.sprint = Number(event.target.value); state.date = null; state.dev = null; load(); });
    el('daily-date').addEventListener('change', event => { state.date = event.target.value; load(); });
    el('daily-new').addEventListener('submit', submitNew);
    const cardInput = el('daily-new-item-input');
    cardInput?.addEventListener('focus', () => {
      state.cardCombo.open = true;
      if (state.cardCombo.highlight < 0) state.cardCombo.highlight = 0;
      renderCardComboList(sprintCards(state.sprint));
    });
    cardInput?.addEventListener('input', () => {
      state.cardCombo.open = true;
      state.cardCombo.highlight = 0;
      el('daily-new-item').value = '';
      renderCardComboList(sprintCards(state.sprint));
      renderNewHint();
    });
    cardInput?.addEventListener('keydown', event => {
      if (event.key === 'ArrowDown') { event.preventDefault(); state.cardCombo.open = true; pickCardComboHighlight(1); return; }
      if (event.key === 'ArrowUp') { event.preventDefault(); state.cardCombo.open = true; pickCardComboHighlight(-1); return; }
      if (event.key === 'Enter') { if (state.cardCombo.open && state.cardCombo.options.length) { event.preventDefault(); chooseCardComboOption(); } return; }
      if (event.key === 'Escape') { event.preventDefault(); closeCardCombo(); return; }
    });
    el('daily-actions')?.addEventListener('input', event => {
      const field = event.target.closest?.('[data-daily-edit-input]');
      if (field) state.editDraft = field.value;
    });
    el('daily-actions')?.addEventListener('keydown', event => {
      const field = event.target.closest?.('[data-daily-edit-input]');
      if (!field) return;
      if (event.key === 'Escape') { event.preventDefault(); state.editingActionId = null; state.editDraft = ''; state.editError = ''; render(); return; }
      if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); saveActionDescription(Number(field.dataset.dailyEditInput)); }
    });
    el('daily-done-form').addEventListener('submit', submitDone);
    el('daily-resolution').addEventListener('input', schedulePreview);
    el('daily-publish').addEventListener('change', schedulePreview);
  });
  return {enter, leave, onDataUpdated, column, cardHours, remainingOf, trend, sprintTrend, personHours, score, historyHtml, sprintCards};
})();
