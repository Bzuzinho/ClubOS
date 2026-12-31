# Agente financeiro — comprovativos de pagamento e extrato

## Contrato de operação

O comprovativo recebido é uma alegação de pagamento, não uma entrada bancária comprovada. A fila de evidências não substitui Payment, PaymentAllocation, BankStatement, MapaConciliacao ou FiscalDocumentRequest. Não emitir antes de confirmar crédito, mesmo que o comprovativo pareça concluído. Não criar material a partir de diferenças de valor.

### Lote 1: receção operacional, sem alterações financeiras

OAuth Gmail exclusivamente de leitura (`https://www.googleapis.com/auth/gmail.readonly`), com identidade verificada por perfil. Configurar no ambiente do servidor, nunca no repositório, e ativar apenas após autorização do clube:

- FINANCE_GMAIL_ENABLED (false por defeito)
- FINANCE_GMAIL_MAILBOX
- FINANCE_GMAIL_CLIENT_ID
- FINANCE_GMAIL_CLIENT_SECRET
- FINANCE_GMAIL_REFRESH_TOKEN
- FINANCE_GMAIL_SINCE (início da época por defeito)
- FINANCE_GMAIL_BENEFICIARY_IBAN
- FINANCE_GMAIL_STATEMENT_ACCOUNT (valor exato de bank_statements.conta)

A ligação Gmail do ChatGPT não fornece credenciais ao ClubOS. Gerar OAuth próprio para a app Google com acesso offline e scope mínimo. Não partilhar tokens no chat.

`php artisan finance:receive-payment-evidence` recebe candidatos não enviados pelo clube, por termos financeiros desde a data configurada; até 20 páginas por execução, mensagens raw completas até 5 MB cifradas, com hash e unicidade por conta/ID; formatos e tamanhos não abrangidos ficam em revisão. Nenhuma etiqueta, leitura ou mensagem é modificada no Gmail. Se ligado, scheduler reavalia a cada cinco minutos mesmo se a leitura Gmail falhar. O parser inicial suporta apenas aviso textual explícito BPI, beneficiário configurado, data, valor e descritivo. PDF e imagem conservados no MIME cifrado, sem OCR nesta fase. A consulta administrativa expõe assunto, estado, data e montante, nunca conteúdo, IBAN ou segredo.

O motor procura linha positiva na conta exata, data, valor e descritivo/referência completos, verifica disponibilidade e sinaliza duplicidade. Sem extrato recente: waiting_statement. A importação posterior é detetada no próximo ciclo. Uma linha candidata não confirma alocação nem determina atleta. Zero escrita em tabelas financeiras, zero emissão, zero envio.

### Próximos lotes (não ativados)

1. Extração de PDF/imagens em sandbox e revisão de ambiguidades, vínculo a membro/família e obrigações preexistentes; repetir validação no servidor, uma única combinação de alocações e sem divergências nem duplicações. Não consumir IA sem política de orçamento autorizada.
2. Confirmação transacional (serviços PaymentAllocationService / FinancialSettlementService / BankReconciliationSuggestionService) com autoridade explícita, locks de linha, recheck de saldo, reversões, idempotência e auditoria. Comprovativo sem extrato só prepara, nunca liquida. Eventual coincidência de data, valor e descrição não prova, por si só, a identidade.
3. Reutilizar FiscalDocumentRequest: preflight e identidade fiscal; adaptar Wintouch Cloud real (atualmente ReceiptIssueTrial limitado a testes e manual_wintouch em produção). Evitar repetição de POST após timeout; verificar documento por ID/referência e guardar PDF oficial antes do envio.
4. Envio exclusivamente pelo pipeline de Comunicação, destinatário canónico (atleta, encarregado, responsável familiar), outbox idempotente e confirmação de entrega. Não enviar documentos sintéticos nem repetir um recibo existente.
5. Incluir testes concorrentes e de recuperação de falha/timeout. Só permitir emissão autónoma depois de validação controlada da empresa real e autorização explícita de ativação.

Rollback: desligar FINANCE_GMAIL_ENABLED e reiniciar cache de configuração; manter a fila cifrada enquanto existir finalidade operacional e definir retenção antes da ativação real. Não reverter migration com evidências existentes sem backup.


