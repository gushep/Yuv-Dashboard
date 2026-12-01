<?php

namespace App\Http\Controllers;

use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use App\Services\MondayService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use RuntimeException;

/**
 * Meu perfil: a pessoa vê e edita os próprios dados (nome, cargo, telefone e pessoa do Monday), troca a foto e a senha.
 * E-mail, telas e permissões continuam com a administração.
 */
class ProfileController extends Controller
{
    private const MONDAY_PEOPLE_CACHE = 'profile.monday-people';

    /** Mensagens das regras da senha nova (o projeto não tem arquivos de tradução). */
    public const PASSWORD_MESSAGES = [
        'password.required' => 'Informe a nova senha.',
        'password.min' => 'A nova senha deve ter pelo menos 10 caracteres.',
        'password.password.letters' => 'A nova senha deve ter letras.',
        'password.password.numbers' => 'A nova senha deve ter números.',
    ];

    public function __construct(private MondayService $monday) {}

    public function show(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $people = $this->mondayPeople();
        // Primeira visita sem vínculo: liga sozinho quando o e-mail do Monday é o mesmo do Metrics.
        if (blank($user->monday_user_id)) {
            $match = collect($people)->firstWhere('email', mb_strtolower((string) $user->email));
            if ($match !== null) {
                $user->forceFill(['monday_user_id' => $match['id'], 'monday_user_name' => $match['name']])->save();
            }
        }

        return view('account.profile', [
            'user' => $user,
            'mondayPeople' => $people,
            'screens' => collect($user->screenValues())->map(fn (string $screen): Screen => Screen::from($screen)),
            'permissions' => [
                'Atualizar cards' => (bool) $user->can_update_items,
                'Abrir tickets' => (bool) $user->can_create_tickets,
                'Conduzir planning (Maestro Scrum)' => (bool) $user->can_conduct_planning,
                'Estimar na planning' => (bool) $user->can_estimate_planning,
                'Acesso ao MCP' => (bool) $user->can_use_mcp,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $mondayPeople = $this->mondayPeople();
        $people = array_values(array_filter([...array_column($mondayPeople, 'id'), (string) $user->monday_user_id]));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9()+\-\s.]*$/'],
            'monday_user_id' => ['nullable', 'string', 'max:32', $people === [] ? 'regex:/^\d+$/' : Rule::in($people)],
        ], [
            'name.required' => 'Informe o nome.',
            'phone.regex' => 'O telefone aceita só números, espaços, parênteses, + e -.',
            'monday_user_id.in' => 'Escolha uma pessoa da lista do Monday.',
        ]);
        // O nome da pessoa no Monday liga a foto às telas, que mostram os nomes do Monday.
        $person = collect($mondayPeople)->firstWhere('id', (string) ($data['monday_user_id'] ?? ''));
        $data['monday_user_name'] = blank($data['monday_user_id'] ?? null) ? null : ($person['name'] ?? $user->monday_user_name);
        $user->update($data);

        return redirect()->route('profile.show')->with('status', 'Perfil atualizado.');
    }

    public function storeAvatar(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $request->validate(['avatar' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=64,min_height=64']], [
            'avatar.required' => 'Escolha uma foto.',
            'avatar.image' => 'A foto deve ser JPG, PNG ou WebP.',
            'avatar.mimes' => 'A foto deve ser JPG, PNG ou WebP.',
            'avatar.max' => 'A foto deve ter até 2 MB.',
            'avatar.dimensions' => 'A foto deve ter pelo menos 64 × 64 pixels.',
        ]);
        $file = $request->file('avatar');
        DB::transaction(function () use ($user, $file): void {
            $user->avatar()->updateOrCreate([], ['mime' => (string) $file->getMimeType(), 'data' => (string) file_get_contents($file->getRealPath())]);
            $user->forceFill(['avatar_updated_at' => now()])->save();
        });

        return redirect()->route('profile.show')->with('status', 'Foto atualizada.');
    }

    public function destroyAvatar(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        DB::transaction(function () use ($user): void {
            $user->avatar()->delete();
            $user->forceFill(['avatar_updated_at' => null])->save();
        });

        return redirect()->route('profile.show')->with('status', 'Foto removida.');
    }

    /**
     * Foto de perfil de qualquer pessoa, para quem está logado (aparece no menu e nas telas do time).
     */
    public function avatar(User $user): Response
    {
        $avatar = $user->avatar()->first();
        abort_if($avatar === null, 404);

        return response((string) $avatar->data, 200, [
            'Content-Type' => $avatar->mime,
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(10)->letters()->numbers()],
            'logout_other_devices' => ['nullable', 'boolean'],
        ], [
            'current_password.required' => 'Informe a senha atual.',
            'current_password.current_password' => 'A senha atual não confere.',
            'password.confirmed' => 'A confirmação não é igual à nova senha.',
            'password.different' => 'A nova senha deve ser diferente da atual.',
            ...self::PASSWORD_MESSAGES,
        ]);
        $user->forceFill(['password' => $data['password']]);
        if ($request->boolean('logout_other_devices')) {
            $user->setRememberToken(Str::random(60));
        }
        $user->save();
        if ($request->boolean('logout_other_devices')) {
            DB::table('sessions')->where('user_id', $user->getKey())->where('id', '!=', $request->session()->getId())->delete();
        }

        return redirect()->route('profile.show')->with('status', 'Senha alterada.');
    }

    /**
     * Pessoas ativas do Monday para o vínculo (guardadas por uma hora). Sem Monday configurado ou fora do ar, lista vazia.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    private function mondayPeople(): array
    {
        $connection = MondayConnection::current();
        if (blank($connection->token)) {
            return [];
        }
        $cached = Cache::get(self::MONDAY_PEOPLE_CACHE);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $people = $this->monday->usersWithEmail((string) $connection->token);
        } catch (ConnectionException|RuntimeException $exception) {
            Log::warning('Falha ao listar as pessoas do Monday para o perfil.', ['error' => $exception->getMessage()]);

            return [];
        }
        Cache::put(self::MONDAY_PEOPLE_CACHE, $people, now()->addHour());

        return $people;
    }
}
