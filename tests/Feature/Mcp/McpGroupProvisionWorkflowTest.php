<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignGroupProvisionWorkflow;
use App\Domain\Campaigns\CampaignRepository;
use App\Support\LegacyDb;
use DomainException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_group_provision_workflow_smoke.php do original.
 */
final class McpGroupProvisionWorkflowTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users(id,email,password_hash,email_verified_at) VALUES(1,'group-owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients(id,user_id,name) VALUES(10,1,'Controlled groups')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts(id,client_id,connection_id,display_name,phone_number,connection_status) VALUES(100,10,'controlled-group','Controlled','5511999999999','connected')");
        $check = static function (bool $condition, string $message): void {
            if (!$condition) {
                throw new RuntimeException($message);
            }
        };
        $key = str_repeat('a', 32);
        $pdo->exec("INSERT INTO campaigns(id,client_id,whatsapp_account_id,name,message_text,status,creation_key) VALUES(300,10,100,'Controlled','','creating','$key')");
        LegacyDb::begin();
        CampaignGroupProvisionWorkflow::enqueue(
            $pdo,
            300,
            1,
            $key,
            'initial',
            'controlled-group',
            null,
            ['groupName' => 'Controlled group','description' => '','accessMode' => 'private','adminOnly' => true,'picturePath' => null]
        );
        LegacyDb::commit();
        $check(CampaignGroupProvisionWorkflow::dispatchAllowed('controlled-group', $key) === false, 'Queued intent must not authorize external writes');
        $posts = 0;
        $gets = 0;
        $receipt = ['operationKey' => $key,'groupId' => '1234567890@g.us','inviteUrl' => 'https://chat.whatsapp.com/Abcdefghijklmnop','memberCount' => 1,'status' => 'completed'];
        $empty = static fn (array $row): array => ['target_count' => 0,'confirmed' => 0,'failed' => 0];
        $lost = new CampaignGroupProvisionWorkflow(static function () use (&$posts, $pdo): ?array {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Provider inside SQL transaction');
            }$posts++;
            return null;
        }, static fn (): ?array => null, $empty, $empty);
        $check($lost->processOne($key)['status'] === 'external_uncertain', 'Lost response must remain uncertain');
        $lost->processOne($key);
        $check($posts === 1, 'Unknown operation was repeated');
        try {
            app(CampaignRepository::class)->markInitialCreationFailed(300, 1);
            throw new RuntimeException('Unknown reservation released');
        } catch (DomainException) {
        }
        $recover = new CampaignGroupProvisionWorkflow(
            static function () use (&$posts): ?array {
                $posts++;
                throw new RuntimeException('Unexpected POST');
            },
            static function () use (&$gets, $receipt): array {
                $gets++;
                return $receipt;
            },
            $empty,
            $empty
        );
        $check($recover->processOne($key)['status'] === 'completed', 'New worker did not reconcile the existing external group');
        $recover->processOne($key);
        $check($posts === 1 && $gets === 1, 'Completion/repetition must not create another group');
        $check((int)$pdo->query('SELECT COUNT(*) FROM campaign_group_instances WHERE campaign_id=300')->fetchColumn() === 1, 'Provisioned group missing or duplicated');
        $check($pdo->query('SELECT status FROM campaigns WHERE id=300')->fetchColumn() === 'active', 'Campaign activated before full provisioning or not activated');
        CampaignGroupProvisionWorkflow::assertNoPending($pdo, 300);
        $pdo->exec("UPDATE campaigns SET structure_type='group',group_name='Controlled group',group_description='',group_capacity=100 WHERE id=300");
        $import = app(CampaignRepository::class)->reserveExistingGroup(300, 1, '9876543210@g.us');
        $importKey = $import['creation_key'];
        $secondaryConfirmed = false;
        $provisions = 0;
        $importReceipt = ['operationKey' => $importKey,'groupId' => '9876543210@g.us','inviteUrl' => 'https://chat.whatsapp.com/Abcdefghijklmnop','memberCount' => 1,'status' => 'completed'];
        $importWorkflow = new CampaignGroupProvisionWorkflow(
            static function () use (&$posts, $importReceipt): array {
                $posts++;
                return $importReceipt;
            },
            static fn (): array => $importReceipt,
            static function () use (&$provisions): array {
                $provisions++;
                return ['target_count' => 1,'confirmed' => 0,'unknown' => 1];
            },
            static function () use (&$secondaryConfirmed): array {
                return ['target_count' => 1,'confirmed' => $secondaryConfirmed ? 1 : 0,'unknown' => $secondaryConfirmed ? 0 : 1];
            }
        );
        $check($importWorkflow->processOne($importKey)['status'] === 'provisioning_uncertain', 'Incomplete import was marked ready');
        $check(CampaignGroupProvisionWorkflow::hasBlockingJid('9876543210@g.us'), 'Partial import did not protect the resource');
        try {
            app(CampaignRepository::class)->discardExistingGroupReservation($import['instance_id'], 300, 1);
            throw new RuntimeException('Partial import reservation released');
        } catch (DomainException) {
        }
        $importWorkflow->processOne($importKey);
        $check($posts === 2 && $provisions === 1, 'Partial provisioning was repeated');
        $secondaryConfirmed = true;
        $check($importWorkflow->processOne($importKey)['status'] === 'completed', 'Confirmed import did not activate its existing reservation');
        $check($posts === 2 && $provisions === 1 && !CampaignGroupProvisionWorkflow::hasBlockingJid('9876543210@g.us'), 'Reconciliation repeated import or left barrier');
        $faultKey = str_repeat('b', 32);
        $pdo->exec("INSERT INTO campaigns(id,client_id,whatsapp_account_id,name,message_text,status,creation_key) VALUES(301,10,100,'Controlled audit','','creating','$faultKey')");
        LegacyDb::begin();
        CampaignGroupProvisionWorkflow::enqueue(
            $pdo,
            301,
            1,
            $faultKey,
            'initial',
            'controlled-group',
            null,
            ['groupName' => 'Controlled audit','description' => '','accessMode' => 'private','adminOnly' => true,'picturePath' => null]
        );
        LegacyDb::commit();
        $faultReceipt = [...$receipt,'operationKey' => $faultKey,'groupId' => '1122334455@g.us'];
        $faultWorkflow = new CampaignGroupProvisionWorkflow(
            static function () use (&$posts, $faultReceipt): array {
                $posts++;
                return $faultReceipt;
            },
            static fn (): array => $faultReceipt,
            $empty,
            $empty
        );
        $this->failingTrigger('fail_group_activation_audit', 'INSERT', 'security_audit_log', "NEW.event_name='campaign_group_provision_completed'", 'controlled audit persistence fault');
        try {
            $faultWorkflow->processOne($faultKey);
            throw new RuntimeException('Audit failure was ignored');
        } catch (PDOException) {
        }
        $check(CampaignGroupProvisionWorkflow::row($faultKey)['status'] === 'external_confirmed'
            && $pdo->query('SELECT status FROM campaigns WHERE id=301')->fetchColumn() === 'creating', 'Audit rollback lost intent or activated without audit');
        $this->dropFailingTrigger('fail_group_activation_audit', 'security_audit_log');
        $check($faultWorkflow->processOne($faultKey)['status'] === 'completed' && $posts === 3, 'Audit recovery repeated external creation');
        $pdo->exec('DELETE FROM campaigns WHERE id=300');
        $check(CampaignGroupProvisionWorkflow::row($key)['campaign_id'] === null, 'Completed durable receipt was deleted with campaign');
        // Original: Group workflow: durable reservation, GET recovery, full import provisioning, audit rollback and retained completion history OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
