# ClubOS · Continuidade da gestão assistida

## Saldos de abertura de 2026/27

No Banco, abrir os saldos do Excel. A conferência separa valores pagos e em aberto e lista entradas possíveis do ordenante desde setembro, independentemente do filtro do extrato. O lote de criação requer meses explícitos de 2025/26, tarifa coerente, titular único, mensalidade de setembro e ausência de indícios de pagamento por resolver. As datas de vencimento seguem a configuração do clube. Cada linha criada indica a origem e o responsável. A operação não emite recibos nem movimenta o banco. Adiantamentos, épocas mais antigas e diferenças ficam para revisão.

## Importação única de 2025/26

Em Banco, o administrador escolhe Acerto inicial e fornece o Excel. O navegador extrai apenas as parcelas, os nomes de atletas e executantes, as referências bancárias anteriores a setembro de 2026 e os saldos transitados. Uma cópia cifrada destes dados fica associada à empresa. Uma repetição idêntica é aceite sem duplicação. Outra versão é recusada.

A numeração Wintouch liga parcelas e transferências agrupadas. Números repetidos entre séries, diferenças e dados insuficientes exigem revisão. Um recibo encontrado no arquivo fica fora da liquidação corrente. Conferido no Excel não prova envio nem altera saldos, pagamentos ou pedidos fiscais. A aplicação dos saldos exige descontar operações posteriores.

## Recuperação de mensalidades anteriores

No Banco, o lote discrimina as mensalidades históricas que vai criar. A análise não escreve pagamentos. Um recibo de uma única mensalidade com mês e ano explícitos da época anterior requer titular identificado, valor igual à mensalidade de setembro do titular e transferência inequívoca. O vencimento interno segue as definições do clube. A confirmação cria e liquida a mensalidade e associa o documento já emitido na mesma transação. Divergências ficam por rever.

## Banco e Wintouch em 15 de dezembro de 2026\n\nO Banco substitui o separador de importação de recibos. O administrador importa o extrato uma vez. As sugestões das novas linhas e a atualização dos documentos correm em paralelo no navegador. Mantenha o Banco aberto até terminar. O período filtra as datas bancárias e de emissão. As referências mensais podem ser anteriores a setembro. Uma inscrição anual de 20 € já distribuída no mesmo pagamento de setembro pode partilhar o recibo quando ambas as parcelas e os pedidos coincidem. Não criar uma segunda inscrição.\n\nObjetivo seguinte — completar as operações históricas em falta, agregar equipamentos e despesas de atletas, autorizar a emissão na Wintouch e arquivar o documento no agregado antes do envio. Operações do clube, donativos e provas têm de permanecer distintos das mensalidades.\n
## Recibos de 15 de dezembro de 2026

Ao abrir Importar recibos o ClubOS renova os detalhes antigos com Product_Document_Details.Product e Payments. A confirmação em lote distingue pagamentos anteriores de novas liquidações. Apenas associa um pagamento anterior se coincidem titular, mês, valor, alocações e pedido fiscal. A falta de valor na Wintouch mantém o documento em revisão.

## Continuidade em 14 de dezembro de 2026

A Direção deve supervisionar decisões e exceções. A primeira aplicação deste princípio é a conferência financeira. O objetivo é medir o esforço poupado e reduzir erros antes de delegar operações.

| Área | Estado | Próxima verificação |
|---|---|---|
| Índice Wintouch, recibos históricos, extrato e períodos | Disponíveis em produção até à integração #418 | Confirmar a cobertura dos dados reais desde setembro |
| Conferência documental | Implementação de nível 0 nesta alteração | Confirmar a publicação no CI e validar uma amostra autorizada |
| Sugestões bancárias | Avaliação em observação com testes sintéticos | Medir identificação do ordenante e distribuição separadamente |
| Gabinete Digital, motor comum e autonomia superior | Planeados | Unificar exceções, permissões, evidências e decisões antes da execução |

### Conferência de documentos e conciliação assistida

