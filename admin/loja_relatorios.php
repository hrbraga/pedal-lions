<?php
/**
 * Relatórios da loja: pedido ao fornecedor e lista de retirada (na tela e em CSV: ?csv=fornecedor ou ?csv=retirada).
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/loja.php';
require_once __DIR__ . '/../includes/pedidos.php';
require_once __DIR__ . '/../includes/loja_relatorios.php';
require_once __DIR__ . '/../includes/loja_pdf.php';
admin_exigir('pedidos');

/** Evita que o Excel interprete texto digitado pelo participante como fórmula. */
function celula_csv(?string $v): string
{
    $v = (string) $v;
    return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
}

$ev = evento();
$tamanhos = array_values(array_map('strval', $ev['camiseta']['tamanhos'] ?? []));
$catalogo = loja_catalogo($ev);
$fornecedor = [];
$retirada = [];
$pendentes = 0;
$erro_banco = null;
try {
    $pdo = db();
    pedidos_expirar($pdo);
    $inscricoes = loja_inscricoes_pagas($pdo);
    $pedidos = loja_pedidos_pagos($pdo);
    $itens = [];
    foreach ($pedidos as $p) {
        foreach ($p['itens'] as $it) {
            $itens[] = $it;
        }
    }
    $fornecedor = loja_fornecedor($inscricoes, $itens, $tamanhos, $catalogo);
    $retirada = loja_retirada($inscricoes, $pedidos, $catalogo);
    $pendentes = loja_pendentes($pdo);
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro nos relatórios da loja: ' . $e->getMessage());
    $erro_banco = banco_debug() ? $e->getMessage() : 'Não foi possível carregar os dados.';
}
$colunas = loja_fornecedor_colunas($fornecedor, $tamanhos);

$csv = (string) ($_GET['csv'] ?? '');
if ($erro_banco === null && ($csv === 'fornecedor' || $csv === 'retirada')) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($csv === 'fornecedor' ? 'pedido-fornecedor-' : 'lista-retirada-') . date('Y-m-d-Hi') . '.csv"');
    $saida = fopen('php://output', 'w');
    fwrite($saida, "\xEF\xBB\xBF"); // BOM para o Excel reconhecer acentos
    if ($csv === 'fornecedor') {
        fputcsv($saida, array_merge(['Item', 'Tipo'], array_map('loja_tamanho_rotulo', $colunas), ['Total']), ';', '"', '');
        foreach ($fornecedor as $l) {
            $linha = [celula_csv($l['nome']), $l['tipo'] === 'camiseta' ? 'Camiseta' : 'Produto'];
            foreach ($colunas as $c) {
                $linha[] = $l['tamanhos'][$c] ?? '';
            }
            $linha[] = $l['total'];
            fputcsv($saida, $linha, ';', '"', '');
        }
    } else {
        fputcsv($saida, ['Nome', 'CPF', 'Código da inscrição', 'Camiseta da inscrição', 'Itens da loja', 'Pedidos'], ';', '"', '');
        foreach ($retirada as $l) {
            fputcsv($saida, [celula_csv($l['nome']), cpf_formatado($l['cpf']),
                $l['inscricao'] !== '' ? '="' . $l['inscricao'] . '"' : '', // força texto (códigos como 12E4567890 virariam notação científica)
                $l['camiseta'], $l['itens'], $l['pedidos']], ';', '"', '');
        }
    }
    fclose($saida);
    exit;
}

