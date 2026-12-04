<?php
/**
 * Pedidos da loja do evento: criar o pedido pendente, gerar o Pix do Sicoob e confirmar o pagamento (mesmo modelo
 * da inscrição, sem vagas). Toda consulta de pedido parte de `pedidos` e junta `cobrancas` (origem 'pedido'), nunca
 * o contrário: cobranças antigas com ref_id = 0 (Pix de teste) ficam de fora de tudo.
 */
require_once __DIR__ . '/funcoes.php';
require_once __DIR__ . '/loja.php';
require_once __DIR__ . '/pagamento.php';
require_once __DIR__ . '/sicoob.php';

/** Máximos do anti-abuso: pedidos pendentes por CPF e pedidos por IP na última hora. */
const PEDIDO_MAX_PENDENTES_CPF = 3;
const PEDIDO_MAX_POR_IP_HORA   = 10;

/**
 * Cria o pedido pendente e seus itens numa transação. Preço e comissão vêm do catálogo ($ev), nunca do formulário.
 * $dados = ['nome','cpf','email','whatsapp','site'(isca)]; $linhas = [['tipo','slug','tamanho','qtd'], ...].
 * Devolve ['id','codigo'] ou ['erro' => texto curto para o público]. Não exige configuração do Sicoob.
 */
