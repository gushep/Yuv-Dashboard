<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A mudança de status tiraria o card da sprint (o status escolhido não é um dos 6 de sprint, TaskStatuses::SPRINT) e
 * quem pediu ainda não confirmou. A API responde 409 com `code` = "leaves_sprint"; o front pergunta (SprintExit) e
 * reenvia o mesmo pedido com `confirm_leave_sprint` = true.
 */
class LeavesSprintException extends RuntimeException
{
    public const CODE = 'leaves_sprint';

    /**
     * @param  list<string>  $sprints  nomes das sprints de que o card sairia
     */
    public function __construct(public readonly string $status, public readonly array $sprints, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $sprints
     */
    public static function for(string $taskName, string $status, array $sprints): self
    {
        $where = count($sprints) === 1 ? "na {$sprints[0]}" : 'nas sprints '.implode(', ', $sprints);

        return new self($status, $sprints, "“{$taskName}” está {$where}. O status “{$status}” não é de sprint: confirme para tirar o card da sprint e mudar o status.");
    }

    /** Não é erro: é um pedido de confirmação, então não vai para o log. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'status' => $this->status,
            'sprints' => $this->sprints,
        ], 409);
    }
}
