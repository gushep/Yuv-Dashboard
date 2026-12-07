<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Services\RichTextSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RichTextSanitizerTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_a_task_strips_scripts_events_and_javascript_links_from_the_description(): void
    {
        $task = Task::factory()->create([
            'description' => '<p onclick="steal()">Oi<script>alert(1)</script></p><a href="javascript:alert(1)">clique</a><img src="x" onerror="alert(1)"><iframe src="https://evil.test"></iframe>',
            'requirements' => '<p style="color:red">Requisito <a href=" java&#9;script:alert(1)">x</a></p>',
        ]);

        $stored = $task->fresh();
        $this->assertSame('<p>Oi</p>clique', $stored->description);
        $this->assertSame('<p>Requisito x</p>', $stored->requirements);
    }

    public function test_allowed_formatting_is_preserved(): void
    {
        $html = '<h2>Contexto</h2><p><strong>Negrito</strong>, <em>itálico</em>, <u>sublinhado</u> e <s>riscado</s><br>linha</p>'
            .'<ul><li>um</li></ul><ol><li>dois</li></ol><blockquote>citação</blockquote><pre><code>$x = 1;</code></pre>'
            .'<table><thead><tr><th colspan="2">Título</th></tr></thead><tbody><tr><td>a</td><td>b</td></tr></tbody></table>';

        $task = Task::factory()->create(['description' => $html]);

        $this->assertSame($html, $task->fresh()->description);
    }

    public function test_links_keep_safe_schemes_and_open_without_access_to_the_opener(): void
    {
        $clean = app(RichTextSanitizer::class)->clean('<a href="https://yuv.com.br/x?a=1" class="btn">site</a> <a href="mailto:time@yuv.com.br">e-mail</a> <a href="/relativo">rel</a>');

        $this->assertSame('<a href="https://yuv.com.br/x?a=1" target="_blank" rel="noopener noreferrer">site</a> <a href="mailto:time@yuv.com.br" target="_blank" rel="noopener noreferrer">e-mail</a> rel', $clean);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function images(): array
    {
        return [
            'embedded png' => ['data:image/png;base64,iVBORw0KGgo=', true],
            'own attachment' => ['/api/task-attachments/34', true],
            'embedded svg' => ['data:image/svg+xml;base64,PHN2Zz4=', false],
            'remote image' => ['https://files.monday.com/foto.png', false],
        ];
    }

    #[DataProvider('images')]
    public function test_images_only_come_from_embedded_data_or_own_attachments(string $src, bool $kept): void
    {
        $clean = app(RichTextSanitizer::class)->clean('<p>foto</p><img src="'.$src.'" alt="print" width="10">');

        $this->assertSame($kept ? '<p>foto</p><img src="'.$src.'" alt="print">' : '<p>foto</p>', $clean);
    }

    public function test_description_without_content_is_stored_as_null(): void
    {
        $task = Task::factory()->create(['description' => '<p> </p><script>alert(1)</script>']);

        $this->assertNull($task->fresh()->description);
    }
}
