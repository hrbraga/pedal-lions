<?php
/**
 * Sicoob FALSO, só para os testes (sem internet, sem certificado e sem dinheiro).
 * Suba com: php -S 127.0.0.1:<porta> tests/sicoob_falso.php
 * Estado (cobranças e pedidos recebidos, com os cabeçalhos Authorization e client_id) em <temp>/sicoob_falso_<porta>.json.
 *
 *  POST  /token           → {"access_token":"tk<n>","expires_in":300} (um token novo a cada pedido)
 *  PUT   /cob/{txid}      → cria a cobrança no formato Bacen (status ATIVA, pixCopiaECola "000201…")
 *  GET   /cob/{txid}      → a cobrança guardada (404 se não existe)
 *  PATCH /cob/{txid}      → {"status":"REMOVIDA_PELO_USUARIO_RECEBEDOR"} cancela se ainda ATIVA
 *  POST  /__pagar/{txid}  → {"valor":"130.00"} marca CONCLUIDA e acrescenta pix:[{endToEndId, valor, horario}]
 *  POST  /__recusar_token → o próximo pedido à API (fora /token) leva 401 uma vez
 */
$arquivo = sys_get_temp_dir() . '/sicoob_falso_' . $_SERVER['SERVER_PORT'] . '.json';
$estado  = is_file($arquivo) ? (json_decode((string) file_get_contents($arquivo), true) ?: []) : [];
$estado += ['seq' => 0, 'cobrancas' => [], 'pedidos' => [], 'recusar' => false];

$metodo  = $_SERVER['REQUEST_METHOD'];
$caminho = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$corpo   = json_decode((string) file_get_contents('php://input'), true);
$cab     = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];

$responder = function (int $http, $dados) use (&$estado, $arquivo) {
    file_put_contents($arquivo, json_encode($estado));
    http_response_code($http);
    header('Content-Type: application/json');
    echo json_encode($dados);
    exit;
};

$estado['pedidos'][] = ['metodo' => $metodo, 'caminho' => $caminho, 'corpo' => $corpo, 'auth' => $cab['authorization'] ?? null,
                        'client_id' => $cab['client_id'] ?? null];

if ($metodo === 'POST' && $caminho === '/token') {
    $estado['seq']++;
    $responder(200, ['access_token' => 'tk' . $estado['seq'], 'expires_in' => 300]);
}

if ($metodo === 'POST' && $caminho === '/__recusar_token') {
    $estado['recusar'] = true;
    $responder(200, ['ok' => true]);
}

if ($metodo === 'POST' && preg_match('#^/__pagar/([a-zA-Z0-9]+)$#', $caminho, $m)) {
    if (!isset($estado['cobrancas'][$m[1]])) {
        $responder(404, ['title' => 'Cobrança não encontrada']);
    }
    $estado['cobrancas'][$m[1]]['status'] = 'CONCLUIDA';
    $estado['cobrancas'][$m[1]]['pix'][] = [
        'endToEndId' => 'E' . str_pad((string) random_int(0, 999999999), 31, '0', STR_PAD_LEFT),
        'txid'       => $m[1],
        'valor'      => (string) ($corpo['valor'] ?? $estado['cobrancas'][$m[1]]['valor']['original']),
        'horario'    => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $responder(200, $estado['cobrancas'][$m[1]]);
}

if (!preg_match('/^Bearer \S+/', $cab['authorization'] ?? '')) {
    $responder(401, ['title' => 'Não autorizado', 'status' => 401]);
}
if ($estado['recusar']) {
    $estado['recusar'] = false;
    $responder(401, ['title' => 'Token inválido', 'status' => 401]);
}

if (preg_match('#^/cob/([a-zA-Z0-9]+)$#', $caminho, $m)) {
    $txid = $m[1];
    if ($metodo === 'PUT') {
        $agora = gmdate('Y-m-d\TH:i:s.000\Z');
        $estado['cobrancas'][$txid] = [
            'calendario'         => ['criacao' => $agora, 'expiracao' => (int) ($corpo['calendario']['expiracao'] ?? 3600)],
            'txid'               => $txid,
            'revisao'            => 0,
            'status'             => 'ATIVA',
            'devedor'            => $corpo['devedor'] ?? null,
            'valor'              => $corpo['valor'] ?? null,
            'chave'              => $corpo['chave'] ?? null,
            'solicitacaoPagador' => $corpo['solicitacaoPagador'] ?? null,
            'pixCopiaECola'      => '00020126FALSO' . $txid . '5204000053039865802BR6304ABCD',
        ];
        $responder(201, $estado['cobrancas'][$txid]);
    }
    if (!isset($estado['cobrancas'][$txid])) {
        $responder(404, ['title' => 'Cobrança não encontrada', 'status' => 404]);
    }
    if ($metodo === 'GET') {
        $responder(200, $estado['cobrancas'][$txid]);
    }
    if ($metodo === 'PATCH') {
        // Como o real: só remove o que ainda está ativo
        if (($corpo['status'] ?? '') !== 'REMOVIDA_PELO_USUARIO_RECEBEDOR' || $estado['cobrancas'][$txid]['status'] !== 'ATIVA') {
            $responder(400, ['title' => 'Status inválido para alteração', 'status' => 400]);
        }
        $estado['cobrancas'][$txid]['status'] = 'REMOVIDA_PELO_USUARIO_RECEBEDOR';
        $responder(200, $estado['cobrancas'][$txid]);
    }
}

$responder(404, ['title' => 'Recurso não encontrado', 'status' => 404]);
