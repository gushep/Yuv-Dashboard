<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ResetPasswordNotification;
use App\Observers\UserObserver;
use App\Screen;
use App\Support\NotificationPreferences;
use App\TaskAction;
use App\TaskBoard;
use App\Theme;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * @property Collection<int, Screen>|null $screens
 * @property Theme $theme
 * @property bool $can_use_mcp
 * @property bool $can_manage_default_views
 * @property string|null $job_title
 * @property string|null $phone
 * @property Carbon|null $avatar_updated_at
 * @property string|null $monday_user_id
 * @property string|null $monday_user_name
 * @property array<string, mixed>|null $notification_settings
 * @property list<string>|null $task_permissions
 */
#[Fillable(['name', 'email', 'password', 'screens', 'can_update_items', 'can_create_tickets', 'can_conduct_planning', 'can_estimate_planning', 'can_use_mcp', 'can_manage_default_views', 'task_permissions', 'job_title', 'phone', 'monday_user_id', 'monday_user_name'])]
#[Hidden(['password', 'remember_token'])]
#[ObservedBy(UserObserver::class)]
class User extends Authenticatable implements OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Sem a permissão de MCP (retirada ou usuário excluído), as ferramentas de IA autorizadas perdem o acesso na hora.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user): void {
            if ($user->wasChanged('can_use_mcp') && ! $user->can_use_mcp) {
                $user->revokeMcpAccess();
            }
        });
        static::deleting(fn (User $user) => $user->revokeMcpAccess());
    }

    /**
     * Usuário novo começa no tema claro, como a coluna do banco.
     *
     * @var array<string, string>
     */
    protected $attributes = ['theme' => 'light'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'screens' => AsEnumCollection::of(Screen::class),
            'can_update_items' => 'boolean',
            'can_create_tickets' => 'boolean',
            'can_conduct_planning' => 'boolean',
            'can_estimate_planning' => 'boolean',
            'can_use_mcp' => 'boolean',
            'can_manage_default_views' => 'boolean',
            'theme' => Theme::class,
            'notification_settings' => 'array',
            'avatar_updated_at' => 'datetime',
        ];
    }

    /**
     * Permissões próprias nas tasks, uma lista só de ações (null = padrão do perfil). Ao gravar, descarta ações
     * desconhecidas, ordena e inclui "ver" quando houver qualquer outra ação.
     *
     * @return Attribute<list<string>|null, array<int, mixed>|null>
     */
    protected function taskPermissions(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?array => $value === null ? null : json_decode($value, true),
            set: fn (?array $value): ?string => $value === null ? null : json_encode(self::normalizeTaskPermissions($value)),
        );
    }

    /**
     * @param  array<int, mixed>  $permissions
     * @return list<string>
     */
    public static function normalizeTaskPermissions(array $permissions): array
    {
        $actions = array_values(array_filter(TaskAction::cases(), fn (TaskAction $action): bool => in_array($action->value, $permissions, true)));
        if ($actions !== [] && ! in_array(TaskAction::View, $actions, true)) {
            array_unshift($actions, TaskAction::View);
        }

        return array_map(fn (TaskAction $action): string => $action->value, $actions);
    }

    /**
     * @return HasOne<UserAvatar, $this>
     */
    public function avatar(): HasOne
    {
        return $this->hasOne(UserAvatar::class);
    }

    /**
     * Fotos de perfil por nome, para as telas trocarem as iniciais pela foto. Vale o nome no Metrics e o da pessoa
     * vinculada no Monday (as telas mostram os nomes do Monday), sem acento e em minúsculas.
     *
     * @return array<string, string>
     */
    public static function avatarMap(): array
    {
        $map = [];
        foreach (self::query()->whereNotNull('avatar_updated_at')->get(['id', 'name', 'monday_user_name', 'avatar_updated_at']) as $user) {
            foreach (array_filter([$user->name, $user->monday_user_name]) as $name) {
                $map[self::nameKey($name)] = (string) $user->avatarUrl();
            }
        }

        return $map;
    }

    /** Chave de comparação de nomes: sem acento, minúsculas e espaços simples (igual à do public/avatars.js). */
    public static function nameKey(string $name): string
    {
        return (string) preg_replace('/\s+/', ' ', mb_strtolower(trim(Str::ascii($name))));
    }

    public function notificationPreferences(): NotificationPreferences
    {
        return NotificationPreferences::fromArray($this->notification_settings);
    }

    public function saveNotificationPreferences(NotificationPreferences $preferences): void
    {
        $this->forceFill(['notification_settings' => $preferences->toArray()])->save();
    }

    /** Endereço da foto de perfil, com a versão para o navegador não mostrar a antiga depois de trocar. */
    public function avatarUrl(): ?string
    {
        return $this->avatar_updated_at ? route('avatars.show', ['user' => $this->getKey(), 'v' => $this->avatar_updated_at->timestamp]) : null;
    }

    /** Iniciais do nome, mostradas quando não há foto. */
    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last) ?: '?';
    }

    /**
     * E-mail de redefinição de senha em português, com o modelo do Metrics.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Atualizar cards no Monday (status, comentários e anexos) exige a tela Tarefas e a permissão específica.
     */
    public function canUpdateItems(): bool
    {
        return $this->can_update_items && $this->canAccessScreen(Screen::RawData);
    }

    /**
     * Ação sobre as tasks do Metrics. Exige a tela Tarefas e a ação liberada para a pessoa (ver taskPermissionList()).
     * O Metrics é um quadro único: a forma antiga canPerformTaskAction($quadro, $acao) continua aceita e ignora o
     * quadro.
     *
     * @deprecated O quadro no primeiro argumento é ignorado; passe só a ação.
     */
    public function canPerformTaskAction(TaskAction|TaskBoard $actionOrBoard, ?TaskAction $action = null): bool
    {
        $action ??= $actionOrBoard instanceof TaskAction ? $actionOrBoard : null;

        return $action !== null && $this->canAccessScreen(Screen::RawData) && in_array($action->value, $this->taskPermissionList(), true);
    }

    /**
     * Ações liberadas nas tasks, sem considerar a tela. Sem permissões próprias vale o padrão do perfil: quem tem
     * "Atualizar cards" faz tudo; os demais só veem e comentam.
     *
     * @return list<string>
     */
    public function taskPermissionList(): array
    {
        if ($this->hasCustomTaskPermissions()) {
            return self::normalizeTaskPermissions($this->task_permissions);
        }

        return $this->can_update_items ? TaskAction::values() : array_map(fn (TaskAction $action): string => $action->value, TaskAction::readOnlyDefaults());
    }

    /** A administração marcou permissões próprias nas tasks, em vez do padrão do perfil. */
    public function hasCustomTaskPermissions(): bool
    {
        return $this->task_permissions !== null;
    }

    /**
     * Publica a resolução de uma ação da Daily no card do Monday: vale a permissão "Atualizar cards", sem depender
     * da tela Tarefas (o acesso à Daily já é conferido na rota).
     */
    public function canPublishDailyResolutions(): bool
    {
        return (bool) $this->can_update_items;
    }

    /**
     * Abrir tickets exige a permissão específica e uma das telas que têm o botão Novo Ticket.
     */
    public function canCreateTickets(): bool
    {
        return $this->can_create_tickets && ($this->canAccessScreen(Screen::RawData) || $this->canAccessScreen(Screen::Firefighter));
    }

    /**
     * Maestro Scrum: escolhe o card, revela os votos e grava a estimativa escolhida no Monday. Exige a tela Planning.
     */
    public function canConductPlanning(): bool
    {
        return $this->can_conduct_planning && $this->canAccessScreen(Screen::Planning);
    }

    /** Facilitador da Sprint Review (conduz e marca o aceite das entregas): o Maestro Scrum, com acesso à tela. */
    public function canFacilitateReviews(): bool
    {
        return $this->can_conduct_planning && $this->canAccessScreen(Screen::SprintReview);
    }

    /** Facilitador da retrospectiva: o Maestro Scrum, com acesso à tela Sprint Retrospective. */
    public function canFacilitateRetrospectives(): bool
    {
        return $this->can_conduct_planning && $this->canAccessScreen(Screen::SprintRetrospective);
    }

    /**
     * Maestro Scrum também é quem ajusta as horas de cada pessoa no Capacity e a reserva de suporte no Consumo de
     * horas. Não depende da tela Planning; a tela de cada ajuste é conferida na rota.
     */
    public function canManageCapacity(): bool
    {
        return (bool) $this->can_conduct_planning;
    }

    /**
     * Joga a carta com as horas na planning: é o time de desenvolvimento. Quem só tem a tela assiste à mesa.
     */
    public function canEstimatePlanning(): bool
    {
        return $this->can_estimate_planning && $this->canAccessScreen(Screen::Planning);
    }

    /**
     * Acesso ao MCP: autoriza ferramentas de IA (Claude, Gemini, ChatGPT) a consultar o Metrics com o login da pessoa.
     */
    public function canUseMcp(): bool
    {
        return (bool) $this->can_use_mcp;
    }

    /**
     * Gerenciar visões padrão: cria, altera, renomeia, reordena e exclui as visões da equipe na tela Tarefas.
     */
    public function canManageDefaultViews(): bool
    {
        return $this->can_manage_default_views && $this->canAccessScreen(Screen::RawData);
    }

    /**
     * Revoga os tokens de acesso e de renovação das ferramentas de IA autorizadas pela pessoa (todas, ou só a informada).
     */
    public function revokeMcpAccess(?string $clientId = null): int
    {
        $tokenIds = Token::query()->where('user_id', $this->getKey())->where('revoked', false)
            ->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))->pluck('id');
        if ($tokenIds->isEmpty()) {
            return 0;
        }
        Token::query()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        RefreshToken::query()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
        Log::info('Autorizações MCP revogadas', ['user_id' => $this->getKey(), 'client_id' => $clientId, 'tokens' => $tokenIds->count()]);

        return $tokenIds->count();
    }

    /**
     * Acesso a uma tela liberada para a pessoa. Indicadores Scrum é só do Maestro Scrum: além da tela, exige a
     * permissão de conduzir a planning (vale para o menu, o endereço da tela e as rotas).
     */
    public function canAccessScreen(Screen $screen): bool
    {
        if ($screen === Screen::ScrumIndicators && ! $this->can_conduct_planning) {
            return false;
        }

        return (bool) $this->screens?->contains($screen);
    }

    /**
     * Telas liberadas, na ordem do menu lateral.
     *
     * @return list<string>
     */
    public function screenValues(): array
    {
        return array_values(array_filter(Screen::values(), fn (string $value): bool => $this->canAccessScreen(Screen::from($value))));
    }
}
