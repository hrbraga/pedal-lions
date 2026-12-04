# Pagamento pelo Sicoob (só Pix) e comissão das camisetas — Plano de implementação

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Trocar o pagamento das inscrições do Mercado Pago (Pix + cartão) pelo Pix do Sicoob, confirmado por consulta, e calcular automaticamente a comissão de 10% que o fornecedor paga ao clube pelas camisetas.

**Architecture:** Um cliente da API Pix do Sicoob (`includes/sicoob.php`, cURL com certificado) e uma tabela `cobrancas` (serve inscrição agora e pedido da loja depois). As funções de `includes/pagamento.php` mantêm os nomes que as páginas já usam (`pagamento_gerar_pix`, `pagamento_pix_atual`, `pagamento_consultar`, `pagamento_cancelar_pix_pendentes`), trocando o Mercado Pago pelo Sicoob por baixo; o QR-Code é gerado no servidor e guardado em base64, então a página e o e-mail continuam lendo `['copia_cola','qr_base64','expira_em']`. Tarefa agendada `cron/consultar_pix.php` a cada 5 min. Comissão gravada na inscrição (`valor_comissao`) e somada no Financeiro.

**Tech Stack:** PHP 8 sem framework, MySQL (PDO), cURL, JS puro, testes em PHP puro (`confere()`), phpqrcode vendorizado em `lib/`.

**Spec:** `docs/superpowers/specs/2026-12-04-sicoob-pix-comissao-design.md`

## Global Constraints

- Hospedagem compartilhada Hostinger; deploy automático do `main`. Nada de Composer no servidor: biblioteca nova vai copiada em `lib/`.
- Credenciais só em `config/sicoob.php` (no `.gitignore`), modelo em `config/sicoob.exemplo.php`. Certificado fora da pasta pública (ex.: `/home/<usuario>/sicoob/`) — o caminho vem da configuração. Nunca registrar token, senha ou certificado em log.
- Sem `config/sicoob.php` válido o site funciona como hoje sem pagamento online: inscrição fica pendente sem prazo (`expira_em` NULL).
- Funções de API não lançam exceção: devolvem `['http' => int, 'dados' => ?array, 'erro' => ?string]` (mesmo contrato de `includes/mercadopago.php`).
- Consulta ao Sicoob no máximo a cada 10 s por cobrança (`consultado_em`), como hoje.
- Histórico do Mercado Pago (tabela `pagamentos`, `pagamento_mp_id`, "Tarifas do Mercado Pago", forma manual `pix_mp`) continua sendo exibido; nada é apagado do banco.
- Textos ao público sem "cartão" e sem "2x". Comissão: padrão 10%, editável em Dados do Evento; modelo novo nasce com "gera comissão" marcado.
- Testes rodam com o MySQL do XAMPP ligado: `C:\xampp\php\php -d extension=gd tests\<arquivo>.php` deve terminar com "Tudo certo"/"todos passaram" e código 0.
- Commits terminam com `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Push só quando o usuário pedir.

## Review Focus

1. **Pix pago depois que a inscrição expirou** (pago no último minuto, cron só passa depois): deve virar paga pela regra de pagamento atrasado ou alerta "paga sem vaga — devolver o dinheiro", nunca ser ignorado. Teste na Task 4.
2. **Pix pago com valor diferente do total** (cobrança editada no app do banco não é possível, mas `pix[].valor` pode divergir): alerta "pagamento com valor diferente", inscrição não vira paga. Teste na Task 4.
3. **Duas cobranças da mesma inscrição** ("tentar de novo" depois de uma falha de rede que na verdade criou a cobrança): `pagamento_gerar_pix` reaproveita a ativa; se as duas forem pagas, a segunda vira alerta de duplicidade. Teste na Task 4.
4. **Sicoob fora do ar / token recusado** na hora da inscrição: inscrição gravada, página mostra "tentar de novo", nada de erro 500. Teste na Task 4.
5. **Admin confirma à mão como "Pix Sicoob" uma inscrição cuja cobrança já foi paga**: liga a cobrança (sem alerta de duplicidade) em vez de tentar cancelar. Teste na Task 6.

---

### Task 1: Cliente da API Pix do Sicoob e Sicoob falso para testes

**Files:**
- Create: `includes/sicoob.php`, `config/sicoob.exemplo.php`, `tests/sicoob_falso.php`, `tests/sicoob_test.php`
- Modify: `.gitignore` (acrescentar `config/sicoob.php`), `tests/mp_falso_util.php` (generalizar `mp_falso_subir` para receber o script: `mp_falso_subir(int $porta, string $script = 'mp_falso.php')`)

**Interfaces:**
- Produces:
  - `sicoob_config(?string $arquivo = null): ?array` → `['client_id','certificado','senha','chave_pix','api','auth']` ou null (arquivo ausente, com erro, ou sem `client_id`/`chave_pix`). Padrões: `api` = `https://api.sicoob.com.br/pix/api/v2`, `auth` = `https://auth.sicoob.com.br/auth/realms/cooperado/protocol/openid-connect/token`.
  - `sicoob_requisicao(array $cfg, string $metodo, string $caminho, ?array $corpo = null): array` — Bearer do token, certificado P12 (`CURLOPT_SSLCERT` + `CURLOPT_SSLCERTTYPE 'P12'` + `CURLOPT_SSLCERTPASSWD`) só quando `certificado` não é vazio.
  - `sicoob_token(array $cfg, bool $renovar = false): ?string` — *client credentials* com `client_id` e escopos `cob.read cob.write pix.read`; guarda em arquivo em `sys_get_temp_dir()` (nome com hash do client_id) até 60 s antes de vencer. Resposta 401 em `sicoob_requisicao` → renova uma vez e repete.
  - `sicoob_criar_cob(array $cfg, string $txid, float $valor, int $expira_segundos, string $cpf, string $nome, string $descricao): array` → `PUT /cob/{txid}` com `calendario.expiracao`, `devedor{cpf,nome}`, `valor.original` ("130.00"), `chave`, `solicitacaoPagador` (até 140 caracteres).
  - `sicoob_consultar_cob(array $cfg, string $txid): array` → `GET /cob/{txid}`.
  - `sicoob_cancelar_cob(array $cfg, string $txid): array` → `PATCH /cob/{txid}` `{"status":"REMOVIDA_PELO_USUARIO_RECEBEDOR"}`.
  - `sicoob_copia_cola(array $dados): ?string` → `pixCopiaECola` ou, se ausente, `brcode`.
  - `sicoob_txid(): string` → 32 caracteres `[a-zA-Z0-9]`, aleatório.
