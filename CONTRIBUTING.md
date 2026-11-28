# Como contribuir com a Grupizo

Obrigado pelo interesse em contribuir. Este guia explica como preparar o ambiente, rodar as verificações do projeto e abrir um pull request.

Antes de começar, leia a seção [Conduta](#conduta) e a [política de segurança](SECURITY.md), especialmente se a sua mudança tocar autenticação, permissões, dados pessoais ou integrações.

## Visão geral

A Grupizo é uma aplicação Laravel 13 (PHP 8.4) com:

- PostgreSQL 17 e Redis 7;
- um conector WhatsApp em Node 22 (`whatsapp-connector/`);
- interface em Blade, com traduções em `pt-BR` (padrão), `en-US` e `es-ES`.

## Ambiente local

### Opção 1: Docker (recomendada)

```bash
cp .env.example .env
# gere a chave da aplicação e cole o valor em APP_KEY no .env
echo "base64:$(openssl rand -base64 32)"
docker compose up --build
```

A aplicação fica em `http://localhost:8080`. O `docker compose` sobe PostgreSQL 17, Redis 7, o conector WhatsApp e o app; as migrações são aplicadas automaticamente.

Para provisionar os modelos de e-mail padrão:

```bash
php artisan grupizo:provision-email-templates --locale=pt-BR
```

### Opção 2: ambiente nativo

Pré-requisitos:

- PHP 8.4 com as extensões `bcmath`, `curl`, `dom`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pcntl`, `pdo_pgsql`, `pgsql`, `pdo_sqlite`, `sqlite3`, `sodium` e `zip`;
- Composer 2;
- PostgreSQL 17 e Redis 7;
- Node 22 (para o conector).

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
```

## Verificações antes de abrir um PR

Rode as verificações que o CI executa. Todas devem passar.

### PHP

```bash
composer lint        # PHP CS Fixer, padrão PSR-12
composer analyse     # Larastan no nível 6, sem baseline
composer test        # PHPUnit: suítes Unit e Feature
```

Alguns testes dependem de PostgreSQL 17 (triggers e funções) e de Redis 7. Use o `docker compose` ou um PostgreSQL local com as variáveis `DB_*` do `.env`.

Para a cobertura mínima exigida pelo CI (70% das linhas de `app/`):

```bash
php -d pcov.enabled=1 -d pcov.directory="$PWD/app" vendor/bin/phpunit --coverage-clover storage/coverage/clover.xml
php tests/check-coverage.php storage/coverage/clover.xml 70
```

Verificação de sintaxe de todos os arquivos PHP:

```bash
find app bootstrap config database lang routes tests -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null
```

### Conector WhatsApp

```bash
cd whatsapp-connector
npm ci
npm run check        # sintaxe de todos os módulos
npm run test:unit
```

### Scripts de navegador e worker externo

```bash
find public/assets/js -name '*.js' -print0 | xargs -0 -n1 node --check
python3 -m py_compile public/worker/grupizo-worker.py
bash -n public/worker/install.sh
bash -n docker/php/entrypoint.sh
```

## Padrões de código

- `declare(strict_types=1)` em todo arquivo PHP, com tipos em parâmetros, retornos e propriedades.
- Arrays documentados no PHPDoc com o formato dos elementos.
- Controllers finos; validação em `FormRequest`; autorização em `Policy` ou `Gate`; regras de negócio em classes de `app/Domain/<Área>`.
- Configuração só via `config()`. Nunca use `env()` fora dos arquivos de `config/`.
- Nomes de classes, métodos e variáveis em inglês; textos para a pessoa usuária sempre via `__()`.
- Comentários explicam o porquê, não repetem o código. Não deixe código morto.
- Nenhuma checagem é desligada, rebaixada ou ignorada por baseline para passar no CI.

### Isolamento entre clientes

Toda rota do painel exige login e confere que o recurso pertence ao cliente e à empresa do usuário. Qualquer mudança que leia ou escreva dados de cliente precisa de teste que prove o isolamento (um cliente não enxerga nem altera dados de outro).

## Traduções (i18n)

- Todo texto visível à pessoa usuária passa por `__()` e tem chave em `lang/pt_BR`, `lang/en_US` e `lang/es_ES`.
- As três línguas devem ter as mesmas chaves. O teste `LocaleCatalogueParityTest` verifica isso.
- Mensagens de exceção que chegam à tela da pessoa usuária também passam por `__()`, porque são exibidas como texto.
- Ao corrigir um texto fixo, inclua um teste que confirme a mensagem em pelo menos `pt-BR`, `en-US` e `es-ES`.

## Testes

- Toda funcionalidade ou correção nova chega com teste: unitário para regra de negócio, Feature para rotas e permissões, incluindo o caso de acesso negado.
- Use dados sintéticos e fictícios (`@example.test`, nomes genéricos). Não use dados reais de pessoas, clientes, números de telefone ou credenciais em testes.
- Use fábricas (`factory`) em vez de montar modelos à mão quando houver uma.

## Commits e pull requests

1. Crie uma branch a partir de `main` (por exemplo, `fix/validacao-cep` ou `feat/exportar-relatorio`). Não trabalhe direto na `main`.
2. Faça commits pequenos, um assunto por commit, com mensagem que explica o que mudou e por quê. Título sugerido: `tipo(área): resumo`, como `fix(contacts): mensagem de CSV vazio traduzida`.
3. Não commite `.env`, chaves, senhas, tokens, certificados ou dados pessoais. Confira `git status` antes de cada commit.
4. Abra o PR descrevendo:
   - o problema e a solução;
   - como testar manualmente, se houver interface;
   - capturas de tela, em mudanças visuais, nos temas claro e escuro;
   - o resultado das verificações locais.
5. Um PR deve tratar um assunto. Mudanças grandes são bem-vindas quando divididas em PRs menores.
6. O CI precisa estar verde antes da revisão.

Mudanças de comportamento de segurança, autenticação, permissões ou esquema de banco de dados precisam de atenção extra na revisão.

## Relatando bugs e pedindo funcionalidades

- Bugs e pedidos: abra uma issue com passos para reproduzir, resultado esperado e resultado obtido, versão ou commit, e navegador ou ambiente.
- Vulnerabilidades: **não abra issue pública**. Siga a [política de segurança](SECURITY.md).

## Licença

Ao contribuir, você concorda que sua contribuição será licenciada sob a [licença MIT](LICENSE) do projeto.

<a id="conduta"></a>
## Conduta

Trate as pessoas com respeito. Críticas técnicas são bem-vindas; ataques pessoais não são. Mantenedores podem remover comentários e contribuições que violem esse princípio.
