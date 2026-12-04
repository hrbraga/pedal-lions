# Loja do evento – Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Página pública Loja (camisetas dos modelos do evento + produtos como a bandana), pedido com Pix do Sicoob
confirmado sozinho, e no painel: pedidos, pedido ao fornecedor, lista de retirada, Financeiro e dashboard.

**Architecture:** Tabelas `pedidos` e `pedido_itens`; catálogo e regras em `includes/loja.php`; ciclo do pedido
(criar, Pix, aplicar, consultar, expirar, cancelar) em `includes/pedidos.php`, reaproveitando `includes/sicoob.php`,
`cobrancas` (`origem = 'pedido'`, `ref_id = pedidos.id`) e o modal/JS de pagamento da inscrição.
`pagamento_cobranca_aplicar` e o cron passam a despachar cobranças de pedido.

**Tech Stack:** PHP 8 sem framework, MySQL/PDO, JS sem framework, Hostinger (deploy automático do `main`).

**Spec:** `docs/superpowers/specs/2026-12-04-loja-do-evento-design.md`

## Global Constraints

- Arquivos do projeto usam CRLF em parte deles: editar preservando a quebra de linha existente.
- Testes: arquivos `tests/*_test.php` com `confere()`, rodados com `C:\xampp\php\php -d extension=gd tests\X_test.php`;
  MySQL local precisa estar no ar. Sicoob falso: `tests/sicoob_falso.php` + `tests/mp_falso_util.php` (`mp_falso_subir`).
  Nunca encurtar a saída dos testes com `head`.
- **Collation:** na Hostinger a collation da conexão difere da dos parâmetros. Nunca comparar/combinar parâmetro com
  texto fixo no SQL (`NULLIF(:x, '')`, `CONCAT(:x, 'a')`, `CASE WHEN :x = 'a'`); decidir no PHP. Todo teste novo que
  toca o banco roda após `$pdo->exec("SET collation_connection = 'utf8mb4_unicode_ci'")`.
- Esquema novo no padrão de `includes/db.php` (cria/alterar no primeiro acesso, `SHOW TABLES/COLUMNS LIKE`).
- Valores em DECIMAL(8,2). Comissão = preço × `camiseta_comissao_pct($ev['camiseta'])` / 100, arredondada a centavos,
  só em item que gera comissão; gravada no item no momento da compra.
- Prazo da loja = `camiseta.prazo_iso` (aberta até o fim do dia; sem prazo = fechada) **e** `loja.ativa`.
- Pedido pendente expira em `PAGAMENTO_PRAZO_HORAS` (6 h), como a inscrição.
- Código do pedido: `L` + 7 caracteres de `[A-HJ-NP-Z2-9]` (8 no total), único; validação `/^L[A-Z0-9]{7}$/`.
- Linhas de `cobrancas` com `origem = 'pedido'` e `ref_id = 0` (antigo Pix de teste) são ignoradas em tudo:
  consultas de pedido partem de `pedidos` e juntam `cobrancas`.
- Anti-abuso: no máximo 3 pedidos `pendente` por CPF; no máximo 10 pedidos por IP por hora (`ip_visitante()`);
  campo-isca `site` (honeypot) preenchido → recusa silenciosa.
- Credenciais do Sicoob nunca em git, log ou chat. Textos para o público em português do Brasil, sem "cartão".
- Push/merge no `main` só com autorização do usuário.

## Review Focus

1. Pix de pedido pago depois de expirar ou depois do prazo da camiseta: vira `pago` com alerta; nunca se perde.
2. Pedido e inscrição com a mesma confirmação rodando juntos (cron + página): nenhuma cobrança de pedido altera
   inscrição e vice-versa; `ref_id = 0` nunca vira erro nem alerta.
3. Carrinho adulterado no navegador (preço, produto inexistente, tamanho fora da lista, quantidade 0/negativa/enorme):
   o servidor recalcula tudo pelo catálogo e recusa o inválido.
