<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TaskCommentApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pessoa com a tela Tarefas, "Atualizar cards" e notificações ligadas.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function editor(array $attributes = []): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->notifying()->create($attributes);
    }

    public function test_comments_are_listed_by_creation_time_then_id_descending(): void
    {
        $task = Task::factory()->create();
        $recent = now()->subHour();
        $first = TaskComment::factory()->for($task)->create(['created_at' => $recent]);
        $second = TaskComment::factory()->for($task)->create(['created_at' => $recent]);
        $older = TaskComment::factory()->for($task)->create(['created_at' => $recent->copy()->subHour()]);

        $response = $this->actingAs($this->editor())->getJson("/api/tasks/{$task->id}/comments")->assertOk();

        $this->assertSame([$second->id, $first->id, $older->id], array_column($response->json('comments'), 'id'));
    }

    public function test_comment_mentions_existing_people_and_notifies_involved_and_mentioned_but_not_the_author(): void
    {
        Notification::fake();
        $author = $this->editor(['name' => 'Autor']);
        $assignee = $this->editor(['name' => 'Bruno']);
        $mentioned = $this->editor(['name' => 'Ana']);
        $outsider = $this->editor(['name' => 'Carla']);
        $task = Task::factory()->create(['name' => 'Relatório de jornada']);
        $task->assignees()->sync([$author->id, $assignee->id]);

        $response = $this->actingAs($author)->postJson("/api/tasks/{$task->id}/comments", [
            'body' => "@[Ana](user:{$mentioned->id}) pode olhar? @[Fantasma](user:99999)",
        ]);

        $response->assertCreated()
            ->assertJsonPath('comment.author.name', 'Autor')
            ->assertJsonPath('comment.mentions', [['id' => $mentioned->id, 'name' => 'Ana']])
            ->assertJsonPath('comment.canEdit', true);
        $comment = TaskComment::query()->sole();
        $this->assertSame([$mentioned->id], $comment->mentions()->pluck('users.id')->all());
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'comment', 'user_id' => $author->id]);
        $this->assertSame($comment->id, $task->events()->where('field', 'comment')->sole()->to_value);
        Notification::assertSentTo([$assignee, $mentioned], TaskActivityNotification::class, function (TaskActivityNotification $notification) use ($task): bool {
            return $notification->change['text'] === '@Ana pode olhar? @Fantasma'
                && $notification->change['item_url'] === url('/tarefas').'?task='.$task->id;
        });
        Notification::assertNotSentTo([$author, $outsider], TaskActivityNotification::class);
    }

    public function test_comment_needs_text_or_a_file(): void
    {
        $task = Task::factory()->create();

        $this->actingAs($this->editor())->postJson("/api/tasks/{$task->id}/comments", ['body' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body' => 'Escreva um comentário ou anexe pelo menos um arquivo.']);
    }

    /**
     * Contrato de UI da tela Tarefas (AGENTS.md): o comentário fica como foi digitado ou colado, sem trim nem colapso
     * de espaços, na criação e na edição.
     */
    public function test_comment_keeps_blank_lines_indentation_and_double_spaces_on_create_and_edit(): void
    {
        $author = $this->editor();
        $task = Task::factory()->create();
        $typed = "  Passos:\n\n    1.  abrir  o modal\n\t2. salvar\n\nfim  \n";

        $created = $this->actingAs($author)->postJson("/api/tasks/{$task->id}/comments", ['body' => $typed])
            ->assertCreated()
            ->assertJsonPath('comment.body', $typed);
        $comment = TaskComment::query()->findOrFail($created->json('comment.id'));
        $this->assertSame($typed, $comment->body);

        $edited = "\n  Linha  com  espaços\n\n\n  e recuo  ";
        $this->patchJson("/api/task-comments/{$comment->id}", ['body' => $edited])
            ->assertOk()
            ->assertJsonPath('comment.body', $edited);
        $this->assertSame($edited, $comment->refresh()->body);
        $this->getJson("/api/tasks/{$task->id}/comments")->assertOk()->assertJsonPath('comments.0.body', $edited);
    }

    public function test_comment_with_only_spaces_and_line_breaks_is_still_refused(): void
    {
        $author = $this->editor();
        $task = Task::factory()->create();
        $comment = TaskComment::factory()->for($task)->create(['user_id' => $author->id, 'body' => 'Antes']);

        $this->actingAs($author)->postJson("/api/tasks/{$task->id}/comments", ['body' => " \n\t \n "])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body' => 'Escreva um comentário ou anexe pelo menos um arquivo.']);
        $this->patchJson("/api/task-comments/{$comment->id}", ['body' => "  \n  "])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body' => 'Escreva o comentário.']);
        $this->assertSame('Antes', $comment->refresh()->body);
        $this->assertSame(1, $task->comments()->count());
    }

    public function test_comment_files_are_stored_with_the_comment_and_bytes_stay_out_of_the_json(): void
    {
        $task = Task::factory()->create();

        $response = $this->actingAs($this->editor())->post("/api/tasks/{$task->id}/comments", [
            'files' => [UploadedFile::fake()->createWithContent('evidencia.txt', 'conteudo do teste')],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('comment.attachments.0.name', 'evidencia.txt')
            ->assertJsonPath('comment.attachments.0.mime', 'text/plain')
            ->assertJsonMissingPath('comment.attachments.0.data');
        $comment = TaskComment::query()->sole();
        $this->assertSame('conteudo do teste', Storage::disk('attachments')->get($comment->attachments()->sole()->path));
        $this->assertStringNotContainsString('conteudo do teste', $response->getContent());
    }

    public function test_only_the_author_can_edit_a_comment(): void
    {
        $author = $this->editor();
        $comment = TaskComment::factory()->create(['user_id' => $author->id, 'body' => 'Antes']);

        $this->actingAs($this->editor())->patchJson("/api/task-comments/{$comment->id}", ['body' => 'Invadido'])->assertForbidden();
        $this->actingAs($author)->patchJson("/api/task-comments/{$comment->id}", ['body' => 'Depois'])
            ->assertOk()
            ->assertJsonPath('comment.body', 'Depois');

        $comment->refresh();
        $this->assertSame('Depois', $comment->body);
        $this->assertNotNull($comment->edited_at);
    }

    public function test_editing_notifies_only_people_mentioned_for_the_first_time(): void
    {
        Notification::fake();
        $author = $this->editor();
        [$ana, $bruno] = [$this->editor(['name' => 'Ana']), $this->editor(['name' => 'Bruno'])];
        $comment = TaskComment::factory()->create(['user_id' => $author->id, 'body' => "@[Ana](user:{$ana->id})"]);
        $comment->syncMentions();

        $this->actingAs($author)->patchJson("/api/task-comments/{$comment->id}", ['body' => "@[Ana](user:{$ana->id}) e @[Bruno](user:{$bruno->id})"])->assertOk();

        Notification::assertSentTo($bruno, TaskActivityNotification::class);
        Notification::assertNotSentTo($ana, TaskActivityNotification::class);
    }

    public function test_deleting_moves_the_comment_to_the_trash_and_records_it_in_the_history(): void
    {
        $comment = TaskComment::factory()->create(['user_id' => $this->editor()->id]);
        $moderator = $this->editor();

        $this->actingAs($moderator)->deleteJson("/api/task-comments/{$comment->id}")->assertOk();

        $this->assertSoftDeleted($comment);
        $this->assertDatabaseHas('task_events', ['task_id' => $comment->task_id, 'field' => 'comment', 'user_id' => $moderator->id, 'to_value' => null]);
        $this->getJson("/api/tasks/{$comment->task_id}/comments")->assertOk()->assertJsonCount(0, 'comments');
    }

    public function test_reader_with_only_view_permission_sees_comments_but_cannot_write(): void
    {
        $comment = TaskComment::factory()->create(['body' => 'Olá']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create());

        $this->getJson("/api/tasks/{$comment->task_id}/comments")->assertOk()->assertJsonPath('comments.0.body', 'Olá')->assertJsonPath('comments.0.canDelete', false);
        $this->postJson("/api/tasks/{$comment->task_id}/comments", ['body' => 'Novo'])->assertForbidden();
        $this->deleteJson("/api/task-comments/{$comment->id}")->assertForbidden();
        $this->assertSame(1, TaskComment::query()->count());
    }
}
