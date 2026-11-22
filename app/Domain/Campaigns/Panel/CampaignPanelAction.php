<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

use LogicException;

/**
 * Um grupo de ações do formulário da tela da campanha (antes includes/campaign/actions/*.php).
 */
interface CampaignPanelAction
{
    /** @return list<string> */
    public function actions(): array;

    /** @throws LogicException com a mensagem para o usuário quando a ação é recusada */
    public function handle(string $action, CampaignPanelInput $input): CampaignActionResult;
}
