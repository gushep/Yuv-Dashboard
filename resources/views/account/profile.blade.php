{{-- Meu perfil (ProfileController): dados da pessoa, foto, vínculo com a pessoa do Monday, troca de senha e acessos. --}}
@extends('account.layout')

@section('title', 'Meu perfil')

@section('content')
    <section class="card" aria-labelledby="t-dados">
        <div class="row" style="gap:28px">
            <div class="avatar-box">
                <div class="avatar" id="avatar-preview">
                    @if ($user->avatarUrl())<img src="{{ $user->avatarUrl() }}" alt="Sua foto de perfil">@else{{ $user->initials() }}@endif
                </div>
                <form method="POST" action="{{ route('profile.avatar.store') }}" enctype="multipart/form-data" id="avatar-form">
                    @csrf
                    <label class="btn ghost" for="avatar-input" style="cursor:pointer">Enviar foto</label>
                    <input type="file" id="avatar-input" name="avatar" accept="image/jpeg,image/png,image/webp" hidden>
                </form>
                @if ($user->avatar_updated_at)
                    <form method="POST" action="{{ route('profile.avatar.destroy') }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn danger">Remover foto</button>
                    </form>
                @endif
                <small>JPG, PNG ou WebP, até 2 MB. A foto é recortada em quadrado.</small>
            </div>

            <form method="POST" action="{{ route('profile.update') }}" style="flex:1 1 420px;min-width:0;display:flex;flex-direction:column;gap:16px">
                @csrf
                @method('PUT')
                <div style="display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap">
                    <h2 id="t-dados">Dados pessoais</h2>
                    <span class="hint">Membro desde {{ $user->created_at?->timezone('America/Sao_Paulo')->format('d/m/Y') }}</span>
                </div>
                <div class="grid2">
                    <label class="field">Nome completo<input name="name" value="{{ old('name', $user->name) }}" required maxlength="255" autocomplete="name"></label>
                    <label class="field">Cargo<input name="job_title" value="{{ old('job_title', $user->job_title) }}" maxlength="80" autocomplete="organization-title"></label>
                    <label class="field">Telefone<input name="phone" value="{{ old('phone', $user->phone) }}" maxlength="30" autocomplete="tel" inputmode="tel"></label>
                    <label class="field">E-mail de acesso<input value="{{ $user->email }}" disabled></label>
                    @unless (config('metrics.tasks_source') === 'metrics')
                    <label class="field span2">Pessoa no Monday
                        <select name="monday_user_id">
                            <option value="">Não vinculada</option>
                            @if ($user->monday_user_id && ! collect($mondayPeople)->contains('id', $user->monday_user_id))
                                <option value="{{ $user->monday_user_id }}" selected>Pessoa vinculada (id {{ $user->monday_user_id }})</option>
                            @endif
                            @foreach ($mondayPeople as $person)
                                <option value="{{ $person['id'] }}" @selected(old('monday_user_id', $user->monday_user_id) === $person['id'])>{{ $person['name'] }}</option>
                            @endforeach
                        </select>
                        <span class="note">É por ela que o Metrics sabe em quais tasks você está envolvido. Quando o e-mail do Monday é o mesmo do Metrics, o vínculo é feito sozinho.</span>
                    </label>
                    @endunless
                </div>
                <div class="actions"><button type="submit" class="btn">Salvar alterações</button></div>
            </form>
        </div>
    </section>

    @if (config('metrics.tasks_source') === 'metrics')
        <section class="card" aria-labelledby="t-monday">
            <h2 id="t-monday">Vínculo com o Monday</h2>
            @if ($user->monday_user_id)
                <p>Conta vinculada: {{ $user->monday_user_name ?: $user->monday_user_id }}</p>
            @else
                <p>Se você ainda tem conta no Monday com o mesmo e-mail de acesso, pode vinculá-la ao seu perfil.</p>
                <form method="POST" action="{{ route('profile.monday.link') }}">
                    @csrf
                    <button type="submit" class="btn ghost">Vincular minha conta do Monday</button>
                </form>
            @endif
        </section>
    @endif

    <div class="row">
        <section class="card" id="senha" aria-labelledby="t-senha">
            <h2 id="t-senha">Alterar senha</h2>
            <form method="POST" action="{{ route('profile.password.update') }}" style="display:flex;flex-direction:column;gap:14px;margin-top:12px">
                @csrf
                @method('PUT')
                <label class="field">Senha atual<input type="password" name="current_password" required autocomplete="current-password"></label>
                <label class="field">Nova senha<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
                <ul class="rules">
                    <li>Pelo menos 10 caracteres</li>
                    <li>Letras e números</li>
                    <li>Diferente da senha atual</li>
                </ul>
                <label class="field">Confirmar nova senha<input type="password" name="password_confirmation" required autocomplete="new-password"></label>
                <label class="check"><input type="checkbox" name="logout_other_devices" value="1" checked> Encerrar a sessão nos outros dispositivos</label>
                <div class="actions"><button type="submit" class="btn">Alterar senha</button></div>
            </form>
        </section>

        <section class="card" aria-labelledby="t-acesso">
            <h2 id="t-acesso">Meus acessos</h2>
            <p class="hint">Definidos pela administração. Para mudar, fale com quem administra o Metrics.</p>
            <p class="hint" style="margin-top:14px;font-weight:600">Telas liberadas</p>
            <div class="chips" style="margin-top:8px">
                @forelse ($screens as $screen)
                    <span class="chip">{{ $screen->label() }}</span>
                @empty
                    <span class="hint">Nenhuma tela liberada.</span>
                @endforelse
            </div>
            <p class="hint" style="margin-top:14px;font-weight:600">Permissões</p>
            <ul class="perms" style="margin-top:8px">
                @foreach ($permissions as $label => $granted)
                    <li><span>{{ $label }}</span><span class="{{ $granted ? 'yes' : 'no' }}">{{ $granted ? 'Sim' : 'Não' }}</span></li>
                @endforeach
            </ul>
        </section>
    </div>
@endsection

@push('scripts')
<script>
/* Recorta a foto em quadrado (centro da imagem, 512 px) antes de enviar; o servidor confere tipo e tamanho. */
document.getElementById('avatar-input').addEventListener('change', async (event) => {
  const file = event.target.files[0];
  if (!file) return;
  if (file.size > 2 * 1024 * 1024) { alert('A foto deve ter até 2 MB.'); event.target.value = ''; return; }
  try {
    const bitmap = await createImageBitmap(file);
    const side = Math.min(bitmap.width, bitmap.height);
    const size = Math.min(side, 512);
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = size;
    canvas.getContext('2d').drawImage(bitmap, (bitmap.width - side) / 2, (bitmap.height - side) / 2, side, side, 0, 0, size, size);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', 0.9));
    if (blob && blob.type === 'image/webp') {
      const transfer = new DataTransfer();
      transfer.items.add(new File([blob], 'foto.webp', {type: 'image/webp'}));
      event.target.files = transfer.files;
    }
  } catch (error) { /* navegador sem recorte: envia o arquivo original */ }
  document.getElementById('avatar-form').submit();
});
</script>
@endpush
