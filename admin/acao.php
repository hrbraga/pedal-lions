<?php
/**
 * Ações sobre uma inscrição: confirmar pagamento (com a forma), corrigir a forma, reabrir (voltar a pendente), cancelar, excluir,
 * enviar de novo o e-mail de pagamento confirmado ou consultar agora o Pix no Sicoob.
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

/**
 * Depois de aplicar o que o Sicoob disse: texto a acrescentar à mensagem se a inscrição ficou ligada a uma cobrança
 * ou ganhou alerta novo ('' se nada mudou). $st é a consulta da inscrição por id.
 */
function aviso_pix(PDOStatement $st, int $id, array $antes): string
{
    $st->execute([':id' => $id]);
    $depois = $st->fetch() ?: [];
    $aviso = '';
    if ((string) ($depois['pagamento_txid'] ?? '') !== '' && (string) $antes['pagamento_txid'] === '') {
        $aviso .= ' Pix do Sicoob já pago, ligado à inscrição.';
    }
    if ((string) ($depois['pagamento_alerta'] ?? '') !== (string) $antes['pagamento_alerta'] && (string) ($depois['pagamento_alerta'] ?? '') !== '') {
        $aviso .= ' Atenção: ' . $depois['pagamento_alerta'] . '.';
    }
    return $aviso;
}

$id   = (int) ($_POST['id'] ?? 0);
$acao = post_txt('acao');

try {
    $pdo = db();
    $st = $pdo->prepare('SELECT id, codigo, nome, email, cpf, categoria, status, pago_em, email_pago_em, expira_em, pagamento_mp_id, pagamento_txid, pagamento_forma, pagamento_alerta FROM inscricoes WHERE id = :id');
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
            // Pagou por fora: o Pix do site deixa de valer. Se a cobrança já tinha sido paga, ela é aplicada
            // (marcada como "Pix Sicoob" ela é ligada à inscrição; com outra forma vira alerta de duplicidade).
            pagamento_cancelar_pix_pendentes($pdo, sicoob_config(), $id, '', vagas_por_modalidade(evento()), email_site_base($_SERVER), email_config());
            $aviso_pix = aviso_pix($st, $id, $insc);
            // Avisa o atleta por e-mail uma vez só (reconfirmar depois de voltar a pendente não reenvia)
            if (!empty($insc['email_pago_em'])) {
                flash('ok', 'Pagamento confirmado: ' . $insc['nome'] . '. O e-mail de confirmação já tinha sido enviado.' . $aviso_pix);
                break;
            }
            $erro = email_pago_enviar($pdo, $id, email_site_base($_SERVER), email_config());
            if ($erro === null) {
                flash('ok', 'Pagamento confirmado: ' . $insc['nome'] . '. E-mail enviado para ' . $insc['email'] . '.' . $aviso_pix);
            } else {
                flash('erro', 'Pagamento confirmado: ' . $insc['nome'] . '. O e-mail não foi enviado (' . email_motivo_curto($erro) . '). Use "Reenviar e-mail de confirmação" na inscrição.' . $aviso_pix);
            }
            break;

        case 'forma':
            // Corrige a forma de uma inscrição paga pelo painel (a paga pelo site já tem a forma: Pix Sicoob ou Mercado Pago)
            $forma = post_txt('forma');
            if ($insc['status'] !== 'pago' || (string) $insc['pagamento_mp_id'] !== '' || (string) $insc['pagamento_txid'] !== '') {
                flash('erro', 'Só dá para escolher a forma de uma inscrição paga confirmada pelo painel.');
                break;
            }
            // Forma antiga (Pix Mercado Pago) só vale se já era a desta inscrição: salvar de novo não muda nada
            if (!isset(PAGAMENTO_FORMAS[$forma]) && !($forma !== '' && $forma === (string) $insc['pagamento_forma'])) {
                flash('erro', 'Escolha a forma de pagamento.');
                break;
            }
            $pdo->prepare('UPDATE inscricoes SET pagamento_forma = :f WHERE id = :id')->execute([':f' => $forma, ':id' => $id]);
            $aviso = '';
            if ($forma === 'pix_sicoob' && ($cfg_sic = sicoob_config())) {
                // Marcada como Pix Sicoob: procura agora a cobrança paga para ligar à inscrição
                pagamento_consultar($pdo, $cfg_sic, ['pagamento_forma' => $forma] + $insc, vagas_por_modalidade(evento()), email_site_base($_SERVER), email_config());
                $aviso = aviso_pix($st, $id, $insc);
            }
            flash('ok', 'Forma de pagamento: ' . pagamento_forma_rotulo(null, null, $forma) . '.' . $aviso);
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
            pagamento_cancelar_pix_pendentes($pdo, sicoob_config(), $id, '', vagas_por_modalidade(evento()), email_site_base($_SERVER), email_config()); // inscrição cancelada não recebe mais pelo Pix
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

        case 'consultar_pix':
            // Consulta o Sicoob agora (Pix pago com a página fechada, antes do cron passar). Vale para pendente, expirada
            // e paga com cobrança que sobrou; cada cobrança continua com o limite de uma consulta a cada 10 s.
            $cfg_sic = sicoob_config();
            if (!$cfg_sic) {
                flash('erro', 'Pagamento online não configurado (config/sicoob.php).');
                break;
            }
            $resumo = null;
            $consultadas = pagamento_consultar($pdo, $cfg_sic, $insc, vagas_por_modalidade(evento()), email_site_base($_SERVER), email_config(), $resumo);
            $st->execute([':id' => $id]);
            $depois = $st->fetch();
            if ((string) $depois['pagamento_alerta'] !== (string) $insc['pagamento_alerta'] && (string) $depois['pagamento_alerta'] !== '') {
                flash('erro', 'Conferido no Sicoob: ' . $depois['pagamento_alerta'] . '.');
            } elseif ($depois['status'] !== $insc['status'] || (string) $depois['pagamento_txid'] !== (string) $insc['pagamento_txid']) {
                flash('ok', 'Conferido no Sicoob: pagamento encontrado e aplicado.');
            } elseif ($consultadas === 0 && $resumo['falhas'] > 0) {
                flash('erro', 'Não foi possível consultar o Sicoob agora. Tente de novo em instantes.');
            } elseif ($consultadas === 0 && $resumo['recentes'] > 0) {
                flash('erro', 'O Pix desta inscrição foi consultado há menos de 10 s — aguarde e tente de novo.');
            } elseif ($consultadas === 0) {
                flash('ok', 'Esta inscrição não tem Pix do Sicoob aguardando confirmação.');
            } else {
                flash('ok', 'Conferido no Sicoob: nenhum Pix pago.');
            }
            break;

        default:
            flash('erro', 'Ação inválida.');
    }
} catch (Throwable $e) {
    // Banco fora do ar ou trava de vagas ocupada (RuntimeException da confirmação do Pix): mensagem amigável, sem página de erro
    error_log('Pedal Solidário – erro na ação do painel: ' . $e->getMessage());
    flash('erro', 'Não foi possível concluir a ação agora. Tente de novo em instantes.' . (banco_debug() ? ' ' . $e->getMessage() : ''));
}

header('Location: ' . $voltar);
exit;