### Liquidação autónoma restrita (opt-in separado)

FINANCE_GMAIL_AUTO_RECONCILE=false por defeito. Ativar apenas depois de CI e de provar as referências únicas reais. O motor só usa uma referência completa de pagamento que coincida literalmente na mensagem, na linha de extrato disponível e numa única mensalidade já existente e integralmente em aberto. Bloqueia referências ambíguas, pagamentos prévios, mapas prévios, pedidos fiscais, material, créditos e movimentos mistos. Locks e transação conjunta com FinancialSettlementService e vínculo ao Payment evitam criação repetida. O pedido fiscal canónico nasce da liquidação; emissão e envio permanecem bloqueados. Sem as condições, a evidência entra em revisão, sem pagamento.

### Conta bancária principal (instalações com uma única conta)

Definir `FINANCE_BANK_PRIMARY_ACCOUNT` como referência interna estável em minúsculas (ex.: `bscn-principal`). Quando a conta vem vazia numa criação/importação, o backend usa essa referência; contas explícitas são preservadas. O matcher Gmail herda a referência por defeito, salvo configuração explícita de `FINANCE_GMAIL_STATEMENT_ACCOUNT`. O IBAN do beneficiário continua independente em `FINANCE_GMAIL_BENEFICIARY_IBAN`.

Depois de confirmar documentalmente que todas as linhas antigas pertencem à mesma conta, correr `php artisan finance:assign-primary-bank-account` (simulação) e, só após rever a contagem, `php artisan finance:assign-primary-bank-account --apply`. Recusa contas diferentes, altera exclusivamente a coluna `conta` sem recalcular saldos nem modificar conciliações e é idempotente. Manter a receção e conciliação Gmail desligadas até concluir a preparação.

### Documentos de pagamento locais (opt-in independente)

`FINANCE_GMAIL_DOCUMENTS_ENABLED=false` por defeito. Para ativar, instalar `bubblewrap`, `util-linux` (`prlimit`), `poppler-utils`, `tesseract-ocr`, `tesseract-ocr-por` e `tesseract-ocr-eng` e comprovar que o sandbox funciona como o utilizador do worker. Sem sandbox disponível, a receção falha antes de contactar Gmail; não existe fallback fora do isolamento.

Um documento PDF/JPEG/PNG por mensagem, limite 5 MB, cinco novas mensagens por execução, três páginas de texto PDF ou OCR reduzido da primeira página, OCR monothread, limites de CPU, memória, tamanho de ficheiro e tempo, ficheiros temporários privados, sem acesso ao `.env` nem rede. Apenas dois formatos documentais observados com indicação de execução/conclusão e o formato BPI explícito são interpretados; IBAN exato, data, valor e descritivo inequívocos. Outros layouts, múltiplos anexos, operações não confirmadas ou conflitos entre corpo e documento ficam em revisão. Um documento extraído pode originar candidato bancário. A liquidação documental permanece manual por defeito, mesmo com conciliação exata ligada; o opt-in documental restrito descrito abaixo é independente. Não há emissão ou alteração de Gmail.

A opção não deve ser ligada permanentemente sem resolver retenção de MIME, formas de reprocessamento e validar documentos reais. Os testes usam fixtures sintéticas e um extrator simulado; o funcionamento do sandbox real é uma verificação operacional separada.

### Retenção de cópias técnicas dos emails

`FINANCE_GMAIL_RAW_RETENTION_DAYS` fica vazio por defeito; definir explicitamente entre 30 e 365 dias (proposta operacional BSCN: 90) após aprovação. `php artisan finance:purge-raw-email-evidence` mostra a contagem sem alterar dados; `--apply` remove exclusivamente a cópia MIME cifrada após esse período contado da importação (`created_at`), não da data do email. A agenda diária às 03:25 só existe quando a política está configurada, mesmo com receção pausada. Mantém o identificador Gmail, assunto, hash, extração, estado e ligações bancárias/fiscais; não contacta nem elimina nada no Gmail. Se o original for eliminado manualmente no Gmail e a cópia expirar, deixará de ser possível recuperar o documento original a partir do ClubOS. Esta política é apenas de cópia operacional, não uma política de arquivo fiscal.

