# Loja do evento

Data: 2026-12-04 · Segunda de duas partes. A primeira, já no ar, trocou o pagamento para o Pix do Sicoob
(`docs/superpowers/specs/2026-12-04-sicoob-pix-comissao-design.md`) e deixou a tabela `cobrancas` pronta para pedidos.

## Por que

Hoje só se compra camiseta junto da inscrição, e de um modelo só. Quem é ciclista e comprou a camiseta de ciclismo
também quer a de corrida; parentes e apoiadores querem camiseta sem correr nem pedalar. O clube quer vender esses itens
(camisetas e, de início, uma bandana) com o mesmo Pix, a mesma retirada do kit e a comissão do fornecedor contada sozinha.

## Objetivos

1. Página pública **Loja** com os produtos, carrinho e pagamento por Pix do Sicoob (QR + copia e cola), como a inscrição.
2. Qualquer pessoa compra. Informa nome, CPF, e-mail e WhatsApp; não precisa estar inscrita.
3. Se o CPF tem inscrição (não cancelada), o pedido aparece ligado a ela: a retirada é junto com o kit.
   Sem inscrição, a retirada é no mesmo dia e local da retirada de kits, com documento e o código do pedido.
4. Confirmação automática do pagamento, igual à inscrição (página consulta, tarefa agendada de 5 min, "Consultar agora").
   E-mail com instruções de pagamento ao fazer o pedido e e-mail de confirmação quando pago.
5. A loja fecha sozinha no **mesmo prazo da camiseta da inscrição** (`camiseta.prazo_iso`, "vale até o fim do dia");
   se não houver prazo, fica fechada (como `camiseta_aberta()`). Decisão do usuário: se mudar, altera-se o site.
6. Painel: lista de pedidos, pedido ao fornecedor por modelo × tamanho somando inscrições e loja, lista de retirada,
   Financeiro (receita da loja e comissão) e dashboard.

## Fora do escopo

- Estoque por tamanho (o fornecedor produz sob encomenda), frete e entrega, cupom de desconto na loja.
- Provador virtual (fase seguinte), troca de tamanho pelo site, reembolso automático.
- Cartão ou outro meio de pagamento.

## Anti-objetivos

- Pedido marcado como pago sem o dinheiro ter entrado; Pix pago de pedido que some sem alerta.
- Quebrar a inscrição, o Financeiro, o dashboard ou a confirmação do Pix das inscrições, que já estão no ar.
- Expor dados de compradores na página pública (a loja não lista pedidos de ninguém).
- Vender depois do prazo (o fornecedor já fechou o pedido).

## Restrições

- PHP 8 sem framework, MySQL/PDO, Hostinger compartilhada, deploy automático do `main`; mesmo padrão de código e de
  testes (`tests/*_test.php` com `confere()`, Sicoob falso `tests/sicoob_falso.php`).
- Na Hostinger a collation da conexão difere da dos parâmetros: nada de comparar parâmetro com texto fixo no SQL
  (ex.: `NULLIF(:x, '')`); os testes de pagamento já rodam com `SET collation_connection = 'utf8mb4_unicode_ci'`.
- O banco se atualiza sozinho no primeiro acesso (`includes/db.php`), como nas partes anteriores.
- No banco de produção existem linhas de `cobrancas` com `origem = 'pedido'` e `ref_id = 0` (o antigo Pix de teste do
  painel, já removido). Elas não pertencem a pedido nenhum e devem ser ignoradas.

## Abordagens consideradas

- **A. Loja própria no site, reaproveitando o Pix do Sicoob (escolhida pelo usuário).** Tudo num lugar só: mesmo
  painel, mesma retirada, comissão e Financeiro automáticos.
- **B. Loja externa (link para plataforma de terceiros).** Rápida, mas separa pagamentos, relatórios e retirada.
- **C. Itens extras dentro da inscrição.** Não atende quem não é inscrito nem quem já se inscreveu.

## Desenho

### Produtos

- **Camisetas:** os mesmos modelos de Dados do Evento → Camiseta (`camiseta_modelos()`): nome, preço, foto, tabela de
  medidas, "gera comissão", e os tamanhos de `camiseta.tamanhos`. Mudou lá, muda na loja.
- **Outros produtos** (de início, a bandana): nova seção **Dados do Evento → Loja**, lista editável com nome, preço,
  foto, tamanhos (opcional; vazio = tamanho único) e "Gera comissão" (novo produto nasce marcado), e um botão para
  ligar/desligar a loja. Fotos como as das camisetas (`envio_guardar`, pasta própria em `uploads/`).
- Cada item do pedido guarda nome, tamanho, preço unitário e comissão **do momento da compra** (mudar preço ou
  porcentagem depois não reescreve o passado, como na inscrição).

### Pedido

- Tabelas novas `pedidos` (código público, nome, CPF, e-mail, WhatsApp, `inscricao_id` ligado pelo CPF no momento do
  pedido ou ao confirmar, total, total de comissão, status `pendente | pago | expirado | cancelado`, `expira_em`,
  `pago_em`, `pagamento_txid`, forma de pagamento manual, datas) e `pedido_itens`.
