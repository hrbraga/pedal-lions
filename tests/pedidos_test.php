<?php
/**
 * Testes de criar pedido da loja e gerar o Pix do Sicoob (contra o Sicoob falso). Linhas de teste: nome "Teste Pedido ...".
 * Rode com: C:\xampp\php\php -d extension=gd tests\pedidos_test.php
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/pedidos.php';
require_once __DIR__ . '/mp_falso_util.php';

const PORTA_SICOOB = 25276; // Sicoob falso
const PORTA_MORTA  = 25298; // ninguém escuta: "Sicoob fora do ar"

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

/** CPF válido a partir de 9 dígitos-base (calcula os dois verificadores). */
function cpf_de(string $base9): string
{
    $d = $base9;
    for ($n = 9; $n <= 10; $n++) {
        $s = 0;
        for ($i = 0; $i < $n; $i++) {
            $s += (int) $d[$i] * ($n + 1 - $i);
        }
        $d .= (string) (($s * 10 % 11) % 10);
    }
    return $d;
}

$pdo = db();
$pdo->exec("SET collation_connection = 'utf8mb4_unicode_ci'");

$ev = [
    'camiseta' => ['modelos' => [['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => 130.00, 'comissao' => true]],
                   'comissao_pct' => 10, 'prazo_iso' => date('Y-m-d', time() + 86400 * 30), 'tamanhos' => ['P', 'M', 'G']],
    'loja' => ['ativa' => true, 'produtos' => [
        ['slug' => 'bandana', 'nome' => 'Bandana', 'valor' => 25.50, 'foto' => '', 'tamanhos' => [], 'comissao' => false]]],
];
$linhas = [['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 1], ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 2]];
$IP = '203.0.113.77';
$cpf_base = 700000000;
function dados(array $extra = []): array
{
    global $cpf_base;
    $cpf_base++;
    return $extra + ['nome' => 'Teste Pedido ' . $cpf_base, 'cpf' => cpf_de((string) $cpf_base), 'email' => 'p@t.test', 'whatsapp' => '(43) 99999-0000', 'site' => ''];
}
function limpar(): void
{
    global $pdo;
    $pdo->exec("DELETE c FROM cobrancas c JOIN pedidos p ON c.origem = 'pedido' AND c.ref_id = p.id WHERE p.nome LIKE 'Teste Pedido%'");
    $pdo->exec("DELETE i FROM pedido_itens i JOIN pedidos p ON p.id = i.pedido_id WHERE p.nome LIKE 'Teste Pedido%'");
    $pdo->exec("DELETE FROM pedidos WHERE nome LIKE 'Teste Pedido%'");
    $pdo->exec("DELETE FROM inscricoes WHERE codigo LIKE 'TSTPD%'");
}
function linha_pedido(int $id): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: [];
}
function total_pedidos(): int
{
    global $pdo;
    return (int) $pdo->query("SELECT COUNT(*) FROM pedidos WHERE nome LIKE 'Teste Pedido%'")->fetchColumn();
}

$cfg = ['client_id' => 'cliente-pedtest', 'certificado' => '', 'senha' => '', 'chave_pix' => 'chave-teste',
        'api' => 'http://127.0.0.1:' . PORTA_SICOOB, 'auth' => 'http://127.0.0.1:' . PORTA_SICOOB . '/token', 'site' => 'https://site.test'];
@unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
@unlink(sys_get_temp_dir() . '/sicoob_token_' . sha1($cfg['client_id'] . '|' . $cfg['auth']) . '.json');
$proc = mp_falso_subir(PORTA_SICOOB, 'sicoob_falso.php');

limpar();
try {
    // criar pedido válido
    $r = pedido_criar($pdo, dados(), $linhas, $ev, $IP);
    confere('criar: sem erro', isset($r['erro']), false);
    confere('criar: código no formato', (bool) preg_match('/^L[A-HJ-NP-Z2-9]{7}$/', (string) ($r['codigo'] ?? '')), true);
    $p = linha_pedido((int) $r['id']);
    confere('criar: pendente', $p['status'], 'pendente');
    confere('criar: total 130 + 2 x 25,50', $p['valor_total'], '181.00');
    confere('criar: comissão 13,00', $p['valor_comissao'], '13.00');
    confere('criar: sem inscrição', $p['inscricao_id'], null);
    confere('criar: ip gravado', $p['ip'], $IP);
    confere('criar: whatsapp só dígitos', $p['whatsapp'], '43999990000');
    $min = (strtotime((string) $p['expira_em']) - time()) / 3600;
    confere('criar: expira em ~6 h', $min > 5.9 && $min <= 6.01, true);
    $ped = pedido_por_codigo($pdo, $r['codigo']);
    confere('por código: 2 itens', count($ped['itens'] ?? []), 2);
    confere('por código: item camiseta', [$ped['itens'][0]['slug'], $ped['itens'][0]['tamanho'], (int) $ped['itens'][0]['qtd'], $ped['itens'][0]['comissao_unit']], ['curta', 'M', 1, '13.00']);
    confere('por código: inexistente', pedido_por_codigo($pdo, 'LAAAAAAA'), null);
    confere('por código: formato inválido', pedido_por_codigo($pdo, "x' OR 1=1"), null);

    // validações
    $antes = total_pedidos();
    confere('erro: CPF inválido', isset(pedido_criar($pdo, dados(['cpf' => '11111111111']), $linhas, $ev, $IP)['erro']), true);
    confere('erro: e-mail inválido', isset(pedido_criar($pdo, dados(['email' => 'xx']), $linhas, $ev, $IP)['erro']), true);
    confere('erro: nome curto', isset(pedido_criar($pdo, dados(['nome' => 'A']), $linhas, $ev, $IP)['erro']), true);
    confere('erro: carrinho vazio', isset(pedido_criar($pdo, dados(), [], $ev, $IP)['erro']), true);
    $fechada = $ev;
    $fechada['loja']['ativa'] = false;
    confere('erro: loja fechada', isset(pedido_criar($pdo, dados(), $linhas, $fechada, $IP)['erro']), true);
    $vencida = $ev;
    $vencida['camiseta']['prazo_iso'] = date('Y-m-d', time() - 86400);
    confere('erro: prazo vencido', isset(pedido_criar($pdo, dados(), $linhas, $vencida, $IP)['erro']), true);
    confere('isca preenchida: erro', isset(pedido_criar($pdo, dados(['site' => 'http://spam']), $linhas, $ev, $IP)['erro']), true);
    confere('nada gravado nas recusas', total_pedidos(), $antes);

    // inscrição ativa do CPF
    $d = dados();
    $pdo->prepare("INSERT INTO inscricoes (codigo, nome, cpf, nascimento, sexo, email, telefone, cidade, uf, categoria,
            emerg_nome, emerg_tel, valor_inscricao, valor_total, status)
        VALUES ('TSTPD00001', 'Teste Pedido Insc', :cpf, '1990-01-01', 'F', 'a@t.test', '43999999999', 'Cornélio', 'PR', 'light',
            'Contato', '43988888888', 85.00, 85.00, 'pendente')")->execute([':cpf' => $d['cpf']]);
    $iid = (int) $pdo->lastInsertId();
    $r2 = pedido_criar($pdo, $d, $linhas, $ev, $IP);
    confere('inscrição ativa: liga inscricao_id', (int) linha_pedido((int) $r2['id'])['inscricao_id'], $iid);

    // 3 pendentes por CPF
    $d = dados();
    $ok = 0;
    for ($k = 0; $k < 3; $k++) {
        $ok += isset(pedido_criar($pdo, $d, $linhas, $ev, '198.51.100.' . $k)['id']) ? 1 : 0;
    }
    confere('CPF: 3 pendentes passam', $ok, 3);
    confere('CPF: o 4º é recusado', isset(pedido_criar($pdo, $d, $linhas, $ev, '198.51.100.9')['erro']), true);

    // 10 por IP na hora
    $ip2 = '192.0.2.55';
    $ok = 0;
    for ($k = 0; $k < 10; $k++) {
        $ok += isset(pedido_criar($pdo, dados(), $linhas, $ev, $ip2)['id']) ? 1 : 0;
    }
    confere('IP: 10 pedidos passam', $ok, 10);
    confere('IP: o 11º é recusado', isset(pedido_criar($pdo, dados(), $linhas, $ev, $ip2)['erro']), true);
    $pdo->exec("UPDATE pedidos SET criado_em = NOW() - INTERVAL 2 HOUR WHERE ip = '$ip2'");
    confere('IP: passada a hora, volta a aceitar', isset(pedido_criar($pdo, dados(), $linhas, $ev, $ip2)['id']), true);

    // Pix
    $id = (int) $r['id'];
    confere('pix: gera sem erro', pedido_gerar_pix($pdo, $cfg, $id), null);
    $st = $pdo->prepare("SELECT * FROM cobrancas WHERE origem = 'pedido' AND ref_id = :id");
    $st->execute([':id' => $id]);
    $cobs = $st->fetchAll();
    confere('pix: 1 cobrança', count($cobs), 1);
    confere('pix: valor = total', $cobs[0]['valor'], '181.00');
    confere('pix: vence com o pedido', $cobs[0]['expira_em'], $p['expira_em']);
    confere('pix: tem QR', $cobs[0]['qr_base64'] !== null && $cobs[0]['qr_base64'] !== '', true);
    $atual = pedido_pix_atual($pdo, $id);
    confere('pix atual: copia e cola', $atual !== null && $atual['copia_cola'] === $cobs[0]['copia_cola'], true);
    confere('pix: de novo reaproveita', pedido_gerar_pix($pdo, $cfg, $id), null);
    $st->execute([':id' => $id]);
    confere('pix: continua 1 cobrança', count($st->fetchAll()), 1);

    // Sicoob fora do ar: motivo, nada gravado
    $r3 = pedido_criar($pdo, dados(), $linhas, $ev, '192.0.2.99');
    $cfg_fora = ['api' => 'http://127.0.0.1:' . PORTA_MORTA, 'auth' => 'http://127.0.0.1:' . PORTA_MORTA . '/token', 'client_id' => 'morto-pedido'] + $cfg;
    $motivo = pedido_gerar_pix($pdo, $cfg_fora, (int) $r3['id']);
    confere('fora do ar: devolve motivo', is_string($motivo) && $motivo !== '', true);
    $st->execute([':id' => (int) $r3['id']]);
    confere('fora do ar: nada gravado', count($st->fetchAll()), 0);
    confere('fora do ar: pedido continua pendente', linha_pedido((int) $r3['id'])['status'], 'pendente');

    // pedido vencido / não pendente não gera Pix
    $pdo->exec("UPDATE pedidos SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = " . (int) $r3['id']);
    confere('pix: pedido vencido recusa', is_string(pedido_gerar_pix($pdo, $cfg, (int) $r3['id'])), true);

    // expirar só o vencido
    $r4 = pedido_criar($pdo, dados(), $linhas, $ev, '192.0.2.98');
    confere('expirar: conta o vencido', pedidos_expirar($pdo) >= 1, true);
    confere('expirar: vencido virou expirado', linha_pedido((int) $r3['id'])['status'], 'expirado');
    confere('expirar: no prazo continua pendente', linha_pedido((int) $r4['id'])['status'], 'pendente');
} finally {
    limpar();
    mp_falso_parar($proc, PORTA_SICOOB);
    @unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
}
echo $falhas === 0 ? "Tudo certo\n" : "$falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
