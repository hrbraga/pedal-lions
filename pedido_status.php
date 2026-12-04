<?php
/**
 * Situação de um pedido da loja, perguntada pelo modal de pagamento a cada poucos segundos.
 * Responde só o status. Enquanto está pendente, pergunta ao Sicoob se o Pix foi pago (no máximo a cada 10 s por cobrança).
 */
require_once __DIR__ . '/includes/funcoes.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/pedidos.php';
require_once __DIR__ . '/includes/email_pagamento.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$codigo = strtoupper(trim((string) ($_GET['c'] ?? '')));
$ped    = null;
try {
    $pdo = db();
    $ped = pedido_por_codigo($pdo, $codigo);
    $cfg = sicoob_config();
    if ($ped && $cfg && $ped['status'] === 'pendente') {
        try {
            pedido_consultar($pdo, $cfg, $ped, email_site_base($_SERVER), email_config());
            $ped = pedido_por_codigo($pdo, $codigo);
        } catch (Throwable $e) {
            error_log('Pedal Solidário – consulta de pagamento do pedido: ' . $e->getMessage());
        }
    }
} catch (PDOException $e) {
    error_log('Pedal Solidário – status do pedido: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['status' => null]);
    exit;
}

if (!$ped) {
    http_response_code(404);
    echo json_encode(['status' => null]);
    exit;
}
echo json_encode(['status' => $ped['status']]);
