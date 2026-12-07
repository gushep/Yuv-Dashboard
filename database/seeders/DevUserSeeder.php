<?php

namespace Database\Seeders;

use App\Models\User;
use App\Screen;
use Illuminate\Database\Seeder;

/**
 * Usuário de desenvolvimento com acesso a todas as telas e permissões. Nunca roda em produção.
 */
class DevUserSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('DevUserSeeder não roda em produção.');

            return;
        }

        User::updateOrCreate(['email' => 'dev@teste.com.br'], [
            'name' => 'Dev',
            'password' => 'Dev#1234',
            'screens' => Screen::cases(),
            'can_update_items' => true,
            'can_create_tickets' => true,
            'can_conduct_planning' => true,
            'can_estimate_planning' => true,
            'can_use_mcp' => true,
        ]);
    }
}
