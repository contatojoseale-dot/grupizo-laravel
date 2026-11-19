<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailTemplateReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EmailTemplateReaderTest extends TestCase
{
    use RefreshDatabase;

    public function testFindReturnsDeclaredVariablesAndDoesNotSeedMissingModels(): void
    {
        $reader = app(EmailTemplateReader::class);
        self::assertNull($reader->find('missing'));
        $this->assertDatabaseCount('email_templates', 0);

        $this->insertTemplate('welcome', ['variables_json' => '["nome", 3, "email"]']);
        $this->insertTemplate('custom', ['content_mode' => 'html', 'html_content' => '<p>Olá</p>']);

        $welcome = $reader->find('welcome');
        $custom = $reader->find('custom');
        self::assertNotNull($welcome);
        self::assertNotNull($custom);
        self::assertSame(['nome', 'email'], $welcome['variables']);
        self::assertFalse($welcome['is_customized']);
        self::assertTrue($custom['is_customized']);
    }

    public function testListPreservesOrderAndFiltersByCategoryStatusAndText(): void
    {
        $this->insertTemplate('first', ['display_order' => 10, 'name' => 'Convite']);
        $this->insertTemplate('second', ['display_order' => 20, 'name' => 'Olá Equipe', 'subject' => 'Uma edição']);
        $this->insertTemplate('third', ['display_order' => 30, 'name' => 'Relatório', 'category_key' => 'reports', 'is_enabled' => false]);
        $reader = app(EmailTemplateReader::class);

        self::assertSame(['first', 'second', 'third'], array_column($reader->all(), 'template_key'));
        self::assertSame(['second'], array_column($reader->all(' OLÁ ', 'team', 'customized'), 'template_key'));
        self::assertSame(['third'], array_column($reader->all('', 'reports', 'disabled'), 'template_key'));
        self::assertSame([], $reader->all('', 'reports', 'enabled'));
    }

    public function testRevisionsAreLimitedToRequestedTemplateAndUseNewestIdAsTieBreaker(): void
    {
        $this->insertTemplate('welcome');
        $this->insertTemplate('unrelated');
        $editor = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Silva']);
        $base = ['body_text' => 'Texto', 'is_enabled' => true, 'created_at' => '2026-01-01 12:00:00'];
        DB::table('email_template_revisions')->insert([
            $base + ['template_key' => 'welcome', 'subject' => 'Anterior', 'changed_by_admin_id' => null],
            $base + ['template_key' => 'welcome', 'subject' => 'Mais recente', 'changed_by_admin_id' => $editor->id],
            $base + ['template_key' => 'unrelated', 'subject' => 'Outro', 'changed_by_admin_id' => $editor->id],
        ]);
        $reader = app(EmailTemplateReader::class);
        $revisions = $reader->revisions('welcome');

        self::assertSame(['Mais recente', 'Anterior'], array_column($revisions, 'subject'));
        self::assertSame(['Ana Silva', null], array_column($revisions, 'admin_name'));
        self::assertSame(['Mais recente'], array_column($reader->revisions('welcome', 0), 'subject'));
        self::assertSame([], $reader->revisions('missing'));
    }

    /** @param array<string, mixed> $overrides */
    private function insertTemplate(string $key, array $overrides = []): void
    {
        DB::table('email_templates')->insert($overrides + [
            'template_key' => $key,
            'category_key' => 'team',
            'category_label' => 'Equipe',
            'name' => 'Convite à equipe',
            'description' => 'Modelo de exemplo.',
            'subject' => 'Bem-vindo',
            'default_subject' => 'Bem-vindo',
            'body_text' => 'Texto de exemplo.',
            'default_body_text' => 'Texto de exemplo.',
            'variables_json' => '[]',
        ]);
    }
}