- Carrinho na página (sem conta, sem login): vários produtos, tamanho e quantidade; limite razoável de quantidade por item.
- Pedido criado pendente com `expira_em = agora + PAGAMENTO_PRAZO_HORAS` (o mesmo prazo da inscrição) e cobrança no
  Sicoob com `origem = 'pedido'`, `ref_id = pedidos.id`. Página do pedido (`pedido.php?codigo=…`) com o mesmo modal de
  Pix da inscrição, contagem do prazo e confirmação sozinha.
- Confirmação: o `pagamento_cobranca_aplicar` passa a tratar `origem = 'pedido'` com as mesmas regras de dinheiro
  (valor igual → pago; atrasado, duplicidade, valor diferente, estorno → alerta no painel). Pedido não tem vagas, então
  não usa a trava de vagas; usa a trava por linha (`SELECT … FOR UPDATE`) como a inscrição.
- A tarefa agendada e o "Consultar agora" passam a olhar também as cobranças de pedidos, com as mesmas regras de 48 h.
- Pedido pendente que passa do prazo vira `expirado` (como `inscricoes_expirar`).

### Painel

- **Pedidos** (página nova, entra nos níveis de acesso como as outras): busca por nome/CPF/código, filtro por status,
  detalhe com itens, cobrança Sicoob, "Consultar agora", marcar pago à mão (cancela o Pix ativo), cancelar.
- **Pedido ao fornecedor:** tabela modelo × tamanho com a soma das camisetas das inscrições pagas e dos itens pagos da
  loja; produtos da loja que não são camiseta aparecem em linhas próprias. Exporta CSV.
- **Lista de retirada:** por pessoa (CPF), juntando kit da inscrição e itens da loja pagos; exporta CSV/impressão.
- **Financeiro:** entradas automáticas novas "Loja do evento" (receita dos pedidos pagos, no dia do pagamento) e a
  comissão dos itens da loja somada em "Comissão do fornecedor (camisetas)" (o rótulo pode virar "Comissão do fornecedor").
- **Dashboard:** total vendido na loja e quantidade de pedidos pagos.

### Site

- Link "Loja" no menu, só quando a loja está aberta (ligada e dentro do prazo). Fechada: página com aviso e o prazo.
- Página da inscrição recebida pode sugerir "Quer mais uma camiseta? Visite a loja".

### Regras de borda (decididas pelo Claude na revisão do desenho)

- **Comissão:** mesma regra da inscrição. Item que gera comissão = preço × `camiseta.comissao_pct` (padrão 10%);
  camiseta segue o "Gera comissão" do modelo; outros produtos, a caixinha do produto. Não há valor fixo.
- **Tamanhos:** camisetas usam a lista global `camiseta.tamanhos` (os modelos não têm tamanhos próprios); outros
  produtos, a lista do produto ou tamanho único. `pedido_itens` guarda o tamanho como texto.
- **Ligação por CPF:** o site já garante uma inscrição ativa (pendente ou paga) por CPF. O pedido liga a essa
  inscrição, conferida ao criar e de novo ao confirmar o pagamento; sem inscrição ativa fica sem ligação. Nome diferente
  com o mesmo CPF não gera aviso (o CPF é de quem retira).
- **Pago depois de expirado:** como na inscrição: o pedido vira `pago` e um alerta aparece no painel ("pago depois do
  prazo"). Se o pagamento caiu depois do prazo da camiseta, o alerta diz isso, para a organização decidir entre incluir
  no pedido ao fornecedor ou devolver o Pix pelo app do banco. Pedido cancelado que recebe Pix: alerta, não muda sozinho.
- **Pedido ao fornecedor:** conta só itens pagos (inscrições e loja). Mostra à parte quantos pedidos da loja ainda estão
  pendentes, para a organização esperar o prazo deles (no máximo `PAGAMENTO_PRAZO_HORAS` depois do fechamento).
- **Cobranças antigas `origem='pedido'`, `ref_id=0`:** ignoradas em todo lugar (tarefa agendada, "Consultar agora",
  alertas, relatórios). Toda consulta de pedido parte de `pedidos` e junta a cobrança, nunca o contrário.
- **Abuso na página pública:** no máximo 3 pedidos pendentes por CPF ao mesmo tempo, campo-isca (honeypot) no
  formulário e trava curta por IP (ex.: 10 pedidos por hora), como o limite de tentativas de cupom da inscrição.
- **Painel:** cancelar um pedido com Pix pago é permitido (devolução fica com a organização, pelo app do banco) e o
  painel avisa isso antes; excluir pedido com Pix pago ou ainda pagável não é permitido, como na inscrição.

## O que fica para quem constrói

- Formato do código do pedido (distinto do da inscrição, para não confundir na retirada).
- Detalhes do carrinho (JS simples, sem framework) e limite de quantidade.
- Se o e-mail do pedido reaproveita `includes/email_pagamento.php` ou tem arquivo próprio.
- Como dividir `pagamento.php` se ele crescer demais.

## Decisões do Claude (para conferir)

- Camisetas da loja vêm dos mesmos modelos de Dados do Evento; outros produtos numa seção nova "Loja".
- Carrinho com vários itens e quantidades.
- Prazo de pagamento do pedido igual ao da inscrição pendente.
- Pedido ao fornecedor soma inscrições e loja numa tabela só.
- Lista de retirada por pessoa juntando kit e itens da loja.
- Botão para ligar/desligar a loja, além do prazo.
- Todas as "Regras de borda" acima.
