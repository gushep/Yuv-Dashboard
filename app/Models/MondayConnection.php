<?php

namespace App\Models;

use App\Services\MetricsPeopleSettings;
use App\Services\MondaySnapshotService;
use App\Support\TeamRules;
use Illuminate\Database\Eloquent\Model;

class MondayConnection extends Model
{
    /** Reserva de suporte padrão por sprint: 80h, descontadas da capacidade full stack. */
    public const DEFAULT_SUPPORT_RESERVE_MINUTES = 4800;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'column_map' => 'array',
            'capacity_overrides' => 'array',
            'forecast_settings' => 'array',
            'metric_settings' => 'array',
            'refresh_minutes' => 'integer',
        ];
    }

    /**
     * Regras configuráveis dos indicadores, com os padrões aplicados. `excludedPeople` só vale enquanto ninguém foi
     * classificado em `team` (ver TeamRules).
     *
     * @return array{capacityHours: float|int, excludedPeople: list<string>, team: list<array{id: string, name: string, group: string}>}
     */
    public function metricSettings(): array
    {
        $settings = $this->metric_settings ?? [];
        if (MetricsPeopleSettings::enabled()) {
            $settings = app(MetricsPeopleSettings::class)->resolve($settings);
        }

        return [
            'capacityHours' => $settings['capacityHours'] ?? 80,
            'excludedPeople' => array_values($settings['excludedPeople'] ?? []),
            'team' => array_values($settings['team'] ?? []),
        ];
    }

    /** @return array<string, int> */
    public function resolvedCapacityOverrides(): array
    {
        return MetricsPeopleSettings::enabled() ? app(MetricsPeopleSettings::class)->capacityOverrides($this) : ($this->capacity_overrides ?? []);
    }

    public function teamRules(): TeamRules
    {
        return new TeamRules($this->metricSettings());
    }

    /** Reserva de suporte (Bombeiro) da sprint, em minutos; descontada da capacidade full stack. */
    public function supportReserveMinutes(int $sprint): int
    {
        return (int) ($this->forecast_settings['supportReserves'][(string) $sprint] ?? self::DEFAULT_SUPPORT_RESERVE_MINUTES);
    }

    /**
     * Quadros cujos cards podem ser lidos e alterados pelo Metrics (tela Tarefas e MCP): o de Tarefas, com a coluna de
     * status mapeada, e os das abas Roadmap e Backlog, em que a coluna de status é reconhecida pelo título.
     *
     * @return array<string, ?string> quadro => coluna de status mapeada
     */
    public function itemBoards(): array
    {
        $boards = [(string) $this->board_id => $this->column_map['Status'] ?? null];
        foreach (MondaySnapshotService::BOARD_TABS as $column) {
            if (filled($this->{$column})) {
                $boards[(string) $this->{$column}] ??= null;
            }
        }

        return $boards;
    }

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1], [
            'board_id' => '',
            'column_map' => [],
            'capacity_overrides' => [],
            'refresh_minutes' => 5,
        ]);
    }
}
