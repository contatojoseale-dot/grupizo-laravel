# Plano de migração: Grupizo em Laravel

Status: Etapas 1 e 2 concluídas (Base, licença MIT, CI, login, 2FA, conta, sessões e equipe); próxima: Etapa 3 (Configurações e clientes).

**Abordagem:** reescrita completa num repositório novo (`grupizo-laravel`), lado a lado com o repositório atual
(`grupizo`), que vira a referência. Como não há usuários em produção, não existe convivência entre os dois sistemas:
o novo é construído inteiro e substitui o atual na VPS de uma vez.

## Princípios

1. **Troca a casca, aproveita a lógica.** Rotas, telas, login, filas e configuração são refeitos no padrão do Laravel.
   A lógica difícil (workflows de comunidade, disparos, MCP, automações, 2FA, bloqueio de login) é copiada do
   repositório atual, ganha namespace e chega com seus testes. Reescrever isso do zero é onde nascem os bugs.
2. **Os testes do repositório atual são a especificação.** Cada área só termina quando o comportamento que os testes
   antigos garantiam está coberto por testes no repositório novo.
3. **Roda ao fim de cada etapa.** Mesmo sem publicar, o sistema sobe localmente (Docker) e a área nova funciona de
   ponta a ponta. Nada de semanas com o sistema pela metade.
4. **CI rigoroso desde o primeiro commit.** O repositório novo nasce com o nível de qualidade que o atual levou meses
   para alcançar.
5. **O repositório atual fica congelado.** Só recebe correção se algo quebrar na VPS antes da troca.

## Decisões

| Tema | Decisão | Observação |
|---|---|---|
| Framework | Laravel, versão estável mais recente, PHP 8.4 | |
| Banco | PostgreSQL, com migrations do Laravel geradas a partir do esquema atual consolidado | Começa do zero: sem histórico de 83 migrations, sem dados para migrar |
| Cache, sessão e filas | Redis | Sessão e CSRF nativos do Laravel |
| Telas | Blade, reaproveitando o CSS e o JavaScript atuais | O visual não muda; muda a organização |
| Traduções | `lang/pt_BR`, `lang/en_US`, `lang/es_ES`, a partir de `resources/locales` | O formato atual (arrays por área, `:nome`) já é o do Laravel. Os plurais `one`/`other` viram `trans_choice` |
| Acesso ao banco | No início, o SQL atual via `DB::connection()->getPdo()`; Eloquent em código novo e onde simplificar | Evita reescrever consultas junto com as telas |
| Filas e workers | Workers de longa duração viram comandos `artisan`; tarefas periódicas vão para o agendador | Workers com garantias próprias (MCP, disparos) mantêm seus leases e idempotência; filas do Laravel onde couber |
| Login | Fluxos do Laravel com as regras atuais de `LoginThrottle` e `TwoFactor` portadas | Avaliar na etapa 2 se o Fortify encaixa sem perder o bloqueio inteligente |
| Conector do WhatsApp | Copiado para `whatsapp-connector/`, já com a divisão em módulos | Pode mudar as URLs de callback, porque os dois lados mudam juntos |
| Workers externos | Mesma ideia, com a API do worker no Laravel | O worker "Teste 1" é reinstalado na troca |
| Qualidade | Larastan nível 6 (meta 7), PHPUnit com cobertura mínima, PHP CS Fixer, testes do conector | Ver "CI desde o primeiro commit" |

## Estrutura do repositório novo

```
app/
  Domain/            lógica copiada do repositório atual, com namespace (App\Domain\Campaigns, ...\Mcp, ...)
  Http/Controllers/  uma pasta por área (Campaigns, Contacts, Numbers, ...)
  Http/Requests/     validação de formulários (FormRequest)
  Http/Middleware/   cliente selecionado, token do conector e dos workers
  Console/Commands/  workers e scripts (antigo bin/)
lang/                pt_BR, en_US, es_ES
resources/views/     Blade, uma pasta por área
routes/              web.php, api.php, worker.php, mcp.php
database/migrations/ esquema consolidado
whatsapp-connector/  conector Node
docker/, compose.vps.yaml
tests/Unit, tests/Feature
```

