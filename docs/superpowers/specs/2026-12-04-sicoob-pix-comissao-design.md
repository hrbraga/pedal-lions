# Pagamento pelo Sicoob (só Pix) e comissão das camisetas

Data: 2026-12-04 · Primeira de duas partes; a segunda é a loja do evento (desenho próprio, depois desta).

## Por que

O clube deixa o Mercado Pago e passa a receber pelo Pix do Sicoob, a partir de agora. Cartão de crédito sai.
Não há pagamento pendente no Mercado Pago a migrar. Ao mesmo tempo, o fornecedor das camisetas paga ao clube
10% de comissão sobre o que for vendido, e o Financeiro precisa mostrar isso sozinho.

A loja (parte 2) vai usar o mesmo Pix do Sicoob; por isso a cobrança é desenhada para servir a inscrições e a pedidos.

## Objetivos

1. Toda inscrição pendente paga com Pix do Sicoob: QR-Code e copia e cola na página de pagamento e no e-mail de instruções.
2. Confirmação automática do pagamento **consultando o Sicoob** (sem aviso/webhook): enquanto a página do Pix está aberta
   e por uma tarefa agendada a cada 5 minutos na Hostinger. Botão "consultar agora" no painel.
3. Ao confirmar: inscrição paga, e-mail de pagamento confirmado, Pix antigo não pode mais ser pago — como hoje.
4. Cartão de crédito sai de todo lugar: página de pagamento, e-mails, textos do site.
5. Comissão: cada modelo de camiseta (e, na parte 2, cada produto) tem a opção **"gera comissão"**; a porcentagem
   (padrão 10%) fica em Dados do Evento. O Financeiro mostra a comissão como **entrada automática**
   ("Comissão do fornecedor (camisetas)"), no dia do pagamento, como as demais.

## Fora do escopo (não fazer)

- Loja e pedidos (parte 2). Só deixar a cobrança pronta para eles.
- Aviso automático (webhook) do Sicoob: exige certificado na conexão de entrada, que a hospedagem compartilhada
  não oferece. Pode entrar depois, sem refazer nada.
- Boleto, cartão, parcelamento.
- Apagar o histórico do Mercado Pago: pagamentos antigos e suas tarifas continuam no banco e no Financeiro.

## O que não pode acontecer (anti-objetivos)

- Inscrição marcada como paga sem o dinheiro ter entrado, ou paga duas vezes sem alerta.
- Credenciais ou certificado do Sicoob no git, no chat ou em log.
- Atleta pagar um Pix vencido ou cancelado e ficar sem inscrição sem ninguém saber (tem de virar alerta no painel).
- Quebrar o Financeiro e o dashboard dos pagamentos antigos.

## Restrições

- Hospedagem compartilhada Hostinger, PHP, MySQL, deploy automático do `main`. Tarefa agendada pelo hPanel (cron).
- API Pix do Sicoob (padrão Bacen): OAuth2 *client credentials* com certificado digital (mTLS) do cooperado;
  cobrança imediata `PUT /cob/{txid}`, consulta `GET /cob/{txid}`, cancelamento `PATCH /cob/{txid}`
  (status `REMOVIDA_PELO_USUARIO_RECEBEDOR`). Endereços, escopos e formato exatos: **conferir na documentação do Sicoob**
  e na sandbox antes de ir para produção.
- Credenciais em `config/sicoob.php` (fora do git, com `config/sicoob.exemplo.php` explicando onde achar cada dado);
  certificado em pasta fora do alcance da web ou protegida por `.htaccess`. Sem o arquivo, o site funciona como hoje
  sem pagamento online (inscrição fica pendente).
- O e-mail de instruções leva o QR-Code como imagem PNG: o QR precisa ser gerado no servidor a partir do copia e cola
  (o Sicoob não devolve a imagem pronta no padrão Bacen).

## Abordagens consideradas

- **1. O site consulta o Sicoob (escolhida).** Página do Pix pergunta o status a cada poucos segundos (o servidor
  consulta o Sicoob no máximo a cada 10 s por cobrança, como já faz com o Mercado Pago); tarefa agendada a cada 5 min
  confere as cobranças em aberto; botão no painel. Funciona na hospedagem atual. Pior caso: quem pagou e fechou a
  página espera até 5 min.
- **2. Aviso automático do Sicoob + consulta de reserva.** Confirmação instantânea, mas o servidor precisa aceitar
  conexão com certificado do banco; não dá na hospedagem compartilhada. Descartada por agora.

## Desenho

### Cobranças (tabela nova)

Tabela `cobrancas`, uma linha por Pix criado no Sicoob, servindo inscrição e (na parte 2) pedido:

