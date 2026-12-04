<?php
/**
 * Ações sobre um pedido da loja: confirmar pagamento à mão (com a forma), cancelar, excluir, consultar agora o Pix no
 * Sicoob e enviar de novo o e-mail de pedido pago. A lógica está em includes/pedidos.php (testada em
 * tests/pedidos_painel_test.php).
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/email_pagamento.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/pedidos.php';
admin_exigir('pedidos');

/** Só volta para a lista ou o detalhe de pedidos (nada de endereço de fora). */
function pedido_voltar_seguro(string $destino): string
{
    return preg_match('/^pedidos?[.]php([?][A-Za-z0-9_=&%.+-]*)?$/', $destino) ? $destino : 'pedidos.php';
}

$voltar = pedido_voltar_seguro((string) ($_POST['voltar'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: pedidos.php');
    exit;
}
if (!csrf_valido(post_txt('csrf'))) {
    flash('erro', 'Sessão expirada. Tente novamente.');
    header('Location: ' . $voltar);
    exit;
}

$id   = (int) ($_POST['id'] ?? 0);
$acao = post_txt('acao');

try {
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE id = :id');
    $st->execute([':id' => $id]);
    $ped = $st->fetch();

    if (!$ped) {
        flash('erro', 'Pedido não encontrado.');
        header('Location: pedidos.php');
        exit;
    }
    $site = email_site_base($_SERVER);
    $cfg_email = email_config();

    switch ($acao) {
        case 'pago':
            $erro = pedido_pagar_manual($pdo, $id, post_txt('forma'), $site, $cfg_email, sicoob_config());
            if ($erro !== null) {
                flash('erro', $erro);
                break;
            }
            $st->execute([':id' => $id]);
            $depois = $st->fetch() ?: [];
            $aviso = '';
            if ((string) ($depois['pagamento_alerta'] ?? '') !== (string) $ped['pagamento_alerta'] && (string) ($depois['pagamento_alerta'] ?? '') !== '') {
                $aviso = ' Atenção: ' . $depois['pagamento_alerta'] . '.';
            }
            // Avisa o comprador uma vez só (reconfirmar depois de cancelar não reenvia)
            if (!empty($ped['email_pago_em'])) {
                flash('ok', 'Pagamento confirmado: pedido ' . $ped['codigo'] . '. O e-mail de confirmação já tinha sido enviado.' . $aviso);
                break;
            }
            $erro = email_pedido_pago_enviar($pdo, $id, $site, $cfg_email);
            if ($erro === null) {
                flash('ok', 'Pagamento confirmado: pedido ' . $ped['codigo'] . '. E-mail enviado para ' . $ped['email'] . '.' . $aviso);
            } else {
                flash('erro', 'Pagamento confirmado: pedido ' . $ped['codigo'] . '. O e-mail não foi enviado (' . email_motivo_curto($erro) . '). Use "Reenviar e-mail de confirmação" no pedido.' . $aviso);
            }
            break;

        case 'email_pago':
            if ($ped['status'] !== 'pago') {
                flash('erro', 'Só pedidos pagos recebem o e-mail de confirmação.');
                break;
            }
            $erro = email_pedido_pago_enviar($pdo, $id, $site, $cfg_email);
            if ($erro === null) {
                flash('ok', 'E-mail de confirmação enviado para ' . $ped['email'] . '.');
            } else {
                flash('erro', 'O e-mail não foi enviado (' . email_motivo_curto($erro) . ').');
            }
            break;

        case 'cancelado':
            $erro = pedido_cancelar($pdo, $id, $site, $cfg_email, sicoob_config());
            if ($erro !== null) {
                flash('erro', $erro);
            } else {
                $st->execute([':id' => $id]);
                $depois = $st->fetch() ?: [];
                $aviso = '';
                if ((string) ($depois['pagamento_alerta'] ?? '') !== (string) $ped['pagamento_alerta'] && (string) ($depois['pagamento_alerta'] ?? '') !== '') {
                    $aviso = ' Atenção: ' . $depois['pagamento_alerta'] . '.';
                }
                if ($ped['status'] === 'pago') {
                    flash('ok', 'Pedido ' . $ped['codigo'] . ' cancelado. Se o comprador já pagou, devolva o valor pelo app do banco.' . $aviso);
                } else {
                    flash('ok', 'Pedido ' . $ped['codigo'] . ' cancelado.' . $aviso);
                }
            }
            break;

        case 'excluir':
            $erro = pedido_excluir($pdo, $id);
            if ($erro !== null) {
                flash('erro', $erro);
                break;
            }
            flash('ok', 'Pedido ' . $ped['codigo'] . ' excluído definitivamente.');
            header('Location: pedidos.php');
            exit;

        case 'consultar_pix':
            // Consulta o Sicoob agora (Pix pago com a página fechada, antes da tarefa agendada passar); cada cobrança
            // continua com o limite de uma consulta a cada 10 s.
            $cfg_sic = sicoob_config();
            if (!$cfg_sic) {
                flash('erro', 'Pagamento online não configurado (config/sicoob.php).');
                break;
            }
            $resumo = null;
            $consultadas = pedido_consultar($pdo, $cfg_sic, $ped, $site, $cfg_email, $resumo);
            $st->execute([':id' => $id]);
            $depois = $st->fetch();
            if ((string) $depois['pagamento_alerta'] !== (string) $ped['pagamento_alerta'] && (string) $depois['pagamento_alerta'] !== '') {
                flash('erro', 'Conferido no Sicoob: ' . $depois['pagamento_alerta'] . '.');
            } elseif ($depois['status'] !== $ped['status'] || (string) $depois['pagamento_txid'] !== (string) $ped['pagamento_txid']) {
                flash('ok', 'Conferido no Sicoob: pagamento encontrado e aplicado.');
            } elseif ($consultadas === 0 && $resumo['falhas'] > 0) {
                flash('erro', 'Não foi possível consultar o Sicoob agora. Tente de novo em instantes.');
            } elseif ($consultadas === 0 && $resumo['recentes'] > 0) {
                flash('erro', 'O Pix deste pedido foi consultado há menos de 10 s — aguarde e tente de novo.');
            } elseif ($consultadas === 0) {
                flash('ok', 'Este pedido não tem Pix do Sicoob aguardando confirmação.');
            } else {
                flash('ok', 'Conferido no Sicoob: nenhum Pix pago.');
            }
            break;

        default:
            flash('erro', 'Ação inválida.');
    }
} catch (Throwable $e) {
    error_log('Pedal Solidário – erro na ação do pedido: ' . $e->getMessage());
    flash('erro', 'Não foi possível concluir a ação agora. Tente de novo em instantes.' . (banco_debug() ? ' ' . $e->getMessage() : ''));
}

header('Location: ' . $voltar);
exit;