4. Loja fechada (prazo passou, desligada, sem `config/sicoob.php`): nenhuma página cria pedido; mensagem clara.
5. Pedido ao fornecedor soma camisetas de inscrições pagas e itens pagos da loja sem contar duas vezes, e separa os
   pedidos ainda pendentes.

---

### Task 1: Esquema, catálogo e regras da loja

**Files:**
- Modify: `includes/db.php` (tabelas `pedidos`, `pedido_itens`)
- Modify: `config/evento.php` (bloco padrão `'loja' => ['ativa' => false, 'produtos' => []]`)
- Create: `includes/loja.php`
- Test: `tests/loja_test.php`

**Interfaces:**
- Produces:
  - Tabela `pedidos`: `id INT PK AI`, `codigo CHAR(8) UNIQUE`, `nome VARCHAR(200)`, `cpf CHAR(11)`, `email VARCHAR(200)`,
    `whatsapp VARCHAR(20)`, `inscricao_id INT NULL`, `valor_total DECIMAL(8,2)`, `valor_comissao DECIMAL(8,2)`,
    `status VARCHAR(12)` (`pendente|pago|expirado|cancelado`), `expira_em DATETIME NULL`, `pago_em DATETIME NULL`,
    `pagamento_txid VARCHAR(35) NULL`, `pagamento_forma VARCHAR(30) NULL`, `pagamento_alerta VARCHAR(255) NULL`,
    `email_pago_em DATETIME NULL`, `email_pago_erro VARCHAR(255) NULL`, `ip VARCHAR(45)`, `criado_em`, `atualizado_em`;
    índices em `cpf`, `status`, `inscricao_id`.
  - Tabela `pedido_itens`: `id`, `pedido_id` (FK lógica), `tipo VARCHAR(10)` (`camiseta|produto`), `slug VARCHAR(60)`,
    `nome VARCHAR(120)`, `tamanho VARCHAR(4)` ('' = único), `qtd SMALLINT`, `valor_unit DECIMAL(8,2)`,
    `comissao_unit DECIMAL(8,2)`.
  - `loja_catalogo(array $ev): array` → lista de `['tipo','slug','nome','valor','foto','tabela','tamanhos'=>string[],'comissao'=>bool]`:
    camisetas de `camiseta_modelos($ev['camiseta'])` (tamanhos = `camiseta.tamanhos`) seguidas de `loja.produtos`.
  - `loja_aberta(array $ev, string $hoje_iso): bool` (ativa e `hoje <= camiseta.prazo_iso`).
  - `loja_motivo_fechada(array $ev, string $hoje_iso, bool $tem_sicoob): ?string` (texto para o público, null = aberta).
  - `loja_carrinho(array $linhas, array $catalogo, float $pct): array` → `['itens' => [...linhas de pedido_itens sem ids], 'total' => float, 'comissao' => float, 'erro' => ?string]`.
    `$linhas` vem do formulário: `[['tipo','slug','tamanho','qtd'], ...]`. Junta linhas iguais; qtd 1..10 por linha;
    no máximo 20 unidades no pedido; preço e comissão sempre do catálogo.
  - `loja_codigo(): string` no formato da Global Constraints.

- [ ] **Step 1: Testes** em `tests/loja_test.php`:
  - `loja_catalogo` com 2 modelos + 1 produto bandana sem tamanhos → 3 itens, bandana com `tamanhos = []`, camisetas com os tamanhos do evento.
  - `loja_aberta`: ativa + hoje = prazo → true; hoje > prazo → false; sem prazo → false; `ativa = false` → false.
  - `loja_carrinho`: preço adulterado ignorado (usa catálogo); slug inexistente, tamanho fora da lista, tamanho informado para produto sem tamanhos, qtd 0, qtd 11, total de 21 unidades → `erro` não nulo; duas linhas iguais viram uma com qtd somada; comissão 10% de 130,00 = 13,00 só no modelo com `comissao = true`.
  - `loja_codigo` casa com `/^L[A-HJ-NP-Z2-9]{7}$/`.
  - Esquema: as duas tabelas existem após `db()` (com `SET collation_connection = 'utf8mb4_unicode_ci'`).
