# Forma de pagamento manual — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** registrar e mostrar a forma das confirmações manuais; ligar "Pix Mercado Pago" ao pagamento do MP.

**Architecture:** coluna `inscricoes.pagamento_forma`; regras em `includes/pagamento.php`; `admin/acao.php` fino;
seletores em `admin/painel.php` e `admin/inscrito.php`.

**Tech Stack:** PHP 8, PDO MySQL, `tests/pagamento_test.php` (MP falso).

**Spec:** `docs/superpowers/specs/2026-12-01-forma-pagamento-manual-design.md`

## Global Constraints
- Chaves e rótulos exatamente como no spec; forma obrigatória ao confirmar.

## Review Focus
- Forma inválida/ausente no POST → erro "Escolha a forma de pagamento.", nada muda.
- Alerta de duplicidade junto de outro alerta (" · ") → só o trecho daquele pagamento sai.
- Pix MP sem pagamento aprovado registrado → forma gravada, aviso para conferir.

---

### Task 1: Regras (includes/pagamento.php + esquema)

**Interfaces (Produces):**
- `const PAGAMENTO_FORMAS` (chave => rótulo)
- `pagamento_forma_rotulo(?string $metodo, $parcelas, ?string $forma): string` — online, senão rótulo manual, senão ''
- `pagamento_forma_situacao(string $status, ?string $metodo, $parcelas, ?string $forma = null): string`
- `pagamento_vincular_mp(PDO $pdo, int $id): ?string` — mp_id ligado ou null
- `pagamento_processar`: paga manual com forma `pix_mp`, sem `pagamento_mp_id` → liga, devolve `'vinculado'`

- [ ] Testes: rótulos; situação com forma manual; vincular (liga, limpa só o trecho do alerta, null sem pagamento);
      processar com `pix_mp` → `vinculado` sem alerta; com `dinheiro` → `duplicidade` como hoje.
- [ ] Rodar → falha; implementar (coluna em `esquema_atualizar` e `schema.sql`); rodar → passa.

### Task 2: Painel
- [ ] `acao.php`: `pago` exige `forma` válida; `pix_mp` chama vincular e avisa; nova ação `forma` (só paga sem mp_id);
      `pendente` limpa a forma.
- [ ] Lista e ficha com seletor; ficha/CSV usam `pagamento_forma_rotulo`.
- [ ] Todos os testes; conferir páginas no site local; commit, ff `main`, push.
