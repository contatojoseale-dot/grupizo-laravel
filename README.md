# Grupizo (Laravel)

Nova versão self-hosted e Open Source (licença [MIT](LICENSE)) da Grupizo, reescrita em **Laravel 13** (PHP 8.4+, PostgreSQL 17, Redis 7 e conector WhatsApp modular em Node 22).

Este repositório substituirá o repositório `grupizo` quando todas as etapas do plano estiverem concluídas. Até lá, o repositório atual segue rodando na VPS e serve como referência de design e comportamento.

- Plano e etapas: [docs/plano-de-migracao.md](docs/plano-de-migracao.md)
- Regras e quadro de coordenação: [AGENTS.md](AGENTS.md) · [COORDENACAO.md](COORDENACAO.md)

## Subir localmente com Docker

```bash
docker compose up --build
```

A aplicação ficará disponível em `http://localhost:8080` (com PostgreSQL 17, Redis 7, migrations consolidadas aplicadas automaticamente e conector WhatsApp). Para produção em VPS, utilize `compose.vps.yaml`.

Para provisionar os modelos de e-mail padrão após aplicar as migrations:

```bash
php artisan grupizo:provision-email-templates
```

O comando usa o idioma da instalação (ou `--locale=pt-BR`, `en-US` ou `es-ES`). Cria somente os modelos
ausentes de conta, equipe e relatórios, sem sobrescrever personalizações, alterar revisões ou enviar e-mails.

## Servidor MCP (opcional)

Desligado por padrão. Quando ligado, aplicativos de IA com suporte a MCP (como ChatGPT e Claude) podem consultar a sua instalação depois que uma pessoa autoriza o acesso pela conta Grupizo. Os dados são sempre os da conta que autorizou.

### Ativar

1. Gere o par de chaves OAuth no contêiner do app, dentro do volume de storage (fora do Git). Faça isso só na primeira instalação: o comando não sobrescreve um par que já exista, e trocar a chave faz os tokens já emitidos deixarem de valer.

   ```bash
   if [ ! -f storage/mcp-oauth/private.pem ]; then
     openssl genrsa -out storage/mcp-oauth/private.pem 2048
     openssl rsa -in storage/mcp-oauth/private.pem -pubout -out storage/mcp-oauth/public.pem
   fi
   chmod 600 storage/mcp-oauth/private.pem storage/mcp-oauth/public.pem
   ```

   Se os arquivos foram criados como root com `docker exec`, recrie o contêiner do app: o entrypoint ajusta o dono de `storage/mcp-oauth` na inicialização.

2. No `.env`, use os caminhos do contêiner e uma chave de criptografia de 32 bytes. Gere um valor novo em cada instalação com `openssl rand -base64 32` e use o resultado com o prefixo `base64:`; não reaproveite a chave de outra instalação.

   ```dotenv
   MCP_ENABLED=true
   MCP_OAUTH_PRIVATE_KEY_PATH=/var/www/grupizo/storage/mcp-oauth/private.pem
   MCP_OAUTH_PUBLIC_KEY_PATH=/var/www/grupizo/storage/mcp-oauth/public.pem
   MCP_OAUTH_ENCRYPTION_KEY=base64:VALOR_GERADO_NESTA_INSTALACAO
   ```

3. Recrie o contêiner do app e atualize a configuração em cache: `php artisan optimize:clear && php artisan optimize`.

O endereço do servidor é `APP_URL` + `/mcp` (por exemplo, `https://SEU-DOMINIO/mcp`). Ele aparece em **Configurações > MCP**, com botão para copiar.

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

O proxy precisa encaminhar `/mcp`, `/oauth/*` e as rotas `/.well-known/oauth-authorization-server` e `/.well-known/oauth-protected-resource/mcp` para o app. Na imagem padrão, o vhost do Apache bloqueia caminhos que começam com ponto, o que devolve 403 na descoberta. Enquanto essa correção não estiver publicada, reescreva no proxy essas duas rotas de descoberta para `/oauth/metadata.php?type=authorization` e `/oauth/metadata.php?type=resource`.

Clientes precisam usar a autorização OAuth 2.1 com PKCE (S256) e o parâmetro `resource`. Não há registro dinâmico de cliente: o aplicativo deve informar o documento de metadados do cliente.

### Verificação sem token

```bash
curl -s https://SEU-DOMINIO/.well-known/oauth-protected-resource/mcp   # JSON com "resource" e "authorization_servers"
curl -s -o /dev/null -w "%{http_code}\n" -X POST https://SEU-DOMINIO/mcp   # esperado: 401
```

As chaves OAuth nunca vão para o Git. Trate-as como segredos.

## Verificações de qualidade (CI)

```bash
composer lint      # PHP CS Fixer (PSR-12)
composer analyse   # Larastan nível 6 (sem baseline)
composer test      # PHPUnit (Unit + Feature)

cd whatsapp-connector
npm ci
npm run check
npm run test:unit
```
