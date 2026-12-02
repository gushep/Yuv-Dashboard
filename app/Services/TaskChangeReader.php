<?php

namespace App\Services;

use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Screen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Lê as mudanças das tasks no log de atividades copiado do Monday (status, responsável, prioridade, sprint, estimativa e
 * tipo) e os comentários, no formato usado pelos avisos e pelo resumo diário.
 *
 * @phpstan-import-type TaskChange from \App\Notifications\TaskActivityNotification
 */
class TaskChangeReader
{
    /** Colunas acompanhadas (chave do mapeamento das Configurações => nome mostrado na notificação). */
    public const FIELDS = [
        'Status' => 'Status',
        'Responsavel' => 'Responsável',
        'Prioridade' => 'Prioridade',
        'Sprint' => 'Sprint',
        'EstH' => 'Tempo estimado',
        'Tipo' => 'Tipo',
    ];

    private const EVENTS = ['update_column_value', 'batch_change_pulses_column_value'];

    /** Rodapé que o Metrics põe nos comentários publicados por ele: "Enviado por Fulana pelo Yuv Sprint Metrics". */
    private const METRICS_SIGNATURE = '/\n*\s*Enviado por (.+?) pelo Yuv Sprint Metrics\s*$/u';

    /**
     * Link do card no próprio Metrics: abre a tela Tarefas com o detalhe do card (modal padrão). Nada no Metrics leva ao
     * Monday.
     */
    public static function itemLink(string $itemId): string
    {
        return url('/'.Screen::RawData->slug()).'?item='.rawurlencode($itemId);
    }

    /**
     * Colunas acompanhadas do quadro de Tarefas: id da coluna => chave do mapeamento.
     *
     * @return array<string, string>
     */
    public function columns(MondayConnection $connection): array
    {
        $columns = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $id = (string) ($connection->column_map[$key] ?? '');
            if ($id !== '') {
                $columns[$id] = $key;
            }
        }

        return $columns;
    }

    /**
     * Mudanças das colunas acompanhadas no quadro de Tarefas.
     *
     * @return Builder<MondayActivityEvent>
     */
    public function events(MondayConnection $connection): Builder
    {
        return MondayActivityEvent::query()->where('board_id', (string) $connection->board_id)
            ->whereIn('event', self::EVENTS)->whereIn('column_id', array_keys($this->columns($connection)))->where('item_id', '!=', '');
    }

    /**
     * Ids das pessoas do Monday no valor de uma coluna de Pessoas.
     *
     * @return list<string>
     */
    public function people(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(fn (array $person): string => (string) $person['id'],
            array_filter($value['personsAndTeams'] ?? [], fn (mixed $person): bool => is_array($person) && ($person['kind'] ?? 'person') === 'person'))) : [];
    }

    /**
     * A mudança como os avisos mostram: tipo, campo e valores anterior e novo em texto.
     *
     * @param  array<string, string>  $names  nomes das pessoas do Monday por id
     * @param  array{name: string, url: string}  $item
     * @return TaskChange
     */
    public function change(MondayActivityEvent $event, string $key, array $names, array $item): array
    {
        $textual = is_array($event->data) ? (string) ($event->data['textual_value'] ?? '') : '';

        return [
            'kind' => $key === 'Status' ? 'status' : 'change',
            'item_id' => (string) $event->item_id,
            'item_name' => $item['name'] !== '' ? $item['name'] : (string) ($event->data['pulse_name'] ?? 'Task '.$event->item_id),
            'item_url' => self::itemLink((string) $event->item_id),
            'field' => self::FIELDS[$key] ?? (string) $event->column_title,
            'from' => $this->text($event->previous_value, $names),
            'to' => $this->text($event->value, $names, $textual),
            'text' => '',
            'actor' => $names[(string) $event->user_id] ?? '',
            'occurred_at' => $event->occurred_at->toIso8601String(),
        ];
    }

    /**
     * Valor de uma coluna em texto: rótulo de status, nomes das pessoas, número ou o texto que o Monday já mandou.
     *
     * @param  array<string, string>  $names
     */
    public function text(mixed $value, array $names, string $textual = ''): string
    {
        if (! is_array($value)) {
            return $value === null ? '' : trim((string) $value);
        }
        if (isset($value['label'])) {
            return trim((string) ($value['label']['text'] ?? ''));
        }
        if (isset($value['personsAndTeams'])) {
            $people = array_map(fn (string $id): string => $names[$id] ?? '', $this->people($value));
            $joined = implode(', ', array_filter($people));

            return $joined !== '' ? $joined : $textual;
        }
        if (isset($value['linkedPulseIds'])) {
            return $textual;
        }
        if (array_key_exists('value', $value) && ! is_array($value['value'])) {
            return trim((string) $value['value']);
        }

        return $textual;
    }

    /**
     * Autor e texto de um comentário. Comentário publicado pelo Metrics traz o autor real no rodapé, que sai do texto.
     *
     * @return array{author: ?string, body: string}
     */
    public function comment(string $body): array
    {
        if (preg_match(self::METRICS_SIGNATURE, $body, $matches)) {
            return ['author' => trim($matches[1]), 'body' => trim((string) preg_replace(self::METRICS_SIGNATURE, '', $body))];
        }

        return ['author' => null, 'body' => trim($body)];
    }

    /**
     * Comentário no formato dos avisos.
     *
     * @param  array{name: string, url: string}  $item
     * @return TaskChange
     */
    public function commentChange(string $itemId, string $author, string $body, Carbon $postedAt, array $item): array
    {
        return [
            'kind' => 'comment',
            'item_id' => $itemId,
            'item_name' => $item['name'] !== '' ? $item['name'] : 'Task '.$itemId,
            'item_url' => self::itemLink($itemId),
            'field' => '',
            'from' => '',
            'to' => '',
            'text' => mb_strimwidth($body, 0, 600, '…'),
            'actor' => $author,
            'occurred_at' => $postedAt->toIso8601String(),
        ];
    }
}
