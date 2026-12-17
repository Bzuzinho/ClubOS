# Gabinete Digital — arquitetura e primeira entrega

## Decisão de 17/12/2026

O ClubOS continua a ser a fonte de verdade. A conta pessoal do presidente pode coordenar a implementação via Dot/Codex. A gestão operacional, auditoria, permissões e memória do clube deverão permanecer no ClubOS. Não se cria conta institucional nem se ativa a API nesta entrega.

## Nível 0 — observação nativa

O registo de agentes é explícito. O único agente implementado nesta fase é finance.reconciliation-observation, reutilizando ReconciliationObservation. Não repete regras financeiras, não corrige nem concilia movimentos, não cria equipamentos, não envia email, não emite documentos fiscais e não invoca API externa.

Após a migration e validação em ambiente seguro, um operador com acesso à consola pode executar:

```sh
php artisan agents:observe finance.reconciliation-observation --limit=250
php artisan agents:history --limit=20
```

A execução guarda exclusivamente métricas agregadas e classificação de revisão em digital_office_runs, sem nomes, NIF, descrições bancárias, saldos individuais ou IDs de atletas. O mesmo lock da observação financeira existente impede concorrência. Os comandos não estão agendados. O histórico é restrito à consola nesta fase. Não exportar automaticamente dados para o Dot.

Classificações: review_required (divergência ou ambiguidade), insufficient_evidence (amostra sem evidência adequada), observed_without_disagreement (concordância observada, não certificação da correção), failed (falha). A execução nunca certifica uma conciliação e o histórico pode incorporar decisões humanas incorretas. O caso de venda inferida por residual exige revisão própria com evidência real; não se altera neste lote.

## Próximos lotes

1. Validar CI, migration e execução em staging; validar o corpus financeiro e revisar vendas inferidas históricas com evidência de entrega.
2. Caixa de decisões e interface de direção com RBAC, isolamento de dados e trilho de aprovação.
3. Adaptador de IA substituível, segredo no servidor, consentimento e minimização, preços parametrizados, reserva transacional de orçamento por pedido e limite global (proposta inicial 10 EUR/mês; não ativar nem faturar antes de confirmar). Contabilizar tentativas, ferramentas e tokens; falhar fechado quando não há orçamento.
4. Agentes fiscal, tesouraria, documental, secretariado, inventário, institucional, associados, desportivo e comunicação. Construir sobre serviços canónicos e nunca dar escrita direta ou SQL arbitrário a modelos. Cada agente entra primeiro em observação, depois propostas e ações expressamente autorizadas.
5. Validar integração do Dot por acesso restrito e estabelecer passagem para conta institucional só após estabilização.

Não há agendador novo, fornecedor de IA pago, credenciais, integração Dot ou envio externo neste nível. Não foi realizado deploy nem testes locais neste ambiente (PHP/Composer indisponíveis); aguardar CI.

## Nível 0.1 — superfície de supervisão administrativa

Aceder a Início → Gabinete Digital (administração). A subvista usa a rota existente de Dashboard com section=gabinete-digital; a autorização é verificada no servidor pela AdministratorAuthority, não pelo nome editável de um tipo. O link é exposto apenas à autoridade administrativa efetiva. A projeção mostra o agente financeiro e as últimas 20 execuções reais em modo observation, métricas agregadas selecionadas por whitelist, disponibilidade do schema e estado da última execução. A atualização é GET exclusivamente de leitura. Não dispara trabalhos. As contagens são de execuções e não de movimentos únicos nem decisões pendentes. Se não houver execuções, apresentar estado vazio; não inventar dados. Nenhuma nova migração ou rota web.

O painel não cria tarefas nem permite aprovar ou executar operações; o próximo lote é a caixa persistente de decisões com trilho de autorização. A execução inicial permanece manual na consola. A UI e controlos de acesso têm testes backend/frontend adicionados; CI e ensaio real continuam necessários. O deploy do nível 0 ainda decorria no início deste lote.


## Nível 0.2 — caixa persistente de triagem

Cada execução financeira de observação com review_required, insufficient_evidence ou failed gera uma única tarefa vinculada por UUID. A criação é transacional com o histórico; não há tarefa por cada movimento, nem deduplicação de divergências entre execuções distintas. A concordância observada não gera tarefa nem certifica pagamentos.

Após aplicar a migração, o operador pode recuperar observações anteriores com `php artisan agents:decisions-sync --limit=100` (repetível, só inclui execuções elegíveis ainda sem tarefa). O painel administrativo apresenta a contagem real de pendentes e até 20 tarefas, pendentes primeiro. Consultar o painel não cria tarefas.