### Reprocessamento controlado de evidências

A pesquisa de entrada prioriza assuntos de comprovativos, transferências, pagamentos e mensalidades, além de expressões específicas de confirmação, para reduzir emails administrativos irrelevantes. O IBAN válido do beneficiário é obrigatório antes de registar candidatos. `finance:receive-payment-evidence --retry-unparsed` reavalia até cinco registos existentes sem prova extraída, do menos recentemente tentado para o mais recente; não cria novas evidências, nem renova a cópia MIME/retention, e não liquida pagamentos, mesmo quando o opt-in de conciliação estiver ativo. Agendamentos explícitos e documentos acima do limite não voltam à fila de reprocessamento automático. Motivos de revisão distinguem múltiplos anexos, formato documental e divergência de destinatário/formato textual.

### Aprendizagem de ordenantes, excedentes e validação fiscal

Política operacional autorizada em 18/12/2026:
- Um ordenante não precisa de ser familiar nem de estar registado como encarregado de educação. Uma primeira conciliação manual confirmada permite aprender a associação no serviço canónico `ReconciliationAliasService`. Um atleta ou família pode ter vários ordenantes e descrições alternativas. Um mesmo ordenante com vários destinos possíveis não autoriza escolher automaticamente um deles. Não aprender a partir de uma mera sugestão ou email.
- Reutilizar os aliases confirmados e activos e os pagamentos/alocações do Financeiro, incluindo a invalidação/reversão quando uma conciliação é desfeita. Não criar uma tabela paralela de aprendizagem.
- Coincidência única de data e valor sem descritivo idêntico mantém estado `review_bank` e aponta para o movimento candidato; o Gabinete mostra descritivo, valor por conciliar, referência alegada e eventual associação de ordenante já confirmada. A associação exacta no alias é contexto, não confirmação de que o comprovativo ou a alocação correspondem. Quando há vários titulares confirmados, mostrar ambiguidade. Não entra na via autónoma `bank_candidate`.
- Distribuir apenas pelos movimentos identificados de forma inequívoca; não presumir material pela coincidência de um valor, não liquidar mensalidades futuras automaticamente e não inventar taxas ou movimentos. Valores excedentes são créditos canónicos (`AccountCredit`) do atleta ou da família identificada, disponíveis para utilização posterior sem duplicar o pagamento. Não criar simultaneamente o mesmo crédito em ambas as contas.
- Se existir excedente, a emissão do recibo exige obrigatoriamente validação humana: nenhum pedido desse pagamento pode ser despachado automaticamente para Wintouch ou enviado ao destinatário antes da validação. A regra inclui o valor excedente; a revisão deve mostrar as alocações e o crédito. Qualquer fluxo futuro de emissão deve impor esta condição no servidor e testar os caminhos concorrentes/repetidos.
- Este lote apenas apresenta candidatos e associações já aprendidas, sem alterar pagamentos, créditos, aliases ou pedidos fiscais. A ligação automática entre comprovativos, distribuição dos movimentos, criação de excedente e emissão fiscal continua pendente; utilizar entretanto a conciliação manual canónica.

### Encaminhamento ao motor financeiro canónico

Após a receção/reavaliação, `PaymentEvidenceSuggestionBridge` encaminha até cinco linhas bancárias candidatas por ciclo ao `BankReconciliationSuggestionService::generateForBankStatement`. Apenas a conta configurada e entradas disponíveis; espaçamento mínimo de 30 minutos por linha analisada, preservando rejeições e sugestões activas (não força regeneração). Não transforma a hipótese de correspondência do email numa identidade confirmada. O motor de Financeiro continua a usar os seus próprios aliases, repositório, regras, histórico e movimentos reais para produzir propostas. Se não existir identidade ou proposta adequada, permanece validação manual.

O Gabinete mostra até três propostas existentes, titular, valor distribuído e valor por distribuir; um botão abre a linha seleccionada em Financeiro > Banco, onde a validação, aprendizagem, distribuição e crédito continuam a usar o fluxo canónico. O filtro pode ser limpo; se a linha estiver fora do período escolhido, ajustar o período. Não confirmar sugestões nem criar recibos a partir da ponte. A automação integral e a guarda fiscal obrigatória de excedentes são passos posteriores.