- Sicoob falso (`php -S 127.0.0.1:<porta> tests/sicoob_falso.php`, estado em `<temp>/sicoob_falso_<porta>.json`): `POST /token` → `{"access_token":"tk","expires_in":300}`; `PUT/GET/PATCH /cob/{txid}` no formato Bacen (`status` `ATIVA`, `pixCopiaECola` "000201…", `calendario.criacao`); `POST /__pagar/{txid}` com `{"valor":"130.00"}` → `status CONCLUIDA` e `pix:[{"endToEndId":"E…","valor":…,"horario":…}]`; `POST /__recusar_token` → próximos pedidos dão 401.

- [ ] **Step 1: Escrever `tests/sicoob_test.php`** com o Sicoob falso: `sicoob_config` com arquivo temporário (sem client_id → null; completo → padrões preenchidos); `sicoob_txid()` casa `/^[a-zA-Z0-9]{32}$/` e dois seguidos são diferentes; criar cobrança → `http` 201/200 e `sicoob_copia_cola` começa com "000201"; o corpo recebido pelo falso tem `valor.original === '130.00'`, `devedor.cpf`, `chave`; consultar depois de `__pagar` → `status === 'CONCLUIDA'`; cancelar → `REMOVIDA_PELO_USUARIO_RECEBEDOR`; token recusado uma vez → requisição repete com token novo e dá certo; Sicoob desligado (porta sem servidor) → `http === 0` e `erro` começando com "sem resposta do Sicoob".
- [ ] **Step 2: Rodar** `C:\xampp\php\php tests\sicoob_test.php` → falha (funções não existem).
- [ ] **Step 3: Implementar** `includes/sicoob.php`, `tests/sicoob_falso.php`, `config/sicoob.exemplo.php` (comentado como `config/mercadopago.exemplo.php`: onde achar client ID, certificado .pfx e senha, chave Pix; certificado fora de `public_html`) e o ajuste em `mp_falso_util.php`.
- [ ] **Step 4: Rodar** o teste → "Tudo certo". Rodar `tests/mercadopago_test.php` → continua passando.
- [ ] **Step 5: Commit** `feat(sicoob): cliente da API Pix do Sicoob com Sicoob falso para testes`

### Task 2: QR-Code no servidor

