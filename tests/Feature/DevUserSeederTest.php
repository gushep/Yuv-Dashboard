<?php

namespace Tests\Feature;

use App\Models\User;
use App\Screen;
use Database\Seeders\DevUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DevUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_single_dev_user_with_the_requested_login_and_every_screen(): void
    {
        $this->seed(DevUserSeeder::class);
        $this->seed(DevUserSeeder::class);

        $user = User::sole();
        $this->assertSame('dev@teste.com.br', $user->email);
        $this->assertTrue(Hash::check('Dev#1234', $user->password));
        foreach (Screen::cases() as $screen) {
            $this->assertTrue($user->canAccessScreen($screen), $screen->value);
        }
    }

    public function test_it_creates_nothing_in_production(): void
    {
        $this->app['env'] = 'production';

        (new DevUserSeeder)->run();

        $this->assertDatabaseCount('users', 0);
    }
}
