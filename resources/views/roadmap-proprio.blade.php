{{-- Roadmap próprio (EpicController@roadmap): épicos das tabelas do Metrics na linha do tempo, com progresso e tasks.
     Fica ao lado da tela Épicos atual (que lê do Monday) até o time validar. Os dados vêm de /api/epics e /api/sprints. --}}
<!doctype html>
<html lang="pt-BR" data-theme="{{ auth()->user()?->theme->value ?? 'light' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Roadmap próprio · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
    <link rel="stylesheet" href="{{ URL::versioned('dark-theme.css') }}">
    <style>
        .rm-main{max-width:1280px}
        .rm-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
        .rm-toolbar .hint{margin:0;color:var(--text2);font-size:13px;line-height:1.5;max-width:760px}
        .rm-timeline{overflow-x:auto}
        .rm-grid{position:relative;min-width:720px}
        .rm-months,.rm-sprints{display:flex;height:28px;border-bottom:1px solid var(--border);margin-left:260px;position:relative}
        .rm-month{flex:0 0 auto;font-size:11px;font-weight:600;color:var(--text2);padding:7px 6px;border-left:1px solid var(--border);white-space:nowrap;overflow:hidden}
        .rm-sprint{position:absolute;top:4px;height:20px;border-radius:6px;background:var(--blue-bg);color:var(--blue);font-size:10px;font-weight:600;padding:3px 6px;overflow:hidden;white-space:nowrap;border:1px solid var(--blue-bg2)}
        .rm-sprint.current{background:var(--blue);color:#fff}
        .rm-sprint.done{opacity:.55}
        .rm-row{display:flex;align-items:stretch;border-bottom:1px solid var(--border);min-height:46px}
        .rm-label{flex:0 0 260px;padding:8px 12px 8px 0;display:flex;flex-direction:column;justify-content:center;gap:2px;min-width:0}
        .rm-label button{all:unset;cursor:pointer;font-weight:700;font-size:13px;color:var(--text);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .rm-label button:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
        .rm-label small{color:var(--text2);font-size:11px}
        .rm-track{flex:1;position:relative}
        .rm-bar{position:absolute;top:11px;height:24px;border-radius:7px;background:var(--blue-bg2);overflow:hidden;min-width:6px;border:1px solid var(--blue-bg2)}
        .rm-bar i{position:absolute;inset:0 auto 0 0;background:var(--blue)}
        .rm-bar span{position:relative;font-size:11px;font-weight:700;color:var(--text);padding:4px 8px;display:block;white-space:nowrap}
        .rm-bar.done i{background:var(--green)}
        .rm-today{position:absolute;top:0;bottom:0;width:2px;background:var(--red);opacity:.7;pointer-events:none}
        .rm-detail{padding:4px 0 14px 260px;border-bottom:1px solid var(--border)}
        .rm-detail p{margin:0 0 8px;color:var(--text2);font-size:13px;line-height:1.5;white-space:pre-line}
        .rm-stats{display:flex;gap:16px;flex-wrap:wrap;font-size:12px;color:var(--text2);margin-bottom:8px}
        .rm-stats b{color:var(--text)}
        .rm-tasks{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:4px}
        .rm-tasks li{display:flex;align-items:center;gap:8px;font-size:13px}
        .rm-tasks a{color:var(--text);text-decoration:none}
        .rm-tasks a:hover{color:var(--blue);text-decoration:underline}
        .pill{padding:2px 8px;border-radius:99px;background:var(--bg);color:var(--text2);font-size:11px;font-weight:600;white-space:nowrap}
        .pill.ok{background:var(--green-bg);color:var(--green)}
        .rm-edit{display:flex;gap:12px;flex-wrap:wrap;margin-top:10px}
        .rm-undated .rm-row{padding-left:0}
        .empty{color:var(--text2);font-size:13px;padding:16px 0}
        dialog{border:1px solid var(--border);border-radius:14px;background:var(--card);color:var(--text);padding:24px;width:min(560px,calc(100vw - 32px))}
        dialog::backdrop{background:rgba(0,0,0,.4)}
        dialog textarea{border:1px solid var(--border);border-radius:8px;padding:10px 12px;font:inherit;font-size:14px;color:var(--text);background:var(--card);min-height:90px;resize:vertical}
        @media(max-width:720px){.rm-label{flex-basis:160px}.rm-months,.rm-sprints{margin-left:160px}.rm-detail{padding-left:0}}
    </style>
</head>
<body>
<header class="acc-top">
    <a href="{{ route('home') }}">Metrics</a>
    <span class="sep" aria-hidden="true">/</span>
    <strong>Roadmap próprio</strong>
    <nav class="right" aria-label="Roadmap">
        <a href="{{ route('screen', ['screen' => \App\Screen::Epics->slug()]) }}">Épicos (atual)</a>
    </nav>
</header>
<main class="acc-main rm-main">
    <div class="rm-toolbar">
        <p class="hint">Épicos guardados no próprio Metrics, na linha do tempo das sprints. A barra mostra o período do épico e o preenchimento, as tasks implementadas. Clique no épico para ver as tasks; cada task abre o detalhe na tela Tarefas.</p>
        <div class="actions">
            <label class="check"><input type="checkbox" id="rm-archived"> Mostrar arquivados</label>
            @if ($canEdit)
                <button type="button" class="btn" id="rm-new">Novo épico</button>
            @endif
        </div>
    </div>
    <div class="flash error" id="rm-error" role="alert" hidden></div>
    <section class="card rm-timeline" aria-label="Linha do tempo dos épicos">
        <div class="rm-grid" id="rm-grid"><div class="empty">Carregando épicos…</div></div>
    </section>
    <section class="card rm-undated" aria-label="Épicos sem período">
        <h2>Sem período definido</h2>
        <p class="hint">Épicos sem data de início ou de fim ficam fora da linha do tempo até alguém definir o período.</p>
        <div id="rm-undated"></div>
    </section>
</main>

@if ($canEdit)
    <dialog id="rm-dialog" aria-labelledby="rm-dialog-title">
        <form id="rm-form" class="grid2" method="dialog">
            <h2 class="span2" id="rm-dialog-title" style="margin:0">Novo épico</h2>
            <label class="field span2">Nome<input name="name" required maxlength="255"></label>
            <label class="field">Início<input type="date" name="starts_on"></label>
            <label class="field">Fim<input type="date" name="ends_on"></label>
            <label class="field span2">Status<input name="status" maxlength="80" placeholder="Ex.: Em andamento"></label>
            <label class="field span2">Descrição<textarea name="description" maxlength="20000"></textarea></label>
            <div class="flash error span2" id="rm-form-error" role="alert" hidden></div>
            <div class="actions span2">
                <button type="button" class="btn ghost" id="rm-cancel">Cancelar</button>
                <button type="submit" class="btn">Salvar</button>
            </div>
        </form>
    </dialog>
@endif

<script>window.ROADMAP_CAN_EDIT = @json($canEdit);</script>
<script src="{{ URL::versioned('sprint-rules.js') }}"></script>
<script src="{{ URL::versioned('roadmap-proprio.js') }}"></script>
</body>
</html>
