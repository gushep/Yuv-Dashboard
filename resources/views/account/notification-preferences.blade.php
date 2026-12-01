{{-- Preferências de notificação (NotificationPreferencesController): chave geral, canal, tipos de aviso, de quais tasks
     receber e-mail, frequência e horário do resumo. Os blocos de e-mail aparecem só quando o canal inclui e-mail. --}}
@extends('account.layout')

@section('title', 'Preferências de notificação')
@section('main-class', 'narrow')

@section('content')
    @php($checked = fn (string $field, mixed $value, mixed $current) => old($field, $current) == $value ? 'checked' : '')
    @if (blank($user->monday_user_id))
        <div class="flash warn" role="status">Vincule sua pessoa do Monday em <a href="{{ route('profile.show') }}">Meu perfil</a> para receber os avisos das tasks em que você está envolvido. Sem o vínculo, chegam só os avisos da Daily e da Retro e, por e-mail, a opção “Todas as tasks”.</div>
    @endif

    <form method="POST" action="{{ route('notifications.preferences.update') }}" style="display:flex;flex-direction:column;gap:16px" id="preferences-form">
        @csrf
        @method('PUT')

        <section class="card switch-row">
            <div>
                <h2>Receber notificações</h2>
                <p class="hint">Ligado, o Metrics avisa você sobre as tasks em que você está envolvido: é responsável, criou ou comentou. Desligado, nada chega no sininho nem por e-mail.</p>
            </div>
            <label class="switch" title="Receber notificações">
                <input type="hidden" name="enabled" value="0">
                <input type="checkbox" name="enabled" value="1" role="switch" aria-label="Receber notificações" {{ $checked('enabled', true, $preferences->enabled) }}>
                <span></span>
            </label>
        </section>

        <div data-show-when="enabled" style="display:flex;flex-direction:column;gap:16px">
            <section class="card">
                <h2>Como quer receber</h2>
                <div class="options" style="margin-top:14px">
                    <label class="option"><input type="radio" name="channel" value="platform" {{ $checked('channel', 'platform', $preferences->channel) }}><strong>Só no Metrics</strong><span>Sininho com as tasks em que você está envolvido (responsável, criou ou comentou). Você marca como lida.</span></label>
                    <label class="option"><input type="radio" name="channel" value="email" {{ $checked('channel', 'email', $preferences->channel) }}><strong>Só por e-mail</strong><span>Você escolhe abaixo: só as tasks em que está envolvido ou todas as tasks do time.</span></label>
                    <label class="option"><input type="radio" name="channel" value="both" {{ $checked('channel', 'both', $preferences->channel) }}><strong>Metrics e e-mail</strong><span>Sininho com as suas tasks e e-mail com o que você escolher abaixo.</span></label>
                </div>
            </section>

            <section class="card">
                <h2>Sobre o que avisar</h2>
                <div class="toggles" style="margin-top:10px">
                    @foreach ([
                        'status' => ['Mudança de status', 'Mostra o status anterior e o novo'],
                        'changes' => ['Outras alterações na task', 'Responsável, prioridade, sprint, estimativa e tipo'],
                        'comments' => ['Novos comentários', 'Comentários de outras pessoas nas tasks em que você está envolvido'],
                        'assigned' => ['Task atribuída a mim', 'Quando você vira o responsável'],
                        'ceremonies' => ['Ações da Daily e da Retrospectiva', 'Quando uma ação ou impedimento for cadastrado com você como responsável, concluído ou reaberto, e um dia antes do prazo das ações da Retro'],
                    ] as $event => [$label, $hint])
                        <label><span>{{ $label }}<small>{{ $hint }}</small></span>
                            <input type="hidden" name="events[{{ $event }}]" value="0">
                            <input type="checkbox" name="events[{{ $event }}]" value="1" {{ old("events.{$event}", $preferences->events[$event]) ? 'checked' : '' }}>
                        </label>
                    @endforeach
                </div>
            </section>

            <section class="card" data-show-when="email" style="display:flex;flex-direction:column;gap:16px">
                <div>
                    <h2>E-mail</h2>
                    <p class="hint">Enviado para {{ $user->email }}</p>
                </div>
                <fieldset>
                    <legend>De quais tasks receber e-mail</legend>
                    <div class="radio-list">
                        <label class="option"><input type="radio" name="email_scope" value="involved" {{ $checked('email_scope', 'involved', $preferences->emailScope) }}><i></i><span><strong>Só as tasks em que estou envolvido</strong><br>Tasks em que você é responsável, que você criou ou em que comentou.</span></label>
                        <label class="option"><input type="radio" name="email_scope" value="all" {{ $checked('email_scope', 'all', $preferences->emailScope) }}><i></i><span><strong>Todas as tasks do quadro Tarefas</strong><br>Atualizações de todas as tasks do time, mesmo as que não são suas.</span></label>
                    </div>
                    <div class="flash warn" data-show-when="scope-all">São dezenas de mudanças por dia. Para não lotar sua caixa, recomendamos o resumo diário. O sininho continua só com as tasks em que você está envolvido.</div>
                </fieldset>
                <fieldset>
                    <legend>Com que frequência</legend>
                    <div class="radio-list">
                        <label class="option"><input type="radio" name="email_frequency" value="each" {{ $checked('email_frequency', 'each', $preferences->emailFrequency) }}><i></i><span><strong>A cada alteração</strong><br>Um e-mail sempre que uma dessas tasks for alterada (em até 15 min).</span></label>
                        <label class="option"><input type="radio" name="email_frequency" value="daily" {{ $checked('email_frequency', 'daily', $preferences->emailFrequency) }}><i></i><span><strong>Resumo diário</strong><br>Um e-mail por dia com as mudanças de status (anterior → novo), as demais alterações, os comentários e as suas ações da Daily e da Retro.</span></label>
                    </div>
                </fieldset>
                <label class="field" data-show-when="daily" style="flex-direction:row;align-items:center;gap:10px;font-size:13px;font-weight:500">Enviar o resumo às
                    <select name="digest_hour" style="height:38px">
                        @foreach (\App\Support\NotificationPreferences::DIGEST_HOURS as $hour)
                            <option value="{{ $hour }}" @selected((int) old('digest_hour', $preferences->digestHour) === $hour)>{{ sprintf('%02d:00', $hour) }}</option>
                        @endforeach
                    </select>
                    de segunda a sexta
                </label>
                <div class="toggles" style="border-top:1px solid var(--border)">
                    <label><span>Alerta de comentários por e-mail<small>Um e-mail a cada comentário novo, independente da frequência</small></span>
                        <input type="hidden" name="email_comments" value="0">
                        <input type="checkbox" name="email_comments" value="1" {{ old('email_comments', $preferences->emailComments) ? 'checked' : '' }}>
                    </label>
                </div>
            </section>
        </div>

        <div class="actions">
            <a class="btn ghost" href="{{ route('home') }}">Cancelar</a>
            <button type="submit" class="btn">Salvar preferências</button>
        </div>
    </form>

    <form method="POST" action="{{ route('notifications.preferences.test') }}" class="actions" style="justify-content:flex-start">
        @csrf
        <button type="submit" class="btn link">Enviar e-mail de teste para {{ $user->email }}</button>
    </form>
@endsection

@push('scripts')
<script>
/* Mostra só o que vale para as escolhas atuais: blocos de e-mail, aviso de "Todas as tasks" e horário do resumo. */
(() => {
  const form = document.getElementById('preferences-form');
  const value = name => form.querySelector(`input[name="${name}"]:checked`)?.value;
  function refresh() {
    const enabled = form.querySelector('input[type=checkbox][name="enabled"]').checked;
    const channel = value('channel') || 'platform';
    const state = {enabled, email: channel !== 'platform', 'scope-all': value('email_scope') === 'all', daily: value('email_frequency') === 'daily'};
    form.querySelectorAll('[data-show-when]').forEach(element => { element.hidden = !state[element.dataset.showWhen]; });
  }
  form.addEventListener('change', refresh);
  refresh();
})();
</script>
@endpush
