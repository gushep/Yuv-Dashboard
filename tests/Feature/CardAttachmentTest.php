<?php

namespace Tests\Feature;

use App\Models\CardAttachment;
use App\Models\User;
use App\Screen;
use App\Services\CardAttachments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_preview_has_the_same_access_rule_as_opening(): void
    {
        $attachment = CardAttachment::factory()->create();

        $this->get("/anexos/{$attachment->id}/preview")->assertRedirect('/login');
        $this->actingAs(User::factory()->withScreens(Screen::ControlTower)->create())
            ->get("/anexos/{$attachment->id}/preview")->assertForbidden();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function previewTypes(): array
    {
        return [
            'html da origem do bucket' => ['pagina.html', 'text/html', 'inline'],
            'texto como texto puro' => ['erro.log', 'text/plain; charset=utf-8', 'inline'],
            'áudio' => ['nota.mp3', 'audio/mpeg', 'inline'],
            'documento do Word baixa' => ['proposta.docx', 'application/octet-stream', 'attachment'],
        ];
    }

    #[DataProvider('previewTypes')]
    public function test_preview_redirects_to_the_bucket_with_the_type_of_its_category(string $name, string $contentType, string $disposition): void
    {
        $user = User::factory()->withScreens(Screen::ControlTower)->create();
        $attachment = CardAttachment::factory()->create(['user_id' => $user->id, 'path' => 'cards/1/arquivo', 'name' => $name]);

        $location = $this->actingAs($user)->get("/anexos/{$attachment->id}/preview")->assertRedirect()->headers->get('Location');

        parse_str((string) parse_url($location, PHP_URL_QUERY), $options);
        $this->assertSame($contentType, $options['ResponseContentType']);
        $this->assertStringStartsWith("{$disposition}; filename=", $options['ResponseContentDisposition']);
    }

    public function test_card_details_tell_the_viewer_how_to_show_each_file(): void
    {
        $text = CardAttachment::factory()->create(['item_id' => '55', 'name' => 'saida.csv']);
        CardAttachment::factory()->create(['item_id' => '55', 'name' => 'contrato.docx']);

        $details = app(CardAttachments::class)->addTo(['attachments' => [], 'updates' => []], '55');

        $this->assertSame(['text', '/anexos/'.$text->id.'/preview'], [$details['attachments'][0]['preview'], $details['attachments'][0]['previewUrl']]);
        $this->assertSame(['none', null], [$details['attachments'][1]['preview'], $details['attachments'][1]['previewUrl']]);
    }

    public function test_download_button_downloads_even_an_image(): void
    {
        $attachment = CardAttachment::factory()->create(['item_id' => '55', 'name' => 'print.png']);
        $downloadUrl = app(CardAttachments::class)->addTo(['attachments' => [], 'updates' => []], '55')['attachments'][0]['downloadUrl'];

        $location = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->get($downloadUrl)->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('ResponseContentDisposition=attachment', $location);
        $this->assertStringContainsString("/anexos/{$attachment->id}?download=1", $downloadUrl);
    }
}