Em Financeiro → Importar recibos, o administrador vê primeiro as exceções. O ClubOS consulta o detalhe individual das faturas-recibo do período em falta ou com mais de 30 minutos, através de GET na Wintouch. Apenas os campos de evidência são guardados no índice cifrado local. A sincronização geral em Configurações → Clube continua necessária para descobrir novos documentos. Se falhar uma leitura, a aplicação do lote fica suspensa até atualizar a análise.

A verificação do extrato considera 31 dias de cada lado da emissão, incluindo datas fora do filtro. A proposta exata exige uma transferência integral disponível, nome de ordenante coincidente, diferença até sete dias, NIF associado a um único titular, meses explícitos, mensalidades do próprio titular sem pagamentos nem pedidos fiscais, ausência de duplicações ou conflitos e pontuação máxima pelo motor bancário. A soma dos pagamentos do documento, o saldo bancário e o total em aberto têm de coincidir em cêntimos. As associações familiares que exigem escolher entre beneficiários ficam para revisão.

A leitura não liquida operações. A direção autoriza em conjunto as correspondências exatas por período. O servidor recalcula as propostas, verifica a assinatura do lote e bloqueia os registos antes da aplicação. Usa buildSuggestion e confirmSuggestion do serviço bancário e markIssued para registar o documento já existente. Uma falha reverte o lote. Não há pedidos de emissão à Wintouch. O histórico sem mensalidade, as despesas e a emissão em falta não são resolvidos automaticamente nesta etapa.

### Ponto de retoma

Conferir a amostra desde 01/09/2026 com originais, séries, estados de anulação e pessoas responsáveis. Distinguir mensalidades, equipamentos, patrocínios, donativos e inscrições de clubes ou individuais. Depois confrontar com os movimentos bancários e despesas. Incluir pagamentos de irmãos, parciais e múltiplos. Registar as correções, os falsos positivos e a distribuição correta, sem presumir que o histórico manual está certo. Encaminhar conflitos para a futura caixa de decisões. Qualquer liquidação autorizada deverá reutilizar PaymentAllocationService. A evolução para propostas ou execução requer evidência e políticas explícitas.

## Utilização dos recibos

Em Financeiro → Importar recibos → Importar ou rever ficheiros PDF, importar um PDF individual até 10 MiB, um ZIP ou a pasta pendente. Abrir o original e conferir titular, referência, data e montante. Quando há vários valores distintos, indicar o total confirmado no PDF. A extração original mantém-se separada do valor revisto. Verificar esse valor antes de guardar, pois uma segunda alteração fica bloqueada. Em Corrigir, escolher até 50 operações do mesmo titular. Associar o recebimento bancário e confirmar os itens revistos. A associação bancária preserva a escolha manual.

O campo invoice_id mantém a primeira operação para compatibilidade. metadata.invoice_ids guarda a seleção e metadata.allocations a distribuição confirmada. O original e o respetivo SHA-256 são verificados antes da liquidação. Cada operação fica ligada ao mesmo PDF. PaymentAllocationService distribui o pagamento e os registos de alocação bancária referenciam as linhas correspondentes. A importação não cria pedidos de emissão, nem entrega artigos. Um movimento pode manter saldo disponível para outros documentos. Uma falha reverte o lote selecionado. Os registos de diagnóstico não substituem o estado transacional persistido.

Bloquear e rever manualmente documentos já registados, operações com pedidos ativos, divergências de total ou de titular e PDFs em falta. Não voltar a liquidar operações pagas. Não reclassificar equipamentos como donativos. A confirmação contabilística é externa.

## Observação bancária

Executar manualmente com acesso à consola da aplicação.

```sh
php artisan financeiro:observar-conciliacao --limit=250
```

Amostra de 1 a 1000 entradas conciliadas mais recentes. Compara sugestões guardadas antes da primeira alocação confirmada com o conjunto final de faturas e cêntimos. A pontuação máxima define a proposta. Empates com distribuições diferentes ficam em ambiguous. Sem previsão anterior conta como no_prediction. Casos incompletos ou fora do âmbito de faturas ficam em unsupported. exact_pct mede a distribuição integral e target_pct mede as faturas identificadas entre os casos classificados (ranked). Não são métricas de identificação pessoal ou de precisão de um modelo de IA. As sugestões podem ter sido revistas depois da criação. A avaliação é retrospetiva e não autoriza execução automática.

