<?php

namespace App\Services\MondayImport;

use App\Services\MondayService;
use App\TaskBoard;
use Illuminate\Support\Str;

/**
 * Converte um card do Monday nos campos da task. No quadro de Tarefas vale o mapeamento de colunas das Configurações
 * (column_map); o que não estiver mapeado, e os quadros Funil e Backlog, são reconhecidos pelo título da coluna, como
 * nas abas Roadmap e Backlog. As colunas de relação viram sprint, épico ou demanda conforme o quadro que ligam.
 *
 * @phpstan-type MappedItem array{
 *     attributes: array<string, mixed>,
 *     people: list<string>,
 *     sprintLinks: list<string>,
 *     sprintNumbers: list<int>,
 *     epicLinks: list<string>,
 *     demandLinks: list<string>,
 *     createdAt: ?string,
 *     creatorId: ?string
 * }
 */
class MondayItemMapper
{
    /** Chaves do column_map (Configurações) e o campo da task correspondente. */
    private const COLUMN_MAP = [
        'Status' => 'status', 'Tipo' => 'type', 'Prioridade' => 'priority', 'Planejada' => 'planned',
        'EstH' => 'estimate_hours', 'RealH' => 'real_hours', 'RemainingH' => 'remaining_hours',
        'Impedimento' => 'impediment', 'Modulo' => 'module', 'BugProducao' => 'production_bug', 'Retrabalho' => 'rework',
        'ValorAgregado' => 'new_feature', 'Cliente' => 'client', 'Descricao' => 'description', 'Responsavel' => 'people',
        'Sprint' => 'sprint', 'Epico' => 'epic',
    ];

    /** Título normalizado da coluna e o campo da task. */
    private const TITLES = [
        'status' => 'status', 'tipo' => 'type',
        'prioridade' => 'priority', 'impacto' => 'priority', 'severidade' => 'priority', 'priority' => 'priority',
        'planejada' => 'planned',
        'tempo estimado' => 'estimate_hours', 'estimativa (h)' => 'estimate_hours', 'estimativa' => 'estimate_hours',
        'tempo real' => 'real_hours',
        'tempo restante' => 'remaining_hours', 'tempo restante revisado' => 'remaining_hours', 'restante revisado' => 'remaining_hours',
        'impedimento' => 'impediment', 'modulo' => 'module',
        'bug producao' => 'production_bug', 'retrabalho' => 'rework', 'nova funcionalidade' => 'new_feature',
        'cliente' => 'client',
        'descricao' => 'description', 'descricao da demanda' => 'description',
        'requisitos' => 'requirements',
        'data inicio' => 'starts_on', 'data de inicio' => 'starts_on', 'data de conclusao' => 'completed_on',
    ];

    /** Tipo de coluna exigido por campo (evita, por exemplo, tomar um espelho chamado "Status"). */
    private const TYPES = [
        'status' => ['status'], 'type' => ['status', 'dropdown', 'text'], 'priority' => ['status', 'dropdown'], 'planned' => ['status', 'dropdown'],
        'estimate_hours' => ['numbers', 'text', 'time_tracking'], 'real_hours' => ['numbers', 'text', 'time_tracking'],
        'remaining_hours' => ['numbers', 'text', 'time_tracking'], 'impediment' => ['text', 'long_text', 'status'], 'module' => ['text', 'status', 'dropdown'],
        'production_bug' => ['checkbox'], 'rework' => ['checkbox'], 'new_feature' => ['checkbox'],
        'client' => ['text', 'dropdown', 'status'], 'description' => ['text', 'long_text'], 'requirements' => ['text', 'long_text'],
        'starts_on' => ['date'], 'completed_on' => ['date'], 'people' => ['people'], 'sprint' => ['board_relation'], 'epic' => ['board_relation'],
    ];

    private const LENGTHS = ['name' => 500, 'status' => 80, 'type' => 80, 'priority' => 80, 'planned' => 80, 'client' => 255, 'impediment' => 255, 'module' => 255];

    /** Eventos do log de atividades que mudam o valor de uma coluna. */
    public const COLUMN_EVENTS = ['update_column_value', 'batch_change_pulses_column_value'];

    /** Eventos do log que renomeiam o card. */
    public const NAME_EVENTS = ['update_name'];

    /** Eventos do log que tiram o card do quadro (arquivado ou apagado): viram archived_at no Metrics. */
    public const ARCHIVE_EVENTS = ['archive_pulse', 'batch_archive_pulses', 'delete_pulse', 'batch_delete_pulses'];

    /** Campo do mapeamento => campo do histórico das tasks, quando o nome muda (relações e pessoas). */
    private const HISTORY_FIELDS = ['people' => 'assignees', 'sprint' => 'sprints', 'epic' => 'epic_id'];

