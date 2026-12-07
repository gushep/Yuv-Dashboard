<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OwnTaskChangeReader;
use App\Services\TaskChangeReader;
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
            // Task própria (task_id) abre o modal pelo taskId (ou pelo link /tarefas?task=ID); o itemId é o id do card do Monday.
            'itemId' => ($notification->data['source'] ?? '') === 'task' && ! isset($notification->data['task_id']) ? (string) ($notification->data['item_id'] ?? '') : '',
            'taskId' => isset($notification->data['task_id']) ? (int) $notification->data['task_id'] : null,
            'openUrl' => route('notifications.open', $notification->id),
            'readUrl' => route('notifications.read', $notification->id),
            'unreadUrl' => route('notifications.unread', $notification->id),
        ]);

        return response()->json(['unread' => $user->unreadNotifications()->count(), 'items' => $items]);
    }

    /**
     * Abre o aviso: marca como lido e leva ao detalhe do card no próprio Metrics (modal de tarefas) ou à tela da
     * cerimônia. Nunca leva ao Monday, nem os avisos antigos que guardaram o link de lá.
     */
    public function open(Request $request, string $notification): RedirectResponse
    {
        $found = $this->find($request, $notification);
        $found->markAsRead();

        return redirect()->to($this->target($found));
    }

    public function read(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        $this->find($request, $notification)->markAsRead();

        return $request->expectsJson() ? $this->counter($request) : back();
    }

    public function unread(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        $this->find($request, $notification)->markAsUnread();

        return $request->expectsJson() ? $this->counter($request) : back();
    }

    /**
     * Para onde o aviso leva: o card (link direto que abre o modal de tarefas) ou a tela da cerimônia, sempre no Metrics.
     */
    private function target(DatabaseNotification $notification): string
    {
        $itemId = (string) ($notification->data['item_id'] ?? '');
        $taskId = (int) ($notification->data['task_id'] ?? 0);
        if (($notification->data['source'] ?? '') === 'task' && $taskId > 0) {
            return OwnTaskChangeReader::taskLink($taskId);
        }
        if (($notification->data['source'] ?? '') === 'task' && preg_match('/^\d{1,20}$/', $itemId)) {
            return TaskChangeReader::itemLink($itemId);
        }
        $url = (string) ($notification->data['url'] ?? '');

        return str_starts_with($url, url('/')) ? $url : route('notifications.index');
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
