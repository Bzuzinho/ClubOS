# Estado Vivo de Desenvolvimento — ClubOS

> Fonte de verdade funcional e técnica do projeto ClubOS.
>
> Estado consolidado em 2026-09-28.
>
> O histórico detalhado anterior à consolidação está preservado em `docs/history/ESTADO_VIVO_DESENVOLVIMENTO_ATE_2026-08-20.md`.

---

## 1. Regra de utilização

Antes de qualquer desenvolvimento, bugfix, refatoração, auditoria ou alteração de infraestrutura, validar este documento e o código real em `main`.

As percentagens representam maturidade funcional e operacional real, não apenas existência de ficheiros.

Estratégia global:

`consolidar → endurecer → eliminar legacy → fechar módulos incompletos → acrescentar novas funcionalidades grandes`

Não está recomendada uma reescrita do ClubOS.

---

## 2. Estado global atual

| Área | Estado atual |
|---|---:|
| Implementação funcional global | ~76% |
| Prontidão operacional | ~80% |
| Arquitetura backend | Boa |
| Testes backend | Fortes |
| Frontend / E2E / mobile QA | P1 transversal fechado: baseline autenticado, multi-browser/mobile, acessibilidade, percursos preenchidos e mutações críticas cobertas; cobertura funcional profunda continua a crescer nos workstreams P2+ |
| Infraestrutura / Disaster Recovery | H0.1 e H0.2 concluídos operacionalmente em produção |

Stack produtiva: Laravel 13, PHP 8.3, React 19 + TypeScript, Inertia 2, Vite, PostgreSQL 17 local na Oracle VM, Redis, GitHub Actions, Nginx e PHP-FPM.

---

## 3. Grelha viva de funcionalidades

| Módulo / Área | Estado estimado | Estado atual / pendências principais |
|---|---:|---|
| Base técnica / arquitetura | 94% | H0.1a/H0.1b/H0.2 concluídos em produção. H1.1 e H1.4–H1.15 fecharam Composer/npm/TypeScript em zero; H1.16 colocou em produção os guard rails de least privilege/verification do R2; H1.17 tornou lint, unit/component, multi-browser/mobile E2E e acessibilidade gates canónicos de CI; H1.18 acrescentou autenticação real e navegação core nos cinco perfis Playwright. H2.5 fechou a modularização controlada; H7a versiona deliberadamente o contract para 522 rotas e 496 nomes ao acrescentar cinco entradas de onboarding, mantendo 36/36 módulos, 23 redirects e fallback público isolado. Resta validar este lote na CI/produção, executar a ação operacional externa de rotação/locks R2 e expandir cobertura profunda por fluxo. |
| Website público / construtor | 86% | Renderer, snapshots, publicação e dados dinâmicos avançados. Faltam header/footer globais, notícias completas e validação runtime multi-viewport. |
| Autenticação / Access Control | 82% | Auditoria e gates produtivos ativos. H7a prepara convite dedicado de 72 h, token isolado, ativação com critérios simples, login automático e estados `não enviado/convidado/expirado/ativo/revogado`. H1.18 mantém cobertura de login/logout/recuperação em desktop e mobile. Permanecem a validação Laravel/CI do lote, QA com entregabilidade real e os 83 warnings de capability granular. |
| Dashboard / entrada por perfil | 70% | Funcional, com leituras canónicas financeiras. H1.18 valida Dashboard autenticado admin, overflow e WCAG A/AA; o gate foi estabilizado para auditar o estado final após desaparecer o progress transitório Inertia/NProgress, mantendo todas as regras axe. Falta QA final por restantes perfis e operações específicas. |
| Portal atleta / família | 70% | H2.1–H2.3d fecharam a base relacional Família/EE e H3f colocou em produção agenda, treinos/presenças e resultados como projeções canónicas, sem writes em GET nem leakage entre clubes. Falta fecho mobile/PWA, UX e expansão sistemática do E2E do Portal. |
| Membros / Pessoas | 91% | Normalização avançada. Família/EE está consolidada em `user_guardian` + `familias/familia_user`; H2.3d removeu fisicamente mirrors JSON, `user_relationships`, casts, rotas e classes legacy e deixou um gate produtivo permanente de schema final. |
| Família / EE / educandos | 95% | Estruturalmente fechada: `familias/familia_user` é o agregado familiar canónico e `user_guardian` a relação explícita EE↔educando. Produção confirma as 3 estruturas canónicas presentes, zero estruturas legacy e `ready=true`. Permanecem apenas melhorias funcionais de UX/Portal, não dívida de fonte de verdade. |
| Desportivo global | 82% | H3a–H3g fecharam a cadeia ponta a ponta até reporting read-only. O cleanup legacy Desportivo fica preso a um gate produtivo: 3/3 candidatos fisicamente retirados, zero consumidores e zero reconciliação pendente; estruturas de Eventos são preservadas pelo respetivo ownership. Permanecem melhorias de UX, E2E profundo e reporting transversal futuro. |
| Planeamento desportivo | 65% | H3b prova o snapshot imutável da versão do plano na sessão e nas séries. Falta fechar UX, integrações e reporting. |
| Treinos / presenças / Cais / Live | 74% | H3c colocou `training_athletes` como espinha única entre preparação, Cais e presença. H3d reutiliza essa identidade no Live e colocou em produção cronómetros paralelos, tempos por distância unitária e progressão automática. |
| Competições / resultados | 74% | H3e integrou programa, inscrições e resultados sobre `competition → prova → atleta`, com gravação idempotente e isolamento integral por clube; H3g fecha a sua projeção read-only em Análise. Permanecem reporting avançado transversal e refinamentos de UX. |
| Eventos | 80% | Lifecycle, recorrência, convocatórias e integrações corrigidos. O evento passa a guardar explicitamente o público canónico (`todos`, atletas, EE e outros utilizadores), combinável sem confundir escalão com destinatário; os escalões filtram apenas atletas. Portal e segmentos de Comunicação usam o mesmo `EventAudienceResolver`, incluindo atletas/desportivo e EE/família a partir das fontes canónicas. O formulário mantém validação persistente, grelha mobile e notificações globais. Permanecem a remoção de estruturas antigas, contract tests Eventos ↔ Desportivo e E2E das restantes operações críticas. |
| Financeiro geral | 91% | Maduro; CRUDs legacy aposentados e liquidações convergem no fluxo canónico. H5d acrescenta `payment_reversals` imutáveis e cancela logicamente alocações, lançamentos e mapas sem apagar o rasto original; a compensação financeira da devolução fica explícita e idempotente. A tab Mensalidades expõe a linha bancária que suportou cada conciliação ativa, incluindo data, descrição, referência/conta, valor imputado e valor total do movimento quando existe repartição, sem apresentar mapas anulados/revertidos como conciliações válidas. A edição administrativa de mensalidades preserva agora a origem canónica/histórica (`monthly_fee`/`monthly_fee_legacy`) sem a reenviar como campo editável, eliminando o 422 em mensalidades legacy. |
| Fiscal | 90% | H4 mantém `manual_wintouch`: emissão externa e confirmação no ClubOS. H5d bloqueia a devolução de uma encomenda com recibo emitido até existir nota de crédito Wintouch registada e preserva ambas as identidades fiscais. O processamento automático continua fail-closed sem `provider_api`. |
| Inventário / Logística | 84% | `stock_movements` é o ledger canónico e variantes são atómicas. H5e está em produção com catálogo partilhado, elegibilidade backend, retries idempotentes e bloqueios transacionais de compras/requisições/entregas/empréstimos; o audit agregado confirma schema completo e zero críticos, warnings ou ações pendentes. |
| Loja | 84% | H5a–H5d fecharam checkout, cancelamento pré-entrega, fatura, pagamento, fiscalidade e devolução integral pós-entrega. H5e fecha o lifecycle interno de Logística sobre o mesmo catálogo e ledger, sem criar uma fonte paralela. |
| Comunicação | 87% | H6a–H6d estão em produção. Facebook/Instagram reutilizam o pipeline canónico com credenciais cifradas nas Definições, validação Graph API, publicação/agendamento assíncrono, IDs externos, retries e webhooks Meta assinados/minimizados. O audit v4 confirmou schema completo e zero críticos; o runtime fica fail-closed até serem adicionadas credenciais reais. H6e fecha QA operacional, métricas e SLA. |
| Relatórios | 40% | Área menos madura; construir apenas depois de estabilizar fontes de verdade. |
| PWA / Mobile | 68% | H7a prepara `/app` e `/instalar`, manifest com entrada estável, captura do prompt nativo e instruções manuais iOS/Android, sempre como opção e com `bscn.pt/login` destacado. TypeScript, lint, unit e build locais estão verdes; o E2E público cobre conteúdo, overflow e axe. Faltam CI, teste Laravel local/produção e QA real em Safari iOS, Chrome Android e instalação standalone. |
| Importação de recibos antigos | 60% | Falta corpus real representativo e regression dataset idempotente. |

---


### Fecho P1 transversal — 22/09/2026

P1 de interface fica concluído após as PRs #344–#369. A cobertura inclui navegação autenticada multi-browser/mobile, ausência de deslocação horizontal genérica, conciliação preenchida, ciclos de planeamento, persistência Cais/Live, importação efetiva de membros e persistência/publicação do editor Website. A PR #369 fechou o inventário residual de `overflow-auto` em UI ativa com CI final verde. O passo seguinte é P2, começando pela revisão de ownership/redundância entre catalogação bancária/aliases e conciliação manual. P3/P4 continuam separados.

### P2 — Ownership funcional — iniciado em 22/09/2026

P2.1 separou a conciliação bancária operacional da área auxiliar de aprendizagem/auditoria: `Financeiro > Banco` é o único owner da decisão de conciliar/alocar; `Configurações > Financeiro` consulta, audita e ativa/desativa aliases, sem CRUD paralelo de catalogação.

P2.2 separa os dois domínios de resultados sem migrar dados: `Desportivo > Competições / Resultados` mantém ownership dos resultados oficiais canónicos (`results → provas → competitions`), enquanto `Eventos > Resultados` mantém ownership dos registos de Eventos expostos por `club-resultados-provas`. A ficha do membro passa a ser exclusivamente de consulta para Resultados de Eventos e o backend reserva `edit/delete` dessa chave a `eventos.resultados`; permissões de Desportivo/ficha continuam válidas apenas para leitura.

P2.3 separa Marketing de Comunicação por responsabilidade: Marketing é planeamento/brief/orçamento/alcance; Comunicação é execução multicanal, segmentos, agendamento, entregas e retries. A UI deixa de apresentar ambos genericamente como a mesma “campanha”, e contract tests impedem dependência direta entre os respetivos modelos/controllers.

P2.4 fecha a última mutação financeira identificada dentro da ficha do membro: `club-movimentos`/`club-movimento-itens` permanecem apenas como histórico legacy read-only, com acesso condicionado à permissão da tab financeira. Escritas KV são bloqueadas no backend; alterações de movimentos pertencem exclusivamente ao módulo Financeiro e os movimentos canónicos da ficha continuam a vir de `Movement`.

P2.5 elimina o shadow catalog `club-prova-tipos`: a ficha de membro deixa de persistir a resposta do catálogo em KV e passa a ler diretamente `/api/prova-tipos`. O endpoint fica scoped por `SportsClubContext`, apenas com `ProvaTipo` ativos/não arquivados e ordenação canónica; o antigo KV responde `410 Gone` sem apagar histórico existente.

P2.6 devolve a Importação de Recibos ao owner operacional correto: a tab passa de Configurações para Financeiro, mantendo `financeiro.importacao_recibos` e todos os endpoints/serviços financeiros existentes. O endpoint de importação fornece os lookups de membros/faturas abertas apenas quando pedidos; Configurações deixa de carregar ou expor dados operacionais de importação.

P2.7 devolve a entidade `Sponsor` ao owner funcional correto: a base de entidades patrocinadoras sai de `Configurações > Logística` e passa para `Patrocínios > Patrocinadores`. O CRUD fica protegido por `module.access:patrocinios`, `ConfiguracoesController` deixa de carregar/mutar patrocinadores e contratos `Sponsorship` continuam a referenciar a mesma tabela canónica, sem migrations nem reescrita de dados.

P2.8 restringe as projeções KV de Eventos ao owner de mutação correto: Desportivo e ficha do membro mantêm leitura de eventos, convocatórias e presenças quando aplicável, mas `PUT/DELETE` passam a exigir exclusivamente as permissões de Eventos correspondentes. O formato das projeções e os writers canónicos existentes não mudam.

P2.9 retira o adapter KV `club-eventos-tipos`: não existem consumidores runtime no frontend e o catálogo `EventType` já é gerido pelo CRUD canónico de Configurações. A chave passa a responder `410 Gone` e deixa de poder sincronizar ou apagar globalmente `event_types`.

P2.10 fecha a escrita KV residual de Convocatórias: `Desportivo > Convocatórias` fica como única superfície operacional de grupos/atletas e publicação; as projeções KV permanecem apenas para leitura na ficha/compatibilidade, enquanto `PUT/DELETE` devolvem `410`. A árvore frontend legacy de Convocatórias foi retirada e os testes de lifecycle deixaram de usar o endpoint KV como atalho. Edições administrativas de hora/local/notas no workspace canónico deixam de disparar recálculo financeiro; qualquer alteração efetiva de custos continua sujeita aos guards de liquidação/conciliação/fiscal.

P2.11 protege o ownership da Disciplina do membro: `club-discipline-status` e `club-discipline-records` passam a exigir explicitamente `membros.ficha.desportivo.disciplina` nas capabilities `view/edit/delete`, deixando de cair no fallback KV genérico.

P2.12 alinha o Dashboard da ficha como consumidor read-only das projeções de Eventos necessárias ao resumo (`club-events`, `club-presencas`, `club-resultados-provas`), sem lhe atribuir qualquer capacidade de mutação.

P2.13 aposenta o fallback genérico de `/api/kv/{key}`: chaves desconhecidas passam a responder `410 Gone`; dados históricos desconhecidos permanecem preservados e apenas chaves legacy explicitamente reconhecidas continuam disponíveis.

P2.14 remove a API genérica `/api/results`, o respetivo controller e hook órfão, mantendo `/api/desportivo/competition-results` como única API de escrita de resultados competitivos canónicos.

P2.15 remove a API REST genérica `/api/events`, o respetivo controller e hook órfão, mantendo `/eventos` + `EventosController` + `EventLifecycleService` como superfície canónica do lifecycle de Eventos.

### Fecho P2 e baseline de go-live — 28/09/2026

P2 fica encerrado para a versão operacional atual. Os lotes P2.1–P2.15 removeram ou fecharam as redundâncias funcionais identificadas como risco de dual write/ownership concorrente sem introduzir migrations destrutivas ou reescrita automática de dados.

A versão de go-live fica presa ao commit produtivo validado após P2.15 e aos gates canónicos de CI/produção. A partir deste ponto, novas alterações devem ser tratadas como backlog pós-go-live, bugfix ou evolução funcional explícita; não continuar numericamente P2 apenas para procurar dívida não bloqueante.

Pendências conhecidas que **não bloqueiam** a utilização operacional do âmbito implementado:
- reporting avançado e relatórios transversais;
- refinamentos UX/mobile/PWA e QA físico em dispositivos reais;
- melhorias adicionais do Website público/construtor;
- corpus/regression dataset da importação de recibos antigos;
- issue #64, com 5 datas legacy de atestado médico sem backfill automático seguro (0 casos `ready_for_backfill`).

Nenhuma destas pendências reabre uma fonte de verdade concorrente ou invalida os gates produtivos atuais.

### Reset operacional one-shot — fecho 30/09/2026

O reset operacional autorizado para o go-live foi executado com sucesso em produção em 29/09/2026, com backup PostgreSQL dedicado e preservação das estruturas/dados de membros, atletas e configuração definidos no contrato. O marcador versionado `ops/financial-reset-2026-09-29.enabled` foi retirado após conclusão para impedir reexecução em deployments posteriores.

O comando `ops:reset-operational-data` mantém comportamento idempotente: se o marker persistente de produção já existir, não volta a executar operações destrutivas e, quando é pedido `--report-path`, materializa nesse path o relatório da execução original. Isto evita que um rerun seguro do comando bloqueie a pipeline de deploy.

---

### Financeiro / lançamento pontual coletivo — 01/10/2026

O separador `Financeiro > Movimentos` passa a permitir criar um lançamento pontual para **todos os atletas ativos** através do mesmo fluxo canónico de criação de movimentos. O âmbito é resolvido exclusivamente por membros com `estado=ativo`, `ativo_desportivo=true` e tipo funcional `atleta` segundo o `MemberTypeResolver`.

A operação cria um `Movement` individual em aberto por atleta, mantendo conta corrente, pagamento, liquidação e conciliação independentes por pessoa. O lote é idempotente para impedir duplicação por repetição do mesmo pedido e não admite produtos/stock. O modo coletivo é reservado a valores a cobrar ao atleta (`classificacao=receita`) e não cria pagamentos nem documentos fiscais automaticamente.

---

### Go-live Financeiro / alertas de mensalidade — 30/09/2026

A auditoria final de arranque confirmou o percurso financeiro canónico (geração de mensalidades, banco/importação, alocação/conciliação, conta corrente e pedido fiscal) e isolou um desvio no timing das comunicações automáticas: a libertação de alertas ainda aceitava `data_fatura` como referência temporal.

O contrato fica endurecido para que:
- gerar ou pré-gerar uma mensalidade nunca seja, por si só, motivo para enviar o alerta;
- mensalidades só sejam elegíveis para alerta quando `data_vencimento <= hoje`;
- mensalidades ocultas só sejam tornadas visíveis pelo lifecycle financeiro de ativação, nunca pelo serviço de Comunicação;
- a mesma mensalidade mantenha idempotência de comunicação e não crie campanhas repetidas;
- os canais automáticos sejam limitados pelos canais configurados na categoria de alerta; SMS só é incluído quando permitido pela categoria e o provider está configurado.

Cobertura de regressão inclui mensalidade oculta pré-gerada, mensalidade já visível antes do vencimento, ativação na data devida, idempotência e canais configurados.

---

### Logística / criação de requisições — 02/10/2026

Corrigido o contrato do lifecycle de requisições internas: a criação de uma requisição regista apenas a necessidade e **não depende de stock disponível**. A validação/reserva de stock permanece no passo de aprovação, que continua a bloquear quando a quantidade não pode ser reservada.

A UI de `Logística > Requisições` passa também a apresentar os erros de validação devolvidos pelo backend dentro do modal e informa explicitamente que a disponibilidade é verificada na aprovação. O seletor de artigos mostra o stock disponível como contexto, sem impedir o registo da necessidade.

---

## 4. H0 — Production Hardening

### H0.1a — CI/CD e segurança SSH — concluída

Implementado e validado em produção:

- `ORACLE_VM_USER`, `ORACLE_VM_HOST`, `ORACLE_VM_APP_DIR`, `ORACLE_VM_SSH_KEY` e `ORACLE_VM_KNOWN_HOSTS` obrigatórios;
- sem defaults produtivos no deploy canónico;
- `StrictHostKeyChecking=yes` e host key pinned;
- `composer audit` reporta advisories e bloqueia severidade `critical`;
- `npm audit --audit-level=critical`;
- auditorias produtivas preservadas como artefactos antes dos gates;
- findings críticos de Access Control bloqueiam o deployment.

Baseline Composer registado durante H0.1: 34 advisories em 12 packages, sem `critical`. H1.1 reduziu-o para 3 advisories residuais em `laravel/framework` 11; H1.14 concluiu o upgrade para Laravel 13 e reduziu o baseline Composer para 0 advisories.

