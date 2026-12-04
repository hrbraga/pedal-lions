<?php
/**
 * Testes de criar pedido da loja e gerar o Pix do Sicoob (contra o Sicoob falso). Linhas de teste: nome "Teste Pedido ...".
 * Rode com: C:\xampp\php\php -d extension=gd tests\pedidos_test.php
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/pedidos.php';
require_once __DIR__ . '/../includes/email_pagamento.php';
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
    $pdo->exec("DELETE FROM cobrancas WHERE txid LIKE 'TSTPD%'");
    $pdo->exec("DELETE FROM inscricoes WHERE codigo LIKE 'TSTPD%'");
}
function linha_pedido(int $id): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: [];
}
function linha_insc(int $id): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM inscricoes WHERE id = :id');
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

/** Estado do Sicoob falso: ['cobrancas' => [...], 'pedidos' => [...]]. */
function sic_estado(): array
{
    $a = sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json';
    return is_file($a) ? (json_decode((string) file_get_contents($a), true) ?: []) : [];
}
/** O comprador paga a cobrança no falso ($valor null = o valor da cobrança). */
function sic_pagar(string $txid, ?string $valor = null): void
{
    file_get_contents('http://127.0.0.1:' . PORTA_SICOOB . '/__pagar/' . $txid, false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode($valor === null ? [] : ['valor' => $valor]), 'ignore_errors' => true,
    ]]));
}
/** A cobrança como a API do Sicoob a descreve agora. */
function sic_cob(string $txid): array
{
    global $cfg;
    return sicoob_consultar_cob($cfg, $txid)['dados'] ?? [];
}
/** Linha da tabela cobrancas. */
function cob_db(string $txid): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM cobrancas WHERE txid = :t');
    $st->execute([':t' => $txid]);
    return $st->fetch() ?: [];
}
/** Cobranças do pedido. */
function cobs_pedido(int $id): array
{
    global $pdo;
    $st = $pdo->prepare("SELECT * FROM cobrancas WHERE origem = 'pedido' AND ref_id = :id ORDER BY id");
    $st->execute([':id' => $id]);
    return $st->fetchAll();
}
/** Pedido novo (pendente) com o Pix gerado: [id, txid]. */
function pedido_com_pix(array $extra = []): array
{
    global $pdo, $cfg, $linhas, $ev;
    static $ip = 0;
    $ip++;
    $r = pedido_criar($pdo, dados($extra), $linhas, $ev, '192.0.2.' . (100 + $ip % 100));
    $id = (int) ($r['id'] ?? 0);
    $erro = pedido_gerar_pix($pdo, $cfg, $id);
    if ($erro !== null) {
        echo "(gerar falhou: $erro)\n";
    }
    $c = cobs_pedido($id);
    return [$id, (string) (end($c)['txid'] ?? '')];
}
/** Uma segunda cobrança ATIVA do mesmo pedido (ex.: "tentar de novo"), feita direto no falso e no banco. */
function cob_extra(int $id): string
{
    global $pdo, $cfg;
    $p = linha_pedido($id);
    $txid = sicoob_txid();
    $r = sicoob_criar_cob($cfg, $txid, (float) $p['valor_total'], 3600, (string) $p['cpf'], (string) $p['nome'], 'Pedido ' . $p['codigo']);
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status, copia_cola, expira_em)
                   VALUES (:t, 'pedido', :id, :v, 'ATIVA', :c, NOW() + INTERVAL 1 HOUR)")
        ->execute([':t' => $txid, ':id' => $id, ':v' => $p['valor_total'], ':c' => sicoob_copia_cola($r['dados'] ?? [])]);
    return $txid;
}
/** Roda $f com o error_log do PHP indo para um arquivo; devolve [resultado, o que foi registrado]. */
function com_log(callable $f): array
{
    $arq = tempnam(sys_get_temp_dir(), 'pedlog');
    $antes = ini_set('error_log', $arq);
    try {
        $r = $f();
    } finally {
        ini_set('error_log', (string) $antes);
    }
    $log = (string) file_get_contents($arq);
    @unlink($arq);
    return [$r, $log];
}

