<?php
/**
 * Testes das regras de pagamento sobre o banco local (expiração, inscrição ativa, vagas) e do Pix pelo Sicoob
 * (gerar a cobrança, aplicar o que o Sicoob diz, consultar e cancelar), contra o Sicoob falso (tests/sicoob_falso.php).
 * Usa o banco do XAMPP; as linhas de teste têm código TSTPG… e são apagadas no fim.
 * Rode com: php -d extension=gd tests/pagamento_test.php   (no XAMPP: C:\xampp\php\php -d extension=gd tests\pagamento_test.php)
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/inscricoes.php';
require_once __DIR__ . '/../includes/cupons.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/sicoob.php';
require_once __DIR__ . '/../includes/email_pagamento.php';
require_once __DIR__ . '/mp_falso_util.php';

const PORTA_SICOOB = 25266; // Sicoob falso
const PORTA_SITE   = 25262; // o site, para chamar os endpoints
const PORTA_MORTA  = 25299; // ninguém escuta: "Sicoob fora do ar"
const COD_PAGINA   = 'ACE0000001'; // a página da inscrição só aceita código hexadecimal
const RAIZ         = __DIR__ . '/..';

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

// Forma de pagamento na coluna Situação da lista do painel
confere('situação: pago por Pix', pagamento_forma_situacao('pago', 'pix', 1), 'Pix');
confere('situação: pago no cartão', pagamento_forma_situacao('pago', 'visa', 2), 'Cartão visa em 2x');
confere('situação: pago sem pagamento online', pagamento_forma_situacao('pago', null, null), 'no painel');
confere('situação: pendente não mostra forma', pagamento_forma_situacao('pendente', 'pix', 1), '');
confere('situação: cancelado não mostra forma', pagamento_forma_situacao('cancelado', null, null), '');
confere('formas manuais', array_values(PAGAMENTO_FORMAS),
    ['Dinheiro', 'Pix direto', 'Pix Sicoob', 'Transferência', 'Cartão (maquininha)', 'Cortesia']);
confere('formas: chaves', array_keys(PAGAMENTO_FORMAS), ['dinheiro', 'pix_direto', 'pix_sicoob', 'transferencia', 'cartao_maquininha', 'cortesia']);
confere('formas antigas (só para exibir)', PAGAMENTO_FORMAS_ANTIGAS, ['pix_mp' => 'Pix Mercado Pago']);
confere('rótulo: forma antiga pix_mp', pagamento_forma_rotulo(null, null, 'pix_mp'), 'Pix Mercado Pago');
confere('rótulo: manual Pix Sicoob', pagamento_forma_rotulo(null, null, 'pix_sicoob'), 'Pix Sicoob');
confere('situação: forma antiga pix_mp', pagamento_forma_situacao('pago', null, null, 'pix_mp'), 'Pix Mercado Pago');
confere('situação: paga pelo Sicoob', pagamento_forma_situacao('pago', 'pix', null, null), 'Pix');
confere('select: sem a forma antiga', str_contains(pagamento_forma_select(), 'pix_mp'), false);
confere('select: forma antiga atual continua escolhida', str_contains(pagamento_forma_select('pix_mp'), '<option value="pix_mp" selected>Pix Mercado Pago</option>'), true);
confere('select: Pix Sicoob', str_contains(pagamento_forma_select('pix_sicoob'), '<option value="pix_sicoob" selected>Pix Sicoob</option>'), true);
// Situação da cobrança no painel
confere('cobrança: ativa no prazo', pagamento_cobranca_situacao('ATIVA', date('Y-m-d H:i:s', time() + 600)), 'aguardando pagamento');
confere('cobrança: ativa sem prazo', pagamento_cobranca_situacao('ATIVA', null), 'aguardando pagamento');
confere('cobrança: ativa vencida', pagamento_cobranca_situacao('ATIVA', date('Y-m-d H:i:s', time() - 60)), 'vencida');
confere('cobrança: paga', pagamento_cobranca_situacao('CONCLUIDA', null), 'paga');
confere('cobrança: removida', pagamento_cobranca_situacao('REMOVIDA_PELO_USUARIO_RECEBEDOR', null), 'cancelada');
confere('cobrança: removida pelo PSP', pagamento_cobranca_situacao('REMOVIDA_PELO_PSP', null), 'cancelada');
confere('cobrança: status desconhecido', pagamento_cobranca_situacao('XYZ', null), 'XYZ');
confere('situação: pago em dinheiro no painel', pagamento_forma_situacao('pago', null, null, 'dinheiro'), 'Dinheiro');
confere('situação: pagamento online vale mais que a forma manual', pagamento_forma_situacao('pago', 'pix', 1, 'pix_mp'), 'Pix');
confere('situação: forma desconhecida vira "no painel"', pagamento_forma_situacao('pago', null, null, 'xyz'), 'no painel');
confere('situação: pendente ignora forma manual', pagamento_forma_situacao('pendente', null, null, 'dinheiro'), '');
confere('rótulo: manual', pagamento_forma_rotulo(null, null, 'cortesia'), 'Cortesia');
confere('rótulo: online', pagamento_forma_rotulo('visa', 3, null), 'Cartão visa em 3x');
confere('rótulo: nada', pagamento_forma_rotulo(null, null, null), '');

$pdo = db();
// Como na Hostinger: a collation da conexão difere da dos parâmetros (utf8mb4_general_ci). Comparar um parâmetro com
// um texto fixo no SQL (ex.: NULLIF(:s, '')) dá erro 1267 lá e aqui também, a partir desta linha.
$pdo->exec("SET collation_connection = 'utf8mb4_unicode_ci'");

// esquema do pagamento pelo Sicoob: tabela de cobranças e colunas novas da inscrição
confere('esquema: tabela cobrancas', (bool)$pdo->query("SHOW TABLES LIKE 'cobrancas'")->fetch(), true);
confere('esquema: inscricoes.pagamento_txid', (bool)$pdo->query("SHOW COLUMNS FROM inscricoes LIKE 'pagamento_txid'")->fetch(), true);
confere('esquema: inscricoes.valor_comissao', (bool)$pdo->query("SHOW COLUMNS FROM inscricoes LIKE 'valor_comissao'")->fetch(), true);
$seq = 0;
/** Insere uma inscrição de teste e devolve o id. $expira: expressão SQL (ex.: "NOW() - INTERVAL 1 MINUTE") ou null. */
function insc_teste(array $campos = [], ?string $expira = null): int
{
    global $pdo, $seq;
    $seq++;
    $d = $campos + [
        'codigo' => sprintf('TSTPG%05d', $seq), 'nome' => 'Teste Pagamento ' . $seq, 'cpf' => sprintf('900000%05d', $seq),
        'status' => 'pendente', 'valor_total' => '130.00', 'cupom_id' => null, 'pago_em' => null,
    ];
    $st = $pdo->prepare("INSERT INTO inscricoes (codigo, nome, cpf, nascimento, sexo, email, telefone, cidade, uf, categoria,
            emerg_nome, emerg_tel, valor_inscricao, valor_total, status, cupom_id, pago_em, expira_em)
        VALUES (:codigo, :nome, :cpf, '1990-01-01', 'F', 'teste@t.test', '43999999999', 'Cornélio', 'PR', 'light',
            'Contato', '43988888888', 85.00, :valor_total, :status, :cupom_id, :pago_em, " . ($expira ?? 'NULL') . ')');
    $st->execute([':codigo' => $d['codigo'], ':nome' => $d['nome'], ':cpf' => $d['cpf'], ':valor_total' => $d['valor_total'],
                  ':status' => $d['status'], ':cupom_id' => $d['cupom_id'], ':pago_em' => $d['pago_em']]);
    return (int) $pdo->lastInsertId();
}
function status_de(int $id): string
{
    global $pdo;
    $st = $pdo->prepare('SELECT status FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $id]);
    return (string) $st->fetchColumn();
}
function linha(int $id): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM inscricoes WHERE id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: [];
}

function limpar(): void
{
    global $pdo;
    $pdo->exec("DELETE p FROM pagamentos p JOIN inscricoes i ON i.id = p.inscricao_id WHERE (i.codigo LIKE 'TSTPG%' OR i.codigo = '" . COD_PAGINA . "')");
    $pdo->exec("DELETE c FROM cobrancas c JOIN inscricoes i ON i.id = c.ref_id AND c.origem = 'inscricao' WHERE (i.codigo LIKE 'TSTPG%' OR i.codigo = '" . COD_PAGINA . "')");
    $pdo->exec("DELETE FROM cobrancas WHERE txid LIKE 'TSTPG%'");
    $pdo->exec("DELETE FROM inscricoes WHERE codigo LIKE 'TSTPG%' OR codigo = '" . COD_PAGINA . "'");
    $pdo->exec("DELETE FROM cupons WHERE codigo = 'TSTPGCUPOM'");
}
/** Estado do Sicoob falso: ['cobrancas' => [...], 'pedidos' => [...]]. */
function sic_estado(): array
{
    $a = sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json';
    return is_file($a) ? (json_decode((string) file_get_contents($a), true) ?: []) : [];
}
/** Quantos pedidos com este método (e caminho começando por $prefixo) o falso recebeu. */
function sic_pedidos(string $metodo, string $prefixo = '/cob/'): int
{
    return count(array_filter(sic_estado()['pedidos'] ?? [], fn ($p) => $p['metodo'] === $metodo && str_starts_with((string) $p['caminho'], $prefixo)));
}
/** O atleta paga a cobrança no falso ($valor null = o valor da cobrança). */
function sic_pagar(string $txid, ?string $valor = null): void
{
    file_get_contents('http://127.0.0.1:' . PORTA_SICOOB . '/__pagar/' . $txid, false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode($valor === null ? [] : ['valor' => $valor]), 'ignore_errors' => true,
    ]]));
}
/** A cobrança como a API do Sicoob a descreve agora. */
function sic_cob(string $txid): array
{
    global $cfg_sic;
    return sicoob_consultar_cob($cfg_sic, $txid)['dados'] ?? [];
}
/** Linha da tabela cobrancas. */
function cob_db(string $txid): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM cobrancas WHERE txid = :t');
    $st->execute([':t' => $txid]);
    return $st->fetch() ?: [];
}
/** Cobranças da inscrição registradas no site. */
function cobs_de(int $id): array
{
    global $pdo;
    $st = $pdo->prepare("SELECT * FROM cobrancas WHERE origem = 'inscricao' AND ref_id = :id ORDER BY id");
    $st->execute([':id' => $id]);
    return $st->fetchAll();
}
/** Chama um endpoint do site de teste: [código HTTP, corpo]. */
function chamar(string $caminho, string $metodo = 'GET', string $corpo = '', string $tipo = 'application/x-www-form-urlencoded'): array
{
    $ctx = stream_context_create(['http' => ['method' => $metodo, 'content' => $corpo, 'ignore_errors' => true, 'timeout' => 60,
        'header' => "Content-Type: $tipo\r\n"]]);
    $resp = (string) @file_get_contents('http://127.0.0.1:' . PORTA_SITE . '/' . $caminho, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $resp];
}
/** Grava config/sicoob.php (o site e a tarefa agendada leem dele). */
function escrever_sic(array $c): void
{
    file_put_contents(RAIZ . '/config/sicoob.php', '<?php return ' . var_export($c, true) . ";\n");
}
/** Roda a tarefa agendada como o hPanel faria (CLI): [código de saída, saída]. */
function rodar_cron(): array
{
    $proc = proc_open([PHP_BINARY, RAIZ . '/cron/consultar_pix.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $canos);
    $saida = stream_get_contents($canos[1]) . stream_get_contents($canos[2]);
    return [proc_close($proc), $saida];
}

/** Gera o Pix da inscrição pelo site e devolve o txid. */
function gerar(int $id): string
{
    global $pdo, $cfg_sic;
    $r = pagamento_gerar_pix($pdo, $cfg_sic, $id);
    if ($r !== null) {
        echo "(gerar falhou: $r)\n";
    }
    $c = cobs_de($id);
    return (string) (end($c)['txid'] ?? '');
}
/** Uma segunda cobrança ATIVA da mesma inscrição (ex.: criada por um "tentar de novo"), feita direto no falso e no banco. */
function cob_extra(int $id): string
{
    global $pdo, $cfg_sic;
    $i = linha($id);
    $txid = sicoob_txid();
    $r = sicoob_criar_cob($cfg_sic, $txid, (float) $i['valor_total'], 3600, (string) $i['cpf'], (string) $i['nome'], 'Inscrição ' . $i['codigo']);
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status, copia_cola, expira_em)
                   VALUES (:t, 'inscricao', :id, :v, 'ATIVA', :c, NOW() + INTERVAL 1 HOUR)")
        ->execute([':t' => $txid, ':id' => $id, ':v' => $i['valor_total'], ':c' => sicoob_copia_cola($r['dados'] ?? [])]);
    return $txid;
}

// O teste usa config/sicoob.php (apontando para o falso; o site o lê para cancelar o Pix antigo depois de um pagamento)
// e config/email.php com SMTP inexistente (nenhum e-mail de verdade sai). Os originais são guardados e restaurados no fim.
$cfg_sic = ['client_id' => 'cliente-pagtest', 'certificado' => '', 'senha' => '', 'chave_pix' => 'chave-teste',
            'api' => 'http://127.0.0.1:' . PORTA_SICOOB, 'auth' => 'http://127.0.0.1:' . PORTA_SICOOB . '/token', 'site' => 'https://site.test'];
$arq_sic = RAIZ . '/config/sicoob.php';
$arq_em  = RAIZ . '/config/email.php';
// Os originais ficam guardados num arquivo temporário. Se ele já existe, a execução anterior morreu no meio
// (ex.: saída cortada por "| head") sem restaurar: os originais de verdade são os de lá, não os de teste que ficaram.
$copia_cfg = sys_get_temp_dir() . '/config-originais-pagtest.json';
if (is_file($copia_cfg)) {
    ['sic' => $orig_sic, 'em' => $orig_em] = json_decode((string) file_get_contents($copia_cfg), true);
} else {
    $orig_sic = is_file($arq_sic) ? file_get_contents($arq_sic) : null;
    $orig_em  = is_file($arq_em) ? file_get_contents($arq_em) : null;
    file_put_contents($copia_cfg, json_encode(['sic' => $orig_sic, 'em' => $orig_em]));
}
escrever_sic($cfg_sic);
file_put_contents($arq_em, "<?php return ['host' => '127.0.0.1', 'porta' => 25268, 'seguranca' => '', 'usuario' => 'contato@exemplo.test', 'senha' => 'x'];\n");
@unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
@unlink(sys_get_temp_dir() . '/sicoob_token_' . sha1($cfg_sic['client_id'] . '|' . $cfg_sic['auth']) . '.json');
$proc_sic  = mp_falso_subir(PORTA_SICOOB, 'sicoob_falso.php');
$proc_site = mp_falso_subir_site(PORTA_SITE, RAIZ);

limpar();
try {
    confere('relógio do banco = relógio do PHP', abs(strtotime((string) $pdo->query('SELECT NOW()')->fetchColumn()) - time()) <= 5, true);

    $pdo->exec("INSERT INTO cupons (nome, codigo, tipo, valor, quantidade) VALUES ('Teste', 'TSTPGCUPOM', 'fixo', 10, 1)");
    $cupom = (int) $pdo->lastInsertId();

    $ocupadas0 = vagas_ocupadas($pdo);
    $a = insc_teste(['cpf' => '90000000001', 'cupom_id' => $cupom], 'NOW() - INTERVAL 1 MINUTE');
    $b = insc_teste(['cpf' => '90000000002'], 'NOW() + INTERVAL 1 HOUR');
    $c = insc_teste(['cpf' => '90000000003']);
    confere('pendentes ocupam vaga antes de expirar', vagas_ocupadas($pdo), $ocupadas0 + 3);
    confere('cupom usado pela pendente', cupom_usos($pdo, $cupom), 1);

    confere('expira uma', inscricoes_expirar($pdo), 1);
    confere('vencida vira expirado', status_de($a), 'expirado');
    confere('dentro do prazo continua pendente', status_de($b), 'pendente');
    confere('sem prazo (antiga/painel) continua pendente', status_de($c), 'pendente');
    confere('expirada libera a vaga', vagas_ocupadas($pdo), $ocupadas0 + 2);
    confere('expirada devolve o uso do cupom', cupom_usos($pdo, $cupom), 0);

    confere('CPF da expirada fica livre', pagamento_cpf_ativo($pdo, '90000000001'), null);
    confere('CPF da pendente está ativo', pagamento_cpf_ativo($pdo, '90000000002')['status'] ?? null, 'pendente');
    confere('ativa de outra inscrição (exceto a própria)', pagamento_cpf_ativo($pdo, '90000000002', $b), null);

    try {
        $a2 = insc_teste(['cpf' => '90000000001'], 'NOW() + INTERVAL 1 HOUR');
        confere('mesmo CPF de uma expirada grava de novo', status_de($a2), 'pendente');
    } catch (PDOException $e) {
        confere('mesmo CPF de uma expirada grava de novo', $e->getMessage(), 'sem erro');
    }

    confere('sem limite de vagas sempre tem vaga', pagamento_tem_vaga($pdo, 0), true);
    confere('limite = ocupadas não tem vaga', pagamento_tem_vaga($pdo, vagas_ocupadas($pdo, 'bike')), false);
    confere('limite = ocupadas + 1 tem vaga', pagamento_tem_vaga($pdo, vagas_ocupadas($pdo, 'bike') + 1), true);

    // Vagas por modalidade (categorias passadas no teste: "light" fingindo ser corrida)
    $ativas_light = (int) $pdo->query("SELECT COUNT(*) FROM inscricoes WHERE status IN ('pendente', 'pago') AND categoria = 'light'")->fetchColumn();
    $cats_teste = [['slug' => 'light', 'modalidade' => 'corrida'], ['slug' => 'hard']];
    confere('corrida conta só as categorias de corrida', vagas_ocupadas($pdo, 'corrida', $cats_teste), $ativas_light);
    confere('bike conta o resto (inclusive categoria removida)', vagas_ocupadas($pdo, 'bike', $cats_teste), vagas_ocupadas($pdo) - $ativas_light);
    confere('sem categoria de corrida: corrida = 0', vagas_ocupadas($pdo, 'corrida', [['slug' => 'light']]), 0);
    confere('sem categoria de corrida: bike = todas', vagas_ocupadas($pdo, 'bike', [['slug' => 'light']]), vagas_ocupadas($pdo));
    confere('corrida lotada não tira vaga da bike', pagamento_tem_vaga($pdo, vagas_ocupadas($pdo, 'bike') + 1, 'bike'), true);

    $site = 'http://site.test';

    // ---- Gerar o Pix da inscrição (cobrança no Sicoob + QR-Code feito no servidor) ----
    $p11 = insc_teste(['cpf' => '90000000021'], 'NOW() + INTERVAL 6 HOUR');
    $n0 = sic_pedidos('PUT');
    confere('gerar: devolve null quando cria', pagamento_gerar_pix($pdo, $cfg_sic, $p11), null);
    $cobs = cobs_de($p11);
    confere('gerar: cria cobrança com QR (uma linha ATIVA)', [count($cobs), $cobs[0]['status'] ?? null], [1, 'ATIVA']);
    confere('gerar: cria cobrança com QR (imagem)', ($cobs[0]['qr_base64'] ?? '') !== '', true);
    confere('gerar: copia e cola guardado', str_starts_with((string) ($cobs[0]['copia_cola'] ?? ''), '00020126FALSO'), true);
    confere('gerar: valor da cobrança', $cobs[0]['valor'] ?? null, '130.00');
    confere('gerar: vence junto com a inscrição', $cobs[0]['expira_em'] ?? null, linha($p11)['expira_em']);
    $put = null;
    foreach (sic_estado()['pedidos'] ?? [] as $x) {
        if ($x['metodo'] === 'PUT') {
            $put = $x;
        }
    }
    confere('gerar: valor.original = total da inscrição', $put['corpo']['valor']['original'] ?? null, '130.00');
    $exp = (int) ($put['corpo']['calendario']['expiracao'] ?? 0);
    confere('gerar: expiração = segundos até o prazo', $exp > 6 * 3600 - 30 && $exp <= 6 * 3600, true);
    confere('gerar: CPF do devedor', $put['corpo']['devedor']['cpf'] ?? null, '90000000021');
    $atual = pagamento_pix_atual($pdo, $p11);
    confere('Pix atual: copia e cola', str_starts_with((string) ($atual['copia_cola'] ?? ''), '00020126FALSO'), true);
    confere('Pix atual: imagem', ($atual['qr_base64'] ?? '') !== '', true);
    confere('Pix atual: vence junto com a inscrição', $atual['expira_em'] ?? null, linha($p11)['expira_em']);
    confere('gerar: reaproveita a ativa', [pagamento_gerar_pix($pdo, $cfg_sic, $p11), sic_pedidos('PUT'), count(cobs_de($p11))], [null, $n0 + 1, 1]);

    $p12 = insc_teste(['cpf' => '90000000022'], 'NOW() - INTERVAL 1 MINUTE');
    inscricoes_expirar($pdo);
    confere('gerar: não gera Pix de expirada', is_string(pagamento_gerar_pix($pdo, $cfg_sic, $p12)), true);
    $pg = insc_teste(['cpf' => '90000000029', 'status' => 'pago', 'pago_em' => date('Y-m-d H:i:s')], 'NOW() + INTERVAL 1 HOUR');
    confere('gerar: não gera Pix de paga', is_string(pagamento_gerar_pix($pdo, $cfg_sic, $pg)), true);

    $p13 = insc_teste(['cpf' => '90000000023'], 'NOW() + INTERVAL 6 HOUR');
    $r = pagamento_gerar_pix($pdo, ['api' => 'http://127.0.0.1:25269'] + $cfg_sic, $p13);
    confere('gerar: Sicoob fora do ar devolve o motivo', is_string($r) && $r !== '', true);
    confere('gerar: Sicoob fora do ar, inscrição continua pendente', status_de($p13), 'pendente');
    confere('gerar: Sicoob fora do ar, nenhuma linha em cobrancas', count(cobs_de($p13)), 0);
    $r = pagamento_gerar_pix($pdo, ['client_id' => 'outro-cliente', 'auth' => 'http://127.0.0.1:25269/token'] + $cfg_sic, $p13);
    confere('gerar: token recusado devolve o motivo', [is_string($r) && $r !== '', status_de($p13), count(cobs_de($p13))], [true, 'pendente', 0]);
    confere('sem Pix: atual é null', pagamento_pix_atual($pdo, $p13), null);
    confere('gerar: tentar de novo depois da falha cria', [pagamento_gerar_pix($pdo, $cfg_sic, $p13), count(cobs_de($p13))], [null, 1]);

    // ---- Aplicar a cobrança como o Sicoob a descreve ----
    $p1 = insc_teste(['cpf' => '90000000011'], 'NOW() + INTERVAL 1 HOUR');
    $t1 = gerar($p1);
    sic_pagar($t1);
    $cob1 = sic_cob($t1);
    confere('aplicar: pago', pagamento_cobranca_aplicar($pdo, $cob1, [], $site, null), 'pago');
    $l = linha($p1);
    confere('aplicar: pago, status', $l['status'], 'pago');
    confere('aplicar: pago, pagamento_txid', $l['pagamento_txid'], $t1);
    confere('aplicar: pago, pago_em preenchido', !empty($l['pago_em']), true);
    confere('aplicar: pago, tentou o e-mail de confirmação', $l['email_pago_erro'], 'e-mail não configurado');
    $c = cob_db($t1);
    confere('aplicar: cobrança CONCLUIDA no banco', [$c['status'] ?? null, $c['valor_pago'] ?? null, !empty($c['e2e_id']), !empty($c['pago_em'])],
            ['CONCLUIDA', '130.00', true, true]);
    $pdo->exec("UPDATE inscricoes SET email_pago_erro = 'MARCA' WHERE id = $p1");
    confere('aplicar: repetido', pagamento_cobranca_aplicar($pdo, $cob1, [], $site, null), 'repetido');
    confere('aplicar: repetido, pago_em igual', linha($p1)['pago_em'], $l['pago_em']);
    confere('aplicar: repetido, nenhuma nova tentativa de e-mail', linha($p1)['email_pago_erro'], 'MARCA');

    $p2 = insc_teste(['cpf' => '90000000012'], 'NOW() + INTERVAL 1 HOUR');
    $t2 = gerar($p2);
    sic_pagar($t2, '100.00');
    confere('aplicar: valor diferente', pagamento_cobranca_aplicar($pdo, sic_cob($t2), [], $site, null), 'valor_divergente');
    confere('aplicar: valor diferente, continua pendente', status_de($p2), 'pendente');
    confere('aplicar: valor diferente, alerta', str_contains((string) linha($p2)['pagamento_alerta'], 'valor diferente'), true);
    confere('aplicar: valor diferente, alerta tem o txid', str_contains((string) linha($p2)['pagamento_alerta'], $t2), true);
    confere('aplicar: valor diferente, valor pago guardado', cob_db($t2)['valor_pago'] ?? null, '100.00');

    $p3 = insc_teste(['cpf' => '90000000013'], 'NOW() + INTERVAL 1 HOUR');
    $t3 = gerar($p3);
    sic_pagar($t3);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $p3");
    inscricoes_expirar($pdo);
    confere('aplicar: expirada com vaga', pagamento_cobranca_aplicar($pdo, sic_cob($t3), [], $site, null), 'pago_atrasado');
    confere('aplicar: expirada com vaga, paga', [status_de($p3), linha($p3)['pagamento_txid']], ['pago', $t3]);

    $p4 = insc_teste(['cpf' => '90000000014'], 'NOW() + INTERVAL 1 HOUR');
    $t4 = gerar($p4);
    sic_pagar($t4);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $p4");
    inscricoes_expirar($pdo);
    confere('aplicar: expirada sem vaga', pagamento_cobranca_aplicar($pdo, sic_cob($t4), ['bike' => vagas_ocupadas($pdo, 'bike')], $site, null), 'sem_vaga');
    $l = linha($p4);
    confere('aplicar: sem vaga, fica paga', $l['status'], 'pago');
    confere('aplicar: sem vaga, alerta devolver', str_contains((string) $l['pagamento_alerta'], 'paga sem vaga — devolver o dinheiro'), true);
    confere('aplicar: sem vaga, não manda e-mail de confirmação', $l['email_pago_erro'], null);

    $p5 = insc_teste(['cpf' => '90000000015'], 'NOW() + INTERVAL 1 HOUR');
    $t5 = gerar($p5);
    sic_pagar($t5);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $p5");
    inscricoes_expirar($pdo);
    insc_teste(['cpf' => '90000000015'], 'NOW() + INTERVAL 1 HOUR'); // refez a inscrição
    confere('aplicar: expirada com o CPF ativo noutra', pagamento_cobranca_aplicar($pdo, sic_cob($t5), [], $site, null), 'sem_vaga');

    // Duas cobranças da mesma inscrição, as duas pagas: a primeira quita; a segunda é duplicidade
    $p6 = insc_teste(['cpf' => '90000000016'], 'NOW() + INTERVAL 1 HOUR');
    $t6a = gerar($p6);
    $t6b = cob_extra($p6);
    sic_pagar($t6a);
    sic_pagar($t6b);
    confere('aplicar: duas cobranças pagas, a primeira quita', pagamento_cobranca_aplicar($pdo, sic_cob($t6a), [], $site, null), 'pago');
    confere('aplicar: duas cobranças pagas, a segunda dá duplicidade', pagamento_cobranca_aplicar($pdo, sic_cob($t6b), [], $site, null), 'duplicidade');
    $l = linha($p6);
    confere('aplicar: duplicidade, alerta devolver', str_contains((string) $l['pagamento_alerta'], 'pagamento em duplicidade — devolver o dinheiro'), true);
    confere('aplicar: duplicidade, alerta com o txid', str_contains((string) $l['pagamento_alerta'], $t6b), true);
    confere('aplicar: duplicidade, a que quitou não muda', $l['pagamento_txid'], $t6a);
    confere('aplicar: duplicidade, alerta não repete', substr_count((string) $l['pagamento_alerta'], 'duplicidade'), 1);

    $p7 = insc_teste(['cpf' => '90000000017'], 'NOW() + INTERVAL 1 HOUR');
    $t7 = gerar($p7);
    $pdo->exec("UPDATE inscricoes SET status = 'cancelado' WHERE id = $p7");
    sic_pagar($t7);
    confere('aplicar: cancelada + paga → duplicidade', pagamento_cobranca_aplicar($pdo, sic_cob($t7), [], $site, null), 'duplicidade');
    confere('aplicar: cancelada continua cancelada', status_de($p7), 'cancelado');

    // Estorno (devolução) da cobrança que quitou
    $dev = sic_cob($t1);
    $dev['pix'][0]['devolucoes'] = [['id' => 'D1', 'valor' => '130.00', 'status' => 'DEVOLVIDO']];
    confere('aplicar: devolução da que quitou → estornado', pagamento_cobranca_aplicar($pdo, $dev, [], $site, null), 'estornado');
    confere('aplicar: estornado, continua pago e com alerta', [status_de($p1), str_contains((string) linha($p1)['pagamento_alerta'], 'estornado no Sicoob')], ['pago', true]);

    // Ainda não paga: só atualiza a cobrança
    $p8 = insc_teste(['cpf' => '90000000018'], 'NOW() + INTERVAL 1 HOUR');
    $t8 = gerar($p8);
    confere('aplicar: ATIVA só atualiza', pagamento_cobranca_aplicar($pdo, sic_cob($t8), [], $site, null), 'atualizado');
    confere('aplicar: ATIVA, continua pendente', status_de($p8), 'pendente');

    // txid desconhecido ou de um pedido da loja: não mexe em inscrição
    confere('aplicar: txid desconhecido', pagamento_cobranca_aplicar($pdo, ['txid' => 'NAOEXISTE123', 'status' => 'CONCLUIDA', 'pix' => [['valor' => '130.00']]], [], $site, null), 'desconhecido');
    $pdo->prepare("INSERT INTO cobrancas (txid, origem, ref_id, valor, status) VALUES ('TSTPGPEDIDO0001', 'pedido', :id, 130.00, 'ATIVA')")->execute([':id' => $p8]);
    confere('aplicar: cobrança de pedido', pagamento_cobranca_aplicar($pdo, ['txid' => 'TSTPGPEDIDO0001', 'status' => 'CONCLUIDA', 'pix' => [['valor' => '130.00']]], [], $site, null), 'desconhecido');
    confere('aplicar: cobrança de pedido não mexe na inscrição de mesmo id', [status_de($p8), linha($p8)['pagamento_txid']], ['pendente', null]);
    confere('aplicar: sem txid', pagamento_cobranca_aplicar($pdo, ['status' => 'CONCLUIDA'], [], $site, null), 'desconhecido');

    // ---- Confirmada à mão; o atleta pagou pelo Pix do Sicoob ----
    $forma = fn (int $id, ?string $f) => $pdo->prepare('UPDATE inscricoes SET pagamento_forma = :f WHERE id = :id')->execute([':f' => $f, ':id' => $id]);
    $m1 = insc_teste(['cpf' => '90000000031', 'status' => 'pago', 'pago_em' => date('Y-m-d H:i:s')]);
    $forma($m1, 'dinheiro');
    $tm1 = cob_extra($m1);
    sic_pagar($tm1);
    confere('manual em dinheiro + Pix pago → duplicidade', pagamento_cobranca_aplicar($pdo, sic_cob($tm1), [], $site, null), 'duplicidade');

    $m2 = insc_teste(['cpf' => '90000000032', 'status' => 'pago', 'pago_em' => date('Y-m-d H:i:s')]);
    $forma($m2, 'pix_sicoob');
    $tm2 = cob_extra($m2);
    sic_pagar($tm2);
    confere('manual como Pix Sicoob + cobrança paga → vinculado', pagamento_cobranca_aplicar($pdo, sic_cob($tm2), [], $site, null), 'vinculado');
    $l = linha($m2);
    confere('vinculado: pagamento_txid', $l['pagamento_txid'], $tm2);
    confere('vinculado: sem alerta', $l['pagamento_alerta'], null);
    confere('vinculado: continua paga', $l['status'], 'pago');
    $tm2b = cob_extra($m2);
    sic_pagar($tm2b);
    confere('segunda cobrança paga depois de ligada → duplicidade', pagamento_cobranca_aplicar($pdo, sic_cob($tm2b), [], $site, null), 'duplicidade');

    // Review Focus 5: o admin confirma à mão como "Pix Sicoob" uma inscrição cuja cobrança já foi paga (o site ainda não sabe).
    // O painel faz como admin/acao.php: marca paga com a forma e manda cancelar os Pix que ainda valem.
    $m3 = insc_teste(['cpf' => '90000000033'], 'NOW() + INTERVAL 1 HOUR');
    $tm3 = gerar($m3);
    sic_pagar($tm3);
    $pdo->prepare("UPDATE inscricoes SET status = 'pago', pago_em = NOW(), pagamento_forma = 'pix_sicoob' WHERE id = :id")->execute([':id' => $m3]);
    confere('manual pix_sicoob com cobrança já paga: nada a cancelar', pagamento_cancelar_pix_pendentes($pdo, $cfg_sic, $m3, '', [], $site, null), 0);
    $l = linha($m3);
    confere('manual pix_sicoob com cobrança já paga vira vinculado', [$l['status'], $l['pagamento_txid'], $l['pagamento_alerta'], cob_db($tm3)['status'] ?? null],
        ['pago', $tm3, null, 'CONCLUIDA']);

    // "Conferir" numa paga à mão: só procura o Pix se a forma for Pix Sicoob
    $m4 = insc_teste(['cpf' => '90000000035', 'status' => 'pago', 'pago_em' => date('Y-m-d H:i:s')]);
    $tm4 = cob_extra($m4);
    sic_pagar($tm4);
    $forma($m4, 'dinheiro');
    pagamento_consultar($pdo, $cfg_sic, linha($m4), [], $site, null);
    confere('conferir numa paga em dinheiro não liga a cobrança', linha($m4)['pagamento_txid'], null);
    confere('conferir numa paga em dinheiro: Pix pago vira alerta de duplicidade', str_contains((string) linha($m4)['pagamento_alerta'], 'duplicidade'), true);
    $forma($m4, 'pix_sicoob');
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '$tm4'");
    pagamento_consultar($pdo, $cfg_sic, linha($m4), [], $site, null);
    confere('conferir numa paga como Pix Sicoob liga a cobrança (e some o alerta de duplicidade dela)', [linha($m4)['pagamento_txid'], linha($m4)['pagamento_alerta']], [$tm4, null]);

    // ---- Consultar (a página pergunta; o site consulta o Sicoob no máximo a cada 10 s) ----
    $p20 = insc_teste(['cpf' => '90000000040'], 'NOW() + INTERVAL 1 HOUR');
    $t20 = gerar($p20);
    sic_pagar($t20);
    $g0 = sic_pedidos('GET');
    pagamento_consultar($pdo, $cfg_sic, linha($p20), [], $site, null);
    confere('consultar: cobrança paga vira pago', [status_de($p20), linha($p20)['pagamento_txid']], ['pago', $t20]);
    confere('consultar: chamou a API uma vez', sic_pedidos('GET'), $g0 + 1);

    $p21 = insc_teste(['cpf' => '90000000041'], 'NOW() + INTERVAL 1 HOUR');
    gerar($p21);
    $g1 = sic_pedidos('GET');
    $n1 = pagamento_consultar($pdo, $cfg_sic, linha($p21), [], $site, null);
    $res21 = null;
    $n2 = pagamento_consultar($pdo, $cfg_sic, linha($p21), [], $site, null, $res21);
    confere('consultar: no máximo a cada 10 s', sic_pedidos('GET'), $g1 + 1);
    confere('consultar: devolve quantas o Sicoob respondeu', [$n1, $n2], [1, 0]);
    confere('consultar: resumo conta a pulada pelos 10 s', $res21, ['consultadas' => 0, 'recentes' => 1, 'falhas' => 0]);
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE ref_id = $p21 AND origem = 'inscricao'");
    $res21 = null;
    $cfg_fora = ['api' => 'http://127.0.0.1:' . PORTA_MORTA, 'auth' => 'http://127.0.0.1:' . PORTA_MORTA . '/token', 'client_id' => 'morto-consulta'] + $cfg_sic;
    confere('consultar: Sicoob fora do ar → 0 e falha no resumo', [pagamento_consultar($pdo, $cfg_fora, linha($p21), [], $site, null, $res21), $res21['falhas'] ?? null], [0, 1]);
    confere('consultar: consultado_em marcado', !empty(cobs_de($p21)[0]['consultado_em']), true);

    // Cobrança já CONCLUIDA no banco, mas a confirmação falhou no meio: a consulta reaplica
    $p22 = insc_teste(['cpf' => '90000000042'], 'NOW() + INTERVAL 1 HOUR');
    $t22 = gerar($p22);
    sic_pagar($t22);
    $pdo->exec("UPDATE cobrancas SET status = 'CONCLUIDA' WHERE txid = '$t22'");
    pagamento_consultar($pdo, $cfg_sic, linha($p22), [], $site, null);
    confere('consultar: reaplica cobrança paga não processada', status_de($p22), 'pago');

    // Pix pago no último minuto; a inscrição expirou antes da consulta → ainda confirma
    $p23 = insc_teste(['cpf' => '90000000043'], 'NOW() + INTERVAL 1 HOUR');
    $t23 = gerar($p23);
    sic_pagar($t23);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $p23");
    $pdo->exec("UPDATE cobrancas SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE txid = '$t23'");
    inscricoes_expirar($pdo);
    pagamento_consultar($pdo, $cfg_sic, linha($p23), [], $site, null);
    confere('consultar: expirada com Pix pago confirma (pago_atrasado)', status_de($p23), 'pago');

    // Duas cobranças ATIVAS (clique duplo antigo / "tentar de novo"); o atleta pagou a mais antiga → a consulta acha
    $p24 = insc_teste(['cpf' => '90000000047'], 'NOW() + INTERVAL 1 HOUR');
    $t24a = gerar($p24);
    $t24b = cob_extra($p24);
    sic_pagar($t24a);
    pagamento_consultar($pdo, $cfg_sic, linha($p24), [], $site, null);
    confere('consultar: duas ativas, a mais antiga paga → pago', [status_de($p24), linha($p24)['pagamento_txid']], ['pago', $t24a]);
    confere('consultar: duas ativas, a outra foi cancelada', cob_db($t24b)['status'] ?? null, 'REMOVIDA_PELO_USUARIO_RECEBEDOR');

    // Paga, mas sobrou uma cobrança ATIVA (o cancelamento falhou); paga depois → alerta de duplicidade
    $p25 = insc_teste(['cpf' => '90000000048'], 'NOW() + INTERVAL 1 HOUR');
    $t25a = gerar($p25);
    sic_pagar($t25a);
    pagamento_consultar($pdo, $cfg_sic, linha($p25), [], $site, null);
    $t25b = cob_extra($p25); // sobrou ativa
    sic_pagar($t25b);
    pagamento_consultar($pdo, $cfg_sic, linha($p25), [], $site, null);
    $l = linha($p25);
    confere('consultar: paga + ativa que sobrou paga depois → duplicidade', [$l['status'], $l['pagamento_txid'], str_contains((string) $l['pagamento_alerta'], 'duplicidade — devolver o dinheiro (Sicoob ' . $t25b)],
            ['pago', $t25a, true]);

    // Primeira cobrança paga com valor diferente; nova cobrança paga certo → pago (a divergente não tapa a nova)
    $p26 = insc_teste(['cpf' => '90000000049'], 'NOW() + INTERVAL 1 HOUR');
    $t26a = gerar($p26);
    sic_pagar($t26a, '100.00');
    pagamento_consultar($pdo, $cfg_sic, linha($p26), [], $site, null);
    confere('consultar: valor diferente fica pendente', [status_de($p26), cob_db($t26a)['status'] ?? null], ['pendente', 'CONCLUIDA']);
    $t26b = gerar($p26);
    confere('consultar: nova cobrança depois da divergente', $t26b !== $t26a && $t26b !== '', true);
    sic_pagar($t26b);
    pagamento_consultar($pdo, $cfg_sic, linha($p26), [], $site, null);
    confere('consultar: divergente e depois nova paga certo → pago', [status_de($p26), linha($p26)['pagamento_txid']], ['pago', $t26b]);

    // Geração serializada: com a trava da inscrição tomada por outra conexão (outra aba gerando), não cria cobrança
    $p27 = insc_teste(['cpf' => '90000000050'], 'NOW() + INTERVAL 1 HOUR');
    $cb = require RAIZ . '/config/banco.php';
    $outra = new PDO('mysql:host=' . $cb['host'] . ';dbname=' . $cb['nome'] . ';charset=utf8mb4', $cb['usuario'], $cb['senha']);
    $outra->query("SELECT GET_LOCK('pedal_solidario_pix_$p27', 0)");
    $r = pagamento_gerar_pix($pdo, $cfg_sic, $p27, 1);
    confere('gerar: com outra geração em andamento não cria outra', [is_string($r), count(cobs_de($p27))], [true, 0]);
    $outra->query("SELECT RELEASE_LOCK('pedal_solidario_pix_$p27')");
    $outra = null;
    confere('gerar: duas chamadas seguidas criam uma só', [pagamento_gerar_pix($pdo, $cfg_sic, $p27), pagamento_gerar_pix($pdo, $cfg_sic, $p27), count(cobs_de($p27))], [null, null, 1]);
    confere('gerar: a trava é solta', (int) $pdo->query("SELECT IS_FREE_LOCK('pedal_solidario_vagas')")->fetchColumn() === 1
            && (int) $pdo->query("SELECT IS_FREE_LOCK('pedal_solidario_pix_$p27')")->fetchColumn() === 1, true);

    // ---- Trava de vagas ocupada (outra conexão segurando): o Pix recebido nunca se perde ----
    $outra = new PDO('mysql:host=' . $cb['host'] . ';dbname=' . $cb['nome'] . ';charset=utf8mb4', $cb['usuario'], $cb['senha']);
    $outra->query("SELECT GET_LOCK('pedal_solidario_vagas', 0)");
    // Paga à mão (dinheiro) + Pix pago: duplicidade não depende da trava, o alerta sai na hora
    $tv1i = insc_teste(['cpf' => '90000000070', 'status' => 'pago', 'pago_em' => date('Y-m-d H:i:s')]);
    $forma($tv1i, 'dinheiro');
    $tv1 = cob_extra($tv1i);
    sic_pagar($tv1);
    $t0 = microtime(true);
    confere('trava ocupada: paga + Pix pago → duplicidade sem esperar a trava', [pagamento_cobranca_aplicar($pdo, sic_cob($tv1), [], $site, null), microtime(true) - $t0 < 5], ['duplicidade', true]);
    confere('trava ocupada: alerta de duplicidade gravado e cobrança CONCLUIDA', [str_contains((string) linha($tv1i)['pagamento_alerta'], 'duplicidade — devolver o dinheiro (Sicoob ' . $tv1), cob_db($tv1)['status'] ?? null], [true, 'CONCLUIDA']);
    // Expirada + Pix pago no último minuto: sem a trava (10 s) a confirmação falha, mas a cobrança continua ATIVA no banco
    $tv2i = insc_teste(['cpf' => '90000000071'], 'NOW() + INTERVAL 1 HOUR');
    $tv2 = gerar($tv2i);
    sic_pagar($tv2);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $tv2i");
    $pdo->exec("UPDATE cobrancas SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE txid = '$tv2'");
    inscricoes_expirar($pdo);
    $erro_trava = null;
    try {
        pagamento_consultar_cobranca($pdo, $cfg_sic, $tv2, [], $site, null);
    } catch (RuntimeException $e) {
        $erro_trava = $e->getMessage();
    }
    confere('trava ocupada: expirada paga não confirma agora (lança)', $erro_trava, 'trava de vagas indisponível');
    confere('trava ocupada: cobrança continua ATIVA (não some das consultas)', [cob_db($tv2)['status'] ?? null, status_de($tv2i)], ['ATIVA', 'expirado']);
    $outra->query("SELECT RELEASE_LOCK('pedal_solidario_vagas')");
    $outra = null;
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '$tv2'"); // passa dos 10 s
    pagamento_consultar_pendentes($pdo, $cfg_sic, [], $site, null);
    confere('trava livre de novo: o cron confirma a expirada paga', [status_de($tv2i), linha($tv2i)['pagamento_txid'], cob_db($tv2)['status'] ?? null], ['pago', $tv2, 'CONCLUIDA']);

    // Cron: sem página aberta, a consulta das pendentes confirma (pendente e expirada há pouco)
    $p28 = insc_teste(['cpf' => '90000000051'], 'NOW() + INTERVAL 1 HOUR');
    $t28 = gerar($p28);
    sic_pagar($t28);
    $p29 = insc_teste(['cpf' => '90000000055'], 'NOW() + INTERVAL 1 HOUR');
    $t29 = gerar($p29);
    sic_pagar($t29);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE id = $p29");
    $pdo->exec("UPDATE cobrancas SET expira_em = NOW() - INTERVAL 1 MINUTE WHERE txid = '$t29'");
    inscricoes_expirar($pdo);
    $rc = pagamento_consultar_pendentes($pdo, $cfg_sic, [], $site, null);
    confere('cron: confirma pendente paga sem página aberta', [status_de($p28), linha($p28)['pagamento_txid']], ['pago', $t28]);
    confere('cron: confirma expirada paga no último minuto', [status_de($p29), linha($p29)['pagamento_txid']], ['pago', $t29]);
    confere('cron: conta consultadas e pagas', [$rc['consultadas'] >= 2, $rc['pagas'] >= 2], [true, true]);
    $g2 = sic_pedidos('GET');
    pagamento_consultar_pendentes($pdo, $cfg_sic, [], $site, null);
    confere('cron: rodar de novo logo em seguida não consulta de novo', sic_pedidos('GET'), $g2);
    // Paga e reaberta no painel (volta a pendente com o txid antigo): a cobrança que quitou não é consultada para sempre
    $pdo->exec("UPDATE inscricoes SET status = 'pendente', pago_em = NULL, expira_em = NULL, pagamento_forma = NULL WHERE id = $p28");
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '$t28'");
    pagamento_consultar_pendentes($pdo, $cfg_sic, [], $site, null);
    confere('cron: reaberta não consulta a cobrança que já quitou', cob_db($t28)['consultado_em'], null);

    // ---- Pix de teste do painel (R$ 0,01, origem 'pedido', ref_id 0): nunca mexe em inscrição ----
    $tt = 'TSTPG' . substr(sicoob_txid(), 0, 27);
    $r = pagamento_pix_teste_criar($pdo, $cfg_sic, '52998224725', 'Admin Teste', $tt);
    confere('pix teste: criado', is_array($r) ? $r['txid'] : $r, $tt);
    $ct = cob_db($tt);
    confere('pix teste: linha', [$ct['origem'] ?? null, (int) ($ct['ref_id'] ?? -1), $ct['valor'] ?? null, $ct['status'] ?? null], ['pedido', 0, '0.01', 'ATIVA']);
    confere('pix teste: QR e copia e cola', [!empty($ct['qr_base64']), !empty($ct['copia_cola'])], [true, true]);
    confere('pix teste: vence em 10 min', abs(strtotime((string) $ct['expira_em']) - (time() + 600)) <= 5, true);
    confere('pix teste: valor no Sicoob', sic_cob($tt)['valor']['original'] ?? null, '0.01');
    confere('pix teste: é o último', pagamento_pix_teste_ultimo($pdo)['txid'] ?? null, $tt);
    confere('pix teste: consulta logo depois de criar espera os 10 s', is_string(pagamento_pix_teste_consultar($pdo, $cfg_sic, $tt)), true);
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '$tt'");
    pagamento_consultar_pendentes($pdo, $cfg_sic, [], $site, null);
    confere('pix teste: o cron não consulta', cob_db($tt)['consultado_em'], null);
    sic_pagar($tt);
    confere('pix teste: consultar', pagamento_pix_teste_consultar($pdo, $cfg_sic, $tt), null);
    $ct = cob_db($tt);
    confere('pix teste: paga', [$ct['status'], $ct['valor_pago'], !empty($ct['e2e_id']), !empty($ct['pago_em'])], ['CONCLUIDA', '0.01', true, true]);
    confere('pix teste: nenhuma inscrição ligada', (int) $pdo->query("SELECT COUNT(*) FROM inscricoes WHERE pagamento_txid = '$tt'")->fetchColumn(), 0);
    $g = sic_pedidos('GET');
    confere('pix teste: consultar de novo logo em seguida recusa', is_string(pagamento_pix_teste_consultar($pdo, $cfg_sic, $tt)), true);
    confere('pix teste: e não chama a API', sic_pedidos('GET'), $g);
    $ti = gerar(insc_teste(['cpf' => '90000000034'], 'NOW() + INTERVAL 1 HOUR'));
    confere('pix teste: não consulta cobrança de inscrição', is_string(pagamento_pix_teste_consultar($pdo, $cfg_sic, $ti)), true);
    confere('pix teste: CPF inválido recusado', is_string(pagamento_pix_teste_criar($pdo, $cfg_sic, '123', 'Admin')), true);
    $cfg_morto = ['api' => 'http://127.0.0.1:' . PORTA_MORTA, 'auth' => 'http://127.0.0.1:' . PORTA_MORTA . '/token', 'client_id' => 'morto-pixteste'] + $cfg_sic;
    confere('pix teste: Sicoob fora do ar devolve o motivo', is_string(pagamento_pix_teste_criar($pdo, $cfg_morto, '52998224725', 'Admin', 'TSTPG' . substr(sicoob_txid(), 0, 27))), true);

    // ---- Cancelar o Pix que ainda vale (pagou por fora ou foi cancelada) ----
    $pc = insc_teste(['cpf' => '90000000044'], 'NOW() + INTERVAL 1 HOUR');
    $tc = gerar($pc);
    confere('cancelar: ativa vira removida', pagamento_cancelar_pix_pendentes($pdo, $cfg_sic, $pc), 1);
    confere('cancelar: removida no Sicoob', sic_estado()['cobrancas'][$tc]['status'] ?? null, 'REMOVIDA_PELO_USUARIO_RECEBEDOR');
    confere('cancelar: removida no banco', cob_db($tc)['status'] ?? null, 'REMOVIDA_PELO_USUARIO_RECEBEDOR');
    confere('cancelar: deixa de ser o Pix atual', pagamento_pix_atual($pdo, $pc), null);
    confere('cancelar: sem configuração não cancela nada', pagamento_cancelar_pix_pendentes($pdo, null, $pc), 0);

    $pa = insc_teste(['cpf' => '90000000045'], 'NOW() + INTERVAL 1 HOUR');
    $ta = gerar($pa);
    sic_pagar($ta); // pago lá, o site ainda não sabe
    confere('cancelar: já paga não conta como cancelada', pagamento_cancelar_pix_pendentes($pdo, $cfg_sic, $pa), 0);
    confere('cancelar: já paga é aplicada', [status_de($pa), linha($pa)['pagamento_txid'], cob_db($ta)['status'] ?? null], ['pago', $ta, 'CONCLUIDA']);

    // Paga uma cobrança: a outra ativa da mesma inscrição é cancelada
    $pb = insc_teste(['cpf' => '90000000046'], 'NOW() + INTERVAL 1 HOUR');
    $tba = gerar($pb);
    $tbb = cob_extra($pb);
    sic_pagar($tba);
    confere('pagar uma: aplicada', pagamento_cobranca_aplicar($pdo, sic_cob($tba), [], $site, null), 'pago');
    confere('pagar uma: a outra ativa foi cancelada', [cob_db($tbb)['status'] ?? null, sic_estado()['cobrancas'][$tbb]['status'] ?? null],
            ['REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);

    // ---- Não se exclui inscrição que ainda pode ser paga ou que tem pagamento registrado ----
    $p32 = insc_teste(['cpf' => '90000000052'], 'NOW() + INTERVAL 1 HOUR');
    confere('excluir pendente dentro do prazo é recusado', is_string(pagamento_motivo_nao_excluir($pdo, linha($p32))), true);
    $p33 = insc_teste(['cpf' => '90000000053']);
    confere('excluir pendente feita à mão (sem prazo, sem pagamento) pode', pagamento_motivo_nao_excluir($pdo, linha($p33)), null);
    confere('excluir inscrição com Pix do Sicoob pago é recusado', is_string(pagamento_motivo_nao_excluir($pdo, linha($p1))), true);
    $p34 = insc_teste(['cpf' => '90000000054', 'status' => 'pago']);
    $pdo->prepare("INSERT INTO pagamentos (inscricao_id, mp_id, metodo, status, valor) VALUES (:id, 'TSTPG-MP-1', 'pix', 'approved', 130.00)")->execute([':id' => $p34]);
    confere('excluir inscrição com pagamento do Mercado Pago (histórico) é recusado', is_string(pagamento_motivo_nao_excluir($pdo, linha($p34))), true);
    // Expirada com Pix vencido há pouco e ainda ATIVO: só depois de 48 h (uma consulta, que pode ter falhado, não libera)
    $p35 = insc_teste(['cpf' => '90000000056'], 'NOW() + INTERVAL 1 HOUR');
    $t35 = gerar($p35);
    $pdo->exec("UPDATE inscricoes SET expira_em = NOW() - INTERVAL 10 MINUTE WHERE id = $p35");
    $pdo->exec("UPDATE cobrancas SET expira_em = NOW() - INTERVAL 10 MINUTE, consultado_em = NULL WHERE txid = '$t35'");
    inscricoes_expirar($pdo);
    $m35 = pagamento_motivo_nao_excluir($pdo, linha($p35));
    confere('excluir expirada com Pix vencido há pouco e não conferido é recusado', [is_string($m35), str_contains((string) $m35, 'Consultar agora')], [true, true]);
    $pdo->exec("UPDATE cobrancas SET consultado_em = expira_em + INTERVAL 1 MINUTE WHERE txid = '$t35'");
    confere('excluir: conferido logo no vencimento ainda é recusado', is_string(pagamento_motivo_nao_excluir($pdo, linha($p35))), true);
    $pdo->exec("UPDATE cobrancas SET consultado_em = NOW() WHERE txid = '$t35'");
    confere('excluir: consultado depois do vencimento (a consulta pode ter falhado) ainda é recusado', is_string(pagamento_motivo_nao_excluir($pdo, linha($p35))), true);
    $pdo->exec("UPDATE cobrancas SET expira_em = NOW() - INTERVAL 49 HOUR, consultado_em = NULL WHERE txid = '$t35'");
    confere('excluir: Pix vencido há mais de 48 h pode', pagamento_motivo_nao_excluir($pdo, linha($p35)), null);
    // ---- Páginas públicas, com o site de pé (php -S) e o Sicoob falso ----
    $pe = insc_teste(['cpf' => '90000000060'], 'NOW() + INTERVAL 1 HOUR');
    $te = gerar($pe);
    $ce = linha($pe)['codigo'];
    [$http, $resp] = chamar("pagamento_status.php?c=$ce");
    confere('status: pendente antes de pagar', [$http, json_decode($resp, true)], [200, ['status' => 'pendente']]);
    sic_pagar($te);
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '$te'"); // passa dos 10 s entre consultas
    [$http, $resp] = chamar("pagamento_status.php?c=$ce");
    confere('status: pago depois de pagar no falso', [$http, json_decode($resp, true)], [200, ['status' => 'pago']]);
    confere('status: pago com o txid', linha($pe)['pagamento_txid'], $te);
    [$http] = chamar('pagamento_status.php?c=FFFFFFFFFF');
    confere('status: código desconhecido → 404', $http, 404);

    // "Tentar de novo": gera o Pix pelo endpoint (JSON limpo, mesmo com o debug local mostrando os erros)
    $pp = insc_teste(['cpf' => '90000000061'], 'NOW() + INTERVAL 1 HOUR');
    [$http, $resp] = chamar('pagamento_pix.php', 'POST', 'c=' . linha($pp)['codigo']);
    $j = json_decode($resp, true);
    confere('pix: gera pelo endpoint', [$http, $j['ok'] ?? null, strlen((string) ($j['pix']['qr_base64'] ?? '')) > 100,
            ($j['pix']['copia_cola'] ?? '') === (cobs_de($pp)[0]['copia_cola'] ?? null)], [200, true, true, true]);
    confere('pix: JSON sem avisos do PHP', str_contains($resp, 'Deprecated') || str_contains($resp, 'Warning'), false);
    [$http] = chamar('pagamento_pix.php');
    confere('pix: só POST', $http, 405);

    // Sicoob fora do ar: responde ok:false, sem gravar cobrança e sem oferecer cartão
    $pf = insc_teste(['cpf' => '90000000062'], 'NOW() + INTERVAL 1 HOUR');
    escrever_sic(['api' => 'http://127.0.0.1:' . PORTA_MORTA, 'auth' => 'http://127.0.0.1:' . PORTA_MORTA . '/token'] + $cfg_sic);
    try {
        [$http, $resp] = chamar('pagamento_pix.php', 'POST', 'c=' . linha($pf)['codigo']);
    } finally {
        escrever_sic($cfg_sic);
    }
    $j = json_decode($resp, true);
    confere('pix: tentar de novo', [$http, $j['ok'] ?? null, is_string($j['erro'] ?? null), count(cobs_de($pf))], [200, false, true, 0]);
    confere('pix: erro sem cartão', (bool) preg_match('/cart[ãa]o/iu', (string) ($j['erro'] ?? '')), false);

    // A página da inscrição: QR, copia e cola e contagem, sem aba de cartão
    $ph = insc_teste(['cpf' => '90000000064', 'codigo' => COD_PAGINA], 'NOW() + INTERVAL 1 HOUR');
    gerar($ph);
    [$http, $html] = chamar('inscricao_recebida.php?c=' . COD_PAGINA . '&pagar=1');
    confere('página: 200', $http, 200);
    confere('página: QR do Pix', (bool) preg_match('#<img class="pag-qr"[^>]*src="data:image/png;base64,[A-Za-z0-9+/=]{100,}"#', $html), true);
    confere('página: copia e cola', (bool) preg_match('#aria-label="Pix copia e cola" value="[^"]{20,}"#', $html), true);
    confere('página: contagem', str_contains($html, 'data-pag-contagem'), true);
    confere('página: sem abas', str_contains($html, 'tablist'), false);
    confere('página: sem cartão', (bool) preg_match('/cart[ãa]o|até 2x|mercado ?pago|public-key/iu', $html), false);
    confere('página: sem avisos do PHP', str_contains($html, 'Deprecated') || str_contains($html, 'Warning'), false);
    confere('página: texto do Pix', str_contains($html, 'Pague com Pix'), true);
    [$http] = chamar('pagamento_cartao.php', 'POST', '{}', 'application/json');
    confere('cartão: endpoint não existe mais', $http, 404);

    // Aviso antigo do Mercado Pago (ainda cadastrado lá): responde 200 sem processar nada
    [$http, $resp] = chamar('pagamento_aviso.php?data.id=123&type=payment', 'POST', '{"type":"payment","data":{"id":"123"}}', 'application/json');
    confere('aviso antigo responde 200', [$http, json_decode($resp, true)], [200, ['ok' => true]]);

    // Tarefa agendada: pago com a página fechada, ninguém consultando
    $pk = insc_teste(['cpf' => '90000000063'], 'NOW() + INTERVAL 1 HOUR');
    $tk = gerar($pk);
    sic_pagar($tk);
    [$cod, $out] = rodar_cron();
    confere('cron: aplica pagamento com a página fechada', [$cod, status_de($pk), linha($pk)['pagamento_txid']], [0, 'pago', $tk]);
    confere('cron: imprime o resumo', (bool) preg_match('/consultadas \d+, pagas [1-9]\d*/', $out), true);
    confere('cron: sem avisos do PHP', str_contains($out, 'Deprecated') || str_contains($out, 'Warning'), false);
    escrever_sic(array_diff_key($cfg_sic, ['site' => 1]));
    try {
        [$cod, $out] = rodar_cron();
    } finally {
        escrever_sic($cfg_sic);
    }
    confere('cron: sem o endereço do site recusa', [$cod, str_contains($out, "'site'")], [1, true]);
    [$http, $resp] = chamar('cron/consultar_pix.php');
    confere('cron: pelo navegador não roda', str_contains($resp, 'consultadas'), false);
} finally {
    limpar();
    mp_falso_parar($proc_sic, PORTA_SICOOB);
    mp_falso_parar($proc_site, PORTA_SITE);
    @unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
    $orig_sic === null ? @unlink($arq_sic) : file_put_contents($arq_sic, $orig_sic);
    $orig_em === null ? @unlink($arq_em) : file_put_contents($arq_em, $orig_em);
    @unlink($copia_cfg);
}

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