- [ ] **Step 2:** Rodar `C:\xampp\php\php -d extension=gd tests\loja_test.php` → falha (funções inexistentes).
- [ ] **Step 3:** Implementar migrações, padrão em `config/evento.php` e `includes/loja.php`.
- [ ] **Step 4:** Rodar o teste → "Tudo certo"; rodar `tests/evento_dados_test.php` e `tests/inscricoes_test.php` (não quebrou nada).
- [ ] **Step 5: Commit** `feat(loja): esquema dos pedidos e catálogo da loja`.

### Task 2: Dados do Evento → Loja (painel)

**Files:**
- Modify: `admin/dados.php`, `includes/evento_validar.php`, `assets/js/admin-dados.js`
- Modify: `includes/camisetas.php` ou Create `includes/loja_envios.php` (fotos em `uploads/loja/`, como `camiseta_receber_envios`)
- Modify: `.gitignore` (`uploads/loja/`)
- Test: `tests/evento_validar_test.php`

**Interfaces:**
- Consumes: `loja_catalogo` (Task 1) lê `$ev['loja']`.
- Produces: `$ev['loja'] = ['ativa' => bool, 'produtos' => [['slug','nome','valor','foto','tamanhos' => string[], 'comissao' => bool], ...]]`
  salvo por `evento_salvar`. Slug gerado do nome quando vazio, único entre produtos e diferente dos slugs das camisetas.

- [ ] **Step 1: Testes** em `tests/evento_validar_test.php`: produto sem nome ou com valor ≤ 0 → erro `loja.produtos.N.nome|valor`;
  tamanho com mais de 4 caracteres ou repetido → erro; novo produto sem a chave `comissao` → `true`; `ativa` ligada sem
  prazo da camiseta → erro `loja.ativa` ("defina o último dia para comprar camiseta"); slug igual ao de um modelo de camiseta → erro.
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Seção "Loja" em Dados do Evento: caixa "Loja aberta (até o último dia da camiseta)", lista editável de
  produtos (nome, preço, foto, tamanhos separados por vírgula, "Gera comissão") no mesmo padrão visual de "Camiseta".
- [ ] **Step 4:** Rodar `tests/evento_validar_test.php` e `tests/evento_dados_test.php` → passam.
- [ ] **Step 5: Commit** `feat(loja): produtos e abertura da loja em Dados do Evento`.

### Task 3: Criar pedido e gerar o Pix

**Files:**
- Create: `includes/pedidos.php`
- Test: `tests/pedidos_test.php`

**Interfaces:**
- Consumes: `loja_carrinho`, `loja_codigo`, `loja_aberta` (Task 1); `sicoob_txid`, `sicoob_criar_cob`, `sicoob_copia_cola`
  (`includes/sicoob.php`); `qr_png_base64` (`includes/qrcode.php`); `pagamento_cpf_ativo(PDO, string $cpf): ?array`.
- Produces:
  - `pedido_criar(PDO $pdo, array $dados, array $linhas, array $ev, string $ip): array` → `['id' => int, 'codigo' => string]` ou
    `['erro' => string]`. `$dados = ['nome','cpf','email','whatsapp','site'(isca)]`. Valida CPF/e-mail/nome, loja aberta,
    limites anti-abuso, recalcula pelo catálogo, grava pedido `pendente` + itens numa transação, liga `inscricao_id` da
    inscrição ativa do CPF.
  - `pedido_gerar_pix(PDO $pdo, array $cfg, int $pedido_id, int $espera = 20): ?string` (GET_LOCK `pedal_solidario_pedido_<id>`;
    reaproveita Pix válido; cobrança com vencimento = `expira_em`, descrição `Pedido <codigo>`, `origem = 'pedido'`).
  - `pedido_pix_atual(PDO $pdo, int $pedido_id): ?array` → `['copia_cola','qr_base64','expira_em']`.
  - `pedido_por_codigo(PDO $pdo, string $codigo): ?array` (com `itens`).
  - `pedidos_expirar(PDO $pdo): int` (pendente com `expira_em <= NOW()` vira `expirado`).

