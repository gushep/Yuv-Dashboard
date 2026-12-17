<?php

use App\Http\Controllers\BoardAutomationController;
use App\Http\Controllers\BoardColumnController;
use App\Http\Controllers\CardAttachmentController;
use App\Http\Controllers\DailyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EpicController;
use App\Http\Controllers\FeatureRequestController;
use App\Http\Controllers\FinalSyncController;
use App\Http\Controllers\McpConnectionController;
use App\Http\Controllers\MondayController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPreferencesController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PlanningController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicFormController;
use App\Http\Controllers\RetrospectiveController;
use App\Http\Controllers\SettingsSourceController;
use App\Http\Controllers\SprintController;
use App\Http\Controllers\SprintReviewController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\TaskAttachmentController;
use App\Http\Controllers\TaskBulkUpdateController;
use App\Http\Controllers\TaskChecklistController;
use App\Http\Controllers\TaskCommentController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskFieldOptionController;
use App\Http\Controllers\TaskFieldOptionSettingsController;
use App\Http\Controllers\TaskSavedViewController;
use App\Http\Controllers\TaskTimeEntryController;
use App\Http\Controllers\TaskViewPreferenceController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\UserController;
use App\Screen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', fn () => view('login'))->name('login');
    Route::post('/login', function (Request $request) {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        if (! Auth::attempt($credentials)) {
            return back()->withErrors(['email' => 'E-mail ou senha inválidos.'])->onlyInput('email');
        }
        $request->session()->regenerate();

        return redirect()->intended('/');
    })->middleware('throttle:5,1');

    // Esqueci minha senha: link por e-mail, válido por 60 minutos e de uso único.
    Route::get('/esqueci-senha', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/esqueci-senha', [PasswordResetController::class, 'store'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/redefinir-senha/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/redefinir-senha', [PasswordResetController::class, 'update'])->middleware('throttle:5,1')->name('password.update');
});

// "Parar de receber" do rodapé dos e-mails: link assinado, funciona sem login.
Route::get('/notificacoes/parar/{user}', [NotificationPreferencesController::class, 'unsubscribe'])->middleware('signed')->name('notifications.unsubscribe');

// Formulários públicos (sem login): demanda, suporte e Roadmap, no lugar dos formulários do Monday. Criam a task no Funil.
Route::prefix('/formularios')->name('forms.')->group(function () {
    Route::get('/{form}', [PublicFormController::class, 'create'])->name('create');
    Route::post('/{form}', [PublicFormController::class, 'store'])->middleware('throttle:5,1')->name('store');
    Route::get('/{form}/enviado', [PublicFormController::class, 'sent'])->name('sent');
});

