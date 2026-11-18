<?php

declare(strict_types=1);

/**
 * Mantém o cliente que está sendo administrado na sessão autenticada.
 *
 * O ID salvo na sessão nunca é considerado confiável sozinho: cada leitura
 * volta a confirmar no banco que o cliente pertence ao usuário autenticado.
 */
final class ClientContext
{
    /** @return array<string, mixed>|false */
    public static function current(int $userId): array|false
    {
        $clientId = $_SESSION['auth']['active_client_id'] ?? null;
        if (is_int($clientId)) {
            $client = ClientRepository::findOwned($clientId, $userId);
            if (is_array($client)) {
                return $client;
            }
        }

        unset($_SESSION['auth']['active_client_id']);
        $clients = ClientRepository::allForUser($userId);
        if (count($clients) === 1) {
            self::select($userId, (int) $clients[0]['id']);
            return $clients[0];
        }

        return false;
    }

    /** @return array<string, mixed>|false */
    public static function select(int $userId, int $clientId): array|false
    {
        $client = ClientRepository::findOwned($clientId, $userId);
        if (!is_array($client)) {
            return false;
        }

        $_SESSION['auth']['active_client_id'] = (int) $client['id'];
        return $client;
    }

    public static function clear(): void
    {
        unset($_SESSION['auth']['active_client_id']);
    }
}
