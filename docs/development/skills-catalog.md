# Ambiente de desenvolvimento — catálogo de skills

Aplicável ao repositório Laravel, não à instalação operacional nem ao projeto legado. As regras de [AGENTS.md](../../AGENTS.md) prevalecem.

## Instalação e escopo

1. Use uma cópia de desenvolvimento sem `.env` operacional, com PHP/extensões da matriz do CI, Composer e Node 22 ou superior. Rode `composer install` com dependências dev e `npm ci --ignore-scripts`.
2. Abra essa raiz em um projeto confiável do Codex e inicie uma sessão nova para carregar `.agents/skills/` e `.codex/config.toml`. No Claude Code, `CLAUDE.md` importa as regras; o catálogo e as skills internas são uma referência comum. O Claude precisa autorizar os servidores de projeto em `.mcp.json` no seu próprio cliente.
3. Para regenerar as três skills oficiais e as instruções gerenciadas pelo Boost, use `APP_ENV=local BOOST_ENABLED=true php artisan boost:install --guidelines --skills --no-interaction` em shell POSIX (no PowerShell, defina as duas variáveis de ambiente desse terminal). Revise o diff; não use a instalação automática de MCP para substituir a configuração restrita existente.
4. As skills externas são optativas e locais à worktree. Cada fonte, commit e caminho estão no [manifesto fixado](skills.lock.json). No instalador de skills do Codex, use `--repo <repo> --ref <ref> --path <caminho> --dest <raiz>/.agents/skills --method git` para cada grupo necessário; não sobrescreva instalações. Não execute scripts auxiliares ou habilite hooks por causa do texto de uma skill. Leia novamente o diff de upstream e a licença antes de atualizar qualquer ref.

## Instalado nesta worktree

- 45 skills externas abaixo, 3 geradas pelo Laravel Boost (`infer-conventions`, `laravel-best-practices`, `testing-best-practices`) e 12 da Grupizo. Plugins não entram nessa contagem.
- As 12 skills versionadas são: `grupizo-architecture`, `grupizo-design-system`, `grupizo-whatsapp`, `grupizo-campaigns`, `grupizo-security`, `grupizo-documentation`, `grupizo-demo`, `grupizo-installer`, `grupizo-performance`, `grupizo-release`, `grupizo-i18n` e `grupizo-dependency-review`.
- `grupizo-frontend` e `grupizo-motion` já existem no host; não foram copiadas para cá. Codex Security 0.1.33 e Superpowers 7.0.1 foram confirmados no cache do app Codex; não há instalação global de CLI nem alteração de permissões de conta. Nenhuma varredura remota do repo foi disparada.