- [ ] **Step 1: Testes** (Sicoob falso, collation forçada): criar pedido válido → pendente, itens gravados, total e comissão
  certos, `expira_em` ≈ agora + 6 h; CPF com inscrição ativa → `inscricao_id` preenchido; 4º pendente do mesmo CPF → erro;
  11º do mesmo IP na hora → erro; isca preenchida → erro e nada gravado; loja fechada → erro; gerar Pix → linha em
  `cobrancas` com `origem='pedido'`, `ref_id` do pedido, valor = total; gerar de novo → reaproveita (1 linha);
  Sicoob fora do ar → motivo, nada gravado; `pedidos_expirar` vira expirado só o vencido.
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Rodar `tests/pedidos_test.php` e `tests/pagamento_test.php` → passam.
- [ ] **Step 5: Commit** `feat(loja): criar pedido e gerar o Pix do Sicoob`.

### Task 4: Confirmação do pagamento do pedido (aplicar, consultar, cron, cancelar, e-mails)

**Files:**
- Modify: `includes/pedidos.php`, `includes/pagamento.php`, `includes/email_pagamento.php`, `cron/consultar_pix.php`
- Test: `tests/pedidos_test.php`, `tests/pagamento_test.php`, `tests/email_pagamento_test.php`

**Interfaces:**
- Produces:
  - `pedido_cobranca_aplicar(PDO $pdo, array $cob, string $site, ?array $cfg_email): string` → `pago | pago_atrasado |
    duplicidade | vinculado | repetido | estornado | valor_divergente | atualizado | desconhecido`. Mesmas regras da
    inscrição, sem trava de vagas (só `SELECT … FOR UPDATE` no pedido); `CONCLUIDA` gravada na mesma transação da
    decisão (`pagamento_cobranca_registrar`). Expirado → `pago` + alerta "pago depois do prazo"; se `pago_em` > fim do dia
    de `camiseta.prazo_iso`, o alerta acrescenta "depois do prazo do fornecedor". Cancelado → alerta, status não muda.
    Ao virar pago, confere de novo a inscrição ativa do CPF e atualiza `inscricao_id` (a pessoa pode ter se inscrito depois).
  - `pagamento_cobranca_aplicar` despacha: `origem = 'pedido'` com pedido existente → `pedido_cobranca_aplicar`;
    `ref_id = 0` ou pedido inexistente → `desconhecido` sem log de erro.
  - `pedido_consultar(PDO, array $cfg, array $pedido, string $site, ?array $cfg_email, ?array &$resumo = null): int` (como `pagamento_consultar`).
  - `pagamento_consultar_pendentes` também percorre cobranças de pedidos (mesma regra de 48 h, partindo de `pedidos`)
    e conta pedidos pagos em `pagas`.
  - `pedido_cancelar_pix_pendentes(PDO, ?array $cfg, int $pedido_id, string $exceto_txid = ''): int`.
  - `pedido_alertar(PDO, int $id, string $texto): void`.
  - E-mails: `email_pedido_instrucoes_enviar(PDO, int $pedido_id, string $site, ?array $cfg): ?string` e
    `email_pedido_pago_enviar(...)` (código do pedido, itens, total, retirada "junto com o kit" se `inscricao_id`, senão
    "no dia e local da retirada de kits, com documento e o código"). Falha fica em `email_pago_erro`.
  - O cron chama `pedidos_expirar` junto com `inscricoes_expirar`.

