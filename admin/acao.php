<?php
/**
 * Ações sobre uma inscrição: confirmar pagamento (com a forma), corrigir a forma, reabrir (voltar a pendente), cancelar, excluir ou
 * enviar de novo o e-mail de pagamento confirmado.
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/email_pagamento.php';
require_once __DIR__ . '/../includes/pagamento.php';
admin_exigir('inscritos');

$voltar = destino_seguro((string) ($_POST['voltar'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: painel.php');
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
    $st = $pdo->prepare('SELECT id, codigo, nome, email, cpf, categoria, status, pago_em, email_pago_em, expira_em, pagamento_mp_id, pagamento_forma FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $id]);
    $insc = $st->fetch();

    if (!$insc) {
        flash('erro', 'Inscrição não encontrada.');
        header('Location: painel.php');
        exit;
    }

    switch ($acao) {
        case 'pago':
            $forma = post_txt('forma');
            if (!isset(PAGAMENTO_FORMAS[$forma])) {
                flash('erro', 'Escolha a forma de pagamento.');
                break;
            }
            // Expirada que pagou por fora: só volta se ainda houver vaga e o CPF não tiver outra inscrição ativa
            $trava = false;
            if ($insc['status'] === 'expirado') {
                $mod = modalidade_da_categoria((string) $insc['categoria']);
                $trava = travar_vagas($pdo);
                $motivo = !$trava ? 'Muitas operações ao mesmo tempo. Tente novamente em instantes.'
                    : (!pagamento_tem_vaga($pdo, vagas_por_modalidade(evento())[$mod], $mod) ? 'Não há vaga na ' . ($mod === 'corrida' ? 'corrida' : 'bike') . ' para confirmar esta inscrição.'
                    : (pagamento_cpf_ativo($pdo, (string) $insc['cpf'], $id) ? 'Este CPF já tem outra inscrição ativa.' : null));
                if ($motivo !== null) {
                    liberar_trava_vagas($pdo, $trava);
                    flash('erro', $motivo);
                    break;
                }
            }
            $pdo->prepare("UPDATE inscricoes SET status = 'pago', pago_em = COALESCE(pago_em, NOW()), pagamento_forma = :f WHERE id = :id")->execute([':f' => $forma, ':id' => $id]);
            liberar_trava_vagas($pdo, $trava);
            $aviso_mp = pagamento_aviso_pix_mp($pdo, $id, $forma);
            pagamento_cancelar_pix_pendentes($pdo, mp_config(), $id); // pagou por fora: o Pix do site deixa de valer
            // Avisa o atleta por e-mail uma vez só (reconfirmar depois de voltar a pendente não reenvia)
            if (!empty($insc['email_pago_em'])) {
                flash('ok', 'Pagamento confirmado: ' . $insc['nome'] . '. O e-mail de confirmação já tinha sido enviado.' . $aviso_mp);
                break;
            }
            $erro = email_pago_enviar($pdo, $id, email_site_base($_SERVER), email_config());
            if ($erro === null) {
                flash('ok', 'Pagamento confirmado: ' . $insc['nome'] . '. E-mail enviado para ' . $insc['email'] . '.' . $aviso_mp);
            } else {
                flash('erro', 'Pagamento confirmado: ' . $insc['nome'] . '. O e-mail não foi enviado (' . email_motivo_curto($erro) . '). Use "Reenviar e-mail de confirmação" na inscrição.' . $aviso_mp);
            }
            break;

        case 'forma':
            // Corrige a forma de uma inscrição paga pelo painel (a paga pelo site já tem a forma do Mercado Pago)
            $forma = post_txt('forma');
            if ($insc['status'] !== 'pago' || (string) $insc['pagamento_mp_id'] !== '') {
                flash('erro', 'Só dá para escolher a forma de uma inscrição paga confirmada pelo painel.');
                break;
            }
            if (!isset(PAGAMENTO_FORMAS[$forma])) {
                flash('erro', 'Escolha a forma de pagamento.');
                break;
            }
            $pdo->prepare('UPDATE inscricoes SET pagamento_forma = :f WHERE id = :id')->execute([':f' => $forma, ':id' => $id]);
            flash('ok', 'Forma de pagamento: ' . PAGAMENTO_FORMAS[$forma] . '.' . pagamento_aviso_pix_mp($pdo, $id, $forma));
            break;

        case 'email_pago':
            if ($insc['status'] !== 'pago') {
                flash('erro', 'Só inscrições pagas recebem o e-mail de confirmação.');
                break;
            }
            $erro = email_pago_enviar($pdo, $id, email_site_base($_SERVER), email_config());
            if ($erro === null) {
                flash('ok', 'E-mail de confirmação enviado para ' . $insc['email'] . '.');
            } else {
                flash('erro', 'O e-mail não foi enviado (' . email_motivo_curto($erro) . ').');
            }
            break;

        case 'pendente':
            // Pendente feita à mão no painel não expira (expira_em = NULL)
            $pdo->prepare("UPDATE inscricoes SET status = 'pendente', pago_em = NULL, expira_em = NULL, pagamento_forma = NULL WHERE id = :id")->execute([':id' => $id]);
            flash('ok', 'Inscrição de ' . $insc['nome'] . ' voltou para pendente.');
            break;

        case 'cancelado':
            $pdo->prepare("UPDATE inscricoes SET status = 'cancelado' WHERE id = :id")->execute([':id' => $id]);
            pagamento_cancelar_pix_pendentes($pdo, mp_config(), $id); // inscrição cancelada não recebe mais pelo Pix
            flash('ok', 'Inscrição de ' . $insc['nome'] . ' cancelada.');
            break;

        case 'excluir':
            // Já paga (mesmo cancelada depois): o valor está no financeiro; excluir apagaria o dinheiro dos livros
            if (!empty($insc['pago_em'])) {
                flash('erro', 'Inscrição já paga não pode ser excluída (o valor está no financeiro). Use Cancelar.');
                break;
            }
            // Pix ainda pagável ou pagamento registrado: excluir faria o dinheiro chegar sem dono
            if ($motivo = pagamento_motivo_nao_excluir($pdo, $insc)) {
                flash('erro', $motivo);
                break;
            }
            $pdo->prepare('DELETE FROM inscricoes WHERE id = :id')->execute([':id' => $id]);
            flash('ok', 'Inscrição de ' . $insc['nome'] . ' excluída definitivamente.');
            header('Location: painel.php');
            exit;

        case 'conferir_mp':
            // Consulta o Mercado Pago agora (aviso perdido, Pix pago com a página fechada)
            $cfg_mp = mp_config();
            if (!$cfg_mp) {
                flash('erro', 'Pagamento online não configurado (config/mercadopago.php).');
                break;
            }
            $pdo->prepare('UPDATE pagamentos SET consultado_em = NULL WHERE inscricao_id = :id')->execute([':id' => $id]);
            pagamento_consultar($pdo, $cfg_mp, $insc, vagas_por_modalidade(evento()), email_site_base($_SERVER), email_config());
            $st->execute([':id' => $id]);
            $depois = $st->fetch();
            $mudou = $depois['status'] !== $insc['status'] || (string) $depois['pagamento_mp_id'] !== (string) $insc['pagamento_mp_id'];
            flash('ok', !$mudou ? 'Conferido no Mercado Pago: nenhum pagamento aprovado.' : 'Conferido no Mercado Pago: pagamento encontrado e aplicado.');
            break;

        default:
            flash('erro', 'Ação inválida.');
    }
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro na ação do painel: ' . $e->getMessage());
    flash('erro', 'Não foi possível concluir a ação.' . (banco_debug() ? ' ' . $e->getMessage() : ''));
}

header('Location: ' . $voltar);
exit;