**2026-12-22 — Remediação Composer:** CI #1589 (main) e #1590 (PR #486) bloqueados por `PKSA-pfdn-kcbw-n4m7` / `GHSA-3jp3-hwvj-8g9p` em `league/commonmark` 2.10.12. Atualização pontual do lock para 2.11.1 (release oficial, commit `8e4f42619bc20a38add5d6b901420d5fea19b98d`), versão corrigida indicada pelo Packagist; requisitos compatíveis com Laravel e dependências existentes. Ratchet de zero advisories preservado; CI e deploy ainda por validar. Sem mudança nos módulos operacionais.
**2026-12-22 — Remediação npm:** depois da correção Composer (CI #1591, zero advisories), a auditoria Node identificou `GHSA-wp8c-jm64-5g84` em `parse5` 8.0.1. Atualizados exclusivamente `parse5` para 8.1.1 e a sua dependência `entities` para 9.0.0, versões e integridades confirmadas no npm. `npm audit --package-lock-only --json` local: zero vulnerabilidades. Mantido o ratchet de zero findings; CI completa e deploy por confirmar.



### H0.1a.2 — Access Control — concluída

A primeira auditoria produtiva revelou 92 findings críticos, todos `mutating_admin_route_without_module_guard`:

- Configurações: 57;
- Financeiro: 33;
- Desportivo: 1;
- Membros: 1.

Após correção e nova auditoria produtiva:

- `critical_count=0`;
- `mutating_routes_without_module_guard_count=0`;
- `unresolved_user_type_count=0`;
- schema pronto;
- 83 warnings não críticos: 57 Configurações, 25 Financeiro, 1 Desportivo.

A auditoria foi repetida depois do cutover atómico H0.1b e manteve zero críticos.

### H0.1b — Releases atómicas — concluída e validada em produção

Implementação integrada através das PRs #186 e #188.

Layout produtivo:

```txt
/var/www/clubmanager
  -> /var/www/clubmanager.deploy/current

/var/www/clubmanager.deploy/
  repository.git/
  releases/
  shared/
    .env
    storage/
  current -> releases/<release-ativa>/
  previous -> releases/<release-anterior>/ ou legacy/<rollback-target>/
  legacy/
  legacy-persistence/
```

Garantias validadas:

- release construída fora do path servido;
- SHA promovido tem de coincidir com `origin/main`;
- o runner empacota o SHA validado num Git bundle verificado e envia-o pelo SSH fixado, sem guardar credenciais GitHub na VM;
- `public/build` produzido no runner;
- `.env` e `storage` partilhados;
- migrations têm `migrate --pretend` antes de `migrate --force`;
- migrations produtivas devem seguir expand/contract;
- cutover atómico por symlink;
- PHP-FPM recarregado após cutover;
- rollback automático e manual para `previous`;
- retenção padrão de 5 releases;
- deploy direto antigo desativado;
- Nginx → TLS → PHP-FPM → Laravel `/up` validado com HTTP 200.

A primeira tentativa de cutover abortou de forma segura antes da troca do path por incompatibilidade do healthcheck PHP isolado. O hotfix H0.1b.1 adicionou o front controller de compatibilidade e regression smoke test; a tentativa seguinte concluiu o cutover.

Em 2026-09-02, o transporte do código foi endurecido para repositórios privados: o mirror produtivo deixou de fazer `git fetch` ao GitHub e passou a receber do runner um bundle completo, verificado e preso ao SHA esperado. A alteração elimina a necessidade de tokens GitHub persistentes na VM e preserva o mesmo processo de release, healthcheck, cutover e rollback.

### H0.2 — Disaster Recovery — concluída e validada em produção

Objetivos operacionais:

- RPO inicial: <=24 h;
- RTO inicial: <=2 h;
- backup local PostgreSQL 17 diário;
- off-site cifrado em Cloudflare R2;
- retenção lógica 7 diários / 4 semanais / 12 mensais;
- restore test off-site semanal;
- health monitor diário.

Diagnóstico e hardening local:

- 7 dumps locais consecutivos confirmados;
- dump PG17 validado por SHA256 e `pg_restore --list` PostgreSQL 17;
- `pg_restore` 14 do sistema deixou de ser usado para os dumps PG17;
- restore local real em BD temporária: 208 tabelas, 214 migrations, ~8 s;
- `storage` partilhado medido inicialmente em ~30,5 MB;
- ~35 GB livres na VM no levantamento inicial.

Implementação integrada através da PR #191 e hotfixes H0.2.1/H0.2.2/H0.2.3:

- arquivo off-site inclui dump, checksum, `.env`, `storage/app/public` e manifesto;
- cifragem client-side GPG AES-256 antes do upload;
- transporte S3-compatible via `rclone`;
- upload relido e comparado por SHA256 antes de ser marcado como sucesso;
- restore test sempre numa BD PostgreSQL 17 temporária, nunca sobre produção;
- health thresholds: 26 h local, 30 h off-site e 8 dias para restore test;
- monitor diário GitHub Actions;
- runbook em `docs/DR_RUNBOOK.md`;
- ativação produtiva automatizada em `.github/workflows/dr-r2-activate.yml` e documentada em `docs/DR_R2_ACTIVATION.md`.

Validação E2E antes do provider real:

- remote efémero local;
- cifragem → upload → verificação → download → decifragem → restore → health estrito;
- 208 tabelas, 214 migrations, 14 s;
- `local_offsite_e2e=ok`.

A validação E2E revelou e permitiu corrigir três regressões antes da ativação real:

1. variável `dump` usada na mesma declaração `local` sob `set -u`;
2. variável `tier` usada na mesma declaração `local` na retenção;
3. workspace de restore `0700 root` impedia o utilizador `postgres` de atravessar o diretório.

Os hotfixes adicionaram regression tests e guard rails Bash.

#### Ativação Cloudflare R2 real — validada em 2026-08-22

Release da aplicação exercitada:

`547dd6aaacfa69d188258200c8811974d06bdf6e`

A primeira tentativa real chegou ao R2 mas falhou no upload com `403 AccessDenied`. Um probe isolado confirmou:

```text
list_access=ok
write_access=failed
```

Depois de corrigida a permissão do token, o probe confirmou:

```text
list_access=ok
write_access=ok
delete_access=ok
```

Primeiro backup real validado no R2:

```text
archive=clubos-prod-20260822T001929Z.tar.gz.gpg
objects=daily/2026/08/22/clubos-prod-20260822T001929Z.tar.gz.gpg
encrypted_bytes=2011560
```

Restore real a partir desse objeto R2:

```text
restore_seconds=5
public_table_count=208
migration_count=214
storage_file_count=5
```

Health produtivo final:

```text
dr_enabled=yes
local_integrity=ok
offsite_status=ok
restore_test_status=ok
r2_real_validation=ok
```

A aplicação manteve `/up=200` durante a validação.

H0.2 fica **concluída operacionalmente em produção**: os backups persistentes já não dependem exclusivamente do mesmo domínio de falha físico da Oracle VM e existe prova de restauro a partir do provider externo.

Hardening residual, a tratar em H1 sem reabrir H0.2:

- substituir o token atual `Admin Read & Write / All buckets` por `Object Read & Write` limitado exclusivamente ao bucket de backup e repetir o probe `list/write/delete`;
- confirmar documentalmente as regras de Bucket Lock por prefixo `daily`, `weekly` e `monthly`.

---

## 5. H1 — QA transversal e dependency remediation

### 2026-12-28 — Remediação Composer (Carbon e Predis)

O CI do push da #499 (run 52283538048) detetou quatro advisories (2 medium, 2 low), sem critical/high, e bloqueou o deploy antes dos testes. Um runner isolado de resolução (run 52284084199) executou `composer update nesbot/carbon predis/predis --with-dependencies --no-install --no-scripts --no-plugins --no-interaction`, `composer validate --no-check-publish` e o ratchet canónico: 4 → 0 advisories. Atualização de Carbon 3.15.2 → 3.17.0, Predis v3.8.1 → v3.8.2 e oito dependências transitivas. Mantêm-se o composer.json, o baseline de zero advisories e as regras de deploy; o CI completo da PR de remediação ainda é obrigatório. Sem alterações de dados, emissão fiscal, envio ou flags. As PRs fiscais seguintes aguardam deploy verde e novo CI sobre a base corrigida.

### H1.1 — Remediação compatível + ratchets — validada na CI #720 / PR #205

Baseline medido na PR de diagnóstico #203:

- Composer: 34 advisories — 0 critical, 8 high, 24 medium, 1 low e 1 sem severity normalizada;
- npm: 12 vulnerabilidades — 0 critical, 9 high, 2 moderate e 1 low;
- TypeScript: 132 erros em 55 ficheiros com `tsc --noEmit`.

A simulação #204 executou updates patch/minor compatíveis, build e PHPUnit antes de alterar os lockfiles:

- Composer: 34 → 3 advisories, todos em `laravel/framework` 11;
- npm: 12 → 1 vulnerabilidade, apenas `xlsx` high e `fixAvailable=false`;
- TypeScript: 132 erros / 55 ficheiros, sem regressão;
- Vite build e PHPUnit: verdes.

H1.1 introduz ratchets permanentes:

- Composer passou em H1.14 para baseline estrito de 0 advisories; qualquer advisory novo falha o CI;
- npm passou em H1.15 para baseline estrito de 0 vulnerabilidades; qualquer finding novo falha o CI;
- TypeScript começou com teto de 132 erros / 55 ficheiros; qualquer melhoria tem de baixar o baseline no mesmo PR. H1.4 reduziu-o para 123/51, H1.5 para 101/51, H1.6 para 88/44, H1.7 para 66/27, H1.8 para 53/21, H1.9 para 36/10, H1.10 para 25/4, H1.11 para 22/2, H1.12 para 16/1 e H1.13 para o teto final de 0 erros / 0 ficheiros;
- contrato detalhado em `docs/qa/H1_BASELINE.md`.

### H1.4 — Primeiro paydown TypeScript — validada na CI #730 / PR #208

Primeiro lote de redução mensurável da dívida TypeScript:

- removidos quatro componentes UI sem consumidores runtime: `ErrorBoundary.tsx`, `ui/chart.tsx`, `ui/input-otp.tsx` e `ui/command.tsx`;
- dois componentes removidos ainda referiam `cmdk` e `input-otp`, dependências já ausentes do projeto;
- `tsc --noEmit` passou de 132 erros / 55 ficheiros para 123 erros / 51 ficheiros;
- `qa/baselines/typescript.json` foi reduzido para `123 / 51`, impedindo regressão acima do novo patamar;
- CI #730 totalmente verde, incluindo dependency ratchets, build, suite Laravel, guard rail legacy e PostgreSQL concurrency;
- sem migrations, sem alterações de dados e sem alteração funcional de negócio.

### H1.5 — Paydown TypeScript de Comunicação — validada na CI #738 / PR #212

Segundo lote mensurável de redução da dívida TypeScript, focado no contrato de canais já consumido pelo módulo Comunicação:

- declarado globalmente `Channel = 'email' | 'sms' | 'push' | 'interno' | 'alert_app'` em `resources/js/types/global.d.ts`;
- removida a maior concentração atual de diagnósticos TS2304 sem alterar runtime, fluxos de negócio, dados, migrations ou dependências;
- `tsc --noEmit` passou de 123 erros / 51 ficheiros para 101 erros / 51 ficheiros, redução de 22 erros;
- `qa/baselines/typescript.json` foi reduzido para `101 / 51`, tornando a melhoria irreversível pelo ratchet sem revisão explícita;
- `docs/qa/H1_BASELINE.md` atualizado com a evolução do baseline;
- CI #738 totalmente verde sobre o head com o novo teto.

### H1.6 — Dead code TypeScript guiado por concentração — validada na CI #756 / PR #213

Terceiro lote mensurável, escolhido após medir os 101 diagnósticos restantes por ficheiro e código:

- `scripts/qa/typecheck-ratchet.mjs` passou a mostrar no log do CI os ficheiros e códigos TypeScript com maior concentração, mantendo o mesmo comportamento de gate;
- removido `resources/js/components/sports/tabs/index.ts`, barrel legacy sem consumidores que ainda exportava sete tabs já fisicamente removidas;
- removidos seis componentes UI sem consumidores runtime: `carousel.tsx`, `drawer.tsx`, `form.tsx`, `resizable.tsx`, `sonner.tsx` e `sidebar.tsx`;
- estes componentes mantinham referências a dependências ou hooks já ausentes (`embla-carousel-react`, `vaul`, `react-hook-form`, `react-resizable-panels`, `next-themes`, `@/hooks/use-mobile`), pelo que reinstalar packages apenas para os manter seria reintroduzir dívida;
- `tsc --noEmit` passou de 101 erros / 51 ficheiros para 88 erros / 44 ficheiros;
- `qa/baselines/typescript.json` foi reduzido para `88 / 44` no mesmo lote;
- sem alteração de runtime funcional, migrations ou dados; build e PostgreSQL concurrency foram validados durante a medição, ficando a CI final limpa da PR como gate antes do merge.

### H1.7 — Normalização do contrato Inertia PageProps — validada na CI #760 / PR #214

Quarto lote mensurável, dirigido ao maior padrão transversal remanescente (`TS2344`):

- o helper `PageProps<T>` deixou de exigir que todas as interfaces de página declarem uma index signature artificial, mantendo `Record<string, unknown>` apenas no contrato efetivo entregue ao `usePage`;
- seis `usePage` locais com interfaces próprias passaram a declarar explicitamente a compatibilidade com o contrato Inertia sem alterar props, dados ou comportamento runtime;
- foram eliminados os 22 diagnósticos `TS2344` medidos na H1.6;
- `tsc --noEmit` passou de 88 erros / 44 ficheiros para 66 erros / 27 ficheiros;
- `qa/baselines/typescript.json` foi reduzido para `66 / 27` no mesmo lote;
- CI #760 verde no código: Composer/npm ratchets, TypeScript 66/27, build Vite, 1764 testes / 9860 assertions, legacy members guard e PostgreSQL concurrency.

### H1.8 — Normalização de reload Inertia e compatibilidade ES2020 — validada na CI #769 / PR #215

Quinto lote mensurável, focado em padrões transversais de baixo risco e sem tocar no fluxo bancário crítico:

- removidas opções redundantes `preserveState` / `preserveScroll` dos `router.reload()`, comportamento já implícito pelo Inertia;
- duas utilizações de `replaceAll('_', ' ')` foram substituídas por `split('_').join(' ')`, semanticamente equivalentes e compatíveis com o target TypeScript atual;
- corrigida apenas a inferência de tipo de `badgeVariant` em Comunicação e do estado `MemberTab` em Membros;
- `resources/js/Pages/Financeiro/BancoTab.tsx` ficou explicitamente fora do lote e mantém os mesmos 16 diagnósticos;
- `tsc --noEmit` passou de 66 erros / 27 ficheiros para 53 erros / 21 ficheiros;
- `qa/baselines/typescript.json` foi reduzido para `53 / 21` no mesmo lote;
- CI #769 integral verde: Composer/npm ratchets, TypeScript 53/21, build Vite, PHPUnit, legacy members read guard e PostgreSQL concurrency.

### H1.9 — Alinhamento de contratos TypeScript por domínio — validada na CI #790 / PR #216

Sexto lote mensurável, focado em contratos locais e partilhados de baixo risco, sem alterar regras de negócio ou o fluxo bancário crítico:

- alinhados tipos opcionais e payloads já existentes em Eventos, Desportivo, Loja, Marketing, Perfil e Portal;
- normalizado `tempo_oficial` para string no adapter de resultados de competição, preservando o contrato consumido pelo frontend;
- explicitadas propriedades já consumidas (`attendanceRate`, `epoca_id`, `ordem`) e estados literais sem alterar runtime;
- `resources/js/Pages/Financeiro/BancoTab.tsx` permaneceu totalmente fora do lote e mantém 16 diagnósticos;
- `tsc --noEmit` passou de 53 erros / 21 ficheiros para 36 erros / 10 ficheiros;
- o código foi validado na CI #790 com build Vite, 1764 testes / 9860 assertions, legacy members read guard e PostgreSQL concurrency verdes;
- `qa/baselines/typescript.json` é apertado para `36 / 10` no fecho da PR para tornar a melhoria irreversível pelo ratchet.

### H1.10 — Fecho dos residuais TypeScript de baixo risco — PR #217

Sétimo lote mensurável, limitado a correções de contrato/tipagem sem tocar nos fluxos financeiros críticos de Banco e Faturas:

- `Configuracoes/Index.tsx` deixou de enviar props obsoletas ao workspace Desportivo já desacoplado, declarou `cor` já consumida no contrato de configuração e removeu uma chamada `defaults` não suportada pelo `InertiaFormProps` instalado;
- o calendário de treinos passou a aceitar o contrato mínimo que realmente consome, sem exigir um `Training` completo;
- dois imports diretos para o módulo inexistente `@/lib/types` passaram a usar o contrato partilhado `@/types`;
- o fallback de observações médicas passou a preservar apenas strings em caso de parse inválido;
- o fallback de carregamento dos gráficos financeiros usa `globalThis.setTimeout/clearTimeout`, evitando apenas o estreitamento incorreto de `window` para `never`;
- `tsc --noEmit` passou de 36 erros / 10 ficheiros para 25 erros / 4 ficheiros;
- permanecem 16 erros em `Financeiro/BancoTab.tsx`, 6 em `Financeiro/FaturasTab.tsx`, 1 em `Financeiro/request.ts` e 2 em `Portal/Communications.tsx`;
- os dois erros do Portal são funções realmente ausentes (`setSelectedCategory` e `openItem`) e ficam para validação funcional, não para uma correção cega de tipagem;
- sem migrations, sem alterações de dados e sem alteração intencional das regras de negócio.

### H1.11 — Portal communications + request transport — PR #218

Oitavo lote mensurável, fechando os últimos residuais fora dos dois grandes fluxos financeiros:

- `Portal/Communications.tsx` ganhou estado real de categoria, lista de comunicações recentes filtrável e abertura funcional de cada item;
- ao abrir um item não lido, o Portal usa o endpoint canónico `portal.communications.read` e só depois segue para o link associado ou para o detalhe da caixa de entrada;
- `Financeiro/request.ts` passou a construir o `BodyInit` com o type guard de `FormData` aplicado diretamente, preservando exatamente o transporte existente;
- diagnóstico completo `tsc --noEmit` passou de 25 erros / 4 ficheiros para 22 erros / 2 ficheiros;
- permanecem exclusivamente 16 erros em `Financeiro/BancoTab.tsx` e 6 em `Financeiro/FaturasTab.tsx`;
- sem migrations, sem alterações de dados e sem alteração das regras financeiras.

### H1.12 — Fecho TypeScript de Faturas — PR #219

Nono lote mensurável, focado exclusivamente no fluxo financeiro de Faturas e mantendo Banco fora do lote:

- três chamadas locais ao helper antigo `getAxiosJsonConfig` passaram a usar o helper financeiro canónico `getFinanceiroAxiosJsonConfig`, já importado e utilizado pelo módulo;
- os dois payloads de persistência manual usam `formData.user_id` depois do guard explícito que impede gravação sem utilizador;
- ao editar uma fatura histórica sem titular, o formulário normaliza `user_id` nulo para vazio e mantém o mesmo bloqueio antes de qualquer persistência;
- `tsc --noEmit` passou de 22 erros / 2 ficheiros para 16 erros / 1 ficheiro;
- `Financeiro/FaturasTab.tsx` ficou sem diagnósticos; permanecem apenas os 16 de `Financeiro/BancoTab.tsx`, reservado ao lote financeiro final;
- CI #817 validou o código com build Vite, 1764 testes / 9860 assertions, legacy-read guard e PostgreSQL concurrency verdes;
- sem migrations, sem alterações de dados, sem novos endpoints e sem alteração das regras financeiras.

### H1.13 — Fecho TypeScript de Banco — PR #220

Décimo e último lote mensurável do paydown TypeScript H1, isolado no fluxo bancário crítico:

- `BancoTab.tsx` estreitou o helper local `buildRouteUrl` ao contrato realmente usado (`string | number`), evitando um tipo de parâmetros mais largo do que o Ziggy consumido neste fluxo;
- `getCentroCustoName` passou a aceitar explicitamente `null`, alinhando o contrato com `centro_custo_id` dos payloads financeiros;
- foi removida uma opção `preserveScroll` já não aceite pelo contrato atual de `router.reload`, sem alterar a lista de props recarregadas;
- `LancamentoFinanceiro.origem_tipo` passou a reconhecer `movement`, valor real já tratado pelo runtime e pelos fluxos canónicos de movimentos;
- o diálogo de reconciliação partilha o mesmo contrato estreito de `buildRouteUrl`;
- diagnóstico dedicado confirmou `BancoTab.tsx` com 0 erros; a CI #829 confirmou globalmente `tsc --noEmit` com 0 erros / 0 ficheiros e a CI #833 repetiu a validação já com o baseline permanente fixado em 0/0;
- CI #829 validou build Vite, 1764 testes / 9860 assertions, legacy-read guard e PostgreSQL concurrency verdes;
- sem migrations, sem alterações de dados, sem novos endpoints e sem alteração das invariantes de reconciliação, alocação ou pagamento.

Pendências H1 separadas:

1. R2 operacional externo: criar/rotacionar para `Object Read & Write` limitado ao bucket de backup, ativar/verificar Bucket Lock, repetir probe + backup + restore e revogar a credencial Admin antiga;
2. a matriz frontend base e autenticada está fechada em H1.17/H1.18; a cobertura deve agora crescer dentro dos workstreams funcionais, incluindo perfis não-admin, Portal, workspaces/tabs, tablet e operações críticas.

---

### H1.14 — Upgrade para Laravel 13 suportado — PR #222

Objetivo: eliminar a dívida de segurança residual do Laravel 11 sem alterar contratos funcionais nem introduzir mudanças silenciosas de identificadores.

Implementado:

- `laravel/framework` 11 → 13, mantendo PHP 8.3;
- `inertiajs/inertia-laravel` atualizado para a linha 2.x compatível com Laravel 13, mantendo o protocolo/client Inertia atual;
- `laravel/sanctum`, `laravel/tinker`, `laravel/breeze`, `nunomaduro/collision` e PHPUnit atualizados para versões compatíveis;
- os 186 modelos que usavam `HasUuids` passam a usar `HasVersion4Uuids` através de alias local, preservando explicitamente a geração UUIDv4 apesar da mudança de default do framework;
- 12 testes legacy `@test` migrados para atributos `#[Test]` compatíveis com PHPUnit 12;
- regression test permanente garante que novos IDs continuam UUIDv4;
- removido o `post-update-cmd` órfão de `laravel-assets`; package discovery continua validado por `post-autoload-dump` e pela instalação limpa;
- ratchet Composer apertado de 3 advisories residuais para 0 advisories.

Matriz materializada e validada:

- Laravel 13.29.0;
- Inertia Laravel 2.0.25;
- Sanctum 4.3.3;
- Tinker 3.0.2;
- Breeze 2.4.2;
- Collision 8.9.5;
- PHPUnit 12.5.33;
- Composer audit: 0 advisories;
- instalação Composer limpa, Vite build e suite Laravel executados no estado final transformado;
- sem migrations, sem alterações de dados e sem alterações de regras de negócio.

A PR #222 é o gate canónico de integração, incluindo CI transversal e PostgreSQL antes de merge/deploy.

### H1.15 — Fecho npm `xlsx` security debt — PR #223

Objetivo: remover a última vulnerabilidade npm residual sem degradar os importadores de folhas de cálculo de Membros e Financeiro.

Implementado:

- `xlsx` 0.18.5 do npm registry substituído pela release oficial SheetJS CE 0.20.3 vendorizada em `vendor/xlsx-0.20.3.tgz`;
- `package.json` referencia o artefacto local por `file:`, pelo que `npm ci` e o deploy deixam de depender do CDN;
- SHA-256 versionado: `8dc73fc3b00203e72d176e85b50938627c7b086e607c682e8d3c22c02bb99fe8`;
- contrato permanente valida os entrypoints `xlsx` e `xlsx/xlsx.mjs`, checksum e versão runtime;
- round-trips validados para XLSX, XLS, ODS e CSV e leitura HTML preservada para extratos bancários;
- npm audit passou de 1 high residual para 0 vulnerabilidades e o ratchet foi apertado para zero, sem exceções por package;
- TypeScript mantém 0/0 e o build Vite continua verde.

Sem migrations, sem alterações de dados e sem alteração das regras de importação, reconciliação ou negócio.

### H1.16 — R2 least-privilege hardening — PR #224

Preparação técnica integrada e deployada na Oracle VM:

- `scripts/ops/dr/probe-r2-access.sh` prova `list/write/read/delete` com objeto efémero e confirma a eliminação final;
- o workflow de ativação DR bloqueia backup/restore se o probe da credencial falhar;
- `scripts/ops/dr/check-r2-bucket-lock.sh` verifica o control plane Cloudflare em modo read-only, separado das credenciais S3 do data plane;
- os prefixos reais ficam explícitos: `clubos-prod/daily/`, `clubos-prod/weekly/` e `clubos-prod/monthly/`;
- a configuração documentada exige credencial `Object Read & Write` limitada ao bucket de backup e locks compatíveis com as retenções 7d/28d/370d;
- PR #224 merged em `55989937458271b0348c5cd7818c6c83acb171f1`; CI #870 verde com deploy e audits produtivos.

A parte de código está concluída. Continua pendente, fora do repositório, executar a rotação real na conta Cloudflare, configurar/verificar os Bucket Locks, repetir probe + backup + restore e revogar a credencial Admin antiga.

### H1.17 — Frontend QA matrix — PR #225

Baseline transversal implementado como gate real de CI:

- ESLint sobre `resources/js` com `no-debugger`, `no-unreachable` e `react-hooks/rules-of-hooks` bloqueantes;
- Vitest + jsdom + Testing Library + user-event + jest-dom para unit/component tests;
- baseline inicial cobre `InputError` e `Checkbox` por comportamento/interação, sem snapshots;
- Playwright executa Chromium, Firefox e WebKit em desktop, mais Pixel 7/Chromium e iPhone 14/WebKit;
- axe-core bloqueia findings `serious`/`critical` WCAG A/AA no `/login`;
- contrato E2E também impede overflow horizontal no login em toda a matriz;
- `frontend-browser-qa` é job separado e o deploy produtivo passa a depender de `validate`, browser QA e PostgreSQL concurrency;
- a introdução do lint encontrou e corrigiu um contrato real de Rules of Hooks em `useResource`, sem consumidores ativos nem alteração de endpoints/dados;
- CI técnica #875 validou Composer 0, npm 0, SheetJS contract, TypeScript 0/0, lint, Vitest, build, suite Laravel, legacy guard, browser QA e PostgreSQL concurrency.

Sem migrations, sem alterações de dados e sem alteração intencional da UI. O baseline fecha a lacuna estrutural de tooling; a cobertura funcional deve crescer por risco dentro de Dashboard, Portal, Membros, Financeiro, Desportivo, Eventos e Website.

### H1.18 — QA autenticada e navegação base — integrada via PR #228

Expansão do mesmo gate Playwright, sem pipeline paralelo:

- seeder E2E determinístico e protegido por `APP_ENV=testing`, com cinco utilizadores administrativos isolados, um por projeto Playwright;
- rota protegida, intended redirect, login válido, credenciais inválidas, logout e recuperação de password exercitados em sessão Laravel real;
- Dashboard autenticado validado para overflow horizontal e axe WCAG A/AA;
- menu autenticado exercitado para Membros, Desportivo, Eventos, Financeiro e Configurações em Chromium/Firefox/WebKit desktop e Pixel 7/iPhone 14;
- contraste do token primário/sidebar corrigido para `#0066CC` sem silenciar a regra axe;
- CI #900 validou a sincronização com a PR #227 e CI #901 repetiu todos os gates na PR não-draft de integração;
- PR #228 merged em `34ad7cb1b59c79b946584aa6fd58c908b8fd4154`.

A H1.18 fecha a lacuna de autenticação e navegação core no baseline transversal. Não equivale a QA completa dos módulos: ficam para os workstreams funcionais os perfis não-admin, Portal, workspaces/tabs, tablet e operações críticas.

### H1.19 — Resiliência dos gates Composer e accessibility — integrada em 2026-08-29

Dois problemas de CI foram resolvidos sem reduzir o rigor dos gates:

- PR #233: `composer audit` repete apenas falhas técnicas/relatórios inválidos até 3 tentativas; qualquer relatório válido com advisory continua a falhar imediatamente e uma indisponibilidade persistente continua fail-closed;
- durante H2.3a, o axe/WebKit apanhou o `#nprogress` transitório do Inertia com `role="bar"`; o E2E passou a esperar a remoção desse chrome de navegação antes de auditar o Dashboard estável, sem ignorar `aria-roles` nem qualquer regra WCAG;
- CI #924 validou a correção na PR e CI #925 repetiu-a em `main` antes do deploy.

---

## 6. H2 — Consolidação estrutural

### H2.1 — Boundary canónico de escrita Família/EE — PR #230

Concluído e deployado:

- `FamilyRelationshipService` centraliza associação/remoção de EE e gestão de membros do agregado;
- `familias/familia_user` é o agregado familiar canónico;
- `user_guardian` é a relação explícita EE↔educando;
- uma associação de guardian não inventa família quando não existe e não adivinha quando existem várias;
- quando existe exatamente uma família, a projeção para `familia_user` é feita de forma determinística;
- remover guardianship preserva membership familiar e ajusta apenas o papel quando a família é inequívoca;
- regressões cobrem cenários zero/uma/várias famílias.

PR #230 merged em `deee18a7fadb0288efafd67306471e8b8c849075`; CI #905 verde e CI #906 validou/deployou `main` na Oracle VM.

### H2.2 — Neutralização de `user_relationships` legacy — PR #231

Concluído e em produção:

- `RelacoesMembroController` deixou de ler/escrever `user_relationships` e funciona apenas como tombstone explícito `410 Gone` para clientes antigos;
- as rotas canónicas `membros.familia.*` permanecem a superfície suportada;
- `FamilyLegacyRelationshipAuditor` classifica cobertura dos registos legacy por `user_guardian` e família partilhada;
- comando read-only `members:audit-family-legacy-relationships --json --fail-on-uncovered` mede readiness sem apagar dados;
- relações sem projeção canónica e tipos desconhecidos continuam a bloquear cleanup físico.

PR #231 merged em `ef9ae22b820cdd8eec940f1a618ca01707c98897`. A primeira tentativa de `main` encontrou apenas um timeout transitório no endpoint de advisories do Packagist; a PR #233 endureceu o gate sem o enfraquecer e a CI #921 confirmou novamente deploy integral na Oracle VM.

### H2.3a — Staged cutover dos mirrors JSON Família/EE — PR #232

Concluído e deployado em `main`, mas **não autoriza ainda drop físico**:

- o `FamilyRelationshipService` deixou de sincronizar `users.encarregado_educacao` e `users.educandos`;
- os dois mirrors saíram de `User::$fillable`, impedindo reativação por mass assignment;
- os casts permanecem temporariamente para auditoria/histórico;
- `FamilyJsonMirrorAuditor` mede consumidores runtime, pares declarados, cobertura por `user_guardian`, referências inválidas, auto-referências e readiness;
- comando `members:audit-family-json-mirrors --json --fail-on-finding` é read-only;
- fixtures e testes foram alinhados com a pivot real `user_guardian` e com a ausência intencional de sincronização JSON no serviço canónico;
- o source scan identifica ainda consumidores legacy reais, sobretudo `MembrosController` e o fallback de `resources/js/Pages/Membros/Show.tsx`.

PR #232 merged em `c606daeffadfc07b000d1448293379e4d821e13a`; CI #924 totalmente verde na PR e CI #925 totalmente verde em `main`, incluindo PHP, PostgreSQL, multi-browser/mobile E2E, accessibility e deploy na Oracle VM.

O subpasso seguinte foi a H2.3b, que removeu estas leituras/escritas runtime. O audit de dados produtivos continua obrigatório antes de decidir backfill/cleanup físico; não inferir relações ausentes.

### H2.3b — Cutover runtime dos mirrors JSON Família/EE — PR #235

Concluído e deployado, ainda sem qualquer drop físico:

- `MembrosController::show()` deixou de chamar a reconciliação legacy que podia ler JSON stale e reescrever `user_guardian` ao abrir uma ficha;
- leituras e fallbacks JSON foram removidos do controller e de `Membros/Show.tsx`;
- pedidos antigos que ainda enviam `encarregado_educacao`/`educandos` são tratados como vocabulário DTO e passam por `FamilyRelationshipService`;
- `replaceGuardiansForMember()` e `replaceDependentsForGuardian()` substituem conjuntos de relações de forma canónica, idempotente e sem escrever nos mirrors;
- testes cobrem substituição, deduplicação, idempotência, preservação dos JSON e ficha com dados stale;
- `FamilyJsonMirrorAuditor` passou ao contrato H2.3b e exige zero consumidores runtime.

PR #235 merged em `c8e8a36073b45c5ed49abd7702ec8fd93db83c59`; CI #928 totalmente verde na PR e CI #929 totalmente verde em `main`, incluindo deploy para a Oracle VM.

### H2.3c — Auditorias produtivas Família/EE — concluída

O deploy de `main` passa a recolher, após a release atómica, os relatórios read-only de:

- `members:audit-family-legacy-relationships --json`;
- `members:audit-family-json-mirrors --json`.

Os artifacts são minimizados antes do upload: não incluem identificadores de linhas, utilizadores, snippets ou findings detalhados. O pipeline apenas mede e preserva evidência; não faz backfill nem apaga dados.

PR #236 merged em `1489e01d82e407926edb332b51ae9a248849067b`; CI #930 verde na PR e CI #931 verde em `main`, com deploy completo. Resultados reais de produção:

- `user_relationships`: tabela presente, `0` linhas, `0` uncovered e `0` tipos desconhecidos;
- mirrors JSON: `24` links declarados, `12` pares únicos e `12` pares cobertos por `user_guardian`;
- `0` consumidores runtime, `0` pares uncovered, `0` referências inválidas e `0` self-references;
- ambos os relatórios devolveram `ready_for_physical_cleanup=true`.

Não foi necessário backfill: toda a informação histórica relevante já estava coberta pela representação canónica.

### H2.3d — Contract físico final Família/EE

Com o gate produtivo limpo, o contract final:

- remove por migration `user_relationships`, `users.encarregado_educacao` e `users.educandos`;
- remove casts mortos, `UserRelationship`, `RelacoesMembroController`, rotas tombstone e relações Eloquent legacy;
- retira a última leitura tolerante de `user_relationships` no alerta de menores e do mapa de modelo de Pessoas;
- aposenta os dois auditors de transição e substitui-os por `members:audit-family-final-schema`;
- mantém `user_guardian`, `familias` e `familia_user` como estruturas obrigatórias;
- acrescenta testes de ausência física, rotas canónicas e gate pós-deploy sem dados de linha.

PR #237 merged em `d7701cbe05c62b994643c6c91cf859fc199787a2`; CI #933 totalmente verde na PR e CI #934 totalmente verde em `main`, incluindo PostgreSQL, browser QA e deploy para a Oracle VM. O artifact produtivo `family-final-schema-d7701cbe05c62b994643c6c91cf859fc199787a2` confirmou:

- `3/3` estruturas canónicas presentes (`user_guardian`, `familias`, `familia_user`);
- `0` estruturas legacy presentes;
- `ready=true` e auditoria read-only.

A frente estrutural Família/EE fica encerrada. Alterações futuras nesta área devem preservar estas três estruturas canónicas e tratar apenas evolução funcional/UX, sem reintroduzir mirrors ou relações paralelas.

### H2.4a — Readiness produtiva do stock por variante — concluída

Antes de alterar o ledger ou fazer backfill, `inventory:audit-variant-stock-readiness` recolhe apenas métricas agregadas e read-only sobre:

- variantes ativas, snapshots físicos/reservados e estados inválidos;
- diferença diagnóstica entre o snapshot agregado de `products` e a soma de `product_variants`;
- encomendas históricas com variante e correspondência exata, ausente, duplicada ou com quantidade divergente face às saídas `store_order_item`;
- referências produto↔variante incoerentes e presença/ausência de dimensão de variante em `stock_movements`;
- fronteiras conhecidas de escrita direta no catálogo e na baixa de venda.

O deploy arquiva `variant-stock-production-readiness-*` sem IDs de linhas/utilizadores, sem findings detalhados e sem executar backfill ou alteração de schema. Os resultados produtivos determinam se H2.4b pode estender o ledger de forma determinística ou se exige reconciliação prévia.

PR #239 merged em `6972a7aa9e859afe0764c2242b143aa83d110b84`; CI #938 totalmente verde na PR e CI #939 totalmente verde em `main`, incluindo deploy na Oracle VM. O artifact `variant-stock-production-readiness-6972a7aa9e859afe0764c2242b143aa83d110b84` confirmou em produção:

- `0` variantes, `0` snapshots não-zero/inválidos e `0` produtos com variantes;
- `0` encomendas históricas com variante e, portanto, nenhum exit por reconciliar ou atribuir;
- schema fonte integralmente presente, dimensão `product_variant_id` ainda ausente de `stock_movements` e `ready_for_design=true`;
- `2` fronteiras conhecidas de escrita direta: baixa na venda e edição manual no catálogo.

Não é necessário backfill. H2.4b pode introduzir a dimensão nullable de variante no ledger e migrar as duas fronteiras de escrita com testes de idempotência/concorrência, sem transformação histórica de dados.

### H2.4b — Ledger canónico com dimensão de variante — concluída

O contract H2.4b:

- acrescenta `stock_movements.product_variant_id` nullable, com FK restritiva e índice cronológico;
- faz cada movimento de variante atualizar atomicamente o snapshot agregado do produto e o snapshot da variante;
- preserva variantes pré-ledger através de movimentos de abertura neutros para o agregado, evitando dupla contagem;
- encaminha baixas da Loja e ajustes manuais do catálogo pelo `StockLedgerService`, com idempotência e locks;
- deriva o stock agregado pela soma das variantes quando estas existem e torna esse valor read-only no formulário;
- deixa de apagar variantes com histórico: variantes omitidas são zeradas pelo ledger e desativadas;
- transforma a antiga exceção estática de escrita de variante num erro acionável e reforça o gate produtivo para exigir a coluna e zero writers diretos.

Como a auditoria H2.4a confirmou zero variantes em produção, a migration não necessitou de backfill nem alterou movimentos históricos.

PR #241 merged em `f8ce467a51c6d605fc3fb62f0fc64585614e1106`; CI #944 totalmente verde na PR e CI #945 totalmente verde em `main`, incluindo PostgreSQL, browser QA e deploy para a Oracle VM. O artifact produtivo `variant-stock-production-readiness-f8ce467a51c6d605fc3fb62f0fc64585614e1106` confirmou:

- `stock_movements.product_variant_id` presente e schema fonte integralmente detetado;
- `0` writers diretos conhecidos de stock de variante;
- `0` variantes, `0` snapshots inválidos, `0` mismatches agregados e `0` movimentos históricos por reconciliar;
- `ready_for_design=true`, com auditoria read-only e sem backfill.

A frente estrutural de stock por variante fica encerrada. Novas mutações de `product_variants.stock` ou `stock_reservado` devem passar pelo `StockLedgerService` e preservar, na mesma transação, os snapshots do produto e da variante.

### H2.5a — Contract topológico das rotas web — concluída

Antes de extrair novas áreas de `routes/web.php`, o contract H2.5a:

- inventaria a assinatura runtime das rotas web, incluindo método, URI, domínio, nome, action, middleware, constraints, ordem e fallback;
- fixa essa assinatura num hash versionado e bloqueia drift não revisto na CI;
- mede duplicados por método+URI e nomes repetidos sem os corrigir silenciosamente nesta fase;
- inventaria os 18 ficheiros modulares existentes e as três superfícies atuais de registo (`routes/web.php`, `AppServiceProvider` e `bootstrap/app.php`);
- identifica redirects de compatibilidade e consumidores ainda ativos no backend/frontend antes de qualquer aposentação;
- arquiva o relatório completo como artifact da CI, sem alterar URLs, nomes, middleware, ordem ou comportamento.

O baseline estático atual tem `752` linhas, `325` declarações diretas e `51` imports de controllers em `routes/web.php`, além de `23` redirects. A captura runtime fixa `517` rotas web, `491` nomes efetivos e o hash `8bbfac80f53e31147b1b0cc4715540b67370b08011e4a45a91eba704db787c5b`. O fallback público `public.custom-page` é único e ocupa a posição `507`; dez rotas registadas por providers surgem depois dele, pelo que o contract preserva a ordem real e não assume que o fallback é fisicamente o último.

A auditoria não encontrou colisões método+URI no router efetivo, mas sinalizou três candidatos literais no source para classificação antes da extração. Entre eles, as duas declarações `GET /loja` mostram que `store.front.index` é sobrescrito por `loja.index` no lookup nominal; não existe autorização para apagar ou recriar esse alias silenciosamente. Permanecem também três consumidores frontend de redirects legacy (`/marketing` e `/settings`) em `resources/js/Layouts/Spark/AppLayout.tsx`, que devem migrar para os destinos canónicos antes de qualquer aposentação.

PR #243 merged em `358667428714cf8d293c87469a558763e237a531`; CI #950 totalmente verde na PR e CI #951 totalmente verde em `main`, incluindo PostgreSQL, browser QA e deploy para a Oracle VM. O artifact `web-route-topology-358667428714cf8d293c87469a558763e237a531` confirma o mesmo hash e as mesmas contagens após o merge. H2.5a fica encerrada como auditoria read-only: nenhuma rota, URL, middleware ou ordem foi alterada.

### H2.5b — Primeira extração modular de rotas — concluída

O primeiro lote controlado:

- extrai os 22 redirects ingleses de compatibilidade para `routes/web_compatibility.php`, mantendo o `require` na posição original;
- preserva o redirect autenticado `/portal/loja` junto das rotas do Portal, totalizando os mesmos 23 redirects;
- migra os três consumidores first-party de `/marketing` e `/settings` no `Spark/AppLayout` para `/campanhas-marketing` e `/configuracoes`;
- bloqueia em CI qualquer novo consumidor first-party desses redirects;
- classifica os três candidatos literais: `GET /` corresponde a cinco rotas distintas sob prefixes; `GET /loja` e `PUT /configuracoes/clube` são aliases declarados duas vezes, com apenas o último nome resolvido pelo router;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, a ordem, middleware, constraints e fallback.

Nenhum redirect ou alias é aposentado neste lote. A compatibilidade externa permanece disponível enquanto a modularização elimina dependências internas.

PR #245 merged em `3940b30138d823b843d0410bf982cd1791f32150`; CI #954 totalmente verde na PR e CI #955 totalmente verde em `main`, incluindo PostgreSQL, browser QA e deploy para a Oracle VM. O artifact `web-route-topology-3940b30138d823b843d0410bf982cd1791f32150` confirmou em produção de CI: hash H2.5a inalterado, `517` rotas, `491` nomes, `19/19` ficheiros modulares carregados, `23` redirects preservados, `0` consumidores first-party e `3/3` candidatos classificados. `routes/web.php` desceu para `729` linhas e `303` declarações diretas sem alterar comportamento runtime.

### H2.5c — Portal modular e aliases shadowed — concluída

O segundo lote controlado:

- confirma consumo zero de `store.front.index` e `configuracoes.club.update` e remove apenas as duas declarações sobrescritas, preservando `loja.index` e `configuracoes.clube.update` no lookup efetivo;
- extrai Portal, Loja autenticada e Família para `routes/web_portal.php`, carregado na posição original dentro do grupo `auth` + `verified`;
- transforma os dois aliases retirados num inventário permanente e bloqueia em CI qualquer nova referência first-party;
- reduz os candidatos literais para o único caso prefix-scoped `GET /`, já classificado, mantendo os 23 redirects de compatibilidade ativos;
- conserva como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, ordem, middleware, constraints e fallback.

PR #247 merged em `3536f70d31d27f0d512d5293f03b7c33e5f575e4`; CI #958 totalmente verde na PR e CI #959 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-3536f70d31d27f0d512d5293f03b7c33e5f575e4` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `20/20` ficheiros modulares carregados, `23` redirects preservados, `0` referências first-party aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `662` linhas, `271` declarações diretas e `41` imports de controllers sem alterar comportamento runtime.

### H2.5d — Configurações modulares — concluída

O terceiro lote controlado:

- extrai as 68 rotas da fronteira coesa de Configurações para `routes/web_settings.php`;
- mantém o grupo `module.access:configuracoes` e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separada a segunda fronteira financeira e as rotas desportivas gerais;
- reforça a CI para exigir `21/21` ficheiros modulares carregados e testa a origem dedicada das rotas de Configurações;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #249 merged em `5eb015e7e87e61819d7db5917c858aa840176a19`; CI #962 totalmente verde na PR e CI #963 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-5eb015e7e87e61819d7db5917c858aa840176a19` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `21/21` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `550` linhas, `203` declarações diretas e `39` imports de controllers sem alterar comportamento runtime.

### H2.5e — Website administrativo modular — concluída

O quarto lote controlado:

- extrai as 16 rotas administrativas sob o prefixo `website` e o redirect autenticado `website-redes` para `routes/web_website.php`;
- mantém o grupo `module.access:website`, as permissões granulares e o carregamento na posição original dentro de `auth` + `verified`;
- conserva as rotas públicas do Website em `routes/web.php` e mantém o redirect legacy ativo;
- reforça a CI para exigir `22/22` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #251 merged em `eeb1f4c5e183fdf139dde3d571b114fba1034c87`; CI #966 totalmente verde na PR e CI #967 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-eeb1f4c5e183fdf139dde3d571b114fba1034c87` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `22/22` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `492` linhas, `186` declarações diretas e `36` imports de controllers sem alterar comportamento runtime.

### H2.5f — Membros administrativos modulares — concluída

O quinto lote controlado:

- extrai o resource administrativo de Membros, a importação e as operações de relações familiares, documentos e envio de acesso para `routes/web_members.php`;
- mantém os gates `module.access:membros`, as permissões granulares e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados o Portal, `member_documents.php` e a fronteira de Eventos imediatamente seguinte;
- reforça a CI para exigir `23/23` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #253 merged em `82e78ed0a49af8fd5c5efee52890ce95458cf6f1`; CI #970 totalmente verde na PR e CI #971 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-82e78ed0a49af8fd5c5efee52890ce95458cf6f1` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `23/23` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `439` linhas, `173` declarações diretas e `32` imports de controllers sem alterar comportamento runtime.

### H2.5g — Eventos administrativos modulares — concluída

O sexto lote controlado:

- extrai o resource administrativo de Eventos e as operações de participantes e estatísticas para `routes/web_events.php`;
- mantém os gates `module.access:eventos`, as permissões granulares e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados o Desportivo, o Portal, `member_documents.php`, as rotas públicas do site e a segunda fronteira financeira;
- reforça a CI para exigir `24/24` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #255 merged em `f0677dae409acef611d6a76dbe7c96b1e87d6fd8`; CI #974 totalmente verde na PR e CI #975 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-f0677dae409acef611d6a76dbe7c96b1e87d6fd8` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `24/24` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `419` linhas, `168` declarações diretas e `31` imports de controllers sem alterar comportamento runtime.

### H2.5h — Desportivo administrativo geral modular — concluída

O sétimo lote controlado:

- extrai as 29 rotas administrativas gerais sob o prefixo `desportivo`, incluindo tabs, épocas, ciclos, treinos, presenças e métricas de Cais, para `routes/web_sports.php`;
- mantém o gate `module.access:desportivo`, as permissões granulares e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados os resources desportivos adicionais, os módulos `desportivo_*` existentes, o Portal, `member_documents.php` e as fronteiras financeiras;
- reforça a CI para exigir `25/25` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa geral;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #257 merged em `7757284cf574e085d821d82902c2286f9a199e4b`; CI #978 totalmente verde na PR e CI #979 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-7757284cf574e085d821d82902c2286f9a199e4b` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `25/25` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `379` linhas, `139` declarações diretas e `30` imports de controllers sem alterar comportamento runtime.

### H2.5i — Núcleo financeiro administrativo modular — concluída

O oitavo lote controlado:

- extrai as 30 rotas contíguas de relatórios, importação de recibos, sugestões/aliases de conciliação, resource principal e operações agrupadas sob `financeiro` para `routes/web_finance.php`;
- mantém os gates `module.access:financeiro`, as permissões granulares, constraints UUID e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados o pedido fiscal anterior, o POST de compatibilidade para apagar, os resources financeiros posteriores e Logística;
- reforça a CI para exigir `26/26` ficheiros modulares carregados e testa a origem dedicada do núcleo financeiro;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #259 merged em `007e6f575ba3ca67a21c7e85f9b75f3e91d474bc`; CI #982 totalmente verde na PR e CI #983 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-007e6f575ba3ca67a21c7e85f9b75f3e91d474bc` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `26/26` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. `routes/web.php` desceu para `263` linhas, `109` declarações diretas e `25` imports de controllers sem alterar comportamento runtime.

### H2.5j — Logística administrativa modular — concluída

O nono lote controlado:

- extrai as 15 rotas administrativas contíguas sob o prefixo `logistica`, incluindo requisições, movimentos de stock, empréstimos e compras a fornecedores, para `routes/web_logistics.php`;
- mantém o gate `module.access:logistica` e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados o POST financeiro de compatibilidade, os resources financeiros posteriores, Loja, Patrocínios e Comunicação;
- reforça a CI para exigir `27/27` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa de Logística;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

PR #261 merged em `a729ea5ec9a7dd38cbac10faa8e4a7174524e146`; CI #986 totalmente verde na PR e CI #987 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-a729ea5ec9a7dd38cbac10faa8e4a7174524e146` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `27/27` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `1/1` candidato literal classificado. O bloco extraído é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `244` linhas, `94` declarações diretas e `24` imports de controllers sem alterar comportamento runtime.

### H2.5k — Loja administrativa modular — concluída

O décimo lote controlado:

- extrai as 9 rotas administrativas de leitura sob o prefixo `admin/loja`, cobrindo dashboard, produtos, encomendas e hero, para `routes/web_store_admin.php`;
- mantém o gate `module.access:loja`, o prefixo nominal `admin.loja.` e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados o POST financeiro de compatibilidade anterior, Patrocínios, Comunicação e os resources financeiros posteriores;
- reforça a CI para exigir `28/28` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa da Loja;
- elimina do monólito o último candidato literal `GET /` prefix-scoped, fazendo o ratchet convergir de `1/1` candidato classificado para `0` candidatos sem alterar o router efetivo;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints e fallback.

A CI inicial #990 bloqueou corretamente no gate topológico porque o ratchet ainda exigia o candidato literal `GET /` que esta extração removeu do monólito. O follow-up atualizou explicitamente o esperado de `1` para `0`, sem alterar o baseline runtime. PR #263 merged em `d4a825ca26e1323aade7d30e497f2c08c49b394f`; CI #992 totalmente verde na PR e CI #993 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-d4a825ca26e1323aade7d30e497f2c08c49b394f` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `28/28` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `229` linhas, `85` declarações diretas e `20` imports de controllers sem alterar comportamento runtime.

### H2.5l — Patrocínios administrativos modulares — concluída

O décimo primeiro lote controlado:

- extrai as 5 declarações administrativas de Patrocínios, cobrindo integrações, retry, fecho/cancelamento e resource CRUD, para `routes/web_sponsorships.php`;
- mantém o gate `module.access:patrocinios` no grupo e no resource e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separadas a Loja anterior, a Comunicação posterior, o POST financeiro de compatibilidade, os resources financeiros posteriores e os redirects externos;
- reforça a CI para exigir `29/29` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa de Patrocínios;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #265 merged em `d295f5d24b248881a84cbcd63081afb73cf8640e`; CI #996 totalmente verde na PR e CI #997 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-d295f5d24b248881a84cbcd63081afb73cf8640e` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `29/29` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `223` linhas, `80` declarações diretas e `19` imports de controllers sem alterar comportamento runtime.

### H2.5m — Comunicação administrativa modular — concluída

O décimo segundo lote controlado:

- extrai as 25 rotas administrativas de Comunicação, cobrindo entrada, campanhas, entregas, templates, segmentos e alertas, para `routes/web_communication.php`;
- mantém o gate `module.access:comunicacao` em cada declaração e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados Patrocínios antes, o resource de Marketing depois, Configurações e os resources administrativos posteriores;
- reforça a CI para exigir `30/30` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa de Comunicação;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #267 merged em `de8256287046bc8db1de2005ff712b47a5426fbd`; CI #1000 totalmente verde na PR e CI #1001 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-de8256287046bc8db1de2005ff712b47a5426fbd` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `30/30` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `188` linhas, `55` declarações diretas e `13` imports de controllers sem alterar comportamento runtime.

### H2.5n — Marketing administrativo modular — concluída

O décimo terceiro lote controlado:

- extrai a declaração source do resource CRUD administrativo de Marketing para `routes/web_marketing.php`;
- mantém o gate `module.access:marketing` e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados Comunicação antes, Configurações depois, os resources desportivos adicionais e o bloco financeiro posterior;
- reforça a CI para exigir `31/31` ficheiros modulares carregados e testa a origem dedicada da fronteira administrativa de Marketing;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #269 merged em `7059250383007c8451a59d056f959fee67ecb7ab`; CI #1004 totalmente verde na PR e CI #1005 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-7059250383007c8451a59d056f959fee67ecb7ab` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `31/31` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. A declaração extraída é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `187` linhas, `54` declarações diretas e `12` imports de controllers sem alterar comportamento runtime.

### H2.5o — Resources desportivos adicionais modulares — concluído

O décimo quarto lote controlado:

- extrai os quatro resources administrativos adicionais de Desportivo (`equipas`, `membros-equipa`, `sessoes-formacao` e `convocatorias`) para `routes/web_sports_resources.php`;
- preserva integralmente o resource parcial de `membros-equipa` e o carregamento na posição original dentro de `auth` + `verified`;
- conserva separados Configurações antes, o bloco financeiro complementar depois e os restantes módulos desportivos já existentes;
- reforça a CI para exigir `32/32` ficheiros modulares carregados e testa a origem dedicada desta fronteira administrativa desportiva;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #271 merged em `c24d1a63d68a98ef0208b7dcd4c64e04444ee9a0`; CI #1008 totalmente verde na PR e CI #1009 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-c24d1a63d68a98ef0208b7dcd4c64e04444ee9a0` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `32/32` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `180` linhas, `50` declarações diretas e `8` imports de controllers sem alterar comportamento runtime.

### H2.5p — Financeiro administrativo complementar modular — concluído

O décimo quinto lote controlado:

- extrai as `36` declarações administrativas complementares de Financeiro — transações, categorias, movimentos, extratos e pedidos fiscais — para `routes/web_finance_complementary.php`;
- preserva o prefixo e gate `financeiro`, todas as permissões fiscais e a posição original dentro de `auth` + `verified`;
- mantém fora deste lote o índice fiscal anterior, o POST financeiro de compatibilidade, o núcleo financeiro já modular e os redirects externos;
- reforça a CI para exigir `33/33` ficheiros modulares carregados e testa explicitamente as cinco fronteiras funcionais do novo módulo;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #273 merged em `87736de584459ef0875d0a7029ffed1097a6ab4b`; CI #1012 totalmente verde na PR e CI #1013 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-87736de584459ef0875d0a7029ffed1097a6ab4b` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `33/33` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído é textualmente equivalente após normalização da indentação e `routes/web.php` desceu para `117` linhas, `14` declarações diretas e `6` imports de controllers sem alterar comportamento runtime.

### H2.5q — Fronteira pública e PWA modular — concluído

O décimo sexto lote controlado:

- extrai as sete declarações públicas iniciais — manifest, favicon, ícones PWA, homepage, páginas públicas e dois formulários — para `routes/web_public.php`;
- preserva integralmente a allowlist e constraint dos ícones, o cache dos assets, a lista de páginas e os dois throttles `5,1`;
- mantém o `PublicSiteController` em `routes/web.php` apenas para o fallback público final, que continua registado na última posição;
- reforça a CI para exigir `34/34` ficheiros modulares carregados e testa explicitamente assets, website, formulários e separação do fallback;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #275 merged em `36f120df03c2b79f547e3e9432b52d959f625347`; CI #1016 totalmente verde na PR e CI #1017 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-36f120df03c2b79f547e3e9432b52d959f625347` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `34/34` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído é textualmente equivalente e `routes/web.php` desceu para `71` linhas, `7` declarações diretas e `5` imports de controllers sem alterar comportamento runtime.

### H2.5r — Perfil autenticado na fronteira de autenticação — concluído

O décimo sétimo lote controlado:

- move as três declarações autenticadas de perfil — edição, atualização e remoção — para o topo de `routes/auth.php`, aproveitando a fronteira de autenticação existente sem criar um módulo artificial;
- preserva `require __DIR__.'/auth.php'` exatamente na posição runtime anterior do grupo de perfil, depois dos redirects de compatibilidade e antes do fallback público;
- retira `ProfileController` do monólito e acrescenta regressão explícita para URI, método, controller/action e middleware `auth` das três rotas;
- mantém o dashboard autenticado, o índice fiscal anterior, o POST financeiro de compatibilidade e o fallback público final em `routes/web.php` para lotes separados;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 34 ficheiros modulares inventariados, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #277 merged em `47eb0f44255ddcff4e803134cb7dbc0f9b698139`; CI #1020 totalmente verde na PR e CI #1021 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-47eb0f44255ddcff4e803134cb7dbc0f9b698139` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `34/34` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. `routes/web.php` desceu para `64` linhas, `4` declarações diretas e `4` imports de controllers sem alterar comportamento runtime.

### H2.5s — Dashboard autenticado modular — concluído

O décimo oitavo lote controlado:

- extrai a declaração `GET /dashboard` para `routes/web_dashboard.php`, carregado exatamente no início do grupo `auth` + `verified` onde a rota já estava registada;
- mantém o despacho atleta/encarregado versus administração dentro de `DashboardController`, sem introduzir o gate incompatível `module.access:inicio`;
- retira `DashboardController` do monólito e adiciona regressão source/runtime para URI, método, action e middleware `auth` + `verified`;
- reforça a CI para exigir `35/35` ficheiros modulares carregados;
- mantém o índice fiscal anterior, o POST financeiro de compatibilidade e o fallback público final em `routes/web.php` para lotes separados;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #279 merged em `1e4403f9b146f5f44744d70633bb7a3b17238312`; CI #1024 totalmente verde na PR e CI #1025 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-1e4403f9b146f5f44744d70633bb7a3b17238312` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `35/35` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído preserva a posição runtime e `routes/web.php` desceu para `59` linhas, `3` declarações diretas e `3` imports de controllers sem alterar comportamento.

### H2.5t — Índice anterior de pedidos fiscais modular — concluído

O décimo nono lote controlado:

- extrai a declaração `GET financeiro/fiscal-document-requests` para `routes/web_finance_fiscal_request_index.php`, carregado exatamente entre Portal e Membros dentro do grupo `auth` + `verified`;
- preserva `FiscalDocumentRequestController@index`, o gate `module.access:financeiro` e a permissão `permission.access:financeiro.dashboard,view`;
- mantém deliberadamente separado o índice anterior das operações fiscais já existentes em `routes/web_finance_complementary.php`, sem alterar a sua posição runtime;
- retira `FiscalDocumentRequestController` do monólito e adiciona regressão source/runtime para URI, método, action e middleware completos;
- reforça a CI para exigir `36/36` ficheiros modulares carregados;
- mantém o POST financeiro de compatibilidade e o fallback público final em `routes/web.php` para lotes separados;
- mantém como condição de aceitação o hash H2.5a, as 517 rotas, os 491 nomes, os 23 redirects, ordem, middleware, constraints, fallback, zero referências aos aliases retirados e zero candidatos literais.

PR #281 merged em `f4da7ca5f82d66ee622e97a88a0a03225fd7d734`; CI #1028 totalmente verde na PR e CI #1029 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy. O artifact `web-route-topology-f4da7ca5f82d66ee622e97a88a0a03225fd7d734` confirmou: hash H2.5a inalterado, `517` rotas, `491` nomes, `36/36` ficheiros modulares carregados, `23` redirects preservados, `0` referências aos aliases retirados e `0` candidatos literais. O bloco extraído preserva a posição runtime e `routes/web.php` desceu para `56` linhas, `2` declarações diretas e `2` imports de controllers sem alterar comportamento.

### H2.5u — POST financeiro de compatibilidade modular — concluído

O vigésimo lote controlado isolou `POST financeiro/{financeiro}/apagar` em `routes/compat/web_finance_delete.php`, mantendo-o na posição runtime original dentro de `auth` + `verified`. O método, action, nome `financeiro.destroy.post`, gates de módulo/permissão e precedência foram preservados. `FinanceiroController` deixou de ser importado pelo compositor principal e o contract topológico continuou a exigir 517 rotas, 491 nomes, 36/36 módulos, 23 redirects, zero consumidores legacy e zero drift.

PR #283 merged em `0c55aa2425ac5b7f103b4d221bd78f0e34016560`; CI #1033 totalmente verde na PR e CI #1034 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy e audits produtivos. `routes/web.php` desceu para `54` linhas, `1` declaração `Route` executável e `0` imports de controllers.

### H2.5v — Fallback público isolado e fecho da modularização — concluído

O último lote moveu o fallback executável para `routes/public/web_fallback.php`, continuando a carregá-lo depois dos redirects de compatibilidade e de `auth.php`. O breadcrumb source-only H2.5a permanece em `routes/web.php` para o contract estático, mas não cria uma segunda declaração runtime. A topologia, o nome `public.custom-page`, a action, a ordem e o comportamento de route cache foram preservados.

PR #284 merged em `48382ba0b715e908834897966e71872f2e3f9b61`; CI #1039 totalmente verde na PR e CI #1040 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy e audits produtivos. H2.5 ficou fechado com `routes/web.php` em `52` linhas, `0` imports de controllers, apenas o grupo `Route::middleware` no compositor, 517 rotas, 491 nomes, 36/36 módulos, 23 redirects e zero drift.

---

## 7. H3 — Fecho Desportivo ponta a ponta

### H3a — Contract e data spine canónicos — concluído

O contract `docs/modules/desportivo_end_to_end_contract.md` fixou as workspaces, a cadeia `Planeamento → Treino → Cais → Live → Presenças → Competições → Resultados → Portal → Análise/Reporting`, as tabelas canónicas e as fontes legacy proibidas. Os testes prendem o contract às rotas e actions reais, protegidas por autenticação, verificação, módulo e permissões.

PR #285 merged em `f06b53922905bea4234b28c89a02a59caca3ff49`; CI #1042 verde na PR e CI #1043 verde em `main`, com deploy produtivo concluído.

### H3b — Planeamento → Treino — concluído

O contract test prova que uma sessão criada a partir de uma versão de plano copia as séries para `training_series`, regista a versão aplicada e mantém o snapshot imutável quando o plano recebe nova revisão. Não foram introduzidas migrations, novas fontes de verdade ou dual writes.

PR #286 merged em `f038b07446495e37ae2bc032ef8cd29097d7e7c7`; CI #1044 verde na PR e CI #1045 verde em `main`, com deploy produtivo concluído.

### H3c — Treino → Cais → Presenças — concluído

O novo contract test prova que a preparação da sessão, a leitura no Cais e a alteração de presença reutilizam exatamente o mesmo registo `training_athletes`; `atrasado` mantém `presente=true` e não é criada uma segunda fonte de attendance. Os três failures da primeira CI #1046 eram testes antigos dependentes da data civil na viragem de mês/época e foram tornados determinísticos sem alteração de produção.

PR #287 merged em `5549b05765d193e34a9401ae88eac17ea8a050b3`; CI #1047 totalmente verde na PR e CI #1048 totalmente verde em `main`, incluindo PostgreSQL, browser QA, deploy para a Oracle VM e audits produtivos pós-deploy.

### H3d — Live → métricas/splits — concluído

O Live passa a impor o fluxo atleta(s) → linha → START, manter uma faixa fixa para cronómetros paralelos e apresentar cada chegada `each_rep` com a distância unitária da linha. O último STOP da medição fecha-a sob locks, inicia automaticamente a repetição ou linha seguinte e conclui a monitorização no final; reenvios idempotentes e chegadas concorrentes não podem saltar duas posições. O payload preserva todas as medições concluídas com série, repetição, distância e tempos individuais, e splits/STOP rejeitam regressão temporal.

Cobertura acrescentada em `SportsLiveWorkspaceFunctionalTest` para progressão automática, transição entre linhas, conclusão, distância unitária, monitorizações paralelas e ordenação temporal de splits. A primeira CI detetou uma advisory `low` nova em `postcss-selector-parser`; o lockfile foi atualizado de `6.1.2` para `6.1.4`, mantendo o baseline npm em zero. PR #289 merged em `34215d02e0feacc3a81108d1d1e8cfe7c65e6b2b`; CI #1053 totalmente verde na PR e CI #1054 totalmente verde em `main`, incluindo Laravel, PostgreSQL concorrente, browser QA multi-browser/mobile, deploy para a Oracle VM e auditorias pós-deploy.

### H3e — Competições → Resultados — concluído

O programa competitivo permanece preso a `competitions → provas`; inscrições e resultados individuais reutilizam o mesmo par `prova_id + user_id`, resultados em massa só aceitam atletas inscritos e regravações atualizam o facto existente. As APIs de inscrições, resultados individuais e resultados coletivos ficaram restringidas ao `SportsClubContext`, incluindo writes e model bindings por ID.

PR #291 merged em `be1d246701435429814572ca343f7de443aa79ea`; CI #1060 verde na PR e CI #1061 totalmente verde em `main`, incluindo Laravel, PostgreSQL concorrente, browser QA multi-browser/mobile, deploy para a Oracle VM e auditorias pós-deploy.

### H3f — Portal operacional — concluído

O Portal passa a tratar os GETs de agenda, treinos/presenças e resultados como projeções puras: deixa de criar `training_athletes` ao abrir Treinos, restringe Resultados ao atleta autenticado e ao clube ativo, e conserva o `competition_id` canónico nos cartões de agenda projetados por Eventos. Confirmações/justificações continuam writes locais explícitos e autorizados; projeções de competição de outro clube são recusadas.

Cobertura acrescentada em `PortalSportsProjectionContractTest`. PR #292 merged em `48afd2173d41996ae7bf95ddc8ae3ad831ef448c`; CI #1063 totalmente verde na PR. O CI #1064 validou novamente todos os gates de `main`, mas o deploy abortou antes do cutover por falta de credenciais HTTPS da VM para o repositório privado. A recuperação segura seguiu na PR #293: transporte do SHA por Git bundle verificado, CI #1065 verde, merge `4f6425e77a10b3d63abfd719ef92db66a4b623dd` e CI #1066 totalmente verde, com deploy e auditorias produtivas concluídos.

### H3g — Análise/reporting + cleanup legacy final — concluído

A workspace de Análise permanece estritamente read-only e deriva treino/presença, Cais, Live, avaliações, resultados e splits das fontes canónicas sob `SportsClubContext`; a exportação CSV reutiliza o mesmo read model. Foi retirada apenas a cadeia Performance órfã — controller placeholder, componente KeyValue/ACWR, hook, service e mocks — com zero rotas/imports consumidores.

O audit produtivo anterior confirmou `presences`, `training_sessions` e `call_ups` fisicamente ausentes, zero referências runtime e zero reconciliação pendente. H3g transforma esse estado num gate permanente `--require-closed`/`cleanup_closed=true`. `event_results` e os 123 registos de `event_attendances` continuam preservados por ownership de Eventos. Não existe migration nem alteração de dados neste lote; rollback por reversão do commit.

PR #295 merged em `a971df9e189be56f6e59f526764611511f743868`; CI #1069 totalmente verde na PR e CI #1070 totalmente verde em `main`, incluindo PostgreSQL concorrente, browser QA multi-browser/mobile, deploy para a Oracle VM e quatro auditorias pós-deploy. O artifact produtivo confirmou `cleanup_closed=true`, 3/3 candidatos removidos, zero bloqueios, zero linhas a rever e zero reconciliação pendente.

### H4 — Decisão e fecho Fiscal — concluído

O contrato produtivo fica fixado em `manual_wintouch`: pagamento e documento fiscal são operações separadas; o pedido nasce automaticamente/idempotente quando a fatura fica paga; o operador emite no Wintouch e confirma depois no ClubOS a identidade do documento externo. A DLL/.NET não é executada pelo Laravel/Linux.

`finance:process-fiscal-document-requests --apply` passa a falhar fechado no modo manual mesmo que apareça um adapter acidental. Uma futura `provider_api` exige adapter HTTP real e mudança deliberada do contract. A abstração plural `FiscalProviders` sem consumidores foi retirada, preservando apenas `FiscalProvider\FiscalDocumentProviderAdapter`, já usado e testado.

O novo `finance:audit-fiscal-operational-readiness` é read-only e agregado: confirma configuração, schema, sete rotas operacionais, ausência de adapters automáticos e zero findings críticos do audit fiscal. A CI recolhe o artifact após deploy e exige `summary.ready=true`.

PR #297 merged em `45bba97e96e99db5ca2c5ef8e512c7e3f2d1a8b7`; CI #1073 totalmente verde na PR e CI #1074 totalmente verde em `main`, incluindo Laravel, PostgreSQL concorrente, browser QA multi-browser/mobile, deploy e cinco auditorias produtivas. O artifact fiscal confirmou `manual_wintouch/wintouch`, zero adapters automáticos, schema e 7/7 rotas presentes, `critical_count=0` e `ready=true`. Foram medidos 132 pedidos: 125 pendentes, 108 já prontos para emissão externa, zero emitidos registados e 126 warnings operacionais. Não existe migration nem alteração de dados neste lote.

### H5a — Cancelamento de Loja e reposição de stock — concluído em produção

O checkout continua a registar uma única saída física por `store_order_item` através do `StockLedgerService`. Ao cancelar antes da entrega, `CancelStoreOrderStockAction` reconcilia essa saída, cria uma reposição idempotente com a mesma origem e atualiza produto+variante na mesma transação antes de tornar a encomenda `cancelado`. Repetir o cancelamento é neutro; cancelado e entregue ficam terminais até existir o fluxo explícito de devolução. Histórico duplicado, desalinhado, sobrecompensado ou já ligado a `fatura_id` bloqueia a mudança de estado para exigir revisão explícita e preservar os efeitos financeiros/fiscais.

O audit `inventory:audit-store-logistics-stock` passa para `h5a-store-logistics-stock-audit-v2`, reconhece cancelamentos equilibrados e separa dívida não reposta/sobreposta. O pós-deploy recolhe apenas schema e contagens agregadas como artifact, sem IDs de encomendas, produtos ou utilizadores e sem mutar produção. O contrato e as lacunas remanescentes ficam registados em `docs/modules/store_logistics_end_to_end_contract.md`.

Não existe migration, backfill, alteração de rotas nem correção automática de dados neste lote. H5b deve substituir o placeholder financeiro da Loja por uma `Invoice` canónica ligada à encomenda, sem duplicar a saída já registada no checkout.

PR #299 merged em `7e43de1370b787965be6ce1a5714c9976a35b983`; após corrigir uma advisory moderada nova de `qs` para `6.16.0`, a CI #1079 ficou totalmente verde na PR e a CI #1080 repetiu todos os gates em `main`, fez deploy na Oracle VM e recolheu seis auditorias produtivas. O artifact `store-logistics-lifecycle-readiness-7e43de1370b787965be6ce1a5714c9976a35b983` (`sha256:d9022386f874bd4781a30569fb5aa80e5b5e0106d45fdd303dc3b203a040b881`) confirmou schema completo, uma encomenda/um item, histórico já corrigido pelo audit B1.4, zero cancelamentos desequilibrados, zero saídas ausentes/duplicadas, zero findings críticos/warnings e zero ações pendentes. O audit permaneceu read-only e não alterou dados.

### H5b — Fatura canónica da Loja — concluído em produção

A submissão de uma encomenda com valor positivo passa a criar, na mesma transação, uma única `Invoice` `material` com origem `store_order`, saldo em aberto, vencimento a 15 dias e itens derivados dos snapshots da encomenda. O titular é o perfil beneficiário (`target_user_id`) quando aplicável; o centro de custo segue o resolver canónico e só é escolhido quando existe uma decisão determinística. A fatura nasce oculta, recebe os itens e só depois é publicada.

O lock da encomenda e o índice parcial único `(origem_tipo, origem_id)` para `store_order` tornam `prepareForOrder()` idempotente. A saída física permanece exclusivamente em `store_order_item`; entregar uma encomenda canónica deixa de criar o `Movement` de receita legado. A liquidação converge pelo `PaymentAllocationService`, produz uma única receita e mantém o fiscal no contrato `manual_wintouch`. O cancelamento pré-entrega continua possível apenas quando a fatura está virgem: a obrigação é cancelada logicamente e o stock é reposto na mesma transação; qualquer rasto financeiro/fiscal bloqueia até à reversão H5d.

O audit passa para `h5b-store-logistics-financial-audit-v3`, acrescentando coerência de ligação, titular, valor e itens. Não foi feito backfill da encomenda histórica. PR #301 merged em `854624bc2f91829555f70c6dbff0a58a6f2c8067`; CI #1084 ficou totalmente verde na PR e CI #1085 repetiu Laravel, PostgreSQL concorrente e browser QA, aplicou a migration, fez deploy na Oracle VM e executou as auditorias. O artifact `store-logistics-lifecycle-readiness-854624bc2f91829555f70c6dbff0a58a6f2c8067` (ID `9858357355`, `sha256:b94629d7dc35e59c5c292f95409aabbe80c2ff76d890977c15deaefcbb94395c`) confirmou uma encomenda/um item legacy, zero referências de fatura inválidas, zero contratos/items divergentes, zero saídas ausentes/duplicadas, zero críticos, zero warnings, zero ações e `no_data_changed=true`.

### H5c — Projeção de pagamento e fiscalidade da Loja — concluído em produção

`StoreOrderFinancialProjection` mantém quatro dimensões explícitas e independentes: estado logístico, estado de pagamento, saldo e estado fiscal. Pagamento/saldo são sempre derivados da `Invoice`; fiscalidade é derivada do pedido associado. Não foi criada qualquer coluna financeira em `loja_encomendas`, nem a liquidação muda implicitamente `pendente/aprovado/preparado/entregue`.

As APIs e interfaces do utilizador e administração apresentam pagamento pendente/parcial/pago, valores pago/em aberto e o percurso `aguarda_pagamento → pendente_emissao/em_emissao → emitido` no contrato `manual_wintouch`. O teste ponta a ponta liquida a fatura em duas alocações pelo `FinancialSettlementService`/`PaymentAllocationService`, confirma criação idempotente do pedido `receipt` para `wintouch`, regista o número externo e prova que a encomenda conserva o estado logístico, uma única saída física e zero `Movement` paralelo.

O audit produtivo passa para `h5c-store-payment-fiscal-audit-v4`: compara `Invoice` com alocações confirmadas e mede pedidos Wintouch criados, ausentes, prematuros ou com contrato divergente. Continua read-only, agregado, sem backfill e sem IDs no artifact.

PR #303 foi integrada no merge `e7ddd8884d095bda5adf521444f0af2bbb487031`; CI #1088 ficou totalmente verde na PR e CI #1089 repetiu Laravel, PostgreSQL concorrente e browser QA, fez deploy na Oracle VM e recolheu as auditorias. O artifact `store-logistics-lifecycle-readiness-e7ddd8884d095bda5adf521444f0af2bbb487031` (ID `9865860191`, `sha256:db2bb47cd045a85716fdbcabab389f6f979a6de30176c74c789810d2606b8649`) confirmou uma encomenda/um item legacy, zero projeções incoerentes, zero pedidos fiscais ausentes/prematuros/divergentes, zero saídas ausentes/duplicadas, zero críticos, zero warnings, zero ações e `no_data_changed=true`. Os contadores canónicos de pagamento/fiscal ficam a zero porque a única encomenda produtiva é anterior a H5b e não foi criado dado sintético para validar o lote.

### H5d — Devolução pós-entrega com reversão financeira e fiscal — concluído em produção

A encomenda entregue passa a ter um fluxo próprio de devolução, separado da simples mudança de estado. `loja_encomenda_devolucoes` conserva motivo, operador e marcos de reversão; `devolvido` é terminal e só é gravado depois de terminar toda a sequência.

Quando existe recibo externo, a primeira ação cria idempotentemente um pedido `credit_note` para o mesmo provider Wintouch e mantém pagamento e stock intactos. A conclusão só é permitida depois de o operador emitir a nota de crédito no Wintouch e registar o respetivo número no ClubOS; o recibo original é então cancelado logicamente, mas ambas as identidades externas permanecem no histórico.

`PaymentAllocationService::reverseInvoicePaymentsPreservingHistory()` cria um `PaymentReversal` por alocação, marca alocações, lançamentos e mapas como cancelados/revertidos sem os apagar, impede que o valor revertido reapareça como saldo disponível e cria a compensação de reembolso. Apenas depois desta reversão e do fecho fiscal o ledger regista a reposição de produto/variante e a encomenda transita para `devolvido`. Repetir a operação não duplica nota de crédito, reversão, lançamento ou stock.

O audit produtivo evolui para `h5d-store-return-reversal-audit-v5`, exige o novo schema e mede devoluções em espera, concluídas/incoerentes, reversões preservadas e stock devolvido desequilibrado. O teste bloqueante `StoreOrderDeliveredReturnReversalTest` cobre checkout → entrega → pagamento → recibo → pedido/registo de nota de crédito → reversão → reposição, incluindo o bloqueio intermédio e idempotência.

PR #305 foi integrada no merge `b178ec5426f78a845995e5173d3a60179d06b7d9`; CI #1092 validou a PR e CI #1095 repetiu todos os gates no HEAD produtivo `6a0aa5d1ec8003613138931ad790654f7ac0f037`, aplicou a migration, fez cutover atómico na Oracle VM e recolheu as auditorias. O artifact `store-logistics-lifecycle-readiness-6a0aa5d1ec8003613138931ad790654f7ac0f037` (ID `9884759118`, `sha256:5c085d60091f92a8d01a6f8746aab4ed653af797677330af932c1efa6a9dc82d`) confirmou o schema H5d, uma encomenda/um item legacy, zero devoluções inconsistentes, zero stock devolvido desequilibrado, zero críticos, zero warnings, zero ações e `no_data_changed=true`.

### H5e — Lifecycle interno de Logística — concluído em produção

`Configurações > Logística > Artigos` passa a gerir explicitamente se cada artigo pode ser requisitado, emprestado e se tem stock controlado. As seleções da UI e os services aplicam o mesmo contrato, impedindo bypass por request direto. Compras a fornecedor aceitam apenas artigos ativos com gestão de stock. Edições no Admin da Loja preservam as capacidades logísticas e a remoção em Configurações desativa o artigo sem apagar o ledger histórico.

Aprovação e entrega de requisições e devolução de empréstimos passam a bloquear o agregado e a usar chaves idempotentes no `StockLedgerService`; retries já concluídos não duplicam reservas, saídas ou retornos. Updates/deletes de empréstimos e compras bloqueiam o registo antes de calcular deltas. O gateway Desportivo mantém identidade estruturada e criação sem stock; aprovação reserva e entrega consome fisicamente.

O novo comando read-only `inventory:audit-internal-logistics-lifecycle` agrega os audits de compras, requisições e empréstimos, mede referências financeiras e pedidos Desportivo→Logística e é recolhido após deploy num artifact sem IDs. `InternalLogisticsLifecycleTest` cobre retry idempotente, preservação da origem Desportivo, momento exato do stock, bloqueio de artigos inelegíveis e contrato do audit.

PR #307 foi integrada no merge `c030d44e53987b098eca3d5a7b61fff8d0f5269e`. CI #1099 validou a PR e CI #1100 repetiu Laravel, PostgreSQL concorrente e browser QA em `main`, fez o deploy atómico na Oracle VM e recolheu o audit H5e. O artifact `internal-logistics-lifecycle-readiness-c030d44e53987b098eca3d5a7b61fff8d0f5269e` (ID `9886764812`, `sha256:500b9ad2988bb320860ebefde00a7d5ca42fd01b1f0b523b6fae5272f5d10c4c`) confirmou todas as nove tabelas e capacidades esperadas, uma compra histórica, zero requisições/empréstimos, zero origens financeiras divergentes e zero críticos, warnings ou ações pendentes. A compra histórica sem `financial_movement_id` foi apenas medida (`1`) e permanece não acionável; não existiu backfill nem mutação (`read_only=true`, `no_data_changed=true`).

### H5f — Fronteiras canónicas entre Logística e Loja — implementado localmente

A decisão arquitetural mantém Logística e Loja como experiências separadas, com permissões e tarefas próprias, sobre `products`, `item_categories`, `product_variants` e `stock_movements` partilhados. A matriz de ownership está registada em `docs/architecture/logistica_loja_canonical_boundaries.md`.

A Loja deixa de editar estado global, gestão/mínimo/quantidade de stock e capacidades logísticas. Publicação passa a representar conjuntamente `visible_in_store + allow_sale`, e catálogo, detalhe, carrinho, checkout, destaques e métricas aplicam a mesma elegibilidade. O fluxo de encomendas torna-se monotónico e a fonte de destaques é exclusivamente `loja_hero_items`.

Configurações grava `categoria_id` e fornecedor canónicos, mantém apenas um mirror textual transitório e separa preço base de preço de venda. Compras atualizam `ultimo_custo`; a valorização logística usa custo, e não preço comercial. Movimentos manuais suportam `product_variant_id`; os restantes fluxos sem dimensão de variante ficam fail-closed. A migration prepara o backfill de categorias e custos existentes, e o observer de produto invalida caches transversais e desativa destaques quando o artigo deixa de ser vendável.

Foram retirados a página legacy `Portal/Shop`, o método de controller já inacessível, os Form Requests antigos de produto e o carousel sem consumidores. Lint, TypeScript, Vitest e build de produção estão verdes localmente; Laravel/PostgreSQL, E2E, CI e deploy permanecem obrigatórios antes de marcar H5f como integrado ou produtivo.

### H6a — Pipeline assíncrono persistente de Comunicação — integrado e deployado

`communication_campaigns`, `communication_deliveries` e `communication_delivery_recipients` permanecem a outbox canónica e passam a ter chaves idempotentes estruturadas. A nova `communication_delivery_attempts` conserva cada tentativa, provider, referência externa, erro e próxima retentativa. Uma execução repetida reutiliza campanha, entrega e destinatário; sucessos concluídos são no-op.

`communication:dispatch-due` corre a cada minuto e enfileira campanhas H6a agendadas, retries vencidos e leases abandonadas. Campanhas históricas sem chave nunca são disparadas automaticamente. Cada destinatário tem no máximo três tentativas, separadas por backoff de 1 e 5 minutos; exceções do job usam 1/5/15 minutos. Email usa `Message-ID` determinístico, SMS propaga `Idempotency-Key`, alertas internos guardam o ID do registo e push falha fechado sem provider. A configuração Laravel passa a expor a ligação Redis e os jobs só são publicados após commit.

A vista Execução mostra tentativas, retries e esgotamentos. O audit read-only `communication:audit-async-pipeline` mede schema, legado, backlog, referências de provider e anomalias; a CI recolhe apenas schema e contagens agregadas após deploy. Não existe backfill ou mutação de histórico. O contrato e os limites de exactly-once ficam em `docs/modules/communication_async_pipeline.md`.

PR #309 foi integrada no merge `da108ba6d4df33a216c5584ce28f8a3fe939ce67`. CI #1104 validou a PR e CI #1105 repetiu Laravel, PostgreSQL concorrente e browser QA em `main`, aplicou a migration, reiniciou a queue e concluiu o deploy atómico na Oracle VM. O artifact `communication-async-pipeline-readiness-da108ba6d4df33a216c5584ce28f8a3fe939ce67` (ID `9892129492`, `sha256:23c4dc640b8011ec734f1ef925985ad5f25d094125de02a01c0e678bda2e0270`) confirmou schema completo e zero críticos, retries vencidos/em espera, esgotamentos ou leases abandonadas. Mediu 65 campanhas, 123 entregas e 7991 destinatários legacy, zero registos H6a ainda executados e uma campanha legacy agendada/vencida, protegida contra envio automático e pendente de revisão explícita. A queue produtiva observada é `database`; a ligação Redis está disponível, mas o seu eventual cutover exige validação operacional prévia do Supervisor.

### H6b — Cutover assíncrono das automações — integrado e deployado

`CommunicationAutomationService` deixa de executar entregas inline para faturas, movimentos, convocatórias de Eventos e fluxos de Logística. `SportsCommunicationGatewayService` aplica o mesmo contrato à publicação Desportivo. Ambos persistem a campanha idempotente e chamam `queueIndividualCommunication`, que fixa canais conforme as preferências existentes e publica o job apenas depois do commit da transação funcional.

Se o evento de negócio fizer rollback, não subsiste campanha nem job. Se uma falha ocorrer depois de persistir uma campanha automática e antes de existir uma entrega, `communication:dispatch-due` recupera outbox em `rascunho` sem dispatch ou `em_processamento` há mais de dez minutos. O audit evolui para `h6b-communication-automation-cutover-audit-v2` e mede campanhas automáticas, processamento, ausência de dispatch e backlog recuperável. O envio individual explícito e os lifecycles próprios de mensagens internas/alertas operacionais fora do serviço de automações não são alterados neste lote.

PR #311 foi integrada no merge `407ee6f825bbdadba27b6d02f95d2bba18a802c8`. CI #1109 validou a PR e CI #1110 repetiu Laravel, PostgreSQL concorrente e browser QA no commit de `main`, concluiu o deploy atómico na Oracle VM e recolheu o artifact `communication-async-pipeline-readiness-407ee6f825bbdadba27b6d02f95d2bba18a802c8` (ID `9897116395`, `sha256:e947ad5bac55e2f8544347b21d4952189e2061312d6a019aca3ccbb49a3f9cf2`). O audit produtivo confirmou schema completo, queue ativa `database`, zero campanhas automáticas ainda criadas, zero automações sem pedido de dispatch, zero outbox por recuperar, zero retries, esgotamentos ou leases abandonadas e zero críticos. Conservam-se 65 campanhas, 123 entregas e 7991 destinatários legacy sem backfill; a única agenda legacy continua protegida contra envio automático e permanece a única ação operacional.

### H6c — Adapters e webhooks autenticados dos providers — integrado e deployado

Email, SMS e push passam por adapters explícitos com resultado normalizado; o serviço de entregas deixa de conhecer APIs HTTP ou detalhes do mailer. SMS e push propagam idempotência e só aceitam sucesso quando existe `provider_message_id`. Push continua fail-closed sem endpoint/token e a resolução de destinatários mantém-se bloqueada enquanto não existir registo canónico de tokens.

O novo endpoint `POST /api/webhooks/communication/{provider}` aceita apenas `email`, `sms` e `push`, com throttling, secret por provider, HMAC-SHA256 e janela anti-replay. `communication_provider_events` guarda apenas identidade externa, estado, timestamps, hash do payload e correlação; não persiste o payload bruto. Duplicados são no-op, identidades reutilizadas com conteúdo divergente são recusadas e eventos sem correlação ficam medidos. Estados avançam de forma monotónica e `failed` não rebaixa `delivered/read`; entrega e campanha são recalculadas após cada transição aplicada.

O audit evolui para `h6c-communication-provider-lifecycle-audit-v3`, exige o schema de eventos e mede eventos aplicados, ignorados e sem correlação. Secrets e endpoints reais não são inventados pelo deploy: cada provider permanece inativo/fail-closed até configuração operacional explícita.

PR #313 foi integrada no merge `6cd2103e0897ac8f7909676e9e728e134826e709`. CI #1113 validou a PR e CI #1114 repetiu Laravel, PostgreSQL concorrente e browser QA no commit de `main`, aplicou a migration, concluiu o deploy atómico na Oracle VM e recolheu o artifact `communication-async-pipeline-readiness-6cd2103e0897ac8f7909676e9e728e134826e709` (ID `9900110232`, `sha256:84ff2204e3459f6b6da72080bfe4c38022e090b4aaabf36a1ed8300db4b04283`). O audit produtivo confirmou as cinco tabelas e todos os campos H6c, zero eventos de provider/aplicados/ignorados/sem correlação, zero críticos, zero retries/esgotamentos/leases e ausência de mutação. Os secrets de email, SMS e push estão deliberadamente por configurar, mantendo os callbacks fail-closed; a única ação continua a campanha legacy agendada protegida contra envio automático.

### H6d — Facebook e Instagram no pipeline canónico — integrado e deployado

`Definições > Notificações > Redes sociais` passa a gerir uma conta Facebook e uma conta profissional Instagram. IDs, versão Graph API e estado ficam operacionais; access token, app secret e verify token são cifrados e nunca regressam ao browser. Guardar valores secretos em branco preserva os existentes, desligar remove as credenciais e a validação consulta a API oficial antes de marcar a ligação como verificada.

`Comunicação > Redes` cria publicações imediatas ou agendadas em `communication_campaigns`; não existe tabela paralela de campanhas nem acoplamento ao Website. Facebook publica texto/ligação em `/feed`; Instagram cria e publica um contentor com imagem pública. Os dois canais usam o job, deliveries, destinatários, attempts, backoff e IDs externos já existentes. `GET|POST /api/webhooks/meta/{provider}` suporta challenge, assinatura `X-Hub-Signature-256`, idempotência e eventos minimizados sem payload bruto.

O audit evolui para `h6d-social-network-publishing-audit-v4` e exige contas, eventos, ligação do destinatário social e interpretações de segurança/fronteira. A ativação real continua deliberadamente pendente das credenciais Meta e da configuração dos callbacks na aplicação Meta; sem elas os adapters e webhooks falham fechados.

PR #315 foi validada integralmente pela CI #1117 e integrada no merge `cbc879eb320a42a691b3fd1c1a14be50b2810c00`. A CI #1118 repetiu PostgreSQL concorrente, Laravel, lint, testes frontend, TypeScript, build e browser QA multi-browser/mobile, concluiu o deploy atómico na Oracle VM e recolheu o artifact `communication-async-pipeline-readiness-cbc879eb320a42a691b3fd1c1a14be50b2810c00` (ID `9903209342`, `sha256:775cc80bdf23f167fda7063f573e53b155597101cd759d1a570548008039b649`).

O audit produtivo confirmou as sete tabelas e todos os campos H6d, `schema_ready=true`, queue ativa `database`, zero contas sociais, zero contas prontas para publicar, zero campanhas/eventos sociais e zero críticos. As credenciais reais não foram transportadas nem inventadas pelo deploy, pelo que este estado é o esperado antes da configuração operacional. Mantêm-se 65 campanhas, 123 entregas e 7991 destinatários legacy sem backfill; a única campanha legacy agendada continua a única ação/warning e permanece bloqueada contra envio automático. O audit foi read-only e confirmou `no_data_changed=true`.

---

### H7a — Onboarding de acesso e instalação opcional — em validação

Primeiro lote do Portal/PWA/mobile, orientado a utilizadores jovens, idosos e pouco habituados a aplicações:

- o email passa a explicar três passos, usa uma ação única, personaliza a saudação e informa que o link dura 72 horas;
- o convite usa broker e tabela de tokens próprios, separados da recuperação normal de palavra-passe;
- enviar um convite regista um estado pendente mas não ativa o login; a ativação só ocorre após token válido e criação da palavra-passe;
- a página de ativação usa português simples, email não editável, mostrar/esconder palavra-passe, critérios visíveis e recuperação clara para links expirados ou usados;
- a conclusão autentica a pessoa automaticamente e mostra uma escolha simples: continuar no browser ou, opcionalmente, colocar um ícone no telemóvel;
- `/app` é a entrada estável do manifest e `/instalar` mantém a ajuda acessível; ambos reiteram que `bscn.pt/login` funciona sempre sem instalação;
- Membros apresenta estado, último envio e reenvio do convite; convites ficam limitados a membros ativos com tipo de utilizador resolvido;
- o manifest passa a ser servido por Laravel com MIME próprio, evitando a resposta binária observada quando o Nginx intercetava o ficheiro estático;
- o contract topológico é versionado de forma deliberada para `522` rotas, `496` nomes e hash `2b841e74513ed3874e2eefae02033bbc3036693b69e6390b815fcb4325085a94`, incluindo throttling de ativação e reenvio.

Validação local concluída: TypeScript, ESLint, Vitest e build Vite. O runtime PHP não está disponível neste ambiente; permanecem obrigatórios PHPUnit/migrations/route cache na CI, teste de envio real e QA em dispositivos físicos iOS/Android antes de marcar H7a como integrado/deployado.

---

## 8. Dívida estrutural prioritária

- Requisito obrigatório de UX: nenhuma deslocação horizontal em páginas, menus, separadores ou tabelas, em desktop e mobile. PR #341 alinhada com tabs existentes e quebra flexível; validação visual de toda a plataforma permanece pendente.

- Frontend / UX transversal: a auditoria de 2026-09-10 confirmou navegação interna fragmentada, estado de tabs não persistente, componentes monolíticos, ownership visual concorrente e ausência de recuperação global de erros. O contrato alvo está em `docs/architecture/admin_ui_navigation_foundation.md`; P0 inicia a fundação sem alterar dados ou regras de negócio.
- Desportivo: H3 fechado ponta a ponta; preservar os contracts e expandir UX/E2E sem reabrir fontes legacy.
- Eventos: remover estruturas de compatibilidade sem consumo e criar contract tests com Desportivo.
- Rotas: modularização H2.5 fechada; H7a atualiza explicitamente o contract para 522/496 pelas cinco novas entradas de produto; validar o novo hash na CI e continuar a retirar redirects apenas com telemetria/prova de zero consumidores externos.
- Fiscal: H4 fechado; preservar o gate `summary.ready=true` e tratar operacionalmente os 125 pedidos pendentes/126 warnings, começando pelos 108 já prontos para emissão externa.
- Frontend QA: baseline automático H1.17/H1.18 ativo; H7a acrescenta E2E público de onboarding, mas ainda exige dispositivos reais, fluxo completo com email e matriz autenticada por perfil.
- Access Control: resolver os 83 warnings de capability granular sem reabrir bypasses de módulo.

---

## 9. Prioridades recomendadas

| Ordem | Sprint | Objetivo |
|---:|---|---|
| 1 | UX-P0/P1 | Fundação transversal da administração: resiliência, navegação persistente, shell e visualização normalizada. |
| 2 | H6e | QA operacional profundo, métricas/SLA e fecho produtivo da Comunicação. |
| 3 | H7 | Portal/PWA/mobile; H7a onboarding iniciado, fechar CI, email real e QA física. |
| 4 | H8 | Reporting consolidado transversal. |
| 5 | H9 | Website: header/footer, notícias e polish final. |

Próximo passo imediato: validar H7a em dispositivos reais, incluindo entrega do convite, ativação, entrada automática, browser e instalação opcional. H5f e o bugfix de criação de Eventos já estão integrados e deployados. Depois, retomar H6e para QA operacional profundo, métricas/SLA e fecho produtivo da Comunicação. A ativação Facebook/Instagram exige apenas introduzir nas Definições as credenciais Meta reais, validar as contas e registar os callbacks apresentados; o deploy não inventa nem transporta tokens. Em paralelo, a campanha legacy agendada/vencida deve ser revista explicitamente; o sistema não a enviará sozinho. Um eventual cutover da queue produtiva `database` para Redis só deve ocorrer depois de validar a configuração efetiva do Supervisor. H3, H4, H2.5, o ledger de stock por variante e Família/EE estão estruturalmente fechados. A fila fiscal produtiva e a ação operacional Cloudflare R2 permanecem pendências operacionais separadas.

---

## 10. Histórico vivo recente

| Data | Módulo | Desenvolvimento / análise | Evidência | Estado / pendências |
|---|---|---|---|---|
| 2026-12-15 | Financeiro 91% mantidos | Conferência dos saldos de abertura com histórico, mensalidades, ordenantes e créditos. Lote específico cria apenas meses em dívida em falta. | SeasonCarry, SeasonHistoryController, WintouchObservation e testes | Adiantamentos e divergências exigem revisão. Sem emissão ou pagamento automático. |
| 2026-12-15 | Financeiro 91% mantidos | Acerto inicial pelo Excel 2526, 2627 e Conciliação. Arquivo cifrado por empresa, validação por número, titular, valor e grupos de transferências. | SeasonHistoryController, SeasonHistory, WintouchObservation, WintouchSyncTest, seasonHistory.test | Sem lançamentos contabilísticos. Validar divergências, créditos e dívidas antes de aplicar. |
| 2026-12-15 | Financeiro 91% mantidos | Recuperação transacional de uma mensalidade da época anterior com recibo explícito, transferência inequívoca e referência de setembro do titular. | ReceiptCrossCheck, DocumentObservation, BankReconciliationSuggestionService, WintouchObservation, WintouchSyncTest | Lote autorizado no Banco. Rever valores diferentes, despesas e recibos mistos. |
| 2026-12-15 | Financeiro 91% mantidos | Banco reúne extrato, sugestões, pedidos e recibos. Sincronização após importação pelo administrador. Inscrição de setembro já paga com mensalidade no mesmo pagamento. | BancoTab, WintouchObservation, ReceiptCrossCheck, ReceiptEvidence e testes | Confirmar dados reais, documentos mistos e criação histórica. Emissão externa manual. |
| 2026-12-15 | Financeiro 91% mantidos | Pedir linhas e pagamentos pelo embed documentado. Associar recibos a mensalidades já pagas com prova das alocações e pedido fiscal pendente ou com erro de dados. | WintouchReadClient, ReceiptEvidence, DocumentObservation, ReceiptCrossCheck, WintouchObservation, WintouchSyncTest | Validar cobertura real e exceções. Sem emissão externa. |
| 2026-12-14 | Conciliação e recibos | Detalhe Wintouch automático ao abrir Importar recibos, cruzamento com o extrato e as mensalidades, exceções primeiro. Confirmação em lote pelo motor bancário existente. | ReceiptEvidence, ReceiptCrossCheck, BankReconciliationSuggestionService, WintouchSyncTest, WintouchObservation e 534 rotas. | 91% mantidos. Verificar as linhas e os montantes reais, sem emitir documentos nem criar obrigações ambíguas. |
| 2026-12-14 | Recuperação financeira | Entradas por distribuir, pagamentos sem recibo local e pedidos fiscais em listas separadas. Linhas comerciais, NIF e meses anteriores por agregado em observação. | RecoveryObservation, WintouchSync, DocumentObservation e WintouchSyncTest. | 91% mantidos. Atualizar índice e validar cobertura real antes de propor reconstruções. |
| 2026-12-14 | Financeiro e autonomia | Observação de documentos comerciais e liquidações. Número e data do recibo permitem identificar candidatos, repetições e conflitos com vínculos a eventos. | DocumentObservation, WintouchObservation e WintouchSyncTest. | 91% mantidos. Validar amostra real e medir erros antes de propor distribuições. |
| 2026-12-14 | Financeiro | Período comum nos sete separadores, época de setembro a julho e ano civil completo. Acumulados dos registos pagos e consulta paginada de extratos e lotes. | FinancePeriod, FinanceDashboardService, FinancePeriodTest e 533 rotas. | Consulta inicial desde 01/09/2026. Validar recibos e conciliações reais à parte. |
| 2026-12-14 | Banco e importação de recibos | Histórico por período, filtros e totais da seleção. Pesquisa paginada por saldo disponível e proximidade à emissão. Períodos portugueses, datas inválidas e várias mensalidades. | BancoTab, ReceiptImportsTab, ReceiptImportFlowTest, 532 rotas. | Revisão humana antes da liquidação. Intervalos até 1 000 movimentos. Sem reprocessamento de lotes anteriores. |
| 2026-12-14 | Eventos e Financeiro | Conferência por clube ou atleta individual em cêntimos, taxas atuais, quantidades, documentos e receitas externas associadas. | ExternalEntryFinance, ExternalEntryFinanceController, ExternalFinance e testes PHP e React. 531 rotas. | Administrador. Totais provisórios até completar quantidades. Sem criação de pagamentos nem baixa automática por documento. |
| 2026-12-14 | Eventos e Wintouch | Fichas reutilizáveis de clubes e atletas externos, representação por edição, cancelamento e reativação. Administrador associa documentos locais a inscrições, donativos ou patrocínios. | ExternalEntryController, EventDocumentController, ExternalEntries, ExternalEntryTest e 529 rotas. | Gestão manual. Sem emissão, baixa de dívida ou importação de ficheiros de inscrições. |
| 2026-12-14 | Eventos e Configurações | Modelos por tipo, 17 áreas opcionais, tarefas com prazo e responsável, proteção do histórico e dependências de taxas e transportes. | EventComponentCatalog, EventTemplatesPanel, EventWorkController, EventComponentsTest e 525 rotas. | Planeamento por área. Pendentes fichas de clubes externos, inscrições coletivas e ligação de documentos à edição. |
| 2026-12-14 | Financeiro e Configurações | Índice cifrado das seis consultas comerciais, por empresa e recurso, com publicação apenas de leituras completas. | WintouchSyncTest, WintouchSyncPanel, 522 rotas e [manual](CLUBOS_AUTONOMIA.md) | Sem associação financeira ou emissão. Validar o primeiro ciclo real. |
| 2026-12-14 | Publicação Wintouch | Antes da primeira ativação, testar cópia externa atual, configuração recuperada e hash dos PDF, sem rotação extra. | preflight-wintouch.sh, DisasterRecoveryContractTest | Falha interrompe antes da migração e da troca de versão. |
| 2026-12-14 | Configurações e Financeiro | Administrador testa, substitui ou remove chave Wintouch cifrada. Uma tabela nova e uma rota PUT local. | WintouchSettingsTest, WintouchReadTest, WebRouteTopologyAuditTest e [manual](CLUBOS_AUTONOMIA.md) | Licença assumida pela Direção. Falta ativação real. |
| 2026-12-14 | Dependências | Atualização isolada de predis/predis 3.8.0 para 3.8.1 após aviso PKSA-2579-w4mt-p2q2. | composer.lock | Sem alteração ao limite de segurança da CI. |
| 2026-12-14 | Financeiro 91% → 91% | Diagnóstico opcional Wintouch por GET, sem alterar a emissão manual. | WintouchReadClient, WintouchCheckCommand, WintouchReadTest e [manual](CLUBOS_AUTONOMIA.md) | Simulado. Aguardar substituição da chave, licença e teste autorizado. |
| 2026-12-13 | Recuperação | Incluir originais privados dos lotes no arquivo cifrado e verificar SHA-256 após restauro. | receipt_archive.py e DisasterRecoveryContractTest | Ensaios locais. Aguardar primeiro ciclo real. |
| 2026-12-13 | Financeiro 91% → 91% | Distribuir recibos por membros do agregado e parcelas, com validação concorrente. | ReceiptFamilyScope, ReceiptCommitService, ReceiptImportFlowTest, [manual](CLUBOS_AUTONOMIA.md) | Validado em ambiente isolado. Falta disponibilizar em produção. |
| 2026-12-13 | Financeiro 91% → 91% | Associar o PDF a uma operação já paga sem liquidar novamente. | PaidReceiptLinkService, ReceiptImportsTab, ReceiptImportFlowTest, [manual](CLUBOS_AUTONOMIA.md) | SQLite, PostgreSQL e Chromium. Falta integrar e validar na VM. |
| 2026-12-13 | Rotas | Comparação das 520 assinaturas após atualizar Laravel. QUERY apenas nos 23 redirecionamentos. | WebRouteTopologyAuditTest e qa/baselines/web-route-topology.json | 43 testes locais de regressão passaram. |
| 2026-12-13 | Base técnica | Correção das dependências PHP e Node na PR 412. | composer.lock, package-lock.json | Auditorias locais sem avisos de segurança. Aguardar CI antes de integrar. |
| 2026-12-13 | Financeiro 91% → 91% | Recibo individual e distribuição por várias operações do mesmo titular. Avaliação bancária em observação. | ReceiptCommitService, ReconciliationObservation, ReceiptImportFlowTest, [continuidade](CLUBOS_AUTONOMIA.md) | Testado na branch. Pendentes CI, validação em navegador, famílias e parcelas. |
| 2026-09-14 | P1 / Importação de membros | CSV preserva acentos UTF-8 com/sem BOM e Windows-1252; diálogo protege leitura, validação e importação em curso contra fecho, alteração de mapeamento, navegação e submissões concorrentes; apresenta progresso e desbloqueia após sucesso/erro. | `MemberImportDialog`; testes de componente com pedidos pendentes; E2E de pré-visualização CSV preenchida | Validação local/CI em curso. Sem alterações backend, migrations ou dados produtivos. Não garante idempotência entre separadores/reloads; importação efetiva em navegador permanece pendente. |
| 2026-09-14 | Consolidação P1/P3 | PRs #349–#353 integradas em `44c2655`, incluindo ficha, histórico, Cais/Live, Análise canónica e resultados oficiais/filtro de épocas. | CI/deploy 34618321605; PR #353 | Produção confirmada em 11/09. Browser do merge: 184 passaram diretamente e recuperação de palavra-passe Firefox passou na repetição. Registos anteriores “CI pendente” descrevem o estado de cada lote antes da integração. P1/P2/P3/P4 não estão globalmente fechadas. |
| 2026-09-11 | P3 / Resultados individuais e épocas | Ficha acrescenta resultados oficiais paginados de `results → provas → competitions`, com estado, tempo, classificação, pontos e parciais, preservando os registos owned por Eventos. Treinos ganham filtro pelas épocas das participações reais. | `CompetitionResultController`; `CompetitionHistory`; `GetAthleteTrainingHistory`; testes funcionais e fixture/browser | CI pendente; incremento sobre #352, com #349–#351 por integrar. Sem migrations ou alteração de permissões. Competições não têm ligação explícita a época: não é inferida pela data. Unificação/migração dos resultados de Eventos, snapshot individual e P1/P2/P4 permanecem pendentes. |
| 2026-09-11 | P3 / Análise ↔ Cais | Análise individual e cobertura de grupo passam a ler `training_metrics`, a mesma fonte gravada pelo Cais; catálogo mantém nomes/unidades e a projeção continua sem writes. | `SportsAnalysisWorkspaceService`; `SportsCaisWorkspaceService`; `SportsAnalysisWorkspaceFunctionalTest`; matriz transversal | CI pendente; incremento sobre #351, com #349/#350 também abertas. Sem migrations, alterações de permissões ou percentagens. Tabela/modelo de transição permanecem fisicamente até verificação separada do cutover produtivo; resultados e consolidação histórica por época pendentes. |
| 2026-09-11 | P3 / Registos individuais Cais e Live | Detalhe por participação na ficha reutiliza Registos; tempos/parciais, métricas Live válidas e notas Cais, com autorização existente. | `SportsRecordsReadModelService`; `TrainingRecords`; testes funcionais de Registos e E2E | CI pendente; incremento sobre #350. Sem migrations, writes ou percentagens. Análise ainda lê métricas Cais de outra tabela; alinhar essa projeção. Resultados e historial individual de escalão pendentes. |
| 2026-09-11 | P3 / Histórico de treinos do atleta | Ficha consulta participações canónicas paginadas, independentemente do escalão atual; época e presença do Cais visíveis; estado real da sessão substitui conclusão inferida pela data. | `GetAthleteTrainingHistory`; `TrainingController`; `TreinosTab`; `AthleteTrainingHistoryTest`; E2E | TypeScript/lint locais verdes; CI pendente. Incremento sobre #349 ainda aberta. Sem migrations, writes produtivos, alterações de permissões ou percentagens. Snapshots individuais, Live/métricas/resultados consolidados e restantes pendências da auditoria continuam abertos. |
| 2026-09-10 | P1 / Ficha desportiva | Corrige pesquisa de Membros para incluir email, além de email_utilizador. Cinco tabelas adaptáveis e navegação comum; campos de treino e todas as provas visíveis; elimina duplicação móvel; E2E de ficha com treino preenchido. | `Members/Tabs/Sports*`; `E2eSportsBrowserSeeder`; `authenticated-access.spec.ts`; matriz P1 | TypeScript/lint locais verdes; CI pendente. PR #348 integrada em `efbcf56`. Sem alterações de dados produtivos ou percentagens. Histórico individual ainda limitado: treinos por escalão atual e presenças apenas de Eventos; integração canónica por participação pendente. |
| 2026-09-10 | P1 / Tabelas residuais | Adapta 22 tabelas em Financeiro, Membros, Configurações, Comunicação e Loja; E2E inclui contentores de tabelas nativas; inventário distingue consumidores ativos, ramos sem referências e HTML de exportação. | Componentes indicados em `docs/qa/P1_MATRIZ_TRANSVERSAL.md`; `authenticated-access.spec.ts` | CI pendente. PR #347 integrada em `6cf1493`. Sem alterações de dados, regras ou percentagens; ficha desportiva de Membros, imports preenchidos e diálogos residuais pendentes. |
| 2026-09-10 | P1 / Editor Website | Editor no layout comum com menu acessível; painéis adaptáveis, preview ajustada ao espaço e ferramentas visíveis em mobile. Fixture de rascunho e E2E dos seis separadores/três dispositivos. | `Website/Pages/Edit.tsx`; `E2eBrowserTestSeeder`; `authenticated-access.spec.ts`; matriz P1 | CI pendente. PR #346 integrada em `3c7f355`. Sem alterações de dados produtivos, publicação, regras de negócio ou percentagens; persistência Website em browser pendente. |
| 2026-09-10 | P1 / Desportivo preenchido | Fixture testing com época/ciclos/treino/atleta/série; browser verifica Planeamento, Cais Lista/Cards e seleção atleta→série no Live. Corrige larguras mínimas de grelhas e ações no Cais/Live preenchido. | `E2eSportsBrowserSeeder`; `authenticated-access.spec.ts`; páginas Planeamento/Cais/Live e componentes Cais | TypeScript e lint locais passaram; CI pendente. PR #345 integrada em `4e3e71a`. Sem alterações de dados produtivos, regras desportivas ou percentagens; Website e persistência operacional em browser pendentes. |
| 2026-09-10 | P1 / Percursos preenchidos | Fixture financeira isolada em testing e percurso browser de conciliação manual com fatura, edição de alocação e cancelamento; overflow verificado em cada separador visitado; dez tabelas de Estrutura Desportiva adaptadas após falha móvel na CI. | `E2eBrowserTestSeeder`; `authenticated-access.spec.ts`; `docs/qa/P1_MATRIZ_TRANSVERSAL.md` | CI pendente. PR #344 integrada em `84d6029`; deploy acompanhado separadamente. Sem alterações de dados produtivos, regras financeiras ou percentagens. Ciclos, Cais/Live e Website permanecem pendentes. |
| 2026-09-10 | P1 / Matriz transversal | Retoma o lote global: matriz por módulo; separadores internos comuns; tabelas Membros/Financeiro/Portal; largura útil do Desportivo; seletores operacionais sem deslocação horizontal; percursos autenticados por módulo na CI. | `docs/qa/P1_MATRIZ_TRANSVERSAL.md`; `authenticated-access.spec.ts`; componentes e páginas referenciados na matriz | TypeScript/lint/build locais; CI do lote pendente. P1 não declarada fechada: faltam percursos com dados, editor Website e revisão de scroll vertical. Sem alterações de dados, rotas, migrations ou percentagens. |
| 2026-09-10 | Loja / Membros / UX-P1 | Catálogo, encomendas, relatório detalhado de membros e tabela de comunicações reutilizam as tabelas adaptáveis, com campos identificados e ações preservadas. Exportações e regras de negócio mantidas. | `AdminProductList`; `AdminOrdersTable`; `ReportsTab`; `CommunicationsTab` | TypeScript, lint, teste do componente Table e build locais verdes; CI pendente. PR #342 integrada em main; acompanhar deployment. Sem alterações de dados, rotas ou percentagens. Restantes tabelas e contexto modalidade/época pendentes. |
| 2026-09-10 | UX-P1 transversal | Navegação comum em Logística, Loja, Patrocínios e Configurações; tabelas adaptáveis em Logística, Patrocínios e Treinos, campos identificados e ações preservadas; filtros sem colunas fixas excessivas. | `ModuleTabsList`; `table.tsx`; `app.css`; `responsive-table-browser.mjs` | TypeScript, lint, testes de componentes e build locais verdes. Gate de browser a 320/375/768/1280/1920 px acrescentado à CI; download local do Chromium indisponível. Restantes tabelas e validação funcional profunda pendentes. Sem alterações de dados, rotas, permissões ou percentagens. |
| 2026-09-10 | Desportivo / Navegação | Navegação comum com sete destinos canónicos e filtragem pelas permissões das rotas; largura total por defeito no layout administrativo, sem botão nem estado de Maximizar/Repor menu, com menu principal acessível e adaptação automática ao telemóvel; retirada do menu duplicado de Treinos e Biblioteca contextual preservada. | `SportsNavigation.php`; `SportsNavigation.tsx`; `AuthenticatedLayout`; PR #341 | PR #341 integrada e publicada; CI e deployment verdes. Contexto global modalidade/época e normalização interna dos restantes ecrãs pendentes; sem migrations ou mudanças de dados. |
| 2026-09-10 | Frontend / Conceito visual | Mockup conceptual aprovado; preservar linguagem visual do ClubOS. PR #341 substitui grelha fixa por tabs flexíveis sem scroll horizontal. | `ModuleTabsList`; contrato visual | CI e QA visual pendentes. Contexto global real e normalização interna por implementar; percentagens inalteradas. |
| 2026-09-10 | Frontend / Navegação | Corrige a proposta de scroll horizontal da PR #341: separadores em grelha responsiva, altura automática, rótulos com quebra e alvos de 44 px. | `ModuleTabsList.tsx`; `ModuleTabsList.test.tsx`; contrato de arquitetura | Sem alterações funcionais de backend; nova CI e QA visual pendentes. Percentagens inalteradas. |
| 2026-09-10 | Frontend / UX transversal | UX-P0 inicia a normalização administrativa: limite global de erros, diálogos contidos no viewport, deteção correta do módulo ativo e tabs com URL/back-forward em Membros, Eventos, Financeiro e Comunicação. Regista também o contrato de ownership, navegação e sequência da refatoração global. | PR #339; CI #1192; `ApplicationErrorBoundary`; `useUrlTab`; `AuthenticatedLayout`; `dialog.tsx`; `docs/architecture/admin_ui_navigation_foundation.md` | CI integral verde em Laravel, PostgreSQL concorrente, TypeScript, lint, Vitest, build e Playwright multi-browser/mobile. Merge e deploy pendentes; sem migrations, dados ou alteração de regras de negócio. |
| 2026-09-09 | Desportivo / Estrutura | Corrige RangeError no render de datas ISO serializadas pelo Laravel: normalização de data civil, sem conversão de fuso e fallback para datas inválidas. | `Estrutura/formatStructureDate.ts`; teste Vitest de regressão | Erro original reproduzido em Node; 30 verificações em 3 fusos passaram. CI/build e validação autenticada em produção pendentes; sem alterações de dados. |
| 2026-09-09 | Eventos / Portal / Comunicação / Família | Separa público-alvo de escalão e materializa uma classificação explícita e combinável para todos, atletas, encarregados de educação e outros utilizadores. A mesma resolução canónica alimenta a visibilidade no Portal e o source técnico `event_audience` da Comunicação; eventos recorrentes herdam a classificação e os registos existentes recebem backfill conservador. | PR #337; CI #1187/#1188; merge `c8940e65229b05072a4c9a2b554df950c913fe0e`; `EventAudienceResolver`; `EventAudienceTargetingTest`; migration `2026_09_09_150000` | Integrado e deployado na Oracle VM; 1906 testes Laravel, PostgreSQL concorrente, TypeScript/lint/Vitest/build, Playwright multi-browser/mobile/acessibilidade, migration, audits produtivos e healthchecks verdes. Eventos 76% → 80%. |
| 2026-09-09 | Eventos / UX / Validação | Corrige o silêncio no popup de criação/edição e o bloqueio real de eventos simples: monta notificações globais, mantém erros legíveis no modal, valida datas/recorrência antes do POST, exclui metadados de recorrência quando desligada, foca o primeiro campo inválido e reorganiza as grelhas para mobile. | PR #336; CI #1181/#1182/#1183; merge `179f613f28641a89ad78603ad426e38e4dec4151`; testes frontend e payload browser backend | Integrado e deployado na Oracle VM; 1901 testes Laravel, PostgreSQL concorrente, TypeScript/lint/Vitest/build, Playwright multi-browser/mobile/acessibilidade e healthchecks produtivos verdes. |
| 2026-09-09 | Logística / Loja / Catálogo / Inventário | H5f fixa duas experiências sobre uma fonte de verdade: ownership explícito de campos, elegibilidade única de venda, stock apenas por ledger, categorias/custos canónicos, destaques únicos, estados de encomenda monotónicos e proteção fail-closed para variantes. Remove implementações legacy sem consumidores. | PR #335; CI #1177/#1178; merge `eb4af3bd56f98a59a552206cdcb1c1e92c02098e`; `docs/architecture/logistica_loja_canonical_boundaries.md` | Integrado e deployado automaticamente; validação, concorrência PostgreSQL, browser QA e job de produção verdes. |
| 2026-09-09 | Logística / Stock / UX | O registo manual de movimentos passa a manter a ação visível durante o scroll do mapa de artigos, contém o modal no viewport e limita listas Select ao espaço disponível com scroll próprio. | `resources/js/Pages/Logistica/Index.tsx`; `resources/js/Components/ui/select.tsx`; cenário Playwright `keeps stock actions visible and long article selections inside the viewport` | Implementado localmente com fixtures determinísticas para listas longas; pendente de validação runtime multi-browser na CI. |
| 2026-09-08 | Configurações / Logística / UX | O formulário de criação e edição de Artigos passa a usar um modal limitado ao viewport, com cabeçalho e ações sempre acessíveis, scroll interno e campos agrupados responsivamente por identificação, stock, disponibilidade e detalhes. | `resources/js/Pages/Configuracoes/Index.tsx`; cenário Playwright `keeps the logistics article form usable inside every viewport` | TypeScript, lint e build locais verdes; cenário registado para Chrome/Firefox/Safari desktop e Pixel 7/iPhone 14, pendente de execução runtime na CI por ausência de PHP local. |
| 2026-09-08 | Portal / Autenticação / PWA | H7a inicia onboarding acessível: convite dedicado de 72 h, ativação simples, login automático, estado de acesso em Membros, entrada `/app` e instalação do ícone apresentada como opção com browser sempre disponível. | `MemberAccessActivationController`; `PlatformAccessService`; `MemberAccessOnboardingTest`; `onboarding.spec.ts`; TypeScript/lint/Vitest/build locais verdes | Em validação; falta runtime Laravel/CI, migration PostgreSQL, entregabilidade real e QA em Safari iOS/Chrome Android antes de integração/deploy. |
| 2026-09-04 | Website / Infraestrutura / Domínio / Deploy | Fixado o contrato de entrada pública: `bscn.pt` serve o website em `/`, `/login` mantém a entrada ClubOS e `www.bscn.pt` preserva os caminhos web por 301 para o canónico antes de renderizar Inertia, eliminando a página branca causada por módulos cross-origin. O healthcheck valida os três caminhos, TLS do alias e recusa `APP_URL` com `www`. O primeiro deploy reverteu porque exigia incorretamente 301 em `/up`; como esta rota técnica fica fora do middleware web, a validação foi corrigida para aceitar o seu `HTTP 200` direto no alias. | `ForceAppUrl`; `CanonicalDomainRedirectTest`; `bin/remote-healthcheck.sh`; `CanonicalDomainHealthcheckTest`; `docs/deploy/nginx-bscn-canonical.conf` | Defesa aplicacional preparada sem tocar em DNS/Cloudflare; funciona mesmo antes do hardening Nginx. A VM deve manter o certificado SAN para ambos os nomes e aplicar também o virtual host versionado. |
| 2026-09-03 | Comunicação / Redes sociais / Segurança | H6d integra Facebook/Instagram como canais do pipeline canónico, acrescenta credenciais cifradas e validação nas Definições, compositor social, publicação/agendamento assíncrono, retries, IDs externos e webhooks Meta assinados/minimizados. | PR #315; CI #1117/#1118; merge `cbc879eb320a42a691b3fd1c1a14be50b2810c00`; artifact `communication-async-pipeline-readiness-cbc879eb320a42a691b3fd1c1a14be50b2810c00` | Integrado e deployado; schema H6d completo, 0 contas/prontas/campanhas/eventos sociais e 0 críticos. Credenciais reais e subscrição de callbacks permanecem ação operacional posterior; sem elas tudo fica fail-closed. Comunicação 80% → 87%; H6e é o próximo lote. |
| 2026-09-03 | Comunicação / Segurança / Infraestrutura | H6c extrai adapters de email/SMS/push, exige referências externas rastreáveis e introduz callbacks HMAC anti-replay com eventos minimizados, idempotentes e transições monotónicas. | PR #313; CI #1113/#1114; merge `6cd2103e0897ac8f7909676e9e728e134826e709`; artifact `communication-async-pipeline-readiness-6cd2103e0897ac8f7909676e9e728e134826e709` | Integrado e deployado; schema H6c completo, 0 eventos/unmatched, 0 críticos/retries/esgotamentos/leases. Secrets dos três providers ausentes e callbacks fail-closed até ativação real. Comunicação 75% → 80%; H6d é o próximo lote. |
| 2026-09-03 | Comunicação / Financeiro / Eventos / Logística / Desportivo | H6b substitui entregas inline das automações e do gateway Desportivo por campanha-outbox + job após commit, preserva preferências/origens/idempotência e recupera campanhas automáticas sem entrega. | PR #311; CI #1109/#1110; merge `407ee6f825bbdadba27b6d02f95d2bba18a802c8`; artifact `communication-async-pipeline-readiness-407ee6f825bbdadba27b6d02f95d2bba18a802c8` | Integrado e deployado; audit v2 com schema completo, 0 automações sem dispatch, 0 outbox recuperável, 0 retries/esgotamentos/leases e 0 críticos. Mantém 65 campanhas/123 entregas/7991 destinatários legacy e 1 agenda legacy protegida. Comunicação 70% → 75%; H6c é o próximo lote. |
| 2026-09-03 | Comunicação / Infraestrutura | H6a cria dispatcher de agendamentos/retries, attempts persistentes, leases, idempotência campanha→canal→destinatário, provider IDs, proteção de agendas legacy, observabilidade UI e audit produtivo agregado. | PR #309; CI #1104/#1105; merge `da108ba6d4df33a216c5584ce28f8a3fe939ce67`; artifact `communication-async-pipeline-readiness-da108ba6d4df33a216c5584ce28f8a3fe939ce67` | Integrado e deployado; schema completo, zero críticos/retries/esgotamentos/leases, 65 campanhas/123 entregas/7991 destinatários legacy e 1 agenda legacy protegida para revisão. Queue ativa `database`; Redis configurado mas sem cutover implícito. H6b é o próximo lote. |
| 2026-09-03 | Logística / Inventário / Financeiro / Desportivo | H5e fecha capacidades do catálogo, elegibilidade backend, locks e retries idempotentes em requisições/entregas/empréstimos/compras, preserva a identidade estruturada Desportivo→Logística e acrescenta audit agregado produtivo. | PR #307; CI #1099/#1100; merge `c030d44e53987b098eca3d5a7b61fff8d0f5269e`; artifact `internal-logistics-lifecycle-readiness-c030d44e53987b098eca3d5a7b61fff8d0f5269e` | Integrado e deployado; schema completo, 1 compra histórica medida, 0 requisições/empréstimos, 0 divergências financeiras e 0 críticos/warnings/ações; audit read-only sem mutação. H5 concluído e H6 é o próximo lote. |
| 2026-09-03 | Loja / Financeiro / Fiscal / Inventário | H5d cria devolução integral pós-entrega em duas fases quando existe documento fiscal: nota de crédito Wintouch primeiro, depois reversão histórica e reposição idempotente de stock. | PR #305; CI #1092/#1095; merge `b178ec5426f78a845995e5173d3a60179d06b7d9`; artifact `store-logistics-lifecycle-readiness-6a0aa5d1ec8003613138931ad790654f7ac0f037` | Integrado e deployado; schema H5d presente, 0 devoluções incoerentes, 0 desequilíbrios, 0 críticos/warnings/ações. H5e é o próximo lote ativo. |
| 2026-09-02 | Loja / Financeiro / Fiscal | H5c projeta pagamento, saldo e pedido fiscal da `Invoice` no estado composto da encomenda; prova parcial→pago→pedido Wintouch→documento externo sem mutar o estado logístico nem criar efeitos paralelos. | PR #303; CI #1088/#1089; merge `e7ddd8884d095bda5adf521444f0af2bbb487031`; artifact `store-logistics-lifecycle-readiness-e7ddd8884d095bda5adf521444f0af2bbb487031` | Integrado e deployado; 1 encomenda/1 item legacy, 0 incoerências de pagamento/fiscal, 0 saídas ausentes/duplicadas e 0 críticos/warnings/ações. H5d segue para reversão/devolução posterior à entrega. |
| 2026-09-02 | Loja / Financeiro / Inventário | H5b cria uma `Invoice` canónica e idempotente por encomenda, com beneficiário, itens e centro de custo estruturados; remove o `Movement` paralelo das novas entregas e mantém a saída física apenas no checkout. | PR #301; CI #1084/#1085; merge `854624bc2f91829555f70c6dbff0a58a6f2c8067`; artifact `store-logistics-lifecycle-readiness-854624bc2f91829555f70c6dbff0a58a6f2c8067` | Integrado e deployado com índice parcial de idempotência; 1 encomenda/1 item legacy, 0 ligações inválidas, 0 divergências, 0 saídas ausentes/duplicadas e 0 críticos/warnings/ações. H5c avança para projeção de pagamento + fiscal. |
| 2026-09-02 | Loja / Inventário / Logística | H5a fecha cancelamento pré-entrega com reposição atómica/idempotente de produto+variante, estados cancelado/entregue terminais, audit v2 e recolha produtiva agregada. | PR #299; CI #1079/#1080; merge `7e43de1370b787965be6ce1a5714c9976a35b983`; `CancelStoreOrderStockAction`; artifact `store-logistics-lifecycle-readiness-7e43de1370b787965be6ce1a5714c9976a35b983` | Integrado e deployado sem migration/backfill/mutação; 1 encomenda/1 item, 0 cancelamentos desequilibrados, 0 saídas ausentes/duplicadas, 0 críticos/warnings/ações. H5b avança para `Invoice` + `PaymentAllocationService` + fiscal manual. |
| 2026-09-02 | Fiscal / Wintouch | H4 fixa `manual_wintouch` como modo produtivo, bloqueia emissão automática fora de `provider_api`, remove a abstração provider duplicada e acrescenta audit agregado de prontidão ao pós-deploy. | PR #297; CI #1073/#1074; merge `45bba97e96e99db5ca2c5ef8e512c7e3f2d1a8b7`; `FiscalOperationalReadinessCommandTest`; artifact produtivo fiscal | Integrado e deployado, sem migration/mutação; `ready=true`, zero críticos, zero adapters, 7/7 rotas, 132 pedidos medidos, 125 pendentes, 108 prontos, zero emitidos registados e 126 warnings operacionais. |
| 2026-09-02 | Desportivo / Análise e legacy | H3g fecha reporting read-only sobre fontes canónicas, remove a cadeia Performance/KeyValue órfã e torna `cleanup_closed=true` um gate produtivo obrigatório, preservando tabelas/dados owned por Eventos. | PR #295; CI #1069/#1070; merge `a971df9e189be56f6e59f526764611511f743868`; `SportsAnalysisWorkspaceFunctionalTest`; artifact produtivo Desportivo | Integrado e deployado; H3 fechado, 3/3 candidatos removidos, zero bloqueios/reconciliação pendente e estruturas Eventos preservadas. |
| 2026-09-02 | Desportivo / Portal | H3f fixa agenda, `training_athletes` e resultados como projeções do atleta/clube autorizados, remove writes implícitos em GET e conserva `competition_id` nos eventos projetados. | PR #292; CI #1063/#1064; merge `48afd2173d41996ae7bf95ddc8ae3ad831ef448c`; `PortalSportsProjectionContractTest` | Integrado e deployado através da recuperação de infraestrutura #293/#1066; H3g avança para reporting + cleanup legacy. |
| 2026-09-02 | Infraestrutura / Deploy | O runner passou a entregar o commit privado à VM por Git bundle completo e verificado, eliminando credenciais GitHub persistentes na VM sem alterar releases atómicas, healthchecks ou rollback. | PR #293; CI #1065/#1066; merge `4f6425e77a10b3d63abfd719ef92db66a4b623dd`; deploy e quatro auditorias produtivas verdes | Incidente de autenticação do CI #1064 resolvido; produção atualizada e transporte privado endurecido. |
| 2026-09-02 | Desportivo / Competições e Resultados | H3e prova a continuidade `competition → prova → inscrição → resultado`, gravação idempotente pelo par prova/atleta e isolamento das APIs por clube. | PR #291; CI #1060/#1061; merge `be1d246701435429814572ca343f7de443aa79ea`; `CompetitionToResultsContractTest` | Integrado e deployado; H3f avança para o Portal operacional. |
| 2026-09-01 | Desportivo / Live | H3d implementa atleta(s) → linha, cronómetros paralelos com faixa fixa, persistência de tempos por distância unitária, histórico visível, validação temporal e progressão automática serializada por repetição/linha. | PR #289; CI #1053/#1054; merge `34215d02e0feacc3a81108d1d1e8cfe7c65e6b2b`; `SportsLiveWorkspaceFunctionalTest`; npm audit 0 | Integrado e deployado. A advisory transitiva que bloqueou as primeiras execuções foi corrigida no lockfile; H3e avança para Competições → Resultados. |
| 2026-09-01 | Desportivo / Treino e Cais | H3c prova que preparação, leitura no Cais e atualização de presença partilham o mesmo `training_athletes`, incluindo a semântica `atrasado` + presente e unicidade por atleta/sessão. | PR #287; CI #1047/#1048; merge `5549b05765d193e34a9401ae88eac17ea8a050b3`; `TrainingToCaisAttendanceContractTest` | Integrado e deployado. Os testes sensíveis à viragem de mês/época ficaram determinísticos; H3d avança para Live → métricas/splits. |
| 2026-09-01 | Desportivo / Planeamento | H3b prova o snapshot imutável de uma versão de plano na sessão e nas séries, sem dual writes. | PR #286; CI #1044/#1045; merge `f038b07446495e37ae2bc032ef8cd29097d7e7c7` | Integrado e deployado; H3c avança para Treino → Cais → Presenças. |
| 2026-09-01 | Desportivo / Contract | H3a fixou workspaces, data spine, fontes legacy proibidas e gates ponta a ponta no contract canónico. | PR #285; CI #1042/#1043; merge `f06b53922905bea4234b28c89a02a59caca3ff49` | Integrado e deployado; H3b avançou para Planeamento → Treino. |
| 2026-09-01 | Rotas / Fallback público | H2.5v isolou o fallback final em `routes/public/web_fallback.php`, preservando posição, action, nome e route cache. | PR #284; CI #1039/#1040; merge `48382ba0b715e908834897966e71872f2e3f9b61` | Integrado e deployado; H2.5 fechado com 52 linhas no compositor, zero imports de controllers e topologia sem drift. |
| 2026-09-01 | Rotas / Financeiro compat | H2.5u isolou o POST financeiro de eliminação compatível em `routes/compat/web_finance_delete.php`, na posição e com os gates originais. | PR #283; CI #1033/#1034; merge `0c55aa2425ac5b7f103b4d221bd78f0e34016560` | Integrado e deployado; 517 rotas, 491 nomes, 36/36 módulos e 23 redirects preservados. H2.5v avançou para o fallback. |
| 2026-08-31 | Rotas / Financeiro fiscal | H2.5t extraiu o índice anterior de pedidos fiscais para um módulo próprio na posição original entre Portal e Membros, preservando os dois gates financeiros. | PR #281; CI #1028/#1029; merge `f4da7ca5f82d66ee622e97a88a0a03225fd7d734`; artifact `web-route-topology-f4da7ca5f82d66ee622e97a88a0a03225fd7d734` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 36/36 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. `routes/web.php` ficou com 56 linhas, 2 declarações diretas e 2 imports. H2.5u avança para o POST financeiro de compatibilidade. |
| 2026-08-31 | Rotas / Dashboard | H2.5s extraiu a rota autenticada de Dashboard para um módulo próprio, preservando o despacho por perfil e mantendo deliberadamente ausente `module.access:inicio`. | PR #279; CI #1024/#1025; merge `1e4403f9b146f5f44744d70633bb7a3b17238312`; artifact `web-route-topology-1e4403f9b146f5f44744d70633bb7a3b17238312` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 35/35 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. `routes/web.php` ficou com 59 linhas, 3 declarações diretas e 3 imports. H2.5t avança para o índice fiscal anterior. |
| 2026-08-31 | Rotas / Perfil | H2.5r moveu as três rotas autenticadas de perfil para a fronteira existente `routes/auth.php`, preservando a posição de carregamento e adicionando regressão explícita de URI, método, action e middleware. | PR #277; CI #1020/#1021; merge `47eb0f44255ddcff4e803134cb7dbc0f9b698139`; artifact `web-route-topology-47eb0f44255ddcff4e803134cb7dbc0f9b698139` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 34/34 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. `routes/web.php` ficou com 64 linhas, 4 declarações diretas e 4 imports. H2.5s avança para o dashboard autenticado. |
| 2026-08-31 | Rotas / Website e PWA | H2.5q extraiu as sete declarações públicas iniciais de PWA, website e formulários para um décimo sexto módulo controlado, preservando allowlist, constraints e throttles e adicionando gate explícito para 34 módulos carregados. | PR #275; CI #1016/#1017; merge `36f120df03c2b79f547e3e9432b52d959f625347`; artifact `web-route-topology-36f120df03c2b79f547e3e9432b52d959f625347` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 34/34 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. `routes/web.php` ficou com 71 linhas, 7 declarações diretas e 5 imports. H2.5r avança para o perfil autenticado. |
| 2026-08-31 | Rotas / Financeiro | H2.5p extraiu as 36 declarações administrativas complementares de transações, categorias, movimentos, extratos e pedidos fiscais para um décimo quinto módulo controlado, preservando gates e permissões e adicionando gate explícito para 33 módulos carregados. | PR #273; CI #1012/#1013; merge `87736de584459ef0875d0a7029ffed1097a6ab4b`; artifact `web-route-topology-87736de584459ef0875d0a7029ffed1097a6ab4b` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 33/33 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. `routes/web.php` ficou com 117 linhas, 14 declarações diretas e 6 imports. H2.5q avança para a fronteira pública/PWA inicial. |
| 2026-08-31 | Rotas / Desportivo | H2.5o extraiu os quatro resources administrativos desportivos adicionais para um décimo quarto módulo controlado, preservando o resource parcial de membros-equipa e adicionando gate explícito para 32 módulos carregados. | PR #271; CI #1008/#1009; merge `c24d1a63d68a98ef0208b7dcd4c64e04444ee9a0`; artifact `web-route-topology-c24d1a63d68a98ef0208b7dcd4c64e04444ee9a0` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 32/32 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. `routes/web.php` ficou com 180 linhas, 50 declarações diretas e 8 imports. H2.5p avança para o bloco financeiro complementar. |
| 2026-08-31 | Rotas / Marketing | H2.5n extraiu a declaração source do resource CRUD administrativo de Marketing para um décimo terceiro módulo controlado, preservando o gate de módulo e adicionando gate explícito para 31 módulos carregados. | PR #269; CI #1004/#1005; merge `7059250383007c8451a59d056f959fee67ecb7ab`; artifact `web-route-topology-7059250383007c8451a59d056f959fee67ecb7ab` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 31/31 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. H2.5o avança para os resources desportivos adicionais. |
| 2026-08-30 | Rotas / Comunicação | H2.5m extraiu as 25 rotas administrativas de Comunicação para um décimo segundo módulo controlado, preservando os gates de módulo e adicionando gate explícito para 30 módulos carregados. | PR #267; CI #1000/#1001; merge `de8256287046bc8db1de2005ff712b47a5426fbd`; artifact `web-route-topology-de8256287046bc8db1de2005ff712b47a5426fbd` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 30/30 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. H2.5n avança para Marketing. |
| 2026-08-30 | Rotas / Patrocínios | H2.5l extraiu as 5 declarações administrativas de Patrocínios para um décimo primeiro módulo controlado, preservando os gates de módulo e adicionando gate explícito para 29 módulos carregados. | PR #265; CI #996/#997; merge `d295f5d24b248881a84cbcd63081afb73cf8640e`; artifact `web-route-topology-d295f5d24b248881a84cbcd63081afb73cf8640e` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 29/29 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. H2.5m avança para Comunicação. |
| 2026-08-30 | Rotas / Loja | H2.5k extraiu as 9 rotas administrativas de leitura da Loja para um décimo módulo controlado, preservando gate e prefixo nominal, adicionando gate explícito para 28 módulos carregados e fechando o último candidato literal `GET /` do monólito. | PR #263; CI diagnóstica #990; CI #992/#993; merge `d4a825ca26e1323aade7d30e497f2c08c49b394f`; artifact `web-route-topology-d4a825ca26e1323aade7d30e497f2c08c49b394f` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 28/28 módulos, 23 redirects, 0 referências aos aliases retirados e 0 candidatos literais. H2.5l avança para Patrocínios. |
| 2026-08-30 | Rotas / Logística | H2.5j extraiu as 15 rotas administrativas contíguas de Logística para um nono módulo controlado, preservando o gate de módulo e adicionando gate explícito para 27 módulos carregados. | PR #261; CI #986/#987; merge `a729ea5ec9a7dd38cbac10faa8e4a7174524e146`; artifact `web-route-topology-a729ea5ec9a7dd38cbac10faa8e4a7174524e146` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 27/27 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5k avança para Loja administrativa. |
| 2026-08-30 | Rotas / Financeiro | H2.5i extraiu as 30 rotas contíguas do núcleo financeiro administrativo para um oitavo módulo controlado, preservando gates, permissões e constraints e adicionando gate explícito para 26 módulos carregados. | PR #259; CI #982/#983; merge `007e6f575ba3ca67a21c7e85f9b75f3e91d474bc`; artifact `web-route-topology-007e6f575ba3ca67a21c7e85f9b75f3e91d474bc` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 26/26 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5j avança para a fronteira administrativa de Logística. |
| 2026-08-30 | Rotas / Desportivo | H2.5h extraiu as 29 rotas administrativas gerais de Desportivo para um sétimo módulo controlado, preservando permissões e adicionando gate explícito para 25 módulos carregados. | PR #257; CI #978/#979; merge `7757284cf574e085d821d82902c2286f9a199e4b`; artifact `web-route-topology-7757284cf574e085d821d82902c2286f9a199e4b` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 25/25 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5i avança para o núcleo financeiro administrativo contíguo. |
| 2026-08-30 | Rotas / Eventos | H2.5g extraiu o resource administrativo, participantes e estatísticas para um sexto módulo, preservando permissões e adicionando gate explícito para 24 módulos carregados. | PR #255; CI #974/#975; merge `f0677dae409acef611d6a76dbe7c96b1e87d6fd8`; artifact `web-route-topology-f0677dae409acef611d6a76dbe7c96b1e87d6fd8` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 24/24 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5h avança para a fronteira administrativa geral de Desportivo. |
| 2026-08-30 | Rotas / Membros | H2.5f extraiu o resource administrativo, importação, relações familiares, documentos e envio de acesso para um quinto módulo, preservando permissões e adicionando gate explícito para 23 módulos carregados. | PR #253; CI #970/#971; merge `82e78ed0a49af8fd5c5efee52890ce95458cf6f1`; artifact `web-route-topology-82e78ed0a49af8fd5c5efee52890ce95458cf6f1` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 23/23 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5g avança para Eventos administrativos. |
| 2026-08-29 | Rotas / Website | H2.5e extraiu as 16 rotas administrativas de Website e o redirect autenticado `website-redes` para um quarto módulo, preservando permissões e adicionando gate explícito para 22 módulos carregados. | PR #251; CI #966/#967; merge `eeb1f4c5e183fdf139dde3d571b114fba1034c87`; artifact `web-route-topology-eeb1f4c5e183fdf139dde3d571b114fba1034c87` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 22/22 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5f avança para Membros administrativos. |
| 2026-08-29 | Rotas / Configurações | H2.5d extraiu as 68 rotas de Configurações para um terceiro módulo, preservando o grupo de acesso e adicionando gate explícito para 21 módulos carregados. | PR #249; CI #962/#963; merge `5eb015e7e87e61819d7db5917c858aa840176a19`; artifact `web-route-topology-5eb015e7e87e61819d7db5917c858aa840176a19` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 21/21 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5e avança para Website administrativo. |
| 2026-08-29 | Rotas / Portal | H2.5c confirmou zero consumidores dos dois aliases shadowed, retirou as declarações mortas e extraiu Portal/Loja/Família para um segundo módulo, com gate permanente contra reintrodução. | PR #247; CI #958/#959; merge `3536f70d31d27f0d512d5293f03b7c33e5f575e4`; artifact `web-route-topology-3536f70d31d27f0d512d5293f03b7c33e5f575e4` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 20/20 módulos, 23 redirects, 0 referências aos aliases retirados e 1/1 candidato classificado. H2.5d avança para Configurações. |
| 2026-08-29 | Rotas / Legacy transversal | H2.5b extraiu os 22 redirects ingleses para um módulo dedicado, migrou todos os consumidores first-party para URLs canónicas e classificou os três candidatos duplicados sem alterar o router efetivo. | PR #245; CI #954/#955; merge `3940b30138d823b843d0410bf982cd1791f32150`; artifact `web-route-topology-3940b30138d823b843d0410bf982cd1791f32150` | Integrado e deployado; hash preservado, 517 rotas, 491 nomes, 19/19 módulos, 23 redirects, 0 consumidores internos e 0 candidatos por classificar. H2.5c avança para aliases shadowed e segundo lote modular. |
| 2026-08-29 | Rotas / Legacy transversal | H2.5a instalou auditoria read-only e contract SHA-256 da topologia web, incluindo ordem, lookup nominal, middleware, constraints, fallback, redirects, consumidores legacy e ficheiros modulares. | PR #243; CI #950/#951; merge `358667428714cf8d293c87469a558763e237a531`; artifact `web-route-topology-358667428714cf8d293c87469a558763e237a531` | Integrado e deployado; 517 rotas, 491 nomes, 18/18 módulos carregados e fallback único. H2.5b pode iniciar a primeira extração controlada, preservando o contract e classificando os candidatos duplicados. |
| 2026-08-29 | Inventário / Loja | H2.4b acrescentou a dimensão nullable de variante ao ledger, tornou produto+variante atómicos, converteu baixas e ajustes manuais para o boundary canónico e eliminou os dois writers diretos. | PR #241; CI #944/#945; merge `f8ce467a51c6d605fc3fb62f0fc64585614e1106`; artifact `variant-stock-production-readiness-f8ce467a51c6d605fc3fb62f0fc64585614e1106` | Integrado e deployado; coluna presente, 0 writers diretos, 0 inconsistências e nenhum backfill necessário. Frente estrutural encerrada; H2.5a avança para legacy transversal e rotas modulares. |
| 2026-08-29 | Inventário / Loja | H2.4a instalou auditoria produtiva agregada/read-only para stock por variante e confirmou ausência total de variantes e histórico associado. | PR #239; CI #938/#939; merge `6972a7aa9e859afe0764c2242b143aa83d110b84`; artifact `variant-stock-production-readiness-6972a7aa9e859afe0764c2242b143aa83d110b84` | Deployado; 0 variantes, 0 incoerências, 2 writers diretos conhecidos e `ready_for_design=true`. H2.4b avança sem backfill. |
| 2026-08-29 | Membros / Família / EE | H2.3d removeu fisicamente `user_relationships` e os mirrors JSON, retirou código/rotas/auditors de transição e instalou o gate permanente `members:audit-family-final-schema`. | PR #237; CI #933/#934; merge `d7701cbe05c62b994643c6c91cf859fc199787a2`; artifact `family-final-schema-d7701cbe05c62b994643c6c91cf859fc199787a2` | Integrado e deployado na Oracle VM; produção confirma 3/3 estruturas canónicas, zero legacy e `ready=true`. Frente estrutural encerrada; prioridade H2 passa para stock por variante. |
| 2026-08-29 | Membros / Família / EE | H2.3c executou em produção os audits minimizados e confirmou readiness integral: `user_relationships` vazio; 12/12 pares JSON cobertos; zero consumers, uncovered, invalid e self-reference. | PR #236; CI #930/#931; merge `1489e01d82e407926edb332b51ae9a248849067b`; artifacts `family-legacy-relationships-production-readiness-*` e `family-json-mirrors-production-readiness-*` | Deployado e aprovado para contract físico; não é necessário backfill. H2.3d remove as estruturas aposentadas e instala o gate final de schema. |
| 2026-08-29 | Membros / Família / EE | H2.3b removeu consumidores runtime dos mirrors JSON, convergiu edição/leitura em `user_guardian`/`familia_user` e eliminou a reconciliação destrutiva ao abrir fichas. | PR #235; CI #928/#929; merge `c8e8a36073b45c5ed49abd7702ec8fd93db83c59`; `FamilyRelationshipService`; `FamilyRuntimeCanonicalCutoverTest`; `FamilyCanonicalBulkReplacementTest` | Integrado e deployado na Oracle VM. H2.3c recolhe agora evidência produtiva minimizada; não existe autorização para drop até os resultados reais estarem limpos. |
| 2026-08-29 | Membros / Família / EE | H2.3a iniciou o cutover dos mirrors JSON: serviço canónico deixa de escrever JSON, mirrors deixam de ser mass-assignable e auditor read-only mede consumidores/cobertura; E2E accessibility estabilizado sem silenciar regras. | PR #232; CI #924/#925; merge `c606daeffadfc07b000d1448293379e4d821e13a`; `FamilyJsonMirrorAuditor`; `AuditFamilyJsonMirrorsCommand`; `tests/e2e/authenticated-access.spec.ts` | Integrado e deployado na Oracle VM; a H2.3b retirou depois os consumidores runtime restantes. |
| 2026-08-29 | CI / Segurança | Retry seguro no Composer audit após timeout transitório do Packagist: repete apenas resposta técnica inválida e continua fail-closed para advisories e indisponibilidade persistente. | PR #233; merge `c68903abefcf1ca5a719f1c421dd1346f42f3cd8`; CI #921 | Integrado e deployado; baseline Composer continua 0 advisories sem bypass de segurança. |
| 2026-08-28 | Membros / Família / EE | H2.2 neutralizou `user_relationships`: runtime legacy responde 410 e auditor read-only mede cobertura pela estrutura canónica. | PR #231; merge `ef9ae22b820cdd8eec940f1a618ca01707c98897`; `FamilyLegacyRelationshipAuditor`; `LegacyMemberRelationshipRuntimeRetirementTest` | Integrado e em produção; limpeza física fica condicionada a auditoria de dados. |
| 2026-08-28 | Membros / Família / EE | H2.1 introduziu boundary canónico de escrita e regras determinísticas entre `user_guardian` e `familia_user`, sem inventar agregados familiares. | PR #230; CI #905/#906; merge `deee18a7fadb0288efafd67306471e8b8c849075`; `FamilyRelationshipServiceCanonicalWriteTest` | Integrado e deployado; base para H2.2/H2.3. |
| 2026-08-28 | QA / Frontend autenticado | H1.18 acrescentou fixtures determinísticas, autenticação/sessão real, recuperação de password, WCAG/overflow no Dashboard e navegação core para Membros, Desportivo, Eventos, Financeiro e Configurações nos cinco perfis Playwright. | PR #228; CI #900/#901; merge `34ad7cb1b59c79b946584aa6fd58c908b8fd4154`; `tests/e2e/authenticated-access.spec.ts`; `docs/qa/FRONTEND_QA_MATRIX.md` | Integrado em `main`; falta cobertura profunda por perfil, workspace, tablet e operações críticas dentro dos workstreams funcionais. |
| 2026-08-28 | Desportivo / Análise | Hardening da workspace transversal: métricas Cais + Live com proveniência separada, agregação de grupos em batch, splits competitivos expansíveis, export CSV e retirada dos endpoints legacy Performance do routing ativo. | PR #227; CI #898; merge `5932732b8777e0055e0e15c101b5eae7bcbb8adb`; `SportsAnalysisWorkspaceService`; `SportsAnalysisWorkspaceFunctionalTest`; `docs/modules/desportivo_analysis_workspace.md` | Integrado em `main`, sem migrations; Análise permanece read-only e o cleanup físico do legacy residual fica para workstream controlado. |
| 2026-08-28 | QA / Frontend | H1.17 criou o baseline automático de lint, unit/component, multi-browser/mobile E2E e acessibilidade, tornando o browser QA dependência do deploy. | PR #225; CI técnica #875; `docs/qa/FRONTEND_QA_MATRIX.md`; `playwright.config.ts`; `vitest.config.ts`; `eslint.config.js` | Tooling transversal fechado; cobertura deve crescer por fluxo/módulo sem enfraquecer os gates. |
| 2026-08-28 | Infraestrutura / DR | H1.16 colocou em produção probes least-privilege e verificação read-only de Bucket Lock, separando data plane S3 de control plane Cloudflare. | PR #224; CI #870; merge `55989937458271b0348c5cd7818c6c83acb171f1`; `scripts/ops/dr/probe-r2-access.sh` | Código/deploy concluído; rotação real e Bucket Locks na conta Cloudflare permanecem pendência operacional externa. |
| 2026-08-27 | QA / Dependências npm | H1.15 substituiu `xlsx` 0.18.5 pela release oficial SheetJS CE 0.20.3 vendorizada, preservando XLSX/XLS/ODS/CSV/HTML e eliminando a última vulnerabilidade npm residual. | PR #223; `vendor/xlsx-0.20.3.tgz`; `scripts/qa/xlsx-import-contract.mjs`; `scripts/qa/npm-audit-ratchet.mjs` | npm audit e ratchet fechados em 0 vulnerabilidades; resta R2 hardening e QA frontend em H1. |
| 2026-08-26 | QA / Framework / Composer | H1.14 elevou Laravel 11 para Laravel 13.29.0, preservou UUIDv4 nos modelos e eliminou os 3 advisories Composer residuais. | PR #222; CI #852/#853; merge `99ba31100620754167053e4251ee0f97da282dc6` | Integrado e deployado na Oracle VM; Composer ratchet fechado em 0 advisories. |
| 2026-08-26 | QA / TypeScript / Banco | H1.13 fechou os 16 diagnósticos finais de `BancoTab.tsx`, alinhando contratos locais de rotas, centros de custo e origem `movement`, reduzindo a dívida TypeScript de 16 erros/1 ficheiro para 0 erros/0 ficheiros sem alterar regras financeiras. | PR #220; CI #829/#833; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Ratchet TypeScript fechado em 0/0; deixa de existir dívida TypeScript aceite no CI. |
| 2026-08-24 | QA / TypeScript / Faturas | H1.12 fechou os 6 diagnósticos de `FaturasTab.tsx`, substituindo helpers residuais e alinhando `user_id` com o guard já existente, reduzindo a dívida de 22 erros/2 ficheiros para 16 erros/1 ficheiro sem tocar em Banco. | PR #219; CI #817; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 16/1. Resta apenas `BancoTab.tsx` com 16 diagnósticos para lote financeiro isolado. |
| 2026-08-24 | QA / TypeScript / Portal + transporte financeiro | H1.11 completou o filtro e abertura de comunicações no Portal e corrigiu o narrowing do body em `Financeiro/request.ts`, reduzindo a dívida de 25 erros/4 ficheiros para 22 erros/2 ficheiros. | PR #218; diagnóstico completo `tsc --noEmit`; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 22/2. Restam apenas Banco 16 e Faturas 6. |
| 2026-08-24 | QA / TypeScript / residuais low-risk | H1.10 fechou Configurações, contratos Desportivo/Membros e o fallback de agendamento do dashboard financeiro, reduzindo a dívida de 36 erros/10 ficheiros para 25 erros/4 ficheiros sem tocar em Banco ou Faturas. | PR #217; medição `tsc --noEmit`; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 25/4. Restam Banco 16, Faturas 6, Portal 2 e `Financeiro/request.ts` 1. |
| 2026-08-24 | QA / TypeScript / contratos por domínio | H1.9 alinhou contratos TypeScript de baixo risco em Eventos, Desportivo, Loja, Marketing, Perfil e Portal, reduzindo a dívida de 53 erros/21 ficheiros para 36 erros/10 ficheiros sem tocar no fluxo bancário crítico. | PR #216; CI #790; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 36/10. `Financeiro/BancoTab.tsx` mantém 16 diagnósticos e continua reservado a lote próprio. |
| 2026-08-24 | QA / TypeScript / Inertia | H1.8 normalizou `router.reload()`, compatibilidade ES2020 e inferências locais de tipo sem alteração de runtime, reduzindo a dívida TypeScript de 66 erros/27 ficheiros para 53 erros/21 ficheiros. | PR #215; CI #769; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 53/21. `Financeiro/BancoTab.tsx` permaneceu fora do lote e mantém 16 diagnósticos para tratamento isolado. |
| 2026-08-24 | QA / TypeScript / Inertia | H1.7 normalizou o contrato `PageProps`/`usePage` sem alterar runtime e eliminou todos os 22 `TS2344`, reduzindo a dívida TypeScript de 88 erros/44 ficheiros para 66 erros/27 ficheiros. | PR #214; CI #760; `resources/js/types/index.d.ts`; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 66/27. H1.8 reduziu posteriormente para 53/21. |
| 2026-08-23 | QA / TypeScript / Dead code | H1.6 mediu a concentração dos diagnósticos, removeu um barrel desportivo obsoleto e seis componentes UI órfãos, reduzindo a dívida TypeScript de 101 erros/51 ficheiros para 88 erros/44 ficheiros. | PR #213; `scripts/qa/typecheck-ratchet.mjs`; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 88/44. Nenhuma dependência morta foi reinstalada para preservar componentes sem consumidores. |
| 2026-08-23 | QA / TypeScript / Comunicação | H1.5 declarou o contrato global de canais já usado por Comunicação e reduziu a dívida TypeScript de 123 erros/51 ficheiros para 101 erros/51 ficheiros, apertando novamente o ratchet. | PR #212; CI #738; `resources/js/types/global.d.ts`; `qa/baselines/typescript.json`; `docs/qa/H1_BASELINE.md` | Novo teto 101/51. H1.6 reduziu posteriormente para 88/44. |
| 2026-08-22 | QA / TypeScript | H1.4 removeu quatro componentes UI órfãos e reduziu a dívida TypeScript de 132 erros/55 ficheiros para 123 erros/51 ficheiros, apertando o ratchet para o novo valor. | PR #208; CI #730; merge `6df774c4ef9cdb89f5aea0ea0e35fde50fba9ae1`; `qa/baselines/typescript.json` | Integrado em `main`. Paydown continuado em H1.5/H1.6. |
| 2026-08-22 | QA / Dependências | H1.1 mediu baseline Composer/npm/TypeScript, provou remediação compatível e introduziu ratchets anti-regressão. | PRs diagnóstico #203/#204; PR #205; `docs/qa/H1_BASELINE.md`; `scripts/qa/*`; `qa/baselines/typescript.json` | CI #720 totalmente verde. Residual controlado: 3 advisories Laravel 11, 1 high `xlsx`; baseline TS inicial 132/55, fechado por H1.13 em 0/0. |
| 2026-08-22 | Infraestrutura / DR | H0.2 fechada em produção com Cloudflare R2 real: escrita/leitura/eliminação S3 validadas, primeiro backup cifrado remoto criado, restore PG17 a partir do objeto remoto e health estrito verdes. | PR #200; diagnóstico #201; release `547dd6aaacfa69d188258200c8811974d06bdf6e`; arquivo `clubos-prod-20260822T001929Z.tar.gz.gpg`; restore 208 tabelas/214 migrations/5 s; `r2_real_validation=ok` | H0.2 concluída operacionalmente. Residual H1: token de menor privilégio e confirmação Bucket Lock. |
| 2026-08-22 | Infraestrutura / DR | Automatizado o bootstrap produtivo R2 com secrets, SSH pinned, prova backup+restore antes de ativar cron/marker e health estrito. | PR #200; `.github/workflows/dr-r2-activate.yml`; `docs/DR_R2_ACTIVATION.md` | Integrado em `main` e usado com sucesso na ativação real. |
| 2026-08-21 | Financeiro / Legacy cleanup | Aposentados CRUDs legacy de transações/categorias e removido placeholder ativo de `Financeiro/Edit`. | PRs #179/#180 | Integrado em `main`, sem migrations nem alteração de dados. |
| 2026-08-21 | Infraestrutura / Deploy | H0.1b fechada com releases atómicas, shared state, `current/previous`, healthchecks e rollback. | PRs #186/#188 | Produção em `atomic-v1`, `/up=200`, rollback target preservado. |
| 2026-08-21 | Access Control / Rotas | Eliminados os 92 gaps críticos de `module.access`. | PR #184; auditoria produtiva | `critical_count=0`; 83 warnings granulares permanecem. |
| 2026-08-21 | Infraestrutura / CI/CD | H0.1a endureceu secrets, SSH pinned, dependency audits e gates críticos. | PRs #181/#182 | Concluído em produção. |

---

## Regra final

Implementar sem atualizar contexto cria dívida. Atualizar contexto sem validar código cria ilusão.

O fluxo correto mantém-se:

`implementar → validar → registar`

### 16/12/2026 — Conferência da fila fiscal

FinanceiroController apresenta recibos pendentes de operações pagas. FiscalDocumentsTab usa a data do pagamento e FaturasTab mostra o número guardado. Movimentos recebe o estado de conciliação. Acerto limitado às seis mensalidades identificadas pela parcela histórica 1091. Sem nova emissão nem data fiscal presumida. Percentagens mantidas.

Inscrições em Movimentos e na ficha exigem pagamento e alocação bancária confirmados para mostrar Conciliado. Uma marca antiga isolada deixou de bastar. Sem alteração de saldos.

### 16/12/2026 — Recebimentos históricos no Banco

As parcelas opening_2526 são suporte da conciliação e ficam fora da lista operacional de Movimentos. OpeningEvidence::settled apresenta o valor e referências no Banco apenas com alocação confirmada. A tesouraria conserva cada entrada pela data de recebimento. Sem alteração de saldos ou documentos fiscais.

### Toucas de setembro de 2026

A operação no Banco limita-se aos quatro saldos confirmados de 5 €. CapSale usa a mensalidade conciliada para identificar o atleta, cria um movimento de material com artigo 007, regista saída pelo StockLedgerService e liquida no FinancialSettlementService. A autorização de saldo negativo fica limitada a estas saídas. Sem emissão externa.


### 2026-12-17 · Ensaio manual de recibo
Emissão fiscal → Registar recibo Wintouch → Testar sem emitir. Apenas GET de tipos de documento. PDF sintético, envio SMTP explícito exclusivo ao operador. Prioridade atleta, encarregado, responsável familiar. Testes ReceiptTrialTest. Sem alteração de estado, sem ativar automações. A emissão real e o arquivo do PDF oficial continuam pendentes de validação.

### 2026-12-17 · Conferência de identidade fiscal antes da emissão

No ensaio manual, ReceiptCustomerCheck compara nome e NIF da ficha canónica do membro (MemberFiscalDataResolver), snapshot do pedido e cliente Wintouch por GET paginado. NIF genérico, falha ou leitura incompleta, duplicação, divergência ou ausência não confirmam identidade. Código do cliente apresentado apenas para revisão; não há criação ou atualização de clientes, alteração de pagamentos ou emissão. A futura emissão deve repetir a validação no servidor e validar morada/demais campos conforme contrato API; a confirmação de nome/NIF não é autorização de emissão. ReceiptCustomerCheckTest e ReceiptTrialTest cobrem os cenários em HTTP simulado. Fiscal 90% mantidos; CI e ensaio com dados reais pendentes.

### 2026-12-17 · Desativação da inferência de material na conciliação

CapSale é mantido exclusivamente como guard de compatibilidade: elegibilidade sempre falsa e chamada direta rejeitada com HTTP 409. Um residual bancário, mesmo de 5 €, não comprova uma venda. A obrigação de material deve existir previamente no fluxo de entrega/faturação e ser conciliada como movimento real. Este lote não modifica movimentos históricos, alocações, stock, pedidos fiscais nem recibos. A revisão seletiva dos registos anteriores, comprovação do pagamento e reconciliação de setembro constituem um lote posterior. CapStockTest cobre rejeição da chamada direta e ausência de novos movimentos. CI pendente; percentagens mantidas.


### 2026-12-17 · Gabinete Digital — observação nativa inicial

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Registo explícito de agente de observação financeira, histórico agregado e comandos manuais sem chamada externa nem escrita financeira. | `app/Services/DigitalOffice`, `digital_office_runs`, `tests/Feature/DigitalOffice/ObservationAgentTest.php`, `docs/GABINETE_DIGITAL.md` | Planeado | 10% (base parcial, não operacional) | CI, migration, staging e caixa de decisões; API, orçamento executável, permissões web e Dot ainda não integrados. |

### 2026-12-17 · Correção seletiva das vendas de touca inferidas

Financeiro > Banco apresenta a correção apenas em linhas com mapa confirmado cap_sale. CapSaleCorrection exige confirmação explícita, origem de setembro, identidade integral do movimento, uma única alocação de 5 €, pedido fiscal não emitido e saída de stock original. Reutiliza a reabertura canónica exclusivamente para essa alocação, cancela movimento e entrada sem eliminar o histórico, regista reposição no ledger, conserva o pagamento e restantes alocações e verifica o incremento de 5 € por conciliar. Não há devolução bancária, emissão fiscal nem reatribuição presumida do saldo. PaymentAllocationFlowTest cobre o caminho seletivo, repetição e bloqueio fiscal. Percentagens mantidas; CI e aplicação individual em produção pendentes.


### 2026-12-17 · Gabinete Digital — painel administrativo

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Subvista administrativa read-only no Dashboard, autorização canónica, histórico real e classificação da última observação, filtro de execuções e estado vazio. | OfficeOverview; DashboardController; Dashboard/DigitalOffice; OfficeOverviewTest; DigitalOfficePanel.test | 10% | 20% (base parcial, não operacional) | CI, deploy, ensaio real e caixa persistente de decisões; execução web, API e Dot não ligados. |


### 2026-12-17 · Gabinete Digital — caixa persistente de triagem

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Fila transacional por execução elegível; recuperação idempotente do histórico e triagem manual limitada, sem aprovação financeira; painel de leitura com contagem de pendentes. | DecisionQueue; DecisionQueueTest; migration digital_office_decisions; comandos agents:decisions-sync e agents:decision-review | 20% | 30% (estimativa de base parcial, por validar) | CI, deploy, primeira observação real, autenticação web de revisão, permissões de execução, orçamento e Dot. |


### 2026-12-17 · Gabinete Digital — triagem web autenticada

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Triagem web autenticada, origem do revisor registada e motivo restrito; POST com autoridade canónica e contrato de rotas atualizado. PRs #443 e #444 verdes e integradas na main. | DecisionReviewController; DecisionReviewWebTest; DecisionQueue; DigitalOfficePanel; migration review_channel | 30% | 35% (parcial, CI desta fase pendente) | Deploy, observação real, autorização de futuras ações, orçamento, agendamento e Dot. |


### 2026-12-17 · Gabinete Digital — execução administrativa limitada

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Política deny-by-default para observação; execução manual autenticada no painel com amostra fixa 25, throttle e origem auditável, sem alteração de negócio. | AgentExecutionPolicy; ObservationController; ObservationRunner; ObservationWebTest; DigitalOfficePanel; migration run_trigger; contrato de rotas | 35% | 40% (parcial, CI pendente) | CI, deploy, primeira observação real, desempenho, orçamento, agendamento e Dot. |


### 2026-12-17 · Gabinete Digital — orçamento e reservas internas de IA

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Livro transacional de reservas em micro-EUR, bloqueio global e idempotência, liquidação de custo real e reconciliação de pendências; projeção administrativa e limite de 0 EUR desativado. PR #446 verde e integrada. | AiBudgetLedger, config/digital_office.php, migrations budget, AiBudgetLedgerTest, PostgresAiBudgetConcurrencyTest e painel | 40% | 45% (parcial, CI desta fase pendente) | CI, deploy, primeira observação real, adaptador simulado, tarifas, controlo de fornecedor, autorização de ativação, agendamento e Dot. |


### 2026-12-17 · Gabinete Digital — laboratório de IA simulado

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Contrato tipado de adaptador, simulação local com três fixtures, cálculo inteiro de tarifas fictícias, POST administrativo e histórico separado. PR #447 verde e integrada; nenhum custo real ou ação de negócio. | AiAssessmentProvider; SimulatedAiProvider; AiCostCalculator; AiSimulationRunner; AiSimulationTest; laboratório no Dashboard; migration e baseline | 45% | 50% (parcial, CI pendente) | CI, deploy, primeira observação real, tarifas e adaptador real apenas com autorização, agendamento, agentes e Dot. |


### 2026-12-17 · Gabinete Digital — agendamento local com opt-in

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Scheduler diário 06:30 Lisboa, amostra fixa 25, opção administrativa por defeito desligada após ensaio manual; proteção legacy e emergência, lock partilhado e unicidade por agente/dia. PR #450 verde e integrada. | ObservationSchedule; ScheduledObservationCommand; ObservationScheduleTest; Dashboard; migration scheduled_for; routes/console.php | 50% | 55% (fluxo local parcial, CI pendente) | CI, deploy, primeira observação real, confirmação do cron VM, ativação explícita, agentes especializados, API e Dot. |


### 2026-12-17 · Gabinete Digital — catálogo e agente fiscal

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Catálogo de agentes, execução manual fiscal limitada sobre auditoria canónica, projeção separada e caixa comum identificada por agente. PR #452 verde e integrada; sem contacto Wintouch ou escrita financeira. | ObservationCatalogue; FiscalObservationAgent; FiscalDocumentAuditService; FiscalObservationAgentTest; DecisionQueue; Dashboard | 55% | 60% (parcial, CI desta fase pendente) | CI, runtime, scheduler não ativado, observações reais, restantes agentes, API e Dot. |


### 2026-12-17 · Gabinete Digital — observação de Tesouraria

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-17 | Gabinete Digital | Terceiro agente manual, amostra explícita da conta corrente operacional canónica, montantes agregados e triagem de saldo devedor com montante classificado como vencido; painel de agentes reutilizável. | TreasuryObservationAgent; CurrentAccountService (reutilizado, sem alteração); ObservationCatalogue; TreasuryObservationAgentTest; DigitalOfficePanel | 60% (estimativa anterior) | 60% (sem subida antes de CI/runtime) | PR #453 verde e integrada; CI deste lote reiniciada após correção da fixture da caixa de decisões e teste de bloqueio quando indisponível. Deploy, primeira observação real, desempenho, cobertura integral/familiar, restantes agentes, API e Dot. |


### 2026-12-17 · Agente financeiro — receção de comprovativos e espera de extrato

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---|---|---|
| 2026-12-17 | Financeiro / Gabinete Digital | Fila real por mensagem Gmail, MIME cifrado, opt-in OAuth read-only, identificação de aviso textual BPI e novo cruzamento bancário após importação. Painel apresenta evidências individuais e estado de espera. | PaymentEmailEvidence; GmailPaymentEvidenceReader; PaymentEvidenceBankMatcher; PaymentEmailEvidenceTest; docs/FINANCEIRO_AGENTE_EMAIL.md | Financeiro 91%, Fiscal 90%, Gabinete 60% | Mantidos | CI, credenciais específicas do ClubOS, validação real, retenção, extração PDF/imagem, alocação canónica, adaptador fiscal produtivo e envio idempotente. |

Complemento: liquidação autónoma opcional, exclusivamente referência canónica única de mensalidade, valor integral e extrato confirmado, com transação e vínculo Payment. FINANCE_GMAIL_AUTO_RECONCILE=false por defeito. Não suporta ainda pagamentos mistos nem emissão Wintouch. Percentagens mantidas até CI e runtime.


### 2026-12-20 · Auditoria de continuidade Financeiro / agente

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---|---|---|
| 2026-12-20 | Financeiro / Fiscal / Gabinete Digital | Auditoria estática da integração, distingue núcleo canónico existente de fluxos autónomos, lacunas de associação, OCR, janela de extrato, fecho manual de evidência, crédito/família, emissão e envio. Freeze proposto da PR #467 até desenho integrado; não recriar conciliação já implementada. | [Auditoria e matriz de aceitação](AUDITORIA_INTEGRACAO_AGENTE_FINANCEIRO.md); main 78fe4503; CI push verde | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos, sem certificar autonomia | Validação read-only da VM/dados reais, política única de orquestração, testes E2E e autorização da ativação; emissão real Wintouch e envio oficial não comprovados. |

Prioridade: integrar o agente no fluxo canónico existente, não criar variantes de liquidação por tipo de obrigação. Verificar os contratos e a matriz de aceitação do documento de auditoria antes de novos lotes. Sem alteração operacional nesta análise.


### 2026-12-20 · Gabinete Digital — vista operacional

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---|---|---|
| 2026-12-20 | Gabinete Digital / Financeiro | Substitui a abertura técnica por uma lista paginada de comprovativos ainda por tratar, com contagens globais reais, espera de extrato agregada, atividade distinta e ligações nativas ao Banco e à emissão fiscal. Diagnóstico, observações, laboratório, orçamento e triagem técnica permanecem disponíveis noutra vista. | DigitalOfficePanel, DigitalOffice, PaymentEvidenceOverview, OfficeOverview, DashboardController, PaymentEmailEvidenceTest e DigitalOfficePanel.test | 60% (histórico) | Mantido até validação real | CI e teste em browser; fila de comprovativos não representa todas as exceções fiscais/financeiras; não resolve automaticamente conciliação manual nem altera a política de execução, emissão ou envio. |


### 2026-12-20 · Agente financeiro — fecho de evidência existente

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---|---|---|
| 2026-12-20 | Financeiro / Gabinete Digital | Janela bancária −3/+7 (PR #470, CI verde) e associação idempotente do comprovativo a pagamento existente: referência bancária inequívoca, conta e montante coincidentes, um único pagamento confirmado integralmente alocado, sem crédito/reversão nem reivindicação concorrente. A fila retira o caso concluído; desconciliação mantém vínculo histórico e revisão. Sem criar pagamentos, emitir ou enviar. | PaymentEvidenceBankMatcher; PaymentEmailEvidenceTest; DigitalOfficePanel | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da nova PR; casos de identidade sem referência bancária, crédito, múltiplos pagamentos, política fiscal e validação real. PR #470 não integrada na main porque CI main faz deploy automático; PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — conjunto integral de mensalidades

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Gabinete Digital | Após integração das PRs #470/#471 e CI main #1554 com deploy concluído, extensão da confirmação canónica por ordenante aprendido: referência explícita plural, proposta única de score 100, liquidação integral de todas as mensalidades em aberto até ao mês bancário, uma alocação por mensalidade, sem família, crédito, recibo prévio ou ambiguidade. Revalida a unicidade bancária na janela −3/+7 sem alargar a autorização automática a dias diferentes. Mantém opt-in existente. | KnownPayerPaymentEvidenceSettlement; BankReconciliationSuggestionService; PaymentAllocationService; PaymentEmailEvidenceTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch, validação operacional, famílias, pagamentos mistos, créditos e fluxo fiscal/envio. PR #467 não integrada. |


### 2026-12-21 · Agente financeiro — âmbito familiar inequívoco

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Gabinete Digital | PR #472 aprovada pela CI #1555 (validação, browser QA e concorrência PostgreSQL) e integrada com autorização. Incremento familiar na branch separada: o mesmo serviço confirma proposta canónica única com finalidade explícita plural, aliases exatos e aprendidos com validação humana para a mesma família ativa, membros efetivos sem sobreposição familiar, total de mensalidades integralmente coberto até ao mês bancário, uma obrigação por atleta/mês. Bloqueios individuais mantidos. Sem nova tabela, emissão fiscal, envio ou ativação; teste de dois ordenantes e duas mensalidades no mesmo mês de atletas distintos, conflito familiar, família inativa e repetição. | KnownPayerPaymentEvidenceSettlement; Familia; FamiliaUser; ReconciliationAliasService; BankReconciliationSuggestionService; PaymentAllocationService; PaymentEmailEvidenceTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch e deploy #1556 da PR #472 ainda em curso à data da alteração; validação operacional, pagamentos mistos, créditos e conclusão fiscal/envio. PR #467 permanece separada. |

Complemento: quando o histórico canónico passa a ter precedência sobre a sugestão de alias, a confirmação continua possível apenas se o alias exato aprendido permanecer válido, a proposta corresponder à identidade e não indicar candidatos ambíguos. Teste de recorrência do primeiro ordenante sem reaprendizagem.


### 2026-12-21 · Agente financeiro — pagamentos mistos de obrigações identificadas

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Gabinete Digital | PR #473 aprovada pela CI #1557 e integrada; deploy #1558 em curso. Incremento aproveita identidade aprendida e âmbito familiar da mesma orquestração, lista de elegibilidade assistida e FinancialSettlementService::settleMixedAllocations. Finalidade explícita por categorias (mensalidade com inscrição anual e/ou material), todas as obrigações elegíveis declaradas ao valor integral, um Payment; inscrição anual de 20 EUR existente do tipo season_registration, venda de material publicada de origem MaterialSaleService, sem recriar obrigações ou repricing. Propostas parciais apenas da mesma identidade não ambígua, histórico de rejeição bloqueia, saldo exato e sem crédito/fiscal prévio. Regista alocação efetiva no histórico da sugestão. | KnownPayerPaymentEvidenceSettlement; BankReconciliationSuggestionService::buildAssistedAllocationContext; FinancialSettlementService::settleMixedAllocations; MaterialSaleService; MonthlyFeeGenerationService; PaymentEmailEvidenceTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch, validação operacional, casos mistos familiares específicos, origens históricas/manual, outras obrigações, crédito e aprovação fiscal/envio. Não altera flags, Wintouch ou emails; PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — crédito por excedente mensal inequívoco

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal / Gabinete Digital | PR #474 CI #1559 verde; deploy da #473 concluído. Incremento separado sobre #474: finalidade mensal explícita e ordenante aprendido, liquidar integralmente todas as mensalidades elegíveis e converter o excedente em crédito canónico apenas se não houver outra dívida elegível nem receita independente em aberto. Titular individual ou família (sem titular individual no crédito familiar); verifica resultado antes de fechar evidência. Reutiliza FinancialSettlementService e AccountCreditService; FiscalCreditReviewGuard já existente bloqueia recibos mesmo após uso do crédito. Sem novo registo financeiro paralelo nem alteração da política fiscal. | KnownPayerPaymentEvidenceSettlement; FinancialSettlementService::settleMixedAllocations; AccountCreditService; FiscalCreditReviewGuard; PaymentEmailEvidenceTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch, integração/deploy mediante autorização, excedentes mistos e aprovação fiscal explícita persistida com continuação automática (não implementada); emissão/envio continuam bloqueados. PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — aprovação fiscal explícita de excedentes

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #475 CI #1560 verde e integrada; deploy em acompanhamento. Incremento em branch separada: aprovação única por pagamento mensal automático com crédito, conferência de todos os pedidos fiscais, fingerprint da distribuição e do payload fiscal, registo de autor/data no Payment existente, invalidação perante alterações e revalidação antes de provider. UI no módulo fiscal existente e respetiva permissão edit. Crédito nunca integra o recibo. Não altera configuração de emissão nem envia pedidos externos. | FiscalCreditApprovalService; FiscalCreditReviewGuard; FiscalDocumentIssuePreflightService; FiscalDocumentRequestProcessingService; FiscalDocumentRequestController; FiscalDocumentsTab; FiscalDocumentRequestProcessingCommandTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch, validação operacional dos casos familiares e continuação fiscal em modo autorizado; sem emissão ou envio real em testes. PR #467 permanece separada. |

Correção da CI #1566 (2083 testes aprovados, 2 falhas): o pedido fiscal gerado pelo observer pode não conter o identificador bancário direto; a aprovação deriva o movimento da alocação confirmada única, valida-o no preflight e recusa identificadores explícitos contraditórios. A ação fiscal exige Administrador ou permissão financeira edit explicitamente configurada (sem fallback permissivo para perfis não configurados); restantes ações mantêm comportamento anterior. Testes de ausência de autorização na consulta e aprovação e conflito bancário, além do fluxo familiar real. Deploy da PR #475 confirmado verde. Maturidade mantida; nova CI necessária.


### 2026-12-21 · Agente financeiro — continuação automática de pedidos com excedente aprovado

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #476 CI #1570 verde e integrada, deploy em acompanhamento. Incremento separado: o agendamento de cinco minutos seleciona pedidos pendentes de pagamentos com aprovação persistida válida e despacha jobs únicos na fila existente (máx. 25 por ciclo). Revalida aprovação, preflight e configuração antes do provider sob bloqueio. Chave estável por pedido, contrato obrigatório de deduplicação no fornecedor incluindo perda de resposta, retentativas limitadas (5 e 10 minutos), estado e histórico em metadata do pedido canónico, falha definitiva em api_error. Não persiste resposta externa bruta no fluxo automático. A UI distingue repetição de intervenção. | FiscalDocumentRequestProcessingService; FiscalCreditApprovalService; IdempotentFiscalDocumentProviderAdapter; FiscalDocumentProviderResult; ContinueApprovedFiscalRequest; routes/console.php; config/fiscal.php; FiscalDocumentsTab; FiscalDocumentRequestProcessingCommandTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch; modo manual preservado e flag nova desativada por defeito, sem adaptador real idempotente certificado. Falta comprovar deduplicação/consulta de referência externa no Wintouch, arquivo do PDF, envio real autorizado e tratamento de pagamentos sem crédito. Sem emissão/envio real em testes; PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — arquivo do original fiscal independentemente da emissão

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #477 CI #1572 verde e integrada; deploy #476 verde, deploy #477 em acompanhamento. A auditoria encontrou ReceiptIssueTrial estritamente isolado em testes, WintouchReadClient de leitura e arquivo privado de ReceiptImportBatch/Item já protegido pelo backup/restauro. Incremento: job separado retoma pedido automaticamente emitido, exige modo provider_api, opt-in específico e adaptador de leitura do original. Compara ID/número/data/NIF/valor com documento e obrigação paga, verifica PDF e SHA256, arquiva no diretório canónico protegido, liga Invoice e pedido, não volta a liquidar nem emitir. Retentativas separadas; documento mantém-se issued, apenas falha definitiva aparece na fila fiscal. Link manual existente encerra exceção. | FiscalReceiptArtifactProvider; FiscalReceiptArchiveContinuation; ArchiveIssuedFiscalReceipt; ReceiptImportService; PaidReceiptLinkService; FinanceiroController; FiscalDocumentsTab; FiscalDocumentRequestProcessingCommandTest; scripts/ops/dr/receipt_archive.py | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI da branch; sem ativação de produção, sem adaptador real certificado, sem envio. Falta comprovar na documentação/fornecedor deduplicação de emissão e obtenção de original inequívoco, resolver destinatário e entregar com idempotência; restantes pagamentos sem crédito. PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — entrega de originais arquivados

PR #478: CI #1574 verde, integrada; deploy em acompanhamento. A fila canónica de Comunicação recebe apenas pedidos emitidos automaticamente, com original validado e arquivado. Opt-in independente FISCAL_AUTO_RECEIPT_DELIVERY_ENABLED (desativado por defeito); seleção de atleta, encarregado de educação ou responsável familiar pelas regras existentes. Contacto ausente fica na fila fiscal e é reavaliado automaticamente. Verificação da identidade e SHA256 do PDF imediatamente antes do envio; uma campanha por pedido. Tentativas pré-transporte recuperáveis; entrega SMTP incerta exige conferência, sem reenvio automático. Histórico por destinatário e falhas na Comunicação; a fila fiscal distingue envio de emissão. Sem alterações de esquema ou emissão/envio real. Maturidade mantida (Financeiro 91%, Fiscal 90%, Gabinete 60%, valores históricos). Pendentes: CI, confirmação de capacidade real do Wintouch, validação operacional controlada de SMTP e resolução assistida de envio incerto; pagamentos sem crédito. PR #467 permanece separada.


### 2026-12-21 · Agente financeiro — o recibo deve representar o pagamento integral

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #479 CI #1576 verde e integrada; deploy #478 verde. Novo requisito: o total fiscal deve corresponder ao valor recebido, não ao valor isolado de cada obrigação. Preflight passa a discriminar alocações e crédito original em cêntimos e bloqueia emissão parcial mesmo com aprovação anterior; revalidação antes do provider. Retoma automática restrita a mensalidade única, pagamento bancário totalmente conciliado, sem excedente; opt-in independente desativado por defeito. A fila fiscal avisa quando o total diverge. Sem conversão automática de material/crédito em donativo: classificação precisa de confirmação contabilística (EBF art. 61 e CIVA arts. 29/36). | FiscalPaymentReceiptCoverage; FiscalDocumentIssuePreflightService; FiscalDocumentRequestProcessingService; FinanceiroController; FiscalDocumentsTab; testes preflight/processamento | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; desenho de documento agrupado ligado a todas as obrigações, classificação fiscal confirmada, adaptador real idempotente. Não emitir documentos/envios reais; PR #467 separada. |


### 2026-12-21 · Agente financeiro — preparação de uma composição fiscal por pagamento

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #480 CI #1578 verde e integrada; deploy #479 verde. O BSCN confirmou utilização do artigo Wintouch «Donativo» para donativos de empresas e dinheiro de pais para material. O preflight prepara um plano único por Payment, com alocações e créditos originais, independentemente do pedido filtrado; apresenta artigo pretendido e classificação por confirmar (material, crédito e outros), saldo, documentos já existentes e ambiguidades de NIF. Disponível pela fila fiscal com autorização explícita. Não altera saldos, não emite, não envia nem considera valor já creditado como novo recebimento. | FiscalGroupedReceiptPlan; FiscalPaymentReceiptCoverage; FiscalDocumentIssuePreflightService; FiscalDocumentRequestController; FiscalDocumentsTab; testes preflight e processamento | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; validação contabilística da classificação; registo e arquivo de documento externo único ligado às obrigações e ao crédito original; deduplicação fiscal ao usar o crédito; adaptador real Wintouch idempotente. PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — associação do original ao pagamento agrupado já conciliado

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #481 CI #1580 verde e integrada; deploy #480 verde. Reutiliza a importação de recibos e o modo de anexar a operação paga: a escolha de uma operação identifica o pagamento bancário único, expande todas as alocações e o crédito original, exige a confirmação da composição e do PDF existente. Confere NIF, total integral, data, pedidos, ausência de documento concorrente, estado de conciliação e histórico; revalida sob bloqueio. Um único ReceiptImportItem fica ligado às faturas, pedidos e Payment, com referência aos créditos, sem nova liquidação nem alteração de montantes. Bloqueia alteração fiscal isolada de pedidos com recibo partilhado. | PaidReceiptGroupLinkService; PaidReceiptLinkService; ReceiptCommitService; ReceiptMatchingService; FiscalDocumentRequestService; ReceiptImportsTab; ReceiptImportFlowTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; arquivamento automatizado de original retornado pelo provider, envio único agrupado, reversão fiscal agrupada, operações diretamente em FinancialEntry e famílias com múltiplos titulares. Não altera classificação fiscal nem emite/envia. PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — envio único de original agrupado

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Comunicação | PR #482 CI #1582 verde e integrada; deploy #481 verde. Na confirmação da importação de um original agrupado, autorização de envio separada e facultativa; sem autorização o arquivo nunca desencadeia comunicação. Um pedido fiscal canónico representa o grupo na fila existente. Revalida pagamento, extrato, evidência, créditos, todas as obrigações, identidade e original antes de preparar e enviar PDF único; a entrega usa idempotência e as regras de destinatário e falhas existentes. Mantém opt-in global desativado por defeito, sem alteração de saldos nem emissão. | FiscalReceiptDeliveryService; PaidReceiptGroupLinkService; ReceiptCommitService; ReceiptImportController; ReceiptImportsTab; ReceiptImportFlowTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; emissão agrupada pelo provider, classificação fiscal confirmada, grupos com titulares distintos, reversão fiscal agrupada e projeção operacional da entrega. PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — aprovação da composição fiscal integral

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #483 CI #1584 verde e integrada; deploy #482 verde. A proposta existente de recibo integral admite confirmação explícita da composição e classificação por um operador financeiro autorizado. Um único token por Payment vincula total, linhas, créditos originais, extrato, titular, identidade fiscal e pedidos; revalidação transacional e idempotente sob bloqueios do fluxo existente. Qualquer divergência invalida a aprovação. Não altera pedidos para emitidos, não permite emissão parcial, não contacta Wintouch, não envia email. Âmbito inicial: um titular, faturas integralmente pagas e crédito original; rejeita outras composições. | FiscalGroupedReceiptApprovalService; FiscalDocumentRequestController; FiscalDocumentsTab; ReceiptImportFlowTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; contrato de emissão agrupada com idempotência remota comprovada, arquivo automático e entrega única. Grupos de vários titulares e entradas diretas continuam bloqueados. PR #467 permanece separada. |


### 2026-12-21 · Agente financeiro — registo do original agrupado do fornecedor

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-21 | Financeiro / Fiscal | PR #484 CI #1586 verde e integrada; deploy #483 verde. Liga a aprovação integral ao arquivo do original fiscal devolvido pelo fornecedor, reutilizando ReceiptImportService e PaidReceiptGroupLinkService. Confere token, valor integral, NIF, identidade e data do documento, PDF/hash e composição atual; bloqueios e verificação de duplicados. Um único arquivo liga todos os pedidos e faturas, preservando valor individual, extrato e crédito. Repetir a mesma resposta não duplica o arquivo. Não chama o fornecedor nem autoriza envio. | ReceiptImportService; FiscalGroupedReceiptApprovalService; PaidReceiptGroupLinkService; ReceiptImportFlowTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; execução em fila com reserva persistente e adaptador agrupado com idempotência remota comprovada, recuperação de resposta perdida, autorização de entrega. PR #467 permanece separada. |


### 2026-12-22 · Agente financeiro — continuação da emissão agrupada

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-22 | Financeiro / Fiscal | PR #485 CI #1588 verde e integrada; deploy #484 verde. A aprovação integral passa a originar uma operação de emissão em fila, condicionada ao modo provider, opt-in específico e adaptador agrupado explicitamente registado. Reserva persistente por Payment, chave e fingerprint estáveis, limite de tentativas, revalidação e bloqueio das alterações fiscais isoladas enquanto a emissão está por confirmar. Reutiliza arquivo agrupado; a mesma resposta conclui o mesmo pagamento; sem autorização de email. Teste simula perda de resposta depois da emissão. | FiscalGroupedReceiptContinuation; GroupedFiscalReceiptProvider; ContinueGroupedFiscalReceipt; ReceiptImportService; FiscalDocumentRequestService; PaymentAllocationService; ReceiptImportFlowTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; confirmar capacidades reais de deduplicação e mapeamento de artigos Wintouch antes de registar o adaptador real; projeção operacional de exceções persistentes, autorização de entrega, revisão de todos os caminhos de reversão. Não ativar flags ou contactar empresa real. PR #467 permanece separada. |


### 2026-12-22 · Agente financeiro — pré-validação do catálogo Wintouch para recibos agrupados

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-22 | Financeiro / Fiscal | Reutiliza a leitura Wintouch para confirmar a correspondência única dos artigos Mensalidade, Inscrição e Donativo, o tipo de fatura-recibo conhecido e a referência explícita da série. Percorre páginas completas, recusa duplicados e catálogos incompletos; não adivinha artigos, tipo ou série. Diagnóstico técnico exclusivamente GET, sem mudanças no trabalho diário da Direção. | GroupedReceiptCatalog; WintouchCheckCommand; WintouchGroupedReceiptCatalogTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | Confirmar dados reais autorizados em modo leitura, regras fiscais e disponibilidade da série, contrato de deduplicação remota para resposta perdida, integração do adaptador agrupado; não registar provider real nem ativar flags. Sem emissão, envio ou alterações à PR #467. |


### 2026-12-22 · Agente financeiro — retoma segura após alteração da composição

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-22 | Financeiro / Fiscal | CI #1595/deploy de segurança #487 concluídos; PR #486 CI #1593 integrada; PR #488 CI #1596 verde. Uma aprovação cuja composição mudou antes da primeira reserva deixa de ser reagendada repetidamente: fica em revisão operacional por Payment, sem chave de emissão nem tentativas. A confirmação da composição atual no pedido fiscal original regista a aprovação substituída e repõe o fluxo automático. Após qualquer reserva de emissão, a reaprovação não pode limpar o estado de revisão nem iniciar nova emissão. Conflitos de reserva são excluídos da fila de repetição. | FiscalGroupedReceiptContinuation; FiscalGroupedReceiptApprovalService; FiscalDocumentsTab; ReceiptImportFlowTest | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | Confirmar contrato Wintouch de idempotência remota (documentação pública consultada não comprova a garantia), catálogo efetivo e enquadramento fiscal; projeção de exceções no Dashboard, recuperação de documentos em revisão pós-tentativa, revisão de reversões e entrega. Sem emissão real, envio, alteração de flags ou integração da PR #467. |


### 2026-12-23 · Segurança — dependências Node do CI/deploy

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-23 | Infraestrutura / Segurança | O CI de main após PR #488 bloqueou o deploy por novos avisos GHSA-6746-99mh-37fc (axios), GHSA-mc5p-3gj7-h877 (es-toolkit) e GHSA-67xj-gfww-g738 (postcss-selector-parser). Atualização restrita das três dependências e lockfile regenerado pelo npm. Auditoria npm local: zero vulnerabilidades. Não alterar a política de segurança do CI. | package.json; package-lock.json; CI #1599 (run 51289795445) | Mantidas | Mantidas | Validar CI completo e deploy automático após integração autorizada; #489 permanece dependente desta correção. Sem emissão, emails ou alteração de dados. |


### 2026-12-23 · Agente financeiro — recuperação do original agrupado conhecido

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-23 | Financeiro / Fiscal | Depois da resposta do fornecedor, persiste a identidade do documento e impressão digital do original antes do arquivo. Falha de arquivo não volta à fila de emissão. Reutiliza o adaptador de leitura de documentos existentes e a configuração de arquivo, com fila independente, tentativas limitadas, validação do original e ligação canónica a todas as obrigações. Repetição não emite nem envia; divergências vão para revisão. | FiscalGroupedReceiptContinuation; FiscalReceiptArtifact; RecoverGroupedFiscalReceipt; ReceiptImportService; FiscalDocumentsTab; ReceiptImportFlowTest; routes/console.php | Financeiro 91%, Fiscal 90%, Gabinete 60% (históricos) | Mantidos | CI; sem adaptador real ativo; resposta perdida sem ID ainda depende de contrato de deduplicação/consulta remota comprovado; PDF divergente (incluindo bytes diferentes) exige validação; Dashboard operacional e entrega. PR #467 permanece separada. |


### 2026-12-23 · Dashboard — exceções fiscais reais

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-23 | Dashboard / Financeiro | Projeção paginada dos pagamentos conciliados em revisão fiscal definitiva, uma ocorrência por pagamento, sem persistência paralela. Indica motivo operacional, valor, titular, urgência, ação e destino contextual. Pedido fiscal selecionado independentemente do período; movimento bancário exato como alternativa. A resolução no fluxo original remove a ocorrência na próxima leitura. Permissão financeira explícita ou autoridade administrativa; sem exposição de metadados. | GroupedFiscalReviewOverview; DashboardController; Dashboard.tsx; FinanceiroController; FiscalDocumentsTab; GroupedFiscalReviewDashboardTest | Mantidas | Mantidas | CI e validação de navegação; ainda faltam as restantes exceções financeiras, atividade automática, compromissos e outros módulos. Sem emissão, envio ou novas tabelas. |


### 2026-12-23 · Dashboard — correção da fixture de CI

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-23 | Dashboard / Fiscal | CI #1604: 2110 testes PHP passaram, um falhou por a fixture inserir um pedido fiscal adicional ao que InvoiceObserver já cria. A fixture reutiliza o pedido canónico e verifica explicitamente a existência de exatamente dois pedidos para duas obrigações. Sem alteração à lógica funcional, permissões ou emissão. | GroupedFiscalReviewDashboardTest; InvoiceObserver; FiscalDocumentRequestService | Mantidas | Mantidas | Novo CI completo. |


### 2026-12-24 · Agente financeiro — conciliação documental estritamente inequívoca

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Gmail | CI #1606 e deploy #489 verdes; #491 integrada e deploy em acompanhamento. A extração existente passa a permitir, em opt-in independente desligado por defeito, a liquidação canónica de uma única mensalidade por comprovativo PDF/imagem com referência literal, valor e data iguais ao extrato, beneficiário confirmado na extração e novamente validado contra a configuração, e ausência de outras linhas do mesmo montante na janela −3/+7 ou outras evidências. Reutiliza a transação e as verificações de conciliação existentes; preserva fingerprint comum a texto/documento, bloqueia referência ambígua, mensalidade futura, evidência antiga não confirmada e ausência do extrato. | GmailPaymentEvidenceReader; ExactPaymentEvidenceSettlement; PaymentDocumentExtractionTest; PaymentEmailEvidenceTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI e validação real controlada; formatos mais amplos, anexos sem referência exata, diferenças de data, recuperação de evidências antigas, Dashboard e integração fiscal real. Sem emissão, envio, ativação ou PR #467. |


### 2026-12-24 · Agente financeiro — datas diferentes com referência inequívoca

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Dashboard | CI #1607/deploy #491 e CI #1608 da #493 verdes; #492 integrada (CI #1609 em curso). A via exata admite, mediante opt-in independente desligado por defeito, uma única referência literal de mensalidade com diferença de datas dentro de −3/+7. Recusa candidatos múltiplos de igual valor, segunda evidência, datas futuras e fatura posterior à primeira das duas datas; revalida no serviço canónico e preserva ambas as datas, usando a bancária na liquidação. A via de ordenante não é alargada; documentos continuam sujeitos à confirmação do destino e ao opt-in anterior. | PaymentEvidenceBankMatcher; ExactPaymentEvidenceSettlement; PaymentEmailEvidenceTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI, piloto real, qualidade/cobertura do extrato, ordenantes documentais, excedentes mistos, integração fiscal real e restantes exceções. Sem alteração de flags, emissão, envio ou PR #467. |


### 2026-12-24 · Agente financeiro — ordenantes aprendidos em comprovativos documentais

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---|
| 2026-12-24 | Financeiro / Gmail | Validação e concorrência do CI #1609 e #1610 verdes à data, deploy #492 e restante QA em acompanhamento. A autorização documental reutilizável passa a servir a via por referência e por ordenante. Opt-in independente desligado por defeito, mesma data/valor da linha bancária, beneficiário revalidado, alias humano inequívoco, finalidade mensal explícita e proposta integral única. Abrange um atleta, várias mensalidades e famílias com múltiplos ordenantes; bloqueia rejeições, mensalidades futuras, casos mistos e excedentes documentais. Mantém a política textual e a reversão existentes. | DocumentPaymentEvidenceAuthorization; ExactPaymentEvidenceSettlement; KnownPayerPaymentEvidenceSettlement; PaymentEmailEvidenceTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI, piloto real e ativação autorizada, pagamentos mistos documentais e crédito, diferenças de data para ordenantes, resolução de exceções e adaptação Wintouch. Sem emissão, envio, dados de produção ou PR #467. |


### 2026-12-24 · Agente financeiro — pagamentos mistos documentais e créditos de mensalidades

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Gmail | Reutilização da liquidação mista canónica e da constituição de crédito exclusivamente de mensalidades na via documental por ordenante aprendido. Dois opt-ins independentes desligados por defeito; mantêm a validação do beneficiário, identidade, extrato real, idempotência e revisão fiscal obrigatória do crédito. Testes parametrizados texto/documento, bloqueio sem opt-in e obrigações concorrentes. | KnownPayerPaymentEvidenceSettlement; payment_evidence.php; PaymentEmailEvidenceTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI, piloto real e ativação autorizada, pagamentos mistos com excedente, diferenças de data por ordenante e integração fiscal real. Sem emissão, envio, alterações de flags ou PR #467. |


### 2026-12-24 · Agente financeiro — excedente misto individual com material faturado

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Gmail | CI #493–#496 verdes; deploy #493 confirmado, #494 integrada. Opt-in independente desligado por defeito permite conciliar mensalidades e material faturado de um titular, com excedente em crédito apenas quando todas as obrigações elegíveis estão cobertas e não existem dívidas concorrentes. Testes texto/documento verificam montante bancário integral, proposta fiscal agrupada com material e crédito identificados como Donativo sujeito a confirmação, e bloqueio da emissão isolada. | KnownPayerPaymentEvidenceSettlement; payment_evidence.php; PaymentEmailEvidenceTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI e piloto autorizado; inscrição como movimento independente e grupos de família continuam em revisão para assegurar aprovação e arquivo integral; validação contabilística, adaptador real Wintouch e entrega. Sem alteração de flags, emissão, envio ou PR #467. |


### 2026-12-24 · Fiscal — composição correta da inscrição num recibo integral

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Fiscal | CI #494–#497 verdes, deploy #494 confirmado e #495 integrada. A cobertura fiscal resolve em lote a origem Movement da inscrição, preserva a categoria Inscrição em vez de sugerir Donativo para a categoria contabilística genérica, bloqueia origem divergente e sinaliza documentos já existentes. Teste de fluxo misto real (texto/documento) valida total, artigos, divergência e não emissão. | FiscalPaymentReceiptCoverage; FiscalGroupedReceiptPlan; PaymentEmailEvidenceTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI; aprovação e arquivo agrupados de inscrição independente, múltiplos titulares familiares, entrega e reversão, piloto real e confirmação fiscal/Wintouch. Sem alteração de saldos, flags, emissão, envio ou PR #467. |


### 2026-12-24 · Fiscal — arquivo de original agrupado com inscrição

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Fiscal | CI #495–#498 verdes, deploy #495 confirmado e #496 integrada. Reutiliza a importação de originais agrupados para liquidar documentalmente uma inscrição anual independente e faturas de um titular, sem crédito, sem nova liquidação. Um único original privado liga os pedidos e a projeção documental do movimento pelo ID; não duplica PDF ou montante. Confirmação revê composição; envio/provider continuam bloqueados neste caso. | PaidReceiptGroupLinkService; FinanceiroController; ReceiptImportsTab; ReceiptImportFlowTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI, aprovação e entrega agrupadas de entradas independentes, grupos familiares, excedente com inscrição, reversão e piloto autorizado. Sem alteração real de dados, emissão, envio ou PR #467. |


### 2026-12-24 · Fiscal — proteção da desconciliação durante emissão e arquivo

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Fiscal | CI #496–#499 verdes, deploy #496 confirmado, #497 integrada. Corrige a alteração prematura de projeções de recibos durante uma desconciliação rejeitada; transação bloqueia extrato e pagamentos antes de aplicar guardas fiscais por reserva e documento emitido. A reabertura de movimentos também verifica reservas dos pedidos. Testes com original simulado e recuperação de arquivo comparam o estado financeiro antes/depois da tentativa rejeitada. | BankReconciliationService; FinancialSettlementService; ReceiptImportFlowTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI; aprovação e arquivo de inscrição independente pelo provider (incluindo alinhamento de locks); grupos familiares; entrega e piloto autorizado. Sem emissão, envio, alterações de flags ou PR #467. |


### 2026-12-28 · Segurança — advisory CommonMark publicado após CI das PRs

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-28 | Infraestrutura | O push de #500 falhou na auditoria Composer por PKSA-xfng-ksst-nh51, publicado hoje. Atualização isolada de league/commonmark 2.11.1 para 2.12.0, versão corrigida oficial compatível com Laravel; mantém a política de zero advisories. | composer.lock; https://packagist.org/packages/league/commonmark/advisories; run 52312322560 | Mantidas | Mantidas | Confirmar CI, deploy seguro e atualizar os ramos fiscais dependentes. Sem operação financeira ou alteração de flags. |


### 2026-12-28 · Segurança — validação de endereços de email

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-28 | Infraestrutura | O push de #506 foi bloqueado por três advisories high de egulias/email-validator (PKSA-q5t3-8g8c-p7t9, PKSA-vkg8-98zx-4wms, PKSA-drj8-zmg7-q2hs). Atualiza 4.0.4 para 4.0.7 e os requisitos diretos doctrine/lexer 3.0.3 e symfony/polyfill-intl-idn 1.43.0. Mantém auditoria zero advisories. | composer.lock; https://packagist.org/packages/egulias/email-validator/advisories; run 52334520249 | Mantidas | Mantidas | CI e deploy seguro; revalidação dos ramos dependentes. Sem emissão/envio real ou flags. |


### 2026-12-24 · Fiscal — aprovação e arquivo de inscrição independente pelo provider

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-24 | Financeiro / Fiscal | CI #497–#500 verdes e deploy #497 confirmado; #498 integrada. Aprovação agrupada de um titular, com faturas e uma inscrição anual independente, sem crédito/família, reutiliza as validações canónicas de arquivo. Reserva e reabertura usam ordem extrato/pagamentos/movimento. Arquivo da resposta simulada associa o único original aos pedidos e ao movimento, com repetição idempotente e sem entrega. | FiscalGroupedReceiptApprovalService; PaidReceiptGroupLinkService; ReceiptImportService; FinancialSettlementService; ReceiptImportFlowTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI, grupos familiares, excedente com inscrição, entrega agrupada e adaptador/piloto Wintouch autorizado. Sem emissão/envio real, dados de produção, alteração de flags ou PR #467. |


### 2026-12-31 · Segurança — Nette Utils e Predis

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-31 | Infraestrutura | O push de #501 foi bloqueado pela auditoria Composer por PKSA-n1cr-865k-z8y6 e PKSA-b9nx-czcm-7mvn. Atualiza Nette Utils 4.1.5 para 4.1.7 e Predis 3.8.2 para 3.9.0, versões corrigidas oficiais, sem mudar requisitos principais nem a política de zero advisories. | composer.lock; https://packagist.org/packages/nette/utils/advisories; https://packagist.org/packages/predis/predis/advisories; run 52940515748 | Mantidas | Mantidas | CI, deploy seguro e revalidação dos ramos dependentes. Sem emissão/envio real ou flags. |


### 2026-12-31 · Segurança — minimatch e dependências transitivas

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-31 | Infraestrutura | O CI #511 detetou GHSA-69rp-mmxg-f33g, GHSA-p9q2-3w37-w9wr e GHSA-x3pc-7mcg-p4r2. Atualiza minimatch 11.0.13 → 11.0.25, @isaacs/nonrecursive-glob-match 1.1.0 → 1.1.13 e brace-expansion 5.1.4 → 5.1.6 (requisito transitivo). npm audit --package-lock-only: zero vulnerabilidades. Mantém política de zero advisories e requisitos diretos. | package-lock.json; GHSA-69rp-mmxg-f33g; GHSA-p9q2-3w37-w9wr; GHSA-x3pc-7mcg-p4r2; run 52940927515 | Mantidas | Mantidas | CI completo e deploy ainda por validar, ramos dependentes a revalidar. Sem alteração de dados, flags, emissão ou envio real. |


### 2026-12-28 · Fiscal — recibo integral de mensalidade, inscrição, material e crédito

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|---|
| 2026-12-28 | Financeiro / Fiscal | CI #499–#501 verdes, deploy #498 confirmado, #499 integrada. Estende aprovação e arquivo agrupados da inscrição anual individual a excedente em crédito canónico do mesmo titular, reutilizando as verificações de origem, saldo, identidade, reserva e classificação explícita. Teste simulado de €65 (mensalidade €30, inscrição €20, material €10 e crédito €5) exige aprovação, artigo Donativo para material/crédito, original único e crédito intacto; regressão do caso €50. | FiscalGroupedReceiptApprovalService; PaidReceiptGroupLinkService; ReceiptImportFlowTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI; ligação ao percurso Gmail de excedente misto com inscrição; grupos familiares, entrega, adaptador/piloto Wintouch autorizado. Sem emissão/envio real, dados de produção, alteração de flags ou PR #467. |


### 2026-12-28 · Financeiro — conciliação bancária independente de Gmail

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-28 | Financeiro / Fiscal / Gmail | #503 CI verde e integrada; #500–#502 atualizadas com o lock seguro para nova CI. Clarificada a fonte canónica: extrato/sugestão bancária, alocação manual e comprovativo Gmail são caminhos complementares para as mesmas alocações e pedidos fiscais. Corrige o fecho tardio de evidência para pagamento bancário único, integral, com crédito canónico de sobrealocação do mesmo titular, sem alterar finanças. Testes pelas rotas de sugestão exata, assistida e manual com Gmail desativado; recibo agrupado simulado e associação tardia sem alterações, incluindo recusa de crédito de titular diferente. | PaymentEvidenceBankMatcher; ReceiptImportFlowTest; FINANCEIRO_AGENTE_EMAIL.md | Mantidas | Mantidas | CI, deploy #503, revalidação e integração sequencial; percurso opcional Gmail de inscrição e excedente, grupos familiares, entrega e piloto. Sem emissão/envio real, dados de produção, ativação de flags ou PR #467. |


### 2026-12-28 · Fiscal — entrega de original agrupado com inscrição

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-28 | Financeiro / Fiscal | CI #500–#504 verdes, deploy #503 confirmado, #500 integrada. Estende a autorização explícita de entrega de originais importados a pagamentos com inscrição anual independente do mesmo titular. Uma fatura é a âncora única da campanha; valida novamente a inscrição, a alocação e a ligação documental privada antes de enviar o PDF integral. Testes com transporte em memória para envio único, repetição, alteração da ligação e arquivo sem autorização. | PaidReceiptGroupLinkService; FiscalReceiptDeliveryService; ReceiptImportService; ReceiptImportFlowTest | Mantidas | Mantidas | CI e integração sequencial; entrega de originais devolvidos pelo provider, famílias e piloto autorizado. Sem emissão/envio real, alteração de flags ou PR #467. |


### 2026-12-28 · Fiscal — continuidade da entrega de originais do provider

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-28 | Financeiro / Fiscal | CI #501, #502, #504, #505, #506 verdes; #506 integrada. O original integral devolvido pelo provider após aprovação passa a ser elegível para a campanha de entrega existente apenas quando a política de envio está ativa tanto na confirmação do original como no arquivo. A autorização fica ligada ao token e ao identificador fiscal da operação confirmada, sem reativação retroativa de originais históricos. A campanha revalida toda a composição, incluindo inscrição/material/crédito, antes de entregar uma única cópia. Testes com provider simulado, transporte em memória, divergência do identificador fiscal e repetição. | FiscalGroupedReceiptContinuation; ReceiptImportService; PaidReceiptGroupLinkService; FiscalReceiptDeliveryService; ReceiptImportFlowTest | Mantidas | Mantidas | CI, deploy seguro de #506 e integração sequencial; famílias, adaptação real Wintouch e piloto autorizado. Sem emissão, envio real, alteração de flags ou PR #467. |


### 2026-12-28 · Financeiro — arquivo integral de pagamentos familiares já conciliados

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-28 | Financeiro / Fiscal | CI #501, #502, #504, #505, #507 e #508 verdes; #508 integrada. O fluxo de ligação de originais a pagamentos já liquidados reconhece uma transferência de família ativa com várias faturas totalmente pagas, sem créditos/entradas independentes, quando todos os pedidos têm identidade fiscal já coincidente com o responsável registado e o NIF do original. Reutiliza o âmbito familiar e validação bancária canónicos; revalida membros na confirmação, associa o único original privado aos pedidos, faturas e alocações existentes sem copiar o caminho do PDF para fichas individuais nem autorizar entrega. Teste de duas obrigações, divergência fiscal, membro removido, repetição e preservação financeira. | PaidReceiptGroupLinkService; ReceiptFamilyScope; ReceiptImportFlowTest | Mantidas | Mantidas | CI e deploy sequenciais; aprovação e arquivo pelo provider e entrega segura ao responsável, grupos com crédito/inscrição e piloto autorizado. Sem emissão/envio real, alteração de flags ou PR #467. |


### 2026-12-31 · Fiscal — entrega segura do original familiar

| Data | Módulo | Desenvolvimento / análise | Evidência | Percentagem antes | Percentagem depois | Pendências |
|---|---|---|---|---:|---:|---|
| 2026-12-31 | Financeiro / Fiscal | CI #501, #502, #504, #505, #507 e #509 verdes, deploy #508 confirmado e #501 integrada. O arquivo importado familiar pode autorizar uma única entrega ao responsável fiscal registado. A mesma validação de âmbito/identidade é reutilizada antes do arquivo e da entrega; não existe fallback para atletas, contactos de outro agregado ou alteração do email após formação da campanha. O original mantém-se privado, sem caminho nas faturas individuais. Teste com SMTP array, ausência de contacto, membro removido, contacto alterado, repetição e arquivo sem autorização. | PaidReceiptGroupLinkService; FiscalReceiptDeliveryService; ReceiptTrial; ReceiptImportsTab; ReceiptImportFlowTest | Mantidas | Mantidas | CI, deploy sequencial, aprovação e emissão pelo provider para famílias, grupos familiares com crédito/inscrição e piloto autorizado. Sem emissão/envio real, alteração de flags ou PR #467. |
