<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\CeremonyActionNotification;
use App\Notifications\DailyDigestNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\TaskChangesMail;
use App\Notifications\TaskCommentMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Tests\TestCase;

class NotificationEmailsTest extends TestCase
{
    use RefreshDatabase;

    private const CHANGE = [
        'kind' => 'status', 'item_id' => '901', 'item_name' => 'Persistência de Filtros', 'item_url' => 'https://monday.com/boards/123/pulses/901',
        'field' => 'Status', 'from' => 'Backlog', 'to' => 'Em progresso', 'text' => 'Subi em QA.', 'actor' => 'Bruno', 'occurred_at' => '2026-12-01T10:42:00-03:00',
    ];

    public function test_task_change_email_shows_the_previous_and_new_value_and_the_stop_link(): void
    {
        $this->assertEmail(new TaskChangesMail(['id' => '901', 'name' => 'Persistência de Filtros', 'url' => self::CHANGE['item_url'], 'details' => 'Tarefas · Sprint 21'], [self::CHANGE], true),
            '[Metrics] Status alterado: Persistência de Filtros', ['Backlog', 'Em progresso', 'Bruno · 01/12/2026 10:42', 'Abrir no Metrics', 'Parar de receber']);
    }

    public function test_comment_email_shows_the_author_and_the_text(): void
    {
        $this->assertEmail(new TaskCommentMail([...self::CHANGE, 'kind' => 'comment'], true), '[Metrics] Bruno comentou em: Persistência de Filtros', ['Subi em QA.', 'Responder no Metrics']);
    }

    public function test_ceremony_email_shows_the_action_and_the_due_date(): void
    {
        $this->assertEmail(new CeremonyActionNotification([
            'source' => 'retro', 'event' => 'due_tomorrow', 'action_id' => 1, 'description' => 'Revisar critérios de aceite', 'actor' => '', 'due_date' => '2026-12-05',
            'context' => 'Retro da Sprint 20', 'item_name' => '', 'url' => 'http://localhost/sprint-retrospective', 'occurred_at' => '2026-12-04T08:00:00-03:00',
        ], ['mail']), '[Metrics] Ação da Retrospectiva vence amanhã: Revisar critérios de aceite', ['Prazo: 05/12/2026', 'Abrir a Retrospectiva']);
    }

    public function test_digest_email_lists_each_section(): void
    {
        $this->assertEmail(new DailyDigestNotification([
            'period' => 'ontem (01/12)', 'scopeAll' => true, 'hourLabel' => '08:00',
            'status' => [['item_name' => 'Persistência de Filtros', 'item_url' => self::CHANGE['item_url'], 'from' => 'Backlog', 'to' => 'QA - Testes', 'actor' => 'Bruno', 'at' => '01/12 15:00', 'count' => 2]],
            'changes' => [['item_name' => 'Grid de mídias', 'item_url' => '', 'field' => 'Prioridade', 'from' => 'Média', 'to' => 'Alta', 'actor' => 'Ana']],
            'comments' => [['item_name' => 'Grid de mídias', 'item_url' => '', 'count' => 2, 'authors' => 'Ana']],
            'actions' => [['label' => 'Vence hoje', 'description' => 'Atualizar a documentação', 'context' => 'Retro da Sprint 19', 'late' => false]],
        ]), '[Metrics] Resumo de ontem (01/12): 1 task mudou de status',
            ['Mudanças de status', 'QA - Testes', '2 mudanças no período', 'Outras alterações', 'prioridade Média → Alta', 'Comentários', 'Suas ações da Daily e da Retro', 'Vence hoje', 'Todas as tasks do quadro Tarefas']);
    }

    public function test_reset_password_email_has_the_link_and_the_validity(): void
    {
        $user = User::factory()->create(['email' => 'ana@yuv.com.br']);
        $this->assertEmail(new ResetPasswordNotification('token-123'), '[Metrics] Redefinir sua senha', [route('password.reset', ['token' => 'token-123', 'email' => 'ana@yuv.com.br']), 'vale por 60 minutos'], $user);
    }

    /**
     * @param  list<string>  $texts
     */
    private function assertEmail(Notification $notification, string $subject, array $texts, ?User $user = null): void
    {
        $user ??= User::factory()->create();
        $mail = $notification->toMail($user);
        $html = (string) $mail->render();

        $this->assertSame($subject, $mail->subject);
        foreach ($texts as $text) {
            $this->assertStringContainsString(e($text), $html);
        }
    }
}
