/* Sincronização final com o Monday (Configurações). Bloqueada de vez desde a simplificação para os 12 status: com
 * `blocked` na resposta, o botão fica desabilitado com o motivo e só o último resultado aparece. O código do pedido fica
 * para o caso de a API voltar a aceitar. "Recarregar opções das colunas" continua (status: só os 12 oficiais). */
(() => {
  'use strict';
  const el = id => document.getElementById(id);
  const POLL_MS = 10000;
  const state = { timer: null, data: null };
  const when = value => value ? new Date(value).toLocaleString('pt-BR', { timeZone: 'America/Sao_Paulo' }) : '';
  async function request(method = 'GET', data) {
    const response = await fetch('/api/final-sync', { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' }, ...(data === undefined ? {} : { body: JSON.stringify(data) }) });
    if (response.status === 401) { location.assign('/login'); throw new Error('Entre novamente para continuar.'); }
    const result = await response.json().catch(() => ({}));
    if (!response.ok && response.status !== 409 && response.status !== 423) throw new Error(result.message || 'Não foi possível consultar a sincronização final.');
    return result;
  }
  function message(text, kind = '') {
    el('final-sync-status').textContent = text;
    el('final-sync-status').className = `settings-message ${kind}`;
  }
  function render() {
    const data = state.data;
    if (!data) return;
    const latest = data.latest;
    const run = el('final-sync-run');
    const again = el('final-sync-again');
    if (data.blocked) {
      // Bloqueada de vez (12 status): o botão fica desabilitado com o motivo; o resultado da última execução segue visível.
      run.disabled = true;
      run.textContent = 'Sincronização final bloqueada';
      run.title = data.blockedReason || '';
      again.hidden = true;
      again.disabled = true;
      message(data.blockedReason || 'A sincronização final com o Monday está bloqueada.');
      el('final-sync-details').hidden = !latest?.output;
      el('final-sync-output').textContent = latest?.output || '';
      clearTimeout(state.timer);
      return;
    }
    run.disabled = data.inProgress || Boolean(data.lastSucceededAt);
    run.textContent = data.lastSucceededAt ? `Última sincronização: ${when(data.lastSucceededAt)}` : 'Sincronização final com o Monday';
    again.hidden = !data.lastSucceededAt;
    again.disabled = data.inProgress;
    if (!latest) message('Ainda não rodou.');
    else if (latest.status === 'pending') message(`Pedida${latest.requestedBy ? ` por ${latest.requestedBy}` : ''} em ${when(latest.requestedAt)}. Aguardando o agendador (começa em até um minuto).`);
    else if (latest.status === 'running') message(`Em andamento desde ${when(latest.startedAt)}${latest.currentStep ? ` · ${latest.currentStep}` : ''}...`);
    else if (latest.status === 'succeeded') message(`Concluída em ${when(latest.finishedAt)}${latest.requestedBy ? ` · pedida por ${latest.requestedBy}` : ' · pela linha de comando'}. Nada foi alterado no Monday.`, 'success');
    else message(`Falhou em ${when(latest.finishedAt)}: ${latest.error || 'erro desconhecido'}`, 'error');
    el('final-sync-details').hidden = !latest?.output;
    el('final-sync-output').textContent = latest?.output || '';
    clearTimeout(state.timer);
    if (data.inProgress) state.timer = setTimeout(() => { if (currentPage === 'settings' && !document.hidden) load(); }, POLL_MS);
  }
  async function load() {
    try { state.data = await request(); render(); }
    catch (error) { message(error.message, 'error'); }
  }
  async function ask(again) {
    const text = again
      ? 'A sincronização final já foi concluída. Rodar de novo traz outra vez TODOS os dados do Monday e pode sobrescrever no Metrics o que veio do Monday. Nada é alterado no Monday. Confirmar?'
      : 'A sincronização final traz do Monday, uma última vez, TODOS os dados dos quadros Funil, Backlog e Tarefas (com arquivados, comentários, anexos e histórico), as opções dos campos e os responsáveis. Só lê o Monday: nada é alterado lá. Começa em até um minuto. Confirmar?';
    if (!confirm(text)) return;
    if (again && !confirm('Confirme de novo: rodar a sincronização final mais uma vez?')) return;
    el('final-sync-run').disabled = el('final-sync-again').disabled = true;
    try { state.data = await request('POST', again ? { again: true } : {}); render(); }
    catch (error) { message(error.message, 'error'); el('final-sync-run').disabled = false; el('final-sync-again').disabled = false; }
  }
  async function reloadOptions() {
    const button = el('final-sync-options');
    button.disabled = true;
    message('Recarregando do Monday as opções das colunas...');
    try {
      const response = await fetch('/api/final-sync/options', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' } });
      const result = await response.json().catch(() => ({}));
      if (!response.ok && !result.output) throw new Error(result.message || 'Não foi possível recarregar as opções.');
      message(result.ok ? 'Opções das colunas recarregadas do Monday. Recarregue a tela de Tarefas para ver. Nada foi alterado no Monday.' : 'Recarregou com erros: veja o resultado abaixo.', result.ok ? 'success' : 'error');
      el('final-sync-details').hidden = false;
      el('final-sync-details').open = true;
      el('final-sync-output').textContent = result.output || '';
    } catch (error) {
      message(error.message, 'error');
    } finally {
      button.disabled = false;
    }
  }
  const previousEnter = window.enterMondaySettings;
  window.enterMondaySettings = function () {
    previousEnter?.();
    if (el('final-sync-card')) load();
  };
  document.addEventListener('DOMContentLoaded', () => {
    if (!el('final-sync-card')) return;
    el('final-sync-run').addEventListener('click', () => ask(false));
    el('final-sync-again').addEventListener('click', () => ask(true));
    el('final-sync-options')?.addEventListener('click', reloadOptions);
    if (typeof currentPage !== 'undefined' && currentPage === 'settings') load();
  });
})();
