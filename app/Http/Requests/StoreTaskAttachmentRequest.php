<?php

namespace App\Http\Requests;

use App\Models\Task;
use App\Models\TaskAttachment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Um arquivo por envio, na task ou num comentário dela (só quem escreveu o comentário anexa nele).
 */
class StoreTaskAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.TaskAttachment::MAX_KILOBYTES],
            'task_comment_id' => ['nullable', 'integer', Rule::exists('task_comments', 'id')->where('task_id', $this->task()->getKey())->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('task_comment_id') || blank($this->input('task_comment_id'))) {
                    return;
                }
                $comment = $this->task()->comments()->find($this->integer('task_comment_id'));
                if ((int) $comment?->user_id !== (int) $this->user()->getKey()) {
                    $validator->errors()->add('task_comment_id', 'Só quem escreveu o comentário pode anexar arquivos nele.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Selecione um arquivo.',
            'file.file' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'file.uploaded' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'file.max' => 'Cada arquivo deve ter no máximo '.(TaskAttachment::MAX_KILOBYTES / 1024).' MB.',
            'task_comment_id.exists' => 'Comentário não encontrado nesta task.',
        ];
    }

    private function task(): Task
    {
        return $this->route('task');
    }
}
