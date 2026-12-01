# Forma de pagamento na coluna Situação (lista do painel) — design curto

**Intenção:** na lista de inscrições do painel, ver de relance como cada inscrição paga foi quitada.

**O que muda:** em `admin/painel.php`, ao lado do selo "Pago", aparece o texto de `pagamento_forma_texto()`
("Pix", "Cartão visa em 2x"), o mesmo da ficha do inscrito e do CSV. Paga sem pagamento online
(confirmada pelo botão do painel) mostra "no painel". Pendentes e canceladas não mudam; os selos de
alerta continuam.

**Abordagens:** (A, escolhida) subconsulta em `pagamentos` por `pagamento_mp_id`, como `admin/exportar.php`
já faz; (B) gravar a forma na própria inscrição — exigiria migração e não traz nada novo agora.

**Fora do escopo:** registrar a forma de pagamento nas confirmações manuais; filtro por forma.

**Aprovado** pelo usuário em 2026-12-01 (texto "no painel" para os manuais).
