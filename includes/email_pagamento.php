<?php
/**
 * E-mail "Pagamento confirmado" para o atleta: montagem da mensagem (sem banco nem rede,
 * testada em tests/email_pagamento_test.php).
 */
require_once __DIR__ . '/funcoes.php';

/**
 * Mensagem de pagamento confirmado.
 * $insc: linha de inscricoes; $ev: evento(); $site: endereço do site sem barra no fim.
 * Retorna ['assunto' => ..., 'texto' => ..., 'html' => ...].
 */
function email_pago_mensagem(array $insc, array $ev, string $site): array
{
    $nome     = trim((string) ($insc['nome'] ?? ''));
    $saudacao = 'Olá, Atleta ' . preg_replace('/\s+/u', ' ', $nome) . '!';
    $logo     = is_file(__DIR__ . '/../assets/img/logo.png') ? realpath(__DIR__ . '/../assets/img/logo.png') : null;
    $org      = (string) ($ev['organizador'] ?? 'Lions Clube de Cornélio Procópio');

    $categoria = (string) ($insc['categoria'] ?? '');
    foreach ($ev['categorias'] ?? [] as $c) {
        if (($c['slug'] ?? null) === $categoria) {
            $categoria = (string) $c['nome'];
            break;
        }
    }

    $camiseta = null;
    if (!empty($insc['camiseta_tamanho'])) {
        $modelo = (string) ($insc['camiseta_modelo'] ?? '');
        foreach (camiseta_modelos($ev['camiseta'] ?? []) as $m) {
            if ($m['slug'] === $modelo) {
                $modelo = $m['nome'];
                break;
            }
        }
        $camiseta = ($modelo !== '' ? $modelo . ', ' : '') . 'tamanho ' . $insc['camiseta_tamanho'];
    }

    // Só as largadas da programação (os horários que interessam a quem pedala)
    $largadas = [];
    foreach ($ev['programacao'] ?? [] as $p) {
        if (stripos((string) ($p['titulo'] ?? ''), 'largada') !== false) {
            $largadas[] = trim(($p['hora'] ?? '') . ' – ' . $p['titulo']);
        }
    }

    $dados = [['Código da inscrição', (string) ($insc['codigo'] ?? '')], ['Categoria', $categoria]];
    if ($camiseta !== null) {
        $dados[] = ['Camiseta', $camiseta];
    }
    $dados[] = ['Valor pago', moeda((float) ($insc['valor_total'] ?? 0))];

    $evento = [['Data', (string) ($ev['data_extenso'] ?? '')], ['Local da largada', (string) ($ev['local_largada'] ?? '')]];
    if ($largadas) {
        $evento[] = ['Horários das largadas', implode("\n", $largadas)];
    }

    $regulamento = $site . '/regulamento.php';
    $programacao = $site . '/programacao.php';
    $avatar      = $site . '/avatar.php';
    $grupo       = trim((string) ($ev['contato']['grupo_whatsapp'] ?? ''));
    $whatsapp    = trim((string) ($ev['contato']['whatsapp'] ?? ''));
    $nome_evento = (string) ($ev['nome'] ?? '2º Pedal Solidário');

    // ---------- Texto puro ----------
    $t   = [];
    $t[] = $saudacao;
    $t[] = '';
    $t[] = 'O pagamento da sua inscrição no ' . $nome_evento . ' foi confirmado. Obrigado por participar com a gente!';
    $t[] = '';
    foreach ($dados as [$r, $v]) {
        $t[] = $r . ': ' . $v;
    }
    $t[] = '';
    $t[] = 'O EVENTO';
    foreach ($evento as [$r, $v]) {
        $t[] = strpos($v, "\n") !== false ? $r . ":\n  " . str_replace("\n", "\n  ", $v) : $r . ': ' . $v;
    }
    $t[] = '';
    if ($grupo !== '') {
        $t[] = 'Para entrar no grupo do WhatsApp dos participantes, acesse: ' . $grupo;
    }
    $t[] = 'Para fazer seu avatar do evento, acesse: ' . $avatar;
    $t[] = 'Para ver a programação completa, acesse: ' . $programacao;
    $t[] = 'Para ler o regulamento, acesse: ' . $regulamento;
    if ($whatsapp !== '') {
        $t[] = 'Dúvidas: WhatsApp ' . $whatsapp;
    }
    $t[] = '';
    $t[] = 'Até lá!';
    $t[] = $org;

    // ---------- HTML ----------
    $linhas = function (array $pares): string {
        $h = '';
        foreach ($pares as [$r, $v]) {
            $h .= '<tr><td style="padding:6px 12px 6px 0;color:#55627D;vertical-align:top;white-space:nowrap">' . e($r) . '</td>'
                . '<td style="padding:6px 0;color:#142038;font-weight:bold">' . nl2br(e($v), false) . '</td></tr>';
        }
        return $h;
    };
    // Botão que funciona nos programas de e-mail (tabela com fundo colorido; o link ocupa o botão todo)
    $botao = function (string $url, string $rotulo, string $cor, string $tinta = '#FFFFFF'): string {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px"><tr>'
            . '<td align="center" bgcolor="' . $cor . '" style="background:' . $cor . ';border-radius:6px">'
            . '<a href="' . e($url) . '" target="_blank" style="display:block;padding:13px 16px;color:' . $tinta . ';font-weight:bold;font-size:16px;text-decoration:none">'
            . e($rotulo) . '</a></td></tr></table>';
    };

    $h  = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e('Pagamento confirmado') . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F3F5FA;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F5FA"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#FFFFFF;border-radius:8px;overflow:hidden">'
        . '<tr><td style="background:#0A1E4D;padding:16px 24px">'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . ($logo !== null ? '<td style="padding-right:14px;vertical-align:middle"><img src="cid:logo-lions" alt="Lions Clube" width="60" height="57" style="display:block;border:0"></td>' : '')
        . '<td style="vertical-align:middle;color:#FFFFFF;font-size:20px;font-weight:bold">' . e($nome_evento)
        . '<div style="color:#F5B800;font-size:15px;margin-top:4px">Pagamento confirmado</div></td></tr></table></td></tr>'
        . '<tr><td style="padding:24px;color:#142038">'
        . '<p style="margin:0 0 12px">' . e($saudacao) . '</p>'
        . '<p style="margin:0 0 20px">O pagamento da sua inscrição no ' . e($nome_evento) . ' foi confirmado. Obrigado por participar com a gente!</p>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px">' . $linhas($dados) . '</table>'
        . '<h2 style="font-size:17px;color:#0A1E4D;margin:0 0 8px;border-top:1px solid #D9DFEC;padding-top:16px">O evento</h2>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px">' . $linhas($evento) . '</table>'
        . ($grupo !== '' ? $botao($grupo, 'Clique aqui para entrar no grupo do WhatsApp', '#1B7A3E') : '')
        . $botao($avatar, 'Clique aqui para fazer seu avatar', '#F5B800', '#0A1E4D')
        . $botao($programacao, 'Clique aqui para ver a programação completa', '#0A1E4D')
        . $botao($regulamento, 'Clique aqui para ler o regulamento', '#0A1E4D')
        . ($whatsapp !== '' ? '<p style="margin:16px 0 6px;color:#55627D">Dúvidas: WhatsApp ' . e($whatsapp) . '</p>' : '')
        . '<p style="margin:20px 0 0">Até lá!<br><strong>' . e($org) . '</strong></p>'
        . '</td></tr></table></td></tr></table></body></html>';

    return ['assunto' => 'Pagamento confirmado – ' . $nome_evento, 'texto' => implode("\n", $t) . "\n", 'html' => $h,
            'imagens' => $logo !== null ? ['logo-lions' => $logo] : []];
}

