<?php

declare(strict_types=1);

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;

final class McpOAuthClient implements ClientEntityInterface
{
    /** @param list<string> $redirectUris */
    public function __construct(private string $id, private string $name, private array $redirectUris, private ?string $uri = null)
    {
    }

    public function getIdentifier(): string
    {
        return $this->id;
    }
    public function getName(): string
    {
        return $this->name;
    }
    /** Home page declared by the app (client_uri), already restricted to the app's own domain. */
    public function getUri(): ?string
    {
        return $this->uri;
    }
    public function getRedirectUri(): string|array
    {
        return $this->redirectUris;
    }
    public function isConfidential(): bool
    {
        return false;
    }
}

final class McpOAuthScope implements ScopeEntityInterface
{
    use ScopeTrait;

    public function __construct(private string $id)
    {
    }
    public function getIdentifier(): string
    {
        return $this->id;
    }
}

/** Identifica conjuntamente o usuário e o consentimento persistido. */
final class McpOAuthUser implements UserEntityInterface
{
    public function __construct(private int $userId, private int $authorizationId)
    {
    }
    public function getIdentifier(): string
    {
        return $this->userId . ':' . $this->authorizationId;
    }
}

final class McpOAuthAuthCode implements AuthCodeEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;
    use AuthCodeTrait;
}

/**
 * A entidade padrão da League usa apenas o client_id como audience. O MCP
 * exige também a URI do recurso; mantemos o client_id primeiro para que o
 * ResourceServer da League continue identificando a aplicação emissária.
 */
final class McpOAuthAccessToken implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    private CryptKeyInterface $privateKey;

    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
        $this->privateKey = $privateKey;
    }

    public function toString(): string
    {
        $configuration = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText($this->privateKey->getKeyContents(), $this->privateKey->getPassPhrase() ?? ''),
            InMemory::plainText('unused')
        );
        $now = new DateTimeImmutable();
        $token = $configuration->builder()
            ->permittedFor($this->getClient()->getIdentifier(), McpHttp::resourceUrl())
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($this->getExpiryDateTime())
            ->relatedTo((string) $this->getUserIdentifier())
            ->withClaim('scopes', $this->getScopes())
            ->issuedBy(Config::appUrl())
            ->getToken($configuration->signer(), $configuration->signingKey());
        return $token->toString();
    }
}
