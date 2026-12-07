<?php

namespace App\Services\MondayImport;

use App\Services\MondayService;
use Closure;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Leituras do Monday usadas pela importação das tasks: só consultas (nenhuma mutation). Cada chamada é repetida com
 * espera crescente quando o Monday recusa por limite de uso (HTTP 429, orçamento de complexidade) ou falha temporária.
 */
class MondayImportClient
{
    public const MAX_ATTEMPTS = 5;

    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 500;

    private const ITEMS_PER_QUERY = 25;

    private const ITEM_FIELDS = 'id name created_at updated_at creator_id column_values { id type text value ... on BoardRelationValue { linked_item_ids display_value } }';

    private const ENTRY_FIELDS = 'id body created_at creator_id creator { id name }';

    private const ASSET_FIELDS = 'id name file_extension file_size public_url uploaded_by { id }';

    public function __construct(private MondayService $monday) {}

    /**
     * Colunas do quadro com as configurações (rótulos de status, quadros ligados pelas relações).
     *
     * @return list<array{id: string, title: string, type: string, settings_str: string}>
     */
    public function columns(string $token, string $boardId): array
    {
        return $this->attempt(fn (): array => $this->monday->boardColumns($token, $boardId));
    }

    /**
     * Situação de cada quadro no Monday (active, archived ou deleted), inclusive os excluídos.
     *
     * @param  list<string>  $boardIds
     * @return array<string, string>
     */
    public function boardStates(string $token, array $boardIds): array
    {
        $data = $this->query($token, 'query ($boards: [ID!]!) { boards(ids: $boards, state: all) { id state } }', ['boards' => $boardIds]);

        return collect($data['boards'] ?? [])->mapWithKeys(fn (array $board): array => [(string) $board['id'] => (string) $board['state']])->all();
    }

    /**
     * Itens do quadro, página a página (cursor do Monday). Com `$since`, só os atualizados a partir da data.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function itemPages(string $token, string $boardId, ?Carbon $since = null): Generator
    {
        $filter = $since ? ', query_params: {rules: [{column_id: "__last_updated__", compare_value: ["EXACT", "'.$since->format('Y-m-d').'"], operator: greater_than_or_equals}]}' : '';
        $first = 'query ($board: [ID!]!) { boards(ids: $board) { items_page(limit: '.self::PAGE_SIZE.$filter.') { cursor items { '.self::ITEM_FIELDS.' } } } }';
        $next = 'query ($cursor: String!) { next_items_page(limit: '.self::PAGE_SIZE.', cursor: $cursor) { cursor items { '.self::ITEM_FIELDS.' } } }';

        $data = $this->query($token, $first, ['board' => [$boardId]]);
        $page = $data['boards'][0]['items_page'] ?? throw new RuntimeException("Quadro {$boardId} não encontrado ou sem permissão de leitura.");
        for ($count = 1; ; $count++) {
            yield array_values($page['items'] ?? []);
            $cursor = $page['cursor'] ?? null;
            if (! $cursor) {
                return;
            }
            if ($count >= self::MAX_PAGES) {
                throw new RuntimeException("O quadro {$boardId} ultrapassou ".self::MAX_PAGES.' páginas.');
            }
            $page = $this->query($token, $next, ['cursor' => $cursor])['next_items_page'] ?? [];
        }
    }

    /**
     * Todos os comentários de cada card, com as respostas.
     *
     * @param  list<string>  $itemIds
     * @return Generator<string, list<array<string, mixed>>> comentários por id do card
     */
    public function updates(string $token, array $itemIds): Generator
    {
        $query = 'query ($ids: [ID!]!, $page: Int!) { items(ids: $ids, limit: '.self::ITEMS_PER_QUERY.') { id updates(limit: 100, page: $page) { '.self::ENTRY_FIELDS.' replies { '.self::ENTRY_FIELDS.' } } } }';
        foreach (array_chunk($itemIds, self::ITEMS_PER_QUERY) as $chunk) {
            $collected = array_fill_keys($chunk, []);
            $pending = $chunk;
            for ($page = 1; $pending !== []; $page++) {
                if ($page > self::MAX_PAGES) {
                    throw new RuntimeException('Os comentários ultrapassaram o limite de leitura.');
                }
                $next = [];
                foreach ($this->query($token, $query, ['ids' => $pending, 'page' => $page])['items'] ?? [] as $item) {
                    $id = (string) $item['id'];
                    $collected[$id] ??= [];
                    array_push($collected[$id], ...($item['updates'] ?? []));
                    if (count($item['updates'] ?? []) === 100) {
                        $next[] = $id;
                    }
                }
                $pending = $next;
            }
            foreach ($collected as $itemId => $updates) {
                yield (string) $itemId => $updates;
            }
        }
    }

