<?php

namespace App\Services\MondayImport;

/**
 * Contagem da importação por tipo de registro: criados, atualizados, pulados e erros, com as mensagens dos erros e dos
 * registros pulados por motivo relevante (ex.: anexo grande demais).
 */
class ImportReport
{
    public const OUTCOMES = ['created', 'updated', 'skipped', 'errors'];

    /** @var array<string, array{created: int, updated: int, skipped: int, errors: int}> */
    private array $counts = [];

    /** @var list<string> */
    public array $messages = [];

    public function add(string $entity, string $outcome, ?string $message = null): void
    {
        $this->counts[$entity] ??= array_fill_keys(self::OUTCOMES, 0);
        $this->counts[$entity][$outcome]++;
        if ($message !== null) {
            $this->messages[] = $message;
        }
    }

    public function count(string $entity, string $outcome): int
    {
        return $this->counts[$entity][$outcome] ?? 0;
    }

    /**
     * @return array<string, array{created: int, updated: int, skipped: int, errors: int}>
     */
    public function counts(): array
    {
        return $this->counts;
    }

    public function hasErrors(): bool
    {
        return array_sum(array_column($this->counts, 'errors')) > 0;
    }
}