- `txid` (único, 26–35 caracteres alfanuméricos, gerado pelo site), `origem` (`inscricao` | `pedido`), `ref_id`;
- `valor`, `status` (o do Sicoob: `ATIVA`, `CONCLUIDA`, `REMOVIDA_...`), `copia_cola`, `expira_em`;
- `e2e_id` e `pago_em` (do Pix recebido), `valor_pago`, `consultado_em`, `criado_em`, `atualizado_em`.

A tabela `pagamentos` (Mercado Pago) fica como histórico, só leitura.

### Fluxo da inscrição

1. Inscrição criada pendente (como hoje, com `expira_em`) → cria a cobrança no Sicoob com vencimento igual a
   `expira_em`, devedor = nome e CPF do atleta, valor = `valor_total`. Falhou? Inscrição continua pendente e a página
   oferece "tentar de novo" (como hoje).
2. Página de pagamento: só a aba Pix (QR + copia e cola + contagem do prazo). Some a aba de cartão e tudo do Mercado Pago.
3. A página pergunta o status a cada poucos segundos; o servidor consulta `GET /cob/{txid}` (no máximo a cada 10 s).
4. `CONCLUIDA` com valor igual ao total → inscrição paga (mesma trava de vagas e mesmas regras de hoje: pagamento
   atrasado, sem vaga, duplicidade, valor diferente viram alerta no painel), e-mail de confirmação, demais cobranças
   ativas da inscrição canceladas no Sicoob.
5. Tarefa agendada (`php cron/consultar_pix.php`, a cada 5 min): consulta as cobranças `ATIVA` (e as das inscrições
   recém-expiradas, para pegar Pix pago no limite do prazo) e aplica o mesmo passo 4.
6. Inscrição cancelada ou expirada pelo site → cancela a cobrança ativa no Sicoob.

### Painel

- Inscrição: mostra a cobrança Sicoob (situação, txid, e2e) e o botão **Consultar agora**.
- Forma de pagamento manual: troca "Pix Mercado Pago" por "Pix Sicoob"; inscrições antigas continuam mostrando o que tinham.
- Ao marcar paga à mão uma inscrição com cobrança ativa, cancela a cobrança (como hoje faz com o Pix do Mercado Pago).
- **Pix de teste** (decisão do Claude): botão no painel, só para acesso total, que cria uma cobrança de R$ 0,01 e mostra
  o QR e a situação, para conferir credenciais e consulta em produção sem criar inscrição.

### Comissão

- Dados do Evento > Camiseta: caixinha **"Gera comissão"** em cada modelo (novo modelo nasce marcado) e o campo
  **"Comissão do fornecedor (%)"** (padrão 10).
- Na inscrição, grava `valor_comissao` (DECIMAL(8,2), como os outros valores) = valor da camiseta × porcentagem, se o
  modelo escolhido gera comissão; calculado na hora — assim mudar o modelo ou a porcentagem depois não reescreve o passado.
- Inscrições já existentes com camiseta: calcular uma vez na atualização do banco, pelas regras atuais (todos os modelos
  de hoje são as camisetas de ciclismo, que geram comissão; a da corrida ainda não foi vendida).
- Financeiro: entrada automática "Comissão do fornecedor (camisetas)" no dia do pagamento, só de inscrições pagas.
  Dashboard: total de comissão junto do resumo das camisetas.

### Textos

- Sem "cartão" nem "até 2x": página de inscrição, página recebida, e-mails, FAQ e regulamentos padrão em
  `config/evento.php`. Regulamentos e FAQ já salvos no painel ficam no banco: avisar o usuário para revisar lá.
- Financeiro: "Tarifas do Mercado Pago" continua para o histórico; tarifas do Sicoob, se houver, entram como lançamento
  manual (a API Pix não informa a tarifa).

## O que fica para quem constrói

- Biblioteca de QR-Code (vendorizada em `lib/`, sem Composer no servidor) e se usa GD.
- Nomes de arquivos e funções, seguindo o padrão do projeto (`includes/sicoob.php` no lugar de `includes/mercadopago.php`,
  testes com um Sicoob falso como o `tests/mp_falso.php`).
- Guardar o token OAuth entre requisições (validade curta) ou pedir um novo a cada uso.
- Se remove de vez os arquivos do Mercado Pago ou deixa o código do histórico isolado. O endereço do aviso do Mercado
  Pago (`pagamento_aviso.php`) deve continuar respondendo 200 enquanto o cadastro no Mercado Pago existir.

## Decisões do Claude (para conferir)

- Tabela nova `cobrancas` em vez de adaptar `pagamentos`: separa o histórico do Mercado Pago e já serve à loja.
- Comissão gravada na inscrição no momento da compra (não recalculada).
- Inscrições antigas com camiseta recebem a comissão na atualização do banco.
- Pix de teste de R$ 0,01 no painel.
- Tarifa do Sicoob como lançamento manual no Financeiro.
