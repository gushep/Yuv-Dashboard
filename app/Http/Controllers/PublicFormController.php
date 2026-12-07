<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicFormRequest;
use App\Models\TaskAttachment;
use App\PublicForm;
use App\Services\PublicFormService;
use App\Services\TaskIntake;
use App\TaskBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Formulários públicos (sem login) de demanda, suporte e Roadmap, que substituem os formulários do Monday. O envio
 * tem limite por IP (na rota) e um campo-isca: quando ele vem preenchido, é robô, e nada é criado.
 */
class PublicFormController extends Controller
{
    /** Chave da sessão com o protocolo do último envio, mostrado na confirmação. */
    private const PROTOCOL = 'public-form-protocol';

    public function create(PublicForm $form): View
    {
        return view('forms.create', [
            'form' => $form,
            'maxAttachments' => PublicForm::MAX_ATTACHMENTS,
            'maxMegabytes' => intdiv(TaskAttachment::PUBLIC_MAX_KILOBYTES, 1024),
        ]);
    }

    /**
     * O chamado de suporte que vai a Tarefas (PublicForm::board) ganha os campos do Novo Ticket pelo TaskIntake.
     */
    public function store(PublicFormRequest $request, PublicForm $form, PublicFormService $forms, TaskIntake $intake): RedirectResponse
    {
        if ($request->filled('website')) {
            Log::notice('Envio de formulário público descartado pelo campo-isca.', ['form' => $form->value, 'ip' => $request->ip()]);

            return redirect()->route('forms.sent', $form);
        }

        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('attachments', []));
        $answers = $request->safe()->except(['website', 'attachments']);
        $task = $form->board() === TaskBoard::Tasks
            ? $intake->submitSupportForm($answers, $files)
            : $forms->submit($form, $answers, $files);

        return redirect()->route('forms.sent', $form)->with(self::PROTOCOL, $task->getKey());
    }

    /**
     * Confirmação com o protocolo (id da task). Sem protocolo na sessão (página recarregada depois, ou envio descartado
     * pelo campo-isca), mostra só que o envio foi recebido.
     */
    public function sent(Request $request, PublicForm $form): View
    {
        return view('forms.sent', ['form' => $form, 'protocol' => $request->session()->get(self::PROTOCOL)]);
    }
}
