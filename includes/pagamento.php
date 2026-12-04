<?php
/**
 * Regras do pagamento online sobre o banco: prazo, inscrição ativa por CPF, vagas e as cobranças Pix do Sicoob
 * (gerar, consultar, aplicar e cancelar; o histórico do Mercado Pago só é lido). "Ativa" = paga ou pendente
 * dentro do prazo (canceladas e expiradas não ocupam vaga nem bloqueiam o CPF).
 */
require_once __DIR__ . '/funcoes.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inscricoes.php';
require_once __DIR__ . '/sicoob.php';

/** Horas para pagar depois de se inscrever. Passou, a inscrição expira e libera a vaga. */
const PAGAMENTO_PRAZO_HORAS = 6;

/** Inscrição ativa (paga ou pendente) com este CPF, fora a $exceto_id: ['id','status','expira_em'] ou null. */
function pagamento_cpf_ativo(PDO $pdo, string $cpf, int $exceto_id = 0): ?array
{
    $st = $pdo->prepare("SELECT id, status, expira_em FROM inscricoes
                         WHERE cpf = :cpf AND status IN ('pendente', 'pago') AND id <> :id
                         ORDER BY status = 'pago' DESC, id DESC LIMIT 1");
    $st->execute([':cpf' => $cpf, ':id' => $exceto_id]);
    return $st->fetch() ?: null;
}

/** Cabe mais uma inscrição ativa? $vagas <= 0 = sem limite. */
function pagamento_tem_vaga(PDO $pdo, int $vagas, string $mod = 'bike'): bool
{
    return $vagas <= 0 || vagas_ocupadas($pdo, $mod) < $vagas;
}

/**
 * Por que esta inscrição não pode ser excluída (null = pode): ainda dentro do prazo do Pix (o atleta pode pagar
 * pelo QR-Code do e-mail) ou já tem pagamento registrado (Pix pago no Sicoob ou histórico do Mercado Pago).
 * Excluir faria o dinheiro chegar sem dono.
 */
function pagamento_motivo_nao_excluir(PDO $pdo, array $insc): ?string
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM pagamentos WHERE inscricao_id = :id');
    $st->execute([':id' => (int) $insc['id']]);
    if ((int) $st->fetchColumn() > 0) {
        return 'Esta inscrição tem pagamento registrado no Mercado Pago e não pode ser excluída. Use Cancelar.';
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM cobrancas WHERE origem = 'inscricao' AND ref_id = :id AND status = 'CONCLUIDA'");
    $st->execute([':id' => (int) $insc['id']]);
    if ((int) $st->fetchColumn() > 0) {
        return 'Esta inscrição tem Pix pago no Sicoob e não pode ser excluída. Use Cancelar.';
    }
    if (($insc['status'] ?? '') === 'pendente' && !empty($insc['expira_em']) && strtotime((string) $insc['expira_em']) > time()) {
        return 'Esta inscrição ainda pode ser paga pelo Pix até ' . date('d/m \à\s H\hi', strtotime((string) $insc['expira_em']))
            . '. Use Cancelar ou aguarde o prazo.';
    }
    return null;
}

/** Texto da forma de pagamento para o painel/CSV: 'Pix', 'Cartão visa em 2x' ou '' (sem pagamento online). */
function pagamento_forma_texto(?string $metodo, $parcelas): string
{
    if ($metodo === null || $metodo === '') {
        return '';
    }
    if ($metodo === 'pix') {
        return 'Pix';
    }
    return 'Cartão ' . $metodo . ' em ' . max(1, (int) $parcelas) . 'x';
}

/** Formas de pagamento escolhidas ao confirmar pelo painel (inscricoes.pagamento_forma). */
const PAGAMENTO_FORMAS = [
    'dinheiro'          => 'Dinheiro',
    'pix_direto'        => 'Pix direto',
    'pix_mp'            => 'Pix Mercado Pago',
    'transferencia'     => 'Transferência',
    'cartao_maquininha' => 'Cartão (maquininha)',
    'cortesia'          => 'Cortesia',
];

/** Forma de pagamento para ficha/CSV: a do pagamento online; senão a escolhida no painel; senão ''. */
function pagamento_forma_rotulo(?string $metodo, $parcelas, ?string $forma): string
{
    $online = pagamento_forma_texto($metodo, $parcelas);
    return $online !== '' ? $online : (PAGAMENTO_FORMAS[(string) $forma] ?? '');
}

/** Forma de pagamento ao lado do selo "Pago" na lista do painel; paga sem forma conhecida = 'no painel'. */
function pagamento_forma_situacao(string $status, ?string $metodo, $parcelas, ?string $forma = null): string
{
    if ($status !== 'pago') {
        return '';
    }
    $rotulo = pagamento_forma_rotulo($metodo, $parcelas, $forma);
    return $rotulo !== '' ? $rotulo : 'no painel';
}

/** Seletor da forma de pagamento para os formulários do painel (obrigatório). */
function pagamento_forma_select(?string $atual = null): string
{
    $html = '<select name="forma" required aria-label="Forma de pagamento" class="adm-forma-sel"><option value="">Forma de pagamento…</option>';
    foreach (PAGAMENTO_FORMAS as $chave => $rotulo) {
        $html .= '<option value="' . e($chave) . '"' . ($chave === $atual ? ' selected' : '') . '>' . e($rotulo) . '</option>';
    }
    return $html . '</select>';
}

/** Tira do alerta da inscrição o trecho de duplicidade de um pagamento (outros avisos ficam). */
function pagamento_alerta_sem_duplicidade(?string $alerta, string $mp_id): ?string
{
    $partes = array_filter(explode(' · ', (string) $alerta), fn ($p) => $p !== '' && !(str_starts_with($p, 'pagamento em duplicidade') && str_contains($p, $mp_id)));
    return $partes ? implode(' · ', $partes) : null;
}

/** Acrescenta um destaque para o painel (" · " entre eles), sem repetir o mesmo texto. */
function pagamento_alertar(PDO $pdo, int $id, string $texto): void
{
    $st = $pdo->prepare('SELECT pagamento_alerta FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $id]);
    $atual = (string) $st->fetchColumn();
    if ($atual !== '' && str_contains($atual, $texto)) {
        return;
    }
    $novo = mb_substr($atual === '' ? $texto : $atual . ' · ' . $texto, 0, 255);
    $pdo->prepare('UPDATE inscricoes SET pagamento_alerta = :a WHERE id = :id')->execute([':a' => $novo, ':id' => $id]);
}


/** Pix ainda válido mais recente da inscrição (cobrança ATIVA e não vencida): ['copia_cola','qr_base64','expira_em'] ou null. */
function pagamento_pix_atual(PDO $pdo, int $inscricao_id): ?array
{
    $st = $pdo->prepare("SELECT copia_cola, qr_base64, expira_em FROM cobrancas
                         WHERE origem = 'inscricao' AND ref_id = :id AND status = 'ATIVA'
                           AND copia_cola IS NOT NULL AND (expira_em IS NULL OR expira_em > NOW())
                         ORDER BY id DESC LIMIT 1");
    $st->execute([':id' => $inscricao_id]);
    return $st->fetch() ?: null;
}

/**
 * Cria no Sicoob a cobrança Pix de uma inscrição pendente, vencendo junto com ela (expira_em), e guarda em cobrancas
 * o copia e cola e o QR-Code (feito aqui no servidor). null = criada (ou já havia uma válida, que é reaproveitada);
 * senão o motivo curto. Se o Sicoob falhar, nada é gravado e a inscrição continua pendente ("tentar de novo").
 */
function pagamento_gerar_pix(PDO $pdo, array $cfg, int $inscricao_id): ?string
{
    require_once __DIR__ . '/qrcode.php';
    $st = $pdo->prepare('SELECT *, expira_em > NOW() AS no_prazo, TIMESTAMPDIFF(SECOND, NOW(), expira_em) AS segundos
                         FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $inscricao_id]);
    $insc = $st->fetch();
    if (!$insc || $insc['status'] !== 'pendente') {
        return 'inscrição não está pendente';
    }
    if (empty($insc['expira_em']) || !(int) $insc['no_prazo']) {
        return 'o prazo de pagamento terminou';
    }
    if (pagamento_pix_atual($pdo, $inscricao_id) !== null) {
        return null;
    }
    $txid = sicoob_txid();
    $r = sicoob_criar_cob($cfg, $txid, (float) $insc['valor_total'], max(1, (int) $insc['segundos']),
                          preg_replace('/\D/', '', (string) $insc['cpf']), mb_substr(trim((string) $insc['nome']), 0, 200),
                          'Inscrição ' . $insc['codigo']);
    $copia = is_array($r['dados']) ? sicoob_copia_cola($r['dados']) : null;
    if ($r['erro'] !== null || $copia === null) {
        error_log('Pedal Solidário – Pix da inscrição ' . $insc['codigo'] . ' não gerado: ' . ($r['erro'] ?? 'resposta inesperada'));
        return $r['erro'] ?? 'resposta inesperada do Sicoob';
    }
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status, copia_cola, qr_base64, expira_em)
                   VALUES (:t, 'inscricao', :id, :v, :s, :c, :qr, :exp)")
        ->execute([
            ':t'   => $txid,
            ':id'  => $inscricao_id,
            ':v'   => round((float) $insc['valor_total'], 2),
            ':s'   => mb_substr((string) ($r['dados']['status'] ?? 'ATIVA'), 0, 40),
            ':c'   => $copia,
            ':qr'  => qr_png_base64($copia),
            ':exp' => $insc['expira_em'],
        ]);
    return null;
}

/** Atualiza a linha de cobrancas com o que o Sicoob diz: status e, se recebeu, o Pix (id fim a fim, valor pago, horário). */
function pagamento_cobranca_registrar(PDO $pdo, string $txid, string $status, array $pix, ?float $valor_pago): void
{
    $horario = isset($pix[0]['horario']) ? strtotime((string) $pix[0]['horario']) : false;
    $pdo->prepare("UPDATE cobrancas SET status = COALESCE(NULLIF(:s, ''), status), e2e_id = COALESCE(:e2e, e2e_id),
                       valor_pago = COALESCE(:vp, valor_pago), pago_em = COALESCE(:pe, pago_em)
                   WHERE txid = :t")
        ->execute([
            ':s'   => mb_substr($status, 0, 40),
            ':e2e' => isset($pix[0]['endToEndId']) ? mb_substr((string) $pix[0]['endToEndId'], 0, 40) : null,
            ':vp'  => $valor_pago,
            ':pe'  => $pix ? date('Y-m-d H:i:s', $horario ?: time()) : null,
            ':t'   => $txid,
        ]);
}

/**
 * Aplica uma cobrança como a API do Sicoob a descreve (txid, status, pix[]; quem chama já consultou a API).
 * A inscrição é achada pela linha de cobrancas (origem 'inscricao'); txid desconhecido ou de pedido da loja não mexe em inscrição.
 * Devolve: pago, pago_atrasado, sem_vaga, duplicidade, vinculado, repetido, estornado, valor_divergente, desconhecido ou atualizado.
 * $vagas = limite de cada modalidade, de vagas_por_modalidade() (ausente ou 0 = sem limite). Lança só se o banco falhar
 * ou a trava de vagas não vier (a próxima consulta tenta de novo).
 */
function pagamento_cobranca_aplicar(PDO $pdo, array $cob, array $vagas, string $site, ?array $cfg_email): string
{
    require_once __DIR__ . '/email_pagamento.php';
    $txid = (string) ($cob['txid'] ?? '');
    $st = $pdo->prepare("SELECT c.origem, i.id, i.valor_total, i.pagamento_txid FROM cobrancas c
                         LEFT JOIN inscricoes i ON c.origem = 'inscricao' AND i.id = c.ref_id
                         WHERE c.txid = :t");
    $st->execute([':t' => $txid]);
    $insc = $txid !== '' ? $st->fetch() : false;
    if (!$insc || $insc['origem'] !== 'inscricao' || $insc['id'] === null) {
        error_log('Pedal Solidário – cobrança ' . $txid . ' do Sicoob sem inscrição conhecida');
        return 'desconhecido';
    }
    $id     = (int) $insc['id'];
    $status = (string) ($cob['status'] ?? '');
    $pix    = array_values(array_filter((array) ($cob['pix'] ?? []), 'is_array'));
    $valor_pago = null;
    if ($pix) {
        $valor_pago = 0.0;
        foreach ($pix as $p) {
            $valor_pago += (float) ($p['valor'] ?? 0);
        }
        $valor_pago = round($valor_pago, 2);
    }
    pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);

    $devolvido = false;
    foreach ($pix as $p) {
        foreach ((array) ($p['devolucoes'] ?? []) as $d) {
            $devolvido = $devolvido || (is_array($d) && ($d['status'] ?? '') === 'DEVOLVIDO');
        }
    }
    if ($devolvido) {
        if ((string) $insc['pagamento_txid'] !== $txid) {
            return 'atualizado';
        }
        pagamento_alertar($pdo, $id, 'estornado no Sicoob');
        return 'estornado';
    }
    if ($status !== 'CONCLUIDA') {
        return 'atualizado';
    }
    if (abs((float) $valor_pago - (float) $insc['valor_total']) > 0.004) {
        error_log('Pedal Solidário – cobrança ' . $txid . ' paga com valor ' . ($valor_pago ?? '?') . ' diferente do total ' . $insc['valor_total']);
        pagamento_alertar($pdo, $id, 'pagamento com valor diferente — conferir no Sicoob (' . $txid . ')');
        return 'valor_divergente';
    }

    // Uma confirmação por vez: a trava de vagas (a expirada pode voltar a ocupar vaga) e a linha travada
    $trava = travar_vagas($pdo);
    if (!$trava) {
        throw new RuntimeException('trava de vagas indisponível');
    }
    $resultado = 'repetido';
    $atual = [];
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT status, cpf, categoria, pagamento_txid, pagamento_forma, email_pago_em FROM inscricoes WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $id]);
        $atual = $st->fetch();
        $quitar = $pdo->prepare("UPDATE inscricoes SET status = 'pago', pago_em = NOW(), pagamento_txid = :t WHERE id = :id");
        if ((string) $atual['pagamento_txid'] === $txid) {
            $resultado = 'repetido';
        } elseif ($atual['status'] === 'pendente') {
            $quitar->execute([':t' => $txid, ':id' => $id]);
            $resultado = 'pago';
        } elseif ($atual['status'] === 'expirado') {
            // Vagas contadas sem esta inscrição; o dinheiro entrou, então ela fica paga de qualquer jeito
            $mod  = modalidade_da_categoria((string) $atual['categoria']);
            $cabe = pagamento_tem_vaga($pdo, (int) ($vagas[$mod] ?? 0), $mod) && !pagamento_cpf_ativo($pdo, (string) $atual['cpf'], $id);
            $quitar->execute([':t' => $txid, ':id' => $id]);
            if ($cabe) {
                $resultado = 'pago_atrasado';
            } else {
                pagamento_alertar($pdo, $id, 'paga sem vaga — devolver o dinheiro');
                $resultado = 'sem_vaga';
            }
        } elseif ($atual['status'] === 'pago' && (string) $atual['pagamento_txid'] === '' && $atual['pagamento_forma'] === 'pix_sicoob') {
            // Confirmada à mão como "Pix Sicoob": é esta a cobrança, não uma duplicidade
            $pdo->prepare('UPDATE inscricoes SET pagamento_txid = :t WHERE id = :id')->execute([':t' => $txid, ':id' => $id]);
            $resultado = 'vinculado';
        } else {
            pagamento_alertar($pdo, $id, 'pagamento em duplicidade — devolver o dinheiro (Sicoob ' . $txid . ')');
            $resultado = 'duplicidade';
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        liberar_trava_vagas($pdo, $trava);
    }

    if (in_array($resultado, ['pago', 'pago_atrasado', 'sem_vaga'], true)) {
        pagamento_cancelar_pix_pendentes($pdo, sicoob_config(), $id, $txid); // o QR antigo não pode ser pago de novo
    }
    if (in_array($resultado, ['pago', 'pago_atrasado'], true) && empty($atual['email_pago_em'])) {
        email_pago_enviar($pdo, $id, $site, $cfg_email); // falha fica registrada na inscrição; o pagamento continua confirmado
    }
    return $resultado;
}

