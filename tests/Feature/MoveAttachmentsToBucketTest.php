<?php

namespace Tests\Feature;

use App\Models\TaskAttachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class MoveAttachmentsToBucketTest extends TestCase
{
    use RefreshDatabase;

    public function test_attachment_stored_in_the_database_moves_to_the_bucket(): void
    {
        $attachment = TaskAttachment::factory()->create(['name' => 'Relatório.PDF', 'data' => 'pdf-bytes']);

        $this->artisan('metrics:move-attachments-to-bucket')->assertSuccessful();

        $attachment->refresh();
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.pdf$/', (string) $attachment->path);
        $this->assertNull($attachment->data);
        $this->assertSame('pdf-bytes', Storage::disk('attachments')->get($attachment->path));
        $this->assertSame('yuv-metrics', config('filesystems.disks.attachments.root'));
    }

    public function test_attachment_already_in_the_bucket_is_left_alone(): void
    {
        $attachment = TaskAttachment::factory()->create(['data' => null, 'path' => 'existente.pdf']);

        $this->artisan('metrics:move-attachments-to-bucket')->assertSuccessful();

        $this->assertSame('existente.pdf', $attachment->fresh()->path);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_dry_run_records_nothing(): void
    {
        $attachment = TaskAttachment::factory()->create(['data' => 'bytes']);

        $this->artisan('metrics:move-attachments-to-bucket', ['--dry-run' => true])->assertSuccessful();

        $this->assertNull($attachment->fresh()->path);
        $this->assertSame('bytes', $attachment->fresh()->data);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_bucket_failure_keeps_the_attachment_in_the_database(): void
    {
        $attachment = TaskAttachment::factory()->create(['data' => 'bytes']);
        Storage::shouldReceive('disk->put')->andThrow(new RuntimeException('bucket fora'));

        $this->artisan('metrics:move-attachments-to-bucket')->assertFailed();

        $this->assertNull($attachment->fresh()->path);
        $this->assertSame('bytes', $attachment->fresh()->data);
    }
}
