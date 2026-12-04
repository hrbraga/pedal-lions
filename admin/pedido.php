<?php
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/pedidos.php';
admin_exigir('pedidos');

$id = (int) ($_GET['id'] ?? 0);
$p = null;
$itens = [];
$insc = null;
$erro_banco = null;

try {
    $st = db()->prepare('SELECT * FROM pedidos WHERE id = :id LIMIT 1');
    $st->execute([':id' => $id]);
    $p = $st->fetch() ?: null;
    $cob = null;
    $cob_ativas = $cob_total = 0;
    $cob_concluidas = 0;
    if ($p) {
        $st = db()->prepare('SELECT * FROM pedido_itens WHERE pedido_id = :id ORDER BY id');
        $st->execute([':id' => $id]);
        $itens = $st->fetchAll();
        if (!empty($p['inscricao_id'])) {
            $st = db()->prepare('SELECT id, nome, codigo FROM inscricoes WHERE id = :id');
            $st->execute([':id' => (int) $p['inscricao_id']]);
            $insc = $st->fetch() ?: null;
        }
        // Cobranças Pix do Sicoob: a que quitou (pagamento_txid) ou, se nenhuma quitou, a mais recente
        $sc = db()->prepare("SELECT * FROM cobrancas WHERE origem = 'pedido' AND ref_id = :id ORDER BY (txid = :t) DESC, id DESC");
        $sc->execute([':id' => (int) $p['id'], ':t' => (string) ($p['pagamento_txid'] ?? '')]);
        $cobs = $sc->fetchAll();
        $cob = $cobs[0] ?? null;
        $cob_total = count($cobs);
        $cob_ativas = count(array_filter($cobs, fn ($c) => $c['status'] === 'ATIVA'));
        $cob_concluidas = count(array_filter($cobs, fn ($c) => $c['status'] === 'CONCLUIDA'));
    }
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro ao abrir pedido: ' . $e->getMessage());
    $erro_banco = banco_debug() ? $e->getMessage() : 'Não foi possível carregar o pedido.';
}

if (!$p && !$erro_banco) {
    flash('erro', 'Pedido não encontrado.');
    header('Location: pedidos.php');
    exit;
}

$titulo_admin = $p ? 'Pedido ' . $p['codigo'] : 'Pedido';
$menu_ativo = 'pedidos';
require __DIR__ . '/_topo.php';

if ($erro_banco): ?>
    <p class="adm-aviso adm-aviso--erro"><?= e($erro_banco) ?></p>
    <p><a class="adm-btn adm-btn--claro" href="pedidos.php">Voltar à lista</a></p>
