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
 * pelo QR-Code do e-mail), Pix vencido há menos de 48 h ainda ATIVO (o Sicoob
 * pode ter recebido no último segundo) ou já tem pagamento registrado (Pix pago no Sicoob ou histórico do Mercado Pago).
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
    // Pix ainda ATIVO vencido há menos de 48 h: um Pix pago no último segundo só aparece numa consulta (o Sicoob não
    // avisa), e a tarefa agendada só procura cobranças de inscrições que existem. Uma consulta que falhou não prova nada,
    // por isso não há atalho: espera as 48 h (ou "Consultar agora" encontra o pagamento e a cobrança deixa de ser ATIVA).
    $st = $pdo->prepare("SELECT COUNT(*) FROM cobrancas WHERE origem = 'inscricao' AND ref_id = :id AND status = 'ATIVA'
                           AND (expira_em IS NULL OR expira_em > NOW() - INTERVAL 48 HOUR)");
    $st->execute([':id' => (int) $insc['id']]);
    if ((int) $st->fetchColumn() > 0) {
        return 'Esta inscrição tem Pix do Sicoob vencido há menos de 48 h, que ainda pode ter sido pago no último minuto. '
            . 'Use "Consultar agora" para conferir e Cancelar em vez de excluir.';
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
    'pix_sicoob'        => 'Pix Sicoob',
    'transferencia'     => 'Transferência',
    'cartao_maquininha' => 'Cartão (maquininha)',
    'cortesia'          => 'Cortesia',
];

/** Formas que não se escolhem mais, mas continuam gravadas em inscrições antigas (só para exibir). */
const PAGAMENTO_FORMAS_ANTIGAS = ['pix_mp' => 'Pix Mercado Pago'];

/** Forma de pagamento para ficha/CSV: a do pagamento online; senão a escolhida no painel (atual ou antiga); senão ''. */
function pagamento_forma_rotulo(?string $metodo, $parcelas, ?string $forma): string
{
    $online = pagamento_forma_texto($metodo, $parcelas);
    return $online !== '' ? $online : (PAGAMENTO_FORMAS[(string) $forma] ?? PAGAMENTO_FORMAS_ANTIGAS[(string) $forma] ?? '');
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

/**
 * Seletor da forma de pagamento para os formulários do painel (obrigatório). Uma forma antiga só aparece se for a
 * atual da inscrição (salvar de novo não obriga a trocar).
 */
function pagamento_forma_select(?string $atual = null): string
{
    $formas = PAGAMENTO_FORMAS;
    if ($atual !== null && isset(PAGAMENTO_FORMAS_ANTIGAS[$atual])) {
        $formas[$atual] = PAGAMENTO_FORMAS_ANTIGAS[$atual];
    }
    $html = '<select name="forma" required aria-label="Forma de pagamento" class="adm-forma-sel"><option value="">Forma de pagamento…</option>';
    foreach ($formas as $chave => $rotulo) {
        $html .= '<option value="' . e($chave) . '"' . ($chave === $atual ? ' selected' : '') . '>' . e($rotulo) . '</option>';
    }
    return $html . '</select>';
}

/** Situação de uma cobrança Pix do Sicoob em palavras, para o painel. */
function pagamento_cobranca_situacao(string $status, ?string $expira_em): string
{
    if ($status === 'ATIVA') {
        return $expira_em !== null && $expira_em !== '' && strtotime($expira_em) <= time() ? 'vencida' : 'aguardando pagamento';
    }
    if ($status === 'CONCLUIDA') {
        return 'paga';
    }
    if (str_starts_with($status, 'REMOVIDA')) {
        return 'cancelada';
    }
    return $status;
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
 * Uma geração por inscrição de cada vez (trava GET_LOCK): clique duplo ou duas abas não criam duas cobranças; a segunda
 * espera a primeira (até $espera segundos) e reaproveita a cobrança dela.
 */
function pagamento_gerar_pix(PDO $pdo, array $cfg, int $inscricao_id, int $espera = 20): ?string
{
    $nome = 'pedal_solidario_pix_' . $inscricao_id;
    $st = $pdo->prepare('SELECT GET_LOCK(:n, :s)');
    $st->execute([':n' => $nome, ':s' => $espera]);
    if ((int) $st->fetchColumn() !== 1) {
        return 'o Pix desta inscrição já está sendo gerado; tente de novo em instantes';
    }
    try {
        return pagamento_gerar_pix_travado($pdo, $cfg, $inscricao_id);
    } finally {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => $nome]);
        } catch (Throwable $e) {
            // a trava também se solta sozinha quando a conexão fecha
        }
    }
}

