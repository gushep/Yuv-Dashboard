<?php

namespace App\Http\Requests;

use App\Models\TaskAttachment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Comentário novo numa task: texto (com menções @[Nome](user:ID)) e/ou anexos no mesmo envio.
 */
class StoreTaskCommentRequest extends FormRequest
{
    /** Anexos aceitos por comentário. */
    public const MAX_FILES = 10;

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
            'body' => ['nullable', 'string', 'max:20000', 'required_without:files'],
            'files' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:'.TaskAttachment::MAX_KILOBYTES],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.required_without' => 'Escreva um comentário ou anexe pelo menos um arquivo.',
            'body.max' => 'O comentário deve ter no máximo 20.000 caracteres.',
            'files.max' => 'Envie no máximo '.self::MAX_FILES.' arquivos por comentário.',
            'files.*.file' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'files.*.uploaded' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'files.*.max' => 'Cada arquivo deve ter no máximo '.(TaskAttachment::MAX_KILOBYTES / 1024).' MB.',
        ];
    }
}
