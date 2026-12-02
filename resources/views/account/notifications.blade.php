{{-- Central de notificações (NotificationController): todos os avisos do sininho, com filtros e marcar como lida. --}}
@extends('account.layout')

@section('title', 'Notificações')
@section('main-class', 'narrow')

@section('content')
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <nav class="tabs" aria-label="Filtro">
            @foreach ($filters as $key => $label)
                <a href="{{ route('notifications.index', $key === 'todas' ? [] : ['filtro' => $key]) }}" @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <form method="POST" action="{{ route('notifications.read-all') }}">
            @csrf
            <button type="submit" class="btn ghost" @disabled($unread === 0)>Marcar todas como lidas ({{ $unread }})</button>
        </form>
    </div>

    <div class="list">
        @forelse ($notifications as $notification)
            @php($data = $notification->data)
            <div class="notice {{ $notification->read_at ? '' : 'unread' }}">
                <span class="icon {{ $data['kind'] ?? '' }}" aria-hidden="true">{{ match ($data['kind'] ?? '') { 'status' => 'ST', 'comment' => 'CM', 'action' => 'AÇ', 'assigned' => 'EU', default => 'AL' } }}</span>
                <div class="body">
                    <div class="title"><strong>{{ $data['title'] ?? 'Aviso' }}</strong>: <a href="{{ route('notifications.open', $notification->id) }}">{{ $data['item_name'] ?? $data['description'] ?? '' }}</a></div>
                    @if (in_array($data['kind'] ?? '', ['status', 'change', 'assigned'], true) && (($data['from'] ?? '') !== '' || ($data['to'] ?? '') !== ''))
                        <div class="meta"><span class="pill">{{ ($data['from'] ?? '') !== '' ? $data['from'] : '—' }}</span> <span aria-hidden="true">→</span> <span class="pill to">{{ ($data['to'] ?? '') !== '' ? $data['to'] : '—' }}</span></div>
                    @endif
                    @if (($data['kind'] ?? '') === 'comment' && ($data['text'] ?? '') !== '')
                        <div class="text">“{{ \Illuminate\Support\Str::limit($data['text'], 280) }}”</div>
                    @endif
                    @if (($data['kind'] ?? '') === 'action')
                        <div class="text">{{ $data['context'] ?? '' }}@if (! empty($data['due_date'])) · prazo {{ \Illuminate\Support\Carbon::parse($data['due_date'])->format('d/m/Y') }}@endif @if (($data['item_name'] ?? '') !== '' && ($data['description'] ?? '') !== '')· card {{ $data['item_name'] }}@endif</div>
                    @endif
                    <div class="meta">{{ ($data['actor'] ?? '') !== '' ? $data['actor'].' · ' : '' }}{{ $notification->created_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}{{ $notification->read_at ? ' · lida' : '' }}</div>
                </div>
                <form method="POST" action="{{ route($notification->read_at ? 'notifications.unread' : 'notifications.read', $notification->id) }}">
                    @csrf
                    <button type="submit" class="btn ghost" style="min-height:34px;padding:0 12px;font-size:12px;white-space:nowrap">{{ $notification->read_at ? 'Marcar como não lida' : 'Marcar como lida' }}</button>
                </form>
            </div>
        @empty
            <div class="empty">Nenhuma notificação por aqui.@if (! $user->notificationPreferences()->enabled) Ligue as notificações em <a href="{{ route('notifications.preferences') }}">Preferências</a>.@endif</div>
        @endforelse
    </div>

    @if ($notifications->hasPages())
        <div class="pager">
            @if ($notifications->previousPageUrl())<a href="{{ $notifications->previousPageUrl() }}">← Mais recentes</a>@else<span></span>@endif
            <span>Página {{ $notifications->currentPage() }} de {{ $notifications->lastPage() }}</span>
            @if ($notifications->nextPageUrl())<a href="{{ $notifications->nextPageUrl() }}">Mais antigas →</a>@else<span></span>@endif
        </div>
    @endif
    <p class="hint" style="text-align:center">Notificações lidas ficam aqui por 30 dias; as não lidas, por 90.</p>
@endsection