/**
 * E-mail de instruções de pagamento, enviado ao concluir a inscrição (pagamento online ligado).
 * $insc: linha de inscricoes (usa nome, codigo, valor_total, expira_em); $pix: ['copia_cola','qr_base64','expira_em']
 * ou null (Pix não gerado: vai só o botão para a página de pagamento).
 * Retorna ['assunto','texto','html','imagens','imagens_dados'].
 */
function email_instrucoes_mensagem(array $insc, array $ev, string $site, ?array $pix): array
{
    $nome        = trim((string) ($insc['nome'] ?? ''));
    $saudacao    = 'Olá, Atleta ' . preg_replace('/\s+/u', ' ', $nome) . '!';
    $logo        = is_file(__DIR__ . '/../assets/img/logo.png') ? realpath(__DIR__ . '/../assets/img/logo.png') : null;
    $org         = (string) ($ev['organizador'] ?? 'Lions Clube de Cornélio Procópio');
    $nome_evento = (string) ($ev['nome'] ?? '2º Pedal Solidário');
    $prazo       = !empty($insc['expira_em']) ? date('d/m \à\s H\hi', strtotime((string) $insc['expira_em'])) : '';
    $total       = moeda((float) ($insc['valor_total'] ?? 0));
    $link        = $site . '/inscricao_recebida.php?c=' . rawurlencode((string) ($insc['codigo'] ?? '')) . '&pagar=1';
    $copia       = $pix !== null ? (string) ($pix['copia_cola'] ?? '') : '';
    $qr          = $pix !== null ? base64_decode((string) ($pix['qr_base64'] ?? ''), true) : false;
    $tem_qr      = $qr !== false && $qr !== '';
    $aviso_prazo = 'Depois do prazo, a inscrição expira e a vaga é liberada.';

    // ---------- Texto puro ----------
    $t   = [$saudacao, ''];
    $t[] = 'Recebemos sua inscrição no ' . $nome_evento . '. Para garantir a vaga, falta o pagamento.';
    $t[] = '';
    $t[] = 'Código da inscrição: ' . ($insc['codigo'] ?? '');
    $t[] = 'Total a pagar: ' . $total;
    if ($prazo !== '') {
        $t[] = 'Pague até: ' . $prazo;
    }
    $t[] = '';
    if ($copia !== '') {
        $t[] = 'PIX COPIA E COLA (abra o app do seu banco, escolha Pix copia e cola e cole o código):';
        $t[] = $copia;
        $t[] = '';
    }
    $t[] = 'Para ver o QR-Code e pagar com Pix, acesse: ' . $link;
    $t[] = '';
    $t[] = $aviso_prazo;
    $t[] = '';
    $t[] = $org;

    // ---------- HTML ----------
    $h  = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e('Pagamento da inscrição') . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F3F5FA;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F5FA"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#FFFFFF;border-radius:8px;overflow:hidden">'
        . '<tr><td style="background:#0A1E4D;padding:16px 24px">'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . ($logo !== null ? '<td style="padding-right:14px;vertical-align:middle"><img src="cid:logo-lions" alt="Lions Clube" width="60" height="57" style="display:block;border:0"></td>' : '')
        . '<td style="vertical-align:middle;color:#FFFFFF;font-size:20px;font-weight:bold">' . e($nome_evento)
        . '<div style="color:#F5B800;font-size:15px;margin-top:4px">Pagamento da inscrição</div></td></tr></table></td></tr>'
        . '<tr><td style="padding:24px;color:#142038">'
        . '<p style="margin:0 0 12px">' . e($saudacao) . '</p>'
        . '<p style="margin:0 0 16px">Recebemos sua inscrição no ' . e($nome_evento) . '. Para garantir a vaga, falta o pagamento.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;background:#F3F5FA;border-radius:6px"><tr><td style="padding:14px 16px">'
        . '<div style="color:#55627D;font-size:14px">Total a pagar</div><div style="color:#0A1E4D;font-size:26px;font-weight:bold">' . e($total) . '</div>'
        . ($prazo !== '' ? '<div style="margin-top:4px">Pague até <strong>' . e($prazo) . '</strong></div>' : '')
        . '<div style="color:#55627D;font-size:14px;margin-top:4px">Inscrição ' . e((string) ($insc['codigo'] ?? '')) . '</div>'
        . '</td></tr></table>'
        . ($tem_qr ? '<p style="margin:0 0 8px;text-align:center;font-weight:bold;color:#0A1E4D">Pague com Pix</p>'
            . '<p style="margin:0 0 12px;text-align:center"><img src="cid:qr-pix" alt="QR-Code do Pix" width="200" height="200" style="border:1px solid #D9DFEC;border-radius:6px"></p>' : '')
        . ($copia !== '' ? '<p style="margin:0 0 6px;color:#55627D;font-size:14px">Pix copia e cola (abra o app do banco, escolha Pix copia e cola e cole o código):</p>'
            . '<p style="margin:0 0 18px;padding:10px 12px;background:#F3F5FA;border:1px solid #D9DFEC;border-radius:6px;font-family:Consolas,Menlo,monospace;font-size:13px;word-break:break-all">' . e($copia) . '</p>' : '')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px"><tr>'
        . '<td align="center" bgcolor="#F5B800" style="background:#F5B800;border-radius:6px">'
        . '<a href="' . e($link) . '" target="_blank" style="display:block;padding:13px 16px;color:#0A1E4D;font-weight:bold;font-size:16px;text-decoration:none">'
        . e('Clique aqui para pagar com Pix') . '</a></td></tr></table>'
        . '<p style="margin:16px 0 0;color:#55627D;font-size:14px">' . e($aviso_prazo) . ' A confirmação chega por e-mail assim que o Pix for pago.</p>'
        . '<p style="margin:20px 0 0"><strong>' . e($org) . '</strong></p>'
        . '</td></tr></table></td></tr></table></body></html>';

    return [
        'assunto'       => 'Pague sua inscrição' . ($prazo !== '' ? ' até ' . $prazo : '') . ' – ' . $nome_evento,
        'texto'         => implode("\n", $t) . "\n",
        'html'          => $h,
        'imagens'       => $logo !== null ? ['logo-lions' => $logo] : [],
        'imagens_dados' => $tem_qr ? ['qr-pix' => ['dados' => $qr, 'tipo' => 'image/png']] : [],
    ];
}

