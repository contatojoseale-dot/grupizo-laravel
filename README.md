# Grupizo (Laravel)

Versão self-hosted e Open Source (licença [MIT](LICENSE)) da Grupizo, escrita em **Laravel 13** (PHP 8.4+, PostgreSQL 17, Redis 7 e um conector WhatsApp modular em Node 22).

- Contribuir: [CONTRIBUTING.md](CONTRIBUTING.md)
- Reportar vulnerabilidades: [SECURITY.md](SECURITY.md)

## Subir localmente com Docker

```bash
cp .env.example .env
docker compose up --build
```

Antes de subir, gere a chave da aplicação com `echo "base64:$(openssl rand -base64 32)"` e cole o valor em `APP_KEY` no `.env`.

A aplicação fica disponível em `http://localhost:8080`, com PostgreSQL 17, Redis 7, migrações aplicadas automaticamente e o conector WhatsApp. Para hospedagem própria, veja [compose.vps.yaml](compose.vps.yaml) e as recomendações de [SECURITY.md](SECURITY.md).

## Acesso, convites e recuperação de senha sem e-mail

O Grupizo não envia e-mails. O endereço de e-mail é usado apenas como identificação da conta.

- **Convites de equipe:** em **Configurações → Equipe**, gere o link de convite e compartilhe-o diretamente com a pessoa convidada. O link vale por 24 horas e pode ser revogado ou renovado a qualquer momento.
- **Recuperação por códigos (2FA):** em **Esqueci minha senha**, use os códigos da verificação em duas etapas (código atual do autenticador + um código de recuperação salvo).
- **Link de redefinição pela conta principal:** em **Configurações → Equipe**, a conta principal pode gerar um link de redefinição de uso único (válido por 15 minutos) para um convidado ativo vinculado exclusivamente à sua organização.
- **Link administrativo pelo servidor:** o administrador da instalação também pode gerar um link de redefinição no servidor com o comando abaixo. Em Docker, execute-o dentro do serviço PHP `app`. O comando pede o e-mail da conta e o link usa o `APP_URL` da instalação.

```bash
php artisan grupizo:password-reset-link
```

O link vale por 15 minutos e pode ser usado uma vez. Compartilhe-o diretamente com a pessoa após confirmar sua identidade. A redefinição encerra as sessões anteriores e mantém a verificação em duas etapas ativa.

## Servidor MCP

Com os Compose de desenvolvimento e VPS, o servidor MCP é habilitado por padrão. As ferramentas disponíveis inicialmente são de leitura. O acesso aos dados exige login, consentimento OAuth e um token limitado aos clientes e escopos selecionados. Fora do Docker, o MCP continua desativado até o operador habilitá-lo.

Na primeira inicialização, o app gera a chave privada RSA, a chave pública e a chave de criptografia OAuth no diretório privado `storage/mcp-oauth/managed` do volume persistente. Reinicializações reutilizam o material. Inclua esse volume no backup. A perda ou substituição das chaves invalida tokens ou códigos já emitidos.

- Para **desativar**, defina `MCP_ENABLED=false` no ambiente usado pelo Compose ou no `.env` de interpolação e recrie o serviço `app` com os mesmos arquivos Compose. As chaves são preservadas para reativação.
- Instalações com chaves próprias continuam usando `MCP_OAUTH_PRIVATE_KEY_PATH`, `MCP_OAUTH_PUBLIC_KEY_PATH` e `MCP_OAUTH_ENCRYPTION_KEY`. Forneça os três pela configuração privada do serviço `app` e mantenha as chaves em caminhos montados e legíveis por `www-data`. No Compose VPS isso pode ser feito pelo `.env` do serviço. Em desenvolvimento, use um override privado do serviço. O segredo aceita 32 bytes em base64, com ou sem prefixo `base64:`. Configuração parcial, par incompatível e arquivos legados sem configuração explícita interrompem o startup com uma mensagem. O app preserva os arquivos existentes.

Use o endereço `APP_URL` + `/mcp`, exibido em **Configurações > MCP**. Para clientes externos, configure `APP_URL` com o domínio HTTPS público da instalação.

### Conectar um aplicativo

1. Em **Configurações > MCP**, copie o endereço do servidor.
2. No aplicativo, adicione uma conexão MCP com esse endereço. Os nomes das telas variam conforme o aplicativo e o plano; confira a documentação dele.
3. O aplicativo abre a tela de autorização da Grupizo. Entre na conta, escolha os clientes e as permissões e confirme.
4. Confirme a conexão: ela aparece em **Configurações > MCP**, em "Aplicativos autorizados", com o estado "Ativo". Revogue o acesso por ali quando quiser.

### Permissões

- **Leitura** (sempre disponível): conta, campanhas, contatos, grupos, conexões, automações, relatórios, lista de bloqueio e agendamentos.
- **Escrita** só aparece quando o operador liga a permissão correspondente (`MCP_WRITE_*`). Algumas também exigem `MCP_WRITE_APPROVALS_ENABLED=true`. Conexões já existentes não recebem escrita automaticamente.
- **Consentimento e aprovação são etapas diferentes.** O consentimento é dado ao aplicativo na tela de autorização e vale só para os clientes e permissões escolhidos. Algumas ações exigem uma aprovação adicional: a exclusão de contato, por exemplo, é preparada, gera um link de aprovação em `/mcp-approval.php` e só executa depois que a pessoa aprova ali. Já a edição do nome de contato não pede aprovação extra: exige a permissão `contacts:edit` e o nome atual do contato, para não sobrescrever um dado alterado por outra pessoa.

### Requisitos do proxy reverso

O proxy precisa encaminhar `/mcp`, `/oauth/*` e as rotas `/.well-known/oauth-authorization-server` e `/.well-known/oauth-protected-resource/mcp` para o app.

Clientes precisam usar a autorização OAuth 2.1 com PKCE (S256) e o parâmetro `resource`. Não há registro dinâmico de cliente: o aplicativo deve informar o documento de metadados do cliente.

### Verificação sem token

```bash
curl -s https://SEU-DOMINIO/.well-known/oauth-protected-resource/mcp   # JSON com "resource" e "authorization_servers"
curl -s -o /dev/null -w "%{http_code}\n" -X POST https://SEU-DOMINIO/mcp   # esperado: 401
```

As chaves OAuth nunca vão para o Git. Trate-as como segredos.

## Verificações de qualidade (CI)

Estes são os comandos principais que o CI executa. O passo a passo completo, com PostgreSQL, cobertura e o conector, está em [CONTRIBUTING.md](CONTRIBUTING.md).

```bash
composer lint      # PHP CS Fixer (PSR-12)
composer analyse   # Larastan nível 6 (sem baseline)
composer test      # PHPUnit (Unit + Feature)

cd whatsapp-connector
npm ci
npm run check
npm run test:unit
```