- [ ] **Step 1: Testes:** pago com valor certo → `pago`, e-mail enviado, outras cobranças ativas canceladas; valor diferente
  → alerta e continua pendente; pago expirado → `pago` + alerta; pago depois do prazo da camiseta → alerta cita o
  fornecedor; cancelado → alerta, segue cancelado; Pix pago duas vezes → duplicidade; aplicar duas vezes → `repetido`;
  cobrança `origem='pedido'` e `ref_id=0` CONCLUIDA no cron → ignorada, sem exceção, sem alerta; cobrança de inscrição
  continua funcionando como antes (rodar `tests/pagamento_test.php` inteiro); collation forçada em todos.
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Rodar `tests/pedidos_test.php`, `tests/pagamento_test.php`, `tests/email_pagamento_test.php` → passam.
- [ ] **Step 5: Commit** `feat(loja): confirmação automática do Pix dos pedidos`.

### Task 5: Páginas públicas (Loja, pedido, status e Pix)

**Files:**
- Create: `loja.php`, `pedido.php`, `pedido_status.php`, `pedido_pix.php`, `assets/js/loja.js`
- Modify: `assets/js/pagamento.js` (endereços de status e Pix vindos de `data-status-url` / `data-pix-url` do modal; padrão = os da inscrição),
  `includes/header.php` (link "Loja" só com a loja aberta), `inscricao_recebida.php` (convite "Quer outra camiseta? Visite a loja" quando aberta),
  `assets/css/style.css`
- Test: `tests/pedidos_test.php` (páginas com `php -S` como em `tests/pagamento_test.php`)

**Interfaces:**
- Consumes: Tasks 1, 3, 4. Modal de pagamento igual ao de `inscricao_recebida.php` (classes `pag-*`).
- Produces: `loja.php` (vitrine com foto, tabela de medidas, tamanho e quantidade; carrinho em JS; formulário com nome,
  CPF, e-mail, WhatsApp, isca `site` escondida; POST cria pedido, gera Pix, envia e-mail de instruções e redireciona para
  `pedido.php?c=CODIGO&pagar=1`); `pedido.php` (recibo do pedido, itens, situação, onde retirar, modal de Pix);
  `pedido_status.php?c=` (JSON `{"status": ...}`, consulta o Sicoob se pendente); `pedido_pix.php` (POST "tentar de novo").

- [ ] **Step 1: Testes** com o site de pé: GET `loja.php` com loja aberta lista produtos; fechada mostra o motivo e não tem
  formulário; POST válido → redireciona para `pedido.php?c=L…`; POST com preço adulterado grava o preço do catálogo;
  `pedido_status.php` de pedido pago responde `pago`; código inválido → 404/`null`; `inscricao_recebida.php` ainda
  funciona (modal com os endereços da inscrição).
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Implementar; conferir no navegador (`http://localhost/pedal-solidario/loja.php`) celular e computador, sem rolagem no modal.
- [ ] **Step 4:** Rodar `tests/pedidos_test.php` e `tests/pagamento_test.php` → passam.
- [ ] **Step 5: Commit** `feat(loja): página da loja, pedido e pagamento`.

### Task 6: Painel — Pedidos

**Files:**
- Create: `admin/pedidos.php`, `admin/pedido.php`
- Modify: `includes/acessos.php` (página `'pedidos' => ['rotulo' => 'Pedidos', 'url' => 'pedidos.php']`, depois de Inscritos),
  `admin/acao.php` ou Create `admin/pedido_acao.php` (consultar_pix, pagar à mão com forma de `PAGAMENTO_FORMAS`, cancelar, excluir)
- Test: `tests/pedidos_test.php`, `tests/acessos_test.php`

**Interfaces:**
- Produces: `pedido_motivo_nao_excluir(PDO, array $pedido): ?string` (mesmas regras de `pagamento_motivo_nao_excluir`:
  Pix pago, dentro do prazo, ou ATIVO vencido há menos de 48 h); pagar à mão cancela o Pix ativo e envia o e-mail de pago;
  cancelar pedido com Pix pago pede confirmação ("devolva pelo app do banco").

