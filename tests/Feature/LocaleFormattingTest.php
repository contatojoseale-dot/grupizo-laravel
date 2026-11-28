<?php

declare(strict_types=1);

namespace Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

final class LocaleFormattingTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    #[TestWith(['pt-BR', '0,0%', '27/11/2026', '23:23'])]
    #[TestWith(['en-US', '0.0%', '11/27/2026', '11:23 PM'])]
    #[TestWith(['es-ES', '0,0%', '27/11/2026', '23:23'])]
    public function testAutomationsAndGroupsFollowActiveLocaleFormatting(
        string $locale,
        string $expectedFailureRate,
        string $expectedDate,
        string $expectedTime,
    ): void {
        $workspace = $this->campaignWorkspace('locale-fmt-' . strtolower($locale));
        $owner = $workspace['owner'];
        $owner->forceFill(['locale' => $locale])->save();

        DB::table('whatsapp_group_catalog')->insert([
            'whatsapp_account_id' => $workspace['primary'],
            'group_jid' => '120363000000000001@g.us',
            'entity_type' => 'group',
            'group_name' => 'Grupo Locale',
            'member_count' => 12,
            'availability_status' => 'active',
            'last_synced_at' => '2026-11-28 02:23:00',
            'created_at' => '2026-11-28 02:23:00',
            'updated_at' => '2026-11-28 02:23:00',
        ]);

        $automations = $this->actingAs($owner)
            ->withSession(['active_client_id' => $workspace['client']])
            ->get('/automations')
            ->assertOk();

        $automations->assertSee($expectedFailureRate);
        if ($locale === 'en-US') {
            $automations->assertDontSee('0,0%');
        }

        $groups = $this->actingAs($owner)
            ->withSession(['active_client_id' => $workspace['client']])
            ->get('/groups')
            ->assertOk();

        $groups->assertSee($expectedDate);
        $groups->assertSee($expectedTime);
        if ($locale === 'en-US') {
            $groups->assertDontSee('27/11/2026');
            $groups->assertSee('/ 4,000');
        }
    }

    public function testSecuritySettingsFormatsSessionDatePerLocaleWithoutHardcodedPortuguesePreposition(): void
    {
        $workspace = $this->campaignWorkspace('locale-sec');
        $owner = $workspace['owner'];
        $owner->forceFill(['locale' => 'en-US'])->save();

        $sessionUtc = new DateTimeImmutable('yesterday 02:23:00', new DateTimeZone('UTC'));
        $sessionLocal = $sessionUtc->setTimezone(new DateTimeZone('America/Sao_Paulo'));
        $expectedEn = $sessionLocal->format('m/d/Y') . ' at ' . $sessionLocal->format('g:i A');

        DB::table('user_sessions')->insert([
            'user_id' => $owner->id,
            'session_hash' => hash('sha256', 'session-token-locale-test'),
            'ip_hash' => hash('sha256', '127.0.0.1'),
            'user_agent' => 'PHPUnit',
            'created_at' => $sessionUtc->format('Y-m-d H:i:s'),
            'last_seen_at' => $sessionUtc->format('Y-m-d H:i:s'),
            'revoked_at' => null,
        ]);

        $this->actingAs($owner)
            ->get('/settings/security')
            ->assertOk()
            ->assertSee($expectedEn)
            ->assertDontSee('às');
    }

    public function testContactsSavedAtConvertsUtcToLocalTimezoneAndFollowsLocale(): void
    {
        $workspace = $this->campaignWorkspace('locale-contacts');
        $owner = $workspace['owner'];
        $owner->forceFill(['locale' => 'pt-BR'])->save();

        DB::table('contacts')->insert([
            'client_id' => $workspace['client'],
            'phone' => '5511988887777',
            'phone_normalized' => '5511988887777',
            'name' => 'Contato Fuso',
            'created_at' => '2026-11-28 02:23:00',
            'updated_at' => '2026-11-28 02:23:00',
        ]);

        $this->actingAs($owner)
            ->withSession(['active_client_id' => $workspace['client']])
            ->get('/contacts')
            ->assertOk()
            ->assertSee('27/11/2026')
            ->assertSee('<small>23:23</small>', false)
            ->assertDontSee('<small>02:23</small>', false);

        $owner->forceFill(['locale' => 'en-US'])->save();

        $this->actingAs($owner)
            ->withSession(['active_client_id' => $workspace['client']])
            ->get('/contacts')
            ->assertOk()
            ->assertSee('11/27/2026')
            ->assertSee('<small>11:23 PM</small>', false);
    }

    public function testPanelScriptsAvoidHardcodedPtBrInNumberAndDateFormatters(): void
    {
        foreach ([
            'public/assets/js/automation-editor/execution-history.js',
            'public/assets/js/automation-editor/main.js',
            'public/assets/js/campaign-detail.js',
            'public/assets/js/contacts.js',
            'public/assets/js/groups.js',
        ] as $relativePath) {
            $source = file_get_contents(base_path($relativePath));
            self::assertIsString($source, $relativePath);
            self::assertDoesNotMatchRegularExpression(
                '/(?:toLocaleString|DateTimeFormat)\(\s*[\'"]pt-BR[\'"]/',
                $source,
                "{$relativePath} ainda fixa 'pt-BR' em formatador de número/data",
            );
        }
    }
}
