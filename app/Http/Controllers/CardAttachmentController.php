<?php

namespace App\Http\Controllers;

use App\Models\CardAttachment;
use App\Screen;
use App\Services\CardAttachments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CardAttachmentController extends Controller
{
    /**
     * Abre um anexo: só para quem tem a tela Tarefas ou quem enviou, por um link temporário do bucket. Com
     * `?download=1` sempre baixa (o botão Baixar do visualizador).
     */
    public function show(Request $request, CardAttachment $attachment, CardAttachments $attachments): RedirectResponse
    {
        abort_unless($request->user()->canAccessScreen(Screen::RawData) || $attachment->user_id === $request->user()->id, 403);

        return redirect()->away($attachments->temporaryUrl($attachment, download: $request->boolean('download')));
    }

    /**
     * O arquivo para o visualizador na tela, com a mesma permissão do link normal.
     */
    public function preview(Request $request, CardAttachment $attachment, CardAttachments $attachments): RedirectResponse
    {
        abort_unless($request->user()->canAccessScreen(Screen::RawData) || $attachment->user_id === $request->user()->id, 403);

        return redirect()->away($attachments->temporaryUrl($attachment, preview: true));
    }
}
