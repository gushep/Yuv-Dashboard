{{-- Tela Tarefas com as tasks guardadas no próprio Metrics (METRICS_TASKS_SOURCE=metrics; public/kanban.js): tabela e
     Kanban dos quadros Funil, Backlog e Tarefas, no formato dos quadros do Monday: abas de visualização (compartilhadas do
     quadro e pessoais; as antigas abas da tela viraram visualizações compartilhadas), filtro avançado, filtro por pessoa,
     busca, ocultar colunas, agrupar e classificar, grupos de sprint com "Concluir sprint". As colunas da tabela vêm de
     public/board-columns.js. Os dados vêm de /api/tasks, /api/task-field-options, /api/task-saved-views e /api/sprints; o
     que cada pessoa pode fazer vem das permissões do quadro. A gestão das sprints fica na tela Sprints. --}}
<div class="page kb-page" id="page-raw">
  <section class="tcard" id="kb-tasks">
    <div class="tbar">
      <label class="raw-group">Quadro <select id="kb-board" class="kb-select" aria-label="Quadro"></select></label>
      <span class="tcnt" id="kb-count"></span>
      <button type="button" class="kb-btn" id="kb-automations" hidden>⚡ Automações</button>
      <button type="button" class="ticket-btn kb-new-btn" id="kb-new" hidden>+ Nova task</button>
      @can('create-tickets')
      <button type="button" class="ticket-btn" onclick="NewTicket.open()">+ Novo Ticket</button>
      @endcan
    </div>
    <div class="kb-tabs" id="kb-view-tabs" role="tablist" aria-label="Visualizações do quadro"></div>
    <div class="tbar kb-toolbar" aria-label="Ferramentas da visualização">
      <div class="raw-views" role="group" aria-label="Modo">
        <button type="button" data-kb-mode="list" aria-pressed="false">☰ Tabela</button>
        <button type="button" data-kb-mode="board" aria-pressed="true">▦ Kanban</button>
      </div>
      <input class="tsrch kb-search" type="search" id="kb-f-search" placeholder="Pesquisar" aria-label="Pesquisar por nome, cliente ou código">
      <button type="button" class="kb-tool" data-kb-pop="people" id="kb-tool-people" aria-haspopup="dialog">👤 Pessoa</button>
      <button type="button" class="kb-tool" data-kb-pop="filter" id="kb-tool-filter" aria-haspopup="dialog">⏷ Filtro</button>
      <button type="button" class="kb-tool" data-kb-quick="current-sprint" id="kb-tool-current" aria-pressed="false" title="Só as tasks da sprint atual">◷ Sprint ativo</button>
      <button type="button" class="kb-tool" data-kb-pop="sort" id="kb-tool-sort" aria-haspopup="dialog">⇅ Classificar</button>
      <button type="button" class="kb-tool kb-table-only" data-kb-pop="hide" id="kb-tool-hide" aria-haspopup="dialog">◌ Ocultar</button>
      <button type="button" class="kb-tool kb-table-only" data-kb-pop="group" id="kb-tool-group" aria-haspopup="dialog">▤ Agrupar por</button>
      <label class="tv-check"><input type="checkbox" id="kb-f-archived"> Arquivadas</label>
      <button type="button" class="raw-clear" id="kb-clear" hidden>Limpar filtros</button>
      <button type="button" class="kb-btn kb-primary" id="kb-view-save" hidden>Salvar a esta visualização</button>
    </div>
    <div class="kb-pop" id="kb-pop" role="dialog" hidden></div>
    <form class="kb-form" id="kb-new-form" hidden novalidate>
      <label class="kb-field kb-span2">Nome<input name="name" maxlength="500" required></label>
      <label class="kb-field">Status<select name="status"></select></label>
      <label class="kb-field">Tipo<select name="type"></select></label>
      <label class="kb-field">Prioridade<select name="priority"></select></label>
      <label class="kb-field">Responsável<select name="assignee"></select></label>
      <label class="kb-field">Sprint<select name="sprint"></select></label>
      <label class="kb-field">Tempo estimado (h)<input name="estimate_hours" type="number" min="0" step="0.5"></label>
      <div class="kb-form-actions kb-span2">
        <span class="kb-error" id="kb-new-error" role="alert"></span>
        <button type="button" class="kb-btn" id="kb-new-cancel">Cancelar</button>
        <button type="submit" class="kb-btn kb-primary">Criar task</button>
      </div>
    </form>
    <div class="kb-error kb-banner" id="kb-error" role="alert" hidden></div>
    <div class="kb-body" id="kb-body"><div class="tv-empty">Carregando…</div></div>
    <div class="kb-bulk" id="kb-bulk" hidden></div>
  </section>

  <dialog class="kb-dialog" id="kb-complete-dialog" aria-labelledby="kb-complete-title">
    <form method="dialog" id="kb-complete-form">
      <h3 id="kb-complete-title">Concluir sprint</h3>
      <p id="kb-complete-text"></p>
      <label class="tv-check"><input type="checkbox" name="carry" id="kb-complete-carry"> <span id="kb-complete-carry-label">Levar as tasks pendentes para a próxima sprint</span></label>
      <p class="kb-error" id="kb-complete-error" role="alert"></p>
      <div class="kb-form-actions">
        <button type="button" class="kb-btn" id="kb-complete-cancel">Cancelar</button>
        <button type="submit" class="kb-btn kb-primary" id="kb-complete-confirm">Concluir sprint</button>
      </div>
    </form>
  </dialog>
</div>