## Regras para copiar uma classe do repositório atual

1. Mover para `app/Domain/<Área>/` e adicionar o namespace.
2. Trocar dependências globais pelas do Laravel:
   - `Database::connection()` → `DB::connection()->getPdo()`;
   - `Config::get()` → `config()`;
   - `RedisClient` → `Redis`;
   - `Audit::record` → serviço injetado.
3. Manter o SQL e a lógica como estão. Melhorias ficam para depois, com o teste já passando.
4. Trazer os testes da classe: os unitários quase sem mudança e os de integração convertidos em testes do Laravel.
5. Registrar a correspondência no checklist da área (classe antiga → nova, teste antigo → novo).

## Etapas

Estimativas em semanas de trabalho focado. Ao fim de cada etapa o sistema sobe localmente e a área funciona.

### 1. Base e CI (1 semana)

- **Projeto:** Laravel instalado, Docker (PHP 8.4 com Apache prefork, PostgreSQL e Redis) e `compose.vps.yaml` no
  formato do atual.
- **Esquema do banco:** migrations a partir do esquema PostgreSQL atual consolidado.
- **Traduções:** os três idiomas em `lang/`, com um teste que garante as mesmas chaves nos três.
- **Layout:** layout Blade com o cabeçalho, a sidebar e os assets atuais.
- **CI:** Larastan nível 6, PHPUnit com cobertura, PHP CS Fixer e testes do conector.
- **Pronto quando:** `docker compose up` abre a página inicial e o CI passa.

### 2. Login, conta e equipe (1 a 1,5 semana)

- **Fluxos de acesso:** login, verificação de e-mail, esqueci a senha, convite e aceite de convite.
- **Proteções:** verificação em duas etapas (TOTP, códigos de recuperação, navegador confiável) e bloqueio progressivo
  de login, com as regras atuais.
- **Sessões:** lista de sessões ativas e revogação.
- **Empresa e permissões:** empresa, membros e acesso por cliente (`effective_client_access`), mais o cliente
  selecionado.
- **Comando para desativar o 2FA pela VPS:** é o que a tela "Não tenho o código" mostra.
- **Instalação:** comando para criar o dono da instalação.
- **Pronto quando:** dá para criar o dono, entrar com 2FA, convidar um membro e limitar o acesso dele a um cliente.
- **Correspondência da Etapa 2 (concluída):**
  - `PersonalData` → `App\Domain\Security\PersonalData` (`tests/Unit/PersonalDataTest.php`)
  - `Security` (senha, e-mail, hashes de IP/UA) → `App\Domain\Security\PasswordPolicy` e `App\Domain\Security\RequestFingerprint` (`tests/Feature/SecurityPrimitivesTest.php`)
  - `PasswordBreachCheck` → `App\Domain\Security\PasswordBreachCheck` (`tests/Feature/SecurityPrimitivesTest.php`)
  - `Audit` + `AuditCatalog` → `App\Domain\Security\AuditLogger` + `App\Domain\Security\AuditCatalog` (`tests/Feature/SecurityPrimitivesTest.php`)
  - `Captcha` → `App\Domain\Security\CaptchaService` (`tests/Feature/SecurityPrimitivesTest.php`)
  - `RateLimiter` + `LoginThrottle` → `App\Domain\Auth\RateLimiter` + `App\Domain\Auth\LoginThrottle` (`tests/login_throttle_smoke.php` → `tests/Feature/ThrottleAndTwoFactorTest.php`)
  - `TwoFactor` → `App\Domain\Auth\TwoFactorService` (`tests/Unit/TwoFactorTest.php` e `tests/two_factor_smoke.php` → `tests/Unit/TwoFactorTest.php` + `tests/Feature/ThrottleAndTwoFactorTest.php`)
  - `Auth` + `UserRepository` + `UserSessionRepository` → `App\Domain\Auth\AuthenticatedSessionService`, `App\Http\Middleware\EnforceActiveSession`, `App\Domain\Auth\UserAccountTokens` e `App\Domain\Auth\UserSessionService` (`tests/user_session_repository_smoke.php` → `tests/Feature/SessionsAccountsClientsAndCommandsTest.php`)
  - `AccountRepository` + `ClientRepository` + `ClientContext` + `ClientOnboarding` → `App\Domain\Accounts\AccountService`, `App\Domain\Clients\ClientService`, `App\Domain\Clients\ClientContext` e `App\Domain\Clients\ClientOnboarding` (`tests/settings_access_smoke.php` → `tests/Feature/SessionsAccountsClientsAndCommandsTest.php` + `tests/Feature/AuthenticationAndTeamEndToEndTest.php`)
  - `InstallationAdministration` + `InstallationPolicy` + `bin/create-installation-owner.php` + `bin/disable-two-factor.php` → `App\Domain\Accounts\InstallationAdministration`, `App\Domain\Accounts\InstallationPolicy`, `App\Console\Commands\CreateInstallationOwnerCommand` (`grupizo:create-owner`) e `App\Console\Commands\DisableTwoFactorCommand` (`grupizo:disable-two-factor`) (`tests/Feature/SessionsAccountsClientsAndCommandsTest.php` + `tests/Feature/AuthenticationAndTeamEndToEndTest.php`)

