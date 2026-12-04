<?php
/**
 * "Tentar de novo" do modal: gera o Pix de um pedido pendente quando o Sicoob falhou na hora do pedido.
 * POST c=CODIGO → {"ok": true, "pix": {"copia_cola","qr_base64","expira_em"}} ou {"ok": false, "erro": "..."}.
 */
require_once __DIR__ . '/includes/funcoes.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/pedidos.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$responder = function (int $http, array $dados) {
    http_response_code($http);
    echo json_encode($dados);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $responder(405, ['ok' => false, 'erro' => 'Use POST.']);
}
$cfg = sicoob_config();
if (!$cfg) {
    $responder(503, ['ok' => false, 'erro' => 'Pagamento online indisponível.']);
}
$codigo = strtoupper(trim((string) ($_POST['c'] ?? '')));

try {
    $pdo = db();
    $ped = pedido_por_codigo($pdo, $codigo);
    if (!$ped) {
        $responder(404, ['ok' => false, 'erro' => 'Pedido não encontrado.']);
    }
    $erro = pedido_gerar_pix($pdo, $cfg, (int) $ped['id']);
    $pix  = $erro === null ? pedido_pix_atual($pdo, (int) $ped['id']) : null;
} catch (Throwable $e) {
    error_log('Pedal Solidário – gerar Pix do pedido: ' . $e->getMessage());
    $responder(500, ['ok' => false, 'erro' => 'Não foi possível gerar o Pix agora.']);
}

if ($pix === null) {
    $responder(200, ['ok' => false, 'erro' => 'Não foi possível gerar o Pix agora. Tente de novo em instantes.']);
}
$pix['expira_em'] = date('c', strtotime((string) $pix['expira_em']));
$responder(200, ['ok' => true, 'pix' => $pix]);
