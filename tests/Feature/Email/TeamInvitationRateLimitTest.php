<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Accounts\AccountService;
use App\Domain\Accounts\TeamInvitationEmailRateLimiter;
use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Email\LocalMailRelay;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Limites conservadores para e-mails de convite/reenvio de equipe:
 * - 3 envios por hora por (organização, destinatário normalizado), compartilhados entre convite e reenvio;
 * - 20 envios por hora por organização, para suportar onboarding legítimo sem permitir disparo em laço.
 */
final class TeamInvitationRateLimitTest extends TestCase
{
    use TruncatesDatabase;

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            DB::table('email_settings')->where('id', 1)->update([
                'enabled' => false,
                'smtp_host' => null,
                'smtp_port' => 587,
                'smtp_encryption' => 'tls',
                'from_email' => null,
                'from_name' => 'Grupizo',
            ]);
        }

        parent::tearDown();
    }

    public function test_default_limits_shared_invite_resend_quota_preserve_active_link_without_pii(): void
    {
        $limiter = app(TeamInvitationEmailRateLimiter::class);
        self::assertSame(3, $limiter->recipientLimit());
        self::assertSame(20, $limiter->organizationLimit());
        self::assertSame(3600, $limiter->windowSeconds());

        config(['app.url' => 'https://painel.example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $this->configureSmtp('mail.example.test');

        $logs = [];
        Log::listen(static function (MessageLogged $event) use (&$logs): void {
            $logs[] = $event->message . ' ' . json_encode($event->context);
        });

        $owner = User::factory()->create(['locale' => 'pt-BR']);
        $this->actingAs($owner)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Alice Convidada',
            'email' => 'alice@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');

        $member = DB::table('organization_members')->where('email', 'alice@example.test')->first();
        self::assertNotNull($member);

        // 2nd and 3rd sends share the same (organization, recipient) bucket.
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $member->id])
            ->assertStatus(303)->assertSessionHas('settings_success');
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $member->id])
            ->assertStatus(303)->assertSessionHas('settings_success');

        $thirdLink = (string) session('team_invite_link.url');
        $beforeLimited = DB::table('organization_members')->where('id', $member->id)->first();
        self::assertNotNull($beforeLimited);
        $this->assertDatabaseCount('email_logs', 3);

        // 4th attempt is blocked without rotating or invalidating the 3rd invite link.
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $member->id])
            ->assertStatus(303)
            ->assertSessionHas('settings_error', __('settings.team.invite_email_rate_limited'))
            ->assertSessionMissing('settings_success');

        $afterLimited = DB::table('organization_members')->where('id', $member->id)->first();
        self::assertNotNull($afterLimited);
        self::assertSame($beforeLimited->invite_selector, $afterLimited->invite_selector);
        self::assertSame($beforeLimited->invite_token_hash, $afterLimited->invite_token_hash);
        $this->assertDatabaseCount('email_logs', 3);

        // Previous link remains accepted on the invitation page.
        $this->get('/accept-invite?selector=' . $beforeLimited->invite_selector)->assertOk();

        // Throttle keys and warning logs never contain email, URL, or token PII.
        $throttles = DB::table('auth_throttles')->get();
        self::assertCount(2, $throttles);
        foreach ($throttles as $throttle) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $throttle->identifier_hash);
            self::assertStringNotContainsString('alice', (string) $throttle->identifier_hash);
            self::assertStringNotContainsString('example.test', (string) $throttle->identifier_hash);
        }
        self::assertNotEmpty($logs);
        $joinedLogs = strtolower(implode("\n", $logs));
        self::assertStringContainsString('rate limit exceeded', $joinedLogs);
        self::assertStringNotContainsString('alice', $joinedLogs);
        self::assertStringNotContainsString('example.test', $joinedLogs);
        self::assertStringNotContainsString($thirdLink, $joinedLogs);
        self::assertStringNotContainsString((string) $beforeLimited->invite_selector, $joinedLogs);

        // Once the window expires, sending resumes cleanly.
        $this->travel(61)->minutes();
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $member->id])
            ->assertStatus(303)->assertSessionHas('settings_success');
        $this->assertDatabaseCount('email_logs', 4);
    }

    public function test_case_and_whitespace_variants_share_recipient_quota_and_preserve_copy_link_on_invite(): void
    {
        config(['app.url' => 'https://painel.example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $this->configureSmtp('mail.example.test');
        $owner = User::factory()->create();

        $this->actingAs($owner)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Alice Variacao',
            'email' => 'Alice@Example.Test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');
        $memberId = (int) DB::table('organization_members')->where('email', 'alice@example.test')->value('id');

        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $memberId])
            ->assertStatus(303)->assertSessionHas('settings_success');
        $this->post(route('settings.team.update'), ['action' => 'remove', 'member_id' => $memberId])
            ->assertStatus(303);

        // 3rd send with uppercase + surrounding whitespace hits the exact same normalized recipient digest.
        $this->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Alice Variacao',
            'email' => '  ALICE@EXAMPLE.TEST  ',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');
        $secondMemberId = (int) DB::table('organization_members')->where('email', 'alice@example.test')->value('id');
        $this->post(route('settings.team.update'), ['action' => 'remove', 'member_id' => $secondMemberId])
            ->assertStatus(303);
        $this->assertDatabaseCount('email_logs', 3);

        // 4th invite for the same normalized email preserves member creation & copyable link, but blocks email queueing.
        $this->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Alice Variacao',
            'email' => 'alice@EXAMPLE.test',
            'access_scope' => 'all',
        ])->assertStatus(303)
            ->assertSessionHas('team_invite_link')
            ->assertSessionHas('settings_error', __('settings.team.invite_email_rate_limited_copy_link'));
        $this->assertDatabaseCount('email_logs', 3);

        // Another recipient in the same organization is still allowed and did not lose org quota on the blocked attempt.
        $this->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Bob Colega',
            'email' => 'bob@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');
        $this->assertDatabaseCount('email_logs', 4);
    }

    public function test_organization_isolation_and_organization_wide_limit(): void
    {
        config([
            'app.url' => 'https://painel.example.test',
            'grupizo.outbound_mail.invite_organization_limit' => 4,
            'grupizo.outbound_mail.invite_recipient_limit' => 3,
        ]);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $this->configureSmtp('mail.example.test');

        $ownerA = User::factory()->create(['email' => 'owner-a@example.test']);
        $ownerB = User::factory()->create(['email' => 'owner-b@example.test']);

        $this->actingAs($ownerA);
        for ($i = 1; $i <= 4; $i++) {
            $this->post(route('settings.team.update'), [
                'action' => 'invite',
                'name' => 'Pessoa ' . $i,
                'email' => "dest{$i}@example.test",
                'access_scope' => 'all',
            ])->assertStatus(303)->assertSessionHas('settings_success');
        }
        $this->assertDatabaseCount('email_logs', 4);

        // 5th distinct recipient in Org A hits the org-wide limit: copyable link kept, no email queued.
        $this->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Pessoa 5',
            'email' => 'dest5@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)
            ->assertSessionHas('team_invite_link')
            ->assertSessionHas('settings_error', __('settings.team.invite_email_rate_limited_copy_link'));
        $this->assertDatabaseCount('email_logs', 4);

        // Resending an existing Org A invite is also blocked without invalidating its selector/token.
        $member4 = DB::table('organization_members')->where('email', 'dest4@example.test')->first();
        self::assertNotNull($member4);
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $member4->id])
            ->assertStatus(303)
            ->assertSessionHas('settings_error', __('settings.team.invite_email_rate_limited'));
        $member4After = DB::table('organization_members')->where('id', $member4->id)->first();
        self::assertNotNull($member4After);
        self::assertSame($member4->invite_selector, $member4After->invite_selector);
        self::assertSame($member4->invite_token_hash, $member4After->invite_token_hash);

        // Org B is completely isolated: it can invite and resend the exact same recipient email.
        $this->flushSession();
        $this->actingAs($ownerB)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Pessoa 1 em B',
            'email' => 'dest1@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');
        $memberB = DB::table('organization_members')
            ->where('email', 'dest1@example.test')
            ->orderByDesc('id')
            ->first();
        self::assertNotNull($memberB);
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $memberB->id])
            ->assertStatus(303)->assertSessionHas('settings_success');
        $this->assertDatabaseCount('email_logs', 6);
    }

    public function test_smtp_disabled_or_unavailable_preserves_invite_creation_and_repeated_link_renewal(): void
    {
        config(['app.url' => 'https://painel.example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $owner = User::factory()->create();

        // SMTP completely disabled by default.
        $this->actingAs($owner)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Sem Email',
            'email' => 'sem-email@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success')->assertSessionHas('team_invite_link');

        $memberId = (int) DB::table('organization_members')->where('email', 'sem-email@example.test')->value('id');
        for ($i = 0; $i < 4; $i++) {
            $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $memberId])
                ->assertStatus(303)
                ->assertSessionHas('settings_success')
                ->assertSessionHas('team_invite_link');
        }
        $this->assertDatabaseCount('email_logs', 0);
        $this->assertDatabaseCount('auth_throttles', 0);

        // Local relay configured in DB but disabled in runtime config (delivery unavailable).
        $this->configureSmtp(LocalMailRelay::HOST);
        for ($i = 0; $i < 4; $i++) {
            $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $memberId])
                ->assertStatus(303)
                ->assertSessionHas('settings_success')
                ->assertSessionHas('team_invite_link');
        }
        $this->assertDatabaseCount('email_logs', 0);
        $this->assertDatabaseCount('auth_throttles', 0);
    }

    public function test_permissions_are_preserved_and_password_recovery_is_untouched(): void
    {
        config([
            'app.url' => 'https://painel.example.test',
            'grupizo.outbound_mail.invite_organization_limit' => 3,
            'grupizo.outbound_mail.invite_recipient_limit' => 3,
        ]);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $this->configureSmtp('mail.example.test');

        $ownerA = User::factory()->create(['email' => 'owner-perm-a@example.test']);
        $ownerB = User::factory()->create(['email' => 'owner-perm-b@example.test']);
        $ctxB = app(AccountService::class)->ensureForUser($ownerB);
        $inviteB = app(AccountService::class)->inviteMember($ctxB->organizationId, (int) $ownerB->id, 'Membro B', 'membro-b@example.test', true, []);

        // Owner A cannot resend Org B's member and does not consume any quota.
        $this->actingAs($ownerA)->post(route('settings.team.update'), [
            'action' => 'resend',
            'member_id' => $inviteB['member_id'],
        ])->assertStatus(303)->assertSessionHas('settings_error', __('accounts.errors.member_not_found'));
        $this->assertDatabaseCount('auth_throttles', 0);
        $this->assertDatabaseCount('email_logs', 0);

        // Non-owner active member cannot access POST /settings/team at all.
        $ctxA = app(AccountService::class)->ensureForUser($ownerA);
        $regularMember = User::factory()->create(['email' => 'regular-member@example.test']);
        DB::table('organization_members')->insert([
            'organization_id' => $ctxA->organizationId,
            'user_id' => $regularMember->id,
            'invited_name' => 'Membro Regular',
            'email' => $regularMember->email,
            'role' => 'member',
            'all_clients' => true,
            'status' => 'active',
            'accepted_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->flushSession();
        $this->actingAs($regularMember)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Tentativa',
            'email' => 'tentativa@example.test',
            'access_scope' => 'all',
        ])->assertForbidden();
        $this->assertDatabaseCount('auth_throttles', 0);

        // Exhaust Org A's invite + recipient limits on a verified user without membership.
        $verifiedUser = User::factory()->create(['email' => 'recovery-target@example.test', 'first_name' => 'Alvo']);
        $this->flushSession();
        $this->actingAs($ownerA)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Alvo',
            'email' => $verifiedUser->email,
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');
        $targetMemberId = (int) DB::table('organization_members')->where('email', $verifiedUser->email)->value('id');
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $targetMemberId])->assertSessionHas('settings_success');
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $targetMemberId])->assertSessionHas('settings_success');
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $targetMemberId])
            ->assertSessionHas('settings_error', __('settings.team.invite_email_rate_limited'));
        $this->assertDatabaseCount('email_logs', 3);

        // Password recovery for that exact same email remains completely unaffected.
        Auth::logout();
        $this->post('/forgot-password', ['email' => $verifiedUser->email])
            ->assertStatus(303)
            ->assertSessionHas('success');
        self::assertSame(1, DB::table('email_logs')->where('template_key', 'account.password_recovery')->count());
    }

    #[DataProvider('rateLimitedMessagesByLocale')]
    public function test_rate_limit_feedback_follows_the_owners_locale(string $locale, string $resendMessage, string $inviteMessage): void
    {
        config([
            'app.url' => 'https://painel.example.test',
            'grupizo.outbound_mail.invite_recipient_limit' => 1,
            'grupizo.outbound_mail.invite_organization_limit' => 5,
        ]);
        app(EmailTemplateCatalog::class)->provision($locale);
        $this->configureSmtp('mail.example.test');
        $owner = User::factory()->create(['locale' => $locale]);

        $this->actingAs($owner)->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Pessoa Idioma',
            'email' => 'idioma@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)->assertSessionHas('settings_success');

        $memberId = (int) DB::table('organization_members')->where('email', 'idioma@example.test')->value('id');
        $this->post(route('settings.team.update'), ['action' => 'resend', 'member_id' => $memberId])
            ->assertStatus(303)->assertSessionHas('settings_error', $resendMessage);

        $this->post(route('settings.team.update'), ['action' => 'remove', 'member_id' => $memberId])
            ->assertStatus(303);
        $this->post(route('settings.team.update'), [
            'action' => 'invite',
            'name' => 'Pessoa Idioma',
            'email' => 'idioma@example.test',
            'access_scope' => 'all',
        ])->assertStatus(303)
            ->assertSessionHas('team_invite_link')
            ->assertSessionHas('settings_error', $inviteMessage);
    }

    public function test_postgresql_row_lock_serializes_concurrent_invite_email_reservations(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Exercises PostgreSQL FOR UPDATE serialization across two database connections.');
        }

        config([
            'grupizo.outbound_mail.invite_recipient_limit' => 2,
            'grupizo.outbound_mail.invite_organization_limit' => 10,
        ]);
        $limiter = app(TeamInvitationEmailRateLimiter::class);

        // Seed attempt 1 so both rows exist and are committed in PostgreSQL.
        self::assertTrue($limiter->reserve(42, 'concorrente@example.test')['allowed']);

        $orgHash = $limiter->organizationKey(42);
        config(['database.connections.competing_invite_throttle' => DB::connection()->getConfig()]);
        $competitor = DB::connection('competing_invite_throttle');
        $competitor->beginTransaction();
        try {
            $competitor->table('auth_throttles')
                ->where('action_name', TeamInvitationEmailRateLimiter::ACTION_ORGANIZATION)
                ->where('identifier_hash', $orgHash)
                ->lockForUpdate()
                ->first();

            // Primary connection must wait on the locked organization throttle row rather than racing past the limit.
            DB::statement("SET lock_timeout = '150ms'");
            try {
                $limiter->reserve(42, 'concorrente@example.test');
                self::fail('A competing transaction holds the organization throttle row lock.');
            } catch (PDOException $error) {
                self::assertSame('55P03', (string) $error->getCode());
            }

            // Competitor completes the 2nd (final) reservation and commits.
            $recipientHash = $limiter->recipientKey(42, 'concorrente@example.test');
            $competitor->table('auth_throttles')
                ->where('action_name', TeamInvitationEmailRateLimiter::ACTION_RECIPIENT)
                ->where('identifier_hash', $recipientHash)
                ->update([
                    'attempts' => 2,
                    'locked_until' => gmdate('Y-m-d H:i:s', time() + 3600),
                ]);
            $competitor->commit();
        } finally {
            if ($competitor->transactionLevel() > 0) {
                $competitor->rollBack();
            }
            DB::purge('competing_invite_throttle');
            DB::statement('RESET lock_timeout');
        }

        // Once the lock is released, the primary connection sees the committed 2/2 count and blocks the 3rd attempt.
        $decision = $limiter->reserve(42, 'concorrente@example.test');
        self::assertFalse($decision['allowed']);
        self::assertSame('recipient', $decision['scope']);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function rateLimitedMessagesByLocale(): array
    {
        return [
            'pt-BR' => [
                'pt-BR',
                'Limite temporário de envio de e-mails de convite atingido. Aguarde antes de reenviar; o link anterior continua válido.',
                'O link de convite foi gerado para cópia, mas o envio de e-mail atingiu o limite temporário. Compartilhe o link manualmente ou aguarde para enviar novos e-mails.',
            ],
            'en-US' => [
                'en-US',
                'Temporary invitation email limit reached. Wait before sending again; the previous link remains valid.',
                'The invitation link was generated to copy, but email sending reached the temporary limit. Share the link manually or wait before sending new emails.',
            ],
            'es-ES' => [
                'es-ES',
                'Se alcanzó el límite temporal de envío de correos de invitación. Espera antes de reenviar; el enlace anterior sigue siendo válido.',
                'Se generó el enlace de invitación para copiarlo, pero el envío de correos alcanzó el límite temporal. Comparte el enlace manualmente o espera para enviar nuevos correos.',
            ],
        ];
    }

    private function configureSmtp(string $host): void
    {
        DB::table('email_settings')->where('id', 1)->update([
            'enabled' => true,
            'smtp_host' => $host,
            'smtp_encryption' => 'none',
            'smtp_port' => 25,
            'from_email' => 'noreply@sender.test',
            'from_name' => 'Grupizo',
        ]);
    }
}