/* ---------- E-mails dos pedidos da loja ---------- */

/** Linhas dos itens do pedido para o e-mail: [['1 × Manga curta (M)', 'R$ 130,00'], ...]. */
function email_pedido_itens(array $ped): array
{
    $linhas = [];
    foreach ($ped['itens'] ?? [] as $i) {
        $tam = (string) ($i['tamanho'] ?? '');
        $qtd = (int) ($i['qtd'] ?? 0);
        $linhas[] = [$qtd . ' × ' . trim((string) ($i['nome'] ?? '')) . ($tam !== '' ? ' (' . $tam . ')' : ''),
                     moeda($qtd * (float) ($i['valor_unit'] ?? 0))];
    }
    return $linhas;
}

/** Onde retirar os itens do pedido: junto com o kit, se o CPF tem inscrição paga ou pendente; senão na retirada de kits. */
function email_pedido_retirada(array $ped): string
{
    return !empty($ped['inscricao_id']) && in_array($ped['inscricao_status'] ?? '', ['pago', 'pendente'], true)
        ? 'Retire seus itens junto com o kit da sua inscrição.'
        : 'Retire seus itens no dia e local da retirada de kits, com documento e o código do pedido.';
}

/** Moldura HTML dos e-mails do pedido (faixa azul com o logo e o título; $corpo já em HTML). */
function email_pedido_moldura(string $nome_evento, string $faixa, ?string $logo, string $corpo): string
{
    return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($faixa) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F3F5FA;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F5FA"><tr><td align="center" style="padding:24px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#FFFFFF;border-radius:8px;overflow:hidden">'
        . '<tr><td style="background:#0A1E4D;padding:16px 24px">'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . ($logo !== null ? '<td style="padding-right:14px;vertical-align:middle"><img src="cid:logo-lions" alt="Lions Clube" width="60" height="57" style="display:block;border:0"></td>' : '')
        . '<td style="vertical-align:middle;color:#FFFFFF;font-size:20px;font-weight:bold">' . e($nome_evento)
        . '<div style="color:#F5B800;font-size:15px;margin-top:4px">' . e($faixa) . '</div></td></tr></table></td></tr>'
        . '<tr><td style="padding:24px;color:#142038">' . $corpo . '</td></tr></table></td></tr></table></body></html>';
}