    /**
     * Arquivos de cada card e o comentário a que cada um pertence (pelos 100 comentários mais recentes). O link
     * público vale cerca de uma hora, por isso é lido logo antes do download.
     *
     * @param  list<string>  $itemIds
     * @return Generator<string, array{assets: list<array<string, mixed>>, updateOf: array<string, string>}>
     */
    public function assets(string $token, array $itemIds): Generator
    {
        $query = 'query ($ids: [ID!]!) { items(ids: $ids, limit: '.self::ITEMS_PER_QUERY.') { id assets { '.self::ASSET_FIELDS.' } updates(limit: 100) { id assets { id } } } }';
        foreach (array_chunk($itemIds, self::ITEMS_PER_QUERY) as $chunk) {
            foreach ($this->query($token, $query, ['ids' => $chunk])['items'] ?? [] as $item) {
                $updateOf = [];
                foreach ($item['updates'] ?? [] as $update) {
                    foreach ($update['assets'] ?? [] as $asset) {
                        $updateOf[(string) $asset['id']] = (string) $update['id'];
                    }
                }
                yield (string) $item['id'] => ['assets' => array_values($item['assets'] ?? []), 'updateOf' => $updateOf];
            }
        }
    }

    /**
     * Situação de cada card no Monday: active, archived ou deleted. O items_page dos quadros só lista os ativos; a
     * consulta por id (com exclude_nonactive: false) devolve também os arquivados e apagados. Card que não volta na
     * resposta foi apagado de vez ou está fora do alcance do token.
     *
     * @param  list<string>  $itemIds
     * @return array<string, string> situação por id do card
     */
    public function itemStates(string $token, array $itemIds): array
    {
        $query = 'query ($ids: [ID!]!) { items(ids: $ids, limit: '.self::PAGE_SIZE.', exclude_nonactive: false) { id state updated_at } }';
        $states = [];
        foreach (array_chunk($itemIds, self::PAGE_SIZE) as $chunk) {
            foreach ($this->query($token, $query, ['ids' => $chunk])['items'] ?? [] as $item) {
                $states[(string) $item['id']] = (string) ($item['state'] ?? 'active');
            }
        }

        return $states;
    }

    /**
     * Pessoas da conta (inclusive convidados e desativadas), para dar nome aos ids dos cards e do log.
     *
     * @return array<string, string> nome por id do Monday
     */
    public function users(string $token): array
    {
        $names = [];
        for ($page = 1; $page <= 20; $page++) {
            $batch = $this->query($token, 'query ($page: Int!) { users(limit: 500, page: $page) { id name } }', ['page' => $page])['users'] ?? [];
            foreach ($batch as $user) {
                $names[(string) $user['id']] = (string) $user['name'];
            }
            if (count($batch) < 500) {
                break;
            }
        }

        return $names;
    }

    /**
     * Uma página do log de atividades do quadro.
     *
     * @return list<array{id: string, event: string, user_id: ?string, created_at: string, data: string}>
     */
    public function activityLogs(string $token, string $boardId, ?string $from, string $to, int $page, int $limit): array
    {
        return $this->attempt(fn (): array => $this->monday->activityLogs($token, $boardId, $from, $to, $page, $limit));
    }

    /**
     * Baixa um arquivo pelo link público.
     *
     * @return array{bytes: string, mime: ?string}|null
     */
    public function download(string $url): ?array
    {
        return $this->attempt(function () use ($url): ?array {
            $response = Http::timeout(120)->get($url);
            if ($response->serverError() || $response->status() === 429) {
                throw new RuntimeException('Download respondeu HTTP '.$response->status());
            }
            if (! $response->successful()) {
                return null;
            }
            $mime = trim(explode(';', (string) $response->header('Content-Type'))[0]);

            return ['bytes' => $response->body(), 'mime' => $mime !== '' ? $mime : null];
        });
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function query(string $token, string $query, array $variables): array
    {
        return $this->attempt(fn (): array => $this->monday->query($token, $query, $variables));
    }

    /**
     * Repete a chamada enquanto o Monday recusar por limite de uso ou falha temporária. Espera o tempo pedido pelo
     * Monday ("reset in N seconds") ou, sem ele, 2, 4, 8... segundos.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function attempt(Closure $call): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $call();
            } catch (ConnectionException|RuntimeException $exception) {
                if ($attempt >= self::MAX_ATTEMPTS || ! self::isRetryable($exception)) {
                    throw $exception;
                }
                Sleep::for(self::waitSeconds($exception, $attempt))->seconds();
            }
        }
    }

    private static function isRetryable(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || (bool) preg_match('/HTTP (429|5\d\d)|complexity|rate.?limit|too many|minute limit|timed? ?out/i', $exception->getMessage());
    }

    private static function waitSeconds(Throwable $exception, int $attempt): int
    {
        if (preg_match('/(\d+)\s*seconds?/i', $exception->getMessage(), $matches)) {
            return min(60, max(1, (int) $matches[1]));
        }

        return min(60, 2 ** $attempt);
    }
}
