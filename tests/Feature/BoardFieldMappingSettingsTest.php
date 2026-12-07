<?php

namespace Tests\Feature;

use App\Models\BoardFieldMapping;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BoardFieldMappingSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_admin_saves_edits_and_removes_mappings(): void
    {
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => 'backlog', 'label' => 'Novo']);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => 'backlog', 'label' => 'Em Análise']);
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());
        $payload = ['from_board' => 'tarefas', 'to_board' => 'backlog', 'field' => 'status', 'from_value' => 'Fazendo', 'to_value' => 'Novo'];

        $id = $this->postJson('/api/settings/board-field-mappings', $payload)->assertCreated()->json('mapping.id');
        $this->patchJson("/api/settings/board-field-mappings/{$id}", [...$payload, 'to_value' => 'Em Análise'])->assertOk();
        $this->getJson('/api/settings/board-field-mappings')->assertOk()->assertJsonPath('mappings.0.toValue', 'Em Análise');
        $this->deleteJson("/api/settings/board-field-mappings/{$id}")->assertOk();

        $this->assertDatabaseCount('board_field_mappings', 0);
    }

    public function test_mapping_target_must_exist_in_destination_and_pairs_are_unique(): void
    {
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => 'backlog', 'label' => 'Novo']);
        BoardFieldMapping::factory()->create(['field' => 'status', 'from_value' => 'Fazendo', 'to_value' => 'Novo']);
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());
        $payload = ['from_board' => 'tarefas', 'to_board' => 'backlog', 'field' => 'status', 'from_value' => 'Fazendo', 'to_value' => 'Novo'];

        $this->postJson('/api/settings/board-field-mappings', $payload)->assertUnprocessable()->assertJsonValidationErrors(['from_value']);
        $this->postJson('/api/settings/board-field-mappings', [...$payload, 'from_value' => 'Pronto', 'to_value' => 'Inventado'])->assertUnprocessable()->assertJsonValidationErrors(['to_value']);
        $this->postJson('/api/settings/board-field-mappings', [...$payload, 'to_board' => 'tarefas'])->assertUnprocessable()->assertJsonValidationErrors(['to_board']);
        $this->postJson('/api/settings/board-field-mappings', [...$payload, 'from_value' => 'Pronto', 'to_value' => null])->assertCreated()->assertJsonPath('mapping.toValue', null);
    }

    public function test_mappings_require_the_settings_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->getJson('/api/settings/board-field-mappings')->assertForbidden();
        $this->postJson('/api/settings/board-field-mappings', [])->assertForbidden();
    }
}
