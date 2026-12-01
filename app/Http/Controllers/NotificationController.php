<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Sininho e Central de notificações: lista os avisos da pessoa, marca como lido (um ou todos) e abre o card ou a
 * cerimônia do aviso. Lido em um navegador fica lido em todos, porque o estado é guardado no servidor.
 */
class NotificationController extends Controller
{
    /** Filtros da central: chave da URL => rótulo. */
    private const FILTERS = ['todas' => 'Todas', 'nao-lidas' => 'Não lidas', 'status' => 'Status', 'comentarios' => 'Comentários', 'daily-retro' => 'Daily e Retro'];

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $filter = array_key_exists((string) $request->query('filtro'), self::FILTERS) ? (string) $request->query('filtro') : 'todas';
        $query = $user->notifications();
        match ($filter) {
            'nao-lidas' => $query->whereNull('read_at'),
            'status' => $query->where('data->kind', 'status'),
            'comentarios' => $query->where('data->kind', 'comment'),
            'daily-retro' => $query->where('data->kind', 'action'),
            default => null,
        };

        return view('account.notifications', [
            'user' => $user,
            'filters' => self::FILTERS,
            'filter' => $filter,
            'notifications' => $query->paginate(30)->withQueryString(),
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    /**
     * Sininho: contador de não lidas e as 10 mais recentes.
     */
    public function feed(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $items = $user->notifications()->limit(10)->get()->map(fn (DatabaseNotification $notification): array => [
            'id' => $notification->id,
            'title' => (string) ($notification->data['title'] ?? 'Aviso'),
            'kind' => (string) ($notification->data['kind'] ?? ''),
            'subject' => (string) (($notification->data['kind'] ?? '') === 'action' ? ($notification->data['description'] ?? '') : ($notification->data['item_name'] ?? '')),
            'from' => (string) ($notification->data['from'] ?? ''),
            'to' => (string) ($notification->data['to'] ?? ''),
            'text' => Str::limit((string) ($notification->data['text'] ?? $notification->data['context'] ?? ''), 140),
            'actor' => (string) ($notification->data['actor'] ?? ''),
            'ago' => $notification->created_at->locale('pt_BR')->diffForHumans(),
            'read' => $notification->read_at !== null,
            'openUrl' => route('notifications.open', $notification->id),
        ]);

        return response()->json(['unread' => $user->unreadNotifications()->count(), 'items' => $items]);
    }

    /**
     * Abre o aviso: marca como lido e leva ao card no Monday ou à tela da cerimônia.
     */
    public function open(Request $request, string $notification): RedirectResponse
    {
        $found = $this->find($request, $notification);
        $found->markAsRead();
        $url = (string) ($found->data['url'] ?? '');

        return str_starts_with($url, 'https://') || str_starts_with($url, url('/')) ? redirect()->away($url) : redirect()->route('notifications.index');
    }

    public function read(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        $this->find($request, $notification)->markAsRead();

        return $request->expectsJson() ? $this->counter($request) : back();
    }

    public function readAll(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->unreadNotifications()->update(['read_at' => now()]);

        return $request->expectsJson() ? $this->counter($request) : back()->with('status', 'Todas as notificações foram marcadas como lidas.');
    }

    private function find(Request $request, string $id): DatabaseNotification
    {
        /** @var User $user */
        $user = $request->user();

        return $user->notifications()->whereKey($id)->firstOrFail();
    }

    private function counter(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['unread' => $user->unreadNotifications()->count()]);
    }
}
