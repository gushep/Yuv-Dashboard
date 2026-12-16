<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TaskAttachmentApiTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }

    public function test_file_above_the_limit_is_rejected(): void
    {
        $task = Task::factory()->create();

        $this->actingAs($this->editor())->post("/api/tasks/{$task->id}/attachments", [
            'file' => UploadedFile::fake()->create('grande.pdf', TaskAttachment::MAX_KILOBYTES + 1),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'Cada arquivo deve ter no máximo 50 MB.']);
        $this->assertSame(0, TaskAttachment::query()->count());
    }

    public function test_upload_keeps_the_bytes_in_the_bucket_with_the_detected_type_and_out_of_the_json(): void
    {
        $task = Task::factory()->create();
        $editor = $this->editor();

        $path = tempnam(sys_get_temp_dir(), 'anexo');
        file_put_contents($path, 'apenas texto');

        $response = $this->actingAs($editor)->post("/api/tasks/{$task->id}/attachments", [
            'file' => new UploadedFile($path, 'nota.png', 'image/png', null, true),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('attachment.mime', 'text/plain')
            ->assertJsonPath('attachment.isImage', false)
            ->assertJsonMissingPath('attachment.data');
        $attachment = TaskAttachment::query()->sole();
        $this->assertSame('apenas texto', Storage::disk('attachments')->get($attachment->path));
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.[a-z0-9]+$/', $attachment->path);
        $this->assertSame('yuv-metrics', config('filesystems.disks.attachments.root'));
        $this->assertNull($attachment->data);
        $this->assertSame(['task_id' => $task->id, 'user_id' => $editor->id], ['task_id' => $attachment->task_id, 'user_id' => $attachment->user_id]);
        $this->assertSame($attachment->id, $task->events()->where('field', 'attachment')->sole()->to_value);
    }

    public function test_bucket_attachment_redirects_to_a_temporary_link_and_is_removed_on_delete(): void
    {
        Storage::disk('attachments')->buildTemporaryUrlsUsing(fn (string $path): string => "https://bucket.test/{$path}");
        $task = Task::factory()->create();
        $editor = $this->editor();
        $this->actingAs($editor)->post("/api/tasks/{$task->id}/attachments", [
            'file' => UploadedFile::fake()->create('demo.mp4', 20480, 'video/mp4'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $attachment = TaskAttachment::query()->sole();

        $this->get("/api/task-attachments/{$attachment->id}")->assertRedirect("https://bucket.test/{$attachment->path}");
        $this->deleteJson("/api/task-attachments/{$attachment->id}")->assertOk();

        Storage::disk('attachments')->assertMissing($attachment->path);
    }

    public function test_bucket_failure_is_reported_and_records_nothing(): void
    {
        Storage::shouldReceive('disk->put')->andThrow(new RuntimeException('bucket fora'));
        $task = Task::factory()->create();

        $this->actingAs($this->editor())->post("/api/tasks/{$task->id}/attachments", [
            'file' => UploadedFile::fake()->create('nota.pdf', 10),
        ], ['Accept' => 'application/json'])->assertServiceUnavailable();

        $this->assertDatabaseCount('task_attachments', 0);
    }

    public function test_image_opens_inline(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'print.png', 'mime' => 'image/png', 'data' => 'png-bytes']);

        $response = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->get("/api/task-attachments/{$attachment->id}");

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename=print.png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('png-bytes', $response->getContent());
    }

    public function test_download_button_downloads_even_an_image(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'print.png', 'mime' => 'image/png', 'data' => 'png-bytes']);
        $viewer = User::factory()->withScreens(Screen::RawData)->create();

        $downloadUrl = $this->actingAs($viewer)->getJson("/api/tasks/{$attachment->task_id}/attachments")->json('attachments.0.downloadUrl');

        $this->get($downloadUrl)->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=print.png');
    }

    public function test_other_files_download_as_attachment_with_an_escaped_name(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'relatório "final".svg', 'mime' => 'image/svg+xml', 'data' => '<svg></svg>']);

        $response = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->get("/api/task-attachments/{$attachment->id}");

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('Content-Disposition', 'attachment; filename="relatorio _final_.svg"; filename*=utf-8\'\'relat%C3%B3rio%20%22final%22.svg');
    }

    public function test_preview_requires_viewing_tasks(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'nota.txt', 'mime' => 'text/plain', 'data' => 'oi']);

        $this->get("/api/task-attachments/{$attachment->id}/preview")->assertUnauthorized();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions([])->create())
            ->get("/api/task-attachments/{$attachment->id}/preview")->assertForbidden();
    }

    public function test_preview_of_a_deleted_comment_attachment_is_not_found(): void
    {
        $comment = TaskComment::factory()->create();
        $attachment = TaskAttachment::factory()->create(['task_id' => $comment->task_id, 'task_comment_id' => $comment->id]);
        $comment->delete();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->get("/api/task-attachments/{$attachment->id}/preview")->assertNotFound();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function previewTypes(): array
    {
        return [
            'texto vira texto puro' => ['notas.md', 'text/plain', 'text', 'text/plain; charset=utf-8'],
            'json vira texto puro' => ['dados.json', 'application/json', 'text', 'text/plain; charset=utf-8'],
            'html dentro de .txt continua texto' => ['pagina.txt', 'text/html', 'text', 'text/plain; charset=utf-8'],
            'svg como imagem' => ['logo.svg', 'image/svg+xml', 'image', 'image/svg+xml'],
            'pdf' => ['laudo.pdf', 'application/pdf', 'pdf', 'application/pdf'],
            'vídeo pela extensão quando o tipo é genérico' => ['demo.mov', 'application/octet-stream', 'video', 'video/quicktime'],
            'áudio' => ['audio.mp3', 'audio/mpeg', 'audio', 'audio/mpeg'],
        ];
    }

    #[DataProvider('previewTypes')]
    public function test_preview_opens_inline_with_the_type_of_its_category(string $name, string $mime, string $preview, string $contentType): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => $name, 'mime' => $mime, 'data' => 'conteúdo']);
        $viewer = User::factory()->withScreens(Screen::RawData)->create();

        $this->actingAs($viewer)->getJson("/api/tasks/{$attachment->task_id}/attachments")
            ->assertJsonPath('attachments.0.preview', $preview)
            ->assertJsonPath('attachments.0.previewUrl', route('task-attachments.preview', $attachment));
        $response = $this->get("/api/task-attachments/{$attachment->id}/preview");

        $response->assertOk()
            ->assertHeader('Content-Type', $contentType)
            ->assertHeader('Content-Disposition', "inline; filename={$name}")
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('conteúdo', $response->getContent());
    }

    public function test_legacy_html_preview_runs_scripts_only_in_an_opaque_origin(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'relatorio.html', 'mime' => 'text/html', 'data' => '<script>alert(1)</script>']);

        $response = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->get("/api/task-attachments/{$attachment->id}/preview");

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertHeader('Content-Disposition', 'inline; filename=relatorio.html')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', 'sandbox allow-scripts allow-popups allow-forms allow-modals');
    }

    public function test_file_the_browser_cannot_show_has_no_preview_and_downloads(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'planilha.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'data' => 'xlsx']);
        $viewer = User::factory()->withScreens(Screen::RawData)->create();

        $this->actingAs($viewer)->getJson("/api/tasks/{$attachment->task_id}/attachments")
            ->assertJsonPath('attachments.0.preview', 'none')
            ->assertJsonPath('attachments.0.previewUrl', null);
        $this->get("/api/task-attachments/{$attachment->id}/preview")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Content-Disposition', 'attachment; filename=planilha.xlsx');
    }

    public function test_bucket_preview_redirects_with_inline_overrides(): void
    {
        Storage::disk('attachments')->buildTemporaryUrlsUsing(
            fn (string $path, mixed $expiration, array $options): string => "https://bucket.test/{$path}?".http_build_query($options),
        );
        $attachment = TaskAttachment::factory()->create(['name' => 'pagina.html', 'mime' => 'text/html', 'path' => 'abc.html', 'data' => null]);

        $location = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->get("/api/task-attachments/{$attachment->id}/preview")->assertRedirect()->headers->get('Location');

        $this->assertSame('https://bucket.test/abc.html?'.http_build_query([
            'ResponseContentType' => 'text/html',
            'ResponseContentDisposition' => 'inline; filename=pagina.html',
        ]), $location);
    }

    public function test_attachment_of_a_deleted_comment_is_not_found(): void
    {
        $comment = TaskComment::factory()->create();
        $attachment = TaskAttachment::factory()->create(['task_id' => $comment->task_id, 'task_comment_id' => $comment->id]);
        $comment->delete();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->get("/api/task-attachments/{$attachment->id}")->assertNotFound();
    }

    public function test_only_the_comment_author_can_attach_files_to_it(): void
    {
        $comment = TaskComment::factory()->create(['user_id' => $this->editor()->id]);

        $this->actingAs($this->editor())->post("/api/tasks/{$comment->task_id}/attachments", [
            'file' => UploadedFile::fake()->createWithContent('a.txt', 'x'),
            'task_comment_id' => $comment->id,
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task_comment_id' => 'Só quem escreveu o comentário pode anexar arquivos nele.']);
    }

    public function test_deleting_removes_the_attachment_and_records_it_in_the_history(): void
    {
        $editor = $this->editor();
        $attachment = TaskAttachment::factory()->create(['user_id' => $editor->id]);

        $this->actingAs($editor)->deleteJson("/api/task-attachments/{$attachment->id}")->assertOk();

        $this->assertModelMissing($attachment);
        $this->assertSame($attachment->id, Task::find($attachment->task_id)->events()->where('field', 'attachment')->sole()->from_value);
    }

    public function test_writing_requires_update_items_permission(): void
    {
        $task = Task::factory()->create();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->post("/api/tasks/{$task->id}/attachments", [
            'file' => UploadedFile::fake()->createWithContent('a.txt', 'x'),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }
}
