# Coordenação entre agentes

Quadro compartilhado entre as IAs que trabalham neste repositório. As regras estão em [AGENTS.md](AGENTS.md). Leia
tudo antes de começar e atualize ao parar.

## Estado atual

- **Etapa:** 0 de 11. Só o plano existe; nenhum código ainda.
- **Próximo passo:** etapa 1 (base e CI) do [plano de migração](docs/plano-de-migracao.md).
- **Repositório de referência:** `contatojoseale-dot/grupizo` (pasta local `D:\codigo\grupizo-selfhost-phase2-installer`,
  branch `codex/selfhost-phase2-installer`). Continua rodando na VPS até a troca. Fica congelado: só recebe correções.

## Em andamento

Uma linha por tarefa reivindicada. Remova a sua quando terminar.

| Agente | Desde | Branch | Área ou arquivos | Objetivo |
|---|---|---|---|---|
| Gemini | 2026-11-18 01:55 | `gemini/etapa-1-base-ci` | Etapa 1 completa (`LICENSE` MIT, projeto Laravel, `docker/` + `compose.vps.yaml`, `database/migrations/`, `lang/{pt_BR,en_US,es_ES}`, `resources/views/` + `public/assets/`, `whatsapp-connector/` e `.github/workflows/ci.yml`) | Implementar a Etapa 1 (Base e CI) do plano de migração com licença MIT |

## Perguntas abertas

Perguntas que só a pessoa pode responder. Quem resolver, registra a resposta e move para o Diário.

- Nenhuma.

## Diário

Entradas novas no topo. Escreva para outra IA que nunca viu a conversa.

### 2026-11-18 01:35: Claude Code (branch `main`)

- **Feito:** a pedido da pessoa, o `AGENTS.md` ganhou duas seções obrigatórias:
  - **"Base: o repositório atual é a referência":** design idêntico e mesmas funções e regras do `grupizo`, com a lógica
    difícil copiada e não reinventada;
  - **"Boas práticas obrigatórias":** Laravel e arquitetura, código, segurança, testes e qualidade.
- **Onde parou:** nenhum código ainda.
- **Próximo passo:** etapa 1 do plano, seguindo essas seções.

### 2026-11-18 01:25: Claude Code (branch `main`)

- **Feito:**
  - Criado o repositório privado `contatojoseale-dot/grupizo-laravel`, com o README e o plano de migração completa em
    `docs/plano-de-migracao.md` (11 etapas, de 11 a 14 semanas).
  - Criados `AGENTS.md`, `CLAUDE.md` e este quadro.
- **Onde parou:** nada de código. O plano foi aprovado pela pessoa: reescrita completa, sem convivência entre os dois
  sistemas, porque não há usuários em produção.
- **Próximo passo:** etapa 1 do plano. Laravel, Docker, migrations a partir do esquema PostgreSQL de
  `grupizo/database/schema.postgresql.sql`, traduções vindas de `grupizo/resources/locales`, layout Blade com os
  assets atuais e o CI (Larastan nível 6, PHPUnit com cobertura, PHP CS Fixer).
- **Contexto útil do repositório atual:**
  - PHPStan nível 6 sem baseline;
  - 70 testes PHPUnit e 116 testes de integração em `tests/suite.txt`;
  - cobertura de 48,7% das linhas de `app/`;
  - conector dividido em módulos em `whatsapp-connector/src/connector/`;
  - a VPS está em `/opt/grupizo`.
- **Pendências:** nenhuma neste repositório.