    /** @var array<string, string> campo => id da coluna */
    private array $fields = [];

    /** @var array<string, string> tipo de cada coluna, por id */
    private array $types = [];

    /** @var list<string> colunas de relação que ligam a demanda (Funil, Backlog, Tarefas) */
    private array $demandColumns = [];

    /**
     * @param  list<array{id: string, title: string, type: string, settings_str?: string}>  $columns
     * @param  array<string, string>  $columnMap  mapeamento das Configurações (só no quadro de Tarefas)
     */
    public function __construct(
        private MondayService $monday,
        public readonly TaskBoard $board,
        array $columns,
        array $columnMap = [],
        private ?string $sprintBoardId = null,
        private ?string $epicBoardId = null,
    ) {
        $byId = collect($columns)->keyBy('id');
        $this->types = $byId->map(fn (array $column): string => (string) ($column['type'] ?? ''))->all();
        foreach ($columnMap as $key => $columnId) {
            $field = self::COLUMN_MAP[$key] ?? null;
            if ($field !== null && filled($columnId) && $byId->has($columnId)) {
                $this->fields[$field] = (string) $columnId;
            }
        }
        foreach ($columns as $column) {
            $type = (string) ($column['type'] ?? '');
            $field = self::TITLES[self::normalize((string) ($column['title'] ?? ''))] ?? null;
            if ($type === 'people') {
                $field ??= 'people';
            }
            if ($type === 'board_relation') {
                $linked = array_map('strval', json_decode($column['settings_str'] ?? '', true)['boardIds'] ?? []);
                $field = match (true) {
                    $this->sprintBoardId !== null && in_array($this->sprintBoardId, $linked, true) => 'sprint',
                    $this->epicBoardId !== null && in_array($this->epicBoardId, $linked, true) => 'epic',
                    default => null,
                };
                if ($field === null) {
                    $this->demandColumns[] = (string) $column['id'];

                    continue;
                }
            }
            if ($field !== null && in_array($type, self::TYPES[$field] ?? [], true)) {
                $this->fields[$field] ??= (string) $column['id'];
            }
        }
        $this->demandColumns = array_values(array_diff($this->demandColumns, array_filter([$this->fields['sprint'] ?? null, $this->fields['epic'] ?? null])));
    }

    /** Coluna de status do quadro, usada para ler o histórico de status no log de atividades. */
    public function statusColumnId(): ?string
    {
        return $this->fields['status'] ?? null;
    }

    /**
     * Campo do histórico das tasks que um evento do log de atividades altera, pelo mesmo mapeamento das colunas usado
     * na importação dos cards. Nulo quando o evento não toca um campo acompanhado.
     */
    public function historyField(string $event, ?string $columnId): ?string
    {
        if (in_array($event, self::NAME_EVENTS, true)) {
            return 'name';
        }
        if (in_array($event, self::ARCHIVE_EVENTS, true)) {
            return 'archived_at';
        }
        if (! in_array($event, self::COLUMN_EVENTS, true) || blank($columnId)) {
            return null;
        }
        if (in_array($columnId, $this->demandColumns, true)) {
            return 'demand_id';
        }
        $field = array_search($columnId, $this->fields, true);

        return $field === false ? null : (self::HISTORY_FIELDS[$field] ?? $field);
    }

    /**
     * Colunas do Monday que viram campo fixo da task: id da coluna => campo do mapeamento (o nome do card e as relações
     * de demanda incluídos).
     *
     * @return array<string, string>
     */
    public function mappedColumns(): array
    {
        $mapped = array_flip($this->fields);
        foreach ($this->demandColumns as $columnId) {
            $mapped[$columnId] = 'demand';
        }
        foreach ($this->types as $columnId => $type) {
            if ($type === 'name') {
                $mapped[(string) $columnId] = 'name';
            }
        }

        return $mapped;
    }

    public function columnType(?string $columnId): string
    {
        return $this->types[(string) $columnId] ?? '';
    }

    /**
     * Quadro ligado por uma coluna de relação (ex.: a coluna Sprint do quadro de Tarefas aponta para o de Sprints).
     *
     * @param  list<array{id: string, settings_str?: string}>  $columns
     */
    public static function linkedBoard(array $columns, ?string $columnId): ?string
    {
        $column = collect($columns)->firstWhere('id', $columnId);
        $boardId = json_decode($column['settings_str'] ?? '', true)['boardIds'][0] ?? null;

        return $boardId !== null ? (string) $boardId : null;
    }

