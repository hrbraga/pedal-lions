<?php
/**
 * Testes do painel de Pedidos da loja: motivo de não excluir, pagar à mão, cancelar, excluir e filtros da lista
 * (contra o Sicoob falso). Linhas de teste: nome "Teste PedPainel ...".
 * Rode com: C:\xampp\php\php -d extension=gd tests\pedidos_painel_test.php
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/pedidos.php';
require_once __DIR__ . '/../includes/email_pagamento.php';
require_once __DIR__ . '/mp_falso_util.php';

const PORTA_SICOOB = 25279;

$falhas = 0;
function confere(string $nome, $obtido, $esperado): void
{
    global $falhas;
    if ($obtido === $esperado) {
        echo "ok - $nome\n";
    } else {
        $falhas++;
        echo "FALHOU - $nome: esperado " . var_export($esperado, true) . ', obtido ' . var_export($obtido, true) . "\n";
    }
}

$pdo = db();
$pdo->exec("SET collation_connection = 'utf8mb4_unicode_ci'");

$cfg = ['client_id' => 'cliente-ppaintest', 'certificado' => '', 'senha' => '', 'chave_pix' => 'chave-teste',
        'api' => 'http://127.0.0.1:' . PORTA_SICOOB, 'auth' => 'http://127.0.0.1:' . PORTA_SICOOB . '/token', 'site' => 'https://site.test'];
$cfg_em = ['host' => '127.0.0.1', 'porta' => 25299, 'seguranca' => '', 'usuario' => 'contato@exemplo.test', 'senha' => 'x']; // SMTP inexistente
$proc = null;

function limpar(): void
{
    global $pdo;
    $pdo->exec("DELETE c FROM cobrancas c JOIN pedidos p ON c.origem = 'pedido' AND c.ref_id = p.id WHERE p.nome LIKE 'Teste PedPainel%'");
    $pdo->exec("DELETE i FROM pedido_itens i JOIN pedidos p ON p.id = i.pedido_id WHERE p.nome LIKE 'Teste PedPainel%'");
    $pdo->exec("DELETE FROM pedidos WHERE nome LIKE 'Teste PedPainel%'");
}
/** Limpa o banco e derruba o Sicoob falso. Idempotente; roda também em erro fatal ou exit. */
function encerrar(): void
{
    global $proc, $pdo;
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;
    try {
        limpar();
    } catch (Throwable $e) {
        try {
            $pdo = db();
            limpar();
        } catch (Throwable $e2) {
            echo "(limpeza do banco falhou: " . $e2->getMessage() . ")\n";
        }
    }
    if ($proc) {
        mp_falso_parar($proc, PORTA_SICOOB);
    }
    @unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
}
register_shutdown_function('encerrar');
@unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
@unlink(sys_get_temp_dir() . '/sicoob_token_' . sha1($cfg['client_id'] . '|' . $cfg['auth']) . '.json');
$proc = mp_falso_subir(PORTA_SICOOB, 'sicoob_falso.php');

/** Pedido de teste direto no banco. */
function novo(string $status, string $nome = 'Teste PedPainel', ?string $expira = null, string $cpf = '52998224725'): int
{
    global $pdo;
    static $n = 0;
    $n++;
    $cod = 'LPP' . str_pad((string) $n, 2, '0', STR_PAD_LEFT) . 'AB2';
    $pdo->prepare("INSERT INTO pedidos (codigo, nome, cpf, email, whatsapp, valor_total, status, expira_em, pago_em)
                   VALUES (:c, :n, :cpf, 'p@t.test', '43999990000', 50.00, :s, :e, :pg)")
        ->execute([':c' => $cod, ':n' => $nome . ' ' . $n, ':cpf' => $cpf, ':s' => $status, ':e' => $expira,
                   ':pg' => $status === 'pago' ? date('Y-m-d H:i:s') : null]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO pedido_itens (pedido_id, tipo, slug, nome, tamanho, qtd, valor_unit) VALUES (:p, 'produto', 'bandana', 'Bandana', '', 2, 25.00)")
        ->execute([':p' => $id]);
    return $id;
}
function cob(int $pid, string $status, ?string $expira, ?string $txid = null): string
{
    global $pdo;
    $txid ??= sicoob_txid();
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status, copia_cola, expira_em) VALUES (:t, 'pedido', :id, 50.00, :s, 'x', :e)")
        ->execute([':t' => $txid, ':id' => $pid, ':s' => $status, ':e' => $expira]);
    return $txid;
}
function ped(int $id): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: [];
}
function cob_status(string $txid): string
{
    global $pdo;
    $st = $pdo->prepare('SELECT status FROM cobrancas WHERE txid = :t');
    $st->execute([':t' => $txid]);
    return (string) $st->fetchColumn();
}
/** Cria a cobrança de verdade no Sicoob falso e no banco (ATIVA, vence em 1 h). */
function cob_real(int $pid): string
{
    global $cfg;
    $txid = sicoob_txid();
    sicoob_criar_cob($cfg, $txid, 50.00, 3600, '52998224725', 'Teste PedPainel', 'Pedido');
    return cob($pid, 'ATIVA', date('Y-m-d H:i:s', time() + 3600), $txid);
}

