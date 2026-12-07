<?php

namespace Tests\Feature;

use App\Models\CardAttachment;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CardAttachmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments');
        Storage::disk('attachments')->buildTemporaryUrlsUsing(
            fn (string $path, mixed $expiration, array $options): string => "https://bucket.test/{$path}?".http_build_query($options),
        );
    }

    public function test_guest_and_user_without_access_cannot_open_an_attachment(): void
    {
        $attachment = CardAttachment::factory()->create();

        $this->get("/anexos/{$attachment->id}")->assertRedirect('/login');
        $this->actingAs(User::factory()->withScreens(Screen::ControlTower)->create())
            ->get("/anexos/{$attachment->id}")->assertForbidden();
    }

    public function test_user_with_the_tasks_screen_is_redirected_to_a_temporary_bucket_url(): void
    {
        $attachment = CardAttachment::factory()->create(['path' => 'cards/55/a.pdf', 'name' => 'laudo.pdf']);

        $location = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->get("/anexos/{$attachment->id}")->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://bucket.test/cards/55/a.pdf?', $location);
        $this->assertStringContainsString('ResponseContentDisposition=inline', $location);
    }

    public function test_who_sent_the_file_can_open_it_and_active_content_is_downloaded(): void
    {
        $user = User::factory()->withScreens(Screen::ControlTower)->create();
        $attachment = CardAttachment::factory()->create(['user_id' => $user->id, 'name' => 'pagina.html']);

        $location = $this->actingAs($user)->get("/anexos/{$attachment->id}")->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('ResponseContentDisposition=attachment', $location);
        $this->assertStringContainsString('ResponseContentType=application%2Foctet-stream', $location);
    }
}