**Files:**
- Create: `lib/phpqrcode/` (biblioteca phpqrcode, LGPL, versão de arquivo único `phpqrcode.php` + licença), `includes/qrcode.php`, `tests/qrcode_test.php`

**Interfaces:**
- Produces: `qr_png_base64(string $texto): ?string` — PNG 300×300 aprox., margem 2, correção M; null se GD ausente ou falha (registrada com `error_log`, sem o texto).

- [ ] **Step 1: Teste**: `qr_png_base64('000201…')` decodifica para bytes que começam com `"\x89PNG"` e `getimagesizefromstring` dá largura = altura ≥ 200; texto vazio → null.
- [ ] **Step 2: Rodar** `C:\xampp\php\php -d extension=gd tests\qrcode_test.php` → falha.
- [ ] **Step 3: Copiar a biblioteca** para `lib/phpqrcode/` (conferir o conteúdo antes; nada que faça rede ou escreva cache fora de memória — desligar o cache de arquivos dela) e implementar `includes/qrcode.php`.
- [ ] **Step 4: Rodar** o teste → passa.
- [ ] **Step 5: Commit** `feat(pix): gera o QR-Code do Pix no servidor`

### Task 3: Banco — tabela `cobrancas` e colunas novas

**Files:**
- Modify: `includes/db.php` (`esquema_atualizar`), `database/schema.sql`
- Test: `tests/pagamento_test.php` (bloco "esquema" no início)

**Interfaces:**
- Produces:
  - Tabela `cobrancas`: `id`, `txid VARCHAR(35) NOT NULL UNIQUE`, `origem ENUM('inscricao','pedido') NOT NULL`, `ref_id INT UNSIGNED NOT NULL`, `valor DECIMAL(8,2)`, `status VARCHAR(40)`, `copia_cola TEXT NULL`, `qr_base64 MEDIUMTEXT NULL`, `expira_em DATETIME NULL`, `e2e_id VARCHAR(40) NULL`, `valor_pago DECIMAL(8,2) NULL`, `pago_em DATETIME NULL`, `consultado_em DATETIME NULL`, `criado_em`, `atualizado_em` (ON UPDATE), `INDEX idx_ref (origem, ref_id)`, `INDEX idx_status (status)`.
  - `inscricoes.pagamento_txid VARCHAR(35) NULL` (depois de `pagamento_mp_id`) — cobrança que quitou a inscrição.
  - `inscricoes.valor_comissao DECIMAL(8,2) NOT NULL DEFAULT 0` (depois de `valor_camiseta`). Ao criar a coluna, preencher uma vez: `UPDATE inscricoes SET valor_comissao = ROUND(valor_camiseta * 0.10, 2) WHERE valor_camiseta > 0`.

- [ ] **Step 1: Teste**: depois de `db()`, `SHOW COLUMNS` acha `pagamento_txid` e `valor_comissao`; `SHOW TABLES LIKE 'cobrancas'` acha a tabela.
- [ ] **Step 2: Rodar** → falha.
- [ ] **Step 3: Implementar** no padrão `SHOW ... / ALTER` de `esquema_atualizar` e espelhar em `schema.sql`.
- [ ] **Step 4: Rodar** → passa.
- [ ] **Step 5: Commit** `feat(banco): cobranças do Sicoob e comissão na inscrição`

### Task 4: Núcleo do pagamento pelo Sicoob

**Files:**
- Modify: `includes/pagamento.php`
- Test: `tests/pagamento_test.php` (trocar o Mercado Pago falso pelo Sicoob falso nos blocos de gerar, consultar e processar; manter os blocos de regras que não dependem do provedor)