/** Tabela HTML dos itens do pedido e do total. */
function email_pedido_itens_html(array $itens, string $total): string
{
    $h = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px">';
    foreach ($itens as [$desc, $valor]) {
        $h .= '<tr><td style="padding:6px 12px 6px 0;color:#142038">' . e($desc) . '</td>'
            . '<td align="right" style="padding:6px 0;color:#142038;white-space:nowrap">' . e($valor) . '</td></tr>';
    }
    return $h . '<tr><td style="padding:8px 12px 6px 0;border-top:1px solid #D9DFEC;font-weight:bold;color:#0A1E4D">Total</td>'
        . '<td align="right" style="padding:8px 0 6px;border-top:1px solid #D9DFEC;font-weight:bold;color:#0A1E4D;white-space:nowrap">' . e($total) . '</td></tr></table>';
}

/**
 * Mensagem de pedido da loja pago. $ped: linha de pedidos com 'itens' (linhas de pedido_itens); $ev: evento().
 * Retorna ['assunto','texto','html','imagens'].
 */
function email_pedido_pago_mensagem(array $ped, array $ev, string $site): array
{
    $nome        = preg_replace('/\s+/u', ' ', trim((string) ($ped['nome'] ?? '')));
    $saudacao    = 'Olá, ' . $nome . '!';
    $logo        = is_file(__DIR__ . '/../assets/img/logo.png') ? realpath(__DIR__ . '/../assets/img/logo.png') : null;
    $org         = (string) ($ev['organizador'] ?? 'Lions Clube de Cornélio Procópio');
    $nome_evento = (string) ($ev['nome'] ?? '2º Pedal Solidário');
    $codigo      = (string) ($ped['codigo'] ?? '');
    $itens       = email_pedido_itens($ped);
    $total       = moeda((float) ($ped['valor_total'] ?? 0));
    $retirada    = email_pedido_retirada($ped);
    $link        = $site . '/pedido.php?c=' . rawurlencode($codigo);
    $whatsapp    = trim((string) ($ev['contato']['whatsapp'] ?? ''));
    $intro       = 'O pagamento do seu pedido na loja do ' . $nome_evento . ' foi confirmado. Obrigado!';

    $t = [$saudacao, '', $intro, '', 'Código do pedido: ' . $codigo, ''];
    foreach ($itens as [$desc, $valor]) {
        $t[] = $desc . ' – ' . $valor;
    }
    $t[] = 'Total pago: ' . $total;
    $t[] = '';
    $t[] = $retirada;
    $t[] = 'Para ver o pedido, acesse: ' . $link;
    if ($whatsapp !== '') {
        $t[] = 'Dúvidas: WhatsApp ' . $whatsapp;
    }
    $t[] = '';
    $t[] = $org;

    $corpo = '<p style="margin:0 0 12px">' . e($saudacao) . '</p>'
        . '<p style="margin:0 0 16px">' . e($intro) . '</p>'
        . '<p style="margin:0 0 12px">Código do pedido: <strong>' . e($codigo) . '</strong></p>'
        . email_pedido_itens_html($itens, $total)
        . '<p style="margin:0 0 16px;padding:10px 12px;background:#FFF1C2;color:#6B4E00;border-radius:6px">' . e($retirada) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px"><tr>'
        . '<td align="center" bgcolor="#0A1E4D" style="background:#0A1E4D;border-radius:6px">'
        . '<a href="' . e($link) . '" target="_blank" style="display:block;padding:13px 16px;color:#FFFFFF;font-weight:bold;font-size:16px;text-decoration:none">'
        . e('Clique aqui para ver o pedido') . '</a></td></tr></table>'
        . '<p style="margin:0 0 6px;color:#55627D;font-size:14px">' . e($link) . '</p>'
        . ($whatsapp !== '' ? '<p style="margin:16px 0 6px;color:#55627D">Dúvidas: WhatsApp ' . e($whatsapp) . '</p>' : '')
        . '<p style="margin:20px 0 0"><strong>' . e($org) . '</strong></p>';

    return ['assunto' => 'Pedido ' . $codigo . ' confirmado – ' . $nome_evento, 'texto' => implode("\n", $t) . "\n",
            'html' => email_pedido_moldura($nome_evento, 'Pedido confirmado', $logo, $corpo),
            'imagens' => $logo !== null ? ['logo-lions' => $logo] : []];
}

