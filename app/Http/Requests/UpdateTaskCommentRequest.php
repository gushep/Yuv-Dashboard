<?php

namespace App\Http\Requests;

use App\Models\TaskComment;
use App\Services\TaskCommentService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edição do texto de um comentário: só quem escreveu. O texto pode ficar vazio quando o comentário tem anexos.
 */
class UpdateTaskCommentRequest extends FormRequest
{
    public function authorize(TaskCommentService $comments): bool
    {
        return $comments->canEdit($this->comment(), $this->user());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['present', 'nullable', 'string', 'max:20000', Rule::requiredIf(fn (): bool => ! $this->comment()->attachments()->exists())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.present' => 'Escreva o comentário.',
            'body.required' => 'Escreva o comentário.',
            'body.max' => 'O comentário deve ter no máximo 20.000 caracteres.',
        ];
    }

    private function comment(): TaskComment
    {
        return $this->route('comment');
    }
}