Triagem manual de consola: `php artisan agents:decision-review UUID_TAREFA UUID_ADMIN acknowledged investigation_required`. Aceita acknowledged com investigation_required, evidence_requested ou technical_followup; dismissed com duplicate_observation ou outdated_observation. A identidade é **declarada pelo operador com acesso à consola** e validada como administrador canónico, não autenticada pelo ClubOS nessa sessão. Não equivale a assinatura, aprovação fiscal ou resolução da divergência. A transição é única, só a partir de pending. A UI continua em leitura; será necessária uma ação web autenticada e auditável para aprovações efetivas futuras.

Nenhuma alteração a pagamentos, material, recibos ou alocações e nenhuma ligação à API/Dot; não existe agendamento. CI, migração e ensaio real pendentes.


## Nível 0.3 — triagem web autenticada

O POST dedicado de triagem é protegido por sessão web, autenticação, verificação de email, CSRF e AdministratorAuthority. O servidor usa o utilizador da sessão, ignorando qualquer identificador de revisor fornecido pelo cliente. A transição continua atómica e única; motivos e resultados são limitados à whitelist. A origem fica registada em review_channel (web_authenticated ou console_declared; histórico anterior sem classificação). O painel apresenta motivo e origem sem expor o identificador pessoal do operador. A UI exige seleção explícita do motivo antes de submeter. Arquivar ou encaminhar não valida conciliação nem autoriza operações de pagamento, fiscalidade ou stock. O contrato de rotas é versionado para uma entrada POST adicional, calculado sobre o relatório CI anterior sem alterar os restantes controlos. A CI deve confirmar a correspondência real. Nenhuma API ou agendamento novo.


## Nível 0.4 — capacidade explícita e execução manual no painel

A política AgentExecutionPolicy permite exclusivamente observe para finance.reconciliation-observation, por consola (1–1000 movimentos) ou sessão web administrativa (1–25). Qualquer agente, capacidade ou origem diferente é negado. A execução web é um POST específico, CSRF, auth, verified, AdministratorAuthority e throttle:2,1; não aceita seleção do agente, identidade ou limite através do pedido. Começa com 25 por prudência porque a observação é síncrona; o tempo real tem de ser medido antes de ampliar ou agendar. Usa o mesmo lock e transação de histórico/tarefa. Guarda trigger_channel e triggered_by (operador autenticado, não um atleta analisado); a projeção e os comandos de histórico não expõem o UUID do operador. Os registos históricos mantêm origem nula. A interface mostra o limite e o resultado registado. A política protege apenas este ponto de entrada de agentes, não constitui sandbox de PHP nem autorização de futuros serviços financeiros. Nenhuma API ou agendamento é ativado. CI e teste em produção pendentes.


## Nível 0.5 — livro de reservas de orçamento de IA

AiBudgetLedger contabiliza em micro-EUR inteiros (1 EUR = 1 000 000 micros), período civil Europe/Lisbon. Configuração versionada desativada e limite efetivo 0 EUR; não existe alteração por UI ou variável de ambiente. A proposta de 10 EUR/mês não está aprovada para ativação. Nenhum fornecedor, chave, token, tarifa dinâmica ou chamada externa foi introduzido.

O livro usa um guard singleton bloqueado transacionalmente em PostgreSQL por todas as reservas, liquidações e libertações. Uma reserva positiva e de ID UUID único só autoriza a primeira tentativa; ID repetido, saldo insuficiente, configuração inválida/desativada, custo real anterior superior à reserva no período ou reserva de mês anterior por resolver bloqueiam novas reservas. A liquidação regista o custo efetivo confirmado, mesmo superior à reserva; libertação só quando confirmado que não houve custo. Não há expiração automática de reservas incertas. Uma reserva pertence ao mês de início da tentativa, não necessariamente à data da fatura do fornecedor. O painel apresenta a projeção de leitura sem criar registos.

Antes de ligar uma API, o adaptador deve calcular um máximo defensável em EUR com tokens/ferramentas/tarifas e taxas aplicáveis, impor limites no fornecedor, reservar antes de enviar e não reenviar com a mesma autorização; contabilizar tentativas falhadas e reconciliar custos e faturação. Este livro é um gate interno, não garante sozinho um teto de faturação de terceiros. O próximo lote pode implementar adaptador em modo simulado e controle de preços; a ativação real requer decisão expressa. Teste PostgreSQL com dois processos independentes acrescentado à CI, além dos testes de ciclo, mudança de mês e UI. Nenhuma rota ou operação financeira existente modificada.