    /**
     * Texto de cada índice dos rótulos da coluna de status: mudanças em lote no log trazem só o índice.
     *
     * @param  list<array{id: string, settings_str?: string}>  $columns
     * @return array<string, string>
     */
    public static function statusLabels(array $columns, ?string $columnId): array
    {
        $settings = json_decode(collect($columns)->firstWhere('id', $columnId)['settings_str'] ?? '', true);
        $labels = [];
        foreach (is_array($settings['labels'] ?? null) ? $settings['labels'] : [] as $index => $label) {
            $text = is_array($label) ? ($label['name'] ?? $label['label'] ?? null) : $label;
            if (is_string($text) && $text !== '') {
                $labels[(string) (is_array($label) ? ($label['id'] ?? $index) : $index)] = $text;
            }
        }

        return $labels;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return MappedItem
     */
    public function map(array $item): array
    {
        $attributes = ['board' => $this->board, 'name' => self::limit('name', trim((string) ($item['name'] ?? ''))) ?? 'Sem nome'];
        foreach (['status', 'type', 'priority', 'planned', 'client', 'description', 'requirements', 'impediment', 'module'] as $field) {
            $attributes[$field] = self::limit($field, trim($this->text($item, $field)));
        }
        foreach (['estimate_hours', 'real_hours', 'remaining_hours'] as $field) {
            $hours = isset($this->fields[$field]) ? $this->monday->hours($item, $this->fields[$field]) : null;
            $attributes[$field] = $hours !== null && $hours >= 0 && $hours < 1_000_000 ? round($hours, 2) : null;
        }
        foreach (['production_bug', 'rework', 'new_feature'] as $field) {
            $attributes[$field] = $this->checked($item, $field);
        }
        foreach (['starts_on', 'completed_on'] as $field) {
            $attributes[$field] = $this->date($item, $field);
        }
        $sprint = $this->value($item, 'sprint');
        preg_match_all('/\bSprint\s*(\d+)\b/iu', (string) ($sprint['display_value'] ?? $sprint['text'] ?? ''), $numbers);

        return [
            'attributes' => $attributes,
            'people' => $this->people($item),
            'sprintLinks' => array_map('strval', $sprint['linked_item_ids'] ?? []),
            'sprintNumbers' => array_values(array_unique(array_map('intval', $numbers[1]))),
            'epicLinks' => array_map('strval', $this->value($item, 'epic')['linked_item_ids'] ?? []),
            'demandLinks' => $this->demandLinks($item),
            'createdAt' => $item['created_at'] ?? null,
            'creatorId' => filled($item['creator_id'] ?? null) ? (string) $item['creator_id'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function value(array $item, string $field): ?array
    {
        $columnId = $this->fields[$field] ?? null;

        return $columnId === null ? null : collect($item['column_values'] ?? [])->firstWhere('id', $columnId);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function text(array $item, string $field): string
    {
        return (string) ($this->value($item, $field)['text'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function checked(array $item, string $field): bool
    {
        $value = $this->value($item, $field);
        $checked = json_decode((string) ($value['value'] ?? ''), true)['checked'] ?? null;
        if ($checked !== null) {
            return filter_var($checked, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) preg_match('/^(v|x|sim|yes|true|1|checked)$/i', trim((string) ($value['text'] ?? '')));
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function date(array $item, string $field): ?string
    {
        $value = $this->value($item, $field);
        $date = (string) (json_decode((string) ($value['value'] ?? ''), true)['date'] ?? substr((string) ($value['text'] ?? ''), 0, 10));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null;
    }

    /**
     * Ids do Monday das pessoas da coluna de responsáveis (equipes ficam de fora).
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function people(array $item): array
    {
        $persons = json_decode((string) ($this->value($item, 'people')['value'] ?? ''), true)['personsAndTeams'] ?? [];

        return array_values(array_unique(array_map(fn (array $person): string => (string) $person['id'],
            array_filter($persons, fn (mixed $person): bool => is_array($person) && ($person['kind'] ?? 'person') === 'person' && isset($person['id'])))));
    }

    /**
     * Cards ligados pelas colunas de relação que não são sprint nem épico (Conectar quadros, Funil de Demandas...).
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function demandLinks(array $item): array
    {
        $links = [];
        foreach ($item['column_values'] ?? [] as $value) {
            if (in_array($value['id'] ?? null, $this->demandColumns, true)) {
                array_push($links, ...array_map('strval', $value['linked_item_ids'] ?? []));
            }
        }

        return array_values(array_unique($links));
    }

    /** Texto do campo cortado no tamanho da coluna da task; vazio vira nulo. */
    public static function limit(string $field, string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return isset(self::LENGTHS[$field]) ? mb_substr($value, 0, self::LENGTHS[$field]) : $value;
    }

    private static function normalize(string $title): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', Str::ascii($title))));
    }
}