// A confirmação usa config/sicoob.php (cancelar o Pix que sobrou) e, sem cfg_email, não manda nada; config/email.php
// aponta para um SMTP inexistente para nenhum e-mail de verdade sair. Os originais voltam no fim.
$arq_sic = __DIR__ . '/../config/sicoob.php';
$arq_em  = __DIR__ . '/../config/email.php';
$copia_cfg = sys_get_temp_dir() . '/config-originais-pedtest.json';
if (is_file($copia_cfg)) { // a execução anterior morreu sem restaurar: os originais são os de lá
    ['sic' => $orig_sic, 'em' => $orig_em] = json_decode((string) file_get_contents($copia_cfg), true);
} else {
    $orig_sic = is_file($arq_sic) ? file_get_contents($arq_sic) : null;
    $orig_em  = is_file($arq_em) ? file_get_contents($arq_em) : null;
    file_put_contents($copia_cfg, json_encode(['sic' => $orig_sic, 'em' => $orig_em]));
}
/** Devolve os originais (uma vez só). Registrada antes de gravar os de teste: roda também em erro fatal ou exit. */
function restaurar_config(): void
{
    global $arq_sic, $arq_em, $orig_sic, $orig_em, $copia_cfg;
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;
    $orig_sic === null ? @unlink($arq_sic) : file_put_contents($arq_sic, $orig_sic);
    $orig_em === null ? @unlink($arq_em) : file_put_contents($arq_em, $orig_em);
    @unlink($copia_cfg);
}
register_shutdown_function('restaurar_config');
file_put_contents($arq_sic, '<?php return ' . var_export($cfg, true) . ";\n");
file_put_contents($arq_em, "<?php return ['host' => '127.0.0.1', 'porta' => 25278, 'seguranca' => '', 'usuario' => 'contato@exemplo.test', 'senha' => 'x'];\n");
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
    $pc = pedido_por_codigo($pdo, $r2['codigo']);
    confere('retirada: inscrição pendente expõe status e fala do kit', [$pc['inscricao_status'], str_contains(email_pedido_retirada($pc), 'junto com o kit')], ['pendente', true]);
    $pdo->prepare("UPDATE inscricoes SET status = 'cancelado' WHERE id = :i")->execute([':i' => $iid]);
    $pc = pedido_por_codigo($pdo, $r2['codigo']);
    confere('retirada: inscrição cancelada volta ao texto sem inscrição', [$pc['inscricao_status'], str_contains(email_pedido_retirada($pc), 'dia e local da retirada de kits')], ['cancelado', true]);
    $ec = email_pedido_carregar($pdo, (int) $r2['id']);
    confere('retirada: e-mail carrega o status e usa o texto sem inscrição', [$ec['inscricao_status'], str_contains(email_pedido_retirada($ec), 'junto com o kit')], ['cancelado', false]);

    // 3 pendentes por CPF
    $d = dados();
    $ok = 0;
    $ids_cpf = [];
    for ($k = 0; $k < 3; $k++) {
        $rk = pedido_criar($pdo, $d, $linhas, $ev, '198.51.100.' . $k);
        $ok += isset($rk['id']) ? 1 : 0;
        $ids_cpf[] = (int) ($rk['id'] ?? 0);
    }
    confere('CPF: 3 pendentes passam', $ok, 3);
    confere('CPF: o 4º é recusado', isset(pedido_criar($pdo, $d, $linhas, $ev, '198.51.100.9')['erro']), true);
    // Pendente com o prazo vencido (ainda não marcado como expirado) não conta para o limite
    $pdo->exec('UPDATE pedidos SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = ' . $ids_cpf[0]);
    confere('CPF: pendente vencido não conta, o 4º passa', isset(pedido_criar($pdo, $d, $linhas, $ev, '198.51.100.10')['id']), true);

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

    // ======== Confirmação do pagamento do pedido ========
    $site = 'https://site.test';
    $ev_vencida = $ev;
    $ev_vencida['camiseta']['prazo_iso'] = date('Y-m-d', time() - 86400); // prazo do fornecedor já passou

    // Pago com o valor certo (pelo despacho de pagamento_cobranca_aplicar): pago, e-mail tentado, a outra cobrança cancelada
    $dA = dados();
    [$pA, $tA] = pedido_com_pix(['cpf' => $dA['cpf'], 'nome' => $dA['nome']]);
    confere('aplicar: sem inscrição ao criar', linha_pedido($pA)['inscricao_id'], null);
    // a pessoa se inscreveu depois de fazer o pedido: ao confirmar, o pedido liga à inscrição
    $pdo->prepare("INSERT INTO inscricoes (codigo, nome, cpf, nascimento, sexo, email, telefone, cidade, uf, categoria,
            emerg_nome, emerg_tel, valor_inscricao, valor_total, status)
        VALUES ('TSTPD00002', 'Teste Pedido Insc 2', :cpf, '1990-01-01', 'F', 'a@t.test', '43999999999', 'Cornélio', 'PR', 'light',
            'Contato', '43988888888', 85.00, 85.00, 'pendente')")->execute([':cpf' => $dA['cpf']]);
    $iA = (int) $pdo->lastInsertId();
    $tA2 = cob_extra($pA);
    sic_pagar($tA);
    confere('aplicar: pago', pagamento_cobranca_aplicar($pdo, sic_cob($tA), [], $site, null), 'pago');
    $l = linha_pedido($pA);
    confere('aplicar: status pago com o txid', [$l['status'], $l['pagamento_txid'], !empty($l['pago_em'])], ['pago', $tA, true]);
    confere('aplicar: sem alerta', $l['pagamento_alerta'], null);
    confere('aplicar: tentou o e-mail de confirmação', $l['email_pago_erro'], 'e-mail não configurado');
    confere('aplicar: liga a inscrição feita depois', (int) $l['inscricao_id'], $iA);
    confere('aplicar: cobrança CONCLUIDA no banco', [cob_db($tA)['status'] ?? null, cob_db($tA)['valor_pago'] ?? null, !empty(cob_db($tA)['e2e_id'])], ['CONCLUIDA', '181.00', true]);
    confere('aplicar: a outra cobrança ativa foi cancelada', [cob_db($tA2)['status'] ?? null, sic_estado()['cobrancas'][$tA2]['status'] ?? null],
            ['REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);
    confere('aplicar: inscrição do CPF não muda', [linha_insc($iA)['status'], linha_insc($iA)['pagamento_txid']], ['pendente', null]);

    // Aplicar duas vezes → repetido, sem novo e-mail
    $pdo->exec("UPDATE pedidos SET email_pago_erro = 'MARCA' WHERE id = $pA");
    confere('aplicar de novo: repetido', pedido_cobranca_aplicar($pdo, sic_cob($tA), $site, null, $ev), 'repetido');
    confere('aplicar de novo: pago_em igual, sem nova tentativa de e-mail', [linha_pedido($pA)['pago_em'], linha_pedido($pA)['email_pago_erro']], [$l['pago_em'], 'MARCA']);

    // Inscrição cancelada depois: ao confirmar, o pedido perde a ligação (retirada sem kit)
    $dB = dados();
    $pdo->prepare("INSERT INTO inscricoes (codigo, nome, cpf, nascimento, sexo, email, telefone, cidade, uf, categoria,
            emerg_nome, emerg_tel, valor_inscricao, valor_total, status)
        VALUES ('TSTPD00003', 'Teste Pedido Insc 3', :cpf, '1990-01-01', 'F', 'a@t.test', '43999999999', 'Cornélio', 'PR', 'light',
            'Contato', '43988888888', 85.00, 85.00, 'pendente')")->execute([':cpf' => $dB['cpf']]);
    $iB = (int) $pdo->lastInsertId();
    [$pB, $tB] = pedido_com_pix(['cpf' => $dB['cpf']]);
    confere('ligação: criado com a inscrição', (int) linha_pedido($pB)['inscricao_id'], $iB);
    $pdo->exec("UPDATE inscricoes SET status = 'cancelado' WHERE id = $iB");
    sic_pagar($tB);
    confere('ligação: pago', pedido_cobranca_aplicar($pdo, sic_cob($tB), $site, null, $ev), 'pago');
    confere('ligação: inscrição cancelada sai do pedido', linha_pedido($pB)['inscricao_id'], null);

    // Valor diferente → alerta e continua pendente
    [$pC, $tC] = pedido_com_pix();
    sic_pagar($tC, '100.00');
    confere('valor diferente', pagamento_cobranca_aplicar($pdo, sic_cob($tC), [], $site, null), 'valor_divergente');
    $l = linha_pedido($pC);
    confere('valor diferente: continua pendente', [$l['status'], $l['pagamento_txid']], ['pendente', null]);
    confere('valor diferente: alerta com o txid', str_contains((string) $l['pagamento_alerta'], 'valor diferente') && str_contains((string) $l['pagamento_alerta'], $tC), true);
    confere('valor diferente: cobrança guarda o valor pago', cob_db($tC)['valor_pago'] ?? null, '100.00');

    // Pago depois de expirar → pago + alerta "pago depois do prazo" (sem falar do fornecedor, que ainda está no prazo)
    [$pD, $tD] = pedido_com_pix();
    sic_pagar($tD);
    $pdo->exec("UPDATE pedidos SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $pD");
    pedidos_expirar($pdo);
    confere('expirado: estava expirado', linha_pedido($pD)['status'], 'expirado');
    confere('expirado + pago → pago_atrasado', pedido_cobranca_aplicar($pdo, sic_cob($tD), $site, null, $ev), 'pago_atrasado');
    $l = linha_pedido($pD);
    confere('expirado: vira pago', [$l['status'], $l['pagamento_txid']], ['pago', $tD]);
    confere('expirado: alerta "pago depois do prazo"', str_contains((string) $l['pagamento_alerta'], 'pago depois do prazo'), true);
    confere('expirado: alerta não fala do fornecedor', str_contains((string) $l['pagamento_alerta'], 'fornecedor'), false);
    confere('expirado: e-mail tentado', $l['email_pago_erro'], 'e-mail não configurado');

    // Pago depois do prazo da camiseta (fornecedor): alerta cita o fornecedor (pendente e expirado)
    [$pE, $tE] = pedido_com_pix();
    sic_pagar($tE);
    confere('fornecedor: pendente pago depois do prazo da camiseta → pago', pedido_cobranca_aplicar($pdo, sic_cob($tE), $site, null, $ev_vencida), 'pago');
    $l = linha_pedido($pE);
    confere('fornecedor: pago e alerta cita o fornecedor', [$l['status'], str_contains((string) $l['pagamento_alerta'], 'depois do prazo do fornecedor')], ['pago', true]);
    [$pF, $tF] = pedido_com_pix();
    sic_pagar($tF);
    $pdo->exec("UPDATE pedidos SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $pF");
    pedidos_expirar($pdo);
    confere('fornecedor: expirado → pago_atrasado', pedido_cobranca_aplicar($pdo, sic_cob($tF), $site, null, $ev_vencida), 'pago_atrasado');
    $al = (string) linha_pedido($pF)['pagamento_alerta'];
    confere('fornecedor: expirado, alerta com os dois prazos', [str_contains($al, 'pago depois do prazo'), str_contains($al, 'depois do prazo do fornecedor')], [true, true]);

    // Cancelado que recebe Pix → alerta, continua cancelado
    [$pG, $tG] = pedido_com_pix();
    $pdo->exec("UPDATE pedidos SET status = 'cancelado' WHERE id = $pG");
    sic_pagar($tG);
    confere('cancelado + pago → duplicidade', pagamento_cobranca_aplicar($pdo, sic_cob($tG), [], $site, null), 'duplicidade');
    $l = linha_pedido($pG);
    confere('cancelado: continua cancelado, sem txid', [$l['status'], $l['pagamento_txid']], ['cancelado', null]);
    confere('cancelado: alerta com o txid', str_contains((string) $l['pagamento_alerta'], 'cancelado') && str_contains((string) $l['pagamento_alerta'], $tG), true);
    confere('cancelado: cobrança CONCLUIDA', cob_db($tG)['status'] ?? null, 'CONCLUIDA');
    confere('cancelado: não manda e-mail', $l['email_pago_erro'], null);

    // Pix pago duas vezes: a primeira quita, a segunda é duplicidade
    [$pH, $tH] = pedido_com_pix();
    $tH2 = cob_extra($pH);
    sic_pagar($tH);
    sic_pagar($tH2);
    confere('duas pagas: a primeira quita', pedido_cobranca_aplicar($pdo, sic_cob($tH), $site, null, $ev), 'pago');
    confere('duas pagas: a segunda é duplicidade', pedido_cobranca_aplicar($pdo, sic_cob($tH2), $site, null, $ev), 'duplicidade');
    $l = linha_pedido($pH);
    confere('duas pagas: a que quitou não muda', $l['pagamento_txid'], $tH);
    confere('duas pagas: alerta de duplicidade com o txid, uma vez só',
            [str_contains((string) $l['pagamento_alerta'], 'pagamento em duplicidade — devolver o dinheiro (Sicoob ' . $tH2), substr_count((string) $l['pagamento_alerta'], 'duplicidade')], [true, 1]);

    // Estorno da cobrança que quitou
    $dev = sic_cob($tA);
    $dev['pix'][0]['devolucoes'] = [['id' => 'D1', 'valor' => '181.00', 'status' => 'DEVOLVIDO']];
    confere('estorno → estornado', pedido_cobranca_aplicar($pdo, $dev, $site, null, $ev), 'estornado');
    confere('estorno: continua pago, com alerta', [linha_pedido($pA)['status'], str_contains((string) linha_pedido($pA)['pagamento_alerta'], 'estornado no Sicoob')], ['pago', true]);

    // Ainda não paga: só atualiza
    [$pI, $tI] = pedido_com_pix();
    confere('ATIVA → atualizado', pedido_cobranca_aplicar($pdo, sic_cob($tI), $site, null, $ev), 'atualizado');
    confere('ATIVA: continua pendente', linha_pedido($pI)['status'], 'pendente');

    // Pago à mão como "Pix Sicoob": a cobrança paga é ligada (vinculado)
    [$pJ, $tJ] = pedido_com_pix();
    $pdo->exec("UPDATE pedidos SET status = 'pago', pago_em = NOW(), pagamento_forma = 'pix_sicoob' WHERE id = $pJ");
    sic_pagar($tJ);
    confere('manual Pix Sicoob → vinculado', pedido_cobranca_aplicar($pdo, sic_cob($tJ), $site, null, $ev), 'vinculado');
    confere('vinculado: txid ligado, sem alerta', [linha_pedido($pJ)['pagamento_txid'], linha_pedido($pJ)['pagamento_alerta']], [$tJ, null]);

    // Cobrança antiga de pedido com ref_id = 0 (Pix de teste) e pedido inexistente: ignoradas, sem erro e sem log
    $pdo->exec("INSERT INTO cobrancas (txid, origem, ref_id, valor, status) VALUES ('TSTPDZERO0001', 'pedido', 0, 1.00, 'CONCLUIDA')");
    $pdo->exec("INSERT INTO cobrancas (txid, origem, ref_id, valor, status) VALUES ('TSTPDZERO0002', 'pedido', 0, 1.00, 'ATIVA')");
    $pdo->exec("INSERT INTO cobrancas (txid, origem, ref_id, valor, status) VALUES ('TSTPDSEMPED001', 'pedido', 2000000000, 1.00, 'ATIVA')");
    [$r0, $log0] = com_log(fn () => pagamento_cobranca_aplicar($pdo, ['txid' => 'TSTPDZERO0001', 'status' => 'CONCLUIDA', 'pix' => [['valor' => '1.00']]], [], $site, null));
    confere('ref_id 0: desconhecido', $r0, 'desconhecido');
    confere('ref_id 0: sem log de erro', $log0, '');
    [$r0, $log0] = com_log(fn () => pagamento_cobranca_aplicar($pdo, ['txid' => 'TSTPDSEMPED001', 'status' => 'CONCLUIDA', 'pix' => [['valor' => '1.00']]], [], $site, null));
    confere('pedido inexistente: desconhecido, sem log', [$r0, $log0], ['desconhecido', '']);
    confere('ref_id 0: cobrança não muda', cob_db('TSTPDZERO0002')['status'] ?? null, 'ATIVA');

    // Tarefa agendada (pagamento_consultar_pendentes): confirma pedido pago e expirado pago; ignora ref_id 0
    [$pK, $tK] = pedido_com_pix();
    sic_pagar($tK);
    [$pL, $tL] = pedido_com_pix();
    sic_pagar($tL);
    $pdo->exec("UPDATE pedidos SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $pL");
    $pdo->exec("UPDATE cobrancas SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE txid = '$tL'");
    pedidos_expirar($pdo);
    $erro_cron = null;
    [$rc, $logc] = com_log(function () use ($pdo, $cfg, $site, &$erro_cron) {
        try {
            return pagamento_consultar_pendentes($pdo, $cfg, [], $site, null);
        } catch (Throwable $e) {
            $erro_cron = $e->getMessage();
            return null;
        }
    });
    confere('cron: sem exceção', $erro_cron, null);
    confere('cron: pedido pago confirmado', [linha_pedido($pK)['status'], linha_pedido($pK)['pagamento_txid']], ['pago', $tK]);
    confere('cron: pedido expirado pago confirmado com alerta', [linha_pedido($pL)['status'], str_contains((string) linha_pedido($pL)['pagamento_alerta'], 'pago depois do prazo')], ['pago', true]);
    confere('cron: conta os pedidos pagos', ($rc['pagas'] ?? 0) >= 2, true);
    $consultado = fn (string $t) => array_key_exists('consultado_em', cob_db($t)) ? cob_db($t)['consultado_em'] : 'sem linha';
    confere('cron: ref_id 0 nem é consultada', [$consultado('TSTPDZERO0001'), $consultado('TSTPDZERO0002')], [null, null]);
    confere('cron: pedido inexistente nem é consultado', $consultado('TSTPDSEMPED001'), null);
    confere('cron: nada no log sobre as cobranças sem pedido', str_contains($logc, 'TSTPD'), false);
    // Pago e reaberto à mão (volta a pendente com o txid antigo): a cobrança que quitou não é consultada para sempre
    $pdo->exec("UPDATE pedidos SET status = 'pendente', pago_em = NULL, expira_em = NULL WHERE id = $pK");
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '$tK'");
    pagamento_consultar_pendentes($pdo, $cfg, [], $site, null);
    confere('cron: reaberto não consulta a cobrança que já quitou', cob_db($tK)['consultado_em'], null);

    // pedido_consultar (página / "Consultar agora"): confirma; no máximo a cada 10 s
    [$pM, $tM] = pedido_com_pix();
    sic_pagar($tM);
    $res = null;
    confere('consultar: o Sicoob respondeu 1', pedido_consultar($pdo, $cfg, linha_pedido($pM), $site, null, $res), 1);
    confere('consultar: pago', [linha_pedido($pM)['status'], linha_pedido($pM)['pagamento_txid']], ['pago', $tM]);
    [$pN, $tN] = pedido_com_pix();
    pedido_consultar($pdo, $cfg, linha_pedido($pN), $site, null);
    $res = null;
    confere('consultar: no máximo a cada 10 s', [pedido_consultar($pdo, $cfg, linha_pedido($pN), $site, null, $res), $res], [0, ['consultadas' => 0, 'recentes' => 1, 'falhas' => 0]]);

    // Cancelar o Pix que ainda vale
    confere('cancelar: ativa vira removida', pedido_cancelar_pix_pendentes($pdo, $cfg, $pN), 1);
    confere('cancelar: removida no banco e no Sicoob', [cob_db($tN)['status'] ?? null, sic_estado()['cobrancas'][$tN]['status'] ?? null],
            ['REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);
    confere('cancelar: deixa de ser o Pix atual', pedido_pix_atual($pdo, $pN), null);
    confere('cancelar: sem configuração não cancela nada', pedido_cancelar_pix_pendentes($pdo, null, $pN), 0);
    [$pO, $tO] = pedido_com_pix();
    sic_pagar($tO); // pago lá, o site ainda não sabe
    confere('cancelar: já paga não conta como cancelada', pedido_cancelar_pix_pendentes($pdo, $cfg, $pO, '', $site, null), 0);
    confere('cancelar: já paga é aplicada', [linha_pedido($pO)['status'], linha_pedido($pO)['pagamento_txid']], ['pago', $tO]);

    // Alerta não repete
    pedido_alertar($pdo, $pI, 'aviso X');
    pedido_alertar($pdo, $pI, 'aviso X');
    pedido_alertar($pdo, $pI, 'aviso Y');
    confere('alertar: sem repetir', linha_pedido($pI)['pagamento_alerta'], 'aviso X · aviso Y');

    // E-mails do pedido (sem configuração: nada sai, o motivo fica registrado)
    confere('e-mail pago: pendente recusa', email_pedido_pago_enviar($pdo, $pI, $site, null), 'pedido não está pago');
    $pdo->exec("UPDATE pedidos SET email_pago_erro = NULL WHERE id = $pM");
    confere('e-mail pago: sem configuração', email_pedido_pago_enviar($pdo, $pM, $site, null), 'e-mail não configurado');
    confere('e-mail pago: motivo gravado', linha_pedido($pM)['email_pago_erro'], 'e-mail não configurado');
    confere('e-mail instruções: sem configuração', email_pedido_instrucoes_enviar($pdo, $pI, $site, null), 'e-mail não configurado');
    confere('e-mail: pedido inexistente', email_pedido_instrucoes_enviar($pdo, 2000000000, $site, null), 'pedido não encontrado');
} finally {
    limpar();
    restaurar_config();
    mp_falso_parar($proc, PORTA_SICOOB);
    @unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
}
echo $falhas === 0 ? "Tudo certo\n" : "$falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
