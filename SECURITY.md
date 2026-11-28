# Política de segurança

## Versões com suporte

Apenas a branch `main` recebe correções de segurança. Instalações próprias devem atualizar para o commit mais recente da `main` antes de reportar um problema, salvo quando o problema existir também nele.

## Como reportar uma vulnerabilidade

**Não abra uma issue pública, um pull request ou uma discussão para vulnerabilidades.**

Use o relatório privado de vulnerabilidades do GitHub: na página do repositório, aba **Security** > **Report a vulnerability**. O relatório fica visível apenas para os mantenedores.

Se o recurso não estiver disponível para você, abra uma issue pedindo um canal privado, **sem** descrever a falha nela.

Inclua, quando possível:

- a descrição do problema e o impacto que você considera provável;
- passos para reproduzir, idealmente em uma instalação de teste;
- a versão ou o commit testado e a configuração relevante (sem segredos);
- se você já testou uma correção.

Não teste contra instalações de terceiros, não acesse dados que não são seus e não use dados reais de pessoas ou clientes para demonstrar a falha. Use dados sintéticos.

## O que esperar

Os mantenedores tratam os relatórios com prioridade, confirmam o recebimento, avaliam o impacto e coordenam a correção e a divulgação com quem reportou. Não há um prazo garantido de resposta; o projeto é mantido por voluntários e a equipe retornará o contato assim que puder.

Pedimos divulgação coordenada: aguarde a correção ou um prazo combinado antes de publicar detalhes.

## Boas práticas para uma instalação segura

Estas recomendações valem para quem hospeda a Grupizo.

### Segredos e configuração

- Mantenha `APP_KEY`, senhas de banco, tokens e chaves OAuth apenas no arquivo `.env` ou em um gerenciador de segredos. Nunca os versione.
- Troque todas as senhas de exemplo do `.env.example` antes de qualquer uso fora de um ambiente de desenvolvimento.
- Em produção, mantenha `APP_DEBUG=false` e `APP_ENV=production`.
- Gere chaves OAuth e de criptografia separadamente para cada instalação. Não reaproveite chaves de outra instalação.

### HTTPS e rede

- Sirva a aplicação somente por HTTPS, com certificado válido, e redirecione HTTP para HTTPS.
- Coloque o proxy reverso na frente do app e configure os proxies confiáveis, para que o IP do cliente e o protocolo sejam interpretados corretamente.
- Não exponha PostgreSQL nem Redis à internet. O `compose.yaml` publica apenas o app; mantenha os demais serviços na rede interna do Docker ou em uma rede privada.

### Redis

- Use senha no Redis (`REDIS_PASSWORD`) e restrinja o acesso à rede interna.
- Não compartilhe o mesmo banco Redis entre usos diferentes (cache, sessões e filas) sem necessidade. Um comando como `optimize:clear` ou `cache:clear` apaga o banco de cache inteiro, e isso afeta quem o compartilha.

### Contas e acesso

- Ative a autenticação em dois fatores (2FA) para contas de proprietário e de administração da instalação.
- Conceda acesso a clientes com o menor privilégio necessário; prefira permissões por cliente em vez de acesso a todos.
- Revogue convites e autorizações de aplicativos (como conexões MCP) que não estejam mais em uso.

### Atualizações e cópias

- Aplique as atualizações de segurança da `main` assim que forem publicadas.
- Faça cópias de segurança do PostgreSQL e do volume de `storage` e teste a restauração.

## Escopo

Esta política cobre o código deste repositório. Problemas em dependências de terceiros devem ser reportados aos respectivos projetos; se o impacto for específico da Grupizo, avise também aqui.