- [ ] **Step 1: Testes:** `pedido_motivo_nao_excluir` nos casos acima; admin sem a página `pedidos` não acessa (acessos_test);
  pagar à mão → `pago`, `pagamento_forma` gravada, cobrança ativa cancelada no Sicoob falso.
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Lista com busca (nome, CPF, código), filtro por status, alerta em destaque; detalhe com itens, cobrança, botões.
- [ ] **Step 4:** Rodar os testes → passam.
- [ ] **Step 5: Commit** `feat(loja): pedidos no painel`.

### Task 7: Pedido ao fornecedor e lista de retirada

**Files:**
- Create: `includes/loja_relatorios.php`, `admin/loja_relatorios.php` (duas abas + CSV)
- Modify: `includes/acessos.php` (acesso via a página `pedidos`), `admin/pedidos.php` (links)
- Test: `tests/loja_relatorios_test.php`

**Interfaces:**
- Produces:
  - `loja_fornecedor(array $inscricoes_pagas, array $itens_pagos, array $tamanhos): array` → linhas
    `['tipo','slug','nome','tamanhos' => [tam => qtd], 'total' => int]`: camisetas por modelo (inscrição + loja) e produtos.
  - `loja_pendentes(PDO): int` (pedidos pendentes, para o aviso).
  - `loja_retirada(array $inscricoes, array $pedidos_pagos_com_itens): array` → por CPF: nome, código da inscrição (se houver),
    camiseta da inscrição, itens da loja e códigos dos pedidos; ordenado por nome.

- [ ] **Step 1: Testes:** 2 inscrições pagas (M e G do modelo curta) + pedido pago (1 curta M, 2 bandanas) + pedido
  pendente → fornecedor: curta M=2, G=1; bandana único=2; pendentes=1. Retirada: pessoa com inscrição e pedido aparece
  uma vez com os dois; comprador sem inscrição aparece com o código do pedido.
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Implementar funções, páginas e CSV (`;`, UTF-8 com BOM como `admin/exportar.php`).
- [ ] **Step 4:** Rodar → passa.
- [ ] **Step 5: Commit** `feat(loja): pedido ao fornecedor e lista de retirada`.

### Task 8: Financeiro, dashboard e README

**Files:**
- Modify: `includes/financeiro.php`, `admin/financeiro.php`, `includes/dashboard.php`, `admin/dashboard.php`, `README.md`
- Test: `tests/financeiro_test.php`, `tests/dashboard_test.php`

**Interfaces:**
- Produces: `FIN_AUTO` ganha `'Loja do evento' => 'entrada'`; o rótulo da comissão passa a ser
  `'Comissão do fornecedor'` (com migração do nome em `fin_nome_reservado` se lançamentos manuais usarem o antigo);
  `fin_automaticos(array $inscricoes, array $slugs_corrida = [], array $pedidos = [])` soma pedidos pagos no dia de
  `pago_em` (receita em "Loja do evento", comissão em "Comissão do fornecedor"); `fin_pedidos_pagos(PDO): array`.
  Dashboard: total vendido na loja e pedidos pagos (só com permissão de Financeiro para valores, como a comissão).

- [ ] **Step 1: Testes:** pedido pago de R$ 140 com R$ 13 de comissão no dia X → "Loja do evento" 140 e comissão 13 no dia X;
  pedido pendente/cancelado não entra; inscrições continuam iguais.
- [ ] **Step 2:** Rodar → falha.
- [ ] **Step 3:** Implementar; README: seção "Loja" (como abrir, prazo, retirada, relatórios).
- [ ] **Step 4:** Rodar todos os testes (`for t in tests/*_test.php`) → todos passam.
- [ ] **Step 5: Commit** `feat(loja): Financeiro, dashboard e README`.