Route::middleware('auth')->group(function () {
    // Cada tela tem seu endereço, mas todas são servidas pela mesma página; quem decide o acesso é a tela no front e a API.
    Route::get('/', DashboardController::class)->name('home');
    // A tela Dado Bruto passou a se chamar Tarefas; links antigos continuam funcionando.
    Route::get('/dados/{sprint?}', function (Request $request, ?string $sprint = null) {
        $query = http_build_query(array_filter(['sprint' => $sprint, ...$request->query()]));

        return redirect('/tarefas'.($query === '' ? '' : "?{$query}"), 301);
    })->where('sprint', '[0-9]{1,6}');
    // A tela Quadros virou a própria tela Tarefas; links antigos continuam funcionando, com os mesmos parâmetros.
    Route::get('/quadros/{sprint?}', function (Request $request, ?string $sprint = null) {
        $query = (string) $request->server('QUERY_STRING');
        if ($sprint !== null && ! array_key_exists('sprint', $request->query())) {
            $query .= ($query === '' ? '' : '&').'sprint='.$sprint;
        }

        return redirect('/tarefas'.($query === '' ? '' : "?{$query}"), 301);
    })->where('sprint', '[0-9]{1,6}');
    // Cada aba padrão da tela Tarefas tem endereço próprio (mapa fixo em DashboardController::TASK_TABS).
    Route::get('/tarefas/{tab}', [DashboardController::class, 'tasksTab'])->whereIn('tab', array_keys(DashboardController::TASK_TABS))->name('tasks.tab');
    Route::get('/{screen}/{sprint?}', DashboardController::class)
        ->where(['screen' => implode('|', Screen::slugs()), 'sprint' => '[0-9]{1,6}'])
        ->name('screen');
    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    });

    // Leituras compartilhadas: todas as telas dependem da configuração e dos dados sincronizados.
    Route::get('/api/config', [MondayController::class, 'config']);
    Route::get('/api/capacity', [MondayController::class, 'capacity']);
    Route::get('/api/support-reserves', [MondayController::class, 'supportReserves'])->name('support-reserves.index');
    Route::post('/api/sync', [MondayController::class, 'sync']);
    Route::post('/api/theme', ThemeController::class)->name('theme.update');

    Route::middleware('screen:settings')->group(function () {
        // Configurações da fonte e opções próprias; independem da API do Monday.
        Route::get('/api/settings-source', [SettingsSourceController::class, 'show'])->name('settings-source.show');
        Route::get('/api/settings/task-field-options', [TaskFieldOptionSettingsController::class, 'index'])->name('settings.task-field-options.index');
        Route::post('/api/settings/task-field-options', [TaskFieldOptionSettingsController::class, 'store'])->name('settings.task-field-options.store');
        Route::patch('/api/settings/task-field-options/{option}', [TaskFieldOptionSettingsController::class, 'update'])->whereNumber('option')->name('settings.task-field-options.update');
        Route::post('/api/settings/task-field-options/{option}/archive', [TaskFieldOptionSettingsController::class, 'archive'])->whereNumber('option')->name('settings.task-field-options.archive');
        Route::post('/api/boards', [MondayController::class, 'boards']);
        Route::post('/api/inspect', [MondayController::class, 'inspect']);
        Route::post('/api/config', [MondayController::class, 'saveConfig']);
        Route::post('/api/refresh', [MondayController::class, 'saveRefresh']);
        Route::post('/api/metric-settings', [MondayController::class, 'saveMetricSettings'])->name('metric-settings.store');
        Route::get('/api/monday-users', [MondayController::class, 'mondayUsers'])->name('monday-users.index');
        Route::post('/api/board-tabs', [MondayController::class, 'saveBoardTabs'])->name('board-tabs.store');
    });
    // Horas por pessoa e reserva de suporte: só o Maestro Scrum altera.
    Route::post('/api/capacity', [MondayController::class, 'saveCapacity'])->middleware(['screen:capacity', 'can:manage-capacity'])->name('capacity.store');
    Route::post('/api/support-reserves', [MondayController::class, 'saveSupportReserve'])->middleware(['screen:consumption', 'can:manage-capacity'])->name('support-reserves.store');
    Route::post('/api/release', [MondayController::class, 'release'])->middleware('screen:release')->name('release.data');
    Route::get('/api/control-tower', [MondayController::class, 'controlTower'])->middleware('screen:control-tower')->name('control-tower.show');
    Route::get('/api/burndown', [MondayController::class, 'burndown'])->middleware('screen:burndown')->name('burndown.show');
    Route::get('/api/board-tabs/{tab}', [MondayController::class, 'boardTab'])->whereIn('tab', ['roadmap', 'backlog'])->middleware('screen:raw')->name('board-tabs.show');
    Route::post('/api/items/bulk', [MondayController::class, 'changeItems'])->middleware(['screen:raw', 'can:update-items'])->name('items.bulk');
    Route::middleware('screen:raw')->whereNumber('item')->group(function () {
        Route::get('/api/items/{item}', [MondayController::class, 'item'])->name('items.show');
        Route::get('/api/items/{item}/activity', [MondayController::class, 'itemActivity'])->name('items.activity');
        Route::post('/api/items/{item}/status', [MondayController::class, 'changeItemStatus'])->middleware('can:update-items')->name('items.status');
        Route::post('/api/items/{item}/columns', [MondayController::class, 'changeItemColumn'])->middleware('can:update-items')->name('items.columns.update');
        Route::get('/api/items/{item}/columns/{column}/options', [MondayController::class, 'itemColumnOptions'])
            ->where('column', '[A-Za-z0-9_]{1,100}')->middleware('can:update-items')->name('items.columns.options');
        Route::post('/api/items/{item}/comments', [MondayController::class, 'postItemComment'])->middleware('can:update-items')->name('items.comments.store');
        Route::post('/api/items/{item}/comments/{update}/files', [MondayController::class, 'attachItemCommentFile'])
            ->whereNumber('update')->middleware('can:update-items')->name('items.comments.files.store');
    });

    Route::get('/anexos/{attachment}', [CardAttachmentController::class, 'show'])->whereNumber('attachment')->name('attachments.show');
    // Comentários e anexos respeitam as ações permitidas no quadro da task.
    Route::middleware('screen:raw')->prefix('/api')->whereNumber(['task', 'comment', 'attachment'])->group(function () {
        Route::get('/tasks/{task}/comments', [TaskCommentController::class, 'index'])->middleware('can:view,task')->name('tasks.comments.index');
        Route::get('/tasks/{task}/attachments', [TaskAttachmentController::class, 'index'])->middleware('can:view,task')->name('tasks.attachments.index');
        Route::get('/task-attachments/{attachment}', [TaskAttachmentController::class, 'show'])->name('task-attachments.show');
        Route::post('/tasks/{task}/comments', [TaskCommentController::class, 'store'])->middleware('can:comment,task')->name('tasks.comments.store');
        Route::patch('/task-comments/{comment}', [TaskCommentController::class, 'update'])->name('task-comments.update');
        Route::delete('/task-comments/{comment}', [TaskCommentController::class, 'destroy'])->name('task-comments.destroy');
        Route::post('/tasks/{task}/attachments', [TaskAttachmentController::class, 'store'])->name('tasks.attachments.store');
        Route::delete('/task-attachments/{attachment}', [TaskAttachmentController::class, 'destroy'])->name('task-attachments.destroy');
    });

    // Visualizador de anexos: o arquivo inline para abrir na tela, com a mesma permissão do link de download.
    Route::whereNumber('attachment')->group(function () {
        Route::get('/anexos/{attachment}/preview', [CardAttachmentController::class, 'preview'])->name('attachments.preview');
        Route::get('/api/task-attachments/{attachment}/preview', [TaskAttachmentController::class, 'preview'])->middleware('screen:raw')->name('task-attachments.preview');
    });

    // Checklist: ler exige acesso ao quadro; alterar exige editar a task. Cada ação vai para o histórico.
    Route::middleware('screen:raw')->prefix('/api/tasks/{task}/checklist')->name('tasks.checklist.')->whereNumber(['task', 'checklistItem'])->scopeBindings()->group(function () {
        Route::get('/', [TaskChecklistController::class, 'index'])->middleware('can:view,task')->name('index');
        Route::middleware('can:update,task')->group(function () {
            Route::post('/', [TaskChecklistController::class, 'store'])->name('store');
            Route::post('/reorder', [TaskChecklistController::class, 'reorder'])->name('reorder');
            Route::patch('/{checklistItem}', [TaskChecklistController::class, 'update'])->name('update');
            Route::post('/{checklistItem}/toggle', [TaskChecklistController::class, 'toggle'])->name('toggle');
            Route::delete('/{checklistItem}', [TaskChecklistController::class, 'destroy'])->name('destroy');
        });
    });

    // Tasks próprias do Metrics: permissões por quadro e por ação, além do acesso à tela Tarefas.
    Route::middleware('screen:raw')->prefix('/api/tasks')->name('tasks.')->whereNumber('task')->group(function () {
        Route::get('/', [TaskController::class, 'index'])->name('index');
        Route::get('/{task}', [TaskController::class, 'show'])->middleware('can:view,task')->name('show');
        Route::post('/', [TaskController::class, 'store'])->middleware('can:create,App\Models\Task')->name('store');
        Route::post('/reorder', [TaskController::class, 'reorder'])->name('reorder');
        Route::patch('/{task}', [TaskController::class, 'update'])->middleware('can:update,task')->name('update');
        Route::delete('/{task}', [TaskController::class, 'destroy'])->middleware('can:delete,task')->name('destroy');
        Route::post('/{task}/generate', [TaskController::class, 'generate'])->middleware('can:view,task')->name('generate');
        Route::post('/{task}/duplicate', [TaskController::class, 'duplicate'])->middleware('can:view,task')->name('duplicate');
        Route::post('/{task}/archive', [TaskController::class, 'archive'])->middleware('can:archive,task')->name('archive');
        Route::post('/{task}/unarchive', [TaskController::class, 'unarchive'])->middleware('can:archive,task')->name('unarchive');
        Route::post('/{task}/restore', [TaskController::class, 'restore'])->withTrashed()->middleware('can:restore,task')->name('restore');
    });

    // Fluxo da Triagem (TaskFlow): aprovar (Produto → Roadmap), recusar (Cancelado) e encaminhar para a Sustentação
    // (Suporte, "A fazer", sprint atual). Quem leva o card para a sprint é o Planning Poker. Além de ver a task, cada
    // ação confere no controller a permissão de criar no destino ou de editar e comentar.
    Route::middleware(['screen:raw', 'can:view,task'])->prefix('/api/tasks/{task}')->name('tasks.')->whereNumber('task')->group(function () {
        Route::post('/approve', [TaskController::class, 'approve'])->name('approve');
        Route::post('/reject', [TaskController::class, 'reject'])->name('reject');
        Route::post('/support', [TaskController::class, 'support'])->name('support');
    });

    // Modal das tasks próprias (abre em qualquer tela com a tela Tarefas): histórico completo, paginado.
    Route::get('/api/tasks/{task}/events', [TaskController::class, 'events'])->whereNumber('task')->middleware(['screen:raw', 'can:view,task'])->name('tasks.events');

    // Rastreamento de tempo (cronômetro e lançamentos manuais): ler exige ver a task; registrar tempo exige editá-la.
    // Um cronômetro rodando por pessoa; cada pessoa exclui só os próprios lançamentos (conferido no controller).
    Route::middleware('screen:raw')->prefix('/api/tasks/{task}')->name('tasks.time.')->whereNumber(['task', 'timeEntry'])->scopeBindings()->group(function () {
        Route::get('/time-entries', [TaskTimeEntryController::class, 'index'])->middleware('can:view,task')->name('index');
        Route::middleware('can:update,task')->group(function () {
            Route::post('/timer/start', [TaskTimeEntryController::class, 'start'])->name('start');
            Route::post('/timer/stop', [TaskTimeEntryController::class, 'stop'])->name('stop');
            Route::post('/time-entries', [TaskTimeEntryController::class, 'store'])->name('store');
            Route::delete('/time-entries/{timeEntry}', [TaskTimeEntryController::class, 'destroy'])->name('destroy');
        });
    });

    // Alterar um campo em várias tasks (seleção em massa da Tabela): mesmas regras do PATCH, permissão de editar
    // conferida task a task; as puladas voltam no resumo com o motivo.
    Route::post('/api/tasks/bulk-update', TaskBulkUpdateController::class)->middleware('screen:raw')->name('tasks.bulk-update');

    Route::middleware('can:create-tickets')->group(function () {
        Route::get('/api/tickets/options', [SupportTicketController::class, 'options'])->name('tickets.options');
        Route::post('/api/tickets', [SupportTicketController::class, 'store'])->name('tickets.store');
        Route::post('/api/tickets/{item}/comments/{comment}/files', [SupportTicketController::class, 'attachFile'])
            ->whereNumber(['item', 'comment'])->name('tickets.files.store');
        Route::get('/api/feature-requests/options', [FeatureRequestController::class, 'options'])->name('feature-requests.options');
        Route::post('/api/feature-requests', [FeatureRequestController::class, 'store'])->name('feature-requests.store');
        Route::post('/api/feature-requests/{item}/files', [FeatureRequestController::class, 'attachFile'])
            ->whereNumber('item')->name('feature-requests.files.store');
    });

    // Daily Scrum (Daily Hub): ações da Daily para quem tem a tela; publicar no card exige "Atualizar cards" (conferido no serviço).
    Route::middleware('screen:sprint-review')->prefix('/api/review')->name('review.')->group(function () {
        Route::get('/', [SprintReviewController::class, 'show'])->name('show');
        Route::get('/room', [SprintReviewController::class, 'room'])->name('room');
        Route::get('/sprints/{sprint}', [SprintReviewController::class, 'review'])->whereNumber('sprint')->name('sprint');
        Route::post('/reviews', [SprintReviewController::class, 'start'])->name('start');
        Route::whereNumber(['review', 'feedback'])->group(function () {
            Route::post('/reviews/{review}/step', [SprintReviewController::class, 'step'])->name('step');
            Route::post('/reviews/{review}/focus', [SprintReviewController::class, 'focus'])->name('focus');
            Route::post('/reviews/{review}/decide', [SprintReviewController::class, 'decide'])->name('decide');
            Route::post('/reviews/{review}/goal', [SprintReviewController::class, 'goal'])->name('goal');
            Route::post('/reviews/{review}/feedbacks', [SprintReviewController::class, 'addFeedback'])->name('feedbacks.store');
            Route::post('/reviews/{review}/close', [SprintReviewController::class, 'close'])->name('close');
            Route::post('/feedbacks/{feedback}/delete', [SprintReviewController::class, 'deleteFeedback'])->name('feedbacks.delete');
            Route::post('/feedbacks/{feedback}/demand', [SprintReviewController::class, 'createDemand'])->name('feedbacks.demand');
        });
    });

    Route::middleware('screen:sprint-retrospective')->prefix('/api/retro')->name('retro.')->group(function () {
        Route::get('/', [RetrospectiveController::class, 'show'])->name('show');
        Route::get('/room', [RetrospectiveController::class, 'room'])->name('room');
        Route::get('/sprints/{sprint}', [RetrospectiveController::class, 'review'])->whereNumber('sprint')->name('review');
        Route::post('/retros', [RetrospectiveController::class, 'start'])->name('start');
        Route::whereNumber(['retro', 'card', 'topic', 'action'])->group(function () {
            Route::post('/retros/{retro}/step', [RetrospectiveController::class, 'step'])->name('step');
            Route::post('/retros/{retro}/setup', [RetrospectiveController::class, 'setup'])->name('setup');
            Route::post('/retros/{retro}/reveal', [RetrospectiveController::class, 'reveal'])->name('reveal');
            Route::post('/retros/{retro}/cards', [RetrospectiveController::class, 'addCard'])->name('cards.store');
            Route::post('/retros/{retro}/goal-vote', [RetrospectiveController::class, 'goalVote'])->name('goal-vote');
            Route::post('/retros/{retro}/topics', [RetrospectiveController::class, 'addTopic'])->name('topics.store');
            Route::post('/retros/{retro}/actions', [RetrospectiveController::class, 'addAction'])->name('actions.store');
            Route::post('/retros/{retro}/close', [RetrospectiveController::class, 'close'])->name('close');
            Route::post('/cards/{card}/vote', [RetrospectiveController::class, 'vote'])->name('cards.vote');
            Route::post('/cards/{card}/merge', [RetrospectiveController::class, 'merge'])->name('cards.merge');
            Route::post('/cards/{card}/delete', [RetrospectiveController::class, 'deleteCard'])->name('cards.delete');
            Route::post('/topics/{topic}', [RetrospectiveController::class, 'updateTopic'])->name('topics.update');
            Route::post('/actions/{action}/delete', [RetrospectiveController::class, 'deleteAction'])->name('actions.delete');
            Route::post('/actions/{action}/complete', [RetrospectiveController::class, 'complete'])->name('actions.complete');
            Route::post('/actions/{action}/drop', [RetrospectiveController::class, 'drop'])->name('actions.drop');
            Route::post('/actions/{action}/keep', [RetrospectiveController::class, 'keep'])->name('actions.keep');
            Route::post('/actions/{action}/reopen', [RetrospectiveController::class, 'reopen'])->name('actions.reopen');
        });
    });

    Route::middleware('screen:daily-scrum')->prefix('/api/daily')->name('daily.')->group(function () {
        Route::get('/', [DailyController::class, 'show'])->name('show');
        Route::post('/actions', [DailyController::class, 'store'])->name('actions.store');
        Route::post('/presence', [DailyController::class, 'presence'])->name('presence');
        Route::get('/minutes', [DailyController::class, 'minutes'])->name('minutes');
        Route::post('/start', [DailyController::class, 'start'])->name('start');
        Route::post('/close', [DailyController::class, 'close'])->name('close');
        Route::whereNumber('action')->group(function () {
            Route::patch('/actions/{action}', [DailyController::class, 'update'])->name('actions.update');
            Route::post('/actions/{action}/complete', [DailyController::class, 'complete'])->name('actions.complete');
            Route::post('/actions/{action}/reopen', [DailyController::class, 'reopen'])->name('actions.reopen');
            Route::post('/actions/{action}/publish', [DailyController::class, 'publish'])->name('actions.publish');
            Route::post('/actions/{action}/notice', [DailyController::class, 'notice'])->name('actions.notice');
            Route::post('/retro-actions/{action}/complete', [DailyController::class, 'completeRetroAction'])->name('retro-actions.complete');
            Route::post('/actions/{action}/preview', [DailyController::class, 'preview'])->name('actions.preview');
        });
    });

    Route::middleware('screen:planning')->prefix('/api/planning')->name('planning.')->group(function () {
        Route::get('/', [PlanningController::class, 'show'])->name('show');
        Route::get('/sprints', [PlanningController::class, 'history'])->name('history');
        Route::get('/sprints/{sprint}', [PlanningController::class, 'review'])->whereNumber('sprint')->name('review');
        Route::whereNumber(['session', 'round'])->group(function () {
            Route::get('/rounds/{round}/scope', [PlanningController::class, 'scope'])->name('rounds.scope');
            Route::post('/rounds/{round}/votes', [PlanningController::class, 'vote'])->name('votes.store');
            Route::middleware('can:conduct-planning')->group(function () {
                Route::post('/sessions', [PlanningController::class, 'openTable'])->name('sessions.store');
                Route::post('/sessions/{session}/close', [PlanningController::class, 'closeTable'])->name('sessions.close');
                Route::post('/sessions/{session}/rounds', [PlanningController::class, 'playCard'])->name('rounds.store');
                Route::post('/rounds/{round}/estimate', [PlanningController::class, 'startEstimate'])->name('rounds.estimate');
                Route::post('/rounds/{round}/reveal', [PlanningController::class, 'reveal'])->name('rounds.reveal');
                Route::post('/rounds/{round}/decision', [PlanningController::class, 'decide'])->name('rounds.decide');
                Route::post('/rounds/{round}/cancel', [PlanningController::class, 'cancel'])->name('rounds.cancel');
            });
        });
    });

    // Sprints e épicos próprios do Metrics (fora do Monday): leitura pela tela de cada um, escrita com "Atualizar cards".
    // O /roadmap-proprio mostra os épicos na linha do tempo, ao lado do roadmap atual, enquanto o time valida.
    // A lista da tela Sprints também lê e gerencia as sprints: basta a tela Tarefas ou a tela Sprints.
    Route::middleware('screen:raw,sprint')->prefix('/api/sprints')->name('sprints.')->whereNumber('sprint')->group(function () {
        Route::get('/', [SprintController::class, 'index'])->name('index');
        Route::middleware('can:update-items')->group(function () {
            Route::post('/', [SprintController::class, 'store'])->name('store');
            Route::put('/{sprint}', [SprintController::class, 'update'])->name('update');
            Route::post('/{sprint}/complete', [SprintController::class, 'complete'])->name('complete');
            Route::post('/{sprint}/reopen', [SprintController::class, 'reopen'])->name('reopen');
        });
    });
    Route::middleware('screen:epicos')->group(function () {
        Route::get('/roadmap-proprio', [EpicController::class, 'roadmap'])->name('roadmap.own');
        Route::prefix('/api/epics')->name('epics.')->whereNumber(['epic', 'task'])->group(function () {
            Route::get('/', [EpicController::class, 'index'])->name('index');
            Route::middleware(['screen:raw', 'can:update-items'])->group(function () {
                Route::post('/', [EpicController::class, 'store'])->name('store');
                Route::put('/{epic}', [EpicController::class, 'update'])->name('update');
                Route::delete('/{epic}', [EpicController::class, 'destroy'])->name('destroy');
                Route::post('/{epic}/archive', [EpicController::class, 'archive'])->name('archive');
                Route::post('/{epic}/unarchive', [EpicController::class, 'unarchive'])->name('unarchive');
                Route::post('/{epic}/tasks', [EpicController::class, 'attachTasks'])->name('tasks.attach');
                Route::delete('/{epic}/tasks/{task}', [EpicController::class, 'detachTask'])->name('tasks.detach');
            });
        });
    });

    // Tela Tarefas (lista única, Kanban e tabela das tasks do Metrics): opções dos campos e permissões por quadro, e as
    // visões (abas): as padrão, da equipe (todos veem; quem tem "Gerenciar visões padrão" cria, altera, reordena e
    // exclui) e as pessoais (só a dona vê, altera e exclui). Cada pessoa duplica qualquer visão como pessoal, e o servidor
    // lembra dela a visão que abre sempre, a última usada e os ajustes não salvos de cada visão. As tasks em si usam as
    // rotas de /api/tasks. As opções também servem ao modal da task, que abre em qualquer tela para quem tem a tela Tarefas.
    Route::get('/api/task-field-options', [TaskFieldOptionController::class, 'index'])->middleware('screen:raw')->name('task-field-options.index');
    Route::middleware('screen:raw')->prefix('/api')->whereNumber('taskSavedView')->group(function () {
        Route::get('/task-saved-views', [TaskSavedViewController::class, 'index'])->name('task-saved-views.index');
        Route::post('/task-saved-views', [TaskSavedViewController::class, 'store'])->name('task-saved-views.store');
        Route::post('/task-saved-views/reorder', [TaskSavedViewController::class, 'reorder'])->name('task-saved-views.reorder');
        Route::patch('/task-saved-views/{taskSavedView}', [TaskSavedViewController::class, 'update'])->middleware('can:update,taskSavedView')->name('task-saved-views.update');
        Route::delete('/task-saved-views/{taskSavedView}', [TaskSavedViewController::class, 'destroy'])->middleware('can:delete,taskSavedView')->name('task-saved-views.destroy');
        Route::post('/task-saved-views/{taskSavedView}/duplicate', [TaskSavedViewController::class, 'duplicate'])->middleware('can:view,taskSavedView')->name('task-saved-views.duplicate');
        Route::put('/task-saved-views/{taskSavedView}/draft', [TaskViewPreferenceController::class, 'saveDraft'])->middleware('can:view,taskSavedView')->name('task-saved-views.draft.save');
        Route::delete('/task-saved-views/{taskSavedView}/draft', [TaskViewPreferenceController::class, 'discardDraft'])->middleware('can:view,taskSavedView')->name('task-saved-views.draft.discard');
        Route::put('/task-view-preferences', [TaskViewPreferenceController::class, 'update'])->name('task-view-preferences.update');
    });

    // Colunas dos quadros (Configurações, aba por quadro, e o cabeçalho e as células da tabela da tela Quadros): fixas e
    // personalizadas. Alterar exige a tela Configurações ou editar as tasks do quadro (gate manage-board-columns, no
    // controller). Os valores das personalizadas vão pelo PATCH /api/tasks/{task} (`custom`).
    Route::middleware('screen:settings,raw')->prefix('/api/board-columns')->name('board-columns.')->whereNumber('boardColumn')->group(function () {
        Route::get('/', [BoardColumnController::class, 'index'])->name('index');
        Route::post('/', [BoardColumnController::class, 'store'])->name('store');
        Route::post('/reorder', [BoardColumnController::class, 'reorder'])->name('reorder');
        Route::patch('/{boardColumn}', [BoardColumnController::class, 'update'])->name('update');
        Route::post('/{boardColumn}/archive', [BoardColumnController::class, 'archive'])->name('archive');
        Route::post('/{boardColumn}/duplicate', [BoardColumnController::class, 'duplicate'])->name('duplicate');
        Route::post('/{boardColumn}/labels', [BoardColumnController::class, 'labels'])->name('labels');
    });

    // Automações dos quadros ("quando X, faça Y"), no painel da tela Quadros: quem vê o quadro vê a lista e o registro;
    // criar, alterar, duplicar e excluir exigem a tela Configurações ou editar o quadro (conferido no controller).
    Route::middleware('screen:raw')->prefix('/api/board-automations')->name('board-automations.')->whereNumber('boardAutomation')->group(function () {
        Route::get('/', [BoardAutomationController::class, 'index'])->name('index');
        Route::post('/', [BoardAutomationController::class, 'store'])->name('store');
        Route::patch('/{boardAutomation}', [BoardAutomationController::class, 'update'])->name('update');
        Route::post('/{boardAutomation}/duplicate', [BoardAutomationController::class, 'duplicate'])->name('duplicate');
        Route::delete('/{boardAutomation}', [BoardAutomationController::class, 'destroy'])->name('destroy');
        Route::get('/{boardAutomation}/runs', [BoardAutomationController::class, 'runs'])->name('runs');
    });

    Route::apiResource('/api/users', UserController::class)->except('show')->middleware('screen:users');
    Route::post('/api/users/{user}/mcp-revoke', [McpConnectionController::class, 'revokeForUser'])->middleware('screen:users')->name('users.mcp-revoke');

    // Conta da pessoa: perfil, foto, senha, preferências de notificação e o sininho. Vale para todos, sem depender de tela.
    Route::get('/perfil', [ProfileController::class, 'show'])->name('profile.show');
    Route::put('/perfil', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/perfil/vincular-monday', [ProfileController::class, 'linkMonday'])->middleware('throttle:5,1')->name('profile.monday.link');
    Route::post('/perfil/foto', [ProfileController::class, 'storeAvatar'])->middleware('throttle:10,1')->name('profile.avatar.store');
    Route::delete('/perfil/foto', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
    Route::put('/perfil/senha', [ProfileController::class, 'updatePassword'])->middleware('throttle:5,1')->name('profile.password.update');
    Route::get('/fotos/{user}', [ProfileController::class, 'avatar'])->whereNumber('user')->name('avatars.show');
    Route::get('/perfil/notificacoes', [NotificationPreferencesController::class, 'edit'])->name('notifications.preferences');
    Route::put('/perfil/notificacoes', [NotificationPreferencesController::class, 'update'])->name('notifications.preferences.update');
    Route::post('/perfil/notificacoes/teste', [NotificationPreferencesController::class, 'test'])->middleware('throttle:3,1')->name('notifications.preferences.test');
    Route::get('/notificacoes', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notificacoes/lidas', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::whereUuid('notification')->group(function () {
        Route::get('/notificacoes/{notification}/abrir', [NotificationController::class, 'open'])->name('notifications.open');
        Route::post('/notificacoes/{notification}/lida', [NotificationController::class, 'read'])->name('notifications.read');
        Route::post('/notificacoes/{notification}/nao-lida', [NotificationController::class, 'unread'])->name('notifications.unread');
    });
    Route::get('/api/notifications', [NotificationController::class, 'feed'])->name('notifications.feed');

    // Ferramentas de IA conectadas pelo MCP: a pessoa vê e revoga as próprias autorizações.
    Route::get('/ferramentas-ia', [McpConnectionController::class, 'index'])->name('mcp.connections');
    Route::delete('/ferramentas-ia/{client}', [McpConnectionController::class, 'destroy'])->whereUuid('client')->name('mcp.connections.destroy');

    // Sincronização final com o Monday (Configurações): bloqueada desde os 12 status; o POST só recusa com o motivo.
    Route::middleware('screen:settings')->prefix('/api/final-sync')->name('final-sync.')->group(function () {
        Route::get('/', [FinalSyncController::class, 'show'])->name('show');
        Route::post('/', [FinalSyncController::class, 'store'])->middleware('throttle:10,1')->name('store');
        Route::post('/options', [FinalSyncController::class, 'options'])->middleware('throttle:5,1')->name('options');
    });
});
