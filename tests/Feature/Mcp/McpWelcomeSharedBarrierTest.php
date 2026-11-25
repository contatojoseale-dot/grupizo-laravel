<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Campaigns\WelcomeConfigurationGate;
use App\Domain\Mcp\McpApprovals;
use App\Domain\Mcp\McpAuthorizationRepository;
use App\Domain\Mcp\McpScopes;
use App\Domain\Mcp\McpTokenContext;
use App\Domain\Mcp\McpWelcomeTools;
use App\Domain\Media\ManagedMedia;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;
use LogicException;
use PDOException;
use RuntimeException;
use Tests\Support\CampaignFixtures;
use Tests\Support\TruncatesDatabase;
use Tests\TestCase;

/**
 * Porte de tests/mcp_welcome_shared_barrier_smoke.php do original.
 */
final class McpWelcomeSharedBarrierTest extends TestCase
{
    use CampaignFixtures;
    use TruncatesDatabase;

    public function testOriginalScenario(): void
    {
        // Reuse the isolated SQLite fixture and baseline welcome regression.

        config(['grupizo.legacy_env.MCP_WRITE_WELCOME_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_WELCOME_ACTIVATE_ENABLED' => '1']);
        config(['grupizo.legacy_env.MCP_WRITE_APPROVALS_ENABLED' => '1']);


        $pdo = LegacyDb::connection();
        $pdo->exec("INSERT INTO users (id,email,password_hash,email_verified_at) VALUES (1,'owner@example.test','x',CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO clients (id,user_id,name) VALUES (10,1,'Permitido'),(20,1,'Restrito')");
        $this->legacyOrganizations();
        $pdo->exec("INSERT INTO whatsapp_accounts (id,client_id,connection_id,display_name,phone_number,connection_status) VALUES
            (100,10,'welcome-allowed','A','5511999999999','connected'),(200,20,'welcome-other','B','5511888888888','connected')");
        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_jid,welcome_private_enabled,welcome_full_enabled) VALUES
            (300,10,100,'Permitida','','active','community','1111111111@g.us',false,false),
            (400,20,200,'Restrita','','active','community','2222222222@g.us',false,false)");
        $pdo->exec("INSERT INTO campaign_community_instances (campaign_id,community_jid,community_sequence,community_name,status) VALUES
            (300,'1111111111@g.us',1,'Teste','active'),(400,'2222222222@g.us',1,'Restrita','active')");
        $check = static fn (bool $ok, string $message) => $ok ?: throw new RuntimeException($message);
        $denied = static function (callable $action, string $message): void {
            try {
                $action();
            } catch (DomainException|InvalidArgumentException|LogicException) {
                return;
            }
            throw new RuntimeException($message);
        };
        $repo = new McpAuthorizationRepository($pdo);
        $configureGrant = $repo->create(1, 'https://test.example/configure', 'Configure', [10], [McpScopes::CONFIGURE_WELCOME]);
        $configureOnly = new McpWelcomeTools(new McpTokenContext(1, $configureGrant, $repo, [McpScopes::CONFIGURE_WELCOME]));
        $grant = $repo->create(1, 'https://test.example/welcome', 'Welcome', [10], [McpScopes::CONFIGURE_WELCOME,McpScopes::ACTIVATE_WELCOME]);
        $tools = new McpWelcomeTools(new McpTokenContext(1, $grant, $repo, [McpScopes::CONFIGURE_WELCOME,McpScopes::ACTIVATE_WELCOME]));
        $server = \Mcp\Server::builder()->setServerInfo('Welcome Test', '0.1.0')
            ->addTool([$tools,'prepare'], name:'grupizo_campaign_welcome_prepare')
            ->addTool([$tools,'update'], name:'grupizo_campaign_welcome_update')->build();
        $check($server instanceof \Mcp\Server, 'SDK rejeitou welcome.');
        $current = $tools->get(10, 300);
        $settings = ['private_message' => 'Olá, teste','full_message' => 'Capacidade atingida',
            'send_private' => true,'send_on_full' => true,'disable_full_replies' => true];
        $invalidImage = $settings;
        $invalidImage['private_image_base64'] = base64_encode('<svg><script/></svg>');
        $denied(
            fn () => $tools->prepare(10, 300, $current['revision'], $invalidImage, 'welcome-invalid-image-0001'),
            'Imagem não raster aceita.'
        );
        $empty = $settings;
        $empty['private_message'] = '';
        $denied(
            fn () => $tools->prepare(10, 300, $current['revision'], $empty, 'welcome-empty-active-0001'),
            'Ativação sem conteúdo aceita.'
        );
        $arbitrary = $settings;
        $arbitrary['private_image_path'] = '/etc/passwd';
        $denied(
            fn () => $tools->prepare(10, 300, $current['revision'], $arbitrary, 'welcome-server-path-0001'),
            'Caminho arbitrário do servidor aceito.'
        );
        $denied(fn () => $tools->get(20, 400), 'Consulta de outro cliente.');
        $denied(
            fn () => $configureOnly->prepare(10, 300, $current['revision'], $settings, 'welcome-no-activate-0001'),
            'Configuração concedeu ativação implicitamente.'
        );
        $prepared = $tools->prepare(10, 300, $current['revision'], $settings, 'welcome-prepare-0001');
        $check(
            $tools->prepare(10, 300, $current['revision'], $settings, 'welcome-prepare-0001') === $prepared,
            'Preparação não idempotente.'
        );
        $check(
            (int)$pdo->query('SELECT welcome_private_enabled FROM campaigns WHERE id=300')->fetchColumn() === 0,
            'Preparação ativou regra.'
        );
        $denied(fn () => $tools->update(10, 300, $current['revision'], $settings, $prepared['approval_id']), 'Sem aprovação.');
        app(McpApprovals::class)->decide($prepared['approval_id'], 1, true);
        $changed = $settings;
        $changed['private_message'] = 'Não aprovada';
        $denied(fn () => $tools->update(10, 300, $current['revision'], $changed, $prepared['approval_id']), 'Conteúdo divergente.');
        $saved = $tools->update(10, 300, $current['revision'], $settings, $prepared['approval_id']);
        $check(
            $saved['configuration_saved'] && !$saved['connector_synchronized'] && $saved['status'] === 'queued',
            'Salvamento local apresentado como sincronização externa.'
        );
        $check($tools->update(10, 300, $current['revision'], $settings, $prepared['approval_id']) === $saved, 'Repetição duplicou intenção.');
        $denied(
            fn () => app(CampaignRepository::class)->updateWelcomeAutomation(300, 1, 'Outro', 'Outro', null, null, true, true, false),
            'Painel sobrescreveu configuração pendente.'
        );
        $posts = 0;
        $remote = null;
        $configure = static function (string $connection, array $rules) use (&$posts, &$remote, $pdo): ?array {
            $q = $pdo->prepare("SELECT approval_id FROM mcp_welcome_updates WHERE active_connection_id=? AND status='dispatching'");
            $q->execute([$connection]);
            $id = (string)$q->fetchColumn();
            $revision = app(WelcomeConfigurationGate::class)->reserve($connection, $rules, $id);
            $posts++;
            $remote = ['automations' => McpWelcomeTools::normalizedRules($rules),
                'configurationRevision' => $revision,'configurationPending' => false,'configurationUncertain' => false];
            return null;
        };
        $reader = static function () use (&$remote): ?array {
            return $remote;
        };
        $done = McpWelcomeTools::processOne($prepared['approval_id'], $configure, $reader);
        $check(
            $done['connector_synchronized'] && $done['status'] === 'completed' && $posts === 1,
            'Não reconciliou configuração após resposta perdida.'
        );
        McpWelcomeTools::processOne($prepared['approval_id'], $configure, $reader);
        $tools->status(10, $prepared['approval_id']);
        $check($posts === 1, 'Status ou repetição reconfigurou conector.');

        $now = $tools->get(10, 300);
        $disable = $settings;
        $disable['send_private'] = false;
        $disable['send_on_full'] = false;
        $pending = $configureOnly->prepare(10, 300, $now['revision'], $disable, 'welcome-disable-0001');
        app(McpApprovals::class)->decide($pending['approval_id'], 1, true);
        $configureOnly->update(10, 300, $now['revision'], $disable, $pending['approval_id']);
        $unknown = static fn (): ?array => null;
        $pendingResult = McpWelcomeTools::processOne($pending['approval_id'], $configure, $unknown);
        $check($pendingResult['status'] === 'uncertain' && $posts === 2, 'Resultado incerto perdido.');
        $repo->revoke($configureGrant, 1);
        config(['grupizo.legacy_env.MCP_WRITE_WELCOME_ENABLED' => '0']);
        McpWelcomeTools::processOne($pending['approval_id'], $configure, $unknown);
        $check($posts === 2, 'Flag/revogação repetiu POST incerto.');
        $this->failingTrigger('welcome_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_welcome_configuration_synchronized'", 'injected failure');
        try {
            McpWelcomeTools::processOne($pending['approval_id'], $configure, $reader);
            throw new RuntimeException('Conclusão sem auditoria aceita.');
        } catch (PDOException) {
            $query = $pdo->prepare('SELECT status FROM mcp_welcome_updates WHERE approval_id=?');
            $query->execute([$pending['approval_id']]);
            $check($query->fetchColumn() === 'uncertain', 'Falha de auditoria não reverteu conclusão.');
        }
        $this->dropFailingTrigger('welcome_audit_failure', 'security_audit_log');
        $finished = McpWelcomeTools::processOne($pending['approval_id'], $configure, $reader);
        $check($finished['status'] === 'completed' && $posts === 2, 'Reconciliação com flag desligada falhou.');
        $denied(fn () => $configureOnly->status(10, $pending['approval_id']), 'Revogação manteve acesso.');

        config(['grupizo.legacy_env.MCP_WRITE_WELCOME_ENABLED' => '1']);
        $imageSettings = $settings;
        $imageSettings['private_message'] = '';
        $imageSettings['private_image_base64'] = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jh9sAAAAASUVORK5CYII=';
        $imageRevision = $tools->get(10, 300)['revision'];
        $imageApproval = $tools->prepare(10, 300, $imageRevision, $imageSettings, 'welcome-image-0001');
        app(McpApprovals::class)->decide($imageApproval['approval_id'], 1, true);
        $this->failingTrigger('welcome_save_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_welcome_configuration_saved'", 'injected failure');
        $before = glob(config('grupizo.media.storage_root') . '/campaign-message-uploads/*') ?: [];
        try {
            $tools->update(10, 300, $imageRevision, $imageSettings, $imageApproval['approval_id']);
            throw new RuntimeException('Salvamento sem auditoria aceito.');
        } catch (PDOException) {
            $check((glob(config('grupizo.media.storage_root') . '/campaign-message-uploads/*') ?: []) === $before, 'Falha deixou imagem órfã.');
            $check($tools->get(10, 300)['revision'] === $imageRevision, 'Falha alterou configuração.');
        }
        $this->dropFailingTrigger('welcome_save_audit_failure', 'security_audit_log');
        $tools->update(10, 300, $imageRevision, $imageSettings, $imageApproval['approval_id']);
        $imagePath = $pdo->query('SELECT welcome_private_image_path FROM campaigns WHERE id=300')->fetchColumn();
        $check(is_string($imagePath) && is_file($imagePath), 'Imagem não armazenada pelo serviço existente.');
        try {
            $imageDone = McpWelcomeTools::processOne($imageApproval['approval_id'], $configure, $reader);
            $check($imageDone['status'] === 'completed' && $posts === 3, 'Imagem não sincronizada uma única vez.');
            $tools->update(10, 300, $imageRevision, $imageSettings, $imageApproval['approval_id']);
            $check(
                $pdo->query('SELECT welcome_private_image_path FROM campaigns WHERE id=300')->fetchColumn() === $imagePath,
                'Repetição criou outra imagem.'
            );
        } finally {
            $resolved = app(ManagedMedia::class)->resolveStoredPath($imagePath, 'campaign-message-uploads');
            if ($resolved !== null && is_file($resolved)) {
                unlink($resolved);
            }
        }
        // Original: MCP welcome: aprovação, scopes, isolamento, estado local/externo, repetição, flag, revogação e auditoria OK

        $pdo->exec("INSERT INTO campaigns (id,client_id,whatsapp_account_id,name,message_text,status,structure_type,community_jid,welcome_private_enabled,welcome_full_enabled)
            VALUES (350,10,100,'Shared session','','active','community','3333333333@g.us',false,false)");
        $pdo->exec("INSERT INTO campaign_community_instances (campaign_id,community_jid,community_sequence,community_name,status)
            VALUES (350,'3333333333@g.us',1,'Shared','active')");
        $connection = 'welcome-allowed';
        $before = $pdo->query('SELECT * FROM campaigns WHERE id=350')->fetch();
        $legacyRules = app(CampaignRepository::class)->welcomeAutomationsForConnection($connection);
        $legacyVersion = app(WelcomeConfigurationGate::class)->reserve($connection, $legacyRules);
        $legacyHash = app(WelcomeConfigurationGate::class)->fingerprint($legacyRules);
        $sharedRevision = $tools->get(10, 350)['revision'];
        $pending = $tools->prepare(10, 350, $sharedRevision, $settings, 'welcome-shared-pending-0001');
        app(McpApprovals::class)->decide($pending['approval_id'], 1, true);
        $tools->update(10, 350, $sharedRevision, $settings, $pending['approval_id']);
        $expectBarrier = static function (callable $action): void {
            try {
                $action();
            } catch (DomainException $error) {
                if (str_contains($error->getMessage(), 'boas-vindas pendente')) {
                    return;
                }
                throw $error;
            }
            throw new RuntimeException('Shared welcome barrier was bypassed.');
        };
        $expectBarrier(fn () => app(CampaignRepository::class)->updateCommunityConfiguration(300, 1, 555, []));
        $expectBarrier(fn () => app(CampaignRepository::class)->updateWelcomeAutomation(300, 1, 'Other', 'Other', null, null, true, false, false));
        $expectBarrier(fn () => app(CampaignRepository::class)->deleteOwned(300, 1));
        $instance = (int)$pdo->query('SELECT id FROM campaign_community_instances WHERE campaign_id=300')->fetchColumn();
        $expectBarrier(fn () => app(CampaignRepository::class)->removeCommunityFromCampaign($instance, 300, 1));
        $expectBarrier(fn () => app(WelcomeConfigurationGate::class)->reserve($connection, app(CampaignRepository::class)->welcomeAutomationsForConnection($connection)));
        $pdo->exec("INSERT INTO campaign_community_instances (campaign_id,community_sequence,community_name,status) VALUES (300,2,'Pending','creating')");
        $reserved = (int)$pdo->lastInsertId();
        $expectBarrier(fn () => app(CampaignRepository::class)->activateReservedCommunity($reserved, 300, 1, '4444444444@g.us'));
        $pdo->prepare('DELETE FROM campaign_community_instances WHERE id=?')->execute([$reserved]);
        $never = static fn (): ?array => throw new RuntimeException('Unexpected external configuration.');
        config(['grupizo.legacy_env.MCP_WRITE_WELCOME_ENABLED' => '0']);
        $check(McpWelcomeTools::processOne($pending['approval_id'], $never, $never)['status'] === 'queued', 'Disabled flag was treated as revocation.');
        config(['grupizo.legacy_env.MCP_WRITE_WELCOME_ENABLED' => '1']);
        $repo->revoke($grant, 1);
        $this->failingTrigger('welcome_restore_audit_failure', 'INSERT', 'security_audit_log', "NEW.event_name='mcp_welcome_unstarted_restored'", 'injected failure');
        try {
            McpWelcomeTools::processOne($pending['approval_id'], $never, $never);
            throw new RuntimeException('Restore without audit.');
        } catch (PDOException) {
            $check((int)$pdo->query('SELECT welcome_private_enabled FROM campaigns WHERE id=350')->fetchColumn() === 1, 'Failed audit did not roll back restoration.');
        }
        $this->dropFailingTrigger('welcome_restore_audit_failure', 'security_audit_log');
        $rejected = McpWelcomeTools::processOne($pending['approval_id'], $never, $never);
        $check($rejected['status'] === 'rejected' && !$rejected['configuration_saved'], 'Revoked queued intention not restored.');
        $after = $pdo->query('SELECT * FROM campaigns WHERE id=350')->fetch();
        foreach (['message_text','welcome_private_message','welcome_full_message','welcome_private_image_path','welcome_full_image_path',
            'welcome_private_enabled','welcome_full_enabled','welcome_full_disable_replies'] as $field) {
            $check($after[$field] === $before[$field], 'Restoration changed previous field '.$field);
        }
        app(CampaignRepository::class)->updateCommunityConfiguration(350, 1, 555, []);
        $newRules = app(CampaignRepository::class)->welcomeAutomationsForConnection($connection);
        $newVersion = app(WelcomeConfigurationGate::class)->reserve($connection, $newRules);
        $check(
            $newVersion > $legacyVersion && !app(WelcomeConfigurationGate::class)->dispatchAllowed($connection, (string)$legacyVersion, $legacyHash),
            'Stale legacy request was authorized.'
        );
        $check(
            app(WelcomeConfigurationGate::class)->dispatchAllowed($connection, (string)$newVersion, app(WelcomeConfigurationGate::class)->fingerprint($newRules)),
            'Current panel revision was not authorized.'
        );
        // Original: MCP welcome shared barriers: capacity, destinations, deletion, activation, panel fencing and revoked queued rollback OK

        // As conferências acima lançam exceção se o comportamento do original não se mantiver.
        $this->addToAssertionCount(1);
    }
}
