<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/**
 * Esqueci minha senha: envia o link de redefinição (válido por 60 minutos, uso único) e cria a senha nova. A tela
 * responde igual exista ou não o cadastro, para não revelar quem tem conta.
 */
class PasswordResetController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password', ['minutes' => (int) config('auth.passwords.users.expire', 60)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email']], ['email.required' => 'Informe o e-mail.', 'email.email' => 'Informe um e-mail válido.']);
        $status = Password::sendResetLink(['email' => $data['email']]);
        if (! in_array($status, [Password::RESET_LINK_SENT, Password::INVALID_USER, Password::RESET_THROTTLED], true)) {
            report(new \RuntimeException("Falha ao enviar o link de redefinição de senha: {$status}"));
        }

        return back()->with(['status' => true, 'email' => $data['email']]);
    }

    public function edit(Request $request, string $token): View
    {
        return view('auth.reset-password', ['token' => $token, 'email' => (string) $request->query('email', '')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)->letters()->numbers()],
        ], ['password.confirmed' => 'A confirmação não é igual à nova senha.', ...ProfileController::PASSWORD_MESSAGES]);

        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill(['password' => $password])->setRememberToken(Str::random(60));
            $user->save();
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
            event(new PasswordReset($user));
            Auth::login($user);
        });

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withInput($request->only('email'))->withErrors(['email' => 'Este link expirou ou já foi usado.']);
        }
        $request->session()->regenerate();

        return redirect()->route('home');
    }
}
