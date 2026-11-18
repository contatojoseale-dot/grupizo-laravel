# Regras para agentes de IA neste repositório

Mais de uma IA (Claude Code, Codex e outras) trabalha neste projeto, às vezes ao mesmo tempo. O arquivo
[COORDENACAO.md](COORDENACAO.md) é o quadro compartilhado: é por ele que uma sabe o que a outra fez, onde parou e o
que está em andamento. Estas regras valem para todas.

## Ao começar

1. Leia o `COORDENACAO.md` inteiro antes de qualquer outra coisa: o **Estado atual**, o que está **Em andamento**, as
   **Perguntas abertas** e as últimas entradas do **Diário**.
2. Rode `git status`. Se houver arquivos alterados que não são seus, **não commite, não reverta e não formate esses
   arquivos**. Eles são de outro agente ou da pessoa. Registre o que viu no Diário.
3. Não trabalhe em uma área ou arquivo que esteja listado em **Em andamento** por outro agente. Se precisar mexer,
   pergunte à pessoa pelo chat.

## Antes de mexer no código

4. **Reivindique a tarefa.** Acrescente uma linha em **Em andamento**: quem é você, quando começou, a branch, a área ou
   os arquivos e o objetivo.
5. Commite só o `COORDENACAO.md` com essa linha (`git add COORDENACAO.md`) e faça push, se houver remoto. Assim outro
   agente vê a reivindicação antes de começar o mesmo trabalho.
6. Trabalhe numa branch sua (`claude/<tarefa>`, `codex/<tarefa>`) ou num worktree separado, nunca direto na `main`.

## Ao parar (terminando ou não)

7. Escreva uma entrada no topo do **Diário**:
   - o que foi feito;
   - onde parou;
   - o próximo passo;
   - o que foi testado e o resultado;
   - commits e branch;
   - o que ficou pendente.

   Escreva para outra IA que nunca viu esta conversa.
8. Atualize a sua linha em **Em andamento**: remova-a se terminou ou descreva o ponto de parada se vai continuar.
   Atualize o **Estado atual** se a etapa mudou.
9. Dúvidas que só a pessoa pode responder vão para **Perguntas abertas**, com quem perguntou e a data.
10. Commite o `COORDENACAO.md` junto com o último commit do trabalho ou logo depois.

## Sempre

- Só acrescente ou edite as suas entradas. Nunca apague ou reescreva o que outro agente escreveu.
- Datas no formato `AAAA-MM-DD HH:MM`, horário de Brasília (`-03:00`).
- Nomes de agente consistentes: `Claude Code`, `Codex`, `Gemini` etc. Se houver mais de uma sessão da mesma IA,
  acrescente algo que diferencie, como a branch.
- Quando o Diário passar de 30 entradas, mova as mais antigas para `docs/coordenacao/AAAA-MM.md`, sem alterar o texto.
- Nunca escreva segredos (senhas, tokens, chaves, conteúdo do `.env`) no `COORDENACAO.md`.
