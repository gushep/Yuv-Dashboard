<div class="page" id="page-users" data-url="{{ route('users.index') }}" data-current-user="{{ auth()->id() }}">
  <div class="sec"><span class="sec-label">cadastro</span><div class="sec-line"></div></div>
  <form class="settings-card" id="users-form" novalidate>
    <h2 id="users-form-title">Novo usuário</h2>
    <p>A pessoa só verá no menu e só conseguirá abrir as telas selecionadas. A tela Usuários dá acesso a este cadastro.</p>
    <div class="settings-grid">
      <label class="settings-field">Nome<input id="users-name" name="name" autocomplete="off" maxlength="255" required></label>
      <label class="settings-field">E-mail<input id="users-email" name="email" type="email" autocomplete="off" maxlength="255" required></label>
      <label class="settings-field"><span id="users-password-label">Senha (mínimo 8 caracteres)</span><input id="users-password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="255"></label>
    </div>
    <label class="settings-field users-screens-field">Telas com acesso
      <select id="users-screens" name="screens" multiple size="8" aria-describedby="users-screens-hint"></select>
    </label>
    <div class="users-screens-tools">
      <span id="users-screens-hint">Segure Ctrl (ou ⌘ no Mac) para marcar mais de uma tela · <strong id="users-screens-count">0 selecionadas</strong></span>
      <button type="button" id="users-screens-all">Selecionar todas</button>
      <button type="button" id="users-screens-none">Limpar</button>
    </div>
    <fieldset class="users-permissions">
      <legend>{{ config('metrics.tasks_source') === 'metrics' ? 'Alterações nas tasks' : 'Alterações na Monday' }}</legend>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-update-items">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Atualizar cards</strong><small>Na tela Tarefas: alterar status, comentar e anexar evidências.</small></span>
      </label>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-create-tickets">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Abrir tickets</strong><small>Botão Novo Ticket nas telas Tarefas e Painel do Bombeiro.</small></span>
      </label>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-conduct-planning">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Maestro Scrum</strong><small>Na tela Planning poker: abrir a mesa, jogar os cards, revelar e gravar a estimativa no card. Não joga carta. Também é quem ajusta as horas de cada pessoa no Capacity e a reserva de suporte no Consumo de horas.</small></span>
      </label>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-estimate-planning">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Estima na planning</strong><small>Time de desenvolvimento: joga a carta com as horas. Sem esta marca, a pessoa só assiste à mesa.</small></span>
      </label>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-use-mcp">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Acesso ao MCP</strong><small>Autoriza ferramentas de IA (Claude, Gemini, ChatGPT) a consultar o Metrics com o login da pessoa, só nas telas liberadas acima. Desligar corta na hora o acesso das ferramentas já conectadas.</small></span>
      </label>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-manage-default-views">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Gerenciar visões padrão</strong><small>Na tela Tarefas: cria, altera, renomeia, reordena e exclui as visões padrão, que valem para toda a equipe. Sem esta marca, a pessoa usa as visões padrão e cria as suas visões pessoais.</small></span>
      </label>
    </fieldset>
    <fieldset class="users-permissions users-boards">
      <legend>Tasks do Metrics</legend>
      <label class="users-switch">
        <input type="checkbox" role="switch" id="users-boards-custom">
        <span class="users-switch-track" aria-hidden="true"></span>
        <span class="users-switch-text"><strong>Permissões próprias nas tasks</strong><small>Desligado, vale o padrão: com "Atualizar cards" a pessoa faz tudo nas tasks; sem ela, só vê e comenta. Toda ação exige a tela Tarefas. Marcar qualquer ação libera também ver as tasks.</small></span>
      </label>
      <div class="tscroll users-boards-grid"><table class="users-boards-table" id="users-boards-table" aria-describedby="users-boards-hint"></table></div>
      <span class="users-boards-hint" id="users-boards-hint">Valem para todas as tasks. "Reordenar" permite arrastar as tasks na lista e no Kanban. Aprovar uma demanda e planejar na sprint exigem "Editar" (ou "Reordenar") e "Criar".</span>
    </fieldset>
    <div class="settings-actions">
      <button type="submit" id="users-save">Cadastrar usuário</button>
      <button type="button" class="secondary" id="users-cancel" hidden>Cancelar edição</button>
    </div>
    <div class="settings-message" id="users-status" aria-live="polite"></div>
  </form>
  <div class="sec"><span class="sec-label">usuários cadastrados</span><div class="sec-line"></div></div>
  <div class="tcard">
    <div class="tscroll"><table class="users-table"><thead><tr>
      <th>Nome</th><th>E-mail</th><th>Telas com acesso</th><th><span class="sr-only">Ações</span></th>
    </tr></thead><tbody id="users-body"></tbody></table></div>
  </div>
</div>