O comando devolve JSON e regista apenas contagens e taxas em financeiro.observacao.v1. Não há chamadas a fornecedores de IA. O agendamento às 06h15 no fuso da aplicação exige Scheduler ativo e CLUBOS_RECONCILIATION_OBSERVATION=true. Desligado por defeito. Usar cache partilhada para coordenar vários processos.

## Testes e entrega

PHP 8.4 local, dependências dos ficheiros lock, SQLite em memória e PostgreSQL 17 isolado. O primeiro ensaio de 14 testes detetou uma regressão no campo bank_statement_id. Corrigida. A segunda regressão era a mensagem que exigia ZIP. Testes finais abaixo.

SQLite registou 781 testes, 4038 asserções, zero falhas e quatro omissões. Três cenários violam chaves estrangeiras e o quarto foi executado em PostgreSQL.

```sh
php vendor/bin/phpunit tests/Feature/Financeiro tests/Unit/ReceiptAllocationPlanTest.php
npm run typecheck:ratchet
npm run build
```

Em base PostgreSQL exclusiva de testes com sufixo _test, executar ReceiptImportFlowTest e PostgresMixedBankReconciliationConcurrencyTest separadamente. Nunca usar produção. Passaram 12 testes com 75 asserções e um teste com 19 asserções. A concorrência cobre o serviço misto bancário existente. O ensaio avulso entre lotes é descrito abaixo. TypeScript sem erros. Build concluído com avisos de recursos estáticos e dimensão de bundles. Extração independente de PDF sintético por pdftotext confirmada. Os testes HTTP usam extrator simulado.

Sem migrations. Atualização de dependências nos dois ficheiros lock, incluindo symfony/polyfill-time como dependência transitiva. Exigir CI, verificação do extrator na VM, cópia recuperável de base e PDFs e ensaio em staging. A integração em main pode acionar deploy automático. Para recuar, suspender confirmações e agendamento, repor a versão anterior e preservar os originais. A reversão de código não anula pagamentos. Rever os lotes por ID e evitar executar reparações fiscais antigas contra recibos importados.

## Continuação

