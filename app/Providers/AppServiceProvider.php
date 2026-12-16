<?php

namespace App\Providers;

use App\Models\PassportKey;
use App\Models\TaskComment;
use App\Models\TaskEvent;
use App\Models\User;
use App\Policies\TaskPolicy;
use App\Screen;
use App\Services\BoardAutomationEngine;
use App\Services\MondayMirror;
use App\Services\OwnTaskNotifier;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Guarda o buffer dos avisos das tasks próprias durante a requisição, o comando ou o job.
        $this->app->singleton(OwnTaskNotifier::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('access-screen', fn (User $user, string $screen): bool => $user->canAccessScreen(Screen::from($screen)));
        Gate::define('update-items', fn (User $user): bool => $user->canUpdateItems());
        Gate::define('create-tickets', fn (User $user): bool => $user->canCreateTickets());
        Gate::define('conduct-planning', fn (User $user): bool => $user->canConductPlanning());
        Gate::define('manage-capacity', fn (User $user): bool => $user->canManageCapacity());
        Gate::define('manage-default-views', fn (User $user): bool => $user->canManageDefaultViews());
        // Ação nas tasks (quadro único): `can('task-action', $acao)`. A forma antiga [$quadro, $acao] ignora o quadro.
        Gate::define('task-action', fn (User $user, TaskAction|TaskBoard|string $actionOrBoard, TaskAction|string|null $action = null): bool => TaskPolicy::allows($user, $actionOrBoard, $action));
        // Automações: quem tem a tela Configurações ou pode editar tasks. O quadro, se vier, é ignorado.
        Gate::define('manage-board-automations', fn (User $user, TaskBoard|string|null $board = null): bool => $user->canAccessScreen(Screen::Settings) || TaskPolicy::allows($user, TaskAction::Edit));
        // Colunas e etiquetas (Configurações ou a tabela da tela Quadros): a mesma regra das automações.
        Gate::define('manage-board-columns', fn (User $user, TaskBoard|string|null $board = null): bool => $user->canAccessScreen(Screen::Settings) || TaskPolicy::allows($user, TaskAction::Edit));

        $this->configureOAuth();
        $this->configureMondayMirror();
        $this->configureOwnTaskNotices();
        $this->configureBoardAutomations();

        // O CDN da hospedagem guarda .js e .css por 7 dias; a versão no endereço faz o navegador buscar o arquivo novo após cada deploy.
        URL::macro('versioned', function (string $path): string {
            $file = public_path($path);

            return asset($path).(is_file($file) ? '?v='.filemtime($file) : '');
        });
    }

    /**
     * Espelho Metrics → Monday (config metrics.mirror_to_monday): toda mudança de task já vira uma linha do histórico
     * com a origem, então ouvir a criação dessas linhas cobre campos, responsáveis, sprints, arquivamento e exclusão
     * sem mexer no TaskObserver; os comentários novos entram pelo próprio modelo.
     */
    private function configureMondayMirror(): void
    {
        TaskEvent::created(fn (TaskEvent $event) => app(MondayMirror::class)->record($event));
        TaskComment::created(fn (TaskComment $comment) => app(MondayMirror::class)->recordComment($comment));
    }

    /**
     * Avisos das tasks próprias pelo histórico (sininho, e-mail imediato e canal do Bombeiro): cada linha nova do
     * histórico entra no buffer do OwnTaskNotifier, que avisa uma vez por salvamento depois da resposta.
     */
    private function configureOwnTaskNotices(): void
    {
        TaskEvent::created(fn (TaskEvent $event) => app(OwnTaskNotifier::class)->record($event));
    }

    /**
     * Gatilhos das automações dos quadros que vêm do histórico (pessoa atribuída, comentário criado e checklist
     * concluído); os do salvamento da task ficam no TaskObserver.
     */
    private function configureBoardAutomations(): void
    {
        TaskEvent::created(fn (TaskEvent $event) => app(BoardAutomationEngine::class)->recordEvent($event));
    }

    /**
     * OAuth do MCP (Passport): tela de consentimento em português, validade dos tokens, chaves de assinatura guardadas
     * no banco e limite de chamadas por pessoa.
     */
    private function configureOAuth(): void
    {
        Passport::tokensExpireIn(now()->addMinutes((int) config('mcp.access_token_minutes', 60)));
        Passport::refreshTokensExpireIn(now()->addDays((int) config('mcp.refresh_token_days', 30)));
        Event::listen(AccessTokenCreated::class, function (AccessTokenCreated $event): void {
            Log::info('Autorização OAuth emitida', ['user_id' => $event->userId, 'client_id' => $event->clientId]);
        });

        // Sem a permissão "Acesso ao MCP", a pessoa vê o aviso no lugar do consentimento e o pedido é descartado.
        Passport::authorizationView(function (array $parameters) {
            if (! $parameters['user']->canUseMcp()) {
                $parameters['request']->session()->forget(['authToken', 'authRequest']);

                return response()->view('oauth.forbidden', $parameters, 403);
            }

            return response()->view('oauth.authorize', $parameters);
        });

        // As chaves só são carregadas (ou geradas, na primeira vez) quando o OAuth é usado de fato.
        foreach ([AuthorizationServer::class, ResourceServer::class] as $server) {
            $this->app->beforeResolving($server, function (): void {
                if (config('passport.private_key') && config('passport.public_key')) {
                    return;
                }
                $key = PassportKey::current();
                config(['passport.private_key' => $key->private_key, 'passport.public_key' => $key->public_key]);
            });
        }

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
    }
}