## Nível 0.6 — laboratório de IA simulado

AiAssessmentProvider define o contrato de classificação estruturada e utilização; nesta fase AiSimulationRunner injeta explicitamente apenas SimulatedAiProvider, determinístico e local. AiAssessmentRequest constrói apenas três fixtures sintéticas (divergências, evidência insuficiente e concordância histórica); não aceita prompts, documentos, atletas ou dados reais. A resposta limita a classificação a três enums e contabiliza tokens fictícios, dentro do máximo definido no pedido.

AiCostCalculator calcula em micro-EUR inteiros com arredondamento por componente; as tarifas versionadas synthetic-v1 são propositadamente fictícias (2 e 8 EUR por milhão de tokens de entrada/saída). O máximo simulado é 1024 micros e o custo hipotético 512 micros por fixture; não são tarifas verificadas, faturas nem estimativas de um fornecedor real. Não há rede, chaves, gasto, reservas no livro de IA, execução operacional ou tarefa na caixa de decisões. História própria digital_office_ai_simulations, operador de sessão guardado e excluído da projeção; sem texto livre. O POST tem CSRF, auth, verified, AdministratorAuthority e throttle:6,1; a leitura não executa. O contrato de rotas é atualizado sobre artefacto CI efetivo. Testes cobrem os três cenários, arredondamento, isolamento, autorização e UI. CI e deploy pendentes; futura API precisa de preços reais, autorização, minimização de dados, limites e integração do livro de orçamento.


## Nível 0.7 — agendamento diário local com opt-in

O scheduler Laravel regista agents:observe-scheduled diariamente às 06:30 Europe/Lisbon, limite fixo 25, withoutOverlapping(10). O comando fica inativo por defeito; requer ativação explícita no painel por administrador canónico e uma observação manual tecnicamente concluída (inclui resultados que exigem revisão). O POST protegido guarda a última alteração e UUID do administrador sem mostrar este identificador no painel. O bloqueio de emergência DIGITAL_OFFICE_SCHEDULE_BLOCKED e a existência do scheduler financeiro legado ativo impedem o arranque; a opção pode ser desligada no painel mesmo quando bloqueada. Desligar impede novas execuções, não cancela uma já iniciada. Se o bloqueio temporário for removido, a opção persistida mantém-se.

A execução usa a mesma política e lock financeiro das observações manuais; scheduled_for + agent_key únicos permitem apenas uma execução registada por dia civil, mesmo após falha classificada. Não há catch-up de dias perdidos; uma chamada manual do comando pelo operador fora do horário também usa a quota diária. O cron/worker real da VM precisa ser confirmado antes da ativação. Só grava histórico e triagem, sem emissão, conciliação, comunicações, IA externa ou orçamento. Testes validam opt-in, bloqueios, idempotência, mudança de dia, isolamento e UI. Contrato de rotas recalculado sobre CI real. CI e ensaio em produção pendentes.


## Nível 1.0 — catálogo de agentes e primeira especialização fiscal

ObservationCatalogue define as chaves, limites, locks, rótulos e métricas permitidas para conciliação e documentos fiscais. O router da observação existente aceita selected_agent unicamente da allowlist, sem escolher classe, capacidade, limite ou operador. A execução fiscal é manual, 25 pedidos recentes na web, até 100 na consola (agents:observe fiscal.document-observation --limit=25). O agendamento permanece exclusivo da conciliação. A auditoria canónica FiscalDocumentAuditService aceita um sample_limit opcional validado, sem alterar a seleção normal do comando de auditoria completa; amostra vazia não carrega todos os pagamentos/alocações. A amostra ordenada por criação mais recente não prova ausência de divergências nem deteta necessariamente duplicados fora da amostra. Os resultados da auditoria são ocorrências, não contagens de documentos únicos, e elegibilidade local não é autorização de emissão.

FiscalObservationAgent só devolve números agregados, sem referências externas, nomes, IDs de membros ou documentos. A fila comum identifica o agente a partir da execução e mantém as regras de triagem humana. O painel mostra a amostra, avisos, críticos, pendentes, emitidos, discrepâncias e duplicações; não chama Wintouch, não escreve dados de negócio, não emite nem altera recibos. Sem novas rotas, migrações, API, orçamento ou agendamento fiscal. Testes cobrem limites, compatibilidade da auditoria completa, autorização, isolamento e projeção separada. CI e ensaio real pendentes.


## Nível 1.1 — observação de Tesouraria

