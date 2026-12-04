<?php
/**
 * Testes do cliente da API Pix do Sicoob, contra o servidor falso tests/sicoob_falso.php (sem internet).
 * Rode com: php tests/sicoob_test.php   (no XAMPP: C:\xampp\php\php tests\sicoob_test.php)
 */
require __DIR__ . '/../includes/sicoob.php';
require __DIR__ . '/mp_falso_util.php';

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

/** Arquivo onde o cliente guarda o token (mesma regra de nome do includes/sicoob.php). */
function arquivo_token_teste(array $cfg): string
{
    return sys_get_temp_dir() . '/sicoob_token_' . sha1($cfg['client_id'] . '|' . $cfg['auth']) . '.json';
}

/** Estado do Sicoob falso: ['pedidos' => [...]]. */
function sicoob_falso_estado(string $arquivo): array
{
    return is_file($arquivo) ? (json_decode((string) file_get_contents($arquivo), true) ?: []) : [];
}

$porta = 25271;
$estado_falso = sys_get_temp_dir() . '/sicoob_falso_' . $porta . '.json';
@unlink($estado_falso);
$proc  = mp_falso_subir($porta, 'sicoob_falso.php');
$tmp   = sys_get_temp_dir() . '/sicoob_cfg_' . getmypid() . '.php';
$cfg   = ['client_id' => 'cliente-teste', 'certificado' => '', 'senha' => '', 'chave_pix' => 'chave-teste-123',
          'api' => 'http://127.0.0.1:' . $porta, 'auth' => 'http://127.0.0.1:' . $porta . '/token'];
@unlink(arquivo_token_teste($cfg));