**Interfaces:**
- Consumes: Task 1 (`sicoob_*`), Task 2 (`qr_png_base64`), Task 3 (tabela e colunas).
- Produces (substituem as versões do Mercado Pago; o primeiro parâmetro de configuração passa a ser a do Sicoob):
  - `pagamento_gerar_pix(PDO $pdo, array $cfg, int $inscricao_id): ?string` — mesmas recusas de hoje; reaproveita cobrança `ATIVA` não vencida; `expira_segundos` = segundos até `expira_em`; grava linha em `cobrancas` com `copia_cola` e `qr_base64`.
  - `pagamento_pix_atual(PDO $pdo, int $inscricao_id): ?array` → `['copia_cola','qr_base64','expira_em']` da cobrança `ATIVA` e não vencida mais recente.
  - `pagamento_cobranca_aplicar(PDO $pdo, array $cob, array $vagas, string $site, ?array $cfg_email): string` — recebe a cobrança como o Sicoob descreve (`txid`, `status`, `pix[]`); atualiza a linha de `cobrancas`; para `CONCLUIDA` aplica exatamente as regras de `pagamento_processar` de hoje (trava de vagas, pago / pago_atrasado / sem_vaga / duplicidade / valor_divergente / repetido) usando `pagamento_txid` no lugar de `pagamento_mp_id` e somando `pix[].valor` como valor pago. Devolve os mesmos resultados de hoje mais `vinculado` (inscrição paga à mão com forma `pix_sicoob` e sem `pagamento_txid`).
  - `pagamento_consultar(PDO $pdo, array $cfg, array $insc, array $vagas, string $site, ?array $cfg_email): void` — mesma regra dos 10 s, sobre `cobrancas.consultado_em`.
  - `pagamento_cancelar_pix_pendentes(PDO $pdo, ?array $cfg, int $inscricao_id, string $exceto_txid = ''): int` — cancela no Sicoob as `ATIVA`; se o Sicoob disser que já foi paga, consulta e aplica.
  - `pagamento_processar`, `pagamento_registrar`, `pagamento_tarifa`, `pagamento_vincular_mp`, `pagamento_aviso_pix_mp` saem (o histórico só é lido).
- Testes (nomes e esperados):
  - `gerar: cria cobrança com QR` → linha em `cobrancas` `ATIVA`, `qr_base64` não vazio, corpo no falso com `valor.original` = total da inscrição.
  - `gerar: reaproveita a ativa` → segunda chamada não cria outra (1 PUT no falso).
  - `gerar: Sicoob fora do ar` → devolve motivo (string), inscrição continua `pendente`, nenhuma linha em `cobrancas`.
  - `aplicar: pago` → `status 'pago'`, `pagamento_txid` = txid, `pago_em` preenchido, resultado `'pago'`.
  - `aplicar: repetido` → segunda aplicação devolve `'repetido'`.
  - `aplicar: valor diferente` (pagar 100.00 numa de 130.00) → `'valor_divergente'`, inscrição segue `pendente`, alerta contém "valor diferente".
  - `aplicar: expirada com vaga` → `'pago_atrasado'`; `expirada sem vaga` → `'sem_vaga'` e alerta "paga sem vaga — devolver o dinheiro".
  - `aplicar: duas cobranças pagas` → a segunda dá `'duplicidade'` e alerta com o txid.
  - `consultar: no máximo a cada 10 s` → duas chamadas seguidas fazem 1 GET no falso.
  - `cancelar: ativa vira removida` e `cancelar: já paga é aplicada`.

- [ ] **Step 1: Escrever os testes acima** (Sicoob falso na porta `25266`).
- [ ] **Step 2: Rodar** `C:\xampp\php\php -d extension=gd tests\pagamento_test.php` → falham.
- [ ] **Step 3: Implementar** em `includes/pagamento.php`.
- [ ] **Step 4: Rodar** → "Tudo certo"; rodar também `tests/financeiro_test.php`, `tests/dashboard_test.php`, `tests/email_pagamento_test.php` → continuam passando.
- [ ] **Step 5: Commit** `feat(pagamento): Pix do Sicoob no lugar do Mercado Pago`

### Task 5: Páginas públicas, e-mail e tarefa agendada

**Files:**
- Modify: `inscricao.php` (`mp_config()` → `sicoob_config()`, comentário), `inscricao_recebida.php` (sem aba de cartão: só o painel Pix, sem `role=tablist`; textos "Pague com Pix"), `pagamento_pix.php`, `pagamento_status.php`, `assets/js/pagamento.js` (remove abas e todo o bloco do cartão/Brick), `includes/email_pagamento.php` (textos sem cartão: linhas 175, 207, 208), `pagamento_aviso.php` (vira stub: responde `{"ok":true}` 200 sem processar — ainda cadastrado no Mercado Pago)
- Delete: `pagamento_cartao.php`, `includes/mercadopago.php` só se nenhum arquivo além dos testes antigos o usar (senão manter), `config/mercadopago.exemplo.php`
- Create: `cron/consultar_pix.php`, `cron/.htaccess` (`Require all denied`)
- Test: `tests/pagamento_test.php` (bloco de endpoints com o site em `php -S`), `tests/email_pagamento_test.php`

