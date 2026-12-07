<?php

namespace App\Jobs;

use App\Models\Task;
use App\Services\MondayMirror;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Leva ao Monday as pendências do espelho de uma task. Um só na fila por task: as mudanças que chegam enquanto ele
 * espera ficam na tabela e saem no mesmo envio. As pendências que falham guardam o erro e são tentadas de novo.
 */
class MirrorTaskToMonday implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public function __construct(public int $taskId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function uniqueId(): string
    {
        return (string) $this->taskId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('monday-mirror-'.$this->taskId))->releaseAfter(30)->expireAfter(300)];
    }

    public function handle(MondayMirror $mirror): void
    {
        if (! $mirror->enabled()) {
            return;
        }
        $task = Task::withTrashed()->find($this->taskId);
        if ($task !== null) {
            $mirror->push($task);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Espelho no Monday desistiu depois das tentativas; as pendências ficam para o metrics:mirror-retry.', [
            'task_id' => $this->taskId, 'error' => $exception?->getMessage(),
        ]);
    }
}