limpar();
try {
    $futuro = date('Y-m-d H:i:s', time() + 3600);
    $passado = date('Y-m-d H:i:s', time() - 3600);
    $antigo = date('Y-m-d H:i:s', time() - 86400 * 3);

    // ---- pedido_motivo_nao_excluir ----
    $id = novo('pendente', 'Teste PedPainel', $futuro);
    confere('excluir: pendente dentro do prazo não pode', str_contains((string) pedido_motivo_nao_excluir($pdo, ped($id)), 'ainda pode ser pago'), true);
    $id = novo('expirado', 'Teste PedPainel', $passado);
    confere('excluir: expirado sem cobrança pode', pedido_motivo_nao_excluir($pdo, ped($id)), null);
    $id = novo('expirado', 'Teste PedPainel', $passado);
    cob($id, 'CONCLUIDA', $passado);
    confere('excluir: Pix pago não pode', str_contains((string) pedido_motivo_nao_excluir($pdo, ped($id)), 'Pix pago'), true);
    $id = novo('expirado', 'Teste PedPainel', $passado);
    cob($id, 'ATIVA', $passado);
    confere('excluir: ATIVA vencida há menos de 48 h não pode', str_contains((string) pedido_motivo_nao_excluir($pdo, ped($id)), '48 h'), true);
    $id = novo('expirado', 'Teste PedPainel', $antigo);
    cob($id, 'ATIVA', $antigo);
    confere('excluir: ATIVA vencida há mais de 48 h pode', pedido_motivo_nao_excluir($pdo, ped($id)), null);
    $id = novo('cancelado', 'Teste PedPainel', $passado);
    cob($id, 'REMOVIDA_PELO_USUARIO_RECEBEDOR', $passado);
    confere('excluir: cobrança removida pode', pedido_motivo_nao_excluir($pdo, ped($id)), null);
    $id = novo('cancelado', 'Teste PedPainel', $passado);
    $pdo->prepare('UPDATE pedidos SET pago_em = NOW() WHERE id = :id')->execute([':id' => $id]);
    confere('excluir: já pago (mesmo cancelado) não pode', str_contains((string) pedido_motivo_nao_excluir($pdo, ped($id)), 'Cancelar'), true);
    // cobrança de outro pedido / ref_id 0 não conta
    $id = novo('expirado', 'Teste PedPainel', $antigo);
    cob(0, 'ATIVA', $futuro);
    confere('excluir: cobrança ref_id=0 é ignorada', pedido_motivo_nao_excluir($pdo, ped($id)), null);
    $pdo->exec("DELETE FROM cobrancas WHERE origem = 'pedido' AND ref_id = 0 AND copia_cola = 'x'");

    // ---- pagar à mão ----
    $id = novo('pendente', 'Teste PedPainel', $futuro);
    $txid = cob_real($id);
    confere('pagar: forma inválida recusada', pedido_pagar_manual($pdo, $id, 'bitcoin', 'https://site.test', $cfg_em, $cfg) !== null, true);
    confere('pagar: continua pendente', ped($id)['status'], 'pendente');
    confere('pagar: sem erro', pedido_pagar_manual($pdo, $id, 'dinheiro', 'https://site.test', $cfg_em, $cfg), null);
    $p = ped($id);
    confere('pagar: pago, forma, pago_em', [$p['status'], $p['pagamento_forma'], $p['pago_em'] !== null], ['pago', 'dinheiro', true]);
    confere('pagar: cobrança ativa cancelada no banco', cob_status($txid) !== 'ATIVA', true);
    confere('pagar: cobrança cancelada no Sicoob falso', str_starts_with((string) (sicoob_consultar_cob($cfg, $txid)['dados']['status'] ?? ''), 'REMOVIDA'), true);
    confere('pagar: já pago recusa', pedido_pagar_manual($pdo, $id, 'dinheiro', 'https://site.test', $cfg_em, $cfg) !== null, true);
    confere('pagar: inexistente recusa', pedido_pagar_manual($pdo, 999999999, 'dinheiro', 'https://site.test', $cfg_em, $cfg) !== null, true);
    // pedido expirado que pagou por fora também vira pago
    $id = novo('expirado', 'Teste PedPainel', $passado);
    confere('pagar: expirado vira pago', [pedido_pagar_manual($pdo, $id, 'pix_sicoob', 'https://site.test', $cfg_em, $cfg), ped($id)['status']], [null, 'pago']);

    // ---- cancelar ----
    $id = novo('pendente', 'Teste PedPainel', $futuro);
    $txid = cob_real($id);
    confere('cancelar: sem erro', pedido_cancelar($pdo, $id, 'https://site.test', $cfg_em, $cfg), null);
    confere('cancelar: status', ped($id)['status'], 'cancelado');
    confere('cancelar: Pix ativo cancelado', cob_status($txid) !== 'ATIVA', true);
    $id = novo('pago', 'Teste PedPainel');
    confere('cancelar: pedido pago pode ser cancelado', [pedido_cancelar($pdo, $id, 'https://site.test', $cfg_em, $cfg), ped($id)['status']], [null, 'cancelado']);
    confere('cancelar: pago_em preservado (financeiro)', ped($id)['pago_em'] !== null, true);
    confere('cancelar: já cancelado recusa', pedido_cancelar($pdo, $id, 'https://site.test', $cfg_em, $cfg) !== null, true);

    // ---- excluir ----
    $id = novo('expirado', 'Teste PedPainel', $antigo);
    confere('excluir: sem erro', pedido_excluir($pdo, $id), null);
    confere('excluir: pedido e itens sumiram', [ped($id), (int) $pdo->query("SELECT COUNT(*) FROM pedido_itens WHERE pedido_id = $id")->fetchColumn()], [[], 0]);
    $id = novo('pendente', 'Teste PedPainel', $futuro);
    confere('excluir: recusado dentro do prazo', [pedido_excluir($pdo, $id) !== null, ped($id) !== []], [true, true]);
    confere('excluir: inexistente recusa', pedido_excluir($pdo, 999999999) !== null, true);

    // ---- filtros da lista ----
    $a = novo('pago', 'Teste PedPainel Zeferino', null, '39053344705');
    $b = novo('pendente', 'Teste PedPainel Outra', $futuro, '11144477735');
    $cod_a = (string) ped($a)['codigo'];
    $achar = function (array $get) use ($pdo): array {
        [$onde, $params] = pedidos_filtros($get);
        $st = $pdo->prepare("SELECT id FROM pedidos $onde");
        $st->execute($params);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    };
    confere('filtro: sem filtros vazio', pedidos_filtros([])[0], '');
    confere('filtro: nome', array_values(array_intersect($achar(['q' => 'Zeferino']), [$a, $b])), [$a]);
    confere('filtro: CPF com máscara', array_values(array_intersect($achar(['q' => '390.533.447-05']), [$a, $b])), [$a]);
    confere('filtro: código', array_values(array_intersect($achar(['q' => $cod_a]), [$a, $b])), [$a]);
    confere('filtro: status', array_values(array_intersect($achar(['status' => 'pendente']), [$a, $b])), [$b]);
    confere('filtro: status inválido ignorado', pedidos_filtros(['status' => 'xx'])[2]['status'], '');
    confere('filtro: % é literal', $achar(['q' => 'Zef%ino']), []);
} finally {
    encerrar();
}

echo $falhas === 0 ? "\nTudo certo\n" : "\n$falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
