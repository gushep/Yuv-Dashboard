<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_sent_to_login(): void
    {
        $this->get(route('profile.show'))->assertRedirect(route('login'));
    }

    public function test_person_updates_name_job_title_phone_and_monday_person_but_not_email(): void
    {
        $user = User::factory()->create(['email' => 'ana@yuv.com.br']);

        $this->actingAs($user)->put(route('profile.update'), [
            'name' => 'Ana Souza', 'job_title' => 'QA', 'phone' => '(11) 9 1234-5678', 'monday_user_id' => '777', 'email' => 'outro@yuv.com.br',
        ])->assertRedirect(route('profile.show'))->assertSessionHas('status', 'Perfil atualizado.');

        $user->refresh();
        $this->assertSame(['Ana Souza', 'QA', '(11) 9 1234-5678', '777', 'ana@yuv.com.br'], [$user->name, $user->job_title, $user->phone, $user->monday_user_id, $user->email]);
    }

    public function test_phone_with_letters_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('profile.update'), ['name' => 'Ana', 'phone' => 'ligar depois'])
            ->assertSessionHasErrors(['phone' => 'O telefone aceita só números, espaços, parênteses, + e -.']);
    }

    public function test_profile_page_shows_the_person_data_and_access(): void
    {
        $user = User::factory()->canUpdateItems()->create(['name' => 'Ana Souza', 'job_title' => 'QA']);

        $this->actingAs($user)->get(route('profile.show'))->assertOk()
            ->assertSee('Ana Souza')->assertSee('Atualizar cards')->assertSee('Alterar senha');
    }

    public function test_photo_is_stored_in_the_database_replacing_the_previous_one_and_can_be_removed(): void
    {
        $user = User::factory()->create(['name' => 'Ana Souza', 'monday_user_name' => 'Ana S.']);

        $this->actingAs($user)->post(route('profile.avatar.store'), ['avatar' => UploadedFile::fake()->image('a.png', 200, 200)])->assertRedirect(route('profile.show'));
        $this->actingAs($user)->post(route('profile.avatar.store'), ['avatar' => UploadedFile::fake()->image('b.webp', 300, 300)]);

        $this->assertDatabaseCount('user_avatars', 1);
        $this->get(route('avatars.show', $user))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame(['ana souza', 'ana s.'], array_keys(User::avatarMap()));

        $this->delete(route('profile.avatar.destroy'))->assertRedirect(route('profile.show'));
        $this->assertDatabaseCount('user_avatars', 0);
        $this->assertNull($user->fresh()->avatar_updated_at);
        $this->get(route('avatars.show', $user))->assertNotFound();
    }

    public function test_photo_over_two_megabytes_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('profile.avatar.store'), ['avatar' => UploadedFile::fake()->image('a.png', 200, 200)->size(3000)])
            ->assertSessionHasErrors(['avatar' => 'A foto deve ter até 2 MB.']);
        $this->assertDatabaseCount('user_avatars', 0);
    }

    public function test_password_changes_and_other_sessions_are_ended(): void
    {
        $user = User::factory()->create(['password' => 'senha-antiga-1']);
        DB::table('sessions')->insert(['id' => 'outro-aparelho', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($user)->put(route('profile.password.update'), [
            'current_password' => 'senha-antiga-1', 'password' => 'senha-nova-2026', 'password_confirmation' => 'senha-nova-2026', 'logout_other_devices' => '1',
        ])->assertRedirect(route('profile.show'))->assertSessionHas('status', 'Senha alterada.');

        $this->assertTrue(Hash::check('senha-nova-2026', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'outro-aparelho']);
    }

    public function test_wrong_current_password_keeps_the_old_one(): void
    {
        $user = User::factory()->create(['password' => 'senha-antiga-1']);

        $this->actingAs($user)->put(route('profile.password.update'), [
            'current_password' => 'errada', 'password' => 'senha-nova-2026', 'password_confirmation' => 'senha-nova-2026',
        ])->assertSessionHasErrors(['current_password' => 'A senha atual não confere.']);

        $this->assertTrue(Hash::check('senha-antiga-1', $user->fresh()->password));
    }

    public function test_new_password_without_numbers_is_refused(): void
    {
        $user = User::factory()->create(['password' => 'senha-antiga-1']);

        $this->actingAs($user)->put(route('profile.password.update'), [
            'current_password' => 'senha-antiga-1', 'password' => 'somente-letras', 'password_confirmation' => 'somente-letras',
        ])->assertSessionHasErrors(['password' => 'A nova senha deve ter números.']);
    }
}
