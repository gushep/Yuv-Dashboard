<?php

namespace App\Services;

use App\Support\SprintRules;
use Closure;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class MondayService
{
    /**
     * Tipos de coluna que o detalhe do card altera. Os demais (espelho, fórmula, arquivo, controle de tempo, datas de
     * criação/atualização) são calculados pelo Monday ou têm caminho próprio (anexos vão pelos comentários).
     */
    public const EDITABLE_TYPES = ['status', 'dropdown', 'text', 'long_text', 'numbers', 'date', 'timeline', 'checkbox', 'people', 'board_relation', 'link', 'email'];

    public function query(string $token, string $query, array $variables = []): array
    {
        // Sem variáveis, o array vazio iria como lista ([]) e o Monday recusa com HTTP 400: elas precisam ser um objeto.
        $response = Http::timeout(45)
            ->withHeaders(['Authorization' => $token, 'API-Version' => '2026-07'])
            ->post('https://api.monday.com/v2', ['query' => $query, 'variables' => $variables === [] ? new \stdClass : $variables]);

        if (! $response->successful()) {
            $reason = $response->json('errors.0.message');
            throw new RuntimeException('Monday respondeu HTTP '.$response->status().($reason ? " ({$reason})" : '').'. Confira o token e as permissões.');
        }
        $body = $response->json();
        if (! empty($body['errors'])) {
            throw new RuntimeException('Monday: '.implode('; ', array_column($body['errors'], 'message')));
        }
        if (empty($body['data'])) {
            throw new RuntimeException('O Monday não retornou dados.');
        }

        return $body['data'];
    }

    public function board(string $token, string $boardId): array
    {
        $data = $this->query($token, 'query ($board: [ID!]!) { boards(ids: $board) { id name columns { id title type } } }', ['board' => [$boardId]]);

        return $data['boards'][0] ?? throw new RuntimeException('Quadro não encontrado ou sem permissão de leitura.');
    }

    /**
     * Colunas do quadro com as configurações (rótulos de status, quadros vinculados).
     *
     * @return list<array{id: string, title: string, type: string, settings_str: string}>
     */
    public function boardColumns(string $token, string $boardId): array
    {
        $data = $this->query($token, 'query ($board: [ID!]!) { boards(ids: $board) { columns { id title type settings_str } } }', ['board' => [$boardId]]);

        return $data['boards'][0]['columns'] ?? throw new RuntimeException('Quadro não encontrado ou sem permissão de leitura.');
    }

    public function boards(string $token): array
    {
        $boards = [];
        for ($page = 1; $page <= 20; $page++) {
            $data = $this->query($token, 'query ($page: Int!) { boards(limit: 100, page: $page) { id name } }', ['page' => $page]);
            $batch = $data['boards'] ?? [];
            foreach ($batch as $board) {
                $boards[] = ['id' => (string) $board['id'], 'name' => (string) $board['name']];
            }
            if (count($batch) < 100) {
                break;
            }
        }

        return $boards;
    }

    /**
     * Uma página do log de atividades do quadro, do evento mais recente para o mais antigo.
     *
     * @return list<array{id: string, event: string, user_id: ?string, created_at: string, data: string}>
     */
    public function activityLogs(string $token, string $boardId, ?string $from, string $to, int $page, int $limit): array
    {
        $query = 'query ($board: [ID!]!, $from: ISO8601DateTime, $to: ISO8601DateTime, $page: Int!, $limit: Int!) { boards(ids: $board) { activity_logs(from: $from, to: $to, page: $page, limit: $limit) { id event user_id created_at data } } }';
        $data = $this->query($token, $query, ['board' => [$boardId], 'from' => $from, 'to' => $to, 'page' => $page, 'limit' => $limit]);

        return $data['boards'][0]['activity_logs'] ?? throw new RuntimeException('Quadro não encontrado ou sem permissão de leitura.');
    }

    public function sync(string $token, string $boardId, array $map): array
    {
        $first = <<<'GRAPHQL'
query ($board: [ID!]!) {
  boards(ids: $board) {
    id name columns { id title settings_str }
    items_page(limit: 500) {
      cursor
      items { id name url created_at column_values { id text type ... on BoardRelationValue { display_value linked_item_ids } ... on TimeTrackingValue { duration } } }
    }
  }
}
GRAPHQL;
        $next = <<<'GRAPHQL'
query ($cursor: String!) {
  next_items_page(limit: 500, cursor: $cursor) {
    cursor
    items { id name url created_at column_values { id text type ... on BoardRelationValue { display_value linked_item_ids } ... on TimeTrackingValue { duration } } }
  }
}
GRAPHQL;

        $data = $this->query($token, $first, ['board' => [$boardId]]);
        $board = $data['boards'][0] ?? throw new RuntimeException('Quadro não encontrado ou sem permissão de leitura.');
        $items = [];
        $page = $board['items_page'] ?? null;
        for ($count = 0; $page !== null; $count++) {
            if ($count >= 100) {
                throw new RuntimeException('A consulta ultrapassou 100 páginas.');
            }
            array_push($items, ...($page['items'] ?? []));
            $cursor = $page['cursor'] ?? null;
            $page = $cursor ? ($this->query($token, $next, ['cursor' => $cursor])['next_items_page'] ?? null) : null;
        }
        $fieldByTitle = ['módulo' => 'Modulo', 'modulo' => 'Modulo', 'descrição' => 'Descricao', 'descricao' => 'Descricao', 'cliente' => 'Cliente'];
        foreach ($board['columns'] ?? [] as $column) {
            $field = $fieldByTitle[mb_strtolower(trim($column['title'] ?? ''))] ?? null;
            if ($field !== null) {
                $map[$field] ??= $column['id'];
            }
        }
        $converted = $this->convertItems($items, $map);
        try {
            $sprintBoard = $this->sprintDates($board, $token, (string) ($map['Sprint'] ?? ''));
        } catch (\Throwable) {
            $sprintBoard = ['dates' => [], 'items' => []];
        }

        return [
            'boardName' => $board['name'],
            'fetched' => count($items),
            ...$converted,
            'sprints' => $sprintBoard['dates'],
            'sprintItems' => $sprintBoard['items'],
            'labels' => $this->statusLabels($board['columns'] ?? []),
            // Rótulos da coluna Status na ordem e cor do Monday: colunas do Kanban da tela Tarefas.
            'statusOptions' => $this->statusOptions(collect($board['columns'] ?? [])->firstWhere('id', $map['Status'] ?? null) ?? []),
            // Rótulos da Prioridade: opções da alteração em massa da tela Tarefas.
            'priorityOptions' => $this->statusOptions(collect($board['columns'] ?? [])->firstWhere('id', $map['Prioridade'] ?? null) ?? []),
            'syncedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Texto de cada índice das colunas de status. Mudanças em lote no log do Monday trazem só o índice.
     *
     * @return array<string, array<string, string>>
     */
    private function statusLabels(array $columns): array
    {
        $labels = [];
        foreach ($columns as $column) {
            $settings = json_decode($column['settings_str'] ?? '', true);
            if (! is_array($settings['labels'] ?? null)) {
                continue;
            }
            foreach ($settings['labels'] as $index => $label) {
                $text = is_array($label) ? ($label['name'] ?? $label['label'] ?? null) : $label;
                $key = is_array($label) ? ($label['id'] ?? $index) : $index;
                if (is_string($text) && $text !== '') {
                    $labels[(string) $column['id']][(string) $key] = $text;
                }
            }
        }

        return $labels;
    }

    public function convertItems(array $items, array $map): array
    {
        $rows = [];
        $unassignedSupport = [];
        $backlog = [];
        $skipped = 0;

        foreach ($items as $item) {
            $sprintText = $this->text($item, $map['Sprint'] ?? null);
            preg_match_all('/\bSprint\s*(\d+)\b/iu', $sprintText, $matches);
            $numbers = array_map('intval', $matches[1]);
            if (! $numbers && preg_match('/^\s*(\d+)\s*$/', $sprintText, $matches)) {
                $numbers = [(int) $matches[1]];
            }
            if (! $numbers) {
                $skipped++;
                $type = $this->text($item, $map['Tipo'] ?? null);
                if (mb_strtolower(trim($type)) === 'suporte') {
                    $unassignedSupport[] = [
                        'Id' => (string) $item['id'], 'Url' => (string) ($item['url'] ?? ''),
                        'Nome' => (string) $item['name'],
                        'Responsavel' => $this->text($item, $map['Responsavel'] ?? null),
                        'Status' => $this->text($item, $map['Status'] ?? null),
                        'Prioridade' => $this->text($item, $map['Prioridade'] ?? null),
                        'Tipo' => $type, 'Sprint' => null,
                        'Cliente' => trim($this->text($item, $map['Cliente'] ?? null)),
                        ...$this->origin($item, $map),
                    ];
                } elseif (SprintRules::isNotStarted($status = $this->text($item, $map['Status'] ?? null))) {
                    // Backlog do quadro: sem sprint e ainda não iniciado. São os cards da planning poker.
                    $backlog[] = [
                        'Id' => (string) $item['id'], 'Url' => (string) ($item['url'] ?? ''),
                        'Nome' => (string) $item['name'],
                        'Responsavel' => $this->text($item, $map['Responsavel'] ?? null),
                        'Status' => $status,
                        'Prioridade' => $this->text($item, $map['Prioridade'] ?? null),
                        'Tipo' => $type, 'Sprint' => null,
                        'EstH' => $this->hours($item, $map['EstH'] ?? null),
                        'Cliente' => trim($this->text($item, $map['Cliente'] ?? null)),
                        ...$this->origin($item, $map),
                    ];
                }

                continue;
            }
            foreach (array_unique($numbers) as $sprint) {
                $rows[] = [
                    'Id' => (string) $item['id'], 'Url' => (string) ($item['url'] ?? ''),
                    'Nome' => (string) $item['name'],
                    'Responsavel' => $this->text($item, $map['Responsavel'] ?? null),
                    'Status' => $this->text($item, $map['Status'] ?? null),
                    'Prioridade' => $this->text($item, $map['Prioridade'] ?? null),
                    'Tipo' => $this->text($item, $map['Tipo'] ?? null),
                    'Sprint' => $sprint,
                    'Epico' => $this->text($item, $map['Epico'] ?? null),
                    'Planejada' => $this->text($item, $map['Planejada'] ?? null),
                    'Retrabalho' => $this->flag($this->text($item, $map['Retrabalho'] ?? null)),
                    'BugProducao' => $this->flag($this->text($item, $map['BugProducao'] ?? null)),
                    'ValorAgregado' => $this->flag($this->text($item, $map['ValorAgregado'] ?? null)),
                    'EstH' => $this->hours($item, $map['EstH'] ?? null),
                    'RealH' => $this->hours($item, $map['RealH'] ?? null),
                    'RemainingH' => $this->hours($item, $map['RemainingH'] ?? null),
                    'Impedimento' => $this->text($item, $map['Impedimento'] ?? null),
                    'Modulo' => $this->text($item, $map['Modulo'] ?? null),
                    'Descricao' => trim($this->text($item, $map['Descricao'] ?? null)),
                    'Cliente' => trim($this->text($item, $map['Cliente'] ?? null)),
                    ...$this->origin($item, $map),
                ];
            }
        }

        return compact('rows', 'unassignedSupport', 'backlog', 'skipped');
    }

    /**
     * Data de criação do card e os cards de outros quadros ligados a ele pelas colunas de relação (Conectar quadros),
     * para o MCP ligar Funil, Backlog e Tarefas. As relações com o quadro de sprints e com o de épicos não são vínculos
     * de demanda e ficam de fora.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $map
     * @return array{CriadoEm: ?string, Links: list<string>}
     */
    private function origin(array $item, array $map): array
    {
        $ignored = array_filter([$map['Sprint'] ?? null, $map['Epico'] ?? null]);
        $links = [];
        foreach ($item['column_values'] ?? [] as $value) {
            if (($value['type'] ?? '') === 'board_relation' && ! in_array($value['id'] ?? null, $ignored, true)) {
                array_push($links, ...array_map('strval', $value['linked_item_ids'] ?? []));
            }
        }

        return ['CriadoEm' => $item['created_at'] ?? null, 'Links' => array_values(array_unique($links))];
    }

    /** @return array<string, array{available: bool, comments: array}> */
    public function releaseComments(string $token, array $itemIds): array
    {
        $result = [];
        $query = 'query ($ids: [ID!]!, $page: Int!) { items(ids: $ids) { id updates(limit: 100, page: $page) { id text_body created_at creator { name } replies { id body created_at creator { name } } } } }';
        foreach (array_chunk($itemIds, 20) as $chunk) {
            $pending = $chunk;
            $comments = array_fill_keys($chunk, []);
            try {
                for ($page = 1; $pending !== []; $page++) {
                    if ($page > 100) {
                        throw new RuntimeException('Histórico de comentários ultrapassou o limite de leitura.');
                    }
                    $data = $this->query($token, $query, ['ids' => $pending, 'page' => $page]);
                    $next = [];
                    $returned = [];
                    foreach ($data['items'] ?? [] as $item) {
                        $id = (string) $item['id'];
                        $returned[] = $id;
                        if (! array_key_exists($id, $comments) || ! isset($item['updates'])) {
                            continue;
                        }
                        foreach ($item['updates'] as $update) {
                            $comments[$id][(string) $update['id']] = $update;
                        }
                        if (count($item['updates']) === 100) {
                            $next[] = $id;
                        } else {
                            $result[$id] = ['available' => true, 'comments' => array_values($comments[$id])];
                        }
                    }
                    foreach (array_diff($pending, $returned) as $missingId) {
                        $result[$missingId] = ['available' => false, 'comments' => []];
                    }
                    $pending = $next;
                }
            } catch (\Throwable) {
                foreach ($pending as $id) {
                    $result[$id] = ['available' => false, 'comments' => []];
                }
            }
        }

        return $result;
    }

    /**
     * Card completo como aparece no Monday: todas as colunas (inclusive vazias), subitens, comentários com respostas
     * e as opções da coluna de status. Só lê cards do quadro configurado.
     *
     * @return array{id: string, name: string, url: string, createdAt: ?string, updatedAt: ?string, creator: ?string,
     *     board: ?string, group: ?array{title: string, color: ?string}, statusColumnId: ?string,
     *     statusOptions: list<array{label: string, color: ?string}>,
     *     columns: list<array{id: string, title: string, type: string, text: string, color: ?string, files?: list<array<string, mixed>>}>,
     *     subitems: list<array{id: string, name: string, status: string, color: ?string, people: string}>,
     *     attachments: list<array{id: string, name: string, url: string, extension: string, size: int, image: bool}>,
     *     updates: list<array{id: string, author: string, createdAt: string, text: string, images: list<array<string, mixed>>, assets: list<array<string, mixed>>, replies: list<array<string, mixed>>}>}
     */
    public function itemDetails(string $token, array $boards, string $itemId, bool $allUpdates = false): array
    {
        $query = <<<'GRAPHQL'
query ($ids: [ID!]!) {
  items(ids: $ids) {
    id name url created_at updated_at
    creator { name }
    group { title color }
    board { id name columns { id title type settings_str } }
    assets { id name file_extension file_size public_url url }
    column_values {
      id text type value column { title }
      ... on StatusValue { label_style { color } }
      ... on BoardRelationValue { display_value linked_item_ids }
      ... on MirrorValue { display_value }
    }
    subitems { id name column_values { text type ... on StatusValue { label_style { color } } } }
    updates(limit: 100) {
      id body created_at creator { name }
      assets { id name file_extension file_size public_url url }
      replies { id body created_at creator { name } }
    }
  }
}
GRAPHQL;
        $item = $this->boardItem($token, array_keys($boards), $query, ['ids' => [$itemId]]);
        if ($allUpdates && count($item['updates'] ?? []) === 100) {
            $item['updates'] = $this->allItemUpdates($token, $itemId, $item['updates']);
        }
        $statusColumnId = $this->statusColumnId($item['board']['columns'] ?? [], $boards[(string) $item['board']['id']] ?? null);
        $assets = $this->itemAssets($token, $item);

        $boardColumns = collect($item['board']['columns'] ?? [])->keyBy('id');
        $columns = [];
        foreach ($item['column_values'] ?? [] as $value) {
            if (in_array($value['type'] ?? '', ['name', 'subtasks'], true)) {
                continue;
            }
            $text = trim((string) (! empty($value['display_value']) ? $value['display_value'] : ($value['text'] ?? '')));
            $type = (string) ($value['type'] ?? '');
            $editable = in_array($type, self::EDITABLE_TYPES, true);
            $columns[] = [
                'id' => (string) $value['id'],
                'title' => (string) ($value['column']['title'] ?? $value['id']),
                'type' => $type,
                'text' => $text,
                'color' => $value['label_style']['color'] ?? null,
                'editable' => $editable,
                ...($editable ? ['current' => $this->currentValue($type, $value, $text, $boardColumns->get($value['id']) ?? [])] : []),
                ...(in_array($type, ['status', 'dropdown'], true) ? ['options' => $this->labelOptions($boardColumns->get($value['id']) ?? [], $type)] : []),
                ...($type === 'file' ? ['files' => $this->assetsIn($text, $assets)] : []),
            ];
        }
        $comment = fn (array $entry): array => [
            'id' => (string) $entry['id'],
            'author' => (string) ($entry['creator']['name'] ?? 'Automação'),
            'createdAt' => (string) $entry['created_at'],
            'text' => $this->plainText((string) ($entry['body'] ?? '')),
            // Imagens coladas no corpo do comentário: o Monday as guarda como <img> no HTML.
            'images' => $this->assetsIn(implode(' ', $this->imageSources((string) ($entry['body'] ?? ''))), $assets),
        ];
        $hasStatusColumn = $statusColumnId && collect($columns)->contains('id', $statusColumnId);

        return [
            'id' => (string) $item['id'],
            'name' => (string) $item['name'],
            'url' => (string) ($item['url'] ?? ''),
            'createdAt' => $item['created_at'] ?? null,
            'updatedAt' => $item['updated_at'] ?? null,
            'creator' => $item['creator']['name'] ?? null,
            'board' => $item['board']['name'] ?? null,
            'group' => isset($item['group']['title']) ? ['title' => (string) $item['group']['title'], 'color' => $item['group']['color'] ?? null] : null,
            'statusColumnId' => $hasStatusColumn ? $statusColumnId : null,
            'statusOptions' => $hasStatusColumn ? $this->statusOptions(collect($item['board']['columns'] ?? [])->firstWhere('id', $statusColumnId) ?? []) : [],
            'columns' => $columns,
            'subitems' => array_map(function (array $subitem): array {
                $values = collect($subitem['column_values'] ?? []);
                $status = $values->firstWhere('type', 'status');

                return [
                    'id' => (string) $subitem['id'],
                    'name' => (string) $subitem['name'],
                    'status' => (string) ($status['text'] ?? ''),
                    'color' => $status['label_style']['color'] ?? null,
                    'people' => (string) ($values->firstWhere('type', 'people')['text'] ?? ''),
                ];
            }, $item['subitems'] ?? []),
            'attachments' => array_values($assets),
            'updates' => array_map(fn (array $update): array => [
                ...$comment($update),
                'assets' => array_values(array_filter(array_map(fn (array $asset): ?array => $assets[(string) $asset['id']] ?? null, $update['assets'] ?? []))),
                'replies' => array_map($comment, $update['replies'] ?? []),
            ], $item['updates'] ?? []),
        ];
    }

    /**
     * Completa a leitura dos comentários para consultoria e prevenção de Escopos V1 duplicados.
     *
     * @param  list<array<string, mixed>>  $updates
     * @return list<array<string, mixed>>
     */
    private function allItemUpdates(string $token, string $itemId, array $updates): array
    {
        $query = 'query ($ids: [ID!]!, $page: Int!) { items(ids: $ids) { updates(limit: 100, page: $page) { id body created_at creator { name } assets { id name file_extension file_size public_url url } replies { id body created_at creator { name } } } } }';
        for ($page = 2; $page <= 100; $page++) {
            $data = $this->query($token, $query, ['ids' => [$itemId], 'page' => $page]);
            $batch = $data['items'][0]['updates'] ?? null;
            if (! is_array($batch)) {
                throw new RuntimeException('Não foi possível ler todos os comentários do card.');
            }
            array_push($updates, ...$batch);
            if (count($batch) < 100) {
                return $updates;
            }
        }

        throw new RuntimeException('Histórico de comentários ultrapassou o limite de leitura.');
    }

    /**
     * Todos os arquivos do card (colunas de arquivo, anexos e imagens coladas nos comentários), por id.
     * O link é o público temporário do Monday (vale cerca de 1 hora), para abrir e exibir sem login no Monday.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, array{id: string, name: string, url: string, extension: string, size: int, image: bool}>
     */
    private function itemAssets(string $token, array $item): array
    {
        $raw = [...($item['assets'] ?? []), ...array_merge([], ...array_map(fn (array $update): array => $update['assets'] ?? [], $item['updates'] ?? []))];
        $bodies = collect($item['updates'] ?? [])->flatMap(fn (array $update): array => [$update['body'] ?? '', ...array_column($update['replies'] ?? [], 'body')]);
        $known = array_map(fn (array $asset): string => (string) $asset['id'], $raw);
        $missing = array_values(array_diff($this->assetIds($bodies->flatMap(fn (?string $body): array => $this->imageSources((string) $body))->implode(' ')), $known));
        if ($missing !== []) {
            try {
                $query = 'query ($ids: [ID!]!) { assets(ids: $ids) { id name file_extension file_size public_url url } }';
                array_push($raw, ...($this->query($token, $query, ['ids' => $missing])['assets'] ?? []));
            } catch (RuntimeException) {
                // Sem o link público, as imagens do corpo apenas não aparecem; o restante do card continua.
            }
        }

        $assets = [];
        foreach ($raw as $asset) {
            $extension = strtolower(ltrim((string) ($asset['file_extension'] ?? ''), '.'));
            $assets[(string) $asset['id']] = [
                'id' => (string) $asset['id'],
                'name' => (string) ($asset['name'] ?? 'arquivo'),
                'url' => (string) (($asset['public_url'] ?? '') ?: ($asset['url'] ?? '')),
                'extension' => $extension,
                'size' => (int) ($asset['file_size'] ?? 0),
                'image' => in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'], true),
            ];
        }

        return $assets;
    }

    /**
     * Endereços das imagens embutidas num comentário em HTML.
     *
     * @return list<string>
     */
    private function imageSources(string $html): array
    {
        preg_match_all('/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $matches);

        return $matches[1];
    }

    /**
     * Ids de arquivos do Monday citados em links (`.../resources/{id}/arquivo`).
     *
     * @return list<string>
     */
    private function assetIds(string $text): array
    {
        preg_match_all('#/resources/(\d+)/#', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * Arquivos conhecidos citados num texto (links de coluna de arquivo ou imagens de comentário).
     *
     * @param  array<string, array<string, mixed>>  $assets
     * @return list<array<string, mixed>>
     */
    private function assetsIn(string $text, array $assets): array
    {
        return array_values(array_filter(array_map(fn (string $id): ?array => $assets[$id] ?? null, $this->assetIds($text))));
    }

    /**
     * Nome de cada usuário do Monday pelo id.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function userNames(string $token, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $names = [];
        foreach ($this->query($token, 'query ($ids: [ID!]) { users(ids: $ids) { id name } }', ['ids' => $userIds])['users'] ?? [] as $user) {
            $names[(string) $user['id']] = (string) $user['name'];
        }

        return $names;
    }

    /**
     * Histórico de alterações do card (log de atividades do Monday), do mais recente para o mais antigo.
     * Comentários ficam de fora: já aparecem com o texto completo em itemDetails().
     *
     * @return list<array{id: string, event: string, author: string, createdAt: string, column: ?string, from: string, to: string}>
     */
    public function itemActivity(string $token, array $boardIds, string $itemId): array
    {
        // O card está num dos quadros permitidos (Tarefas ou Roadmap); nos demais, o log volta vazio.
        $query = 'query ($board: [ID!]!, $items: [ID!]) { boards(ids: $board) { activity_logs(item_ids: $items, limit: 100) { id event user_id created_at data } } }';
        $logs = collect($this->query($token, $query, ['board' => array_values($boardIds), 'items' => [$itemId]])['boards'] ?? [])
            ->flatMap(fn (array $board): array => $board['activity_logs'] ?? [])->sortByDesc('created_at')->values()->all();
        $logs = array_values(array_filter($logs, fn (array $log): bool => ! in_array($log['event'] ?? '', ['create_update', 'edit_update', 'delete_update', 'create_reply'], true)));

        $decoded = array_map(fn (array $log): array => json_decode($log['data'] ?? '', true) ?: [], $logs);
        $userIds = collect($logs)->pluck('user_id')->merge(collect($decoded)->flatMap(fn (array $data): array => [
            ...$this->personIds($data['value'] ?? null), ...$this->personIds($data['previous_value'] ?? null),
        ]))->filter()->map(fn (mixed $id): string => (string) $id)->unique()->values()->all();
        $names = $this->userNames($token, $userIds);

        $activity = [];
        foreach ($logs as $index => $log) {
            $data = $decoded[$index];
            $activity[] = [
                'id' => (string) $log['id'],
                'event' => (string) $log['event'],
                'author' => $names[(string) ($log['user_id'] ?? '')] ?? 'Automação',
                // created_at do log vem em unidades de 100 ns desde a época Unix.
                'createdAt' => Carbon::createFromTimestampUTC(((int) $log['created_at']) / 10_000_000)->toIso8601String(),
                'column' => $data['column_title'] ?? null,
                'from' => $this->activityValue($data['previous_value'] ?? null, $names),
                'to' => $this->activityValue($data['value'] ?? ($data['name'] ?? null), $names),
            ];
        }

        return $activity;
    }

    /**
     * Troca o status do card pelo rótulo informado, que precisa existir na coluna de status do quadro.
     */
    public function changeStatus(string $token, array $boards, string $itemId, string $label): void
    {
        $query = 'query ($ids: [ID!]!) { items(ids: $ids) { id board { id columns { id title type settings_str } } } }';
        $item = $this->boardItem($token, array_keys($boards), $query, ['ids' => [$itemId]]);
        $boardId = (string) $item['board']['id'];
        $statusColumnId = $this->statusColumnId($item['board']['columns'] ?? [], $boards[$boardId] ?? null)
            ?? throw new RuntimeException('Este quadro não tem coluna de status.');
        $labels = array_column($this->statusOptions(collect($item['board']['columns'] ?? [])->firstWhere('id', $statusColumnId) ?? []), 'label');
        if (! in_array($label, $labels, true)) {
            throw new RuntimeException('Status inválido para este quadro.');
        }
        $mutation = 'mutation ($board: ID!, $item: ID!, $column: String!, $value: String!) { change_simple_column_value(board_id: $board, item_id: $item, column_id: $column, value: $value) { id } }';
        $this->query($token, $mutation, ['board' => $boardId, 'item' => $itemId, 'column' => $statusColumnId, 'value' => $label]);
    }

    /**
     * Altera um campo do card (ou o nome, com $columnId "name") pelo detalhe do card. O valor chega no formato do editor
     * de cada tipo e vai para o Monday no formato da coluna; vazio limpa o campo.
     */
    public function changeItemColumn(string $token, array $boards, string $itemId, string $columnId, mixed $value): void
    {
        $this->changeItemColumns($token, $boards, $itemId, [$columnId => $value]);
    }

    /**
     * Altera vários campos do card (e o nome, com a chave "name") numa única alteração no Monday. Cada chave é o id ou
     * o título da coluna; os valores seguem o formato do editor de cada tipo e vazio limpa o campo. Um valor inválido
     * recusa a alteração inteira antes de chamar o Monday.
     *
     * @param  array<string, mixed>  $values
     * @return list<string> nomes dos campos alterados
     */
    public function changeItemColumns(string $token, array $boards, string $itemId, array $values): array
    {
        $query = 'query ($ids: [ID!]!) { items(ids: $ids) { id board { id columns { id title type settings_str } } } }';
        $item = $this->boardItem($token, array_keys($boards), $query, ['ids' => [$itemId]]);
        ['values' => $payload, 'titles' => $titles] = $this->columnValues($item['board']['columns'] ?? [], $values, true);
        $mutation = 'mutation ($board: ID!, $item: ID!, $values: JSON!) { change_multiple_column_values(board_id: $board, item_id: $item, column_values: $values) { id } }';
        $this->query($token, $mutation, [
            'board' => (string) $item['board']['id'], 'item' => $itemId,
            'values' => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        return $titles;
    }

    /**
     * Cria um card no quadro com os campos informados (chave: id ou título da coluna, no formato do editor). Os padrões
     * (chave: id da coluna) só valem para as colunas que não vieram nos campos; um padrão pode ser uma função que
     * recebe a coluna e devolve o valor (ex.: o rótulo de "não planejado" do quadro).
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $defaults
     * @return array{id: string, url: string, defaults: list<string>}
     */
    public function createItem(string $token, string $boardId, string $name, array $values, array $defaults = []): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new RuntimeException('Informe um nome de até 255 caracteres.');
        }
        $columns = $this->boardColumns($token, $boardId);
        ['values' => $payload] = $this->columnValues($columns, $values, false);
        $applied = [];
        foreach ($defaults as $columnId => $default) {
            $column = collect($columns)->firstWhere('id', (string) $columnId);
            if ($column === null || array_key_exists((string) $columnId, $payload)) {
                continue;
            }
            $payload[(string) $columnId] = $this->columnPayload($column, $default instanceof Closure ? $default($column) : $default);
            $applied[] = (string) $column['title'];
        }
        $mutation = 'mutation ($board: ID!, $name: String!, $values: JSON!) { create_item(board_id: $board, item_name: $name, column_values: $values) { id url } }';
        $created = $this->query($token, $mutation, [
            'board' => $boardId, 'name' => $name, 'values' => json_encode((object) $payload, JSON_UNESCAPED_UNICODE),
        ])['create_item'] ?? null;
        if (empty($created['id'])) {
            throw new RuntimeException('O Monday não confirmou a criação do card.');
        }

        return ['id' => (string) $created['id'], 'url' => (string) ($created['url'] ?? ''), 'defaults' => $applied];
    }

    /**
     * Arquiva o card no Monday (ele pode ser restaurado pelo arquivo do quadro).
     *
     * @return array{id: string, name: string}
     */
    public function archiveItem(string $token, array $boards, string $itemId): array
    {
        $item = $this->boardItem($token, array_keys($boards), 'query ($ids: [ID!]!) { items(ids: $ids) { id name board { id } } }', ['ids' => [$itemId]]);
        $archived = $this->query($token, 'mutation ($item: ID!) { archive_item(item_id: $item) { id } }', ['item' => $itemId])['archive_item'] ?? null;
        if ((string) ($archived['id'] ?? '') !== $itemId) {
            throw new RuntimeException('O Monday não confirmou o arquivamento do card.');
        }

        return ['id' => $itemId, 'name' => (string) ($item['name'] ?? '')];
    }

    /**
     * Quadro de um card com as colunas, para saber quais campos ele aceita.
     *
     * @return array{id: string, name: string, columns: list<array<string, mixed>>}
     */
    public function itemBoard(string $token, array $boards, string $itemId): array
    {
        $item = $this->boardItem($token, array_keys($boards), 'query ($ids: [ID!]!) { items(ids: $ids) { id board { id name columns { id title type settings_str } } } }', ['ids' => [$itemId]]);

        return ['id' => (string) $item['board']['id'], 'name' => (string) ($item['board']['name'] ?? ''), 'columns' => $item['board']['columns'] ?? []];
    }

    /**
     * Campos editáveis entre as colunas informadas, com as opções de cada um: rótulos (status e dropdown), pessoas
     * ativas da conta (pessoas) e itens do quadro ligado (Conectar quadros, como Sprint e Épico).
     *
     * @param  list<array<string, mixed>>  $columns
     * @return list<array{id: string, title: string, type: string, options?: list<mixed>}>
     */
    public function editableColumns(string $token, array $columns): array
    {
        $people = null;
        $editable = [];
        foreach ($columns as $column) {
            $type = (string) ($column['type'] ?? '');
            if (! in_array($type, self::EDITABLE_TYPES, true)) {
                continue;
            }
            $options = match ($type) {
                'status', 'dropdown' => array_column($this->labelOptions($column, $type), 'label'),
                'people' => $people ??= $this->activeUsers($token),
                'board_relation' => $this->relationOptions($token, $column),
                default => null,
            };
            $editable[] = ['id' => (string) $column['id'], 'title' => (string) $column['title'], 'type' => $type, ...($options === null ? [] : ['options' => $options])];
        }

        return $editable;
    }

    /**
     * Valores no formato do Monday para os campos informados (chave: id ou título da coluna; "name" é o nome do card
     * quando $acceptsName).
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, mixed>  $values
     * @return array{values: array<string, mixed>, titles: list<string>}
     */
    private function columnValues(array $columns, array $values, bool $acceptsName): array
    {
        $payload = $titles = [];
        foreach ($values as $key => $value) {
            $key = trim((string) $key);
            if ($acceptsName && $key === 'name') {
                $name = is_string($value) ? trim($value) : '';
                if ($name === '' || mb_strlen($name) > 255) {
                    throw new RuntimeException('Informe um nome de até 255 caracteres.');
                }
                $payload['name'] = $name;
                $titles[] = 'Nome';

                continue;
            }
            $column = collect($columns)->firstWhere('id', $key)
                ?? collect($columns)->first(fn (array $column): bool => $this->normalizedTitle((string) ($column['title'] ?? '')) === $this->normalizedTitle($key))
                ?? throw new RuntimeException("Coluna não encontrada neste quadro: {$key}.");
            $payload[(string) $column['id']] = $this->columnPayload($column, $value);
            $titles[] = (string) $column['title'];
        }

        return ['values' => $payload, 'titles' => $titles];
    }

    /**
     * Usuários ativos da conta (sem convidados), em ordem alfabética.
     *
     * @return list<array{id: string, name: string}>
     */
    public function activeUsers(string $token): array
    {
        $users = $this->query($token, 'query { users(kind: non_guests, limit: 1000) { id name enabled } }')['users'] ?? [];
        $options = array_map(fn (array $user): array => ['id' => (string) $user['id'], 'name' => (string) $user['name']],
            array_filter($users, fn (array $user): bool => ($user['enabled'] ?? true) !== false));
        usort($options, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return array_values($options);
    }

    /**
     * Opções de um campo de Pessoas (usuários da conta) ou de Conectar quadros (itens dos quadros ligados, ex.: Sprints
     * e Épicos), carregadas só quando o campo é editado.
     *
     * @return list<array{id: string, name: string}>
     */
    public function columnOptions(string $token, array $boards, string $itemId, string $columnId): array
    {
        $query = 'query ($ids: [ID!]!) { items(ids: $ids) { id board { id columns { id title type settings_str } } } }';
        $item = $this->boardItem($token, array_keys($boards), $query, ['ids' => [$itemId]]);
        $column = collect($item['board']['columns'] ?? [])->firstWhere('id', $columnId)
            ?? throw new RuntimeException('Coluna não encontrada neste quadro.');
        if ($column['type'] === 'people') {
            return $this->activeUsers($token);
        }
        if ($column['type'] === 'board_relation') {
            return $this->relationOptions($token, $column);
        }

        throw new RuntimeException('Este campo não tem lista de opções.');
    }

    /**
     * Itens dos quadros ligados a uma coluna Conectar quadros (ex.: as sprints do cronograma).
     *
     * @param  array<string, mixed>  $column
     * @return list<array{id: string, name: string}>
     */
    private function relationOptions(string $token, array $column): array
    {
        $settings = json_decode((string) ($column['settings_str'] ?? ''), true) ?: [];
        $boardIds = array_values(array_unique(array_map('strval', $settings['boardIds'] ?? (isset($settings['boardId']) ? [$settings['boardId']] : []))));
        if ($boardIds === []) {
            return [];
        }
        $linked = $this->query($token, 'query ($ids: [ID!]!) { boards(ids: $ids) { items_page(limit: 500) { items { id name } } } }', ['ids' => $boardIds])['boards'] ?? [];

        return array_map(fn (array $entry): array => ['id' => (string) $entry['id'], 'name' => (string) $entry['name']],
            array_merge(...array_map(fn (array $board): array => $board['items_page']['items'] ?? [], $linked)));
    }

    /**
     * Valor atual de um campo editável, no formato do editor: rótulos, ids de pessoas e de itens ligados, datas, etc.
     *
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $column
     */
    private function currentValue(string $type, array $value, string $text, array $column): mixed
    {
        $raw = json_decode((string) ($value['value'] ?? ''), true);
        $raw = is_array($raw) ? $raw : [];

        return match ($type) {
            'dropdown' => array_values(array_filter(array_map(function (mixed $id) use ($column): ?string {
                foreach (json_decode((string) ($column['settings_str'] ?? ''), true)['labels'] ?? [] as $label) {
                    if ((string) ($label['id'] ?? '') === (string) $id) {
                        return (string) $label['name'];
                    }
                }

                return null;
            }, $raw['ids'] ?? []))),
            'people' => array_values(array_map(fn (array $person): string => (string) $person['id'],
                array_filter($raw['personsAndTeams'] ?? [], fn (mixed $person): bool => is_array($person) && ($person['kind'] ?? 'person') === 'person'))),
            // O "value" de Conectar quadros vem vazio na API atual; os itens ligados ficam em linked_item_ids.
            'board_relation' => array_values(array_map('strval', $value['linked_item_ids']
                ?? array_map(fn (array $link): mixed => $link['linkedPulseId'], array_filter($raw['linkedPulseIds'] ?? [], 'is_array')))),
            'date' => (string) ($raw['date'] ?? ''),
            'timeline' => ['from' => (string) ($raw['from'] ?? ''), 'to' => (string) ($raw['to'] ?? '')],
            'checkbox' => filter_var($raw['checked'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'link' => ['url' => (string) ($raw['url'] ?? ''), 'text' => (string) ($raw['text'] ?? '')],
            'email' => (string) ($raw['email'] ?? $text),
            default => $text,
        };
    }

    /**
     * Rótulos de uma coluna de status (na ordem do Monday) ou de dropdown.
     *
     * @param  array<string, mixed>  $column
     * @return list<array{label: string, color: ?string}>
     */
    private function labelOptions(array $column, string $type): array
    {
        if ($type === 'status') {
            return $this->statusOptions($column);
        }

        return array_map(fn (array $label): array => ['label' => (string) $label['name'], 'color' => null],
            array_values(array_filter(json_decode((string) ($column['settings_str'] ?? ''), true)['labels'] ?? [], fn (mixed $label): bool => is_array($label) && isset($label['name']))));
    }

    /**
     * Valor no formato que o Monday espera para o tipo da coluna, conferindo o que chega do editor. Vazio vira null (limpa).
     *
     * @param  array<string, mixed>  $column
     */
    private function columnPayload(array $column, mixed $value): mixed
    {
        $type = (string) ($column['type'] ?? '');
        $title = (string) ($column['title'] ?? 'campo');
        if (! in_array($type, self::EDITABLE_TYPES, true)) {
            throw new RuntimeException("O campo {$title} é calculado pelo Monday e não pode ser alterado pelo dashboard.");
        }
        $text = is_scalar($value) ? trim((string) $value) : '';
        $list = is_array($value) ? array_values(array_filter(array_map(fn (mixed $entry): string => is_scalar($entry) ? trim((string) $entry) : '', $value), 'strlen')) : [];
        $invalid = fn (string $reason): RuntimeException => new RuntimeException("{$title}: {$reason}");

        switch ($type) {
            case 'status':
                if ($text === '') {
                    return null;
                }
                if (! in_array($text, array_column($this->statusOptions($column), 'label'), true)) {
                    throw $invalid('opção inexistente neste quadro.');
                }

                return ['label' => $text];
            case 'dropdown':
                $labels = array_column($this->labelOptions($column, 'dropdown'), 'label');
                if (array_diff($list, $labels) !== []) {
                    throw $invalid('opção inexistente neste quadro.');
                }

                return $list === [] ? null : ['labels' => $list];
            case 'text':
                if (mb_strlen($text) > 2000) {
                    throw $invalid('use no máximo 2.000 caracteres.');
                }

                return $text === '' ? null : $text;
            case 'long_text':
                $long = is_string($value) ? trim($value) : '';
                if (mb_strlen($long) > 20000) {
                    throw $invalid('use no máximo 20.000 caracteres.');
                }

                return $long === '' ? null : ['text' => $long];
            case 'numbers':
                $number = str_replace(',', '.', $text);
                if ($number !== '' && ! is_numeric($number)) {
                    throw $invalid('informe um número.');
                }

                return $number === '' ? null : $number;
            case 'date':
                if ($text !== '' && ! $this->isDate($text)) {
                    throw $invalid('informe uma data válida.');
                }

                return $text === '' ? null : ['date' => $text];
            case 'timeline':
                $from = is_array($value) ? trim((string) ($value['from'] ?? '')) : '';
                $to = is_array($value) ? trim((string) ($value['to'] ?? '')) : '';
                if ($from === '' && $to === '') {
                    return null;
                }
                if (! $this->isDate($from) || ! $this->isDate($to) || $from > $to) {
                    throw $invalid('informe o início e o fim, com o fim depois do início.');
                }

                return ['from' => $from, 'to' => $to];
            case 'checkbox':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? ['checked' => 'true'] : null;
            case 'people':
            case 'board_relation':
                if (array_filter($list, fn (string $id): bool => ! ctype_digit($id)) !== []) {
                    throw $invalid('seleção inválida.');
                }
                if ($list === []) {
                    return null;
                }

                return $type === 'people'
                    ? ['personsAndTeams' => array_map(fn (string $id): array => ['id' => (int) $id, 'kind' => 'person'], $list)]
                    : ['item_ids' => array_map('intval', $list)];
            case 'link':
                $url = is_array($value) ? trim((string) ($value['url'] ?? '')) : '';
                if ($url === '') {
                    return null;
                }
                if (! preg_match('#^https?://\S+$#i', $url)) {
                    throw $invalid('informe um link começando com http:// ou https://.');
                }

                return ['url' => $url, 'text' => trim((string) ($value['text'] ?? '')) ?: $url];
            default:
                if ($text !== '' && ! filter_var($text, FILTER_VALIDATE_EMAIL)) {
                    throw $invalid('informe um e-mail válido.');
                }

                return $text === '' ? null : ['email' => $text, 'text' => $text];
        }
    }

    private function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Aplica o mesmo valor de Status, Prioridade ou Cliente a vários cards (alteração em massa da tela Tarefas).
     * Cada quadro resolve a própria coluna; um card que falha não impede os demais.
     *
     * @param  array<string, array<string, string>>  $boards  quadro => colunas mapeadas nas Configurações (sem mapeamento: reconhecida pelo título)
     * @param  list<string>  $itemIds
     * @return array{updated: list<string>, failed: array<string, string>}
     */
    public function changeItemsField(string $token, array $boards, array $itemIds, string $field, string $value): array
    {
        $failed = [];
        $changes = [];
        $byBoard = [];
        $query = 'query ($ids: [ID!]!) { items(ids: $ids, limit: 100) { id board { id columns { id title type settings_str } } } }';
        foreach (array_chunk($itemIds, 100) as $chunk) {
            $found = collect($this->query($token, $query, ['ids' => $chunk])['items'] ?? [])->keyBy(fn (array $item): string => (string) $item['id']);
            foreach ($chunk as $itemId) {
                $boardId = (string) ($found[$itemId]['board']['id'] ?? '');
                if (! array_key_exists($boardId, $boards)) {
                    $failed[$itemId] = 'Card não encontrado no quadro configurado.';

                    continue;
                }
                $byBoard[$boardId] ??= $found[$itemId]['board']['columns'] ?? [];
                $changes[$itemId] = $boardId;
            }
        }

        $targets = [];
        foreach ($byBoard as $boardId => $columns) {
            try {
                $targets[$boardId] = $this->fieldChange($columns, $boards[$boardId], $field, $value);
            } catch (RuntimeException $exception) {
                // Chaves numéricas viram inteiros no PHP; os valores de $changes continuam texto.
                foreach (array_keys($changes, (string) $boardId, true) as $itemId) {
                    $failed[(string) $itemId] = $exception->getMessage();
                    unset($changes[$itemId]);
                }
            }
        }

        $updated = [];
        foreach (array_chunk($changes, 25, true) as $chunk) {
            try {
                $this->changeColumnValues($token, $chunk, $targets);
                array_push($updated, ...array_map('strval', array_keys($chunk)));
            } catch (RuntimeException) {
                // Com um card recusado o lote inteiro falha; refeito um a um, só o card com problema fica de fora.
                foreach ($chunk as $itemId => $boardId) {
                    try {
                        $this->changeColumnValues($token, [$itemId => $boardId], $targets);
                        $updated[] = (string) $itemId;
                    } catch (RuntimeException $exception) {
                        $failed[(string) $itemId] = $exception->getMessage();
                    }
                }
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    /**
     * Coluna do quadro que guarda o campo e o valor no formato que o Monday espera para o tipo dela.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, string>  $mapped
     * @return array{column: string, value: string}
     */
    private function fieldChange(array $columns, array $mapped, string $field, string $value): array
    {
        $titles = ['Prioridade' => ['prioridade', 'impacto', 'priority', 'severidade'], 'Cliente' => ['cliente']][$field] ?? [];
        $columnId = $field === 'Status' ? $this->statusColumnId($columns, $mapped['Status'] ?? null) : ($mapped[$field] ?? null);
        $column = $columnId !== null
            ? collect($columns)->firstWhere('id', $columnId)
            : collect($columns)->first(fn (array $column): bool => in_array($this->normalizedTitle((string) ($column['title'] ?? '')), $titles, true));
        if ($column === null) {
            throw new RuntimeException("Este quadro não tem a coluna {$field}.");
        }

        $type = (string) ($column['type'] ?? '');
        $labels = match ($type) {
            'status' => array_column($this->statusOptions($column), 'label'),
            'dropdown' => array_column(json_decode($column['settings_str'] ?? '', true)['labels'] ?? [], 'name'),
            default => null,
        };
        if ($labels !== null && ! in_array($value, $labels, true)) {
            throw new RuntimeException("Valor inválido para {$field} neste quadro.");
        }

        return ['column' => (string) $column['id'], 'value' => json_encode(match ($type) {
            'status' => ['label' => $value],
            'dropdown' => ['labels' => [$value]],
            'long_text' => ['text' => $value],
            'text' => $value,
            default => throw new RuntimeException("A coluna {$field} deste quadro não pode ser alterada pelo dashboard."),
        }, JSON_UNESCAPED_UNICODE)];
    }

    /**
     * Grava várias colunas numa só chamada ao Monday, uma mutação com apelido por card.
     *
     * @param  array<string, string>  $items  card => quadro
     * @param  array<string, array{column: string, value: string}>  $targets  quadro => coluna e valor
     */
    private function changeColumnValues(string $token, array $items, array $targets): void
    {
        $declarations = [];
        $mutations = [];
        $variables = [];
        foreach (array_keys($items) as $index => $itemId) {
            $target = $targets[$items[$itemId]];
            $declarations[] = "\$b{$index}: ID!, \$i{$index}: ID!, \$c{$index}: String!, \$v{$index}: JSON!";
            $mutations[] = "m{$index}: change_column_value(board_id: \$b{$index}, item_id: \$i{$index}, column_id: \$c{$index}, value: \$v{$index}) { id }";
            $variables += ["b{$index}" => $items[$itemId], "i{$index}" => (string) $itemId, "c{$index}" => $target['column'], "v{$index}" => $target['value']];
        }
        $this->query($token, 'mutation ('.implode(', ', $declarations).') { '.implode(' ', $mutations).' }', $variables);
    }

    /**
     * Publica um comentário no card. O Monday registra o dono do token como autor, por isso o texto leva quem enviou pelo dashboard.
     * Os anexos seguem depois, um por requisição (attachFile), para cada envio caber no limite de upload do servidor.
     */
    public function postComment(string $token, array $boardIds, string $itemId, string $text, string $author): string
    {
        $paragraphs = $text === '' ? '<p>Evidências anexadas.</p>' : '<p>'.nl2br(e($text), false).'</p>';

        return $this->postHtmlComment($token, $boardIds, $itemId, $paragraphs, $author);
    }

    /**
     * Publica no card um comentário já em HTML (negrito, quebras e emojis), montado pelo próprio app com os textos
     * escapados. Assina com quem enviou pelo dashboard, como o postComment.
     */
    public function postHtmlComment(string $token, array $boardIds, string $itemId, string $html, string $author): string
    {
        $this->boardItem($token, $boardIds, 'query ($ids: [ID!]!) { items(ids: $ids) { id board { id } } }', ['ids' => [$itemId]]);
        $body = $html.'<p><em>Enviado por '.e($author).' pelo Yuv Sprint Metrics</em></p>';
        $update = $this->query($token, 'mutation ($item: ID!, $body: String!) { create_update(item_id: $item, body: $body) { id } }', ['item' => $itemId, 'body' => $body]);
        $updateId = (string) ($update['create_update']['id'] ?? '');
        if (! ctype_digit($updateId)) {
            throw new RuntimeException('O Monday não confirmou a criação do comentário.');
        }

        return $updateId;
    }

    /**
     * Anexa um arquivo a um comentário do card. O comentário precisa ser desse card e o card, do quadro configurado.
     */
    public function attachFile(string $token, array $boardIds, string $itemId, string $updateId, UploadedFile $file): void
    {
        $query = 'query ($ids: [ID!]!, $updates: [ID!]) { items(ids: $ids) { id board { id } } updates(ids: $updates) { id item_id } }';
        $data = $this->query($token, $query, ['ids' => [$itemId], 'updates' => [$updateId]]);
        if (! in_array((string) ($data['items'][0]['board']['id'] ?? ''), array_map('strval', $boardIds), true)) {
            throw new RuntimeException('Card não encontrado no quadro configurado.');
        }
        if ((string) ($data['updates'][0]['item_id'] ?? '') !== $itemId) {
            throw new RuntimeException('Comentário não encontrado neste card.');
        }

        $response = Http::timeout(120)
            ->withHeaders(['Authorization' => $token, 'API-Version' => '2026-07'])
            ->attach('variables[file]', fopen($file->getRealPath(), 'r'), $file->getClientOriginalName())
            ->post('https://api.monday.com/v2/file', ['query' => 'mutation ($file: File!) { add_file_to_update(update_id: '.$updateId.', file: $file) { id } }']);
        if (! $response->successful() || ! empty($response->json('errors')) || empty($response->json('data.add_file_to_update.id'))) {
            throw new RuntimeException('Monday recusou o arquivo: '.($response->json('errors.0.message') ?? $response->json('error_message') ?? 'HTTP '.$response->status()).'.');
        }
    }

    /**
     * Anexa um arquivo numa coluna de arquivos do card. O card precisa ser do quadro informado.
     */
    public function attachFileToColumn(string $token, string $boardId, string $itemId, string $columnId, UploadedFile $file): void
    {
        $this->boardItem($token, [$boardId], 'query ($ids: [ID!]!) { items(ids: $ids) { id board { id } } }', ['ids' => [$itemId]]);
        $response = Http::timeout(120)
            ->withHeaders(['Authorization' => $token, 'API-Version' => '2026-07'])
            ->attach('variables[file]', fopen($file->getRealPath(), 'r'), $file->getClientOriginalName())
            ->post('https://api.monday.com/v2/file', [
                'query' => 'mutation ($file: File!) { add_file_to_column(item_id: '.$itemId.', column_id: '.json_encode($columnId).', file: $file) { id } }',
            ]);
        if (! $response->successful() || ! empty($response->json('errors')) || empty($response->json('data.add_file_to_column.id'))) {
            throw new RuntimeException('Monday recusou o arquivo: '.($response->json('errors.0.message') ?? $response->json('error_message') ?? 'HTTP '.$response->status()).'.');
        }
    }

    /**
     * Card buscado pela consulta informada, recusando cards de outros quadros que o token também enxerga.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function boardItem(string $token, array $boardIds, string $query, array $variables): array
    {
        $item = $this->query($token, $query, $variables)['items'][0] ?? null;
        if ($item === null || ! in_array((string) ($item['board']['id'] ?? ''), array_map('strval', $boardIds), true)) {
            throw new RuntimeException('Card não encontrado no quadro configurado.');
        }

        return $item;
    }

    /**
     * Coluna de status do quadro: a mapeada nas Configurações (quadro de Tarefas) ou, sem mapeamento
     * (quadro do Roadmap), a coluna de status chamada "Status".
     *
     * @param  list<array<string, mixed>>  $columns
     */
    private function statusColumnId(array $columns, ?string $mapped): ?string
    {
        if ($mapped !== null && $mapped !== '') {
            return $mapped;
        }
        $column = collect($columns)->first(fn (array $column): bool => ($column['type'] ?? '') === 'status' && $this->normalizedTitle((string) ($column['title'] ?? '')) === 'status');

        return $column ? (string) $column['id'] : null;
    }

    private function normalizedTitle(string $title): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', Str::ascii($title))));
    }

    /**
     * Itens de um quadro das abas Roadmap e Backlog da tela Tarefas (ex.: Funil de Demandas, Product Backlog),
     * com as colunas reconhecidas pelo título, sem mapeamento manual. Mesmo formato de linha das tarefas onde
     * os campos coincidem; `titles` guarda o nome real de cada coluna no quadro (ex.: Prioridade = "Severidade").
     *
     * @return array{boardName: string, rows: list<array<string, mixed>>, statusOptions: list<array{label: string, color: ?string}>, priorityOptions: list<array{label: string, color: ?string}>, fields: list<string>, titles: array<string, string>, syncedAt: string}
     */
    public function boardTab(string $token, string $boardId): array
    {
        $items = 'items { id name url created_at group { title } column_values { id text type ... on BoardRelationValue { display_value linked_item_ids } ... on MirrorValue { display_value } } }';
        $data = $this->query($token, 'query ($board: [ID!]!) { boards(ids: $board) { name columns { id title type settings_str } items_page(limit: 500) { cursor '.$items.' } } }', ['board' => [$boardId]]);
        $board = $data['boards'][0] ?? throw new RuntimeException('Quadro não encontrado ou sem permissão de leitura.');
        $all = $board['items_page']['items'] ?? [];
        for ($cursor = $board['items_page']['cursor'] ?? null, $page = 1; $cursor && $page < 20; $page++) {
            $next = $this->query($token, 'query ($cursor: String!) { next_items_page(limit: 500, cursor: $cursor) { cursor '.$items.' } }', ['cursor' => $cursor])['next_items_page'] ?? [];
            array_push($all, ...($next['items'] ?? []));
            $cursor = $next['cursor'] ?? null;
        }

        $byTitle = [
            'status' => 'Status', 'impacto' => 'Prioridade', 'prioridade' => 'Prioridade', 'priority' => 'Prioridade', 'severidade' => 'Prioridade',
            'tipo' => 'Tipo', 'origem' => 'Origem', 'modulo' => 'Modulo', 'esforco' => 'Esforco', 'cliente' => 'Cliente',
            'estimativa (h)' => 'EstH', 'estimativa' => 'EstH', 'nome solicitante' => 'Solicitante', 'solicitante' => 'Solicitante',
            'data do registro' => 'DataRegistro',
        ];
        $map = [];
        $titles = [];
        foreach ($board['columns'] ?? [] as $column) {
            $field = $byTitle[$this->normalizedTitle((string) $column['title'])] ?? (($column['type'] ?? '') === 'people' ? 'Responsavel' : null);
            if ($field !== null && ! isset($map[$field]) && ($field !== 'Status' || $column['type'] === 'status')) {
                $map[$field] = (string) $column['id'];
                $titles[$field] = (string) $column['title'];
            }
        }

        $rows = array_map(fn (array $item): array => [
            'Id' => (string) $item['id'], 'Url' => (string) ($item['url'] ?? ''), 'Nome' => (string) $item['name'],
            'Grupo' => (string) ($item['group']['title'] ?? ''), 'CriadoEm' => $item['created_at'] ?? null,
            'Status' => $this->text($item, $map['Status'] ?? null),
            'Prioridade' => $this->text($item, $map['Prioridade'] ?? null),
            'Tipo' => $this->text($item, $map['Tipo'] ?? null),
            'Origem' => $this->text($item, $map['Origem'] ?? null),
            'Modulo' => $this->text($item, $map['Modulo'] ?? null),
            'Esforco' => $this->text($item, $map['Esforco'] ?? null),
            'Cliente' => trim($this->text($item, $map['Cliente'] ?? null)),
            'EstH' => $this->hours($item, $map['EstH'] ?? null),
            'Solicitante' => trim($this->text($item, $map['Solicitante'] ?? null)),
            'DataRegistro' => $this->text($item, $map['DataRegistro'] ?? null),
            'Responsavel' => $this->text($item, $map['Responsavel'] ?? null),
            'Links' => $this->origin($item, [])['Links'],
        ], $all);

        return [
            'boardName' => (string) $board['name'],
            'rows' => $rows,
            'statusOptions' => $this->statusOptions(collect($board['columns'] ?? [])->firstWhere('id', $map['Status'] ?? null) ?? []),
            'priorityOptions' => $this->statusOptions(collect($board['columns'] ?? [])->firstWhere('id', $map['Prioridade'] ?? null) ?? []),
            'fields' => array_keys($map),
            'titles' => $titles,
            'syncedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Rótulos da coluna de status na ordem do Monday. Aceita o formato antigo (índice => texto) e o de lista.
     *
     * @param  array{settings_str?: string}  $column
     * @return list<array{label: string, color: ?string}>
     */
    public function statusOptions(array $column): array
    {
        $settings = json_decode($column['settings_str'] ?? '', true);
        $options = [];
        foreach (is_array($settings['labels'] ?? null) ? $settings['labels'] : [] as $index => $label) {
            $text = is_array($label) ? ($label['name'] ?? $label['label'] ?? null) : $label;
            $key = (string) (is_array($label) ? ($label['id'] ?? $index) : $index);
            if (! is_string($text) || trim($text) === '' || in_array((int) $key, $settings['deactivated_labels'] ?? [], true)) {
                continue;
            }
            $color = is_array($label) ? ($label['color'] ?? null) : ($settings['labels_colors'][$key]['color'] ?? null);
            $options[$key] = ['label' => $text, 'color' => is_string($color) && str_starts_with($color, '#') ? $color : null];
        }
        $positions = $settings['labels_positions_v2'] ?? [];
        uksort($options, fn (string $a, string $b): int => ($positions[$a] ?? (int) $a) <=> ($positions[$b] ?? (int) $b));

        return array_values($options);
    }

    /**
     * IDs de pessoas citadas num valor de coluna do log de atividades.
     *
     * @return list<string>
     */
    private function personIds(mixed $value): array
    {
        return is_array($value) ? array_map(fn (array $person): string => (string) $person['id'], array_filter($value['personsAndTeams'] ?? [], 'is_array')) : [];
    }

    /**
     * Valor legível de uma coluna no log de atividades (status, pessoas, números, datas, textos, vínculos).
     *
     * @param  array<string, string>  $names
     */
    private function activityValue(mixed $value, array $names): string
    {
        if (! is_array($value)) {
            return is_scalar($value) ? trim((string) $value) : '';
        }
        if (isset($value['label']['text'])) {
            return (string) $value['label']['text'];
        }
        if (isset($value['personsAndTeams'])) {
            return implode(', ', array_map(fn (string $id): string => $names[$id] ?? 'Equipe', $this->personIds($value)));
        }
        if (isset($value['linkedPulseIds'])) {
            $count = count($value['linkedPulseIds']);

            return $count === 1 ? '1 item vinculado' : "{$count} itens vinculados";
        }
        if (isset($value['from'], $value['to'])) {
            return "{$value['from']} → {$value['to']}";
        }
        if (isset($value['duration'])) {
            return round((float) $value['duration'] / 3600, 2).'h';
        }
        if (isset($value['checked'])) {
            return filter_var($value['checked'], FILTER_VALIDATE_BOOLEAN) ? 'Marcado' : 'Desmarcado';
        }
        foreach (['text', 'value', 'date', 'name', 'url'] as $key) {
            if (isset($value[$key]) && is_scalar($value[$key])) {
                return trim((string) $value[$key].(isset($value['time']) && $key === 'date' ? ' '.$value['time'] : ''));
            }
        }

        return '';
    }

    /**
     * Comentários do Monday vêm em HTML; o dashboard mostra só o texto, preservando as quebras de linha.
     */
    private function plainText(string $html): string
    {
        $text = preg_replace(['/<br\s*\/?>/i', '/<\/(p|div|li|h\d|tr)>/i', '/<li[^>]*>/i'], ["\n", "\n", '• '], $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\u{00A0}", ' ', $text)));
    }

    /**
     * Comentários mais recentes do quadro, do mais novo para o mais antigo, para avisar os envolvidos.
     *
     * @return list<array{id: string, item_id: string, creator_id: ?string, body: string, mentions: list<string>, created_at: string}>
     */
    public function boardUpdates(string $token, string $boardId, int $limit = 100): array
    {
        $data = $this->query($token, 'query ($board: [ID!], $limit: Int) { boards(ids: $board) { updates(limit: $limit) { id item_id creator_id body text_body created_at } } }', ['board' => [$boardId], 'limit' => $limit]);

        return array_values(array_map(fn (array $update): array => [
            'id' => (string) $update['id'],
            'item_id' => (string) ($update['item_id'] ?? ''),
            'creator_id' => isset($update['creator_id']) ? (string) $update['creator_id'] : null,
            'body' => (string) ($update['text_body'] ?? ''),
            'mentions' => $this->mentions((string) ($update['body'] ?? '')),
            'created_at' => (string) $update['created_at'],
        ], array_filter($data['boards'][0]['updates'] ?? [], fn (array $update): bool => filled($update['item_id'] ?? null))));
    }

    /**
     * Pessoas marcadas (@) num comentário: o HTML do Monday traz o id de cada uma no link da menção.
     *
     * @return list<string>
     */
    public function mentions(string $html): array
    {
        preg_match_all('/data-mention-type="User"[^>]*data-mention-id="(\d+)"|data-mention-id="(\d+)"[^>]*data-mention-type="User"|class="[^"]*user_mention[^"]*"[^>]*href="[^"]*\/users\/(\d+)/i', $html, $matches);

        return array_values(array_unique(array_filter([...$matches[1], ...$matches[2], ...$matches[3]])));
    }

    /**
     * Quem está envolvido em cada card: os inscritos (o Monday inscreve o responsável, quem criou e quem comentou) e o
     * criador.
     *
     * @param  list<string>  $itemIds
     * @return array<string, list<string>> ids das pessoas do Monday por card
     */
    public function itemsInvolvement(string $token, array $itemIds): array
    {
        $involved = [];
        foreach (array_chunk(array_values(array_unique($itemIds)), 100) as $chunk) {
            $items = $this->query($token, 'query ($ids: [ID!]) { items(ids: $ids, limit: 100) { id creator_id subscribers { id } } }', ['ids' => $chunk])['items'] ?? [];
            foreach ($items as $item) {
                $people = array_map(fn (array $subscriber): string => (string) $subscriber['id'], $item['subscribers'] ?? []);
                if (filled($item['creator_id'] ?? null)) {
                    $people[] = (string) $item['creator_id'];
                }
                $involved[(string) $item['id']] = array_values(array_unique($people));
            }
        }

        return $involved;
    }

    /**
     * Pessoas ativas da conta com o e-mail, para vincular o usuário do Metrics à pessoa do Monday.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    public function usersWithEmail(string $token): array
    {
        $users = $this->query($token, 'query { users(kind: non_guests, limit: 1000) { id name email enabled } }')['users'] ?? [];
        $people = array_map(fn (array $user): array => ['id' => (string) $user['id'], 'name' => (string) $user['name'], 'email' => mb_strtolower((string) ($user['email'] ?? ''))],
            array_filter($users, fn (array $user): bool => ($user['enabled'] ?? true) !== false));
        usort($people, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return array_values($people);
    }

    public function hours(array $item, ?string $columnId): ?float
    {
        $value = $this->column($item, $columnId);
        if ($value === null) {
            return null;
        }
        if (($value['type'] ?? '') === 'time_tracking' && isset($value['duration'])) {
            return round((float) $value['duration'] / 3600, 5);
        }
        $text = trim(str_replace(',', '.', (string) ($value['text'] ?? '')));
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d+)\s*h\s*(\d{1,2})?\s*m?$/i', $text, $matches)) {
            if ((int) ($matches[2] ?? 0) >= 60) {
                return null;
            }

            return (float) $matches[1] + (float) ($matches[2] ?? 0) / 60;
        }
        if (preg_match('/^(\d{1,2})\s*m$/i', $text, $matches)) {
            return (float) $matches[1] / 60;
        }
        if (preg_match('/^(\d+):(\d{2})$/', $text, $matches) && (int) $matches[2] < 60) {
            return (float) $matches[1] + (float) $matches[2] / 60;
        }

        return is_numeric($text) ? (float) $text : null;
    }

    private function column(array $item, ?string $columnId): ?array
    {
        if (! $columnId) {
            return null;
        }
        foreach ($item['column_values'] ?? [] as $column) {
            if (($column['id'] ?? null) === $columnId) {
                return $column;
            }
        }

        return null;
    }

    private function text(array $item, ?string $columnId): string
    {
        $value = $this->column($item, $columnId);

        return (string) (($value['type'] ?? '') === 'board_relation' && ! empty($value['display_value'])
            ? $value['display_value'] : ($value['text'] ?? ''));
    }

    private function flag(string $value): int
    {
        return (int) (bool) preg_match('/^(v|x|sim|yes|true|1|checked)$/i', trim($value));
    }

    /**
     * Datas de cada sprint e o número da sprint de cada item do quadro de sprints (usado para ler o log de atividades).
     * `completed` vem da caixa "Concluído?" do cronograma (a sprint fechada no Monday), que libera a retrospectiva.
     *
     * @return array{dates: list<array{number: int, name: string, start: string, end: string, source: string, completed: bool}>, items: array<string, int>}
     */
    private function sprintDates(array $taskBoard, string $token, string $sprintColumnId): array
    {
        $column = collect($taskBoard['columns'] ?? [])->firstWhere('id', $sprintColumnId);
        $settings = json_decode($column['settings_str'] ?? '{}', true);
        $boardId = $settings['boardIds'][0] ?? null;
        if (! $boardId) {
            return ['dates' => [], 'items' => []];
        }
        $query = 'query ($board: [ID!]!) { boards(ids: $board) { items_page(limit: 500) { items { id name column_values { id type ... on TimelineValue { from to } ... on CheckboxValue { checked } } } } } }';
        $data = $this->query($token, $query, ['board' => [(string) $boardId]]);
        $dates = [];
        $sprintItems = [];
        foreach ($data['boards'][0]['items_page']['items'] ?? [] as $item) {
            if (! preg_match('/\bSprint\s*(\d+)\b/iu', $item['name'], $matches)) {
                continue;
            }
            $sprintItems[(string) $item['id']] = (int) $matches[1];
            $values = collect($item['column_values'] ?? []);
            $timeline = $values->first(fn (array $value): bool => ($value['type'] ?? '') === 'timeline' && ! empty($value['from']) && ! empty($value['to']));
            if ($timeline !== null) {
                $completion = $values->first(fn (array $value): bool => ($value['type'] ?? '') === 'checkbox' && ($value['id'] ?? '') === 'sprint_completion');
                $dates[] = [
                    'number' => (int) $matches[1], 'name' => $item['name'],
                    'start' => substr($timeline['from'], 0, 10), 'end' => substr($timeline['to'], 0, 10),
                    'source' => 'Cronograma do sprint no Monday',
                    'completed' => (bool) ($completion['checked'] ?? false),
                ];
            }
        }

        return ['dates' => $dates, 'items' => $sprintItems];
    }
}
