<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\LocalMailRelay;
use App\Domain\Installation\InstallationEmailSettingsService;
use App\Domain\Security\PersonalData;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TeamInvitationQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_invite_and_explicit_renewal_use_the_encrypted_queue_and_keep_the_public_copy_link(): void
    {
        config(['app.url' => 'https://painel.example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $this->configureSmtp('mail.example.test');
        $owner = User::factory()->create();

        $this->actingAs($owner)->post('http://other.example.test/settings/team', [
            'action' => 'invite', 'name' => 'Convidada', 'email' => 'invitee@example.test', 'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');
        $link = $this->assertQueuedInvite();
        $member = DB::table('organization_members')->where('email', 'invitee@example.test')->first();
        self::assertNotNull($member);
        self::assertStringContainsString('selector=' . $member->invite_selector, $link);
        self::assertStringContainsString('#token=', $link);
        self::assertStringNotContainsString('other.example', $link);
        $this->get(route('settings.team'))->assertOk()->assertSee($link);

        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $member->id])
            ->assertStatus(303)->assertSessionHas('settings_success');
        $renewed = $this->assertQueuedInvite();
        self::assertNotSame($link, $renewed);
        $this->assertDatabaseCount('email_logs', 2);
    }

    public function test_copyable_invite_is_kept_when_local_delivery_is_inactive(): void
    {
        $this->configureSmtp(LocalMailRelay::HOST);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $this->actingAs(User::factory()->create())->post(route('settings.team.update'), [
            'action' => 'invite', 'name' => 'Convidada', 'email' => 'invitee@example.test', 'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('team_invite_link');

        $this->assertDatabaseCount('email_logs', 0);
    }

    public function test_local_relay_is_usable_only_when_opted_in_with_matching_sender_and_no_login_or_tls(): void
    {
        $this->configureSmtp(LocalMailRelay::HOST);
        $settings = app(InstallationEmailSettingsService::class);
        self::assertFalse($settings->configured());
        config(['grupizo.outbound_mail.enabled' => true, 'grupizo.outbound_mail.from' => 'other@sender.test']);
        self::assertFalse($settings->configured());
        config(['grupizo.outbound_mail.from' => 'noreply@sender.test']);
        self::assertFalse($settings->configured());
        config(['app.url' => 'https://painel.example.test']);
        self::assertTrue($settings->configured());
        DB::table('email_settings')->where('id', 1)->update(['smtp_encryption' => 'tls']);
        self::assertFalse($settings->configured());

        DB::table('email_settings')->where('id', 1)->update(['smtp_host' => 'mail.example.test', 'smtp_port' => 587]);
        self::assertTrue($settings->configured());
    }

    private function assertQueuedInvite(): string
    {
        $job = DB::table('email_logs')->latest('id')->first();
        self::assertNotNull($job);
        self::assertSame('team.invitation', $job->template_key);
        self::assertSame('team.invitation', $job->subject);
        self::assertSame('queued', $job->status);
        self::assertTrue((bool) $job->sensitive);
        $link = session('team_invite_link.url');
        self::assertIsString($link);
        self::assertStringStartsWith('https://painel.example.test/accept-invite?selector=', $link);
        $message = json_decode(app(PersonalData::class)->decrypt((string) $job->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString($link, $message['text']);
        self::assertStringNotContainsString($link, (string) $job->payload_encrypted);

        return $link;
    }

    private function configureSmtp(string $host): void
    {
        DB::table('email_settings')->where('id', 1)->update([
            'enabled' => true, 'smtp_host' => $host, 'smtp_encryption' => 'none', 'smtp_port' => 25,
            'from_email' => 'noreply@sender.test', 'from_name' => 'Grupizo',
        ]);
    }
}
