<?php
/**
 * Testes das páginas públicas da loja (loja.php, pedido.php, pedido_status.php, pedido_pix.php) com o site de pé (php -S)
 * e o Sicoob falso. Linhas de teste: nome "Teste LojaPag ...". A loja é ligada gravando uma versão de Dados do Evento
 * ('teste_lojapag'), apagada no fim. Também confere que a página da inscrição segue com o modal e os endereços de sempre.
 * Rode com: C:\xampp\php\php -d extension=gd tests\loja_paginas_test.php
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/evento_dados.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/pedidos.php';
require_once __DIR__ . '/mp_falso_util.php';

const PORTA_SICOOB = 25277;
const PORTA_SITE   = 25263;
const PORTA_MORTA  = 25297;
const RAIZ         = __DIR__ . '/..';
const COD_INSC     = 'ACE0000002';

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

/** Chama o site de teste: [código HTTP, corpo, cabeçalhos]. Sem seguir redirecionamento. */
function chamar(string $caminho, string $metodo = 'GET', string $corpo = '', string $cookie = ''): array
{
    $ctx = stream_context_create(['http' => ['method' => $metodo, 'content' => $corpo, 'ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n" . ($cookie !== '' ? "Cookie: $cookie\r\n" : '')]]);
    $resp = (string) @file_get_contents('http://127.0.0.1:' . PORTA_SITE . '/' . $caminho, false, $ctx);
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $resp, $http_response_header ?? []];
}
function cabecalho(array $cab, string $nome): string
{
    foreach ($cab as $h) {
        if (stripos($h, $nome . ':') === 0) {
            return trim(substr($h, strlen($nome) + 1));
        }
    }
    return '';
}
/** Abre a loja e devolve [cookie da sessão, token csrf, html]. */
function abrir_loja(): array
{
    [, $html, $cab] = chamar('loja.php');
    preg_match('/PHPSESSID=[^;]+/', cabecalho($cab, 'Set-Cookie'), $c);
    preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $t);
    return [$c[0] ?? '', $t[1] ?? '', $html];
}
function enviar_loja(array $campos, string $cookie): array
{
    return chamar('loja.php', 'POST', http_build_query($campos), $cookie);
}
function pedidos_teste(): int
{
    global $pdo;
    return (int) $pdo->query("SELECT COUNT(*) FROM pedidos WHERE nome LIKE 'Teste LojaPag%'")->fetchColumn();
}
function pedido_do_local(string $codigo): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM pedidos WHERE codigo = :c');
    $st->execute([':c' => $codigo]);
    return $st->fetch() ?: [];
}
function sic_pagar(string $txid): void
{
    file_get_contents('http://127.0.0.1:' . PORTA_SICOOB . '/__pagar/' . $txid, false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => '{}', 'ignore_errors' => true,
    ]]));
}
function escrever_sic(array $c): void
{
    file_put_contents(RAIZ . '/config/sicoob.php', '<?php return ' . var_export($c, true) . ";\n");
}
function limpar(): void
{
    global $pdo;
    $pdo->exec("DELETE c FROM cobrancas c JOIN pedidos p ON c.origem = 'pedido' AND c.ref_id = p.id WHERE p.nome LIKE 'Teste LojaPag%'");
    $pdo->exec("DELETE i FROM pedido_itens i JOIN pedidos p ON p.id = i.pedido_id WHERE p.nome LIKE 'Teste LojaPag%'");
    $pdo->exec("DELETE FROM pedidos WHERE nome LIKE 'Teste LojaPag%'");
    $pdo->exec("DELETE c FROM cobrancas c JOIN inscricoes i ON i.id = c.ref_id AND c.origem = 'inscricao' WHERE i.codigo = '" . COD_INSC . "'");
    $pdo->exec("DELETE FROM inscricoes WHERE codigo = '" . COD_INSC . "'");
    $pdo->exec("DELETE FROM evento_versoes WHERE salvo_por = 'teste_lojapag'");
}
/** Grava a versão de Dados do Evento do teste (loja ligada ou não, com o prazo dado). */
function evento_teste(bool $ativa, string $prazo): void
{
    global $pdo;
    $pdo->exec("DELETE FROM evento_versoes WHERE salvo_por = 'teste_lojapag'");
    evento_salvar($pdo, ['camiseta' => ['modelos' => [['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => 130.00, 'comissao' => true]],
                                        'comissao_pct' => 10, 'prazo_iso' => $prazo, 'tamanhos' => ['P', 'M', 'G']],
                         'loja' => ['ativa' => $ativa, 'produtos' => [
                             ['slug' => 'bandana', 'nome' => 'Bandana Teste', 'valor' => 25.50, 'foto' => '', 'tamanhos' => [], 'comissao' => false]]]],
                  'teste_lojapag');
}

$cfg_sic = ['client_id' => 'cliente-lojapag', 'certificado' => '', 'senha' => '', 'chave_pix' => 'chave-teste',
            'api' => 'http://127.0.0.1:' . PORTA_SICOOB, 'auth' => 'http://127.0.0.1:' . PORTA_SICOOB . '/token', 'site' => 'https://site.test'];
$arq_sic = RAIZ . '/config/sicoob.php';
$arq_em  = RAIZ . '/config/email.php';
$copia_cfg = sys_get_temp_dir() . '/config-originais-lojapag.json';
if (is_file($copia_cfg)) {
    ['sic' => $orig_sic, 'em' => $orig_em] = json_decode((string) file_get_contents($copia_cfg), true);
} else {
    $orig_sic = is_file($arq_sic) ? file_get_contents($arq_sic) : null;
    $orig_em  = is_file($arq_em) ? file_get_contents($arq_em) : null;
    file_put_contents($copia_cfg, json_encode(['sic' => $orig_sic, 'em' => $orig_em]));
}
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
$proc_sic = $proc_site = null;
/** Limpa tudo o que o teste deixa (banco, config, servidores). Idempotente; roda também em erro fatal ou exit. */
function encerrar(): void
{
    global $proc_sic, $proc_site;
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;
    try {
        limpar();
    } catch (Throwable $e) {
        try {
            global $pdo;
            $pdo = db(); // conexão perdida: abre de novo
            limpar();
        } catch (Throwable $e2) {
            echo "(limpeza do banco falhou: " . $e2->getMessage() . ")
";
        }
    }
    if ($proc_sic) {
        mp_falso_parar($proc_sic, PORTA_SICOOB);
    }
    if ($proc_site) {
        mp_falso_parar($proc_site, PORTA_SITE);
    }
    @unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
    restaurar_config();
}
register_shutdown_function('encerrar');
escrever_sic($cfg_sic);
file_put_contents($arq_em, "<?php return ['host' => '127.0.0.1', 'porta' => 25268, 'seguranca' => '', 'usuario' => 'contato@exemplo.test', 'senha' => 'x'];\n");
@unlink(sys_get_temp_dir() . '/sicoob_falso_' . PORTA_SICOOB . '.json');
@unlink(sys_get_temp_dir() . '/sicoob_token_' . sha1($cfg_sic['client_id'] . '|' . $cfg_sic['auth']) . '.json');
$proc_sic  = mp_falso_subir(PORTA_SICOOB, 'sicoob_falso.php');
$proc_site = mp_falso_subir_site(PORTA_SITE, RAIZ);

limpar();
try {
    $amanha = date('Y-m-d', time() + 86400 * 30);

    // ---- Loja aberta: vitrine ----
    evento_teste(true, $amanha);
    [$http, $html] = chamar('loja.php');
    confere('loja: 200', $http, 200);
    confere('loja: lista a camiseta e a bandana', [str_contains($html, 'Manga curta'), str_contains($html, 'Bandana Teste')], [true, true]);
    confere('loja: preços', [str_contains($html, 'R$ 130,00'), str_contains($html, 'R$ 25,50')], [true, true]);
    confere('loja: tamanhos da camiseta e produto sem tamanho',
        [preg_match_all('/name="linhas\[\d+\]\[tamanho\]"/', $html), preg_match_all('/name="linhas\[\d+\]\[qtd\]"/', $html)], [4, 4]);
    confere('loja: formulário e isca', [str_contains($html, '<form'), str_contains($html, 'name="site"'), str_contains($html, 'name="csrf"')], [true, true, true]);
    confere('loja: sem avisos do PHP', str_contains($html, 'Deprecated') || str_contains($html, 'Warning'), false);
    [, $inicio] = chamar('./');
    confere('menu: link Loja com a loja aberta', str_contains($inicio, 'href="loja.php"'), true);

    // ---- Fechada: desligada, prazo vencido ----
    evento_teste(false, $amanha);
    [$http, $html] = chamar('loja.php');
    confere('fechada (desligada): mensagem, sem formulário', [$http, str_contains($html, 'A loja está fechada no momento'), str_contains($html, 'name="linhas[')], [200, true, false]);
    [, $inicio] = chamar('./');
    confere('menu: sem link Loja quando fechada', str_contains($inicio, 'href="loja.php"'), false);
    evento_teste(true, date('Y-m-d', time() - 86400 * 3));
    [, $html] = chamar('loja.php');
    confere('fechada (prazo): mensagem, sem formulário', [str_contains($html, 'As vendas da loja terminaram em'), str_contains($html, 'name="linhas[')], [true, false]);
    // POST com a loja fechada não cria pedido
    $n0 = pedidos_teste();
    [$http, $html] = enviar_loja(['csrf' => 'x', 'nome' => 'Teste LojaPag Fechada', 'cpf' => cpf_de('710000001'), 'email' => 'a@t.test',
        'linhas' => [['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => '1']]], '');
    confere('fechada: POST não cria pedido e mostra o motivo', [$http, pedidos_teste(), str_contains($html, 'As vendas da loja terminaram em')], [200, $n0, true]);

    // ---- Compra ----
    evento_teste(true, $amanha);
    [$cookie, $csrf] = abrir_loja();
    confere('csrf e sessão presentes', [$cookie !== '', strlen($csrf)], [true, 64]);
    $cpf1 = cpf_de('710000002');
    $linhas = [
        ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'P', 'qtd' => '0'],
        ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => '2', 'valor_unit' => '0.01', 'preco' => '1'],
        ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'G', 'qtd' => ''],
        ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => '1'],
    ];
    $base = ['csrf' => $csrf, 'nome' => 'Teste LojaPag Comprador', 'cpf' => $cpf1, 'email' => 'comprador@exemplo.test', 'whatsapp' => '(43) 99999-0000', 'site' => '', 'linhas' => $linhas];

    // sem csrf: erro, nada gravado, dados mantidos
    [$http, $html] = enviar_loja(['csrf' => 'errado'] + $base, $cookie);
    confere('csrf inválido: recusa e mantém os dados', [$http, pedidos_teste(), str_contains($html, 'sessão expirou'), str_contains($html, 'value="Teste LojaPag Comprador"')], [200, 0, true, true]);
    // carrinho inválido: erro, dados e carrinho mantidos
    $ruim = $base;
    $ruim['linhas'][1]['qtd'] = '99';
    [$http, $html] = enviar_loja($ruim, $cookie);
    confere('carrinho inválido: mensagem, nada gravado', [pedidos_teste(), str_contains($html, 'entre 1 e 10')], [0, true]);
    confere('carrinho inválido: mantém nome, e-mail e quantidades', [str_contains($html, 'value="Teste LojaPag Comprador"'), str_contains($html, 'value="comprador@exemplo.test"'),
        str_contains($html, 'value="99"'), str_contains($html, 'value="1"')], [true, true, true, true]);
    // isca preenchida: nada gravado
    [, $html] = enviar_loja(['site' => 'http://spam'] + $base, $cookie);
    confere('isca: recusa silenciosa, nada gravado', pedidos_teste(), 0);
    // vazio
    $vazio = $base;
    $vazio['linhas'] = $linhas;
    foreach ($vazio['linhas'] as &$l) {
        $l['qtd'] = '0';
    }
    unset($l);
    [, $html] = enviar_loja($vazio, $cookie);
    confere('carrinho vazio: mensagem', [pedidos_teste(), str_contains($html, 'carrinho está vazio')], [0, true]);

    // pedido válido
    [$http, $html, $cab] = enviar_loja($base, $cookie);
    $loc = cabecalho($cab, 'Location');
    confere('POST válido: 303 para o pedido', [$http, (bool) preg_match('/^pedido\.php\?c=L[A-Z0-9]{7}&pagar=1$/', $loc)], [303, true]);
    preg_match('/c=(L[A-Z0-9]{7})/', $loc, $m);
    $codigo = $m[1] ?? 'LXXXXXXX';
    $ped = pedido_do_local($codigo);
    confere('pedido gravado pendente com o total do catálogo (preço adulterado ignorado)', [$ped['status'] ?? null, $ped['valor_total'] ?? null, $ped['valor_comissao'] ?? null], ['pendente', '285.50', '26.00']);
    $st = $pdo->prepare('SELECT COUNT(*) FROM pedido_itens WHERE pedido_id = :p');
    $st->execute([':p' => $ped['id'] ?? 0]);
    confere('itens: só as linhas com quantidade', (int) $st->fetchColumn(), 2);
    $st = $pdo->prepare("SELECT txid, copia_cola FROM cobrancas WHERE origem = 'pedido' AND ref_id = :p");
    $st->execute([':p' => $ped['id'] ?? 0]);
    $cob = $st->fetch() ?: [];
    confere('Pix do Sicoob gerado no POST', strlen((string) ($cob['copia_cola'] ?? '')) > 20, true);

    // ---- Página do pedido ----
    [$http, $html] = chamar("pedido.php?c=$codigo&pagar=1");
    confere('pedido: 200 com o código', [$http, str_contains($html, $codigo)], [200, true]);
    confere('pedido: itens e total', [str_contains($html, 'Manga curta'), str_contains($html, 'Bandana Teste'), str_contains($html, 'R$ 285,50')], [true, true, true]);
    confere('pedido: QR, copia e cola, contagem', [(bool) preg_match('#<img class="pag-qr"[^>]*src="data:image/png;base64,[A-Za-z0-9+/=]{100,}"#', $html),
        (bool) preg_match('#aria-label="Pix copia e cola" value="[^"]{20,}"#', $html), str_contains($html, 'data-pag-contagem')], [true, true, true]);
    confere('pedido: modal com os endereços do pedido', [str_contains($html, 'data-status-url="pedido_status.php"'), str_contains($html, 'data-pix-url="pedido_pix.php"'),
        str_contains($html, 'data-abrir="1"'), str_contains($html, 'pagamento.js')], [true, true, true, true]);
    confere('pedido: e-mail mascarado, sem CPF nem WhatsApp', [str_contains($html, 'c*****@exemplo.test') || str_contains($html, 'c********@exemplo.test'),
        str_contains($html, 'comprador@exemplo.test'), str_contains($html, $cpf1), str_contains($html, '99999')], [true, false, false, false]);
    confere('pedido: retirada sem inscrição', str_contains($html, 'dia e local da retirada de kits'), true);
    confere('pedido: sem cartão nem avisos do PHP', (bool) preg_match('/cart[ãa]o|Deprecated|Warning/iu', $html), false);
    [$http, $html] = chamar('pedido.php?c=LAAAAAAA');
    confere('pedido desconhecido: 404 com aviso', [$http, str_contains($html, 'Não encontramos um pedido')], [404, true]);
    [$http] = chamar('pedido.php?c=invalido');
    confere('pedido com código inválido: 404', $http, 404);

    // ---- Status ----
    [$http, $resp] = chamar("pedido_status.php?c=$codigo");
    confere('status: pendente', [$http, json_decode($resp, true)], [200, ['status' => 'pendente']]);
    sic_pagar((string) $cob['txid']);
    $pdo->exec("UPDATE cobrancas SET consultado_em = NULL WHERE txid = '" . $cob['txid'] . "'");
    [$http, $resp] = chamar("pedido_status.php?c=$codigo");
    confere('status: pago depois de pagar', [$http, json_decode($resp, true)], [200, ['status' => 'pago']]);
    confere('status: pedido gravado como pago', pedido_do_local($codigo)['status'] ?? null, 'pago');
    [$http, $resp] = chamar('pedido_status.php?c=LBBBBBBB');
    confere('status: código desconhecido', [$http, json_decode($resp, true)], [404, ['status' => null]]);
    [$http] = chamar('pedido_status.php?c=ACE0000001');
    confere('status: código de inscrição não é pedido', $http, 404);
    [$http, $html] = chamar("pedido.php?c=$codigo");
    confere('pedido pago: confirmação, sem modal', [str_contains($html, 'Pagamento confirmado'), str_contains($html, 'id="pag-modal"')], [true, false]);

    // ---- "Tentar de novo" ----
    [$cookie2, $csrf2] = abrir_loja();
    escrever_sic(['api' => 'http://127.0.0.1:' . PORTA_MORTA, 'auth' => 'http://127.0.0.1:' . PORTA_MORTA . '/token'] + $cfg_sic);
    try {
        [$http, $html, $cab] = enviar_loja(['csrf' => $csrf2, 'cpf' => cpf_de('710000003'), 'nome' => 'Teste LojaPag Sem Pix', 'linhas' => [['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => '1']]] + $base, $cookie2);
    } finally {
        escrever_sic($cfg_sic);
    }
    preg_match('/c=(L[A-Z0-9]{7})/', cabecalho($cab, 'Location'), $m);
    $cod2 = $m[1] ?? 'LXXXXXXX';
    confere('Sicoob fora do ar: pedido criado mesmo assim', [$http, $cod2 !== 'LXXXXXXX'], [303, true]);
    [, $html] = chamar("pedido.php?c=$cod2&pagar=1");
    confere('pedido sem Pix: oferece "Tentar de novo"', [str_contains($html, 'data-pag-tentar'), str_contains($html, 'Não foi possível gerar o Pix agora')], [true, true]);
    [$http, $resp] = chamar('pedido_pix.php', 'POST', "c=$cod2");
    $j = json_decode($resp, true);
    confere('pix: gera pelo endpoint', [$http, $j['ok'] ?? null, strlen((string) ($j['pix']['qr_base64'] ?? '')) > 100,
        str_contains($resp, 'Deprecated') || str_contains($resp, 'Warning')], [200, true, true, false]);
    [$http] = chamar('pedido_pix.php');
    confere('pix: só POST', $http, 405);
    [$http] = chamar('pedido_pix.php', 'POST', 'c=LCCCCCCC');
    confere('pix: pedido desconhecido', $http, 404);
    [$http] = chamar('pedido_pix.php', 'POST', 'c=ACE0000001');
    confere('pix: código de inscrição não é pedido', $http, 404);

    // ---- A inscrição segue igual ----
    $pdo->exec("INSERT INTO inscricoes (codigo, nome, cpf, nascimento, sexo, email, telefone, cidade, uf, categoria, emerg_nome, emerg_tel, valor_inscricao, valor_total, status, expira_em)
                VALUES ('" . COD_INSC . "', 'Teste LojaPag Insc', '91000000001', '1990-01-01', 'F', 'teste@t.test', '43999999999', 'Cornélio', 'PR', 'light',
                        'Contato', '43988888888', 85.00, 85.00, 'pendente', NOW() + INTERVAL 1 HOUR)");
    $iid = (int) $pdo->lastInsertId();
    pagamento_gerar_pix($pdo, $cfg_sic, $iid);
    [$http, $html] = chamar('inscricao_recebida.php?c=' . COD_INSC . '&pagar=1');
    confere('inscrição: modal de sempre', [$http, str_contains($html, 'id="pag-modal"'), str_contains($html, 'Pague com Pix'), str_contains($html, 'data-status-url'), str_contains($html, 'data-pix-url')],
        [200, true, true, false, false]);
    confere('inscrição: convite para a loja quando aberta', str_contains($html, 'Quer outra camiseta?'), true);
    evento_teste(false, $amanha);
    [, $html] = chamar('inscricao_recebida.php?c=' . COD_INSC);
    confere('inscrição: sem convite com a loja fechada', str_contains($html, 'Quer outra camiseta?'), false);

    // ---- pagamento.js: endereços e código ----
    $js = (string) file_get_contents(RAIZ . '/assets/js/pagamento.js');
    confere('js: endereços vêm do modal, com os da inscrição por padrão', [str_contains($js, 'dataset.statusUrl'), str_contains($js, 'dataset.pixUrl'),
        str_contains($js, "'pagamento_status.php'"), str_contains($js, "'pagamento_pix.php'")], [true, true, true, true]);
} finally {
    encerrar();
}

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
