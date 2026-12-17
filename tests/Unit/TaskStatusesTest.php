<?php

namespace Tests\Unit;

use App\Support\TaskStatuses;
use PHPUnit\Framework\TestCase;

class TaskStatusesTest extends TestCase
{
    public function test_there_are_exactly_twelve_official_statuses_and_six_allowed_in_a_sprint(): void
    {
        $this->assertCount(12, array_unique(TaskStatuses::OFFICIAL));
        $this->assertSame(['A fazer', 'Em andamento', 'Em QA', 'Bloqueado', 'Concluído', 'Cancelado'], TaskStatuses::SPRINT);
        $this->assertSame(TaskStatuses::OFFICIAL, array_keys(TaskStatuses::COLORS));
    }

    public function test_every_old_name_maps_to_an_official_status(): void
    {
        foreach (TaskStatuses::MAP as $old => $new) {
            $this->assertTrue(TaskStatuses::isOfficial($new), "{$old} → {$new}");
        }
    }

    public function test_canonical_ignores_case_and_accents_and_keeps_official_names(): void
    {
        $this->assertSame('Concluído', TaskStatuses::canonical('implementado'));
        $this->assertSame('Bloqueado', TaskStatuses::canonical('BLOQUEADO'));
        $this->assertSame('Em QA', TaskStatuses::canonical('qa - testes'));
        $this->assertSame('Aguardando informações', TaskStatuses::canonical('Necessita Informacoes'));
        $this->assertSame('Em análise', TaskStatuses::canonical('em analise'));
        $this->assertNull(TaskStatuses::canonical('Status inventado'));
        $this->assertNull(TaskStatuses::canonical(''));
    }

    public function test_every_option_id_resolves_to_an_official_status(): void
    {
        foreach (TaskStatuses::OPTION_IDS as $id => $name) {
            $this->assertNotNull(TaskStatuses::canonical($name), "{$id} → {$name}");
        }
    }

    public function test_same_compares_old_and_new_names(): void
    {
        $this->assertTrue(TaskStatuses::same('Em progresso', 'Em andamento'));
        $this->assertFalse(TaskStatuses::same('Em progresso', 'Em QA'));
        $this->assertFalse(TaskStatuses::same(null, null));
    }

    public function test_only_operational_statuses_are_allowed_in_a_sprint(): void
    {
        $this->assertTrue(TaskStatuses::allowedInSprint('A fazer'));
        $this->assertTrue(TaskStatuses::allowedInSprint('Implementado'));
        $this->assertFalse(TaskStatuses::allowedInSprint('Backlog'));
        $this->assertFalse(TaskStatuses::allowedInSprint('Roadmap'));
        $this->assertFalse(TaskStatuses::allowedInSprint(null));
    }
}
