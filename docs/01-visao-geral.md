---
id: visao-geral
titulo: Maisa Mirror
grupo: Visão geral
---

## 1. O que é o plugin {#o-que-e}

- Plugin do Mautic 5. A finalidade ainda será definida.
- A versão atual (0.2.0) instala e aparece em Configurações > Plugins com o ícone. Já guarda a configuração dos endpoints (veja a seção 3).

## 2. Instalação {#instalacao}

- Copie a pasta para `plugins/MauticMaisaMirrorBundle`.
- Rode `php bin/console mautic:plugins:reload`.
- Abra Configurações > Plugins e confirme que Maisa Mirror aparece na lista.

## 3. Configuração {#configuracao}

- Abra Configurações > Plugins > Maisa Mirror. Na aba de autenticação há cinco campos, todos opcionais.
- Header Name: nome do header que leva a autenticação.
- Header Auth: valor do header. É um campo de senha; o olho mostra ou oculta o valor.
- Contact Search, Contact Send Event e Contact Send Subevent: URLs completas dos endpoints.
- Botão Testar (ao lado de Contact Search, Contact Send Event e Contact Send Subevent): chama a URL com `{"test": true}`, usando os valores da tela mesmo sem salvar. Mostra Sucesso se a resposta for 2xx; senão mostra o erro devolvido.
- Pelo terminal: `php bin/console maisamirror:contact:search <id-do-contato>` consulta o Contact Search de um contato e imprime a resposta.

## 4. Créditos {#creditos}

- Ícone: Empty Curved Arrows Sync Refresh, de wishforge.games, no SVG Repo, licença CC Attribution (CC BY).
