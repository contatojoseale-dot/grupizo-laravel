<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use App\Support\LegacyDb;
use DateInterval;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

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
        LegacyDb::begin();
        try {
            $response = parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
            LegacyDb::commit();
            return $response;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                LegacyDb::rollBack();
            }
            throw $exception;
        }
    }
}
