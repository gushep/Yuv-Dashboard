<?php

namespace App\Services;

use App\Models\MondayConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Pessoas ativas do Monday (id, nome e e-mail) para vincular cada usuário do Metrics à sua pessoa no Monday, no perfil e
 * na tela Usuários. Guardadas por uma hora; sem Monday configurado ou fora do ar, a lista vem vazia.
 */
class MondayPeopleCatalog
{
    public const CACHE_KEY = 'profile.monday-people';

    public function __construct(private MondayService $monday) {}

    /**
     * @return list<array{id: string, name: string, email: string}>
     */
    public function all(): array
    {
        return MetricsPeopleSettings::enabled() ? [] : $this->forProfileLink();
    }

    /** @return list<array{id: string, name: string, email: string}> */
    public function forProfileLink(): array
    {
        $connection = MondayConnection::current();
        if (blank($connection->token)) {
            return [];
        }
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $people = $this->monday->usersWithEmail((string) $connection->token);
        } catch (ConnectionException|RuntimeException $exception) {
            Log::warning('Falha ao listar as pessoas do Monday para o vínculo dos usuários.', ['error' => $exception->getMessage()]);

            return [];
        }
        Cache::put(self::CACHE_KEY, $people, now()->addHour());

        return $people;
    }

    /**
     * Nome da pessoa do Monday com o id informado, ou null quando ela não está na lista.
     */
    public function nameOf(string $mondayUserId): ?string
    {
        foreach ($this->all() as $person) {
            if ($person['id'] === $mondayUserId) {
                return $person['name'];
            }
        }

        return null;
    }
}
