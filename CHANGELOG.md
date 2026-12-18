# Changelog

Um bloco por dia, do mais novo para o mais antigo. Formato fixo: `## AAAA-MM-DD` e uma linha `- ` por mudança (a tela do plugin lê este arquivo).

## 2026-12-18
<!-- v0.24.0 -->
- Nova aba Log nas configurações do plugin: mostra passo a passo os envios ao Mirror (WhatsApp, e-mail e SMS), com as respostas do Mirror com dados pessoais mascarados. Guardado por 30 dias. Escolha o período e baixe em CSV (até 50.000 linhas) ou Excel (até 5.000 linhas)
<!-- v0.23.0 -->
- Os e-mails agora enviam subeventos ao Mirror: enviado e entregue (juntos, quando o evento do e-mail é enviado), aberto, clicado e devolvido (bounce). Vale para e-mails de campanha e de contato. Só a primeira abertura e o primeiro clique de cada e-mail são enviados; depois de um bounce nenhum outro subevento do e-mail é enviado
- E-mail que falhou na entrega (bounce) agora também é registrado como evento no Mirror, seguido do subevento devolvido. Envios feitos pelo n8n continuam fora

## 2026-12-17
<!-- v0.22.0 -->
- Corrigido o esvaziamento da fila do Mirror pelo cron: o comando não usa mais uma opção que não existe no Mautic 5, o que gerava erros no log a cada execução
- O Mirror não cria mais a tabela de trava durante a execução (isso quebrava transações abertas, como em testes de campanha). A tabela vem só da instalação/migração; se ainda não existir, o esvaziamento da fila é pulado

## 2026-12-16
<!-- v0.20.0 -->
<!-- v0.21.0 -->
- Envios feitos pelo n8n (e-mail e SMS) não são mais registrados pelo Mirror, porque o n8n já registra esse evento. Envios diretos de WhatsApp (DialogHSM) feitos pelo n8n-dispatch passam a ser registrados, identificados pelo wamid
- A fila do Mirror agora é processada junto com os crons padrão do Mautic (segmentos e campanhas), sem precisar criar um cron novo. Só roda quando a integração está ativa e apenas um processamento por vez

## 2026-12-15
<!-- v0.16.0 -->
<!-- v0.17.0 -->
<!-- v0.18.0 -->
<!-- v0.19.0 -->
- Nova opção nas configurações do +A Mirror: Campo id do contato no Mirror, onde você informa o alias do campo do contato que guarda o id do contato no Mirror. Com o campo preenchido, a busca de contato é pulada; se estiver vazio ou inválido, a busca roda como antes e o id encontrado é gravado no campo. O botão Checar valida o alias, e se o campo não existir o evento falha com uma mensagem clara
- Nova opção nas configurações do +A Mirror: Mirror id_company field, onde você informa o alias do campo do contato que guarda o id da empresa (vazio usa inst_id_company). Se o campo não existir, o evento falha com uma mensagem clara
- O botão Testar das URLs agora confere o tipo da resposta e avisa quando a URL foi colada no campo errado
- Os status de email e SMS enviados ao Mirror agora levam eventId e timestamp; emails de campanha usam o evento campaign-email e os status de SMS levam também createdAt, sendAt, id, integrationResponse e uniqueArgs
- O subevento enviado ao Mirror agora leva a chave event-id (antes eventId) no corpo, seguindo o padrão do event-sort-key

## 2026-12-14
<!-- v0.15.0 -->
- O email enviado ao Mirror agora leva o tipo (emailType): campaign para envios de segmento (disparo único) e transactional para os demais (inclui email de template enviado por ação de campanha, envio direto e API)
- Em +A Mirror > Eventos, os eventos de email mostram uma etiqueta com o tipo (Transacional ou Campanha) e os Detalhes têm o campo Tipo de e-mail; eventos antigos ficam sem tipo

