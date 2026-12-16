<?php

namespace Database\Factories;

use App\Models\User;
use App\Screen;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'screens' => Screen::cases(),
        ];
    }

    /**
     * Restrict the user to the given dashboard screens.
     */
    public function withScreens(Screen ...$screens): static
    {
        return $this->state(fn (array $attributes) => [
            'screens' => $screens,
        ]);
    }

    /**
     * Allow the user to update cards (status, comments and attachments) from the raw data screen.
     */
    public function canUpdateItems(): static
    {
        return $this->state(fn (array $attributes) => [
            'can_update_items' => true,
        ]);
    }

    /**
     * Allow the user to open support tickets with the Novo Ticket button.
     */
    public function canCreateTickets(): static
    {
        return $this->state(fn (array $attributes) => [
            'can_create_tickets' => true,
        ]);
    }

    /**
     * Maestro Scrum: conduz a planning poker e grava a estimativa no card.
     */
    public function scrumMaster(): static
    {
        return $this->state(fn (array $attributes) => [
            'can_conduct_planning' => true,
        ]);
    }

    /**
     * Time de desenvolvimento: joga a carta com as horas na planning.
     */
    public function estimator(): static
    {
        return $this->state(fn (array $attributes) => [
            'can_estimate_planning' => true,
        ]);
    }

    /**
     * Permissões próprias nas tasks (conjunto único, sem quadro), no lugar do padrão do perfil.
     *
     * @param  list<string>  $actions  ex.: ['view', 'create']
     */
    public function withTaskPermissions(array $actions): static
    {
        return $this->state(fn (array $attributes) => [
            'task_permissions' => $actions,
        ]);
    }

    /**
     * Acesso ao MCP: autoriza ferramentas de IA a consultar o Metrics com o login da pessoa.
     */
    public function mcpUser(): static
    {
        return $this->state(fn (array $attributes) => [
            'can_use_mcp' => true,
        ]);
    }

    /**
     * Gerenciar visões padrão: cria, altera, reordena e exclui as visões da equipe na tela Tarefas.
     */
    public function managesDefaultViews(): static
    {
        return $this->state(fn (array $attributes) => [
            'can_manage_default_views' => true,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    /**
     * Notificações ligadas (desde ontem), com as preferências informadas por cima do padrão.
     *
     * @param  array<string, mixed>  $settings
     */
    public function notifying(array $settings = []): static
    {
        return $this->state(fn (array $attributes) => [
            'notification_settings' => ['enabled' => true, 'channel' => 'platform', 'enabled_at' => now()->subDay()->toIso8601String(), ...$settings],
        ]);
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