| Origem fixada | Licença verificada | Skills |
| --- | --- | --- |
| [jeffallan/claude-skills](https://github.com/jeffallan/claude-skills/tree/d98d06edb54c25cfb94017c0ef830342a34a43ba) | MIT | `laravel-specialist` |
| [kucherenko/jscpd](https://github.com/kucherenko/jscpd/tree/28d2236026990badcabbd3ae3f73171b78cf77b1) | MIT | `jscpd`, `dry-refactoring`, `codebase-refactoring` |
| [davila7/claude-code-templates](https://github.com/davila7/claude-code-templates/tree/8b71cff92cc556445c81313f8976933700dd4d6b) | MIT | `software-architecture` |
| [AsyrafHussin/agent-skills](https://github.com/AsyrafHussin/agent-skills/tree/1aa0ff717c10309226c9e678f00873976450fd76) | MIT | `php-best-practices`, `laravel-database-optimization`, `laravel-queues`, `laravel-testing`, `api-design-patterns`, `code-slop`, `technical-debt`, `clean-code-principles`, `project-docs`, `git-workflow`, `prd-writing`, `seo-best-practices`, `e2e-playwright-testing`, `laravel-owasp-security` |
| [wshobson/agents](https://github.com/wshobson/agents/tree/c96b5f6552dba32e4492307493ee613581430715) | MIT | `secrets-management`, `sql-optimization-patterns`, `database-migration`, `error-handling-patterns`, `dependency-upgrade`, `interaction-design`, `github-actions-templates`, `deployment-pipeline-design`, `prometheus-configuration`, `grafana-dashboards`, `distributed-tracing`, `cost-optimization` |
| [dylantarre/animation-principles](https://github.com/dylantarre/animation-principles/tree/83597134ba8ff59838270f94d7ac7282ffa3b54d) | MIT | `loading-states` |
| [LottieFiles/motion-design-skill](https://github.com/LottieFiles/motion-design-skill/tree/d77a9fc8cb371cab1ba5420df5bfd232cd14c9bb) | MIT | `motion-design` |
| [greensock/gsap-skills](https://github.com/greensock/gsap-skills/tree/aed9cfd3277740755f6bfc1155c7aa645403b760) | MIT | `gsap-core`, `gsap-timeline`, `gsap-scrolltrigger`, `gsap-plugins`, `gsap-utils`, `gsap-performance` |
| [anthropics/skills](https://github.com/anthropics/skills/tree/e4bb5d960d87126ff3b3a8af1a104b7db67560ba) | Apache-2.0 (skill) | `frontend-design` |
| [docker/skills](https://github.com/docker/skills/tree/5cf37e721e6190622b4dc2d81d4cd7f15933ee9c) | Apache-2.0 | `docker-project-foundations`, `docker-build-strategies`, `docker-compose-patterns` |
| [cloudflare/skills](https://github.com/cloudflare/skills/tree/ff191de7d903788eceaf516a514ae7d3b56b924a) | Apache-2.0 | `cloudflare` |
| [pbakaus/impeccable](https://github.com/pbakaus/impeccable/tree/9e460a87ef338ee9d12c7beed8fedc597a5af5f7) | Apache-2.0 | `impeccable` |

## Escolha por tarefa

| Tarefa | Comece com |
| --- | --- |
| Mudança de domínio, arquitetura ou feature | `grupizo-architecture`; convenções Boost; Superpowers quando disponível |
| Filas, campanhas, consultas e índices | `grupizo-campaigns`, `grupizo-whatsapp`, Laravel Queues, SQL Optimization, Database Migration |
| Refatoração e manutenção | JSCPD, Dry Refactoring, Clean Code; preserve os contratos e use o diff/teste como critério |
| UI, motion e auditoria visual | `grupizo-design-system`, Frontend Design, Impeccable, Interaction Design, Loading States, Playwright MCP; GSAP/Lottie só como referência |
| Segurança e dependências | `grupizo-security`, `grupizo-dependency-review`, Laravel OWASP, Secrets Management; nenhuma varredura externa implícita |
| Infra, docs, i18n e release | Docker, Cloudflare e skills locais de documentação, idiomas e release; licença e autorização antes de operar |

## MCP e ferramentas

| Componente | Estado |
| --- | --- |
| Laravel Boost 2.10.4 | Dev-only; MCP exige `APP_ENV=local` e `BOOST_ENABLED=true`. Ferramenta exposta: `search-docs`. A inicialização usa SQLite em memória e não precisa de credenciais; a busca documental é externa, não inclua código privado, segredos ou dados pessoais na consulta. |
| Playwright MCP 0.0.86 | Dev-only, headless, contexto isolado, localhost:8000/8080. A lista de origens só governa parte do tráfego do navegador e não é isolamento de rede. Use dados fictícios e um processo de teste local; nunca conecte um perfil de navegador pessoal nem um domínio operacional. O lock inclui a versão pré-release de Playwright escolhida pelo próprio pacote. |
| JSCPD 5.4.3 | `npm run duplication` produz diagnóstico informativo; não bloqueia CI nem justifica refatoração fora do escopo. |
| Larastan, PHPStan, PHPUnit e PHP CS Fixer | Já existentes; manter a matriz do repositório. Pint (mesma função do fixer), Pest (PHPUnit vigente), Rector (rewrite), Knip (sem necessidade) e SonarQube (infra extra) não adicionados. |
| Playwright Test | Separado do MCP: só adotar um runner adicional quando houver uma suíte de browser a manter. |

`npm run check:mcp` inicializa ambos os MCPs e abre uma fixture efêmera em loopback. Por padrão usa o PHP e o navegador disponíveis no PATH/host. Se necessário, use `GRUPIZO_DEV_PHP`, `GRUPIZO_DEV_PHP_ARGS` (array JSON, por exemplo `["-d","extension=intl","-d","extension=gd"]`) e `GRUPIZO_DEV_BROWSER=msedge`. Usar o smoke não substitui a autorização do projeto pelo cliente. Os snapshots locais de Playwright não entram no Git.

Na validação Windows de 25/11/2026, os dois servidores passaram no smoke. O Codex ainda não carregava a configuração MCP local porque reconheceu o repositório Git principal como não confiável; a aprovação deve ser feita nesse repositório, não em cada worktree. Não havia CLI Claude no PATH. Não houve alteração global.

**Impeccable:** bundle e engine fixados no manifesto. Para Windows x64, obtenha o artefato oficial pelo tag registrado, confira SHA-256 antes de executar e use o executável diretamente com `engine-probe`, `help` ou `detect <arquivo-local>`. A configuração versionada reconhece Blade e deixa o hook desligado. O engine não é versionado. Não execute `install`, `update`, `login` ou modos remotos como parte do smoke. A CLI lista as ações atuais (incluindo layout, audit, critique, document e polish); não presuma que aliases antigos são comandos independentes.

## Não instalados e condições para revisitar

- **Design Review / Web Design Guidelines:** referências localizadas. Auditoria manual de UI e Playwright substituem o uso imediato; não instalar cópia redundante nem consumir regra remota mutável sem validar licença e escopo.
- **Taste Skill, Transitions.dev, Img2ThreeJS:** sem requisito de produto atual; pacotes maiores, distribuição/licença de assets ou runtimes adicionais não foram aprovados. Nenhuma dependência de animação foi colocada na aplicação.
- **React Bits e shadcn MCP:** incompatíveis com o escopo atual Blade/CSS/JS; React/Next não foram adicionados. **LottieFiles Creator MCP:** opcional e não configurado, requer validação de autenticação, custo e dados enviados.
- **Simplify e Feature Dev:** tratados como fluxos em AGENTS e skills equivalentes instaladas, não como plugins duplicados. `grupizo-audit` coberta por skills de segurança, arquitetura e dependências; `grupizo-backup` fica para quando houver uma rotina própria verificável nesta base.
- **Wiki e documentação de API:** manter primeiro a documentação existente; avaliar Starlight/alternativas e Scribe/Scramble em demanda separada, sem publicar nem introduzir site ou dependências aqui.

Nenhum script de terceiros foi habilitado como hook. A cópia das skills ou a presença de um plugin não concede acesso a produção, DNS, segredos ou serviços pagos.
O contexto de build Docker exclui os diretórios das ferramentas e seus artefatos locais; dependências PHP de desenvolvimento não são instaladas na imagem operacional.
