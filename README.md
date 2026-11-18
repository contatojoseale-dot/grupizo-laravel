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