$tipo_pdf = (string) ($_GET['pdf'] ?? '');
if ($erro_banco === null && ($tipo_pdf === 'fornecedor' || $tipo_pdf === 'retirada')) {
    try {
        $pdf = $tipo_pdf === 'fornecedor'
            ? loja_pdf_fornecedor($ev, $fornecedor, $colunas, $pendentes, date('d/m/Y H:i'))
            : loja_pdf_retirada($ev, $retirada, date('d/m/Y H:i'));
    } catch (Throwable $e) {
        error_log('Pedal Solidário – PDF da loja: ' . $e->getMessage());
        flash('erro', 'Não foi possível gerar o PDF.');
        header('Location: loja_relatorios.php?aba=' . $tipo_pdf);
        exit;
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . ($tipo_pdf === 'fornecedor' ? 'pedido-fornecedor-' : 'lista-retirada-') . date('Y-m-d-Hi') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$aba = ($_GET['aba'] ?? '') === 'retirada' ? 'retirada' : 'fornecedor';
$titulo_admin = 'Relatórios da loja';
$menu_ativo = 'pedidos';
require __DIR__ . '/_topo.php';
?>

<h1>Relatórios da loja</h1>
<p><a href="pedidos.php">&larr; Pedidos da loja</a></p>

<?php if ($erro_banco): ?>
    <p class="adm-aviso adm-aviso--erro">Erro ao consultar o banco: <?= e($erro_banco) ?></p>
<?php endif; ?>

<p class="adm-contagem">
    <a class="adm-btn<?= $aba === 'fornecedor' ? '' : ' adm-btn--claro' ?>" href="loja_relatorios.php?aba=fornecedor">Pedido ao fornecedor</a>
    <a class="adm-btn<?= $aba === 'retirada' ? '' : ' adm-btn--claro' ?>" href="loja_relatorios.php?aba=retirada">Lista de retirada</a>
</p>

<?php if ($pendentes > 0): ?>
    <p class="adm-aviso" role="status"><strong>Atenção:</strong> <?= (int) $pendentes ?> <?= $pendentes === 1 ? 'pedido da loja ainda está pendente' : 'pedidos da loja ainda estão pendentes' ?> e não <?= $pendentes === 1 ? 'entra' : 'entram' ?> nas contas abaixo. Só contam inscrições e pedidos pagos; espere o prazo de pagamento deles antes de fechar com o fornecedor.</p>
<?php endif; ?>

<?php if ($aba === 'fornecedor'): ?>
    <h2>Pedido ao fornecedor</h2>
    <p>Camisetas das inscrições pagas somadas às da loja, e os demais produtos, só com o que está pago.</p>
    <p><a class="adm-btn" href="loja_relatorios.php?pdf=fornecedor">Baixar PDF</a> <a class="adm-btn adm-btn--claro" href="loja_relatorios.php?csv=fornecedor">Baixar CSV</a></p>
    <?php if (!$fornecedor): ?>
        <p class="adm-vazio">Nada para pedir ainda.</p>
    <?php else: ?>
        <div class="adm-rolagem">
            <table class="adm-tabela">
                <thead>
                    <tr><th>Item</th><?php foreach ($colunas as $c): ?><th class="num"><?= e(loja_tamanho_rotulo($c)) ?></th><?php endforeach; ?><th class="num">Total</th></tr>
                </thead>
                <tbody>
                <?php $soma = array_fill_keys($colunas, 0); $geral = 0; ?>
                <?php foreach ($fornecedor as $l): ?>
                    <tr>
                        <td><?= e($l['nome']) ?> <small><?= $l['tipo'] === 'camiseta' ? '(camiseta)' : '(produto)' ?></small></td>
                        <?php foreach ($colunas as $c): $q = $l['tamanhos'][$c] ?? 0; $soma[$c] += $q; ?><td class="num"><?= $q > 0 ? (int) $q : '' ?></td><?php endforeach; ?>
                        <td class="num"><strong><?= (int) $l['total'] ?></strong></td>
                        <?php $geral += $l['total']; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr><th>Total</th><?php foreach ($colunas as $c): ?><th class="num"><?= (int) $soma[$c] ?></th><?php endforeach; ?><th class="num"><?= (int) $geral ?></th></tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
<?php else: ?>
    <h2>Lista de retirada</h2>
    <p>Uma linha por CPF, só de quem tem camiseta da inscrição paga ou itens da loja pagos. O PDF tem uma coluna para marcar quem já retirou.</p>
    <p><a class="adm-btn" href="loja_relatorios.php?pdf=retirada">Baixar PDF</a> <a class="adm-btn adm-btn--claro" href="loja_relatorios.php?csv=retirada">Baixar CSV</a></p>
    <?php if (!$retirada): ?>
        <p class="adm-vazio">Ninguém para retirar ainda.</p>
    <?php else: ?>
        <p class="adm-contagem"><?= count($retirada) ?> <?= count($retirada) === 1 ? 'pessoa' : 'pessoas' ?>.</p>
        <div class="adm-rolagem">
            <table class="adm-tabela">
                <thead>
                    <tr><th>Nome</th><th>CPF</th><th>Inscrição</th><th>Camiseta da inscrição</th><th>Itens da loja</th><th>Pedidos</th></tr>
                </thead>
                <tbody>
                <?php foreach ($retirada as $l): ?>
                    <tr>
                        <td><?= e($l['nome']) ?></td>
                        <td><?= e(cpf_formatado($l['cpf'])) ?></td>
                        <td><?= $l['inscricao'] !== '' ? '<code>' . e($l['inscricao']) . '</code>' : '' ?></td>
                        <td><?= e($l['camiseta']) ?></td>
                        <td><?= e($l['itens']) ?></td>
                        <td><?= e($l['pedidos']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/_rodape.php'; ?>