### Liquidação por ordenante previamente validado (opt-in independente)

`FINANCE_GMAIL_AUTO_KNOWN_PAYER=false` por defeito; só funciona juntamente com `FINANCE_GMAIL_ENABLED=true` e `FINANCE_GMAIL_AUTO_RECONCILE=true`, nunca no reprocessamento piloto. Primeiro percurso deliberadamente limitado: aviso textual de pagamento executado, conta configurada, um único movimento com a mesma data e valor integralmente disponível, sem outro comprovativo ou pagamento associado; alias bancário exacto, activo, confirmado, aprendido numa conciliação com operador identificado, sem conflito e referente a um único atleta individual sem agregado; finalidade explícita de mensalidade (descritivo normalizado MENSALIDADE ou MENSALIDADE com nome completo do atleta), uma única mensalidade em aberto até ao mês da transferência e uma única proposta canónica de score 100 que aloca exactamente todo o montante à obrigação. Sem registos prévios de pagamento, mapa, recibo ou pedido fiscal. Sem alocações parciais, material, famílias, outras finalidades, anexos ou créditos neste percurso.

A execução usa `BankReconciliationSuggestionService::confirmSuggestion` e a transação do motor financeiro existente. A ligação à evidência fica registada no pagamento; não re-aprende aliases automaticamente. Uma desconciliação manual preserva a associação aprendida anteriormente e deixa a evidência revertida para revisão, nunca para nova liquidação autónoma. O pedido fiscal canónico não implica emissão externa; Wintouch e envio continuam desativados. A gestão autónoma de famílias, excedentes, alocações compostas e a guarda fiscal obrigatória de créditos ficam pendentes. Não activar a opção antes de testes reais e autorização.

### Guarda fiscal de pagamentos com crédito ou excedente

`FiscalCreditReviewGuard` consulta as alocações e ligações canónicas a pagamentos confirmados, extrato, mapa e lançamentos. Um saldo não distribuído positivo ou um crédito originado pelo pagamento (incluindo crédito já consumido/cancelado, para revisão conservadora) impede a emissão automática de todos os recibos associados. Também exige revisão para liquidações que utilizaram crédito em conta corrente ou lançamentos directamente associados a crédito/utilização. Não se baseia exclusivamente no saldo remanescente. A fila existente de Emissão Fiscal exibe o alerta de validação obrigatória.

O preflight exclui o pedido de qualquer lote de emissão automática; o processador volta a verificar a condição na transação, antes de chamar o adapter externo, bloqueando mesmo se o crédito/excedente surgir depois do preflight. Não muda o estado nem cria novos pedidos, créditos, pagamentos, documentos ou emails. O registo humano de um recibo real já emitido continua disponível no fluxo manual existente; não existe bypass automático por confirmação genérica de um lote. A futura integração real Wintouch deve usar este mesmo guard, e nenhuma rotina de envio poderá enviar um recibo que ainda não tenha documento real emitido/validado. Uma aprovação individual para emissão pela futura API não está implementada neste lote.


### Liquidação documental por referência exata (opt-in independente)

FINANCE_GMAIL_AUTO_DOCUMENT_RECONCILE=false por defeito. Exige cumulativamente receção Gmail, extração documental e conciliação exata ativas. Não alarga a via por ordenante aprendido: a via documental reutiliza exclusivamente ExactPaymentEvidenceSettlement para uma mensalidade existente com referência literal, única, valor integral e data da transferência igual à do movimento importado. Outra linha de igual montante na janela −3/+7, outro comprovativo, divergência fiscal, alocação anterior ou mensalidade emitida após o pagamento requerem revisão. A assinatura do beneficiário validado durante a extração fica no proof cifrado; a configuração atual tem de coincidir. A impressão digital de duplicados continua a usar apenas data, valor e referência, independentemente da origem textual/documental. Evidências históricas sem esta confirmação ou já em revisão não são promovidas automaticamente. Sem novo movimento bancário, movimentação de material, crédito, chamada Wintouch ou envio. Não ativar antes do piloto e autorização específica.


### Conciliação exata com datas bancárias diferentes