function pedido_criar(PDO $pdo, array $dados, array $linhas, array $ev, string $ip): array
{
    if (trim((string) ($dados['site'] ?? '')) !== '') {
        return ['erro' => 'Não foi possível enviar o pedido.']; // isca preenchida: recusa sem gravar nada
    }
    if (!loja_aberta($ev, date('Y-m-d'))) {
        return ['erro' => 'A loja está fechada no momento.'];
    }
    $nome  = trim(preg_replace('/\s+/u', ' ', (string) ($dados['nome'] ?? '')));
    $cpf   = so_digitos((string) ($dados['cpf'] ?? ''));
    $email = trim((string) ($dados['email'] ?? ''));
    $whats = substr(so_digitos((string) ($dados['whatsapp'] ?? '')), 0, 20);
    if (mb_strlen($nome) < 3 || mb_strlen($nome) > 200) {
        return ['erro' => 'Informe o seu nome completo.'];
    }
    if (!cpf_valido($cpf)) {
        return ['erro' => 'CPF inválido.'];
    }
    if (mb_strlen($email) > 200 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['erro' => 'E-mail inválido.'];
    }
    $carrinho = loja_carrinho($linhas, loja_catalogo($ev), camiseta_comissao_pct($ev['camiseta'] ?? []));
    if ($carrinho['erro'] !== null) {
        return ['erro' => $carrinho['erro']];
    }

    // Só os que ainda podem ser pagos: pendente com o prazo vencido (o cron ainda não marcou expirado) não conta
    $st = $pdo->prepare("SELECT COUNT(*) FROM pedidos WHERE cpf = :cpf AND status = 'pendente' AND expira_em > NOW()");
    $st->execute([':cpf' => $cpf]);
    if ((int) $st->fetchColumn() >= PEDIDO_MAX_PENDENTES_CPF) {
        return ['erro' => 'Este CPF já tem pedidos aguardando pagamento. Pague ou aguarde o prazo deles para fazer outro.'];
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM pedidos WHERE ip = :ip AND criado_em > (NOW() - INTERVAL 1 HOUR)');
    $st->execute([':ip' => substr($ip, 0, 45)]);
    if ((int) $st->fetchColumn() >= PEDIDO_MAX_POR_IP_HORA) {
        return ['erro' => 'Muitos pedidos em pouco tempo. Tente de novo mais tarde.'];
    }

    $insc = pagamento_cpf_ativo($pdo, $cpf);
    try {
        $pdo->beginTransaction();
        $ins = $pdo->prepare("INSERT INTO pedidos (codigo, nome, cpf, email, whatsapp, inscricao_id, valor_total, valor_comissao,
                                  status, expira_em, ip)
                              VALUES (:codigo, :nome, :cpf, :email, :whats, :insc, :total, :com, 'pendente',
                                  NOW() + INTERVAL " . (int) PAGAMENTO_PRAZO_HORAS . " HOUR, :ip)");
        $id = 0;
        $codigo = '';
        for ($t = 0; $t < 5 && $id === 0; $t++) {
            $codigo = loja_codigo();
            try {
                $ins->execute([':codigo' => $codigo, ':nome' => $nome, ':cpf' => $cpf, ':email' => $email, ':whats' => $whats,
                               ':insc' => $insc ? (int) $insc['id'] : null, ':total' => $carrinho['total'],
                               ':com' => $carrinho['comissao'], ':ip' => substr($ip, 0, 45)]);
                $id = (int) $pdo->lastInsertId();
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) { // só repete se o código já existe
                    throw $e;
                }
            }
        }
        if ($id === 0) {
            throw new RuntimeException('código do pedido repetido várias vezes');
        }
        $it = $pdo->prepare('INSERT INTO pedido_itens (pedido_id, tipo, slug, nome, tamanho, qtd, valor_unit, comissao_unit)
                             VALUES (:p, :tipo, :slug, :nome, :tam, :qtd, :v, :c)');
        foreach ($carrinho['itens'] as $i) {
            $it->execute([':p' => $id, ':tipo' => $i['tipo'], ':slug' => $i['slug'], ':nome' => mb_substr($i['nome'], 0, 120),
                          ':tam' => $i['tamanho'], ':qtd' => $i['qtd'], ':v' => $i['valor_unit'], ':c' => $i['comissao_unit']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Pedal Solidário – pedido não gravado: ' . $e->getMessage());
        return ['erro' => 'Não foi possível registrar o pedido agora. Tente de novo em instantes.'];
    }
    return ['id' => $id, 'codigo' => $codigo];
}

/** Pix ainda válido (ATIVA e dentro do prazo) do pedido, ou null. */
function pedido_pix_atual(PDO $pdo, int $pedido_id): ?array
{
    $st = $pdo->prepare("SELECT c.copia_cola, c.qr_base64, c.expira_em FROM pedidos p
                         JOIN cobrancas c ON c.origem = 'pedido' AND c.ref_id = p.id
                         WHERE p.id = :id AND c.status = 'ATIVA'
                           AND c.copia_cola IS NOT NULL AND (c.expira_em IS NULL OR c.expira_em > NOW())
                         ORDER BY c.id DESC LIMIT 1");
    $st->execute([':id' => $pedido_id]);
    return $st->fetch() ?: null;
}

/**
 * Cria no Sicoob a cobrança Pix do pedido pendente, vencendo junto com ele. null = criada (ou já havia uma válida);
 * senão o motivo curto. Uma geração por pedido de cada vez (GET_LOCK); se o Sicoob falhar, nada é gravado.
 */
function pedido_gerar_pix(PDO $pdo, array $cfg, int $pedido_id, int $espera = 20): ?string
{
    $nome = 'pedal_solidario_pedido_' . $pedido_id;
    $st = $pdo->prepare('SELECT GET_LOCK(:n, :s)');
    $st->execute([':n' => $nome, ':s' => $espera]);
    if ((int) $st->fetchColumn() !== 1) {
        return 'o Pix deste pedido já está sendo gerado; tente de novo em instantes';
    }
    try {
        return pedido_gerar_pix_travado($pdo, $cfg, $pedido_id);
    } finally {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => $nome]);
        } catch (Throwable $e) {
            // a trava também se solta sozinha quando a conexão fecha
        }
    }
}

/** O trabalho de pedido_gerar_pix, já com a trava do pedido. */
function pedido_gerar_pix_travado(PDO $pdo, array $cfg, int $pedido_id): ?string
{
    require_once __DIR__ . '/qrcode.php';
    $st = $pdo->prepare('SELECT *, expira_em > NOW() AS no_prazo, TIMESTAMPDIFF(SECOND, NOW(), expira_em) AS segundos
                         FROM pedidos WHERE id = :id');
    $st->execute([':id' => $pedido_id]);
    $ped = $st->fetch();
    if (!$ped || $ped['status'] !== 'pendente') {
        return 'pedido não está pendente';
    }
    if (empty($ped['expira_em']) || !(int) $ped['no_prazo']) {
        return 'o prazo de pagamento terminou';
    }
    if (pedido_pix_atual($pdo, $pedido_id) !== null) {
        return null;
    }
    $txid = sicoob_txid();
    $r = sicoob_criar_cob($cfg, $txid, (float) $ped['valor_total'], max(1, (int) $ped['segundos']),
                          (string) $ped['cpf'], mb_substr(trim((string) $ped['nome']), 0, 200), 'Pedido ' . $ped['codigo']);
    $copia = is_array($r['dados']) ? sicoob_copia_cola($r['dados']) : null;
    if ($r['erro'] !== null || $copia === null) {
        error_log('Pedal Solidário – Pix do pedido ' . $ped['codigo'] . ' não gerado: ' . ($r['erro'] ?? 'resposta inesperada'));
        return $r['erro'] ?? 'resposta inesperada do Sicoob';
    }
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status, copia_cola, qr_base64, expira_em)
                   VALUES (:t, 'pedido', :id, :v, :s, :c, :qr, :exp)")
        ->execute([
            ':t'   => $txid,
            ':id'  => $pedido_id,
            ':v'   => round((float) $ped['valor_total'], 2),
            ':s'   => mb_substr((string) ($r['dados']['status'] ?? 'ATIVA'), 0, 40),
            ':c'   => $copia,
            ':qr'  => qr_png_base64($copia),
            ':exp' => $ped['expira_em'],
        ]);
    return null;
}

/** Pedido pelo código (com 'itens'), ou null se o formato não confere ou não existe. */
function pedido_por_codigo(PDO $pdo, string $codigo): ?array
{
    if (!preg_match('/^L[A-Z0-9]{7}$/', $codigo)) {
        return null;
    }
    $st = $pdo->prepare('SELECT p.*, i.status AS inscricao_status FROM pedidos p LEFT JOIN inscricoes i ON i.id = p.inscricao_id WHERE p.codigo = :c');
    $st->execute([':c' => $codigo]);
    $ped = $st->fetch();
    if (!$ped) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM pedido_itens WHERE pedido_id = :id ORDER BY id');
    $st->execute([':id' => $ped['id']]);
    $ped['itens'] = $st->fetchAll();
    return $ped;
}

/** Pedido pendente com o prazo vencido vira 'expirado'. Devolve quantos. */
function pedidos_expirar(PDO $pdo): int
{
    return $pdo->exec("UPDATE pedidos SET status = 'expirado' WHERE status = 'pendente' AND expira_em IS NOT NULL AND expira_em <= NOW()");
}

/** Acrescenta um destaque ao pedido para o painel (" · " entre eles), sem repetir o mesmo texto. */
function pedido_alertar(PDO $pdo, int $id, string $texto): void
{
    $st = $pdo->prepare('SELECT pagamento_alerta FROM pedidos WHERE id = :id');
    $st->execute([':id' => $id]);
    $atual = (string) $st->fetchColumn();
    if ($atual !== '' && str_contains($atual, $texto)) {
        return;
    }
    $novo = mb_substr($atual === '' ? $texto : $atual . ' · ' . $texto, 0, 255);
    $pdo->prepare('UPDATE pedidos SET pagamento_alerta = :a WHERE id = :id')->execute([':a' => $novo, ':id' => $id]);
}

/** O prazo do fornecedor (fim do dia de camiseta.prazo_iso) já passou? Sem prazo = não. */
function pedido_depois_prazo_fornecedor(array $ev): bool
{
    $prazo = (string) ($ev['camiseta']['prazo_iso'] ?? '');
    return $prazo !== '' && date('Y-m-d') > $prazo;
}

/**
 * Aplica uma cobrança de pedido como a API do Sicoob a descreve (txid, status, pix[]; quem chama já consultou a API).
 * O pedido é achado partindo de `pedidos` (cobrança sem pedido, como ref_id = 0, devolve 'desconhecido').
 * Devolve: pago, pago_atrasado, duplicidade, vinculado, repetido, estornado, valor_divergente, atualizado ou desconhecido.
 * Mesmas regras de dinheiro da inscrição, sem vagas: a linha do pedido é travada (FOR UPDATE) e o status CONCLUIDA só
 * é gravado na mesma transação que decide o destino do dinheiro; se algo falhar antes, a cobrança continua ATIVA e a
 * próxima consulta tenta de novo. Expirado que recebe o Pix vira pago com alerta ("pago depois do prazo"); confirmado
 * depois do prazo do fornecedor (camiseta.prazo_iso), o alerta diz isso. Cancelado que recebe Pix: alerta, não muda.
 * Ao virar pago, o pedido liga de novo à inscrição ativa do CPF (a pessoa pode ter se inscrito depois).
 * $ev = evento() se null. Lança só se o banco falhar.
 */
function pedido_cobranca_aplicar(PDO $pdo, array $cob, string $site, ?array $cfg_email, ?array $ev = null): string
{
    require_once __DIR__ . '/email_pagamento.php';
    $txid = (string) ($cob['txid'] ?? '');
    if ($txid === '') {
        return 'desconhecido';
    }
    $st = $pdo->prepare("SELECT p.id, p.status, p.valor_total, p.pagamento_txid FROM pedidos p
                         JOIN cobrancas c ON c.origem = 'pedido' AND c.ref_id = p.id
                         WHERE c.txid = :t");
    $st->execute([':t' => $txid]);
    $ped = $st->fetch();
    if (!$ped) {
        return 'desconhecido';
    }
    $id     = (int) $ped['id'];
    $status = (string) ($cob['status'] ?? '');
    [$pix, $valor_pago, $devolvido] = pagamento_pix_resumo($cob);
    if ($devolvido) {
        $resultado = 'atualizado';
        if ((string) $ped['pagamento_txid'] === $txid) {
            pedido_alertar($pdo, $id, 'estornado no Sicoob');
            $resultado = 'estornado';
        }
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
        return $resultado;
    }
    if ($status !== 'CONCLUIDA') {
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
        return 'atualizado';
    }
    if (abs((float) $valor_pago - (float) $ped['valor_total']) > 0.004) {
        error_log('Pedal Solidário – cobrança ' . $txid . ' do pedido paga com valor ' . ($valor_pago ?? '?') . ' diferente do total ' . $ped['valor_total']);
        pedido_alertar($pdo, $id, 'pagamento com valor diferente — conferir no Sicoob (' . $txid . ')'); // alerta antes de marcar paga
        pagamento_cobranca_registrar($pdo, $txid, $status, $pix, $valor_pago);
        return 'valor_divergente';
    }

    $ev = $ev ?? evento();
    $resultado = 'repetido';
    $atual = [];
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT status, cpf, pagamento_txid, pagamento_forma, pagamento_alerta, email_pago_em FROM pedidos WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $id]);
        $atual = $st->fetch();
        if (!$atual) {
            throw new RuntimeException('pedido ' . $id . ' sumiu durante a confirmação'); // a cobrança continua como estava
        }
        if ((string) $atual['pagamento_txid'] === $txid) {
            $resultado = 'repetido';
        } elseif (in_array($atual['status'], ['pendente', 'expirado'], true)) {
            // O dinheiro entrou: vira pago de qualquer jeito; liga à inscrição ativa do CPF de agora (ou a nenhuma)
            $insc = pagamento_cpf_ativo($pdo, (string) $atual['cpf']);
            $pdo->prepare("UPDATE pedidos SET status = 'pago', pago_em = NOW(), pagamento_txid = :t, inscricao_id = :i WHERE id = :id")
                ->execute([':t' => $txid, ':i' => $insc ? (int) $insc['id'] : null, ':id' => $id]);
            $atrasado   = $atual['status'] === 'expirado';
            $fornecedor = pedido_depois_prazo_fornecedor($ev);
            if ($atrasado && $fornecedor) {
                pedido_alertar($pdo, $id, 'pago depois do prazo e depois do prazo do fornecedor — incluir no pedido ao fornecedor ou devolver o Pix');
            } elseif ($fornecedor) {
                pedido_alertar($pdo, $id, 'pago depois do prazo do fornecedor — incluir no pedido ao fornecedor ou devolver o Pix');
            } elseif ($atrasado) {
                pedido_alertar($pdo, $id, 'pago depois do prazo');
            }
            $resultado = $atrasado ? 'pago_atrasado' : 'pago';
        } elseif ($atual['status'] === 'pago' && (string) $atual['pagamento_txid'] === '' && $atual['pagamento_forma'] === 'pix_sicoob') {
            // Pago à mão como "Pix Sicoob": é esta a cobrança, não uma duplicidade (some o alerta de duplicidade dela)
            $pdo->prepare('UPDATE pedidos SET pagamento_txid = :t, pagamento_alerta = :a WHERE id = :id')
                ->execute([':t' => $txid, ':a' => pagamento_alerta_sem_duplicidade($atual['pagamento_alerta'], $txid), ':id' => $id]);
            $resultado = 'vinculado';
        } elseif ($atual['status'] === 'cancelado') {
            pedido_alertar($pdo, $id, 'Pix pago em pedido cancelado — devolver o dinheiro (Sicoob ' . $txid . ')');
            $resultado = 'duplicidade';
        } else {
            pedido_alertar($pdo, $id, 'pagamento em duplicidade — devolver o dinheiro (Sicoob ' . $txid . ')');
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
    }

    if (in_array($resultado, ['pago', 'pago_atrasado'], true)) {
        pedido_cancelar_pix_pendentes($pdo, sicoob_config(), $id, $txid, $site, $cfg_email, $ev); // o QR antigo não pode ser pago de novo
        if (empty($atual['email_pago_em'])) {
            email_pedido_pago_enviar($pdo, $id, $site, $cfg_email, $ev); // falha fica em email_pago_erro; o pagamento continua confirmado
        }
    }
    return $resultado;
}

/**
 * Cancela no Sicoob as cobranças ainda ATIVAS do pedido (já pago ou cancelado), para o comprador não pagar duas vezes.
 * Se o Sicoob recusar porque a cobrança acabou de ser paga, consulta e aplica (vira pago ou alerta de duplicidade) com
 * $site, $cfg_email e $ev de quem chamou ($site null = o do pedido atual; $ev null = o do evento). $cfg_email vai
 * como veio: null = não manda e-mail (quem está no topo — página, cron, painel — passa email_config()).
 * Devolve quantas cancelou; nunca lança.
 */
function pedido_cancelar_pix_pendentes(PDO $pdo, ?array $cfg, int $pedido_id, string $exceto_txid = '',
                                       ?string $site = null, ?array $cfg_email = null, ?array $ev = null): int
{
    if (!$cfg) {
        return 0;
    }
    $cancelados = 0;
    try {
        $st = $pdo->prepare("SELECT c.txid FROM pedidos p JOIN cobrancas c ON c.origem = 'pedido' AND c.ref_id = p.id
                             WHERE p.id = :id AND c.status = 'ATIVA' AND c.txid <> :exceto ORDER BY c.id");
        $st->execute([':id' => $pedido_id, ':exceto' => $exceto_txid]);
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
                pedido_cobranca_aplicar($pdo, ['txid' => $txid] + $c['dados'], $site ?? email_site_base($_SERVER),
                                        $cfg_email, $ev);
            } else {
                error_log('Pedal Solidário – Pix ' . $txid . ' do pedido não cancelado: ' . ($r['erro'] ?? $c['erro'] ?? 'resposta inesperada'));
            }
        }
    } catch (Throwable $e) {
        error_log('Pedal Solidário – cancelar Pix pendentes do pedido ' . $pedido_id . ': ' . $e->getMessage());
    }
    return $cancelados;
}

