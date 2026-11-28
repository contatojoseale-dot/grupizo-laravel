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
