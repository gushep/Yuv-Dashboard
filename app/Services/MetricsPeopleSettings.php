<?php

namespace App\Services;

use App\Models\MondayConnection;
use App\Models\User;
use App\Support\SprintRules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Resolve configurações legadas sem alterar a fonte nem descartar nomes ainda não vinculados. */
class MetricsPeopleSettings
{
    public static function enabled(): bool
    {
        return config('metrics.tasks_source', 'monday') === 'metrics';
    }

    /** @return list<array{id: string, name: string}> */
    public function people(): array
    {
        return User::query()->orderBy('name')->get(['id', 'name'])->map(fn (User $user): array => ['id' => (string) $user->id, 'name' => $user->name])->all();
    }

    /** @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function resolve(array $settings): array
    {
        $users = $this->users();
        $team = [];
        foreach ($settings['team'] ?? [] as $member) {
            $user = $this->member($member, $settings, $users);
            $team[] = [
                'id' => $user ? (string) $user->id : 'legacy-'.($member['id'] ?? ''),
                'name' => $user?->name ?? $member['name'], 'group' => $member['group'],
            ];
        }
        $aliases = $this->aliases($settings, $users);

        return [...$settings, 'team' => $team, 'excludedPeople' => array_map(fn (string $name): string => $aliases[SprintRules::normalize($name)] ?? $name, $settings['excludedPeople'] ?? [])];
    }

    /** @return array<string, int> */
    public function capacityOverrides(MondayConnection $connection): array
    {
        $overrides = $connection->capacity_overrides ?? [];
        $aliases = $this->aliases($connection->metric_settings ?? [], $this->users());
        foreach ($overrides as $key => $minutes) {
            [$sprint, $name] = array_pad(explode('|', (string) $key, 2), 2, '');
            $resolved = $aliases[SprintRules::normalize($name)] ?? null;
            if ($resolved !== null) {
                $resolvedKey = $sprint.'|'.$resolved;
                $overrides[$resolvedKey] ??= (int) $minutes;
                if ($resolvedKey !== $key) {
                    unset($overrides[$key]);
                }
            }
        }

        return $overrides;
    }

    /** Acrescenta o novo nome sem apagar a capacidade registrada com o anterior. */
    public function renamed(User $user, string $previousName): void
    {
        if (! self::enabled() || $previousName === $user->name) {
            return;
        }
        DB::transaction(function () use ($user, $previousName): void {
            $connection = MondayConnection::query()->lockForUpdate()->find(MondayConnection::current()->id);
            $overrides = $connection->capacity_overrides ?? [];
            foreach ($overrides as $key => $minutes) {
                [$sprint, $name] = array_pad(explode('|', (string) $key, 2), 2, '');
                if (SprintRules::normalize($name) === SprintRules::normalize($previousName)) {
                    $overrides[$sprint.'|'.$user->name] ??= (int) $minutes;
                }
            }
            $connection->update(['capacity_overrides' => $overrides]);
        });
    }

    /** @return Collection<int, User> */
    private function users(): Collection
    {
        return User::query()->get(['id', 'name', 'monday_user_id', 'monday_user_name']);
    }

    /** @param array<string, mixed> $member
     * @param  array<string, mixed>  $settings
     * @param  Collection<int, User>  $users
     */
    private function member(array $member, array $settings, Collection $users): ?User
    {
        $matches = ($settings['peopleSource'] ?? '') === 'metrics'
            ? $users->where('id', (int) ($member['id'] ?? 0))
            : $users->filter(fn (User $user): bool => filled($user->monday_user_id) && (string) $user->monday_user_id === (string) ($member['id'] ?? ''));
        if (($settings['peopleSource'] ?? '') === 'metrics') {
            return $matches->count() === 1 ? $matches->first() : null;
        }
        if ($matches->count() === 1) {
            return $matches->first();
        }
        $name = SprintRules::normalize((string) ($member['name'] ?? ''));
        $matches = $users->filter(fn (User $user): bool => $name !== '' && in_array($name, array_map(SprintRules::normalize(...), array_filter([$user->name, $user->monday_user_name])), true));

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** @param array<string, mixed> $settings
     * @param  Collection<int, User>  $users
     * @return array<string, string>
     */
    private function aliases(array $settings, Collection $users): array
    {
        $candidates = [];
        foreach ($users as $user) {
            foreach (array_filter([$user->name, $user->monday_user_name]) as $name) {
                $candidates[SprintRules::normalize($name)][$user->id] = $user->name;
            }
        }
        foreach ($settings['team'] ?? [] as $member) {
            if (($user = $this->member($member, $settings, $users)) !== null) {
                $candidates[SprintRules::normalize($member['name'])][$user->id] = $user->name;
            }
        }

        return array_map(fn (array $names): string => reset($names), array_filter($candidates, fn (array $names): bool => count($names) === 1));
    }
}