1. Validar em navegador o fluxo de lote e os recibos mistos com documentos anonimizados. Testar colisões de número e hash entre lotes em PostgreSQL. Rever edição auditada de montantes e duplicados por série.
2. Criar associação documental a pagamentos já liquidados, com testes de ausência de novas receitas, pedidos ou stock. Modelar separadamente parcelas e agregados familiares antes de permitir um PDF para vários titulares.
3. Guardar versões imutáveis das sugestões antes da decisão e comparar com um conjunto rotulado. Medir cobertura e falsos positivos antes de experimentar modelos externos. Não transmitir dados pessoais.
4. A [referência Wintouch Cloud](https://gateway.wintouchcloud.com/swagger/index.html?urls.primaryName=Identity+API+-+v1) confirma REST. O esquema Identity anuncia Bearer e ApiKey. Não confirma acesso fiscal do BSCN. Verificar licença, custo, autenticação por entidade, clientes, consulta e emissão, PDF, séries, anulações e notas de crédito com o fornecedor. Não usar rotas presumidas.
5. Prosseguir com o motor comum de tarefas, auditoria, permissões e caixa de decisões. Permanecem pendentes correio, documentação, contabilidade, tesouraria, inventário, gestão institucional, desporto, comunicação e relatórios.

## Correção das dependências na PR 412

A primeira execução da CI parou perante 57 avisos Composer em 11 pacotes. A atualização foi resolvida para PHP 8.3, incluindo Laravel 13.46.0. A auditoria Composer voltou a zero. A auditoria npm também voltou a zero após atualizar package-lock.json sem forçar versões principais das dependências diretas. Mantêm-se os critérios de segurança existentes. Repetidos os testes financeiros em SQLite e os dois grupos PostgreSQL com as novas versões. Validar sempre a CI do último commit. O deploy é automático em main após os controlos configurados.

## Verificações adicionais

- Comparação com ad88f918 usando os dois ficheiros composer.lock. As 520 assinaturas ordenadas mantêm-se, exceto o método QUERY acrescentado pelo Laravel nos 23 redirecionamentos de compatibilidade. Nova referência de topologia e teste explícito que restringe QUERY ao RedirectController. Os 43 testes de rotas, definições e páginas passaram com GD disponível.
- Ensaio avulso em PostgreSQL 17 isolado, com dois processos PHP, dois PDFs sintéticos extraídos por pdftotext, lotes e recebimentos distintos, mas o mesmo número após revisão. Um processo confirmou e outro rejeitou o duplicado. Estado final de um pagamento, uma operação paga e um item importado. Converter este ensaio em teste permanente e repetir por hash.
- O esquema [Legacy v1 da Wintouch](https://gateway.wintouchcloud.com/swagger/docs/v1/legacy) documenta consulta de entidades e séries e operações GET e POST sobre documentos de produtos e de liquidação. A existência de métodos de reimpressão ou remoção não comprova obtenção do PDF original, anulação fiscal ou emissão de notas de crédito. Não foram utilizadas credenciais, nem executadas operações de negócio.

## 13 de dezembro de 2026 · Associação documental implementada na branch

Em Financeiro → Importar recibos → Corrigir, escolher «Anexar a uma operação paga». Escolher o titular e uma única operação paga com alocações confirmadas. Conferir original, data, número e total. As notas internas ficam guardadas com o responsável pela revisão. Guardar a seleção e confirmar a importação. O resumo distingue as associações documentais das novas liquidações. A mudança para este modo remove a escolha de banco. A consulta e a confirmação exigem edição da importação e do painel financeiro.

O serviço PaidReceiptLinkService verifica o total pago em cêntimos, saldo zero, pagamentos confirmados, titular e conflitos documentais. O original é verificado dentro da transação do lote. Uma operação pode ter vários pagamentos confirmados. O PDF deve cobrir o valor integral. A associação guarda os identificadores dos pagamentos e alocações nos metadados do item. Não cria mapas, pagamentos, movimentos de stock ou pedidos fiscais.

- Sem pedido, apenas regista o original na operação.
- Um único pedido de recibo pendente passa a emitido internamente através de ExternalFiscalReceiptRecordingService, se passar os controlos de registo manual. Sem chamada à Wintouch.
- Um único pedido já emitido exige o mesmo número, data e valor. Não substitui um PDF existente.
- Pedidos em processamento, anulados, eliminados, com erro ou múltiplos exigem revisão. A confirmação de um lote com conflito é revertida.

Validação com dados sintéticos em SQLite e PostgreSQL 17 e ensaio em Chromium com PDF de 80 euros. O ensaio identificou e corrigiu o tipo do montante devolvido pela API. Os testes cobrem autorização, repetição, conflito de número, diferença de um cêntimo e ausência de alterações nas contagens financeiras e de stock. Sem migration. A reversão de código preserva as associações já registadas. Antes de reverter, suspender confirmações e rever os itens preparados no modo documental.

Próximo trabalho: preservar a decisão do operador perante edições simultâneas, testar associação de várias parcelas históricas com um único PDF e introduzir suporte a documentos parciais e famílias. Não assumir que um recibo parcial cobre a totalidade de uma operação. Permanecem pendentes integração e deploy após verificação de recuperação da VM.

## 13 de dezembro de 2026 · Distribuição familiar e parcial

Implementada na branch de desenvolvimento para liquidação de operações em aberto. Substitui a limitação anterior de um titular e saldos completos neste modo. A associação documental a operações já pagas mantém o âmbito anterior.

1. Em Financeiro → Importar recibos, abrir Corrigir e selecionar o titular. Escolher «Apenas o titular» ou um dos seus agregados ativos.
2. Marcar as operações e preencher os montantes de cada parcela. A vírgula e o ponto são aceites na interface. A soma deve corresponder ao recibo e cada parcela tem de caber no saldo da operação.
3. Guardar, associar o banco e confirmar. A pesquisa considera o saldo disponível, mesmo quando o movimento original é maior que o recibo. Se existir outro recibo para o mesmo movimento, repetir com o saldo restante.
4. Se houver uma alteração concorrente, atualizar e rever o lote. Não repetir o pagamento manualmente.

ReceiptFamilyScope verifica novamente a pertença ao agregado sob bloqueio. Não deduz parentesco por apelido. O pagamento identifica o titular e o agregado, enquanto bank_transaction_allocations.user_id identifica o titular da operação. Não há aprendizagem de alias individual em modo familiar. A confirmação compara o resumo criptográfico da revisão com os dados bloqueados e valida os valores novamente. Os clientes que enviarem family_id ou amounts devem incluir reviews indexado pelo ID do item, com o review_hash devolvido após a última edição.

Em documentos familiares ou parciais, cada PDF permanece no item original associado à alocação bancária. A coluna receipt_import_item_id da operação conserva a primeira referência para impedir reemissões. Não tratar esse campo como prova de cobertura integral. Consultar todas as alocações e os PDFs por lote. Não há distribuição automática às famílias. Uma operação parcialmente paga antes da importação sem histórico documental compatível exige revisão antes de outra parcela parcial. Verificar manualmente a cobertura fiscal dos saldos liquidados fora deste circuito.

Teste com dois irmãos, mensalidade de 30 euros e equipamento de 50 euros, transferência de 80 euros e recibos de 45 e 35 euros. Ensaio Chromium com PDFs sintéticos e verificação em SQLite de um pagamento, três alocações, dois saldos a zero e nenhum movimento de stock ou novo pedido fiscal. Teste de regressão em ReceiptImportFlowTest também cobre exclusão de um membro após revisão, excesso de saldo, alteração concorrente e repetição. Sem migrações. Antes de reverter, suspender confirmações e rever distribuições pendentes. Versões anteriores não interpretam estes montantes nem agregados e não devem confirmar esses itens.

Continuação recomendada: consulta consolidada dos documentos por operação, deteção de cobertura documental incompleta quando coexistem pagamentos manuais e importados, e validação em staging com PDFs anonimizados. A publicação continua dependente da verificação de recuperação da VM.

## Recuperação dos originais privados

Em 13/12/2026 às 07h08 UTC, o [monitor da Oracle](https://github.com/Bzuzinho/ClubOS/actions/runs/49080206290) confirmou a integridade da cópia local e os indicadores de cópia externa e restauro. Essa versão arquivava storage/app/public e a base de dados, mas não incluía os originais privados dos lotes. Não usar o estado anterior para afirmar que esses PDFs foram recuperados.

A versão proposta acrescenta application/receipt-storage/private/imports/receipts/batches ao arquivo cifrado existente. Apenas inclui PDFs desses lotes. Exclui pasta pendente e restantes pastas privadas. O destino, a cifra e a retenção não mudam. Antes de ativar, verificar espaço local e remoto para o volume adicional. O teste de restauro lê a tabela receipt_import_items da base temporária e verifica caminho e SHA-256. A contagem de ficheiros pode ser superior à de registos porque a cópia da base antecede o arquivo. O monitor indica receipt_pdf_count e receipt_rows_verified. Arquivos antigos sem essa verificação não comprovam a recuperação dos PDFs.

Em ambiente isolado, restaurar a árvore application/receipt-storage dentro de storage/app sem substituir originais existentes, com acesso privado pelo utilizador da aplicação. Conferir os hashes antes de disponibilizar documentos. Falha de verificação exige preservar os arquivos e investigar os originais em falta ou modificados. Antes de reverter para a versão antiga do agendamento, garantir uma cópia separada dos novos lotes, pois os arquivos seguintes voltarão a omitir os PDFs. As validações locais utilizaram dados sintéticos. Falta comprovar o primeiro ciclo externo com a nova versão.

## 14 de dezembro de 2026 · Wintouch Cloud em leitura

O comando manual `php artisan finance:wintouch-check` consulta a primeira página de empresas (até 100) e mostra apenas a contagem. Com `--commercial` exige que o UUID configurado esteja nessa página e pede uma amostra de um registo de cada recurso. Uma lista vazia é assinalada. O primeiro erro interrompe a execução. Não há agendamento, escrita, importação, emissão, reimpressão ou alteração do modo `manual_wintouch`.

O cliente permite exclusivamente GET em gateway.wintouchcloud.com para enterprises, entities, products, document_types, document_series, product_documents e settlement_documents. Paginação por limit e skip. O comando restringe as consultas comerciais à empresa configurada. O cliente valida o formato do UUID e envia x-current-enterprise nas seis consultas comerciais. Não segue redirecionamentos nem mostra corpos de resposta. Não ativar rastreio HTTP com credenciais reais.

### Preparação no servidor

1. Substituir a chave exposta, confirmar com o fornecedor as permissões de leitura, o custo, a versão e o esquema aceites. Usar credenciais dedicadas com permissões mínimas. Identity documenta Bearer e ApiKey. O contrato comercial exige Authorization e não especifica o esquema nem o valor de apiVersion.
2. Configurar no ambiente privado WINTOUCH_API_VERSION (1 ou v1 conforme confirmação), WINTOUCH_AUTH_SCHEME (Bearer ou ApiKey), WINTOUCH_READ_TOKEN (apenas o valor, sem prefixo) e WINTOUCH_ENTERPRISE_ID (UUID da empresa confirmado, nunca o código comercial). O token é fornecido externamente, sem login ou renovação automática. Não guardar segredos em Git, argumentos ou capturas.
3. Ativar WINTOUCH_READ_ENABLED=true apenas no ambiente autorizado e atualizar a cache de configuração, se usada. Executar primeiro sem opções e depois com --commercial. Verificar a resposta de cada consulta. O teste de empresas por si só não comprova acesso aos documentos.
4. Para desativar, definir WINTOUCH_READ_ENABLED=false, retirar o segredo e renovar a cache de configuração. Não há migrações.

### Evidência e limites

Foram verificados localmente os sete exemplos GET da especificação Cloud v1 de 14/12/2026 com HTTP simulado. As especificações e os exemplos originais ficam fora do repositório. Os testes permanentes usam dados sintéticos. Os exemplos de reimpressão indicam ligação a PDF, mas são operações POST e não fazem parte deste diagnóstico. Antes de importar, validar identidade fiscal, série, número e referências externas para impedir duplicações. Não houve chamadas reais.

## 14 de dezembro de 2026 · Chave gerida pelo administrador

Em Configurações → Clube → Wintouch Cloud, indicar o código da empresa tal como aparece no portal (incluindo zeros iniciais), a versão e a chave sem prefixo. Testar e guardar consulta a primeira página de empresas por GET com ApiKey. Exige correspondência única do código e guarda o UUID devolvido. Assume-se licença disponível por indicação da Direção. Validar empresas não prova acesso a documentos. A emissão continua manual.

A configuração do painel tem precedência sobre as variáveis de ambiente indicadas acima. Antes do primeiro registo aplica-se a configuração anterior do servidor. Desligar elimina a chave guardada e impede a reativação por um segredo antigo do ambiente. Revogar a credencial junto da Wintouch é uma operação separada. A interface mostra apenas estado, código e versão. A alteração regista o administrador e a data. A chave é cifrada com o mecanismo Laravel. Preservar APP_KEY para recuperação, proteger as cópias e excluir corpos dos pedidos e cabeçalhos de autorização de qualquer registo de diagnóstico.

A migração 2026_12_14_120000 cria apenas wintouch_settings. Aplicar antes de servir a nova versão. Testar em ambiente isolado com respostas simuladas. Para reverter, desativar também a configuração de ambiente antes de repor código antigo. Preservar a tabela na reversão, pois o down elimina a configuração. A chave da captura não foi incluída no código. Preparar substituição por ter ficado visível.

A rota PUT configuracoes/clube/wintouch exige autenticação, acesso ao módulo e autoridade de administrador. O contrato de rotas passa de 520 para 521, preservando as anteriores. A nova operação grava a configuração local, sem pedidos de escrita à Wintouch.

## 14 de dezembro de 2026 · Sincronização comercial de leitura

Em Configurações → Clube → Wintouch Cloud, um administrador com ligação verificada pode iniciar «Sincronizar dados». Manter o separador aberto. O painel indica contagens e data da última leitura concluída por categoria. Parar interrompe os pedidos seguintes. Um pedido já enviado pode terminar. Recomeçar cria uma nova leitura e descarta apenas a tentativa incompleta da mesma empresa e categoria.

O ClubOS consulta por GET clientes (entidades com IsClient), produtos, tipos, séries, documentos comerciais e liquidações, em páginas de 50 com limit e skip. Uma resposta com menos de 50 linhas termina a categoria. Não se garante uma fotografia transacional de um sistema externo em mudança. Em caso de repetição de identificadores, erro remoto ou mudança de credencial durante a consulta, mantém-se a versão completa anterior. A empresa e a categoria isolam os índices. Os dados selecionados ficam cifrados pelo Laravel. Não há associação automática a atletas, alteração de pagamentos, emissão, stock ou transferência de PDF. As contagens de documentos podem incluir outros tipos além de faturas.

A migração acrescenta wintouch_sync_runs e wintouch_sync_rows. Antes da primeira troca, repetir a verificação de recuperação. Após a troca, o diagnóstico de leitura consulta empresas e pede uma linha por recurso com a configuração verificada. O registo de publicação filtra apenas os estados de leitura. Uma indisponibilidade externa não reverte a aplicação. A reversão da aplicação mantém as tabelas. Não executar down para reverter código, pois remove os índices locais. A chave continua gerida em Configurações. Após desligar, os índices deixam de ser apresentados e permanecem na base. O comando finance:wintouch-check --commercial verifica também as categorias seguintes se uma consulta comercial falhar e devolve erro no final.

## Recuperação financeira · 14 de dezembro de 2026

Em Financeiro → Importar recibos, as entradas por distribuir e as pagas sem recibo local aparecem na análise. Em caso de indisponibilidade da Wintouch, usar Conferir recebimentos. A lista bancária mostra o saldo positivo disponível de cada linha bancária, por data do movimento, com sugestões previamente gravadas. Pode incluir entradas alheias a mensalidades. As restantes listas mostram mensalidades pagas ou parciais sem referência documental local, por data das alocações e pagamentos confirmados. Sem alocações, usa-se a data de pagamento e o valor pago da mensalidade. A data apresentada é a mais recente da seleção. Só se incluem pagamentos datados. Não somar as duas origens.

A separação entre pedidos já em fila, inexistentes e a rever evita duplicar a emissão. Verificar documentos externos, movimentos anteriores, numerário e pagamentos familiares antes de tomar decisões. A leitura não cria pedidos nem liquida mensalidades.

Atualizar o índice em Configurações → Clube → Sincronizar dados. Analisar período mostra os nomes das linhas e a soma dos pagamentos quando a resposta comercial inclui esses campos. Esse valor pode diferir do total faturado. O NIF identifica possíveis titulares, sem garantir o atleta beneficiário. O filtro Meses de épocas anteriores usa referências explícitas de mensalidade com mês e ano anteriores ao setembro da época da emissão, excluindo agosto e vínculos a eventos. O registo no agregado é um indício. Confirmar sempre com o original. O índice anterior não contém estes novos campos.

Ponto de retoma · Comprovar cobertura das linhas reais e casos sem identificação, validar manualmente uma amostra de setembro e comparar com o extrato. Se faltarem linhas na leitura individual, verificar os originais e o formato da resposta antes de autorizar novas regras. A reconstrução com aprovação, o registo das correções e a automatização permanecem pendentes. Não gerar dívidas retroativas em massa.