### 3. Configurações e clientes (1 semana)

- **Telas de configuração:** conta, empresa, segurança, equipe, domínios, instalação, integrações, idioma e tema.
- **Clientes:** cadastro e troca de cliente.
- **Auditoria:** registro de eventos e retenção.
- **Correspondência da Etapa 3 (concluída):**
  - `ManagedMedia` + `public/profile-image.php` + `public/company-logo.php` → `App\Domain\Media\ManagedMedia`, `App\Domain\Media\PrivateImageResponder`, `App\Http\Controllers\Settings\ProfileImageController` e `App\Http\Controllers\Settings\CompanyLogoController` (`tests/Feature/IdentityDocumentAndManagedMediaTest.php` + `tests/Feature/SettingsScreensAndIsolationTest.php`)
  - `Security` (CPF, CNPJ e telefone) → `App\Domain\Security\IdentityDocumentValidator` (`tests/Feature/IdentityDocumentAndManagedMediaTest.php`)
  - `AccountRepository` (perfil e empresa) + `public/settings.php` + `public/settings-account.php` + `public/settings-company.php` → `App\Domain\Accounts\AccountService`, `App\Http\Controllers\Settings\AccountSettingsController`, `App\Http\Controllers\Settings\CompanySettingsController`, `resources/views/settings/account.blade.php` e `resources/views/settings/company.blade.php` (`tests/Feature/SettingsScreensAndIsolationTest.php`)
  - `CloudflareCustomHostnames` + `CustomDomainRepository` + `CustomDomainService` + `public/settings-domains.php` → `App\Domain\Domains\CustomHostnameProviderInterface`, `App\Domain\Domains\CloudflareCustomHostnameProvider`, `App\Domain\Domains\CustomDomainRepository`, `App\Domain\Domains\CustomDomainService`, `App\Http\Controllers\Settings\DomainsSettingsController` e `resources/views/settings/domains.blade.php` (`tests/Feature/CustomDomainsAndAuditRetentionTest.php` + `tests/Feature/SettingsScreensAndIsolationTest.php`)
  - `InstallationEmailSettings` + `public/settings-installation.php` → `App\Domain\Installation\SmtpConnectionTesterInterface`, `App\Domain\Installation\SocketSmtpConnectionTester`, `App\Domain\Installation\InstallationEmailSettingsService`, `App\Http\Middleware\RequireInstallationAdministrator`, `App\Http\Controllers\Settings\InstallationSettingsController` e `resources/views/settings/installation.blade.php` (`tests/Feature/CustomDomainsAndAuditRetentionTest.php` + `tests/Feature/SettingsScreensAndIsolationTest.php`)
  - `public/settings-integrations.php` → `App\Http\Controllers\Settings\IntegrationsSettingsController` e `resources/views/settings/integrations.blade.php` (`tests/Feature/SettingsScreensAndIsolationTest.php`; endpoints OAuth Google entram na Etapa 9)
  - `Audit` (retenção e expurgo) → `App\Domain\Security\AuditRetentionService` e `App\Console\Commands\PruneAuditLogsCommand` (`grupizo:prune-audit-logs`) (`tests/Feature/CustomDomainsAndAuditRetentionTest.php`)
  - `public/client-context.php` + `public/locale.php` + `public/theme.php` + `public/settings-security.php` + `public/settings-team.php` → `App\Http\Controllers\ClientContextController`, `App\Http\Controllers\Preferences\LocaleController`, `App\Http\Controllers\Preferences\ThemeController`, `App\Http\Controllers\Settings\SecuritySettingsController` e `App\Http\Controllers\Settings\TeamSettingsController` (`tests/Feature/AuthenticationAndTeamEndToEndTest.php`)

