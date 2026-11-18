<?php

declare(strict_types=1);

/**
 * Mantém o status persistido alinhado ao conector sem transformar uma falha
 * de rede ou indisponibilidade do Node em uma falsa desconexão do WhatsApp.
 */
final class WhatsAppConnectionSynchronizer
{
    private const STATUSES = ['registered', 'connecting', 'awaiting_qr', 'connected', 'disconnected'];

    /**
     * @param list<array<string,mixed>> $accounts
     * @return list<array<string,mixed>>
     */
    public static function synchronize(array $accounts): array
    {
        if ($accounts === []) {
            return [];
        }

        $connectionIds = [];
        foreach ($accounts as $account) {
            $connectionId = is_string($account['connection_id'] ?? null) ? (string) $account['connection_id'] : '';
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) === 1) {
                $connectionIds[] = $connectionId;
            }
        }

        $liveStatuses = WhatsAppConnector::connectionStatuses($connectionIds);
        if (!is_array($liveStatuses)) {
            // O conector indisponível não prova que o WhatsApp desconectou.
            return $accounts;
        }

        return self::synchronizeKnownStatuses($accounts, $liveStatuses);
    }

    /**
     * Aplica uma resposta válida da consulta em lote. Uma conexão solicitada
     * que não aparece na resposta não existe no processo do conector.
     *
     * @param list<array<string,mixed>> $accounts
     * @param array<string,array<string,mixed>> $liveStatuses
     * @return list<array<string,mixed>>
     */
    public static function synchronizeKnownStatuses(array $accounts, array $liveStatuses): array
    {

        foreach ($accounts as &$account) {
            $connectionId = (string) ($account['connection_id'] ?? '');
            $live = $liveStatuses[$connectionId] ?? null;
            if (!is_array($live)) {
                // A consulta em lote respondeu normalmente, mas não conhece esta
                // conexão. Isso acontece, por exemplo, quando o banco foi
                // restaurado sem o diretório de autenticação do WhatsApp. Nesse
                // caso a sessão não está ativa de verdade e o status persistido
                // não pode continuar como "connected".
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $connectionId) !== 1) {
                    continue;
                }
                $live = ['status' => 'disconnected', 'authenticated' => false];
            }
            $account = self::synchronizeAccount($account, $live);
        }
        unset($account);

        return $accounts;
    }

    /**
     * Persiste uma resposta explícita do conector sem transformar uma
     * reconexão autenticada em desconexão para o restante do produto.
     *
     * @param array<string,mixed> $account
     * @param array<string,mixed> $live
     * @return array<string,mixed>
     */
    public static function synchronizeAccount(array $account, array $live): array
    {
        $liveStatus = is_string($live['status'] ?? null) ? (string) $live['status'] : '';
        if (!in_array($liveStatus, self::STATUSES, true)) {
            return $account;
        }

        $storedStatus = (string) ($account['connection_status'] ?? 'registered');
        $authenticated = ($live['authenticated'] ?? false) === true;
        $effectiveStatus = $liveStatus;

        // A sessão continua vinculada enquanto o Baileys recupera o socket.
        // Só um fechamento terminal deve retirar o estado conectado do banco.
        if ($liveStatus === 'connecting' && $authenticated && $storedStatus === 'connected') {
            $effectiveStatus = 'connected';
        }

        $phoneNumber = is_string($live['phoneNumber'] ?? null) && trim((string) $live['phoneNumber']) !== ''
            ? trim((string) $live['phoneNumber'])
            : null;
        $storedPhone = is_string($account['phone_number'] ?? null) ? (string) $account['phone_number'] : '';
        if ($effectiveStatus !== $storedStatus || ($phoneNumber !== null && $phoneNumber !== $storedPhone)) {
            WhatsAppAccountRepository::updateStatus((int) $account['id'], $effectiveStatus, $phoneNumber);
        }

        $account['connection_status'] = $effectiveStatus;
        if ($phoneNumber !== null) {
            $account['phone_number'] = $phoneNumber;
        }

        return $account;
    }
}
