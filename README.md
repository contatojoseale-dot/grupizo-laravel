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

Para provisionar os modelos de e-mail padrão após aplicar as migrations:

```bash
php artisan grupizo:provision-email-templates
```

O comando usa o idioma da instalação (ou `--locale=pt-BR`, `en-US` ou `es-ES`). Cria somente os modelos
ausentes de conta, equipe e relatórios, sem sobrescrever personalizações, alterar revisões ou enviar e-mails.

## E-mail transacional de saída

A fila de e-mail do Laravel atende recuperação de senha e convites de equipe. O link copiável continua disponível mesmo se o e-mail estiver desativado ou a fila estiver indisponível. Os links usam o `APP_URL` da instalação. O token de convite fica no fragmento do link e o conteúdo da fila de e-mail é criptografado.

A instalação usa um transporte SMTP por vez, conforme **Configurações > Instalação > E-mail**. SMTP externo continua aceitando autenticação e TLS. A atualização preserva as configurações salvas. Sem configuração habilitada, o worker não entrega mensagens.

### Piloto com o Postfix interno

O Postfix recebe SMTP sem login na rede Docker privada, apenas do app e do worker, e exige o remetente configurado no envelope e no cabeçalho From. O OpenDKIM assina em uma segunda rede interna, acessível apenas ao Postfix. Nenhum dos serviços publica portas. Preserve e proteja os volumes `postfix_signed_spool` (mensagens em trânsito) e `postfix_dkim` (chave de assinatura).

Antes de enviar a caixas reais:

1. Reserve um domínio de envio, um hostname SMTP pertencente ao domínio e um remetente sob seu controle. Configure `APP_URL` com o endereço HTTPS público correto. Confirme saída TCP 25, DNS e reputação do IP. Aponte o A e o PTR do IP de saída para o hostname SMTP e publique o SPF correspondente.
2. Defina `GRUPIZO_OUTBOUND_MAIL_ENABLED=true`, `GRUPIZO_MAIL_DOMAIN`, `GRUPIZO_MAIL_HOSTNAME`, `GRUPIZO_MAIL_FROM` e `GRUPIZO_MAIL_DKIM_SELECTOR`. Use um seletor explícito como `mail2026`, com uma única etiqueta DNS minúscula. Os serviços recusam configurações incompletas e domínios de exemplo. Se as sub-redes padrão colidirem, use `GRUPIZO_MAIL_SUBNET_PREFIX` com os três primeiros octetos de um bloco IPv4 privado livre. Preserve as redes e os endereços de submissão ao aplicar overrides.
3. Inicie apenas o assinador com o perfil `outbound-mail` e os mesmos arquivos Compose da instalação. O primeiro comando abaixo gera uma chave RSA de 2048 bits no volume. O segundo mostra o nome e o valor público para o registro TXT.

```bash
docker compose --profile outbound-mail up -d --build grupizo-dkim
docker compose --profile outbound-mail exec -T grupizo-dkim grupizo-dkim dns-record
```

Em VPS, inclua os argumentos `-f` usados na instalação, por exemplo `-f compose.vps.yaml -f compose.tunnel.yaml` se ambos se aplicarem. Publique o TXT retornado no DNS do domínio e configure o DMARC. Se o painel DNS exigir segmentos de até 255 caracteres, mantenha-os no mesmo registro TXT. Confirme os registros no DNS público com o seletor e domínio reais.

```bash
dig +short TXT "${SELETOR}._domainkey.${DOMINIO}"
opendkim-testkey -d "$DOMINIO" -s "$SELETOR" -vv
```

O assinador reutiliza a chave após reinício. Se o domínio, o seletor ou o volume mudar, restaure o material correto ou planeje a rotação e publique a nova chave antes de liberar a fila. Guarde o backup privado fora do repositório. Se já existir um volume `postfix_spool` de uma versão sem DKIM, mantenha-o separado e confira as pendências antes do corte. O volume `postfix_signed_spool` começa vazio e não reaproveita mensagens antigas sem assinatura.

4. Suba os serviços `app`, `email-worker` e `grupizo-outbound` com o perfil e os arquivos Compose da instalação. Em **Configurações > Instalação > E-mail**, selecione SMTP, host `grupizo-outbound`, porta 25, segurança **Nenhuma** e usuário vazio. Informe o mesmo remetente do Docker, revise jobs antigos e só então habilite o envio. Use primeiro caixas de teste controladas e verifique links e resultados SPF, DKIM e DMARC nos cabeçalhos recebidos.

O Postfix exige STARTTLS com TLS 1.2 ou superior na entrega ao MX por TCP 25. Se o MX não negociar TLS, a mensagem aguarda nova tentativa no spool dentro do prazo da fila. Essa política exige criptografia, sem validar a identidade do MX por certificado. A validação do piloto em caixas controladas do Gmail e Outlook depende também de DNS, reputação, autenticação e alinhamento. Consulte as [diretrizes do Gmail](https://support.google.com/mail/answer/81126) e os [requisitos de autenticação do Outlook.com para remetentes de alto volume](https://techcommunity.microsoft.com/blog/microsoftthreatprotectionblog/strengthening-email-ecosystem-outlook%E2%80%99s-new-requirements-for-high%E2%80%90volume-senders/4399730).

A fila do Laravel marca como enviado quando o SMTP aceita a mensagem assinada no spool. Se o assinador ficar indisponível, o Postfix responde com erro temporário e a mensagem permanece sujeita às tentativas da fila do Laravel. O spool continua entregando mensagens já assinadas. Se a confirmação SMTP se perder, a fila do Laravel mantém a tentativa para análise, evitando reenviar uma mensagem que possa ter sido aceita.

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
