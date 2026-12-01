# Forma de pagamento nas confirmações manuais — design curto

**Intenção:** quem confirma um pagamento pelo painel diz como o atleta pagou; a forma aparece na lista, na ficha
e no CSV. Também corrige o caso real de 2 inscrições confirmadas à mão que eram Pix do Mercado Pago.

**Formas (aprovadas):** Dinheiro · Pix direto (na conta do Lions) · Pix Mercado Pago · Transferência ·
Cartão (maquininha) · Cortesia (sem pagamento). Chaves: `dinheiro`, `pix_direto`, `pix_mp`, `transferencia`,
`cartao_maquininha`, `cortesia`.

**Comportamento**
- "Confirmar pagamento" (lista e ficha) exige escolher a forma; grava em `inscricoes.pagamento_forma`.
- Paga sem pagamento online: ficha mostra a forma e um seletor para corrigir (vale para as antigas, que
  seguem como "no painel" até alguém escolher).
- Voltar para pendente limpa a forma.
- **Pix Mercado Pago:** a inscrição se liga ao pagamento aprovado do Mercado Pago dela (mesmo valor), já
  registrado no site, que passa a ser o pagamento que quitou: some o alerta falso "pagamento em duplicidade" desse
  pagamento, e a lista mostra "Pix". Se o aviso do Mercado Pago chegar depois, ele se liga em vez de alertar.
  Se não houver pagamento registrado, avisa para usar "Conferir no Mercado Pago".
- Texto mostrado: pagamento online primeiro (igual hoje); senão o rótulo da forma manual; senão "no painel".

**Abordagens:** (A, escolhida) coluna nova `pagamento_forma` na inscrição; (B) registrar uma linha falsa em
`pagamentos` — misturaria dinheiro de fora com o Mercado Pago (tarifas, conferência). 

**Fora do escopo:** filtro por forma; efeito no Financeiro (nada muda: valor já entra, sem tarifa manual).

**Aprovado** pelo usuário em 2026-12-01.
