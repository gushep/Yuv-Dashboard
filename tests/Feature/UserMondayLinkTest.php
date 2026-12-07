<?php

namespace Tests\Feature;

use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UserMondayLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_works_locally_without_querying_monday_or_changing_legacy_link(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        MondayConnection::current()->update(['token' => 'credencial-legada']);
        $user = User::factory()->create(['monday_user_id' => '77', 'monday_user_name' => 'Nome antigo']);

        $this->actingAs($user)->get('/perfil')->assertOk()->assertDontSee('name="monday_user_id"', false);
        $this->put('/perfil', ['name' => 'Nome atual', 'monday_user_id' => '999'])->assertRedirect('/perfil');

        $this->assertSame(['77', 'Nome antigo', 'Nome atual'], [$user->fresh()->monday_user_id, $user->fresh()->monday_user_name, $user->fresh()->name]);
        Http::assertNothingSent();
    }

    public function test_renaming_a_local_user_keeps_existing_capacity_available(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $user = User::factory()->create(['name' => 'Ana antiga']);
        MondayConnection::current()->update(['capacity_overrides' => ['20|Ana antiga' => 1200]]);

        $this->actingAs($user)->put('/perfil', ['name' => 'Ana atual'])->assertRedirect('/perfil');

        $this->assertSame(['20|Ana antiga' => 1200, '20|Ana atual' => 1200], MondayConnection::current()->capacity_overrides);
    }

    public function test_profile_links_only_the_active_monday_account_with_the_same_email(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        MondayConnection::current()->update(['token' => 'credencial-legada']);
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['users' => [
            ['id' => '77', 'name' => 'Nome no Monday', 'email' => 'ANA@example.test', 'enabled' => true],
            ['id' => '88', 'name' => 'Outra pessoa', 'email' => 'outra@example.test', 'enabled' => true],
        ]]])]);
        $user = User::factory()->create(['email' => 'ana@example.test']);

        $this->actingAs($user)->get('/perfil')->assertOk()->assertSee('Vincular minha conta do Monday');
        Http::assertNothingSent();

        $this->post('/perfil/vincular-monday', ['monday_user_id' => '88'])->assertRedirect('/perfil')->assertSessionHasNoErrors();
        $this->assertSame(['77', 'Nome no Monday'], [$user->fresh()->monday_user_id, $user->fresh()->monday_user_name]);
        $this->get('/perfil')->assertOk()->assertSee('Conta vinculada: Nome no Monday')->assertDontSee('Vincular minha conta do Monday');
        Http::assertSentCount(1);
    }

    public function test_profile_cannot_claim_an_inactive_or_already_linked_monday_identity(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        MondayConnection::current()->update(['token' => 'credencial-legada']);
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['users' => [
            ['id' => '77', 'name' => 'Ativa', 'email' => 'ativa@example.test', 'enabled' => true],
            ['id' => '88', 'name' => 'Inativa', 'email' => 'inativa@example.test', 'enabled' => false],
        ]]])]);
        User::factory()->create(['monday_user_id' => '77']);

        foreach (['ativa@example.test', 'inativa@example.test'] as $email) {
            $user = User::factory()->create(['email' => $email]);
            $this->actingAs($user)->post('/perfil/vincular-monday')->assertRedirect('/perfil')->assertSessionHasErrors('monday');
            $this->assertNull($user->fresh()->monday_user_id);
        }
    }

    public function test_accounts_with_custom_board_access_can_be_created_without_monday_identity(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $admin = User::factory()->withScreens(Screen::Users)->create();

        $this->actingAs($admin)->postJson('/api/users', ['name' => 'Pessoa local', 'email' => 'local@example.test', 'password' => 'senha-segura-123', 'screens' => ['raw'], 'board_permissions' => ['tarefas' => ['view', 'comment']]])
            ->assertCreated()->assertJsonPath('user.boardPermissions.tarefas', ['view', 'comment']);

        $user = User::query()->where('email', 'local@example.test')->sole();
        $this->assertNull($user->monday_user_id);
        $this->assertSame([], $user->boardPermissionMap()['funil']);
    }
}
