<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Domain\Auth\UserAccountTokens;
use App\Domain\Email\EmailTemplateCatalog;
use App\Domain\Security\PersonalData;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class PasswordRecoveryQueueTest extends TestCase
{
    use RefreshDatabase;

    public function testVerifiedAccountReceivesTemplatedRecoveryThroughTheEncryptedQueue(): void
    {
        Mail::fake();
        config(['app.url' => 'https://painel.example.test']);
        app(EmailTemplateCatalog::class)->provision('pt-BR');
        $user = User::factory()->create(['first_name' => 'Pessoa']);
        $this->post('http://other.example.test/forgot-password', ['email' => $user->email])->assertStatus(303)
            ->assertSessionHas('success');
        $job = DB::table('email_logs')->first();
        self::assertNotNull($job);
        self::assertSame('account.password_recovery', $job->template_key);
        self::assertSame('account.password_recovery', $job->subject);
        self::assertTrue((bool) $job->sensitive);
        $message = json_decode(app(PersonalData::class)->decrypt((string) $job->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($message);
        self::assertSame($user->email, $message['to']);
        self::assertStringContainsString('Pessoa', $message['text']);
        self::assertStringNotContainsString('other.example.test', $message['text']);
        self::assertSame(1, preg_match('~https://painel\.example\.test/reset-password\?selector=([a-f0-9]{18})&token=([a-f0-9]{64})~', $message['text'], $match));
        $this->assertDatabaseHas('password_resets', [
            'user_id' => $user->id, 'selector' => $match[1], 'token_hash' => hash('sha256', $match[2]), 'used_at' => null,
        ]);
        self::assertStringNotContainsString($match[2], (string) $job->payload_encrypted);
        Mail::assertNothingOutgoing();
    }

    public function testUnavailableTemplateRollsBackTokenAndKeepsThePublicResponseGeneric(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $prior = app(UserAccountTokens::class)->createPasswordReset($user->id);
        $unverified = User::factory()->unverified()->create();
        foreach ([$user->email, $unverified->email, 'unknown@example.test'] as $email) {
            $this->post('/forgot-password', ['email' => $email])->assertStatus(303)->assertSessionHas('success');
        }
        $this->assertDatabaseCount('password_resets', 1);
        $this->assertDatabaseHas('password_resets', ['selector' => $prior['selector'], 'used_at' => null]);
        $this->assertDatabaseCount('email_logs', 0);
        Mail::assertNothingOutgoing();
    }
}
