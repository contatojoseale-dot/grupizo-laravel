<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Contracts;

interface WelcomeConfigurationGateInterface
{
    /**
     * Reserves a monotonic connector revision and builds the canonical welcome automation payload.
     *
     * @param list<array{
     *     campaignId: int,
     *     privateMessage: string,
     *     fullMessage: string,
     *     privateImagePath: ?string,
     *     fullImagePath: ?string,
     *     sendPrivate: bool,
     *     sendOnFull: bool,
     *     disableFullReplies: bool,
     *     capacity: int,
     *     communityIds: list<string>
     * }> $automations
     * @return array{
     *     automations: list<array<string, mixed>>,
     *     configurationRevision: int,
     *     configurationHash: string
     * }
     */
    public function prepareConnectorPayload(
        string $connectionId,
        array $automations,
        ?string $mcpApprovalId = null,
        ?string $configurationOperationId = null,
    ): array;
}