**Interfaces:**
- Consumes: Task 4.
- Produces: `cron/consultar_pix.php` — só roda em CLI (`PHP_SAPI !== 'cli'` → sai com código 1); consulta cada inscrição com cobrança `ATIVA` e as `expirado` com cobrança criada nas últimas 48 h; imprime uma linha de resumo (`consultadas N, pagas M`). Comando para o hPanel: `/usr/bin/php /home/<usuario>/public_html/cron/consultar_pix.php` a cada 5 min.

- Testes:
  - `status: pago depois de pagar no falso` — `GET pagamento_status.php?c=…` responde `{"status":"pago"}`.
  - `pix: tentar de novo` — `POST pagamento_pix.php` com Sicoob fora → `ok:false` e erro sem a palavra "cartão".
  - `cron: aplica pagamento com a página fechada` — rodar o script por `PHP_BINARY` com a config do falso → inscrição paga.
  - `e-mail: sem cartão` — `email_instrucoes_mensagem` não contém "cartão" nem "2x" (texto e HTML).
  - `aviso antigo responde 200`.

- [ ] **Step 1: Escrever os testes acima.**
- [ ] **Step 2: Rodar** → falham.
- [ ] **Step 3: Implementar** as mudanças e o cron.
- [ ] **Step 4: Rodar** `tests/pagamento_test.php` e `tests/email_pagamento_test.php` → passam. Abrir `inscricao_recebida.php?c=<código pendente>&pagar=1` no navegador local com o Sicoob falso configurado e conferir QR, copia e cola, contagem e a troca para "pago" depois de `__pagar`.
- [ ] **Step 5: Commit** `feat(pagamento): só Pix do Sicoob na inscrição, e-mail e tarefa agendada`

### Task 6: Painel — consulta, formas de pagamento e Pix de teste

**Files:**
- Modify: `includes/pagamento.php` (`PAGAMENTO_FORMAS`, `pagamento_forma_*`), `admin/acao.php`, `admin/inscrito.php`, `admin/painel.php:44-46`, `admin/exportar.php:22-23`, `includes/dashboard.php:22-39,193`, `admin/financeiro.php:319` (texto)
- Create: `admin/pix_teste.php` (só `acesso_total`; cria cobrança `origem 'pedido'`, `ref_id 0`, R$ 0,01, 10 min; mostra QR e situação com botão "Consultar"; nunca aplica a inscrição)
- Test: `tests/pagamento_test.php`, `tests/dashboard_test.php`

**Interfaces:**
- `PAGAMENTO_FORMAS` (lista do select): `dinheiro`, `pix_direto`, `pix_sicoob` ("Pix Sicoob"), `transferencia`, `cartao_maquininha`, `cortesia`. `PAGAMENTO_FORMAS_ANTIGAS = ['pix_mp' => 'Pix Mercado Pago']` — só para exibir; `pagamento_forma_rotulo`/`situacao` procuram nas duas.
- Consultas de lista: `pag_metodo` = `COALESCE((SELECT p.metodo … mp_id …), IF(inscricoes.pagamento_txid IS NOT NULL, 'pix', NULL))`.
- `admin/inscrito.php`: bloco "Pagamento" mostra, para inscrição com `pagamento_txid` ou cobrança, "Pix Sicoob", situação da última cobrança, `txid` e `e2e_id`.
- `admin/acao.php`: ação `conferir_mp` vira `consultar_pix` ("Consultar agora", texto "Conferido no Sicoob: …"); confirmar pago à mão chama `pagamento_cancelar_pix_pendentes` (que aplica se já estiver paga — Review Focus 5).
- Dashboard: Pix pelo site e manual `pix_sicoob` somam em "Pix Sicoob"; `pix`/`pix_mp` antigos continuam em "Pix Mercado Pago"; cartão antigo em "Cartão Mercado Pago".
- Testes: `formas manuais` e `formas: chaves` atualizados; `rótulo: forma antiga pix_mp` → "Pix Mercado Pago"; `situação: paga pelo Sicoob` → "Pix"; `manual pix_sicoob com cobrança já paga vira vinculado` (Review Focus 5); dashboard `formas` com `pix_sicoob`.