<?php else:
    $wa = '55' . so_digitos($p['whatsapp']);
    $voltar_detalhe = 'pedido.php?id=' . (int) $p['id'];
    $unidades = array_sum(array_map(fn ($i) => (int) $i['qtd'], $itens));
    $pix_pago = $p['status'] === 'pago' || $cob_concluidas > 0;

    function campo_acao_pedido(string $acao, string $rotulo, string $classe, string $confirmacao, array $p, string $voltar, string $extra = ''): void
    { ?>
        <?php // O texto vira string JavaScript (json_encode) antes do escape HTML: apóstrofo no e-mail não quebra nem injeta código ?>
        <form method="post" action="pedido_acao.php" onsubmit="return confirm(<?= e(json_encode($confirmacao, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)) ?>);">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
            <input type="hidden" name="acao" value="<?= e($acao) ?>">
            <input type="hidden" name="voltar" value="<?= e($voltar) ?>">
            <?= $extra /* HTML já escapado (pagamento_forma_select) */ ?>
            <button class="adm-btn <?= e($classe) ?>" type="submit"><?= e($rotulo) ?></button>
        </form>
    <?php } ?>

    <p><a href="pedidos.php">&larr; Voltar à lista</a></p>

    <div class="adm-titulo-linha">
        <h1>Pedido <?= e($p['codigo']) ?> · <?= e($p['nome']) ?></h1>
        <span class="adm-selo adm-selo--<?= e($p['status']) ?>"><?= e(PEDIDO_STATUS_ROTULOS[$p['status']] ?? $p['status']) ?></span>
    </div>

    <?php if (!empty($p['pagamento_alerta'])): ?>
        <p class="adm-aviso adm-aviso--erro" role="alert"><strong>Atenção:</strong> <?= e($p['pagamento_alerta']) ?>. Confira no Sicoob.</p>
    <?php endif; ?>

    <div class="adm-acoes">
        <?php if ($p['status'] !== 'pago'): ?>
            <?php campo_acao_pedido('pago', 'Confirmar pagamento', '', 'Confirmar o pagamento deste pedido? O Pix ainda ativo será cancelado.', $p, $voltar_detalhe, pagamento_forma_select()); ?>
        <?php endif; ?>
        <?php if ($p['status'] === 'pago'): ?>
            <?php campo_acao_pedido('email_pago', empty($p['email_pago_em']) ? 'Enviar e-mail de confirmação' : 'Reenviar e-mail de confirmação', 'adm-btn--claro',
                'Enviar o e-mail de confirmação para ' . $p['email'] . '?', $p, $voltar_detalhe); ?>
        <?php endif; ?>
        <?php /* Consultar: pendente ou expirado com cobrança, pago à mão como Pix Sicoob ainda sem cobrança ligada, ou qualquer um com Pix ainda ativo */ ?>
        <?php if ($cob_ativas > 0 || ($cob_total > 0 && (in_array($p['status'], ['pendente', 'expirado'], true)
                || ($p['status'] === 'pago' && empty($p['pagamento_txid']) && ($p['pagamento_forma'] ?? '') === 'pix_sicoob')))): ?>
            <?php campo_acao_pedido('consultar_pix', 'Consultar agora', 'adm-btn--claro', 'Consultar agora no Sicoob se o Pix deste pedido foi pago?', $p, $voltar_detalhe); ?>
        <?php endif; ?>
        <?php if ($p['status'] !== 'cancelado'): ?>
            <?php campo_acao_pedido('cancelado', 'Cancelar pedido', 'adm-btn--claro',
                $pix_pago ? 'Este pedido está pago. Cancelar NÃO devolve o dinheiro: a devolução é feita por você, pelo app do banco. Cancelar o pedido mesmo assim?'
                          : 'Cancelar este pedido? O Pix ainda ativo será cancelado.', $p, $voltar_detalhe); ?>
        <?php endif; ?>
        <?php $nao_excluir = pedido_motivo_nao_excluir(db(), $p); ?>
        <?php if ($nao_excluir === null): ?>
            <?php campo_acao_pedido('excluir', 'Excluir', 'adm-btn--perigo', 'Excluir DEFINITIVAMENTE este pedido? Esta ação não pode ser desfeita.', $p, $voltar_detalhe); ?>
        <?php else: ?>
            <small><?= e($nao_excluir) ?></small>
        <?php endif; ?>
    </div>

    <div class="adm-duplo">
        <section>
            <h2>Comprador</h2>
            <dl class="adm-dados">
                <dt>Código</dt><dd><code><?= e($p['codigo']) ?></code></dd>
                <dt>Nome</dt><dd><?= e($p['nome']) ?></dd>
                <dt>CPF</dt><dd><?= e(cpf_formatado($p['cpf'])) ?></dd>
                <dt>E-mail</dt><dd><a href="mailto:<?= e($p['email']) ?>"><?= e($p['email']) ?></a></dd>
                <dt>WhatsApp</dt><dd><?= $wa !== '55' ? '<a href="https://wa.me/' . e($wa) . '" target="_blank" rel="noopener">' . e(telefone_formatado($p['whatsapp'])) . '</a>' : '—' ?></dd>
                <dt>Inscrição</dt><dd><?= $insc ? '<a href="inscrito.php?id=' . (int) $insc['id'] . '">' . e($insc['nome']) . '</a> (<code>' . e($insc['codigo']) . '</code>)' : 'Sem inscrição ligada' ?></dd>
                <dt>Pedido feito em</dt><dd><?= e(data_hora_br($p['criado_em'])) ?></dd>
            </dl>

            <h2>Itens</h2>
            <div class="adm-rolagem">
                <table class="adm-tabela adm-tabela--compacta">
                    <thead><tr><th>Item</th><th>Tamanho</th><th class="num">Qtd</th><th class="num">Unitário</th><th class="num">Subtotal</th></tr></thead>
                    <tbody>
                    <?php foreach ($itens as $i): ?>
                        <tr>
                            <td><?= e($i['nome']) ?></td>
                            <td><?= $i['tamanho'] !== '' ? e($i['tamanho']) : '—' ?></td>
                            <td class="num"><?= (int) $i['qtd'] ?></td>
                            <td class="num"><?= e(moeda((float) $i['valor_unit'])) ?></td>
                            <td class="num"><?= e(moeda((float) $i['valor_unit'] * (int) $i['qtd'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th colspan="2">Total</th><th class="num"><?= (int) $unidades ?></th><th></th><th class="num"><?= e(moeda((float) $p['valor_total'])) ?></th></tr></tfoot>
                </table>
            </div>
        </section>

        <section>
            <h2>Pagamento</h2>
            <dl class="adm-dados">
                <dt>Total</dt><dd><strong><?= e(moeda((float) $p['valor_total'])) ?></strong></dd>
                <dt>Comissão do fornecedor</dt><dd><?= e(moeda((float) $p['valor_comissao'])) ?></dd>
                <dt>Situação</dt><dd><?= e(PEDIDO_STATUS_ROTULOS[$p['status']] ?? $p['status']) ?></dd>
                <dt>Pago em</dt><dd><?= $p['pago_em'] ? e(data_hora_br($p['pago_em'])) : '—' ?></dd>
                <?php if (!empty($p['pagamento_txid'])): ?>
                    <dt>Pagamento</dt><dd>Pix Sicoob · <?= ($p['pagamento_forma'] ?? '') === 'pix_sicoob' ? 'confirmado no painel e ligado à cobrança' : 'pago pelo site' ?></dd>
                <?php elseif (!empty($p['pago_em']) && !empty($p['pagamento_forma'])): ?>
                    <dt>Pagamento</dt><dd><?= e(pagamento_forma_rotulo(null, null, $p['pagamento_forma']) ?: 'forma não informada') ?> · confirmado no painel</dd>
                <?php endif; ?>
                <?php if ($cob): ?>
                    <dt>Pix Sicoob</dt>
                    <dd><?= e(pagamento_cobranca_situacao((string) $cob['status'], $cob['expira_em'])) ?><?= $cob_total > 1 ? ' (' . $cob_total . ' cobranças; mostrando ' . ($cob['txid'] === ($p['pagamento_txid'] ?? null) ? 'a que quitou' : 'a mais recente') . ')' : '' ?>
                        · txid <code><?= e($cob['txid']) ?></code>
                        <?php if (!empty($cob['e2e_id'])): ?>· E2E <code><?= e($cob['e2e_id']) ?></code><?php endif; ?>
                        <?php if (!empty($cob['pago_em'])): ?>· pago em <?= e(data_hora_br($cob['pago_em'])) ?><?php endif; ?></dd>
                <?php endif; ?>
                <?php if (!empty($p['expira_em']) && in_array($p['status'], ['pendente', 'expirado'], true)): ?>
                    <dt>Prazo para pagar</dt><dd><?= e(data_hora_br($p['expira_em'])) ?><?= $p['status'] === 'expirado' ? ' (vencido)' : '' ?></dd>
                <?php endif; ?>
                <?php if ($p['status'] === 'pago'): ?>
                    <dt>E-mail de confirmação</dt>
                    <dd><?php if (!empty($p['email_pago_em'])): ?>enviado em <?= e(data_hora_br($p['email_pago_em'])) ?>
                        <?php else: ?><span class="adm-selo adm-selo--alerta">não enviado</span><?= !empty($p['email_pago_erro']) ? ' — ' . e($p['email_pago_erro']) : '' ?><?php endif; ?></dd>
                <?php endif; ?>
            </dl>
        </section>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/_rodape.php'; ?>