try {
    // Configuração
    confere('sem arquivo de configuração', sicoob_config(__DIR__ . '/nao-existe.php'), null);
    file_put_contents($tmp, "<?php return ['client_id' => 'x' 'chave_pix' => 'y'];\n"); // falta a vírgula
    confere('arquivo com erro de digitação não derruba a página', sicoob_config($tmp), null);
    file_put_contents($tmp, "<?php return ['chave_pix' => 'y'];\n");
    confere('sem client_id não serve', sicoob_config($tmp), null);
    file_put_contents($tmp, "<?php return ['client_id' => 'x'];\n");
    confere('sem chave Pix não serve', sicoob_config($tmp), null);
    file_put_contents($tmp, "<?php return ['client_id' => ' abc ', 'chave_pix' => 'chave', 'certificado' => 'C:/c.pfx', 'senha' => 's'];\n");
    $c = sicoob_config($tmp);
    confere('client_id sem espaços', $c['client_id'] ?? null, 'abc');
    confere('certificado e senha lidos', [$c['certificado'] ?? null, $c['senha'] ?? null], ['C:/c.pfx', 's']);
    confere('API padrão do Sicoob', $c['api'] ?? null, 'https://api.sicoob.com.br/pix/api/v2');
    confere('autenticação padrão do Sicoob', $c['auth'] ?? null, 'https://auth.sicoob.com.br/auth/realms/cooperado/protocol/openid-connect/token');
    confere('sem endereço do site: vazio', $c['site'] ?? null, '');
    file_put_contents($tmp, "<?php return ['client_id' => 'abc', 'chave_pix' => 'chave', 'site' => ' https://site.test/ '];
");
    confere('endereço do site sem barra no fim', sicoob_config($tmp)['site'] ?? null, 'https://site.test');

    // Identificador da cobrança
    $t1 = sicoob_txid();
    confere('txid com 32 caracteres alfanuméricos', preg_match('/^[a-zA-Z0-9]{32}$/', $t1), 1);
    confere('txids seguidos são diferentes', $t1 !== sicoob_txid(), true);

    // Cobrança
    $txid = sicoob_txid();
    $r = sicoob_criar_cob($cfg, $txid, 130.0, 3600, '52998224725', 'Maria da Silva', 'Inscrição ABC1234567');
    confere('cobrança criada', in_array($r['http'], [200, 201], true), true);
    confere('erro vazio no sucesso', $r['erro'], null);
    confere('copia e cola começa com 000201', str_starts_with((string) sicoob_copia_cola($r['dados'] ?? []), '000201'), true);
    $ped = sicoob_falso_estado($estado_falso)['pedidos'];
    $p = null;
    foreach ($ped as $x) {
        if ($x['metodo'] === 'PUT') {
            $p = $x;
        }
    }
    confere('caminho da cobrança', $p['caminho'] ?? null, '/cob/' . $txid);
    confere('valor enviado como texto com 2 casas', $p['corpo']['valor']['original'] ?? null, '130.00');
    confere('CPF do devedor', $p['corpo']['devedor']['cpf'] ?? null, '52998224725');
    confere('nome do devedor', $p['corpo']['devedor']['nome'] ?? null, 'Maria da Silva');
    confere('chave Pix enviada', $p['corpo']['chave'] ?? null, 'chave-teste-123');
    confere('expiração em segundos', $p['corpo']['calendario']['expiracao'] ?? null, 3600);
    confere('descrição ao pagador', $p['corpo']['solicitacaoPagador'] ?? null, 'Inscrição ABC1234567');
    confere('Bearer do token enviado', $p['auth'] ?? null, 'Bearer tk1');
    confere('cabeçalho client_id no PUT', $p['client_id'] ?? null, 'cliente-teste');

    $longa = sicoob_criar_cob($cfg, sicoob_txid(), 10.5, 60, '52998224725', 'Fulano', str_repeat('á', 200));
    $ped = sicoob_falso_estado($estado_falso)['pedidos'];
    confere('descrição cortada em 140 caracteres', mb_strlen((string) (end($ped)['corpo']['solicitacaoPagador'] ?? '')), 140);
    confere('valor 10.5 vira "10.50"', end($ped)['corpo']['valor']['original'] ?? null, '10.50');
    confere('copia e cola cai para brcode', sicoob_copia_cola(['brcode' => '000201BR']), '000201BR');
    confere('copia e cola ausente', sicoob_copia_cola([]), null);

    // Consulta, pagamento e cancelamento
    $r = sicoob_consultar_cob($cfg, $txid);
    confere('consulta: ativa', $r['dados']['status'] ?? null, 'ATIVA');
    file_get_contents('http://127.0.0.1:' . $porta . '/__pagar/' . $txid, false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode(['valor' => '130.00']), 'ignore_errors' => true,
    ]]));
    $r = sicoob_consultar_cob($cfg, $txid);
    confere('consulta depois de pagar: concluída', $r['dados']['status'] ?? null, 'CONCLUIDA');
    confere('Pix recebido na cobrança', $r['dados']['pix'][0]['valor'] ?? null, '130.00');

    $txid2 = sicoob_txid();
    sicoob_criar_cob($cfg, $txid2, 50.0, 3600, '52998224725', 'João', 'Teste');
    $r = sicoob_cancelar_cob($cfg, $txid2);
    confere('cancelar: removida pelo recebedor', $r['dados']['status'] ?? null, 'REMOVIDA_PELO_USUARIO_RECEBEDOR');
    $ped = sicoob_falso_estado($estado_falso)['pedidos'];
    confere('cancelar usa PATCH', end($ped)['metodo'], 'PATCH');
    confere('cabeçalho client_id no PATCH', end($ped)['client_id'] ?? null, 'cliente-teste');
    $gets = array_values(array_filter($ped, fn ($x) => $x['metodo'] === 'GET' && str_starts_with($x['caminho'], '/cob/')));
    confere('cabeçalho client_id em toda consulta (GET)', $gets !== [] && count(array_filter($gets, fn ($x) => ($x['client_id'] ?? null) === 'cliente-teste')) === count($gets), true);

    // Token recusado: renova uma vez e repete
    $antes = count(sicoob_falso_estado($estado_falso)['pedidos']);
    file_get_contents('http://127.0.0.1:' . $porta . '/__recusar_token', false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json
", 'content' => '{}']]));
    $r = sicoob_consultar_cob($cfg, $txid2);
    confere('token recusado: repete e dá certo', $r['http'], 200);
    $ped = array_slice(sicoob_falso_estado($estado_falso)['pedidos'], $antes);
    $tokens = [];
    foreach ($ped as $x) {
        if (str_starts_with($x['caminho'], '/cob/')) {
            $tokens[] = $x['auth'];
        }
    }
    confere('segunda tentativa com token novo', count($tokens) === 2 && $tokens[0] !== $tokens[1], true);

    // Token guardado em arquivo e reaproveitado
    $arq = arquivo_token_teste($cfg);
    confere('token guardado em arquivo temporário', is_file($arq), true);
    if (DIRECTORY_SEPARATOR === '/') {
        confere('arquivo do token só para o dono (0600)', fileperms($arq) & 0777, 0600);
    }
    $antes = count(sicoob_falso_estado($estado_falso)['pedidos']);
    sicoob_consultar_cob($cfg, $txid2);
    $ped = array_slice(sicoob_falso_estado($estado_falso)['pedidos'], $antes);
    confere('token reaproveitado (sem novo pedido de token)', count(array_filter($ped, fn($x) => $x['caminho'] === '/token')), 0);

    // Sicoob desligado
    $fora = $cfg;
    $fora['api']  = 'http://127.0.0.1:' . ($porta + 1);
    $fora['auth'] = 'http://127.0.0.1:' . ($porta + 1) . '/token';
    $r = sicoob_consultar_cob($fora, $txid);
    confere('sem servidor: http 0', $r['http'], 0);
    confere('sem servidor: erro explica', str_starts_with((string) $r['erro'], 'sem resposta do Sicoob'), true);
    confere('sem servidor: erro traz a causa do cURL', str_contains((string) $r['erro'], 'falha de conexão/certificado: '), true);
    @unlink(arquivo_token_teste($fora));

    // Token recusado pelo Sicoob (HTTP de erro): o motivo traz o código, sem segredo
    $recusado = $cfg;
    $recusado['client_id'] = 'cliente-recusado-' . getmypid();
    $recusado['auth'] = 'http://127.0.0.1:' . $porta . '/token-inexistente';
    @unlink(arquivo_token_teste($recusado));
    $r = sicoob_consultar_cob($recusado, $txid);
    confere('token negado: erro com o código HTTP', (bool) preg_match('/obter o token: HTTP 4\d\d\)/', (string) $r['erro']), true);
    confere('token negado: erro sem o client_id', str_contains((string) $r['erro'], $recusado['client_id']), false);

    // Certificado: P12 por padrão; o par PEM quando configurado
    $o = sicoob_opcoes_curl(['certificado' => '/c/cert.pfx', 'senha' => 's1']);
    confere('cURL: P12 por padrão', [$o[CURLOPT_SSLCERTTYPE] ?? null, $o[CURLOPT_SSLCERT] ?? null, $o[CURLOPT_SSLCERTPASSWD] ?? null], ['P12', '/c/cert.pfx', 's1']);
    $o = sicoob_opcoes_curl(['certificado' => '/c/cert.pfx', 'certificado_pem' => '/c/cert.pem', 'chave_pem' => '/c/chave.pem', 'senha' => 's2']);
    confere('cURL: PEM quando há certificado_pem e chave_pem',
        [$o[CURLOPT_SSLCERTTYPE] ?? null, $o[CURLOPT_SSLCERT] ?? null, $o[CURLOPT_SSLKEYTYPE] ?? null, $o[CURLOPT_SSLKEY] ?? null, $o[CURLOPT_SSLKEYPASSWD] ?? null],
        ['PEM', '/c/cert.pem', 'PEM', '/c/chave.pem', 's2']);
    $o = sicoob_opcoes_curl(['certificado_pem' => '/c/cert.pem', 'chave_pem' => '/c/chave.pem', 'senha' => '']);
    confere('cURL: chave PEM sem senha', isset($o[CURLOPT_SSLKEYPASSWD]), false);
    confere('cURL: sem certificado nenhum', isset(sicoob_opcoes_curl([])[CURLOPT_SSLCERT]), false);
    file_put_contents($tmp, "<?php return ['client_id' => 'abc', 'chave_pix' => 'chave', 'certificado_pem' => ' /c/cert.pem ', 'chave_pem' => '/c/chave.pem'];
");
    $c = sicoob_config($tmp);
    confere('config: certificado_pem e chave_pem lidos', [$c['certificado_pem'] ?? null, $c['chave_pem'] ?? null], ['/c/cert.pem', '/c/chave.pem']);
    @unlink(arquivo_token_teste($fora));
} finally {
    mp_falso_parar($proc, $porta);
    @unlink($estado_falso);
    @unlink($tmp);
    @unlink(arquivo_token_teste($cfg));
}

echo $falhas === 0 ? "\nTudo certo\n" : "\n$falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