- [ ] **Step 1: Escrever/ajustar os testes.**
- [ ] **Step 2: Rodar** → falham.
- [ ] **Step 3: Implementar.** Textos do painel trocam "Mercado Pago" por "Sicoob" onde falam da cobrança atual (alerta: "Confira no Sicoob"); onde mostram histórico (`pagamento_mp_id`) continuam dizendo Mercado Pago.
- [ ] **Step 4: Rodar** `tests/pagamento_test.php`, `tests/dashboard_test.php`, `tests/acessos_test.php` → passam. Abrir no painel local uma inscrição pendente, "Consultar agora", e o Pix de teste.
- [ ] **Step 5: Commit** `feat(painel): consulta ao Sicoob, forma "Pix Sicoob" e Pix de teste`

### Task 7: Comissão do fornecedor

**Files:**
- Modify: `config/evento.php` (`'camiseta' => ['comissao_pct' => 10, 'modelos' => [... 'comissao' => true]]`), `includes/funcoes.php` (`camiseta_modelos` devolve `'comissao' => bool`, padrão true), `includes/evento_validar.php` (modelo: `comissao` '1'/''; `camiseta.comissao_pct` 0–100 com vírgula; `evento_para_formulario`), `admin/dados.php` (`item_modelo`: caixinha "Gera comissão" com hidden `0` antes do checkbox; campo "Comissão do fornecedor (%)" na seção Camiseta; `itens_de` com `comissao`), `inscricao.php` (grava `valor_comissao`), `includes/financeiro.php`, `admin/financeiro.php` (nota), `includes/dashboard.php` (`'camisetas' => [..., 'comissao' => centavos]`), `admin/dashboard.php` (mostra)
- Test: `tests/evento_validar_test.php`, `tests/financeiro_test.php`, `tests/dashboard_test.php`, `tests/inscricoes_test.php` (ou o teste que cobre a gravação da inscrição)

**Interfaces:**
- Produces: `comissao_valor(array $modelo, float $pct): float` em `includes/funcoes.php` → `round(valor * pct / 100, 2)` se `modelo['comissao']`, senão 0. `FIN_AUTO` ganha `'Comissão do fornecedor (camisetas)' => 'entrada'` depois de `'Camisetas'`; `fin_automaticos` soma `valor_comissao` só de inscrições `pago`; `fin_inscricoes_com_pagamento` seleciona `valor_comissao`.
- Testes:
  - `comissão: modelo que gera` → `comissao_valor(['valor'=>130.0,'comissao'=>true], 10)` = 13.0; `modelo da corrida` (`comissao` false) = 0.0.
  - `validar: comissão padrão` → formulário sem `comissao_pct` grava 10.0; `comissao_pct` "12,5" → 12.5; "150" → erro em `camiseta.comissao_pct`.
  - `validar: modelo sem caixinha` → `comissao` false; modelo novo do `evento_padrao()` → true.
  - `financeiro: comissão entra no dia do pagamento` → inscrição paga com `valor_comissao` 13.00 gera linha `'Comissão do fornecedor (camisetas)'`, tipo `entrada`, 1300 centavos; cancelada não gera.
  - `dashboard: comissão das camisetas pagas`.
  - `inscrição grava a comissão do modelo escolhido`.

- [ ] **Step 1: Escrever os testes.**
- [ ] **Step 2: Rodar** → falham.
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Rodar** todos os testes de `tests/` (`for %f in (tests\*_test.php) do C:\xampp\php\php -d extension=gd %f`) e `node tests\avatar-geometria.test.js` → nenhuma falha. Conferir no painel local a caixinha e o campo, e no Financeiro a linha nova.
- [ ] **Step 5: Commit** `feat(financeiro): comissão do fornecedor por modelo de camiseta`

### Task 8: Passagem para produção (com o usuário)

**Files:**
- Modify: `README.md` (seção de pagamento: Sicoob, cron, certificado), `docs/` nada mais.

- [ ] **Step 1:** Atualizar o README: criar `config/sicoob.php` a partir do exemplo; onde guardar o certificado; comando do cron no hPanel; Pix de teste.
- [ ] **Step 2:** Rodar todos os testes de novo → nenhuma falha. Commit `docs: pagamento pelo Sicoob`.
- [ ] **Step 3:** Pedir ao usuário autorização para o push. Depois do deploy, guiar o usuário (sem receber credenciais no chat): subir o certificado, criar `config/sicoob.php` pelo Gerenciador de Arquivos, cadastrar o cron, fazer o Pix de teste de R$ 0,01 e conferir que ele muda para pago em até 5 min. Lembrar de revisar no painel os textos de regulamento/FAQ salvos que falem em cartão, marcar a camiseta da corrida como "não gera comissão", e remover o webhook no painel do Mercado Pago.
