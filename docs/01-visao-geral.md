---
id: visao-geral
titulo: +A Mirror
grupo: Visão geral
---

## 1. O que é o plugin {#o-que-e}

- Plugin do Mautic 5. A finalidade ainda será definida.
- A versão atual (0.6.0) instala e aparece em Configurações > Plugins com o ícone. Já guarda a configuração dos endpoints (veja a seção 3).

## 2. Instalação {#instalacao}

- Copie a pasta para `plugins/MauticMaisaMirrorBundle`.
- Rode `php bin/console mautic:plugins:reload`.
- Abra Configurações > Plugins e confirme que +A Mirror aparece na lista.

## 3. Configuração {#configuracao}

- Abra Configurações > Plugins > +A Mirror. Na aba de autenticação há seis campos, todos opcionais.
- Header Name: nome do header que leva a autenticação.
- Header Auth: valor do header. É um campo de senha; o olho mostra ou oculta o valor.
- Contact Search, Contact Send Event e Contact Send Subevent: URLs completas dos endpoints.
- Mirror id_company field: alias do campo do contato que guarda o id da empresa no Mirror. Vazio usa inst_id_company. Se o campo não existir nos contatos, o evento falha com mensagem clara.
- Campo id do contato no Mirror: alias de um campo do contato que guarda o id do contato no Mirror. Preenchido com um número: a busca de contato é pulada. Vazio ou inválido: busca como antes e grava o id encontrado no campo. O botão Checar confere o alias. Se o campo não existir, o evento falha com mensagem clara.
- Source channel prefix: texto digitado por você que identifica esta instância do Mautic no canal de origem do evento (instâncias diferentes podem usar o mesmo número).
- Botão Testar (ao lado de Contact Search, Contact Send Event e Contact Send Subevent): chama a URL com `{"test": true}`, usando os valores da tela mesmo sem salvar. Mostra Sucesso se a resposta for 2xx; senão mostra o erro devolvido.
- Aba Log: mostra passo a passo os envios ao Mirror (WhatsApp, e-mail e SMS), com as respostas do Mirror (dados pessoais mascarados). Guardado por 30 dias. Escolha o período (De, Até) e use Baixar CSV ou Baixar Excel. Sem datas, baixa tudo: no máximo as 50.000 linhas mais recentes no CSV e 5.000 no Excel; uma linha de aviso indica quando as mais antigas ficaram de fora. Horários no fuso do sistema.
- Pelo terminal: `php bin/console maisamirror:contact:search <id-do-contato>` consulta o Contact Search de um contato e imprime a resposta.

## 4. Eventos enviados ao Mirror {#eventos}

- Cada mensagem do DialogHSM (WhatsApp) enviada pelo Mautic, de campanha, disparo ou envio direto, vira um evento no Mirror.
- O plugin busca o contato no Contact Search (pelo id da empresa e pelo e-mail) e envia o evento ao Contact Send Event, com o telefone do contato no Mautic e o texto enviado.
- Abra o menu +A Mirror > Eventos para ver a lista: data, contato, telefone, canal de origem, mensagem e status (Enviado, Pendente ou Falhou). Há filtro por data e por canal (Todos, WhatsApp ou E-mail); uma etiqueta em cada linha mostra o canal.
- Contato não encontrado no Mirror: o status fica Falhou com o motivo "contato não encontrado".
- Cada mudança de status da mensagem (enviado, entregue, lido ou falhou) é enviada ao Contact Send Subevent como subevento. Respostas e cliques em botões não são enviados.
- Sem evento enviado ao Mirror para a mensagem (ou com evento Falhou), o subevento não é enviado e fica Falhou com o motivo.
- Todo email que um contato recebe do Mautic (campanha, segmento, envio direto ou API) também vira um evento no Mirror, com endereço, assunto e corpo do email. Só emails enviados depois de ativar o plugin; o envio tem alguns minutos de atraso. Na lista de Eventos, a coluna de canal mostra o endereço e o assunto. Uma etiqueta mostra o tipo do email: Campanha (envio de segmento, disparo único) ou Transacional (os demais; email de template enviado por ação de campanha conta como transacional). O tipo também vai no webhook (campo emailType) e aparece em Detalhes; eventos antigos ficam sem tipo. Em Detalhes de um evento de email, veja o assunto e o corpo do email em uma prévia segura (sem scripts; corpo cortado em 5000 caracteres).
- Cada email também envia subeventos ao Contact Send Subevent: enviado e entregue (juntos, logo após o evento do email), aberto, clicado e devolvido (bounce). Só a primeira abertura e o primeiro clique de cada email são enviados. Depois de um bounce, nenhum outro subevento do email é enviado. Emails enviados pelo n8n ficam de fora.
- Em Detalhes de um evento de SMS, veja o telefone, o texto, o ID da mensagem na Infobip e, quando foi um envio de teste, a etiqueta TESTE.
- Na lista de Eventos, use a ação Detalhes para ver o histórico de cada passo (envio do evento e cada status).

## 5. Créditos {#creditos}

- Ícone: Empty Curved Arrows Sync Refresh, de wishforge.games, no SVG Repo, licença CC Attribution (CC BY).