/**
 * A página do pedido (e o "Consultar agora" do painel) consulta no Sicoob as cobranças do pedido, cada uma no máximo a
 * cada 10 s, e aplica o resultado (mesmas regras de pagamento_consultar):
 * - pendente ou expirado, ou pago à mão como "Pix Sicoob" ainda sem cobrança ligada: as ATIVAS e as CONCLUIDAS;
 * - outros (pago, cancelado): só as ATIVAS que sobraram, para um Pix pago depois virar alerta.
 * Devolve quantas o Sicoob respondeu. Em $resumo: ['consultadas','recentes','falhas'].
 */
function pedido_consultar(PDO $pdo, array $cfg, array $pedido, string $site, ?array $cfg_email, ?array &$resumo = null): int
{
    $status = (string) ($pedido['status'] ?? '');
    $pix_manual = $status === 'pago' && (string) ($pedido['pagamento_txid'] ?? '') === ''
                  && ($pedido['pagamento_forma'] ?? '') === 'pix_sicoob';
    $com_concluidas = $pix_manual || in_array($status, ['pendente', 'expirado'], true);
    $st = $pdo->prepare("SELECT c.txid FROM pedidos p JOIN cobrancas c ON c.origem = 'pedido' AND c.ref_id = p.id
                         WHERE p.id = :id AND (c.status = 'ATIVA' OR (:concl = 1 AND c.status = 'CONCLUIDA'))
                         ORDER BY c.id");
    $st->execute([':id' => (int) ($pedido['id'] ?? 0), ':concl' => $com_concluidas ? 1 : 0]);
    $resumo = ['consultadas' => 0, 'recentes' => 0, 'falhas' => 0];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $txid) {
        $motivo = null;
        $r = pagamento_consultar_cobranca($pdo, $cfg, (string) $txid, [], $site, $cfg_email, $motivo);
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

/* ---------- Painel: filtros da lista e ações sobre o pedido ---------- */

/** Situações do pedido e seus rótulos (filtro e selo no painel). */
const PEDIDO_STATUS_ROTULOS = ['pendente' => 'Pendente', 'pago' => 'Pago', 'cancelado' => 'Cancelado', 'expirado' => 'Expirado'];

/**
 * Filtros da lista de pedidos: busca por nome, e-mail, código ou CPF (só dígitos) e situação.
 * Devolve [cláusula WHERE ('' sem filtro), parâmetros, valores normalizados].
 */
function pedidos_filtros(array $get): array
{
    $q = mb_substr(trim((string) ($get['q'] ?? '')), 0, 100);
    $status = (string) ($get['status'] ?? '');
    if (!isset(PEDIDO_STATUS_ROTULOS[$status])) {
        $status = '';
    }
    $onde = [];
    $params = [];
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $partes = ['nome LIKE :q1', 'email LIKE :q2', 'codigo LIKE :q3'];
        $params += [':q1' => $like, ':q2' => $like, ':q3' => $like];
        $digitos = so_digitos($q);
        if ($digitos !== '') {
            $partes[] = 'cpf LIKE :q4';
            $params[':q4'] = '%' . $digitos . '%';
        }
        $onde[] = '(' . implode(' OR ', $partes) . ')';
    }
    if ($status !== '') {
        $onde[] = 'status = :status';
        $params[':status'] = $status;
    }
    return [$onde ? 'WHERE ' . implode(' AND ', $onde) : '', $params, ['q' => $q, 'status' => $status]];
}

/**
 * Por que o pedido não pode ser excluído (texto para o painel), ou null se pode. Mesmas regras da inscrição: pedido já
 * pago, Pix pago no Sicoob, ainda dentro do prazo, ou Pix ATIVO vencido há menos de 48 h (um Pix pago no último minuto
 * só aparece numa consulta). Só as cobranças deste pedido contam (nunca as antigas com ref_id = 0).
 */
function pedido_motivo_nao_excluir(PDO $pdo, array $pedido): ?string
{
    $id = (int) $pedido['id'];
    if (($pedido['status'] ?? '') === 'pago' || !empty($pedido['pago_em'])) {
        return 'Este pedido já foi pago e não pode ser excluído (o valor está no financeiro). Use Cancelar.';
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM cobrancas WHERE origem = 'pedido' AND ref_id = :id AND status = 'CONCLUIDA'");
    $st->execute([':id' => $id]);
    if ((int) $st->fetchColumn() > 0) {
        return 'Este pedido tem Pix pago no Sicoob e não pode ser excluído. Use Cancelar.';
    }
    if (($pedido['status'] ?? '') === 'pendente' && !empty($pedido['expira_em']) && strtotime((string) $pedido['expira_em']) > time()) {
        return 'Este pedido ainda pode ser pago pelo Pix até ' . date('d/m \à\s H\hi', strtotime((string) $pedido['expira_em']))
            . '. Use Cancelar ou aguarde o prazo.';
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM cobrancas WHERE origem = 'pedido' AND ref_id = :id AND status = 'ATIVA'
                           AND (expira_em IS NULL OR expira_em > NOW() - INTERVAL 48 HOUR)");
    $st->execute([':id' => $id]);
    if ((int) $st->fetchColumn() > 0) {
        return 'Este pedido tem Pix do Sicoob vencido há menos de 48 h, que ainda pode ter sido pago no último minuto. '
            . 'Use "Consultar agora" para conferir e Cancelar em vez de excluir.';
    }
    return null;
}

/**
 * Marca o pedido como pago à mão (forma de PAGAMENTO_FORMAS) e cancela o Pix ativo do Sicoob. Não manda e-mail
 * (quem chama decide). Devolve null se marcou, ou o motivo de não ter marcado.
 */
function pedido_pagar_manual(PDO $pdo, int $id, string $forma, string $site, ?array $cfg_email, ?array $cfg_sicoob): ?string
{
    if (!isset(PAGAMENTO_FORMAS[$forma])) {
        return 'Escolha a forma de pagamento.';
    }
    // Condicional no UPDATE: dois cliques ao mesmo tempo marcam uma vez só
    $st = $pdo->prepare("UPDATE pedidos SET status = 'pago', pago_em = COALESCE(pago_em, NOW()), pagamento_forma = :f
                         WHERE id = :id AND status <> 'pago'");
    $st->execute([':f' => $forma, ':id' => $id]);
    if ($st->rowCount() === 0) {
        return 'Pedido não encontrado ou já pago.';
    }
    // Pagou por fora: o Pix do site deixa de valer (se já tinha sido pago, é aplicado e vira alerta de duplicidade)
    pedido_cancelar_pix_pendentes($pdo, $cfg_sicoob, $id, '', $site, $cfg_email);
    return null;
}

/** Cancela o pedido (mesmo já pago: a devolução é feita pela organização) e o Pix ativo. null = cancelou. */
function pedido_cancelar(PDO $pdo, int $id, string $site, ?array $cfg_email, ?array $cfg_sicoob): ?string
{
    $st = $pdo->prepare("UPDATE pedidos SET status = 'cancelado' WHERE id = :id AND status <> 'cancelado'");
    $st->execute([':id' => $id]);
    if ($st->rowCount() === 0) {
        return 'Pedido não encontrado ou já cancelado.';
    }
    pedido_cancelar_pix_pendentes($pdo, $cfg_sicoob, $id, '', $site, $cfg_email);
    return null;
}

/** Exclui o pedido, os itens e as cobranças dele, se pedido_motivo_nao_excluir permitir. null = excluiu. */
function pedido_excluir(PDO $pdo, int $id): ?string
{
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE id = :id');
    $st->execute([':id' => $id]);
    $ped = $st->fetch();
    if (!$ped) {
        return 'Pedido não encontrado.';
    }
    if ($motivo = pedido_motivo_nao_excluir($pdo, $ped)) {
        return $motivo;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM cobrancas WHERE origem = 'pedido' AND ref_id = :id")->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM pedido_itens WHERE pedido_id = :id')->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM pedidos WHERE id = :id')->execute([':id' => $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return null;
}
