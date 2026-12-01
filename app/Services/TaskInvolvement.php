<?php

namespace App\Services;

use App\Models\DailyAction;
use App\Models\MondayActivityEvent;
use App\Models\MondayItemComment;
use App\Models\RetrospectiveAction;
use App\Models\User;

/**
 * Quem está envolvido em cada task: todo mundo que já interagiu com ela. No Monday, os inscritos do card, quem criou,
 * quem mudou qualquer coisa nele (log de atividades copiado), quem comentou e quem foi marcado num comentário. No
 * Metrics, quem comentou por ele e quem é responsável, abriu ou fechou uma ação da Daily ou da Retro ligada ao card.
 *
 * @phpstan-type Involved array{monday: list<string>, users: list<int>}
 */
class TaskInvolvement
{
    public function __construct(private MondayService $monday) {}

    /**
     * @param  list<string>  $itemIds
     * @return array<string, Involved> por id do card
     */
    public function resolve(string $token, array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('strval', $itemIds))));
        if ($itemIds === []) {
            return [];
        }
        $monday = array_fill_keys($itemIds, []);
        $users = array_fill_keys($itemIds, []);

        foreach ($this->monday->itemsInvolvement($token, $itemIds) as $itemId => $people) {
            array_push($monday[$itemId], ...$people);
        }
        MondayActivityEvent::query()->whereIn('item_id', $itemIds)->whereNotNull('user_id')->distinct()->get(['item_id', 'user_id'])
            ->each(function (MondayActivityEvent $event) use (&$monday): void {
                $monday[(string) $event->item_id][] = (string) $event->user_id;
            });

        $usersByName = User::query()->get(['id', 'name'])->mapWithKeys(fn (User $user): array => [User::nameKey((string) $user->name) => (int) $user->getKey()]);
        MondayItemComment::query()->whereIn('item_id', $itemIds)->get(['item_id', 'creator_id', 'author_name', 'mentions'])
            ->each(function (MondayItemComment $comment) use (&$monday, &$users, $usersByName): void {
                $itemId = (string) $comment->item_id;
                if ($comment->creator_id !== null) {
                    $monday[$itemId][] = (string) $comment->creator_id;
                } elseif (filled($comment->author_name) && isset($usersByName[User::nameKey((string) $comment->author_name)])) {
                    $users[$itemId][] = $usersByName[User::nameKey((string) $comment->author_name)];
                }
                array_push($monday[$itemId], ...array_map('strval', $comment->mentions ?? []));
            });

        DailyAction::query()->whereIn('item_id', $itemIds)->get(['item_id', 'responsible_id', 'opened_by', 'closed_by'])
            ->each(function (DailyAction $action) use (&$users): void {
                array_push($users[(string) $action->item_id], ...array_filter([$action->responsible_id, $action->opened_by, $action->closed_by]));
            });
        RetrospectiveAction::query()->whereIn('item_id', $itemIds)->get(['item_id', 'responsible_id', 'closed_by'])
            ->each(function (RetrospectiveAction $action) use (&$users): void {
                array_push($users[(string) $action->item_id], ...array_filter([$action->responsible_id, $action->closed_by]));
            });

        $involved = [];
        foreach ($itemIds as $itemId) {
            $involved[$itemId] = [
                'monday' => array_values(array_unique(array_filter($monday[$itemId]))),
                'users' => array_values(array_unique(array_map('intval', $users[$itemId]))),
            ];
        }

        return $involved;
    }

    /**
     * @param  Involved|array{}  $involved
     */
    public static function involves(array $involved, User $user): bool
    {
        return in_array((int) $user->getKey(), $involved['users'] ?? [], true)
            || (filled($user->monday_user_id) && in_array((string) $user->monday_user_id, $involved['monday'] ?? [], true));
    }
}
