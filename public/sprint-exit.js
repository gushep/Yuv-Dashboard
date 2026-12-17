/**
 * SprintExit — confirmação de saída da sprint ao mudar o status de um card (regra dos 12 status, 16/12/2026).
 *
 * Card ligado a uma sprint só pode ter um dos 6 status de sprint (A fazer, Em andamento, Em QA, Bloqueado, Concluído,
 * Cancelado). Quando um PATCH /api/tasks/{id} (ou POST /api/tasks/bulk-update) muda o status para fora deles, o
 * servidor responde 409 com {code:'leaves_sprint', message, status, sprints:[nomes]} e não grava nada. Com a
 * confirmação da pessoa, o mesmo pedido volta com `confirm_leave_sprint: true`: o card sai da sprint, muda o status,
 * volta para a etapa do status e a movimentação fica nos comentários da task.
 *
 * API (global `window.SprintExit`):
 *
 * - `SprintExit.confirm(task, newStatus): Promise<boolean>` — abre o modal padrão avisando que o card sai da sprint e
 *   volta para a etapa do status escolhido. `task` é o JSON da task ({name, sprints:[{number, name}]}) ou null;
 *   resolve true no OK e false no Cancelar/Esc/✕.
 *
 * - `SprintExit.request(fn, task?, newStatus?): Promise<Response>` — envolve uma chamada fetch. `fn(extra)` recebe um
 *   objeto a acrescentar ao corpo JSON ({} na primeira tentativa, {confirm_leave_sprint:true} na segunda) e devolve a
 *   Promise do fetch. Se a resposta for 409 `leaves_sprint`, pergunta (confirm) e, no OK, chama `fn` de novo com a
 *   confirmação; no Cancelar, devolve a própria resposta 409 com a propriedade `sprintExitCanceled = true` (quem chama
 *   desfaz a mudança na tela e não mostra erro). Qualquer outra resposta volta como veio (o corpo não é consumido:
 *   a resposta 409 é lida de um clone).
 *
 * Exemplo (célula de status da tabela):
 *
 *   const response = await SprintExit.request(extra => fetch(`/api/tasks/${task.id}`, {method:'PATCH',
 *     headers:{'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':csrf},
 *     body:JSON.stringify({status, ...extra})}), task, status);
 *   if (response.sprintExitCanceled) { restaurarCelula(); return; }
 */
(function () {
  'use strict';

  const CODE = 'leaves_sprint';

  /** Status fora da sprint => etapa para onde o card volta (TaskFlow::boardForStatus). */
  const STAGES = {
    'novo':'Triagem', 'em analise':'Triagem', 'aguardando informacoes':'Triagem',
    'roadmap':'Roadmap', 'priorizado':'Roadmap', 'backlog':'Backlog',
  };

  const normalize = value => String(value || '').normalize('NFD').replace(/[̀-ͯ]/g, '').trim().toLowerCase().replace(/\s+/g, ' ');
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'}[char]));

  function sprintNames(task, fallback) {
    const names = (task?.sprints || []).map(sprint => sprint.name || `Sprint ${sprint.number}`).filter(Boolean);
    return names.length ? names : (fallback || []);
  }

  /** Abre o modal padrão (kpi-modal) e resolve com a escolha da pessoa. */
  function confirm(task, newStatus, sprints) {
    return new Promise(resolve => {
      const names = sprintNames(task, sprints);
      const where = names.length === 1 ? `da <b>${escape(names[0])}</b>` : names.length ? `das sprints <b>${escape(names.join(', '))}</b>` : 'da sprint';
      const stage = STAGES[normalize(newStatus)];
      const dialog = document.createElement('dialog');
      dialog.className = 'kpi-modal pp-dialog sprint-exit-dialog';
      dialog.setAttribute('aria-labelledby', 'sprint-exit-title');
      dialog.innerHTML = `<form method="dialog">
          <div class="kpi-modal-head"><div><div class="kpi-modal-title" id="sprint-exit-title">Tirar o card da sprint?</div>
            <div class="kpi-modal-sub">${task?.name ? escape(task.name) : ''}</div></div>
            <button type="button" class="kpi-modal-close" data-cancel aria-label="Fechar">✕</button></div>
          <div class="pp-dialog-body">
            <p>O status <b>${escape(newStatus || 'vazio')}</b> não é um status de sprint. Ao confirmar, o card sai ${where}
              e volta para a etapa ${stage ? `<b>${escape(stage)}</b>` : 'do status escolhido'}.</p>
            <p class="kpi-modal-sub">A movimentação fica registrada nos comentários da task.</p>
            <div class="settings-actions"><button type="submit" value="ok" data-ok>OK</button><button type="button" class="secondary" data-cancel>Cancelar</button></div>
          </div>
        </form>`;
      let answer = false;
      dialog.addEventListener('click', event => {
        if (event.target.closest('[data-cancel]') || event.target === dialog) dialog.close();
        if (event.target.closest('[data-ok]')) answer = true;
      });
      dialog.addEventListener('close', () => { dialog.remove(); resolve(answer); });
      document.body.appendChild(dialog);
      dialog.showModal();
      dialog.querySelector('[data-ok]').focus();
    });
  }

  /** Executa `fn`; no 409 `leaves_sprint`, pergunta e repete com `confirm_leave_sprint: true`. */
  async function request(fn, task = null, newStatus = null) {
    const response = await fn({});
    if (response.status !== 409) return response;
    const body = await response.clone().json().catch(() => null);
    if (body?.code !== CODE) return response;
    const ok = await confirm(task, newStatus ?? body.status, body.sprints);
    if (!ok) {
      response.sprintExitCanceled = true;
      return response;
    }
    return fn({confirm_leave_sprint:true});
  }

  window.SprintExit = {CODE, confirm:(task, newStatus) => confirm(task, newStatus), request};
})();