FINANCE_GMAIL_AUTO_EXACT_WINDOW=false por defeito. Autoriza apenas a via de referência literal a uma única mensalidade já existente, integralmente em aberto, com movimento real e disponível na mesma conta, valor exato e data dentro da janela inclusiva do comprovativo (−3/+7). A via documental continua a exigir o seu opt-in e confirmação do beneficiário; a via por ordenante aprendido mantém as restrições de data anteriores. Não é suficiente coincidência de montante ou nome. Outra linha de igual montante na janela importada, outra evidência para o movimento, datas futuras ou fatura posterior à data mais antiga do comprovativo/extrato bloqueiam a confirmação. O motor repete as verificações sob o bloqueio existente antes de alocar. Guarda ambas as datas no Payment, contabilizando a data do extrato; a janela apenas cobre os movimentos efetivamente importados, não certifica ausência de linhas ainda desconhecidas. Se a opção for desligada após a seleção, a evidência regressa a revisão bancária, sem novo pagamento. Sem emissão ou envio; ativação sujeita a validação real.


### Comprovativos documentais com ordenante aprendido

FINANCE_GMAIL_AUTO_DOCUMENT_KNOWN_PAYER=false por defeito. Exige cumulativamente receção, conciliação, ordenante aprendido, extração e conciliação documental autorizadas. Reutiliza a mesma validação cifrada do beneficiário e fingerprint do processamento por referência exata, com um movimento bancário importado, único, de igual data e valor e alias confirmado por um operador numa conciliação anterior. A finalidade tem de identificar explicitamente mensalidade/mensalidades e a proposta canónica única deve liquidar integralmente todas as mensalidades elegíveis da pessoa ou família; não se presume finalidade pelo nome do ficheiro ou montante. Mantém todas as verificações de identidade, associação familiar, ambiguidades, reexecução e reversão existentes. Mensalidades emitidas após a data da transferência, rejeições anteriores e diferenças de datas nesta via documental mantêm-se para revisão. Material, inscrição e créditos exigem os opt-ins adicionais da secção seguinte. Não há novo pagamento a partir do email, nova aprendizagem autónoma, emissão ou envio. Ativação gradual após validação real.


### Pagamentos mistos documentais e excedentes de mensalidades (opt-ins independentes)

FINANCE_GMAIL_AUTO_DOCUMENT_MIXED=false e FINANCE_GMAIL_AUTO_DOCUMENT_CREDIT=false por defeito. Alargam, separadamente, a via documental de ordenante aprendido da secção anterior, mantendo todos os respetivos pré-requisitos: beneficiário confirmado, fingerprint, alias humano único, extrato importado na mesma data e valor e ausência de decisões rejeitadas. A via mista exige referência explícita às categorias, mensalidades e inscrição anual e/ou material faturado, integralmente em aberto, com soma exatamente igual à transferência. A via de crédito exige mensalidades explicitamente identificadas, todas as dívidas elegíveis integralmente liquidadas, nenhuma outra obrigação concorrente e saldo positivo; o excedente fica no crédito do atleta ou família e mantém a revisão fiscal obrigatória, mesmo depois de usado. Pagamento misto com excedente exige o opt-in adicional da secção seguinte. Distribuição parcial ou ambígua, outras categorias e diferenças de data permanecem em revisão. As opções não autorizam emissão, envio ou criação de movimentos bancários a partir de emails. Ativação apenas após validação real controlada e autorização.


### Pagamento misto com excedente (Mensalidade + Material)

FINANCE_GMAIL_AUTO_MIXED_CREDIT=false por defeito. Autoriza apenas o excedente de uma transferência individual com finalidade explícita de mensalidades e material faturado, quando todas as obrigações elegíveis da pessoa ficam integralmente pagas e não existe outra dívida concorrente. A via documental exige também os opt-ins documentais anteriores, incluindo mixed e credit. O crédito pertence ao atleta; reprocessar não duplica o pagamento nem o crédito. Reutiliza a revisão fiscal obrigatória e a proposta agrupada pelo montante integral da transferência: material e crédito propõem o artigo Donativo (classificação sujeita a confirmação), nunca emissão isolada pelo valor de cada obrigação. Ainda não autoriza créditos mistos de família ou com inscrição como movimento independente, porque a aprovação e o arquivo agrupados não suportam essas composições. Não altera valores existentes, não emite nem envia; ativação só após piloto autorizado.


