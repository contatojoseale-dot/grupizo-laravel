<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Accounts\AccountService;
use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Security\PersonalData;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class EmailWorkerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function testLegacyMailConfigurationAndJobsStayInertAndIntact(): void
    {
        Mail::fake();
        $owner = User::factory()->create();
        app(AccountService::class)->ensureForUser($owner);
        DB::table('installation_administrators')->insert([
            'user_id' => $owner->id, 'created_at' => now(),
        ]);

        $encryptedPassword = app(PersonalData::class)->encrypt('old-secret-fixture');
        DB::table('email_settings')->where('id', 1)->update([
            'enabled' => true,
            'smtp_host' => 'grupizo-outbound',
            'smtp_password_encrypted' => $encryptedPassword,
        ]);
        DB::table('email_setting_versions')->insert([
            'provider' => 'smtp', 'settings_encrypted' => $encryptedPassword,
        ]);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        DB::table('email_templates')->where('template_key', 'team.invitation')->update(['subject' => 'Customizado']);
        foreach (['queued', 'retry', 'processing', 'failed', 'sent'] as $status) {
            DB::table('email_logs')->insert([
                'recipient' => 'guest@example.test',
                'subject' => 'Histórico',
                'status' => $status,
                'payload_encrypted' => 'encrypted-fixture',
                'lock_token' => $status === 'processing' ? str_repeat('a', 32) : null,
            ]);
        }
        $originalJobs = DB::table('email_logs')->orderBy('id')->get()->all();
        $originalResets = DB::table('password_resets')->count();
        foreach ([$owner->email, 'unknown@example.test'] as $email) {
            $this->post('/forgot-password', ['email' => $email])
                ->assertStatus(303)->assertRedirect(route('password.request'));
        }
        self::assertSame($originalResets, DB::table('password_resets')->count());

        $this->actingAs($owner)->post('/settings/installation', [
            'smtp_host' => 'smtp.example.test',
            'enabled' => true,
        ])->assertGone();
        $this->artisan('grupizo:email-worker', ['--once' => true])->assertSuccessful();

        $this->post('/settings/team', [
            'action' => 'invite',
            'name' => 'Guest Example',
            'email' => 'guest@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('team_invite_link');
        $firstLink = session('team_invite_link.url');
        self::assertIsString($firstLink);
        $member = DB::table('organization_members')->where('role', 'member')->first();
        self::assertNotNull($member);
        $this->post('/settings/team', ['action' => 'resend', 'member_id' => $member->id])
            ->assertStatus(303)->assertSessionHas('team_invite_link');
        self::assertNotSame($firstLink, session('team_invite_link.url'));
        $this->assertDatabaseMissing('organization_members', ['id' => $member->id, 'invite_selector' => $member->invite_selector]);

        self::assertEquals($originalJobs, DB::table('email_logs')->orderBy('id')->get()->all());
        $this->assertDatabaseHas('email_settings', [
            'id' => 1,
            'enabled' => true,
            'smtp_host' => 'grupizo-outbound',
            'smtp_password_encrypted' => $encryptedPassword,
        ]);
        $this->assertDatabaseHas('email_setting_versions', ['settings_encrypted' => $encryptedPassword]);
        $this->assertDatabaseHas('email_templates', ['template_key' => 'team.invitation', 'subject' => 'Customizado']);
        Mail::assertNothingOutgoing();
    }

    public function testFrameworkMailConfigDoesNotOfferNetworkTransports(): void
    {
        self::assertSame(['array'], array_keys(config('mail.mailers')));
        self::assertSame('array', config('mail.default'));
        $this->expectException(\InvalidArgumentException::class);
        Mail::mailer('smtp');
    }
}
