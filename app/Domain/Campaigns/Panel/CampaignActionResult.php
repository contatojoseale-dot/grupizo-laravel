<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Panel;

/**
 * Resultado de uma ação concluída da tela da campanha: as mensagens e dados que a próxima carga da página mostra.
 * Erros de validação ou de regra não chegam aqui: viram LogicException com a mensagem para o usuário.
 */
final class CampaignActionResult
{
    /**
     * @param array<string, string> $flash dados de sessão para a próxima página (success, pending, operation_progress...)
     * @param array<string, string> $query parâmetros extras na URL de volta para a campanha
     */
    private function __construct(
        public readonly array $flash,
        public readonly array $query,
    ) {
    }

    public static function success(string $message): self
    {
        return new self(['success' => $message], []);
    }

    public static function pending(string $message): self
    {
        return new self(['pending' => $message], []);
    }

    /** @param array<string, string> $query */
    public static function redirectOnly(array $query = []): self
    {
        return new self([], $query);
    }

    /** Abre o modal de progresso de uma operação em várias Comunidades na próxima carga da página. */
    public function withProgress(string $type, string $id, string $kind): self
    {
        return $this->withFlash('operation_progress', json_encode(['type' => $type, 'id' => $id, 'kind' => $kind], JSON_THROW_ON_ERROR));
    }

    public function withFlash(string $key, string $value): self
    {
        return new self([...$this->flash, $key => $value], $this->query);
    }
}