/**
 * Mensagem com as instruções de pagamento do pedido pendente. $pix: ['copia_cola','qr_base64','expira_em'] ou null
 * (vai só o botão para a página do pedido). Retorna ['assunto','texto','html','imagens','imagens_dados'].
 */
function email_pedido_instrucoes_mensagem(array $ped, array $ev, string $site, ?array $pix): array
{
    $nome        = preg_replace('/\s+/u', ' ', trim((string) ($ped['nome'] ?? '')));
    $saudacao    = 'Olá, ' . $nome . '!';
    $logo        = is_file(__DIR__ . '/../assets/img/logo.png') ? realpath(__DIR__ . '/../assets/img/logo.png') : null;
    $org         = (string) ($ev['organizador'] ?? 'Lions Clube de Cornélio Procópio');
    $nome_evento = (string) ($ev['nome'] ?? '2º Pedal Solidário');
    $codigo      = (string) ($ped['codigo'] ?? '');
    $itens       = email_pedido_itens($ped);
    $total       = moeda((float) ($ped['valor_total'] ?? 0));
    $prazo       = !empty($ped['expira_em']) ? date('d/m \à\s H\hi', strtotime((string) $ped['expira_em'])) : '';
    $link        = $site . '/pedido.php?c=' . rawurlencode($codigo) . '&pagar=1';
    $copia       = $pix !== null ? (string) ($pix['copia_cola'] ?? '') : '';
    $qr          = $pix !== null ? base64_decode((string) ($pix['qr_base64'] ?? ''), true) : false;
    $tem_qr      = $qr !== false && $qr !== '';
    $intro       = 'Recebemos seu pedido na loja do ' . $nome_evento . '. Falta o pagamento.';
    $aviso       = 'Depois do prazo, o pedido expira.';

    $t = [$saudacao, '', $intro, '', 'Código do pedido: ' . $codigo, ''];
    foreach ($itens as [$desc, $valor]) {
        $t[] = $desc . ' – ' . $valor;
    }
    $t[] = 'Total a pagar: ' . $total;
    if ($prazo !== '') {
        $t[] = 'Pague até: ' . $prazo;
    }
    $t[] = '';
    if ($copia !== '') {
        $t[] = 'PIX COPIA E COLA (abra o app do seu banco, escolha Pix copia e cola e cole o código):';
        $t[] = $copia;
        $t[] = '';
    }
    $t[] = 'Para ver o QR-Code e pagar com Pix, acesse: ' . $link;
    $t[] = '';
    $t[] = $aviso;
    $t[] = '';
    $t[] = $org;

    $corpo = '<p style="margin:0 0 12px">' . e($saudacao) . '</p>'
        . '<p style="margin:0 0 16px">' . e($intro) . '</p>'
        . '<p style="margin:0 0 12px">Código do pedido: <strong>' . e($codigo) . '</strong></p>'
        . email_pedido_itens_html($itens, $total)
        . ($prazo !== '' ? '<p style="margin:0 0 16px">Pague até <strong>' . e($prazo) . '</strong></p>' : '')
        . ($tem_qr ? '<p style="margin:0 0 8px;text-align:center;font-weight:bold;color:#0A1E4D">Pague com Pix</p>'
            . '<p style="margin:0 0 12px;text-align:center"><img src="cid:qr-pix" alt="QR-Code do Pix" width="200" height="200" style="border:1px solid #D9DFEC;border-radius:6px"></p>' : '')
        . ($copia !== '' ? '<p style="margin:0 0 6px;color:#55627D;font-size:14px">Pix copia e cola (abra o app do banco, escolha Pix copia e cola e cole o código):</p>'
            . '<p style="margin:0 0 18px;padding:10px 12px;background:#F3F5FA;border:1px solid #D9DFEC;border-radius:6px;font-family:Consolas,Menlo,monospace;font-size:13px;word-break:break-all">' . e($copia) . '</p>' : '')
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px"><tr>'
        . '<td align="center" bgcolor="#F5B800" style="background:#F5B800;border-radius:6px">'
        . '<a href="' . e($link) . '" target="_blank" style="display:block;padding:13px 16px;color:#0A1E4D;font-weight:bold;font-size:16px;text-decoration:none">'
        . e('Clique aqui para pagar com Pix') . '</a></td></tr></table>'
        . '<p style="margin:16px 0 0;color:#55627D;font-size:14px">' . e($aviso) . ' A confirmação chega por e-mail assim que o Pix for pago.</p>'
        . '<p style="margin:20px 0 0"><strong>' . e($org) . '</strong></p>';

    return [
        'assunto'       => 'Pague seu pedido ' . $codigo . ($prazo !== '' ? ' até ' . $prazo : '') . ' – ' . $nome_evento,
        'texto'         => implode("\n", $t) . "\n",
        'html'          => email_pedido_moldura($nome_evento, 'Pagamento do pedido', $logo, $corpo),
        'imagens'       => $logo !== null ? ['logo-lions' => $logo] : [],
        'imagens_dados' => $tem_qr ? ['qr-pix' => ['dados' => $qr, 'tipo' => 'image/png']] : [],
    ];
}

