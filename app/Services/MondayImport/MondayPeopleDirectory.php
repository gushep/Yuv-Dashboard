<?php

namespace App\Services\MondayImport;

use App\Models\User;

/**
 * Casa as pessoas do Monday com os usuários do Metrics: primeiro pelo vínculo do perfil (monday_user_id), depois pelo
 * nome. Os atores especiais do log (-4 robô de automação, -6 formulário/integração) não são pessoas.
 */
class MondayPeopleDirectory
{
    /** Ids de ator do log de atividades que não correspondem a pessoas. */
    public const SYSTEM_ACTORS = ['-4', '-6'];

    /** @var array<string, int> */
    private array $byMondayId;

    /** @var array<string, int> */
    private array $byName;

    /**
     * @param  array<string, string>  $names  nome por id do Monday
     */
    public function __construct(private array $names)
    {
        $users = User::query()->get(['id', 'name', 'monday_user_id']);
        $this->byMondayId = $users->filter(fn (User $user): bool => filled($user->monday_user_id))
            ->mapWithKeys(fn (User $user): array => [(string) $user->monday_user_id => (int) $user->getKey()])->all();
        $this->byName = $users->mapWithKeys(fn (User $user): array => [User::nameKey((string) $user->name) => (int) $user->getKey()])->all();
    }

    public function name(?string $mondayId): ?string
    {
        return $mondayId === null ? null : ($this->names[$mondayId] ?? null);
    }

    /** Usuário do Metrics de uma pessoa do Monday; nulo para atores do sistema e pessoas sem conta no Metrics. */
    public function userId(?string $mondayId): ?int
    {
        if ($mondayId === null || $mondayId === '' || in_array($mondayId, self::SYSTEM_ACTORS, true)) {
            return null;
        }

        return $this->byMondayId[$mondayId] ?? $this->userIdByName($this->name($mondayId));
    }

    public function userIdByName(?string $name): ?int
    {
        return blank($name) ? null : ($this->byName[User::nameKey((string) $name)] ?? null);
    }
}