### Origem fiscal da inscrição nos pagamentos mistos

A cobertura do recibo integral identifica lançamentos com origem em Movement pelo registo original, e não pela categoria contabilística genérica «Movimento Financeiro». Confere identidade, natureza de receita, valor e tipo do movimento; uma inscrição anual com origem season_registration só pode ser classificada como Inscrição se o tipo de movimento for inscricao. Um original em falta ou incompatível impede propor artigo fiscal, sem converter uma inscrição em Donativo. Um documento já registado no movimento é sinalizado como concorrente. O valor integral e as alocações não são alterados; a aprovação, arquivo e entrega agrupados de entradas independentes continuam bloqueados até existir suporte completo, sem emissão nem envio.


### Arquivo de original único de mensalidades e inscrição independente

A importação de recibos já emitidos permite selecionar uma fatura paga como âncora de um pagamento individual integralmente conciliado, sem crédito e contendo uma única inscrição anual canónica. Valida o titular/NIF, montante integral, pedidos pendentes, origem e dados do movimento; revalida o mesmo plano e SHA-256 na confirmação. Um único ReceiptImportItem fica ligado às faturas, pedidos e Payment; MovementDocument referencia o original privado com source_type=grouped_receipt, sem cópia em disco público nem valor integral atribuído à inscrição. A alteração isolada do movimento/documento é bloqueada. Nesta composição apenas arquivo, sem autorização de envio ou emissão via provider; os restantes grupos mantêm o percurso existente. Família, excedentes mistos com inscrição, aprovação automática e entrega ficam pendentes.


### Proteção da desconciliação com recibo emitido ou por confirmar

A desconciliação bancária verifica reservas fiscais agrupadas e documentos emitidos antes de cancelar projeções de alocações de recibos, dentro da mesma transação e com bloqueio de extrato/pagamentos na ordem da reserva fiscal. Mesmo se a resposta do provider ou arquivo falhar, uma reserva impede a reversão até confirmação do documento; não se presume inexistência de recibo. A reabertura isolada de movimentos também verifica reservas nos pedidos fiscais associados. Não altera regras de classificação, saldos ou configuração de emissão/entrega. A extensão da emissão agrupada a entradas independentes exige ainda alinhar os bloqueios da aprovação e reversão desses movimentos.


### Aprovação e arquivo de recibo integral com inscrição anual independente

A mesma validação da inscrição canónica é reutilizada na aprovação e no arquivo. Admite um único titular, faturas integralmente pagas e uma inscrição anual independente sem crédito nem família; discrepâncias da origem, valor, titular, estado ou dados fiscais impedem aprovação. O token confirma a composição integral (incluindo origem e data da inscrição); o serviço de reserva bloqueia extrato, pagamentos, entradas e movimento antes de enviar o payload. A reabertura do movimento bloqueia primeiro os pagamentos e extratos associados (na ordem extrato/pagamentos/movimento). O arquivo da resposta do provider reutiliza o original privado único e valida a reserva; repetição verifica também a referência documental do movimento, não apenas as faturas. A entrega desta composição continua desativada. A emissão depende do opt-in já existente e de um adaptador agrupado; não ativa configuração nem realiza emissão real. Testes com provider simulado, armazenamento e mail fakes e bloqueio de HTTP externo.


### Inscrição independente com material e excedente a crédito

A aprovação e o arquivo agrupados também admitem crédito de sobrealocação canónico originado no próprio pagamento, não cancelado, positivo e do mesmo titular, juntamente com faturas e uma inscrição anual independente. Mantêm-se as verificações de origem, unicidade, montante integral, saldo, documento e identidade; grupos familiares com inscrição independente continuam excluídos. Exemplo: transferência de €65, €30 Mensalidade, €20 Inscrição, €10 Donativo (material) e €5 Donativo (excedente). As duas linhas Donativo requerem confirmação fiscal explícita antes da emissão, e os €5 permanecem disponíveis na conta corrente, sem nova constituição no arquivo. Um único original liga as obrigações, o crédito e o pagamento, sem reemitir nem modificar os saldos. O percurso Gmail de excedente misto com inscrição e a entrega agrupada permanecem pendentes; nenhuma configuração é ativada.


