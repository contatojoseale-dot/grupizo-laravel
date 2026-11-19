<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use DateInterval;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;

/** Serializa a troca de um código para impedir dupla emissão concorrente. */
final class McpOAuthAuthCodeGrant extends AuthCodeGrant
{
    public function __construct(
        private PDO $pdo,
        AuthCodeRepositoryInterface $codes,
        RefreshTokenRepositoryInterface $refresh,
        DateInterval $ttl,
    ) {
        parent::__construct($codes, $refresh, $ttl);
    }

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, DateInterval $accessTokenTTL): ResponseTypeInterface
    {
        $this->pdo->beginTransaction();
        try {
            $response = parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
            $this->pdo->commit();
            return $response;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }
}
