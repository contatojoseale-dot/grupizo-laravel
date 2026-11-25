<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Campaigns\CampaignRepository;
use App\Support\LegacyDb;
use DomainException;
use InvalidArgumentException;

/** Pré-visualização de enquete; nenhum registro, fila ou mensagem é criado aqui. */
final class McpPollTools
{
    public function __construct(private McpTokenContext $context)
    {
    }

    /**
     * @param list<string> $options
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    public function prepare(int $clientId, int $campaignId, string $question, array $options, bool $allowMultiple, array $communityInstanceIds): array
    {
        $this->context->requireClient($clientId, McpScopes::PREPARE_POLLS);
        return $this->validated($clientId, $campaignId, $question, $options, $allowMultiple, $communityInstanceIds);
    }

    /**
     * Validação idêntica para o envio, mas com permissão operacional própria.
     * @param array<mixed> $options
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    public function validateForSend(int $clientId, int $campaignId, string $question, array $options, bool $allowMultiple, array $communityInstanceIds): array
    {
        $this->context->requireClient($clientId, McpScopes::SEND_POLLS);
        return $this->validated($clientId, $campaignId, $question, $options, $allowMultiple, $communityInstanceIds);
    }

    /**
     * @param array<mixed> $options untrusted MCP input
     * @param array<mixed> $communityInstanceIds
     * @return array<mixed>
     */
    private function validated(int $clientId, int $campaignId, string $question, array $options, bool $allowMultiple, array $communityInstanceIds): array
    {
        $campaign = app(CampaignRepository::class)->forUser($campaignId, $this->context->userId());
        if (!is_array($campaign) || (int) $campaign['client_id'] !== $clientId
            || (string) $campaign['status'] !== 'active') {
            throw new DomainException('Campanha não autorizada.');
        }
        $plan = LegacyDb::connection()->prepare('SELECT owner.plan_code FROM clients INNER JOIN users AS owner ON owner.id = clients.user_id WHERE clients.id = :client_id LIMIT 1');
        $plan->execute(['client_id' => $clientId]);
        if (!InstallationPolicy::allows('mcp')) {
            throw new DomainException('As enquetes exigem o plano Plus.');
        }
        $question = trim($question);
        if ($question === '' || mb_strlen($question) > 255
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $question) === 1) {
            throw new InvalidArgumentException('A pergunta deve ter até 255 caracteres.');
        }
        if (count($options) < 2 || count($options) > 12) {
            throw new InvalidArgumentException('Informe de 2 a 12 alternativas.');
        }
        $normalizedOptions = [];
        $seen = [];
        foreach ($options as $option) {
            if (!is_string($option)) {
                throw new InvalidArgumentException('Alternativa inválida.');
            }
            $option = trim($option);
            $key = mb_strtolower($option, 'UTF-8');
            if ($option === '' || mb_strlen($option) > 100 || isset($seen[$key])
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $option) === 1) {
                throw new InvalidArgumentException('As alternativas devem ser diferentes e ter até 100 caracteres.');
            }
            $seen[$key] = true;
            $normalizedOptions[] = $option;
        }
        if ($communityInstanceIds === [] || count($communityInstanceIds) > 100
            || count(array_unique($communityInstanceIds)) !== count($communityInstanceIds)
            || array_filter($communityInstanceIds, static fn ($id): bool => !is_int($id) || $id < 1) !== []) {
            throw new InvalidArgumentException('Selecione de 1 a 100 comunidades distintas.');
        }
        $instances = app(CampaignRepository::class)->activeCommunityInstancesForBroadcast($campaignId, $this->context->userId(), $communityInstanceIds);
        if (count($instances) !== count($communityInstanceIds)) {
            throw new DomainException('Uma ou mais comunidades não estão disponíveis para a campanha.');
        }
        return [
            'client_id' => $clientId, 'campaign_id' => $campaignId, 'question' => $question,
            'options' => $normalizedOptions, 'selectable_count' => $allowMultiple ? count($normalizedOptions) : 1,
            'communities' => array_map(static fn (array $instance): array => [
                'id' => (int) $instance['id'], 'name' => (string) $instance['community_name'],
            ], $instances),
            'target_count' => count($instances), 'status' => 'preview_only', 'sent' => false, 'stored' => false,
        ];
    }
}
