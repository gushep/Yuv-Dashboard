<?php

use App\Http\Middleware\EnsureScreenAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Exceptions\InvalidAuthTokenException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->alias(['screen' => EnsureScreenAccess::class]);
        // Comentário de task é gravado como foi digitado ou colado (espaços e quebras de linha); o "vazio" é conferido na
        // validação (FormRequest), sem mudar o texto.
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->is('api/tasks/*/comments', 'api/task-comments/*'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Consentimento do MCP com pedido já usado ou substituído (outra aba, nova tentativa da ferramenta, clique duplo):
        // reabre a tela com um pedido válido em vez do 403 do Passport. O Laravel entrega o erro já convertido em 403.
        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            if (! $exception->getPrevious() instanceof InvalidAuthTokenException) {
                return null;
            }
            $authorizeUrl = (string) $request->input('authorize_url');
            Log::info('Consentimento do MCP com pedido expirado.', ['user_id' => $request->user()?->getAuthIdentifier(), 'reaberto' => $authorizeUrl !== '']);
            if (str_starts_with($authorizeUrl, route('passport.authorizations.authorize').'?')) {
                return redirect()->to($authorizeUrl);
            }

            return response()->view('oauth.expired', [], 403);
        });
    })->create();
