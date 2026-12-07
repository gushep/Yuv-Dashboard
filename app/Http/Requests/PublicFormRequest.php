<?php

namespace App\Http\Requests;

use App\Models\TaskAttachment;
use App\PublicForm;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Envio de um formulário público (sem login): as regras saem das perguntas do formulário (PublicForm::fields()), mais
 * os anexos opcionais e o campo-isca "website", que pessoas não veem e robôs preenchem (conferido no controller).
 */
class PublicFormRequest extends FormRequest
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
        $rules = [];
        foreach ($this->form()->fields() as $field) {
            $presence = $field['required'] ? 'required' : 'nullable';
            $rules[$field['key']] = match ($field['kind']) {
                'email' => [$presence, 'string', 'email', 'max:'.($field['max'] ?? 255)],
                'select' => [$presence, 'string', Rule::in($field['options'] ?? [])],
                'checkboxes' => [$presence, 'array'],
                'date' => [$presence, 'date'],
                default => [$presence, 'string', 'max:'.($field['max'] ?? 255)],
            };
            if ($field['kind'] === 'checkboxes') {
                $rules[$field['key'].'.*'] = ['string', 'distinct', Rule::in($field['options'] ?? [])];
            }
        }

        return [
            ...$rules,
            'website' => ['nullable', 'string'],
            'attachments' => ['nullable', 'array', 'max:'.PublicForm::MAX_ATTACHMENTS],
            'attachments.*' => ['file', 'max:'.TaskAttachment::PUBLIC_MAX_KILOBYTES, 'extensions:'.implode(',', PublicForm::ATTACHMENT_EXTENSIONS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $megabytes = intdiv(TaskAttachment::PUBLIC_MAX_KILOBYTES, 1024);

        return [
            'required' => 'Preencha o campo :attribute.',
            'email' => 'Informe um e-mail válido.',
            'max' => 'O campo :attribute deve ter no máximo :max caracteres.',
            'in' => 'Escolha uma das opções de :attribute.',
            'date' => 'Informe uma data válida em :attribute.',
            'attachments.max' => 'Envie no máximo :max anexos.',
            'attachments.*.max' => "Cada anexo pode ter no máximo {$megabytes} MB.",
            'attachments.*.extensions' => 'Tipo de arquivo não aceito. Envie imagens, vídeos, PDF, planilhas, documentos, texto ou zip.',
            'attachments.*.file' => 'Não foi possível receber um dos anexos. Tente de novo.',
            'attachments.*.uploaded' => "Não foi possível receber um dos anexos. Cada um pode ter no máximo {$megabytes} MB.",
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];
        foreach ($this->form()->fields() as $field) {
            $attributes[$field['key']] = '"'.$field['label'].'"';
            $attributes[$field['key'].'.*'] = '"'.$field['label'].'"';
        }

        return $attributes;
    }

    public function form(): PublicForm
    {
        $form = $this->route('form');

        return $form instanceof PublicForm ? $form : PublicForm::from((string) $form);
    }
}
