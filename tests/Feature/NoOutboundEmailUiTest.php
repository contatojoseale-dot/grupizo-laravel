<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounts\AccountService;
use App\Domain\Accounts\InstallationAdministration;
use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class NoOutboundEmailUiTest extends TestCase
{
    use RefreshDatabase;

    public function testForgotPasswordScreenRemovesEmailFormAcrossLocales(): void
    {
        foreach (['pt-BR', 'en-US', 'es-ES'] as $locale) {
            app()->setLocale(str_replace('-', '_', $locale));

            $response = $this->withSession(['locale' => $locale])->get('/forgot-password');

            $response->assertOk();
            $response->assertDontSee('name="email"', false);
            $response->assertDontSee('action="' . route('password.email') . '"', false);
            $response->assertSee(route('password.recover'), false);
            $response->assertSee(__('password-recovery.use_codes'));
            $response->assertSee(__('password-recovery.contact_admin'));
            $response->assertSee(route('login'), false);
        }
    }

    public function testResetPasswordProvidesManualNoScriptTokenFallbackWithoutQuerySecret(): void
    {
        $selector = str_repeat('a', 18);

        $response = $this->get('/reset-password?selector=' . $selector);

        $response->assertOk();
        $response->assertSee('data-password-reset-link', false);
        $response->assertSee('<noscript>', false);
        $response->assertSee('action="' . route('password.reset.link') . '"', false);
        $response->assertSee('name="selector" value="' . $selector . '"', false);
        $response->assertSee('name="token"', false);
        $response->assertSee(__('password-recovery.manual_token_submit'));
    }

    public function testInstallationScreenRemovesSmtpFormAndKeepsServiceStatusAndAudit(): void
    {
        $adminEmail = 'admin.install@example.test';
        app(InstallationAdministration::class)->createFirstOwner(
            $adminEmail,
            'Cedar!Ridge72*Atlas',
            'Admin User',
            false,
        );

        $this->post('/login', [
            'email' => $adminEmail,
            'password' => 'Cedar!Ridge72*Atlas',
        ])->assertRedirect(route('dashboard'));

        $response = $this->get('/settings/installation');

        $response->assertOk();
        $response->assertSee(__('installation.status'));
        $response->assertSee(__('installation.audit'));
        $response->assertDontSee('name="smtp_host"', false);
        $response->assertDontSee('name="smtp_password"', false);
        $response->assertDontSee('name="from_email"', false);
        $response->assertDontSee('action="' . route('settings.installation.update') . '"', false);

        foreach (['pt-BR', 'en-US', 'es-ES'] as $locale) {
            app()->setLocale(str_replace('-', '_', $locale));
            self::assertStringNotContainsStringIgnoringCase('smtp', __('installation.workers_description'));
        }
    }

    public function testTeamScreenKeepsEmailIdentityLinkInvitesAndGuestResetAction(): void
    {
        $accounts = app(AccountService::class);
        $passwordHash = app(PasswordPolicy::class)->hash('Cedar!Ridge72*Atlas');
        $owner = User::factory()->create(['password_hash' => $passwordHash]);
        $organizationId = $accounts->ensureForUser($owner)->organizationId;

        $invite = $accounts->inviteMember($organizationId, $owner->id, 'Guest Member', 'guest.ui@example.test', true, []);
        $accounts->acceptInvite($invite['member_id'], $invite['token'], 'Cedar!Ridge72*Atlas');

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'Cedar!Ridge72*Atlas',
        ])->assertRedirect(route('dashboard'));

        $response = $this->get('/settings/team');

        $response->assertOk();
        $response->assertSee('guest.ui@example.test');
        $response->assertSee('value="reset_password"', false);
        $response->assertSee(__('password-recovery.reset_guest'));
        $response->assertSee(__('installation.invitation_hint'));
        $response->assertDontSee('Não é necessário configurar e-mail');
    }

    public function testGoogleCalendarNodeConfigRemovesEmailAttendeesAndNotifications(): void
    {
        $source = file_get_contents(base_path('public/assets/js/automation-editor/node-configs/google.js'));
        self::assertIsString($source);
        self::assertStringContainsString("'google.calendar_create_event'", $source);
        self::assertStringContainsString("textarea('description'", $source);
        self::assertStringContainsString("text('location'", $source);
        self::assertStringNotContainsString("textarea('attendees'", $source);
        self::assertStringNotContainsString("select('notification'", $source);
    }

    public function testReadmeDocumentsNoOutboundEmailRecoveryAndRemovesSmtpSetup(): void
    {
        $readme = file_get_contents(base_path('README.md'));
        self::assertIsString($readme);
        self::assertStringContainsString('grupizo:password-reset-link', $readme);
        self::assertStringNotContainsString('grupizo:provision-email-templates', $readme);
        self::assertStringNotContainsString('E-mail transacional de saída', $readme);
        self::assertStringNotContainsString('grupizo-outbound', $readme);
        self::assertStringNotContainsString('grupizo-dkim', $readme);
    }
}
