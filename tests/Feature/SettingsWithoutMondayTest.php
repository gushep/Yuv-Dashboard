<?php

namespace Tests\Feature;

use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use App\Support\TeamRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SettingsWithoutMondayTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_and_local_people_work_without_token_or_monday_link(): void
    {
        config(['metrics.tasks_source' => 'metrics', 'metrics.mirror_to_monday' => false]);
        Http::preventStrayRequests();
        $user = User::factory()->withScreens(Screen::Settings)->create(['name' => 'Ana local']);

        $this->actingAs($user)->getJson('/api/settings-source')->assertOk()
            ->assertJsonPath('source', 'metrics')->assertJsonPath('showMondayIntegration', false);
        $this->getJson('/api/monday-users')->assertOk()->assertJsonPath('users.0.id', (string) $user->id)->assertJsonPath('users.0.name', 'Ana local');
        $this->postJson('/api/metric-settings', ['capacityHours' => 72, 'team' => [['id' => (string) $user->id, 'group' => 'fullstack']]])
            ->assertOk()->assertJsonPath('metrics.team.0.name', 'Ana local');

        $this->assertSame('metrics', MondayConnection::current()->metric_settings['peopleSource']);
        Http::assertNothingSent();
    }

    public function test_legacy_names_and_capacity_resolve_without_modifying_stored_values(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $user = User::factory()->create(['name' => 'Ana local', 'monday_user_id' => '77', 'monday_user_name' => 'Ana antiga']);
        $connection = MondayConnection::current();
        $connection->update(['metric_settings' => ['capacityHours' => 80, 'team' => [['id' => '77', 'name' => 'Ana antiga', 'group' => 'projects']]], 'capacity_overrides' => ['20|Ana antiga' => 1200]]);

        $settings = $connection->metricSettings();
        $overrides = $connection->resolvedCapacityOverrides();

        $this->assertSame([['id' => (string) $user->id, 'name' => 'Ana local', 'group' => 'projects']], $settings['team']);
        $this->assertSame(1200, $overrides['20|Ana local']);
        $this->assertSame(['20|Ana antiga' => 1200], $connection->fresh()->capacity_overrides);
        $this->assertSame('77', $connection->fresh()->metric_settings['team'][0]['id']);
    }

    public function test_resolving_legacy_capacity_preserves_an_existing_local_override(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        User::factory()->create(['name' => 'Ana local', 'monday_user_name' => 'Ana antiga']);
        $connection = MondayConnection::current();
        $connection->update(['capacity_overrides' => ['20|Ana antiga' => 1200, '20|Ana local' => 2400]]);

        $this->assertSame(2400, $connection->resolvedCapacityOverrides()['20|Ana local']);
    }

    public function test_unmatched_people_are_reported_for_review_instead_of_creating_accounts(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $user = User::factory()->withScreens(Screen::Settings)->create();
        MondayConnection::current()->update(['metric_settings' => ['team' => [['id' => '88', 'name' => 'Sem conta', 'group' => 'fullstack']]]]);

        $this->actingAs($user)->getJson('/api/settings-source')->assertOk()->assertJsonPath('unresolvedPeople.0.name', 'Sem conta');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_settings_reject_unknown_local_people_and_require_settings_screen(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $user = User::factory()->withScreens(Screen::Settings)->create();
        $this->actingAs($user)->postJson('/api/metric-settings', ['capacityHours' => 80, 'team' => [['id' => '99999', 'name' => 'Fantasma', 'group' => 'fullstack']]])->assertUnprocessable()->assertJsonValidationErrors('team.0.id');

        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())->getJson('/api/settings-source')->assertForbidden();
    }

    public function test_local_team_ids_do_not_reassign_a_deleted_member_to_someone_with_the_same_name(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        User::factory()->create(['name' => 'Ana local']);
        $connection = MondayConnection::current();
        $connection->update(['metric_settings' => ['peopleSource' => 'metrics', 'team' => [['id' => '99999', 'name' => 'Ana local', 'group' => 'fullstack']]]]);

        $this->assertSame('legacy-99999', $connection->metricSettings()['team'][0]['id']);
    }

    public function test_saved_credentials_do_not_trigger_network_calls_in_local_settings_or_people(): void
    {
        config(['metrics.tasks_source' => 'metrics', 'metrics.mirror_to_monday' => true]);
        Http::preventStrayRequests();
        MondayConnection::current()->update(['token' => 'credencial-legada', 'board_id' => '100']);
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());

        $this->getJson('/api/settings-source')->assertOk()->assertJsonPath('showMondayIntegration', true);
        $this->getJson('/api/monday-users')->assertOk()->assertJsonPath('source', 'metrics');

        Http::assertNothingSent();
    }

    public function test_saving_only_capacity_does_not_rewrite_legacy_team_ids_as_local_ids(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $user = User::factory()->withScreens(Screen::Settings)->create(['name' => 'Ana local', 'monday_user_id' => '77']);
        MondayConnection::current()->update(['metric_settings' => ['team' => [['id' => '77', 'name' => 'Ana antiga', 'group' => 'fullstack']]]]);

        $this->actingAs($user)->postJson('/api/metric-settings', ['capacityHours' => 72])->assertOk()->assertJsonPath('metrics.team.0.name', 'Ana local');

        $this->assertSame('77', MondayConnection::current()->metric_settings['team'][0]['id']);
    }

    public function test_local_capacity_wins_when_legacy_alias_differs_only_in_case(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        User::factory()->create(['name' => 'ANA', 'monday_user_name' => 'Ana']);
        $connection = MondayConnection::current();
        $connection->update(['capacity_overrides' => ['20|Ana' => 1200, '20|ANA' => 2400]]);

        $resolved = $connection->resolvedCapacityOverrides();

        $this->assertSame(['20|ANA' => 2400], $resolved);
        $this->assertSame(2400, (new TeamRules($connection->metricSettings()))->capacityMinutes($resolved, 20, 'ANA'));
        $this->assertSame(['20|Ana' => 1200, '20|ANA' => 2400], $connection->fresh()->capacity_overrides);
    }

    public function test_monday_mode_keeps_original_team_ids_and_capacity(): void
    {
        config(['metrics.tasks_source' => 'monday']);
        User::factory()->create(['name' => 'Ana local', 'monday_user_id' => '77']);
        $connection = MondayConnection::current();
        $connection->update(['metric_settings' => ['team' => [['id' => '77', 'name' => 'Ana antiga', 'group' => 'fullstack']]], 'capacity_overrides' => ['20|Ana antiga' => 1200]]);

        $this->assertSame('77', $connection->metricSettings()['team'][0]['id']);
        $this->assertSame(['20|Ana antiga' => 1200], $connection->resolvedCapacityOverrides());
    }
}
