{{-- Formulário público (PublicFormController), sem login: as perguntas vêm de PublicForm::fields(). O campo "website"
     fica escondido de pessoas; se vier preenchido, o envio é de robô e é descartado. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $form->title() }} · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
</head>
<body class="auth-page"><main class="auth-card form-card">
    <img src="/yuv-logo.png" alt="YUV">
    <h1>{{ $form->title() }}</h1>
    <p>{{ $form->intro() }}</p>
    <p style="font-size:13px">Campos com <span class="req" style="color:var(--red)">*</span> são obrigatórios.</p>
    @if ($errors->any())<div class="flash error" role="alert">Confira os campos destacados abaixo.</div>@endif
    <form method="POST" action="{{ route('forms.store', $form) }}" enctype="multipart/form-data">
        @csrf
        <div class="grid2">
            @foreach ($form->fields() as $field)
                @php($key = $field['key'])
                @php($wide = in_array($field['kind'], ['textarea', 'checkboxes'], true) || $key === 'title')
                @if ($field['kind'] === 'checkboxes')
                    <fieldset class="field span2">
                        <legend>{{ $field['label'] }} @if ($field['required'])<span class="req">*</span>@endif</legend>
                        <div class="choices">
                            @foreach ($field['options'] as $option)
                                <label class="check"><input type="checkbox" name="{{ $key }}[]" value="{{ $option }}" @checked(in_array($option, (array) old($key, []), true))> {{ $option }}</label>
                            @endforeach
                        </div>
                        @if ($errors->has($key) || $errors->has($key.'.*'))<small class="error">{{ $errors->first($key) ?: $errors->first($key.'.*') }}</small>@endif
                    </fieldset>
                @else
                    <label class="field {{ $wide ? 'span2' : '' }}">
                        <span>{{ $field['label'] }} @if ($field['required'])<span class="req">*</span>@endif</span>
                        @if ($field['kind'] === 'select')
                            <select name="{{ $key }}" @required($field['required']) @if ($errors->has($key)) aria-invalid="true" @endif>
                                <option value="">Selecione…</option>
                                @foreach ($field['options'] as $option)
                                    <option value="{{ $option }}" @selected(old($key) === $option)>{{ $option }}</option>
                                @endforeach
                            </select>
                        @elseif ($field['kind'] === 'textarea')
                            <textarea name="{{ $key }}" maxlength="{{ $field['max'] ?? 5000 }}" @required($field['required']) @if ($errors->has($key)) aria-invalid="true" @endif>{{ old($key) }}</textarea>
                        @else
                            <input type="{{ $field['kind'] }}" name="{{ $key }}" value="{{ old($key) }}" @if (isset($field['max'])) maxlength="{{ $field['max'] }}" @endif
                                @required($field['required']) @if ($errors->has($key)) aria-invalid="true" @endif
                                @if ($key === 'requester_name') autocomplete="name" @elseif ($key === 'requester_email') autocomplete="email" @endif>
                        @endif
                        @error($key)<span class="error">{{ $message }}</span>@elseif (isset($field['hint']))<span class="note">{{ $field['hint'] }}</span>@enderror
                    </label>
                @endif
            @endforeach
            <label class="field span2">
                <span>Anexos (opcional)</span>
                <input type="file" name="attachments[]" multiple accept="{{ collect(\App\PublicForm::ATTACHMENT_EXTENSIONS)->map(fn ($extension) => '.'.$extension)->implode(',') }}">
                @if ($errors->has('attachments') || $errors->has('attachments.*'))
                    <span class="error">{{ $errors->first('attachments') ?: $errors->first('attachments.*') }}</span>
                @else
                    <span class="note">Prints, vídeos curtos, PDF ou planilhas. Até {{ $maxAttachments }} arquivos de no máximo {{ $maxMegabytes }} MB cada. Se a página for recarregada por um erro, selecione os arquivos de novo.</span>
                @endif
            </label>
        </div>
        <div class="isca" aria-hidden="true">
            <label>Não preencha este campo<input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label>
        </div>
        <button type="submit" class="btn" style="min-height:46px">Enviar</button>
    </form>
</main></body></html>
