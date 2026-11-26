# Regras e prompts para agentes de código

Material do Apêndice B do livro: as regras do livro no formato que um
agente de código (Claude Code, Codex, Cursor e similares) lê, e prompts
para revisar código existente.

| Arquivo | Para quê | Como usar |
|---|---|---|
| `AGENTS.md` | Regras permanentes para o agente seguir ao escrever jobs | Cole no `AGENTS.md` do projeto. No Claude Code, cole no `CLAUDE.md` ou importe com uma linha `@AGENTS.md`. Em outras ferramentas, use o arquivo de regras delas. |
| `revisao/01-idempotencia.md` a `revisao/07-deploy.md` | Um prompt de revisão por tema | Cole o conteúdo no agente, na raiz do projeto. Ele relata os problemas e não altera nada. |
| `skills/revisao-filas/SKILL.md` | Os sete prompts num fluxo só: inventário, revisão por tema, relatório | No Claude Code, copie a pasta para `.claude/skills/` do projeto (ou `~/.claude/skills/`) e peça "revise as filas deste projeto". Em outras ferramentas, cole o conteúdo como prompt. |
| `RESULTADOS.md` | Como os prompts e as regras foram testados, e o que acharam | Leitura. |
| `casos/` | Os projetos usados nos testes: versões ingênuas e certas | Material dos testes. |
| `testar.sh` | Refaz os testes com o Claude Code | `./testar.sh` sem argumentos mostra o uso. |
| `gerar-skill.sh` | Monta o `SKILL.md` a partir dos prompts | Rode depois de editar um prompt de `revisao/`. |

As regras reduzem o erro, mas não substituem o teste que roda o job
duas vezes, com uma falha no meio (Seção 3.6 do livro). Um agente com
as regras ainda erra, e um prompt de revisão ainda deixa passar
problema: o `RESULTADOS.md` mostra quanto.