### 4. Contatos e lista de bloqueio (0,5 a 1 semana)

- **Contatos:** lista, filtros, tags, importação CSV e exportação.
- **Lista de bloqueio:** a lista em si e a aplicação dela nos grupos.

### 5. Números e conector (1,5 semana)

- **Números:** cadastro, QR Code, status, foto e nome de perfil.
- **Conector:** copiado, com os callbacks apontando para rotas do Laravel e os testes do conector no CI.
- **Workers externos:** pareamento, heartbeat, claim/result, túnel e a tela de métricas.
- **Pronto quando:** um número conecta direto e outro pelo worker, e os dois reconectam sozinhos depois de reiniciar o
  painel.

### 6. Grupos e comunidades (1 semana)

- **Catálogo:** catálogo de grupos e comunidades, com sincronização.
- **Operações:** criação, importação, permissões e fotos, cada uma com seu ledger e garantias de idempotência.

### 7. Campanhas (2 a 3 semanas)

A maior área.

- **Estrutura da campanha:** criação, detalhes, comunidades, grupos e modelo.
- **Disparos:** agendamentos, enquetes e boas-vindas.
- **Ações sobre disparos:** apagar para todos e tentar de novo só onde falhou.
- **Métricas:** engajamento, evasão, exportações e métricas ao vivo.
- **Link de campanha** (`/slug`): mantém o caminho rápido no Redis com reserva de vagas. Um teste de carga com 5 mil
  cliques prova que continua acima de 400 cliques/s sem erros, como no sistema atual.

### 8. Automações (1,5 semana)

- **Editor:** o JavaScript atual, servido pelo Blade.
- **Motor:** motor, nós e expressões, copiados com os testes.
- **Execução:** execuções, retentativas, stream ao vivo, webhooks e arquivos.
- **Integração:** Google.

### 9. MCP e OAuth (1 semana)

- **Servidor MCP:** usa o SDK atual, servido por rota do Laravel.
- **Servidor OAuth:** autorização, token, metadata e registro dinâmico de clientes.
- **Ferramentas e aprovações:** todas as ferramentas, as aprovações e o worker de escrita do MCP.
- **Pronto quando:** o conector do Claude se conecta, lista campanhas e faz um disparo aprovado.

### 10. Relatórios e domínios (0,5 a 1 semana)

- **Relatórios:** relatórios e PDF.
- **Domínios:** domínios personalizados (worker de domínio, Caddy).
- **Observação:** o envio de e-mails (SMTP/modelos de e-mail) foi retirado do escopo do produto; convites e recuperação funcionam por links e códigos de verificação em duas etapas.

### 11. Troca na VPS (alguns dias)

1. Revisar o checklist de todas as áreas: nenhum teste antigo sem correspondente.
2. Rodar o checklist de segurança no repositório novo: cabeçalhos, CSRF, limites, permissões por cliente e segredos.
3. Fazer backup da VPS atual: banco e diretório `/opt/grupizo`.
4. Subir o novo em `/opt/grupizo-laravel` e apontar o Cloudflare Tunnel para ele.
5. Criar o dono, reconectar os dois números, reinstalar o worker e reconectar o MCP no Claude.
6. Testar de ponta a ponta:
   - login com 2FA;
   - criar uma campanha;
   - disparo agendado e enquete;
   - link de campanha;
   - automação com webhook;
   - disparo pelo MCP.