/**
 * Cancela no Sicoob as cobranças ainda ATIVAS da inscrição (já paga por outro meio ou cancelada), para o atleta
 * não pagar duas vezes pelo QR do e-mail ou da página. Se o Sicoob recusar porque a cobrança acabou de ser paga,
 * consulta e aplica (vira paga ou alerta de duplicidade). Devolve quantas cancelou; nunca lança.
 */
function pagamento_cancelar_pix_pendentes(PDO $pdo, ?array $cfg, int $inscricao_id, string $exceto_txid = ''): int
{
    if (!$cfg) {
        return 0;
    }
    $cancelados = 0;
    try {
        $st = $pdo->prepare("SELECT txid FROM cobrancas WHERE origem = 'inscricao' AND ref_id = :id AND status = 'ATIVA' AND txid <> :exceto ORDER BY id");
        $st->execute([':id' => $inscricao_id, ':exceto' => $exceto_txid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $txid) {
            $txid = (string) $txid;
            $r = sicoob_cancelar_cob($cfg, $txid);
            $novo = (string) ($r['dados']['status'] ?? '');
            if ($r['http'] === 200 && str_starts_with($novo, 'REMOVIDA')) {
                $pdo->prepare('UPDATE cobrancas SET status = :s WHERE txid = :t')->execute([':s' => mb_substr($novo, 0, 40), ':t' => $txid]);
                $cancelados++;
                continue;
            }
            // Não cancelou: pode ter sido paga agora há pouco. Pergunta ao Sicoob e aplica o que ele disser.
            $c = sicoob_consultar_cob($cfg, $txid);
            if ($c['http'] === 200 && is_array($c['dados'])) {
                require_once __DIR__ . '/email_pagamento.php';
                pagamento_cobranca_aplicar($pdo, ['txid' => $txid] + $c['dados'], vagas_por_modalidade(evento()), email_site_base($_SERVER), email_config());
            } else {
                error_log('Pedal Solidário – Pix ' . $txid . ' não cancelado: ' . ($r['erro'] ?? $c['erro'] ?? 'resposta inesperada'));
            }
        }
    } catch (Throwable $e) {
        error_log('Pedal Solidário – cancelar Pix pendentes da inscrição ' . $inscricao_id . ': ' . $e->getMessage());
    }
    return $cancelados;
}

/**
 * A página de pagamento pergunta o status a cada poucos segundos; o site consulta a cobrança no Sicoob
 * (no máximo uma vez a cada 10 s por cobrança) e aplica o resultado.
 * Vale também para expiradas (Pix pago no último minuto: entra pela regra do pagamento atrasado), para cobranças
 * já registradas como pagas cuja confirmação falhou no meio e para inscrições pagas à mão como "Pix Sicoob" ainda
 * sem a cobrança ligada.
 */
function pagamento_consultar(PDO $pdo, array $cfg, array $insc, array $vagas, string $site, ?array $cfg_email): void
{
    $pix_manual = ($insc['status'] ?? '') === 'pago' && (string) ($insc['pagamento_txid'] ?? '') === ''
                  && ($insc['pagamento_forma'] ?? '') === 'pix_sicoob';
    if (!$pix_manual && !in_array($insc['status'] ?? '', ['pendente', 'expirado'], true)) {
        return;
    }
    $st = $pdo->prepare("SELECT txid FROM cobrancas WHERE origem = 'inscricao' AND ref_id = :id AND status IN ('ATIVA', 'CONCLUIDA')
                         ORDER BY status = 'CONCLUIDA' DESC, id DESC LIMIT 1");
    $st->execute([':id' => (int) $insc['id']]);
    $txid = $st->fetchColumn();
    if ($txid === false) {
        return;
    }
    // Marca a consulta antes de chamar a API: se outra aba perguntou há menos de 10 s, não faz nada
    $marca = $pdo->prepare('UPDATE cobrancas SET consultado_em = NOW()
                            WHERE txid = :t AND (consultado_em IS NULL OR consultado_em < NOW() - INTERVAL 10 SECOND)');
    $marca->execute([':t' => $txid]);
    if ($marca->rowCount() === 0) {
        return;
    }
    $r = sicoob_consultar_cob($cfg, (string) $txid);
    if ($r['http'] === 200 && is_array($r['dados'])) {
        pagamento_cobranca_aplicar($pdo, ['txid' => (string) $txid] + $r['dados'], $vagas, $site, $cfg_email);
    } else {
        error_log('Pedal Solidário – consulta da cobrança ' . $txid . ': ' . ($r['erro'] ?? '?'));
    }
}
