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
     * Abre um anexo: só para quem tem a tela Tarefas ou quem enviou, por um link temporário do bucket.
     */
    public function show(Request $request, CardAttachment $attachment, CardAttachments $attachments): RedirectResponse
    {
        abort_unless($request->user()->canAccessScreen(Screen::RawData) || $attachment->user_id === $request->user()->id, 403);

        return redirect()->away($attachments->temporaryUrl($attachment));
    }
}