7. Manter o sistema antigo parado, mas intacto, por algumas semanas antes de apagar.

**Total estimado:** de 11 a 14 semanas de trabalho focado.

## CI desde o primeiro commit

- Larastan nível 6, sem baseline.
- PHPUnit (unitários e testes do Laravel), com cobertura medida e mínimo crescente: começa baixo e sobe a cada etapa,
  sem nunca cair.
- PHP CS Fixer (PSR-12) em todo o código.
- Testes do conector, incluindo os que sobem o conector real numa rede isolada.
- Verificação de sintaxe dos scripts das telas e do worker.

## O que não pode ficar para trás

| Garantia do sistema atual | Onde está hoje | Como confirmar no novo |
|---|---|---|
| Disparos idempotentes e retomáveis após reinício | Ledgers do conector e `CampaignBroadcastActions` | Testes do conector (reinício, corrida de cancelamento, edição de conteúdo) |
| Link de campanha aguenta picos | `CampaignLinkSeats`, `join.php` | Teste de carga com 5 mil cliques e 200 simultâneos |
| Bloqueio de login inteligente | `LoginThrottle` | Testes de tentativas por conta, IP e navegador conhecido |
| 2FA (RFC 6238, uso único, recuperação) | `TwoFactor` | Testes unitários existentes |
| Isolamento entre clientes e empresas | `effective_client_access` | Testes de acesso negado entre clientes |
| IP do servidor oculto com workers | `EgressHttp`, túnel | Teste de chamadas externas passando pelo worker |
| WhatsApp reconecta após quedas do túnel | `worker-tunnel.mjs` | Teste de ciclo de conexão |
| Dados pessoais criptografados | `PersonalData` | Testes unitários existentes |
| Aprovações do MCP antes de escrever | `McpApprovals`, worker de escrita | Testes de aprovação e de corrida |
| Mensagens nos três idiomas | `resources/locales` | Teste de chaves em `lang/` |

#### Atualização de instalações que tinham envio de e-mail

1. Use a imagem revisada e os arquivos Compose da mesma revisão. Antes da troca, faça backup do banco
   e mantenha os volumes históricos de spool e DKIM. Revise overrides como `compose.tunnel.yaml` para
   retirar referências a `email-worker`, `grupizo-outbound` ou `grupizo-dkim`.
2. Em manutenção, interrompa as instâncias antigas do app, do scheduler e dos workers, incluindo os
   workers externos em execução. Pare o Postfix, o assinador e o worker de e-mail usando o Compose
   anterior com o perfil `outbound-mail`, se estavam configurados. Preserve volumes e filas.
   Aguarde pelo menos 80 segundos após parar os produtores para que chamadas externas antigas na fila expirem.
3. Execute as migrações com a nova imagem e recrie os serviços da aplicação. Use cache de configuração
   e rotas da nova versão. Reative os workers externos com o script atualizado da instalação.
   A instalação ignora a configuração SMTP antiga e o perfil removido. Configurações, modelos e
   históricos de e-mail ficam no banco, com as filas de entrega inertes.
4. Confira que os serviços de envio continuam parados. Valide login, criação e renovação de convite por
   link, recuperação com os dois códigos, link do terminal e link de convidado. Confirme que os registros
   antigos de e-mail mantêm seu estado e que os fluxos atuais não geram novos registros.
5. Para reverter código, use uma imagem revisada que preserve o bloqueio de envio e mantenha os serviços de
   e-mail parados. Preserve a migração aditiva e os dados. Uma imagem anterior à retirada também pode
   voltar a solicitar notificações do Google Calendar e disponibilizar jobs SMTP legados a workers antigos.
   Se só houver a imagem antiga, mantenha a instalação em manutenção até ter uma imagem com os bloqueios.
