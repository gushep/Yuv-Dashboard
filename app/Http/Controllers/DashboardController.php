<?php

namespace App\Http\Controllers;

use App\Services\LegacyMondayItems;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Página única que desenha todas as telas. Com as tasks próprias como fonte, o link antigo do card do Monday
 * (?item=ID, de e-mails e notificações) vira o link da task do Metrics (?task=ID), sem consultar o Monday.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, LegacyMondayItems $legacy): View|RedirectResponse
    {
        if (LegacyMondayItems::active() && $request->filled('item') && ! $request->filled('task')) {
            $path = $legacy->redirectPath($request->path(), $request->query());
            if ($path !== null) {
                return redirect($path);
            }
        }

        return view('dashboard');
    }
}