/** O trabalho de pagamento_gerar_pix, já com a trava da inscrição. */
function pagamento_gerar_pix_travado(PDO $pdo, array $cfg, int $inscricao_id): ?string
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
    // Status vazio = mantém o atual. Decidido aqui e não com NULLIF(:s, '') no SQL: na Hostinger o parâmetro e o ''
    // chegam com collations diferentes e o MySQL recusa a comparação (erro 1267, "Illegal mix of collations").
    $status = mb_substr($status, 0, 40);
    $pdo->prepare("UPDATE cobrancas SET status = COALESCE(:s, status), e2e_id = COALESCE(:e2e, e2e_id),
                       valor_pago = COALESCE(:vp, valor_pago), pago_em = COALESCE(:pe, pago_em)
                   WHERE txid = :t")
        ->execute([
            ':s'   => $status !== '' ? $status : null,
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
 * ou a trava de vagas não vier.
 * Pix recebido nunca se perde: o status CONCLUIDA só é gravado na mesma transação que decide o destino do dinheiro
 * (quitar, ligar ou alertar). Se algo falhar antes, a cobrança continua ATIVA no banco e a próxima consulta (página,
 * cron ou "Consultar agora") tenta de novo. A trava de vagas só é pedida para pendente/expirada: duplicidade numa
 * inscrição paga ou cancelada é decidida sem ela.
 */
function pagamento_cobranca_aplicar(PDO $pdo, array $cob, array $vagas, string $site, ?array $cfg_email): string
{
    require_once __DIR__ . '/email_pagamento.php';
    $txid = (string) ($cob['txid'] ?? '');
    $st = $pdo->prepare("SELECT c.origem, i.id, i.status, i.valor_total, i.pagamento_txid FROM cobrancas c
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

    $devolvido = false;
    foreach ($pix as $p) {
        foreach ((array) ($p['devolucoes'] ?? []) as $d) {
            $devolvido = $devolvido || (is_array($d) && ($d['status'] ?? '') === 'DEVOLVIDO');
        }
    }
    if ($devolvido) {
        $resultado = 'atualizado';
        if ((string) $insc['pagamento_txid'] === $txid) {
            pagamento_alertar($pdo, $id, 'estornado no Sicoob');
            $resultado = 'estornado';
        }
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
        return $resultado;
    }
    if ($status !== 'CONCLUIDA') {
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
        return 'atualizado';
    }
    if (abs((float) $valor_pago - (float) $insc['valor_total']) > 0.004) {
        error_log('Pedal Solidário – cobrança ' . $txid . ' paga com valor ' . ($valor_pago ?? '?') . ' diferente do total ' . $insc['valor_total']);
        pagamento_alertar($pdo, $id, 'pagamento com valor diferente — conferir no Sicoob (' . $txid . ')'); // alerta antes de marcar paga
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
        return 'valor_divergente';
    }

    // Uma confirmação por vez: a trava de vagas (a expirada pode voltar a ocupar vaga) e a linha travada.
    // Paga ou cancelada não muda vaga: decide sem a trava (o alerta de duplicidade não depende dela).
    $trava = false;
    if (in_array((string) $insc['status'], ['pendente', 'expirado'], true)) {
        $trava = travar_vagas($pdo);
        if (!$trava) {
            throw new RuntimeException('trava de vagas indisponível');
        }
    }
    $resultado = 'repetido';
    $atual = [];
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT status, cpf, categoria, pagamento_txid, pagamento_forma, pagamento_alerta, email_pago_em FROM inscricoes WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $id]);
        $atual = $st->fetch();
        $quitar = $pdo->prepare("UPDATE inscricoes SET status = 'pago', pago_em = NOW(), pagamento_txid = :t WHERE id = :id");
        if ((string) $atual['pagamento_txid'] === $txid) {
            $resultado = 'repetido';
        } elseif ($atual['status'] === 'pendente') {
            $quitar->execute([':t' => $txid, ':id' => $id]);
            $resultado = 'pago';
        } elseif ($atual['status'] === 'expirado') {
            if (!$trava) {
                // Expirou entre a leitura e a transação: sem a trava não dá para contar vagas; a próxima consulta decide
                throw new RuntimeException('inscrição expirou durante a confirmação; tentar de novo');
            }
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
            // Confirmada à mão como "Pix Sicoob": é esta a cobrança, não uma duplicidade (some o alerta de duplicidade dela)
            $pdo->prepare('UPDATE inscricoes SET pagamento_txid = :t, pagamento_alerta = :a WHERE id = :id')
                ->execute([':t' => $txid, ':a' => pagamento_alerta_sem_duplicidade($atual['pagamento_alerta'], $txid), ':id' => $id]);
            $resultado = 'vinculado';
        } else {
            pagamento_alertar($pdo, $id, 'pagamento em duplicidade — devolver o dinheiro (Sicoob ' . $txid . ')');
            $resultado = 'duplicidade';
        }
        // CONCLUIDA junto com a decisão: ou as duas coisas ficam gravadas, ou nenhuma (e a cobrança volta a ser consultada)
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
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
        pagamento_cancelar_pix_pendentes($pdo, sicoob_config(), $id, $txid, $vagas, $site, $cfg_email); // o QR antigo não pode ser pago de novo
    }
    if (in_array($resultado, ['pago', 'pago_atrasado'], true) && empty($atual['email_pago_em'])) {
        email_pago_enviar($pdo, $id, $site, $cfg_email); // falha fica registrada na inscrição; o pagamento continua confirmado
    }
    return $resultado;
}

/**
 * Cancela no Sicoob as cobranças ainda ATIVAS da inscrição (já paga por outro meio ou cancelada), para o atleta
 * não pagar duas vezes pelo QR do e-mail ou da página. Se o Sicoob recusar porque a cobrança acabou de ser paga,
 * consulta e aplica (vira paga ou alerta de duplicidade) com $vagas, $site e $cfg_email de quem chamou (null = os do
 * evento, do pedido atual e de config/email.php). Devolve quantas cancelou; nunca lança.
 */
function pagamento_cancelar_pix_pendentes(PDO $pdo, ?array $cfg, int $inscricao_id, string $exceto_txid = '',
                                          ?array $vagas = null, ?string $site = null, ?array $cfg_email = null): int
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
                pagamento_cobranca_aplicar($pdo, ['txid' => $txid] + $c['dados'], $vagas ?? vagas_por_modalidade(evento()),
                                           $site ?? email_site_base($_SERVER), $cfg_email ?? email_config());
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
 * Consulta uma cobrança no Sicoob e aplica o resultado, no máximo uma vez a cada 10 s por cobrança (consultado_em é
 * marcado antes de chamar a API: se outra aba ou o cron perguntou há pouco, não faz nada). Cobranças removidas ou
 * canceladas não são consultadas. Devolve o resultado de pagamento_cobranca_aplicar ou null (não consultou ou a API falhou);
 * em $motivo fica o porquê do null: 'recente' (consultada há menos de 10 s) ou 'falha' (o Sicoob não respondeu).
 */
function pagamento_consultar_cobranca(PDO $pdo, array $cfg, string $txid, array $vagas, string $site, ?array $cfg_email,
                                      ?string &$motivo = null): ?string
{
    $motivo = null;
    $marca = $pdo->prepare("UPDATE cobrancas SET consultado_em = NOW()
                            WHERE txid = :t AND status IN ('ATIVA', 'CONCLUIDA')
                              AND (consultado_em IS NULL OR consultado_em < NOW() - INTERVAL 10 SECOND)");
    $marca->execute([':t' => $txid]);
    if ($marca->rowCount() === 0) {
        $motivo = 'recente';
        return null;
    }
    $r = sicoob_consultar_cob($cfg, $txid);
    if ($r['http'] !== 200 || !is_array($r['dados'])) {
        error_log('Pedal Solidário – consulta da cobrança ' . $txid . ': ' . ($r['erro'] ?? '?'));
        $motivo = 'falha';
        return null;
    }
    return pagamento_cobranca_aplicar($pdo, ['txid' => $txid] + $r['dados'], $vagas, $site, $cfg_email);
}

/**
 * A página de pagamento pergunta o status a cada poucos segundos; o site consulta no Sicoob as cobranças da inscrição
 * (cada uma no máximo a cada 10 s) e aplica o resultado. Sem aviso do banco, é isto (e o cron) que confirma o pagamento.
 * - pendente ou expirada: todas as cobranças ATIVAS e as CONCLUIDAS (ainda não aplicadas: a inscrição não está paga),
 *   a mais antiga primeiro — o atleta pode ter pago a primeira de duas; a expirada entra pela regra do pagamento atrasado;
 * - paga à mão como "Pix Sicoob" ainda sem cobrança ligada: as ATIVAS e as CONCLUIDAS (para ligar);
 * - outras (paga, cancelada): as ATIVAS que sobraram (o cancelamento pode ter falhado), para um Pix pago depois
 *   virar alerta de duplicidade.
 * Devolve quantas cobranças o Sicoob respondeu (0 = nenhuma consultada). Em $resumo, se pedido:
 * ['consultadas' => n, 'recentes' => puladas pelo limite de 10 s, 'falhas' => o Sicoob não respondeu].
 */
function pagamento_consultar(PDO $pdo, array $cfg, array $insc, array $vagas, string $site, ?array $cfg_email,
                             ?array &$resumo = null): int
{
    $status = (string) ($insc['status'] ?? '');
    $pix_manual = $status === 'pago' && (string) ($insc['pagamento_txid'] ?? '') === ''
                  && ($insc['pagamento_forma'] ?? '') === 'pix_sicoob';
    $com_concluidas = $pix_manual || in_array($status, ['pendente', 'expirado'], true);
    $st = $pdo->prepare("SELECT txid FROM cobrancas WHERE origem = 'inscricao' AND ref_id = :id
                           AND (status = 'ATIVA' OR (:concl = 1 AND status = 'CONCLUIDA'))
                         ORDER BY id");
    $st->execute([':id' => (int) $insc['id'], ':concl' => $com_concluidas ? 1 : 0]);
    $resumo = ['consultadas' => 0, 'recentes' => 0, 'falhas' => 0];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $txid) {
        $motivo = null;
        $r = pagamento_consultar_cobranca($pdo, $cfg, (string) $txid, $vagas, $site, $cfg_email, $motivo);
        if ($r !== null) {
            $resumo['consultadas']++;
        } elseif ($motivo === 'recente') {
            $resumo['recentes']++;
        } else {
            $resumo['falhas']++;
        }
    }
    return $resumo['consultadas'];
}

/**
 * Para o cron: consulta as cobranças que ainda podem receber um Pix sem ninguém com a página aberta — toda cobrança
 * ATIVA (vencida há no máximo 48 h) e as ATIVAS/CONCLUIDAS ainda não aplicadas de inscrições pendentes ou expiradas
 * nas últimas 48 h (a CONCLUIDA que já quitou a inscrição fica de fora: reaberta no painel, ela seria consultada
 * para sempre). Cada uma passa pelo mesmo limite de 10 s. Um erro numa cobrança não para as outras.
 * Devolve ['consultadas' => quantas o Sicoob respondeu (e foram aplicadas), 'pagas' => quantas inscrições viraram pagas].
 */
function pagamento_consultar_pendentes(PDO $pdo, array $cfg, array $vagas, string $site, ?array $cfg_email): array
{
    $st = $pdo->query("SELECT c.txid FROM cobrancas c JOIN inscricoes i ON i.id = c.ref_id
                       WHERE c.origem = 'inscricao' AND (
                             (c.status = 'ATIVA' AND (c.expira_em IS NULL OR c.expira_em > NOW() - INTERVAL 48 HOUR))
                          OR ((c.status = 'ATIVA' OR (c.status = 'CONCLUIDA' AND NOT (c.txid <=> i.pagamento_txid)))
                              AND (i.status = 'pendente'
                              OR (i.status = 'expirado' AND i.expira_em > NOW() - INTERVAL 48 HOUR))))
                       ORDER BY c.id");
    $res = ['consultadas' => 0, 'pagas' => 0];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $txid) {
        try {
            $r = pagamento_consultar_cobranca($pdo, $cfg, (string) $txid, $vagas, $site, $cfg_email);
        } catch (Throwable $e) {
            error_log('Pedal Solidário – cron: cobrança ' . $txid . ': ' . $e->getMessage());
            continue;
        }
        if ($r !== null) {
            $res['consultadas']++;
        }
        if (in_array($r, ['pago', 'pago_atrasado', 'sem_vaga'], true)) {
            $res['pagas']++;
        }
    }
    return $res;
}

/* ---------- Pix de teste do painel (R$ 0,01) ---------- */

/** Valor e validade do Pix de teste: um centavo, 10 minutos. */
const PIX_TESTE_VALOR    = 0.01;
const PIX_TESTE_SEGUNDOS = 600;

/**
 * Cria no Sicoob um Pix de teste de R$ 0,01 (para o admin conferir que o dinheiro cai na conta) e guarda em cobrancas
 * com origem 'pedido' e ref_id 0: nenhuma consulta de inscrição (página, cron, painel) olha para essas linhas.
 * Devolve a linha gravada ou o motivo curto. $txid só para os testes (por padrão um novo).
 */
function pagamento_pix_teste_criar(PDO $pdo, array $cfg, string $cpf, string $nome, ?string $txid = null)
{
    require_once __DIR__ . '/qrcode.php';
    $cpf  = preg_replace('/\D/', '', $cpf);
    $nome = mb_substr(trim(preg_replace('/\s+/u', ' ', $nome)), 0, 200);
    if (!cpf_valido($cpf)) {
        return 'informe um CPF válido de quem vai pagar';
    }
    if (mb_strlen($nome) < 3) {
        return 'informe o nome de quem vai pagar';
    }
    $txid = $txid ?? sicoob_txid();
    $r = sicoob_criar_cob($cfg, $txid, PIX_TESTE_VALOR, PIX_TESTE_SEGUNDOS, $cpf, $nome, 'Pix de teste do painel');
    $copia = is_array($r['dados']) ? sicoob_copia_cola($r['dados']) : null;
    if ($r['erro'] !== null || $copia === null) {
        error_log('Pedal Solidário – Pix de teste não gerado: ' . ($r['erro'] ?? 'resposta inesperada'));
        return $r['erro'] ?? 'resposta inesperada do Sicoob';
    }
    // consultado_em = agora: a primeira consulta só depois de 10 s (ninguém paga antes disso)
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status, copia_cola, qr_base64, expira_em, consultado_em)
                   VALUES (:t, 'pedido', 0, :v, :s, :c, :qr, NOW() + INTERVAL " . PIX_TESTE_SEGUNDOS . " SECOND, NOW())")
        ->execute([
            ':t'  => $txid,
            ':v'  => PIX_TESTE_VALOR,
            ':s'  => mb_substr((string) ($r['dados']['status'] ?? 'ATIVA'), 0, 40),
            ':c'  => $copia,
            ':qr' => qr_png_base64($copia),
        ]);
    return pagamento_pix_teste_ultimo($pdo) ?? 'Pix de teste não gravado';
}

/** O Pix de teste mais recente (linha de cobrancas) ou null. */
function pagamento_pix_teste_ultimo(PDO $pdo): ?array
{
    return $pdo->query("SELECT * FROM cobrancas WHERE origem = 'pedido' AND ref_id = 0 ORDER BY id DESC LIMIT 1")->fetch() ?: null;
}

/**
 * Pergunta ao Sicoob como está o Pix de teste e grava na linha de cobrancas (status, id fim a fim, valor, horário).
 * Nunca aplica em inscrição. No máximo a cada 10 s, como as outras cobranças. null = consultado; senão o motivo.
 */
function pagamento_pix_teste_consultar(PDO $pdo, array $cfg, string $txid): ?string
{
    $marca = $pdo->prepare("UPDATE cobrancas SET consultado_em = NOW()
                            WHERE txid = :t AND origem = 'pedido' AND ref_id = 0
                              AND (consultado_em IS NULL OR consultado_em < NOW() - INTERVAL 10 SECOND)");
    $marca->execute([':t' => $txid]);
    if ($marca->rowCount() === 0) {
        return 'Pix de teste não encontrado ou consultado há menos de 10 segundos';
    }
    $r = sicoob_consultar_cob($cfg, $txid);
    if ($r['http'] !== 200 || !is_array($r['dados'])) {
        return $r['erro'] ?? 'resposta inesperada do Sicoob';
    }
    $pix = array_values(array_filter((array) ($r['dados']['pix'] ?? []), 'is_array'));
    $valor_pago = null;
    if ($pix) {
        $valor_pago = round(array_sum(array_map(fn ($p) => (float) ($p['valor'] ?? 0), $pix)), 2);
    }
    pagamento_cobranca_registrar($pdo, $txid, (string) ($r['dados']['status'] ?? ''), $pix, $valor_pago);
    return null;
}
