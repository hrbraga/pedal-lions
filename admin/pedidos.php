<?php
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/pedidos.php';
admin_exigir('pedidos');

$por_pagina = 25;
[$onde, $params, $f] = pedidos_filtros($_GET);
$pagina_atual = max(1, (int) ($_GET['p'] ?? 1));

$linhas = [];
$total_filtrado = 0;
$total_paginas = 1;
$resumo = [];
foreach (array_keys(PEDIDO_STATUS_ROTULOS) as $s) {
    $resumo[$s] = ['n' => 0, 'valor' => 0.0];
}
$com_alerta = 0;
$erro_banco = null;

try {
    $pdo = db();
    pedidos_expirar($pdo);
    foreach ($pdo->query('SELECT status, COUNT(*) AS n, COALESCE(SUM(valor_total), 0) AS valor FROM pedidos GROUP BY status') as $r) {
        $resumo[$r['status']] = ['n' => (int) $r['n'], 'valor' => (float) $r['valor']];
    }
    $com_alerta = (int) $pdo->query("SELECT COUNT(*) FROM pedidos WHERE pagamento_alerta IS NOT NULL AND pagamento_alerta <> ''")->fetchColumn();

    $st = $pdo->prepare("SELECT COUNT(*) FROM pedidos $onde");
    $st->execute($params);
    $total_filtrado = (int) $st->fetchColumn();
    $total_paginas = max(1, (int) ceil($total_filtrado / $por_pagina));
    $pagina_atual = min($pagina_atual, $total_paginas);
    $offset = ($pagina_atual - 1) * $por_pagina;

    $st = $pdo->prepare("SELECT id, codigo, nome, cpf, valor_total, status, pagamento_txid, pagamento_forma, pagamento_alerta, email_pago_em, criado_em,
                                (SELECT COALESCE(SUM(i.qtd), 0) FROM pedido_itens i WHERE i.pedido_id = pedidos.id) AS unidades
                         FROM pedidos $onde
                         ORDER BY criado_em DESC, id DESC
                         LIMIT " . (int) $por_pagina . " OFFSET " . (int) $offset);
    $st->execute($params);
    $linhas = $st->fetchAll();
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro na lista de pedidos: ' . $e->getMessage());
    $erro_banco = banco_debug() ? $e->getMessage() : 'Não foi possível carregar os dados.';
}

$filtros_qs = http_build_query(array_filter($f, fn($v) => $v !== ''));
$voltar = 'pedidos.php' . ($filtros_qs !== '' || $pagina_atual > 1
    ? '?' . http_build_query(array_filter($f + ['p' => $pagina_atual > 1 ? $pagina_atual : ''], fn($v) => $v !== ''))
    : '');
function link_pagina_pedidos(string $qs, int $p): string
{
    $partes = [];
    if ($qs !== '') { $partes[] = $qs; }
    if ($p > 1) { $partes[] = 'p=' . $p; }
    return 'pedidos.php' . ($partes ? '?' . implode('&', $partes) : '');
}

$titulo_admin = 'Pedidos';
$menu_ativo = 'pedidos';
require __DIR__ . '/_topo.php';
?>

<h1>Pedidos da loja</h1>

<p><a class="adm-btn adm-btn--claro" href="loja_relatorios.php">Pedido ao fornecedor e lista de retirada</a></p>

<?php if ($erro_banco): ?>
    <p class="adm-aviso adm-aviso--erro">Erro ao consultar o banco: <?= e($erro_banco) ?></p>
<?php endif; ?>

<?php if ($com_alerta > 0): ?>
    <p class="adm-aviso adm-aviso--erro" role="alert"><strong>Atenção:</strong> <?= (int) $com_alerta ?> <?= $com_alerta === 1 ? 'pedido tem' : 'pedidos têm' ?> um alerta de pagamento. Abra o pedido e confira no Sicoob.</p>
<?php endif; ?>

<section class="adm-cards" aria-label="Resumo">
    <div class="adm-card">
        <span>Pagos</span>
        <strong><?= (int) $resumo['pago']['n'] ?></strong>
        <small><?= e(moeda($resumo['pago']['valor'])) ?> recebidos</small>
    </div>
    <div class="adm-card">
        <span>Pendentes</span>
        <strong><?= (int) $resumo['pendente']['n'] ?></strong>
        <small><?= e(moeda($resumo['pendente']['valor'])) ?> a receber</small>
    </div>
    <div class="adm-card">
        <span>Cancelados</span>
        <strong><?= (int) $resumo['cancelado']['n'] ?></strong>
        <small>não entram nas contas</small>
    </div>
    <div class="adm-card">
        <span>Não pagos (expirados)</span>
        <strong><?= (int) $resumo['expirado']['n'] ?></strong>
        <small>prazo de pagamento vencido</small>
    </div>
</section>

<form method="get" class="adm-filtros" action="pedidos.php">
    <div>
        <label for="q">Buscar</label>
        <input type="search" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nome, CPF, e-mail ou código">
    </div>
    <div>
        <label for="status">Situação</label>
        <select id="status" name="status">
            <option value="">Todas</option>
            <?php foreach (PEDIDO_STATUS_ROTULOS as $chave => $rotulo): ?>
                <option value="<?= e($chave) ?>"<?= $f['status'] === $chave ? ' selected' : '' ?>><?= e($rotulo) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="adm-filtros__acoes">
        <button class="adm-btn" type="submit">Filtrar</button>
        <?php if ($filtros_qs !== ''): ?><a class="adm-btn adm-btn--claro" href="pedidos.php">Limpar</a><?php endif; ?>
    </div>
</form>

<p class="adm-contagem"><?= (int) $total_filtrado ?> <?= $total_filtrado === 1 ? 'pedido encontrado' : 'pedidos encontrados' ?><?= $filtros_qs !== '' ? ' com os filtros aplicados' : '' ?>.</p>

<?php if (!$linhas): ?>
    <p class="adm-vazio">Nenhum pedido para mostrar.</p>
<?php else: ?>
    <div class="adm-rolagem">
        <table class="adm-tabela">
            <thead>
                <tr><th>Código</th><th>Nome</th><th>CPF</th><th class="num">Unidades</th><th class="num">Total</th><th>Situação</th><th>Pedido em</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($linhas as $l): ?>
                <tr>
                    <td><code><?= e($l['codigo']) ?></code></td>
                    <td><a href="pedido.php?id=<?= (int) $l['id'] ?>"><?= e($l['nome']) ?></a></td>
                    <td><?= e(cpf_formatado($l['cpf'])) ?></td>
                    <td class="num"><?= (int) $l['unidades'] ?></td>
                    <td class="num"><?= e(moeda((float) $l['valor_total'])) ?></td>
                    <td><span class="adm-selo adm-selo--<?= e($l['status']) ?>"><?= e(PEDIDO_STATUS_ROTULOS[$l['status']] ?? $l['status']) ?></span><?php $forma = $l['status'] !== 'pago' ? '' : (!empty($l['pagamento_txid']) ? 'Pix Sicoob' : (pagamento_forma_rotulo(null, null, $l['pagamento_forma'] ?? null) ?: 'no painel')); ?><?php if ($forma !== ''): ?> <span class="adm-forma"><?= e($forma) ?></span><?php endif; ?><?php if ($l['status'] === 'pago' && empty($l['email_pago_em'])): ?> <span class="adm-selo adm-selo--alerta" title="Abra o pedido para reenviar">e-mail não enviado</span><?php endif; ?><?php if (!empty($l['pagamento_alerta'])): ?> <span class="adm-selo adm-selo--alerta" title="Abra o pedido para ver os detalhes"><?= e($l['pagamento_alerta']) ?></span><?php endif; ?></td>
                    <td><?= e(data_hora_br($l['criado_em'])) ?></td>
                    <td class="acoes">
                        <?php if ($l['status'] === 'pendente'): ?>
                            <form method="post" action="pedido_acao.php" onsubmit="return confirm(<?= e(json_encode('Confirmar o pagamento do pedido ' . $l['codigo'] . '?', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)) ?>);">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                <input type="hidden" name="acao" value="pago">
                                <input type="hidden" name="voltar" value="<?= e($voltar) ?>">
                                <?= pagamento_forma_select() ?>
                                <button class="adm-btn adm-btn--mini" type="submit">Confirmar pagamento</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($total_paginas > 1): ?>
        <nav class="adm-paginacao" aria-label="Paginação">
            <?php if ($pagina_atual > 1): ?>
                <a class="adm-btn adm-btn--claro" href="<?= e(link_pagina_pedidos($filtros_qs, $pagina_atual - 1)) ?>">Anterior</a>
            <?php endif; ?>
            <span>Página <?= (int) $pagina_atual ?> de <?= (int) $total_paginas ?></span>
            <?php if ($pagina_atual < $total_paginas): ?>
                <a class="adm-btn adm-btn--claro" href="<?= e(link_pagina_pedidos($filtros_qs, $pagina_atual + 1)) ?>">Próxima</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/_rodape.php'; ?>