/** Pedido com 'itens', pelo id, ou null. */
function email_pedido_carregar(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT p.*, i.status AS inscricao_status FROM pedidos p LEFT JOIN inscricoes i ON i.id = p.inscricao_id WHERE p.id = :id');
    $st->execute([':id' => $id]);
    $ped = $st->fetch();
    if (!$ped) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM pedido_itens WHERE pedido_id = :id ORDER BY id');
    $st->execute([':id' => $id]);
    $ped['itens'] = $st->fetchAll();
    return $ped;
}

/**
 * Envia o e-mail de pedido pago e registra o resultado (email_pago_em quando sai; email_pago_erro com o motivo
 * quando falha). null = enviado. $ev = evento() se null.
 */
function email_pedido_pago_enviar(PDO $pdo, int $pedido_id, string $site, ?array $cfg, ?array $ev = null): ?string
{
    $ped = email_pedido_carregar($pdo, $pedido_id);
    if ($ped === null) {
        return 'pedido não encontrado';
    }
    if ($ped['status'] !== 'pago') {
        return 'pedido não está pago';
    }
    $erro = email_enviar($cfg, (string) $ped['email'], (string) $ped['nome'], email_pedido_pago_mensagem($ped, $ev ?? evento(), $site));
    if ($erro === null) {
        $pdo->prepare('UPDATE pedidos SET email_pago_em = NOW(), email_pago_erro = NULL WHERE id = :id')->execute([':id' => $pedido_id]);
    } else {
        $pdo->prepare('UPDATE pedidos SET email_pago_erro = :erro WHERE id = :id')->execute([':erro' => $erro, ':id' => $pedido_id]);
    }
    return $erro;
}

/** Envia o e-mail de instruções de pagamento do pedido (com o Pix atual, se houver). null = enviado; senão o motivo. */
function email_pedido_instrucoes_enviar(PDO $pdo, int $pedido_id, string $site, ?array $cfg): ?string
{
    require_once __DIR__ . '/pedidos.php';
    $ped = email_pedido_carregar($pdo, $pedido_id);
    if ($ped === null) {
        return 'pedido não encontrado';
    }
    $erro = email_enviar($cfg, (string) $ped['email'], (string) $ped['nome'],
                         email_pedido_instrucoes_mensagem($ped, evento(), $site, pedido_pix_atual($pdo, $pedido_id)));
    if ($erro !== null) {
        error_log('Pedal Solidário – e-mail de instruções do pedido ' . $ped['codigo'] . ' não enviado: ' . $erro);
    }
    return $erro;
}

/** Endereço do site (https://dominio/pasta) a partir do pedido atual, sem barra no fim. */
function email_site_base(array $server): string
{
    return site_base($server);
}

/* ---------- Envio pela caixa do domínio (SMTP) ---------- */