### Conciliação independente do canal de evidência

O extrato bancário é a única origem do movimento de dinheiro. A confirmação de uma sugestão exata do extrato, a alocação assistida e a alocação manual são percursos válidos mesmo com Gmail desligado; o comprovativo por Gmail é uma evidência suplementar, nunca um pré-requisito da conciliação ou da emissão fiscal. Todos reutilizam o pagamento, alocações, créditos e pedidos fiscais canónicos, sem fila fiscal paralela. A classificação e o arquivo do recibo integral aplicam-se igualmente aos pagamentos sem evidência Gmail.

Se um comprovativo for recebido depois de o movimento já estar conciliado, o matcher fecha a evidência sem nova liquidação nem emissão, incluindo quando existe um único crédito original de sobrealocação válido e da mesma identidade. Verifica extrato, referência, pagamento único, alocações confirmadas mais montante original do crédito, saldo por distribuir zero e ausência de reversão. Créditos cancelados, eliminados, de outra origem ou outro titular, e saldos incoerentes mantêm revisão. O montante original, e não o crédito ainda disponível, documenta a transferência; não é criado, consumido ou alterado crédito no fecho da evidência. Testes simulados percorrem as rotas do extrato e o comprovativo tardio, sem chamadas externas ou envio de email.


### Entrega de originais importados com inscrição independente

A autorização explícita já existente no fecho da importação de recibos agrupados também pode abranger uma inscrição anual independente do mesmo titular. A campanha usa apenas a primeira fatura do grupo como âncora; verifica novamente o pagamento bancário integral, a ligação ao documento privado da inscrição e todas as alocações antes de preparar o envio. A autorização não altera a classificação fiscal, os valores, o crédito ou a conciliação. Um original sem autorização continua apenas arquivado. A entrega depende do modo provider e da flag de entrega, desativada por defeito; o arquivo automático do provider não autoriza por si só o envio neste incremento. Gmail continua opcional.


### Continuidade automática de entrega do original do provider

Depois de aprovação fiscal explícita do pagamento agrupado, a confirmação do original pelo provider regista se a política geral de entrega foi autorizada no ambiente (modo provider e FISCAL_AUTO_RECEIPT_DELIVERY_ENABLED). O arquivo só autoriza a campanha canónica se essa política também estiver ativa nesse momento e o identificador, fingerprint e token corresponderem à operação confirmada. O envio permanece separado da emissão e usa o serviço de campanhas existente; antes do envio valida de novo todos os pedidos, titular, original e alocações. Um original histórico ou arquivado sem autorização não é retroativamente ativado por alteração da configuração. A configuração mantém-se desligada por defeito, sem alteração de valores ou necessidade de evidência Gmail.


### Pagamento familiar já conciliado — original histórico integral

A ligação de um original importado a uma única transferência já conciliada aceita várias faturas de membros distintos quando a família ativa é a do pagamento, a pessoa selecionada é titular da fatura âncora, todos pertencem ao agregado e o responsável registado tem NIF e nome fiscal coincidentes com os pedidos e o NIF do original. Revalida a composição na confirmação e mantém uma referência ao PDF privado sem disponibilizar o caminho do documento nas faturas individuais. Não modifica liquidações, não autoriza emissão ou entrega familiar e não admite ainda excedentes ou inscrições independentes nesse percurso. Gmail não é necessário.


### Entrega do original familiar importado

A autorização explícita de envio no fecho da importação pode agora abranger o original familiar integral. A campanha revalida o agregado, responsável fiscal, pedidos, alocações e original privado antes de cada entrega; usa exclusivamente o contacto direto do responsável, sem fallback para um atleta ou outro encarregado. A ausência de contacto fica pendente; uma mudança de contacto após a formação da campanha impede o envio. A ativação da flag não autoriza retroativamente originais arquivados sem confirmação. Nenhuma mudança de montantes, de conciliação ou de configuração produtiva. A emissão agrupada familiar pelo provider continua por implementar.
