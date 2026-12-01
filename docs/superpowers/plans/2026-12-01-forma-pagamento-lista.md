# Forma de pagamento na coluna Situação — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** mostrar, na lista do painel, a forma de pagamento ao lado do selo "Pago".

**Architecture:** função pura em `includes/pagamento.php` decide o texto; `admin/painel.php` busca método e parcelas
com a mesma subconsulta de `admin/exportar.php` e mostra o texto.

**Tech Stack:** PHP 8, PDO MySQL, testes `tests/*_test.php` (`confere`).

**Spec:** `docs/superpowers/specs/2026-12-01-forma-pagamento-lista-design.md`

## Global Constraints
- Texto igual ao da ficha/CSV (`pagamento_forma_texto`); pago sem pagamento online → `no painel`.
- Pendente/cancelado/expirado: nada novo. Selos de alerta continuam.

## Review Focus
- Pago com `pagamento_mp_id` sem linha em `pagamentos` (registro perdido) → "no painel", sem erro.
- Cartão com parcelas nulas → "em 1x" (já tratado por `pagamento_forma_texto`).

---

### Task 1: Texto da forma na Situação

**Files:** Modify `includes/pagamento.php`, `admin/painel.php`, `assets/css/admin.css`; Test `tests/pagamento_test.php`

**Interfaces:** Produces `pagamento_forma_situacao(string $status, ?string $metodo, $parcelas): string`

- [ ] Step 1: testes em `tests/pagamento_test.php`: `('pago','pix',1)` → `'Pix'`; `('pago','visa',2)` → `'Cartão visa em 2x'`;
      `('pago',null,null)` → `'no painel'`; `('pendente','pix',1)` → `''`; `('cancelado',null,null)` → `''`.
- [ ] Step 2: rodar `php tests/pagamento_test.php` → FALHA (função não existe).
- [ ] Step 3: implementar a função; em `admin/painel.php` incluir `includes/pagamento.php`, acrescentar ao SELECT as
      subconsultas `pag_metodo`/`pag_parcelas` de `admin/exportar.php:21-22` e mostrar o texto em
      `<span class="adm-forma">` logo após o selo; estilo discreto em `admin.css`.
- [ ] Step 4: rodar todos os `tests/*_test.php` → tudo certo; abrir o painel local e conferir a coluna.
- [ ] Step 5: commit, ff no `main`, push (usuário autorizou publicar).