require_once __DIR__ . '/vendor/PHPMailer/Exception.php';
require_once __DIR__ . '/vendor/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/vendor/PHPMailer/SMTP.php';

/**
 * Configuração do e-mail (config/email.php, fora do git; modelo em config/email.exemplo.php).
 * null = arquivo ausente ou sem host/usuário.
 */
function email_config(?string $arquivo = null): ?array
{
    $arquivo = $arquivo ?? __DIR__ . '/../config/email.php';
    if (!is_file($arquivo)) {
        return null;
    }
    try {
        $cfg = include $arquivo;
    } catch (\Throwable $e) { // erro de digitação no arquivo: segue como "não configurado" e registra no log
        error_log('Pedal Solidário – config/email.php com erro: ' . $e->getMessage());
        return null;
    }
    if (!is_array($cfg) || trim((string) ($cfg['host'] ?? '')) === '' || trim((string) ($cfg['usuario'] ?? '')) === '') {
        return null;
    }
    return $cfg + ['porta' => 465, 'seguranca' => 'ssl', 'senha' => '', 'nome' => 'Lions Clube de Cornélio Procópio'];
}

/**
 * Envia a mensagem (['assunto','texto','html']). null = enviado; senão o motivo (até 255 caracteres).
 * Nunca lança exceção.
 */
function email_enviar(?array $cfg, string $para, string $nome_para, array $msg): ?string
{
    if ($cfg === null) {
        return 'e-mail não configurado';
    }
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->setLanguage('pt_br', __DIR__ . '/vendor/PHPMailer/language/');
        $mail->CharSet = \PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mail->isSMTP();
        $mail->Host     = (string) $cfg['host'];
        $mail->Port     = (int) $cfg['porta'];
        $mail->SMTPAuth = true;
        $mail->Username = (string) $cfg['usuario'];
        $mail->Password = (string) $cfg['senha'];
        $seg = strtolower((string) $cfg['seguranca']);
        if ($seg === 'ssl') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($seg === 'tls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }
        // Desiste em segundos também quando o servidor conecta e trava (o padrão de espera é de minutos)
        $mail->Timeout = 15;
        $mail->getSMTPInstance()->Timelimit = 15;
        $mail->setFrom((string) $cfg['usuario'], (string) $cfg['nome']);
        $mail->addReplyTo((string) $cfg['usuario'], (string) $cfg['nome']);
        $mail->addAddress($para, $nome_para);
        $mail->isHTML(true);
        $mail->Subject = (string) $msg['assunto'];
        $mail->Body    = (string) $msg['html'];
        $mail->AltBody = (string) $msg['texto'];
        // Imagens dentro do e-mail (o HTML as usa por src="cid:...")
        foreach ($msg['imagens'] ?? [] as $cid => $caminho) {
            $mail->addEmbeddedImage($caminho, $cid, basename($caminho));
        }
        // Imagens geradas na hora (ex.: QR-Code do Pix): ['cid' => ['dados' => bytes, 'tipo' => 'image/png']]
        foreach ($msg['imagens_dados'] ?? [] as $cid => $img) {
            $mail->addStringEmbeddedImage((string) $img['dados'], $cid, $cid . '.png', \PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64, (string) ($img['tipo'] ?? 'image/png'));
        }
    } catch (\Throwable $e) {
        $motivo = trim($mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage());
        return mb_substr($motivo !== '' ? $motivo : 'falha no envio', 0, 255);
    }

    // O PHPMailer guarda o motivo real de uma conexão que não abriu (ex.: SSL derrubado na negociação) só nas
    // linhas de depuração; o erro que ele devolve fica sem detalhe. Guardamos apenas essas linhas (nada do
    // diálogo com o servidor, que inclui o login).
    $falhas_conexao = [];
    $mail->SMTPDebug   = \PHPMailer\PHPMailer\SMTP::DEBUG_CONNECTION;
    $mail->Debugoutput = function ($linha) use (&$falhas_conexao) {
        if (preg_match('/^Connection failed\. Error #\d+: (.*?)(?: \[[^\]]*\])?\s*$/s', (string) $linha, $m)) {
            $falhas_conexao[] = trim(preg_replace('/\s+/', ' ', $m[1]));
        }
    };

    // A conexão com a caixa do domínio falha às vezes por um instante: tenta de novo, com uma pausa,
    // só quando nem chegou a conectar e enquanto se passaram poucos segundos (quem chamou, como a página de pagamento, espera a resposta).
    $tentativas = 3;
    $t0 = microtime(true);
    for ($n = 1; ; $n++) {
        $falhas_conexao = [];
        try {
            $mail->send();
            return null;
        } catch (\Throwable $e) {
            $erro_smtp   = $mail->getSMTPInstance()->getError();
            $nao_conectou = ($erro_smtp['error'] ?? '') === 'Failed to connect to server';
            if ($nao_conectou && $n < $tentativas && microtime(true) - $t0 < 8) {
                sleep(2);
                continue;
            }
            if ($nao_conectou) {
                $detalhe = $falhas_conexao ? implode(' ', array_unique($falhas_conexao))
                         : trim(($erro_smtp['smtp_code'] ?? '') . ' ' . ($erro_smtp['smtp_code_ex'] ?? ''));
                $motivo = 'Não foi possível conectar ao servidor SMTP (' . $n . ' tentativa' . ($n > 1 ? 's' : '') . ')'
                        . ($detalhe !== '' ? ': ' . $detalhe : '.');
            } else {
                $motivo = trim($mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage());
            }
            return mb_substr($motivo !== '' ? $motivo : 'falha no envio', 0, 255);
        }
    }
}

