<?php

declare(strict_types=1);

namespace Tests\Feature\Automations;

use App\Domain\Automations\AutomationEngine;
use App\Domain\Automations\AutomationWorkflow;
use App\Support\LegacyDb;
use ReflectionMethod;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;
use Throwable;

/**
 * Porte de tests/automation_contact_nodes.php do original.
 */
final class AutomationContactNodesTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        /** Regressões dos contratos de contato e validação de mídia dos nodes. */


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,plan_code) VALUES (1,'owner@example.test','x','free')");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Cliente')");
        $this->legacyOrganizations();

        $upsert = new ReflectionMethod(AutomationEngine::class, 'upsertContact');
        $find = new ReflectionMethod(AutomationEngine::class, 'findContactBy');
        $created = $upsert->invoke(app(AutomationEngine::class), 10, '5516999999999', 'Lucas', 'Lucas@Example.Test', 'update');
        $kept = $upsert->invoke(app(AutomationEngine::class), 10, '5516999999999', 'Nome alterado', 'outro@example.test', 'keep');
        $updated = $upsert->invoke(app(AutomationEngine::class), 10, '5516999999999', 'Lucas Pereira', 'novo@example.test', 'update');
        $byEmail = $find->invoke(app(AutomationEngine::class), 10, 'email', 'NOVO@example.test');
        $legacyMobile = $upsert->invoke(app(AutomationEngine::class), 10, '551691234567', 'Contato legado', '', 'update');
        $canonicalMobile = $upsert->invoke(app(AutomationEngine::class), 10, '5516991234567', 'Contato canônico', '', 'update');
        $legacyAgain = $upsert->invoke(app(AutomationEngine::class), 10, '551691234567', 'Contato recebido', '', 'update');
        $equivalentCount = (int) $pdo->query("SELECT COUNT(*) FROM contacts WHERE phone_normalized IN ('551691234567','5516991234567')")->fetchColumn();

        $mediaTypesAccepted = true;
        foreach (['text', 'image', 'video', 'audio', 'document'] as $type) {
            $config = [
                'account_id' => 1,
                'recipient' => '5516999999999',
                'message_type' => $type,
                'message' => 'Olá',
                'media' => $type === 'text' ? '' : 'https://cdn.example.test/arquivo.' . match ($type) {
                    'image' => 'jpg', 'video' => 'mp4', 'audio' => 'mp3', default => 'pdf',
                },
            ];
            $workflow = [
                'nodes' => [
                    ['id' => 'trigger', 'type' => 'trigger.manual', 'name' => 'Manual', 'config' => [], 'position' => ['x' => 0, 'y' => 0]],
                    ['id' => 'send', 'type' => 'whatsapp.send', 'name' => 'Enviar', 'config' => $config, 'position' => ['x' => 300, 'y' => 0]],
                ],
                'edges' => [['source' => 'trigger', 'target' => 'send', 'branch' => 'default']],
            ];
            try {
                app(AutomationWorkflow::class)->normalize($workflow, true);
            } catch (Throwable) {
                $mediaTypesAccepted = false;
            }
        }

        $checks = [
            'criação persiste e-mail normalizado' => ($created['created'] ?? false) === true && ($created['email'] ?? null) === 'lucas@example.test',
            'manter preserva dados existentes' => ($kept['updated'] ?? true) === false && ($kept['name'] ?? null) === 'Lucas' && ($kept['email'] ?? null) === 'lucas@example.test',
            'atualizar modifica nome e e-mail' => ($updated['updated'] ?? false) === true && ($updated['name'] ?? null) === 'Lucas Pereira' && ($updated['email'] ?? null) === 'novo@example.test',
            'busca por e-mail ignora caixa' => is_array($byEmail) && (int) ($byEmail['id'] ?? 0) === (int) ($created['id'] ?? 0),
            'automação não duplica versões com e sem 9' => $equivalentCount === 1
                && (int) ($legacyMobile['id'] ?? 0) === (int) ($canonicalMobile['id'] ?? 0)
                && (int) ($canonicalMobile['id'] ?? 0) === (int) ($legacyAgain['id'] ?? 0)
                && ($legacyAgain['phone'] ?? null) === '5516991234567',
            'cinco tipos de mensagem publicam' => $mediaTypesAccepted,
        ];

        foreach ($checks as $label => $passed) {
        }
        self::assertNotContains(false, $checks, 'Falharam: ' . implode(', ', array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok))));

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
