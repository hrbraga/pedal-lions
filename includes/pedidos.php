<?php
/**
 * Pedidos da loja do evento: criar o pedido pendente e gerar o Pix do Sicoob (mesmo modelo da inscrição).
 * Toda consulta de pedido parte de `pedidos` e junta `cobrancas` (origem 'pedido'), nunca o contrário.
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

    $st = $pdo->prepare("SELECT COUNT(*) FROM pedidos WHERE cpf = :cpf AND status = 'pendente'");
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
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE codigo = :c');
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