/**
 * Envia o e-mail de pagamento confirmado de uma inscrição e registra o resultado
 * (email_pago_em quando sai; email_pago_erro com o motivo quando falha). null = enviado.
 */
function email_pago_enviar(PDO $pdo, int $id, string $site, ?array $cfg): ?string
{
    $st = $pdo->prepare('SELECT * FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $id]);
    $insc = $st->fetch();
    if (!$insc) {
        return 'inscrição não encontrada';
    }
    if ($insc['status'] !== 'pago') {
        return 'inscrição não está paga';
    }
    $erro = email_enviar($cfg, (string) $insc['email'], (string) $insc['nome'], email_pago_mensagem($insc, evento(), $site));
    if ($erro === null) {
        $pdo->prepare('UPDATE inscricoes SET email_pago_em = NOW(), email_pago_erro = NULL WHERE id = :id')->execute([':id' => $id]);
    } else {
        $pdo->prepare('UPDATE inscricoes SET email_pago_erro = :erro WHERE id = :id')->execute([':erro' => $erro, ':id' => $id]);
    }
    return $erro;
}

/**
 * Envia o e-mail de instruções de pagamento de uma inscrição pendente (com o Pix atual, se houver) e registra
 * o resultado (email_instr_em / email_instr_erro). null = enviado.
 */
function email_instrucoes_enviar(PDO $pdo, int $id, string $site, ?array $cfg): ?string
{
    require_once __DIR__ . '/pagamento.php';
    $st = $pdo->prepare('SELECT * FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $id]);
    $insc = $st->fetch();
    if (!$insc) {
        return 'inscrição não encontrada';
    }
    $msg  = email_instrucoes_mensagem($insc, evento(), $site, pagamento_pix_atual($pdo, $id));
    $erro = email_enviar($cfg, (string) $insc['email'], (string) $insc['nome'], $msg);
    if ($erro === null) {
        $pdo->prepare('UPDATE inscricoes SET email_instr_em = NOW(), email_instr_erro = NULL WHERE id = :id')->execute([':id' => $id]);
    } else {
        $pdo->prepare('UPDATE inscricoes SET email_instr_erro = :erro WHERE id = :id')->execute([':erro' => $erro, ':id' => $id]);
    }
    return $erro;
}

/** Primeira frase do motivo da falha, para o aviso do painel (o motivo inteiro fica na inscrição). */
function email_motivo_curto(string $erro): string
{
    $partes = preg_split('/\.\s/u', $erro, 2);
    return rtrim($partes[0], '.');
}

/**
 * E-mail de teste do painel: a mesma mensagem de pagamento confirmado, com dados de exemplo,
 * "[TESTE]" no assunto e um aviso no começo.
 */
function email_teste_mensagem(array $ev, string $site): array
{
    $modelos = camiseta_modelos($ev['camiseta'] ?? []);
    $exemplo = [
        'nome'             => 'Fulano de Tal',
        'codigo'           => 'TESTE00001',
        'categoria'        => (string) ($ev['categorias'][0]['slug'] ?? ''),
        'camiseta_modelo'  => $modelos[0]['slug'] ?? null,
        'camiseta_tamanho' => $modelos ? 'M' : null,
        'valor_total'      => 0,
    ];
    $m = email_pago_mensagem($exemplo, $ev, $site);
    $aviso = 'Este é um e-mail de teste enviado pelo painel. Os dados da inscrição são de exemplo.';
    $m['assunto'] = '[TESTE ' . date('H:i:s') . '] ' . $m['assunto']; // horário: o Gmail não junta os testes numa conversa
    $m['texto']   = $aviso . "\n\n" . $m['texto'];
    $m['html']    = preg_replace('/(<p style="margin:0 0 12px">Olá)/u',
        '<p style="margin:0 0 16px;padding:10px 12px;background:#FFF1C2;color:#6B4E00;border-radius:6px">' . e($aviso) . '</p>$1', $m['html'], 1);
    return $m;
}
