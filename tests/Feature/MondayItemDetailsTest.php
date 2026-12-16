<?php

namespace Tests\Feature;

use App\Models\CardAttachment;
use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use App\Services\MondaySnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MondayItemDetailsTest extends TestCase
{
    use RefreshDatabase;

    private const PRINT = ['id' => '100', 'name' => 'print.png', 'url' => 'https://files.monday.com/public/100', 'extension' => 'png', 'size' => 2048, 'image' => true];

    private const STATUS_SETTINGS = '{"labels":{"0":"Em progresso","1":"Feito","2":"Em QA","5":""},"labels_colors":{"0":{"color":"#fdab3d"},"1":{"color":"#00c875"},"2":{"color":"#a25ddc"}},"labels_positions_v2":{"0":1,"1":2,"2":0}}';

    protected function setUp(): void
    {
        parent::setUp();
        $connection = MondayConnection::current();
        $connection->board_id = '123';
        $connection->token = 'token-secreto';
        $connection->column_map = ['Sprint' => 'sprint', 'Status' => 'status'];
        $connection->save();
        Http::preventStrayRequests();
    }

    public function test_item_details_require_access_to_the_raw_data_screen(): void
    {
        $this->getJson('/api/items/55')->assertUnauthorized();
        $this->actingAs(User::factory()->withScreens(Screen::ControlTower)->create());
        $this->getJson('/api/items/55')->assertForbidden();
        $this->getJson('/api/items/55/activity')->assertForbidden();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->getJson('/api/items/abc')->assertNotFound();
    }

    public function test_item_details_return_all_columns_status_options_subitems_and_comments_as_plain_text(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [$this->item()]]])]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/items/55')->assertOk()
            ->assertJsonPath('name', 'Corrigir login')
            ->assertJsonPath('board', 'Tarefas')
            ->assertJsonPath('group', ['title' => 'Sprint 17', 'color' => '#579bfc'])
            ->assertJsonPath('statusColumnId', 'status')
            ->assertJsonPath('statusOptions', [
                ['label' => 'Em QA', 'color' => '#a25ddc'],
                ['label' => 'Em progresso', 'color' => '#fdab3d'],
                ['label' => 'Feito', 'color' => '#00c875'],
            ])
            ->assertJsonPath('columns', [
                ['id' => 'status', 'title' => 'Status', 'type' => 'status', 'text' => 'Em progresso', 'color' => '#fdab3d', 'editable' => true, 'current' => 'Em progresso',
                    'options' => [['label' => 'Em QA', 'color' => '#a25ddc'], ['label' => 'Em progresso', 'color' => '#fdab3d'], ['label' => 'Feito', 'color' => '#00c875']]],
                ['id' => 'epico', 'title' => 'Épico', 'type' => 'board_relation', 'text' => 'Autenticação', 'color' => null, 'editable' => true, 'current' => ['700']],
                ['id' => 'notas', 'title' => 'Notas', 'type' => 'text', 'text' => '', 'color' => null, 'editable' => true, 'current' => ''],
                ['id' => 'total', 'title' => 'Total', 'type' => 'formula', 'text' => '12', 'color' => null, 'editable' => false],
            ])
            ->assertJsonPath('subitems', [['id' => '60', 'name' => 'Ajustar tela', 'status' => 'Feito', 'color' => '#00c875', 'people' => 'Ana Souza']])
            ->assertJsonPath('updates.0.author', 'Ana Souza')
            ->assertJsonPath('updates.0.text', "Primeira linha\nSegunda & <final>")
            ->assertJsonPath('updates.0.assets', [self::PRINT])
            ->assertJsonPath('updates.0.replies.0.text', 'Ok, verificado')
            ->assertJsonPath('updates.0.replies.0.author', 'Automação')
            ->assertJsonPath('canUpdateItems', false)
            ->assertDontSee('token-secreto');
        Http::assertSent(fn (Request $request): bool => $request['variables'] === ['ids' => ['55']]);
    }

    public function test_item_details_bring_every_attachment_with_public_links_including_images_pasted_in_comments(): void
    {
        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['items' => [$this->item(withAttachments: true)]]])
            ->push(['data' => ['assets' => [['id' => '200', 'name' => 'colado.png', 'file_extension' => '.png', 'file_size' => 4096, 'public_url' => 'https://files.monday.com/public/200', 'url' => 'https://x.monday.com/protected_static/1/resources/200/colado.png']]]]);
        $laudo = ['id' => '300', 'name' => 'laudo.pdf', 'url' => 'https://files.monday.com/public/300', 'extension' => 'pdf', 'size' => 51200, 'image' => false];
        $colado = ['id' => '200', 'name' => 'colado.png', 'url' => 'https://files.monday.com/public/200', 'extension' => 'png', 'size' => 4096, 'image' => true];

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/items/55')->assertOk()
            ->assertJsonPath('attachments', [$laudo, self::PRINT, $colado])
            ->assertJsonPath('columns.4.files', [$laudo])
            ->assertJsonPath('updates.0.images', [$colado])
            ->assertJsonPath('updates.0.assets', [self::PRINT])
            ->assertJsonPath('updates.0.text', "Veja o erro:\n\nNo aguardo.");
        Http::assertSent(fn (Request $request): bool => ($request['variables']['ids'] ?? null) === ['200'] && str_contains((string) $request['query'], 'assets(ids'));
    }

    public function test_item_details_tell_whether_the_user_may_change_the_status(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [$this->item()]]])]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())
            ->getJson('/api/items/55')->assertOk()->assertJsonPath('canUpdateItems', true);
    }

    public function test_item_from_another_board_is_not_returned(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [[...$this->item(), 'board' => ['id' => '999', 'name' => 'Outro']]]]])]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/items/55')->assertUnprocessable()
            ->assertJsonPath('error', 'Card não encontrado no quadro configurado.');
    }

    public function test_item_activity_lists_changes_with_readable_values_and_author_names_without_comments(): void
    {
        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['boards' => [['activity_logs' => [
                ['id' => 'a3', 'event' => 'create_update', 'user_id' => '7', 'created_at' => '17596000000000000', 'data' => '{}'],
                ['id' => 'a2', 'event' => 'update_column_value', 'user_id' => '7', 'created_at' => '17595000000000000', 'data' => json_encode([
                    'column_title' => 'Responsável', 'value' => ['personsAndTeams' => [['id' => 8, 'kind' => 'person']]], 'previous_value' => null,
                ])],
                ['id' => 'a1', 'event' => 'update_column_value', 'user_id' => '7', 'created_at' => '17594000000000000', 'data' => json_encode([
                    'column_title' => 'Status', 'value' => ['label' => ['index' => 1, 'text' => 'Feito']], 'previous_value' => ['label' => ['index' => 0, 'text' => 'Em progresso']],
                ])],
            ]]]]])
            ->push(['data' => ['users' => [['id' => '7', 'name' => 'Ana Souza'], ['id' => '8', 'name' => 'Bruno Lima']]]]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/items/55/activity')->assertOk()
            ->assertJsonCount(2, 'activity')
            ->assertJsonPath('activity.0.author', 'Ana Souza')
            ->assertJsonPath('activity.0.column', 'Responsável')
            ->assertJsonPath('activity.0.to', 'Bruno Lima')
            ->assertJsonPath('activity.1.from', 'Em progresso')
            ->assertJsonPath('activity.1.to', 'Feito')
            ->assertJsonPath('activity.1.createdAt', '2025-10-02T10:13:20+00:00');
    }

    public function test_changing_status_requires_the_specific_permission(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->postJson('/api/items/55/status', ['status' => 'Feito'])->assertForbidden();
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->canUpdateItems()->create())
            ->postJson('/api/items/55/status', ['status' => 'Feito'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_permitted_user_changes_the_status_in_monday_and_the_cached_snapshot_is_marked_stale(): void
    {
        $this->freezeTime();
        $snapshot = ['rows' => [], 'syncedAt' => now()->toIso8601String()];
        Cache::put(MondaySnapshotService::CACHE_KEY, $snapshot, 3600);
        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123', 'columns' => [['id' => 'status', 'settings_str' => self::STATUS_SETTINGS]]]]]]])
            ->push(['data' => ['change_simple_column_value' => ['id' => '55']]]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())
            ->postJson('/api/items/55/status', ['status' => 'Em QA'])
            ->assertOk()->assertJsonPath('status', 'Em QA');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request['query'], 'mutation')
            && $request['variables'] === ['board' => '123', 'item' => '55', 'column' => 'status', 'value' => 'Em QA']);
        // As telas continuam abrindo com o snapshot salvo, que passa a ser atualizado na próxima leitura.
        $snapshots = app(MondaySnapshotService::class);
        $this->assertSame($snapshot, $snapshots->latest(MondayConnection::current(), 3600));
        $this->assertTrue($snapshots->stale);
    }

    public function test_changing_a_field_requires_the_permission_to_update_cards(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());
        $this->postJson('/api/items/55/columns', ['column' => 'notas', 'value' => 'x'])->assertForbidden();
        $this->getJson('/api/items/55/columns/epico/options')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_each_field_is_written_in_the_format_of_its_column_type_and_the_snapshot_is_marked_stale(): void
    {
        $this->freezeTime();
        Cache::put(MondaySnapshotService::CACHE_KEY, ['rows' => [], 'syncedAt' => now()->toIso8601String()], 3600);
        $written = $this->fakeEditableBoard();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        foreach ([
            ['name', '  Corrigir login no app ', 'Corrigir login no app'],
            ['tipo', ['Bug', 'Melhoria'], ['labels' => ['Bug', 'Melhoria']]],
            ['pessoas', ['8', '9'], ['personsAndTeams' => [['id' => 8, 'kind' => 'person'], ['id' => 9, 'kind' => 'person']]]],
            ['sprint', ['5018'], ['item_ids' => [5018]]],
            ['entrega', '2026-10-30', ['date' => '2026-10-30']],
            ['estimativa', '7,5', '7.5'],
            ['retrabalho', false, null],
            ['descricao', "Passo 1\nPasso 2", ['text' => "Passo 1\nPasso 2"]],
            ['prioridade', '', null],
        ] as [$column, $value, $expected]) {
            $this->postJson('/api/items/55/columns', ['column' => $column, 'value' => $value])->assertOk();
            $this->assertSame([$column => $expected], array_pop($written->values), $column);
        }

        $snapshots = app(MondaySnapshotService::class);
        $snapshots->latest(MondayConnection::current(), 3600);
        $this->assertTrue($snapshots->stale);
    }

    public function test_invalid_field_values_are_refused_with_the_reason_and_nothing_is_written(): void
    {
        $written = $this->fakeEditableBoard();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->postJson('/api/items/55/columns', ['column' => 'prioridade', 'value' => 'Urgentíssima'])
            ->assertUnprocessable()->assertJsonPath('error', 'Prioridade: opção inexistente neste quadro.');
        $this->postJson('/api/items/55/columns', ['column' => 'entrega', 'value' => '31/10/2026'])
            ->assertUnprocessable()->assertJsonPath('error', 'Entrega: informe uma data válida.');
        $this->postJson('/api/items/55/columns', ['column' => 'total', 'value' => '3'])
            ->assertUnprocessable()->assertJsonPath('error', 'O campo Total é calculado pelo Monday e não pode ser alterado pelo dashboard.');
        $this->postJson('/api/items/55/columns', ['column' => 'name', 'value' => '  '])
            ->assertUnprocessable()->assertJsonPath('error', 'Informe um nome de até 255 caracteres.');

        $this->assertSame([], $written->values);
    }

    public function test_options_of_people_and_connect_boards_fields_come_from_monday(): void
    {
        $this->fakeEditableBoard();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->getJson('/api/items/55/columns/sprint/options')->assertOk()
            ->assertJsonPath('options', [['id' => '5017', 'name' => 'Sprint 17'], ['id' => '5018', 'name' => 'Sprint 18']]);
        $this->getJson('/api/items/55/columns/pessoas/options')->assertOk()
            ->assertJsonPath('options', [['id' => '8', 'name' => 'ana Souza'], ['id' => '9', 'name' => 'Bruno Lima']]);
        // A consulta de usuários vai sem variáveis (objeto vazio); por isso a leitura converte para array.
        Http::assertSent(fn (Request $request): bool => (((array) ($request['variables'] ?? []))['ids'] ?? null) === ['777']);
    }

    public function test_status_change_rejects_missing_or_unknown_labels(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123', 'columns' => [['id' => 'status', 'settings_str' => self::STATUS_SETTINGS]]]]]]])]);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->postJson('/api/items/55/status', [])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson('/api/items/55/status', ['status' => 'Aprovado'])
            ->assertUnprocessable()->assertJsonPath('error', 'Status inválido para este quadro.');
        Http::assertSentCount(1);
    }

    public function test_commenting_and_attaching_require_the_permission_to_update_cards(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $this->postJson('/api/items/55/comments', ['text' => 'Testado'])->assertForbidden();
        $this->post('/api/items/55/comments/777/files', ['file' => UploadedFile::fake()->image('evidencia.png')], ['Accept' => 'application/json'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_comment_needs_text_unless_attachments_follow(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->postJson('/api/items/55/comments', ['text' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['text' => 'Escreva um comentário ou anexe pelo menos um arquivo.']);
        Http::assertNothingSent();

        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123']]]]])
            ->push(['data' => ['create_update' => ['id' => '778']]]);
        $this->postJson('/api/items/55/comments', ['text' => '', 'hasAttachments' => true])->assertOk()->assertJsonPath('updateId', '778');
        Http::assertSent(fn (Request $request): bool => str_starts_with((string) ($request['variables']['body'] ?? ''), '<p>Evidências anexadas no Yuv Sprint Metrics.</p>'));
    }

    public function test_comment_is_published_with_escaped_text_and_its_author(): void
    {
        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123']]]]])
            ->push(['data' => ['create_update' => ['id' => '777']]]);
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create(['name' => 'Carla QA']);

        $this->actingAs($user)->postJson('/api/items/55/comments', ['text' => "Cenário 1 ok\n<b>Cenário 2</b> falhou"])
            ->assertOk()->assertJsonPath('updateId', '777');

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_update')
            && $request['variables']['body'] === '<p>Cenário 1 ok<br>'."\n".'&lt;b&gt;Cenário 2&lt;/b&gt; falhou</p><p><em>Enviado por Carla QA pelo Yuv Sprint Metrics</em></p>');
    }

    public function test_file_is_attached_to_the_comment_of_the_card(): void
    {
        Storage::fake('attachments');
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123']]], 'updates' => [['id' => '777', 'item_id' => '55']]]])]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())
            ->post('/api/items/55/comments/777/files', ['file' => UploadedFile::fake()->image('evidencia.png')], ['Accept' => 'application/json'])
            ->assertOk();

        $attachment = CardAttachment::sole();
        $this->assertSame(['55', '777', 'evidencia.png'], [$attachment->item_id, $attachment->comment_id, $attachment->name]);
        Storage::disk('attachments')->assertExists($attachment->path);
        $this->assertStringNotContainsString('/', $attachment->path);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://api.monday.com/v2/file');
    }

    public function test_file_is_not_attached_to_a_comment_of_another_card(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123']]], 'updates' => [['id' => '777', 'item_id' => '99']]]])]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())
            ->post('/api/items/55/comments/777/files', ['file' => UploadedFile::fake()->image('evidencia.png')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('error', 'Comentário não encontrado neste card.');
        Http::assertSentCount(1);
    }

    public function test_bucket_failure_is_reported_and_leaves_no_record(): void
    {
        config(['filesystems.disks.attachments.bucket' => null]);
        Storage::forgetDisk('attachments');
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123']]], 'updates' => [['id' => '777', 'item_id' => '55']]]])]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())
            ->post('/api/items/55/comments/777/files', ['file' => UploadedFile::fake()->create('video.mp4', 100)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('error', 'Não foi possível guardar o arquivo. Tente novamente.');
        $this->assertDatabaseCount('card_attachments', 0);
    }

    public function test_file_over_50_mb_is_refused_and_nothing_is_stored(): void
    {
        Storage::fake('attachments');

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())
            ->post('/api/items/55/comments/777/files', ['file' => UploadedFile::fake()->create('video.mp4', 51201)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file' => 'Cada arquivo deve ter no máximo 50 MB.']);
        $this->assertDatabaseCount('card_attachments', 0);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_item_details_include_bucket_attachments_on_the_card_and_on_their_comment(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [$this->item()]]])]);
        $commented = CardAttachment::factory()->create(['item_id' => '55', 'comment_id' => '900', 'name' => 'tela.png', 'size' => 10]);
        $loose = CardAttachment::factory()->create(['item_id' => '55', 'name' => 'laudo.pdf', 'size' => 20]);
        CardAttachment::factory()->create(['item_id' => '56']);
        $image = ['id' => "local-{$commented->id}", 'name' => 'tela.png', 'url' => "/anexos/{$commented->id}", 'downloadUrl' => "/anexos/{$commented->id}?download=1",
            'extension' => 'png', 'size' => 10, 'image' => true, 'preview' => 'image', 'previewUrl' => "/anexos/{$commented->id}/preview"];
        $document = ['id' => "local-{$loose->id}", 'name' => 'laudo.pdf', 'url' => "/anexos/{$loose->id}", 'downloadUrl' => "/anexos/{$loose->id}?download=1",
            'extension' => 'pdf', 'size' => 20, 'image' => false, 'preview' => 'pdf', 'previewUrl' => "/anexos/{$loose->id}/preview"];

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/items/55')->assertOk()
            ->assertJsonPath('attachments', [self::PRINT, $image, $document])
            ->assertJsonPath('updates.0.assets', [self::PRINT, $image]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Monday falso com um quadro que tem uma coluna de cada tipo editável. Guarda os valores gravados pelo
     * change_multiple_column_values, um por alteração.
     */
    private function fakeEditableBoard(): object
    {
        $written = new class
        {
            /** @var list<array<string, mixed>> */
            public array $values = [];
        };
        $columns = [
            ['id' => 'prioridade', 'title' => 'Prioridade', 'type' => 'status', 'settings_str' => '{"labels":{"0":"Alta","1":"Baixa"}}'],
            ['id' => 'tipo', 'title' => 'Tipo', 'type' => 'dropdown', 'settings_str' => '{"labels":[{"id":1,"name":"Bug"},{"id":2,"name":"Melhoria"}]}'],
            ['id' => 'pessoas', 'title' => 'Pessoas', 'type' => 'people', 'settings_str' => '{}'],
            ['id' => 'sprint', 'title' => 'Sprint', 'type' => 'board_relation', 'settings_str' => '{"boardIds":[777]}'],
            ['id' => 'entrega', 'title' => 'Entrega', 'type' => 'date', 'settings_str' => '{}'],
            ['id' => 'estimativa', 'title' => 'Estimativa', 'type' => 'numbers', 'settings_str' => '{}'],
            ['id' => 'retrabalho', 'title' => 'Retrabalho', 'type' => 'checkbox', 'settings_str' => '{}'],
            ['id' => 'descricao', 'title' => 'Descrição', 'type' => 'long_text', 'settings_str' => '{}'],
            ['id' => 'total', 'title' => 'Total', 'type' => 'formula', 'settings_str' => '{}'],
        ];
        Http::fake(['api.monday.com/v2' => function (Request $request) use ($written, $columns) {
            $query = (string) $request['query'];
            if (str_contains($query, 'change_multiple_column_values')) {
                $written->values[] = json_decode($request['variables']['values'], true);

                return Http::response(['data' => ['change_multiple_column_values' => ['id' => '55']]]);
            }
            if (str_contains($query, 'users(')) {
                return Http::response(['data' => ['users' => [
                    ['id' => '9', 'name' => 'Bruno Lima', 'enabled' => true], ['id' => '8', 'name' => 'ana Souza', 'enabled' => true], ['id' => '7', 'name' => 'Ex Funcionário', 'enabled' => false],
                ]]]);
            }
            if (str_contains($query, 'boards(ids')) {
                return Http::response(['data' => ['boards' => [['items_page' => ['items' => [['id' => '5017', 'name' => 'Sprint 17'], ['id' => '5018', 'name' => 'Sprint 18']]]]]]]);
            }

            return Http::response(['data' => ['items' => [['id' => '55', 'board' => ['id' => '123', 'columns' => $columns]]]]]);
        }]);

        return $written;
    }

    private function item(bool $withAttachments = false): array
    {
        $printAsset = ['id' => '100', 'name' => 'print.png', 'file_extension' => '.png', 'file_size' => 2048, 'public_url' => 'https://files.monday.com/public/100', 'url' => 'https://monday.com/files/1'];
        if ($withAttachments) {
            return [...$this->item(),
                'assets' => [['id' => '300', 'name' => 'laudo.pdf', 'file_extension' => '.pdf', 'file_size' => 51200, 'public_url' => 'https://files.monday.com/public/300', 'url' => 'https://x.monday.com/protected_static/1/resources/300/laudo.pdf']],
                'column_values' => [...$this->item()['column_values'],
                    ['id' => 'evidencias', 'text' => 'https://x.monday.com/protected_static/1/resources/300/laudo.pdf', 'type' => 'file', 'column' => ['title' => 'Evidências']],
                ],
                'updates' => [[
                    'id' => '900', 'body' => '<p>Veja o erro:</p><p><img src="https://x.monday.com/protected_static/1/resources/200/colado.png" alt=""></p><p>No aguardo.</p>',
                    'created_at' => '2026-10-02T10:00:00Z', 'creator' => ['name' => 'Ana Souza'], 'assets' => [$printAsset], 'replies' => [],
                ]],
            ];
        }

        return [
            'id' => '55', 'name' => 'Corrigir login', 'url' => 'https://monday.com/boards/123/pulses/55',
            'created_at' => '2026-10-01T12:00:00Z', 'updated_at' => '2026-10-05T12:00:00Z',
            'creator' => ['name' => 'Bruno Lima'], 'group' => ['title' => 'Sprint 17', 'color' => '#579bfc'],
            'board' => ['id' => '123', 'name' => 'Tarefas', 'columns' => [['id' => 'status', 'settings_str' => self::STATUS_SETTINGS]]],
            'column_values' => [
                ['id' => 'name', 'text' => 'Corrigir login', 'type' => 'name', 'column' => ['title' => 'Nome']],
                ['id' => 'status', 'text' => 'Em progresso', 'type' => 'status', 'column' => ['title' => 'Status'], 'label_style' => ['color' => '#fdab3d']],
                ['id' => 'epico', 'text' => null, 'type' => 'board_relation', 'display_value' => 'Autenticação', 'value' => null, 'linked_item_ids' => ['700'], 'column' => ['title' => 'Épico']],
                ['id' => 'notas', 'text' => '', 'type' => 'text', 'column' => ['title' => 'Notas']],
                ['id' => 'total', 'text' => '12', 'type' => 'formula', 'column' => ['title' => 'Total']],
                ['id' => 'subitens', 'text' => 'Ajustar tela', 'type' => 'subtasks', 'column' => ['title' => 'Subitens']],
            ],
            'subitems' => [['id' => '60', 'name' => 'Ajustar tela', 'column_values' => [
                ['text' => 'Feito', 'type' => 'status', 'label_style' => ['color' => '#00c875']],
                ['text' => 'Ana Souza', 'type' => 'people'],
            ]]],
            'updates' => [[
                'id' => '900', 'body' => '<p>Primeira linha</p><p>Segunda &amp; &lt;final&gt;</p>', 'created_at' => '2026-10-02T10:00:00Z',
                'creator' => ['name' => 'Ana Souza'], 'assets' => [$printAsset],
                'replies' => [['id' => '901', 'body' => 'Ok,&nbsp;verificado', 'created_at' => '2026-10-02T11:00:00Z', 'creator' => null]],
            ]],
        ];
    }
}