## 2026-12-11
<!-- v0.8.0 -->
<!-- v0.9.0 -->
<!-- v0.9.1 -->
<!-- v0.10.0 -->
<!-- v0.10.1 -->
<!-- v0.11.0 -->
<!-- v0.12.0 -->
<!-- v0.13.0 -->
<!-- v0.13.1 -->
<!-- v0.14.0 -->
- Cada SMS enviado pela Infobip a um contato agora vai ao Mirror como evento (canal SMS, com telefone e texto); envio recusado pela Infobip vira evento com falha
- Mudanças de status do SMS na Infobip (entregue, não entregue, falha) agora vão ao Mirror como subeventos do evento do SMS; o status também aparece nos detalhes do evento
- Os SMS de teste enviados a um contato também vão ao Mirror, marcados como teste; teste sem contato não é enviado
- A lista de eventos mostra o canal SMS e o motivo do erro agora aparece nos detalhes do evento
- Nos detalhes de um evento de SMS agora aparecem o telefone, o texto, o ID da mensagem na Infobip e a etiqueta TESTE quando foi um envio de teste
- Os eventos e os status enviados ao Mirror agora levam a data e hora reais (UTC) do envio ou do status, e não mais a hora em que o Mirror recebe; assim um status atrasado (ex.: entregue depois de lido) não sobrescreve o mais novo
- Os status de um evento agora também informam ao Mirror o tipo do evento pai (WhatsApp ou E-mail), exigido pela rota de subeventos
- Em +A Mirror > Eventos > Detalhes, aparece a data/hora enviada ao Mirror, no evento e em cada status; eventos antigos mostram "-"
- Todo email que um contato recebe do Mautic (campanha, segmento, envio direto da página do contato ou API) agora é enviado ao Mirror como evento, com assunto e corpo já com os campos personalizados preenchidos; vale só para emails enviados depois de ativar o plugin
- O envio ao Mirror acontece com alguns minutos de atraso e é refeito se falhar, para não perder nenhum email
- Na lista +A Mirror > Eventos, os eventos de email mostram o endereço e o assunto; em Detalhes, o endereço aparece no lugar do telefone
- Na lista +A Mirror > Eventos, novo filtro por canal (Todos, WhatsApp ou E-mail) e uma etiqueta em cada linha mostra o canal
- Na lista +A Mirror > Eventos, a etiqueta do tipo (WhatsApp ou E-mail) agora fica em uma coluna própria "Canal", antes da coluna "Canal de origem", que mostra só o valor
- Nos Detalhes de um evento de email, aparecem o assunto e o corpo do email como o contato recebeu, em uma prévia segura (sem scripts); corpos muito longos aparecem cortados em 5000 caracteres

## 2026-12-10
<!-- v0.3.0 -->
<!-- v0.4.0 -->
<!-- v0.5.0 -->
<!-- v0.6.0 -->
<!-- v0.7.0 -->
- A janela de configuração ganhou os campos Header Name, Header Auth (senha com olho para mostrar/ocultar) e as URLs Contact Search, Contact Send Event e Contact Send Subevent
- Ao lado de Contact Search, Contact Send Event e Contact Send Subevent há o botão Testar, que chama a URL (mesmo sem salvar) e mostra Sucesso ou o erro devolvido
- Novo comando maisamirror:contact:search para consultar o Contact Search de um contato pelo terminal
- Novas cores de selo (verde, vermelho, laranja, azul, roxo, verde-azulado, cinza) disponíveis em todas as telas do admin
<!-- v0.6.0 -->
- Toda mensagem do DialogHSM (WhatsApp) enviada pelo Mautic agora é registrada como evento no Mirror: busca o contato no Contact Search e envia o evento ao Contact Send Event
- Novo menu +A Mirror > Eventos, com a lista do que foi enviado ao Mirror (data, contato, telefone, canal de origem, mensagem e status Enviado, Pendente ou Falhou), com filtro por data
- Contato não encontrado no Mirror fica com status Falhou e o motivo "contato não encontrado"
- Novo campo Source channel prefix na configuração do plugin, para diferenciar instâncias do Mautic que usam o mesmo número
<!-- v0.7.1 -->
- Cada mudança de status de uma mensagem do DialogHSM (enviado, entregue, lido ou falhou) agora é enviada ao Mirror como subevento, no Contact Send Subevent; respostas e cliques em botões não são enviados
- Subevento de mensagem sem evento enviado ao Mirror (ou com evento que falhou) não é enviado e fica registrado como Falhou com o motivo
- Na lista +A Mirror > Eventos, nova ação Detalhes: mostra o histórico de cada passo (envio do evento e cada status) para conferência

## 2026-12-09
<!-- v0.1.0 -->
<!-- v0.2.0 -->
- Base vazia do plugin Maisa Mirror: instala, aparece em Configurações > Plugins com o ícone e a integração, sem recursos ainda
- Corrigido: a janela de configuração do plugin ficava travada em "Carregando" (erro 404); agora abre normalmente
- A janela de configuração ganhou as abas "Sobre" (versão, descrição e link da documentação) e "Histórico de mudanças"
- Novo ícone do plugin (cruz do Patches com preenchimentos nas cores da Maisa) e nome exibido "+A Mirror"