TreasuryObservationAgent reutiliza exclusivamente CurrentAccountService::summarize por utilizador, com o mesmo universo de utilizadores do comando de auditoria canónica (não apenas atletas ativos). Consulta por ordem estável de ID, até 10 utilizadores no painel e 50 na consola. Não há paginação/rotação da amostra nesta etapa; a métrica sample_truncated distingue uma amostra incompleta. Não representa a posição financeira global do clube nem a conta de uma família (por exemplo, créditos atribuídos apenas à família ficam fora). Os resultados refletem os estados canónicos de cada conta no momento das leituras, não um snapshot transacional ou uma auditoria integral.

Agrega montantes em cêntimos e projeta euros: bruto em aberto, crédito disponível, ajuste manual, saldo líquido (positivo = devedor) e montante classificado como vencido pelo serviço. O ajuste não é dívida por si só. Não reclassifica pagamentos parciais nem calcula vencimento de forma paralela. A tarefa de revisão é apenas um sinal de saldo líquido devedor em conjunto com montante classificado como vencido; não indica erro contabilístico, incumprimento certificado ou autorização de cobrança. A amostra parcial sem sinal de revisão é evidência insuficiente. Não guarda identificadores ou descrições de membros/faturas, não emite, cobra, altera dados financeiros ou envia avisos. Reutiliza o catálogo, lock, política administrativa, histórico separado e fila comum, sem novas rotas, migrações, integrações ou agendamento. Antes de escala integral, medir desempenho e definir cobertura, rotação e tratamento familiar. CI/ensaio real pendentes.


## Nível 1.2 — observação de Secretaria

SecretaryObservationAgent limita a seleção por ID a membros com estado ativo (25 no painel, 100 na consola), resolve tipos através de MemberTypeResolver e atividade desportiva através de MemberDataReadService::sportsPayload; só analisa documentação dos atletas desportivamente ativos dentro da amostra. A seleção não é uma lista completa ou rotativa, e os não atletas ocupam vagas na amostra. A métrica sample_truncated explicita cobertura parcial; uma amostra sem atletas ou parcial sem sinais é evidência insuficiente.

Reutiliza a configuração de membros e MemberDocumentDataResolver::profileDocuments. Sinais: ficha sem ficheiro na configuração, ausência de validação registada RGPD ou federação, atestado sem data válida registada, data de validade registada anterior a hoje ou entre hoje e +30 dias (Europe/Lisbon, limites inclusivos para a janela de aviso). A data é a mesma projeção valid_until do portal; não se presume prazo legal, necessidade de renovação federativa, arquivo inexistente, aptidão médica ou obrigação universal. Não interpreta recusas como infrações, nem lê anexos. Uma pessoa pode figurar em múltiplos sinais, mas é contada uma vez em review_athletes. O resultado observado não certifica conformidade. A equipa deve confirmar as situações em Membros.

Só números agregados são persistidos; nenhum nome, ID de membro, caminho, data individual ou conteúdo clínico. Usa a caixa de triagem existente, sem avisos, alteração de inscrições, emissão de documentos, chamadas externas, agendamento, novas rotas ou migrações. O painel encaminha para Membros; permanece manual e administrativo. CI e primeira observação real pendentes; cobertura integral, tratamento específico de renovação e notificações futuras exigem regras e validações próprias.


## Nível 1.3 — observação de Comunicação

CommunicationObservationAgent usa uma projeção limitada de CommunicationAsyncPipelineAuditService sobre os registos de entrega por destinatário mais recentes (25 no painel, 100 na consola, por created_at e ID). Seleciona identificadores apenas internamente para limitar as queries de agregação. Não seleciona contactos, tokens, conteúdo, erro textual ou referências de fornecedor para histórico. Não altera os predicados ou âmbito da auditoria completa existente: os seis predicados de retry devido/futuro, tentativas esgotadas, processamento parado e sucesso gerido sem fornecedor/referência são agora reutilizáveis com ou sem IDs. Contadores de estado não equivalem a pessoas distintas; a marca processing_at pode coexistir com outro estado.

A revisão é sinalizada nas mesmas ocorrências de tentativas esgotadas, processamento parado ou sucesso gerido sem referência/fornecedor; retries devidos/futuros são apenas informação, sem reenvio. Uma amostra parcial sem sinais é evidência insuficiente. Não certifica receção humana nem cobre toda a fila, campanhas, rascunhos, webhooks ou contas sociais. Não cria campanhas, textos, notificações, publicações, jobs, reenvios ou alterações a preferências. O painel encaminha para Comunicação; nenhuma nova rota, migração, agendamento ou integração externa. Antes de criação de rascunhos ou envio, definir contrato separado de aprovação e regras dos destinatários. CI/ensaio real pendentes.
