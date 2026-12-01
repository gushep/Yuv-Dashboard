<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_links_to_forgot_password(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Esqueci minha senha')->assertSee(route('password.request'));
    }

    public function test_registered_email_receives_the_reset_link(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ana@yuv.com.br']);

        $this->post(route('password.email'), ['email' => 'ana@yuv.com.br'])->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_unknown_email_gets_the_same_answer_and_nothing_is_sent(): void
    {
        Notification::fake();

        $this->post(route('password.email'), ['email' => 'ninguem@yuv.com.br'])->assertSessionHas('status');

        Notification::assertNothingSent();
    }

    public function test_link_creates_the_new_password_logs_in_and_works_only_once(): void
    {
        $user = User::factory()->create(['email' => 'ana@yuv.com.br', 'password' => 'senha-antiga-1']);
        $token = Password::createToken($user);
        $payload = ['token' => $token, 'email' => 'ana@yuv.com.br', 'password' => 'senha-nova-2026', 'password_confirmation' => 'senha-nova-2026'];

        $this->post(route('password.update'), $payload)->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Hash::check('senha-nova-2026', $user->fresh()->password));

        auth()->logout();
        $this->post(route('password.update'), [...$payload, 'password' => 'outra-senha-9', 'password_confirmation' => 'outra-senha-9'])
            ->assertSessionHasErrors(['email' => 'Este link expirou ou já foi usado.']);
    }

    public function test_expired_link_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'ana@yuv.com.br']);
        $token = Password::createToken($user);
        $this->travel(61)->minutes();

        $this->post(route('password.update'), ['token' => $token, 'email' => 'ana@yuv.com.br', 'password' => 'senha-nova-2026', 'password_confirmation' => 'senha-nova-2026'])
            ->assertSessionHasErrors(['email' => 'Este link expirou ou já foi usado.']);
    }
}
