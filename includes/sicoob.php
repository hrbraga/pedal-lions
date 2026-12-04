<?php
/**
 * Conversa com a API Pix do Sicoob (padrão Bacen: cobrança imediata "cob") com cURL, sem SDK.
 * Credenciais em config/sicoob.php (fora do git; modelo em config/sicoob.exemplo.php).
 * O Sicoob exige certificado de cliente (mTLS: arquivo .pfx/P12, ou o par certificado + chave em PEM) e token OAuth2
 * (client credentials); toda chamada à API leva o Bearer e o cabeçalho client_id.
 * Nenhuma função daqui lança exceção: erros voltam como ['http' => 0, 'erro' => '...'].
 * Nunca registra token, senha nem conteúdo do certificado em log.
 */

/** Configuração do Sicoob, ou null se não existe/está com erro/incompleta (aí o pagamento por Pix fica desligado). */
function sicoob_config(?string $arquivo = null): ?array
{
    $arquivo = $arquivo ?? __DIR__ . '/../config/sicoob.php';
    if (!is_file($arquivo)) {
        return null;
    }
    try {
        $c = include $arquivo;
    } catch (\Throwable $e) {
        error_log('Pedal Solidário – config/sicoob.php com erro: ' . $e->getMessage());
        return null;
    }
    if (!is_array($c) || trim((string) ($c['client_id'] ?? '')) === '' || trim((string) ($c['chave_pix'] ?? '')) === '') {
        return null;
    }
    return [
        'client_id'   => trim((string) $c['client_id']),
        'certificado' => trim((string) ($c['certificado'] ?? '')),
        'senha'       => (string) ($c['senha'] ?? ''),
        // Alternativa ao .pfx (ex.: A1 ICP-Brasil com criptografia antiga que o OpenSSL 3 não abre): certificado e chave em PEM
        'certificado_pem' => trim((string) ($c['certificado_pem'] ?? '')),
        'chave_pem'       => trim((string) ($c['chave_pem'] ?? '')),
        'chave_pix'   => trim((string) $c['chave_pix']),
        'api'         => rtrim(trim((string) ($c['api'] ?? '')) ?: 'https://api.sicoob.com.br/pix/api/v2', '/'),
        'auth'        => trim((string) ($c['auth'] ?? '')) ?: 'https://auth.sicoob.com.br/auth/realms/cooperado/protocol/openid-connect/token',
        // Endereço do site para os links dos e-mails da tarefa agendada (no terminal não há $_SERVER para descobrir)
        'site'        => rtrim(trim((string) ($c['site'] ?? '')), '/'),
    ];
}

/** Identificador da cobrança: 32 caracteres [a-zA-Z0-9] aleatórios (o Bacen aceita de 26 a 35). */
function sicoob_txid(): string
{
    $letras = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $txid = '';
    for ($i = 0; $i < 32; $i++) {
        $txid .= $letras[random_int(0, 61)];
    }
    return $txid;
}

/** Arquivo onde o token fica guardado: o nome leva o hash do client_id e da URL de autenticação (teste e produção não se misturam). */
function sicoob_arquivo_token(array $cfg): string
{
    return sys_get_temp_dir() . '/sicoob_token_' . sha1(($cfg['client_id'] ?? '') . '|' . ($cfg['auth'] ?? '')) . '.json';
}

/**
 * Opções de cURL comuns: tempos e o certificado do mTLS. Com certificado_pem + chave_pem configurados usa o par PEM
 * (a 'senha', se houver, é a da chave); senão, com 'certificado', o P12 (padrão).
 */
function sicoob_opcoes_curl(array $cfg): array
{
    $opcoes = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
    ];
    if (($cfg['certificado_pem'] ?? '') !== '' && ($cfg['chave_pem'] ?? '') !== '') {
        $opcoes[CURLOPT_SSLCERTTYPE] = 'PEM';
        $opcoes[CURLOPT_SSLCERT]     = $cfg['certificado_pem'];
        $opcoes[CURLOPT_SSLKEYTYPE]  = 'PEM';
        $opcoes[CURLOPT_SSLKEY]      = $cfg['chave_pem'];
        if ((string) ($cfg['senha'] ?? '') !== '') {
            $opcoes[CURLOPT_SSLKEYPASSWD] = (string) $cfg['senha'];
        }
    } elseif (($cfg['certificado'] ?? '') !== '') {
        $opcoes[CURLOPT_SSLCERT]       = $cfg['certificado'];
        $opcoes[CURLOPT_SSLCERTTYPE]   = 'P12';
        $opcoes[CURLOPT_SSLCERTPASSWD] = (string) ($cfg['senha'] ?? '');
    }
    return $opcoes;
}

/**
 * Os campos padrão de erro do OAuth na resposta recusada ("error" e "error_description", ex.: invalid_client),
 * como " — invalid_client: Invalid client credentials", ou '' se não vierem. Não trazem segredo: são textos fixos
 * do servidor de autenticação. Só caracteres comuns, no máximo 150.
 */
function sicoob_erro_oauth(string $corpo): string
{
    $d = json_decode($corpo, true);
    if (!is_array($d) || !is_string($d['error'] ?? null) || $d['error'] === '') {
        return '';
    }
    $texto = $d['error'] . (is_string($d['error_description'] ?? null) && $d['error_description'] !== '' ? ': ' . $d['error_description'] : '');
    $texto = preg_replace('/[^\p{L}\p{N} _.,:;()\'\/-]/u', '', $texto) ?? '';
    return ' — ' . mb_substr($texto, 0, 150);
}

/** Permissões (escopos) que o Sicoob pôs no último token guardado, como ele devolveu, ou '' se não se sabe. */
function sicoob_token_escopo(array $cfg): string
{
    $g = json_decode((string) @file_get_contents(sicoob_arquivo_token($cfg)), true);
    return is_array($g) && is_string($g['escopo'] ?? null) ? $g['escopo'] : '';
}

/**
 * Token de acesso (client credentials). Reaproveita o guardado em arquivo até 60 s antes de vencer;
 * com $renovar pede um novo. Devolve null se o Sicoob não deu o token; aí $motivo explica em poucas palavras
 * (código HTTP ou o erro de conexão/certificado do cURL), sem token, senha, client_id nem certificado.
 */
function sicoob_token(array $cfg, bool $renovar = false, ?string &$motivo = null): ?string
{
    $motivo = null;
    $arquivo = sicoob_arquivo_token($cfg);
    if (!$renovar && is_file($arquivo)) {
        $g = json_decode((string) @file_get_contents($arquivo), true);
        if (is_array($g) && !empty($g['token']) && (int) ($g['expira'] ?? 0) > time() + 60) {
            return (string) $g['token'];
        }
    }
    $ch = curl_init((string) ($cfg['auth'] ?? ''));
    curl_setopt_array($ch, sicoob_opcoes_curl($cfg) + [
        CURLOPT_POST       => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'client_credentials',
            'client_id'  => $cfg['client_id'] ?? '',
            'scope'      => 'cob.read cob.write pix.read',
        ]),
    ]);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    $erro_curl = curl_error($ch);
    curl_close($ch);
    if ($resp === false || $http < 200 || $http >= 300) {
        // Só o código HTTP e o erro do cURL (ex.: "could not load PFX certificate"): nada de token, senha ou certificado
        $motivo = $resp === false || $http === 0
            ? 'falha de conexão/certificado: ' . ($erro_curl !== '' ? $erro_curl : 'cURL ' . $errno)
            : 'HTTP ' . $http . sicoob_erro_oauth((string) $resp);
        error_log('Pedal Solidário – Sicoob não deu o token (HTTP ' . $http . ', cURL ' . $errno . ': ' . $erro_curl . ')'
            . sicoob_erro_oauth((string) $resp));
        return null;
    }
    $d = json_decode((string) $resp, true);
    if (!is_array($d) || empty($d['access_token'])) {
        $motivo = 'resposta sem token';
        error_log('Pedal Solidário – Sicoob respondeu ao pedido de token sem access_token (HTTP ' . $http . ')');
        return null;
    }
    if (@file_put_contents($arquivo, json_encode(['token' => $d['access_token'], 'expira' => time() + (int) ($d['expires_in'] ?? 300),
                                          'escopo' => is_string($d['scope'] ?? null) ? $d['scope'] : '']), LOCK_EX) !== false) {
        @chmod($arquivo, 0600); // só o dono do processo lê o token
    }
    return (string) $d['access_token'];
}

/**
 * Uma chamada à API Pix. Devolve ['http' => código (0 = sem resposta), 'dados' => JSON decodificado ou null,
 * 'erro' => null ou motivo curto (até 255 caracteres)]. Se o Sicoob responde 401, renova o token e repete uma vez.
 */
function sicoob_requisicao(array $cfg, string $metodo, string $caminho, ?array $corpo = null): array
{
    $renovar = false;
    for ($tentativa = 0; $tentativa < 2; $tentativa++) {
        $motivo = null;
        $token = sicoob_token($cfg, $renovar, $motivo);
        if ($token === null) {
            return ['http' => 0, 'dados' => null,
                    'erro' => mb_substr('sem resposta do Sicoob (não foi possível obter o token: ' . $motivo . ')', 0, 255)];
        }
        // O gateway do Sicoob pede o client_id em toda chamada, junto com o Bearer
        $cabecalhos = ['Authorization: Bearer ' . $token, 'client_id: ' . ($cfg['client_id'] ?? ''), 'Accept: application/json'];
        if ($corpo !== null) {
            $cabecalhos[] = 'Content-Type: application/json';
        }
        $ch = curl_init(rtrim((string) ($cfg['api'] ?? ''), '/') . $caminho);
        curl_setopt_array($ch, sicoob_opcoes_curl($cfg) + [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_HTTPHEADER    => $cabecalhos,
        ]);
        if ($corpo !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erro_rede = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            return ['http' => 0, 'dados' => null, 'erro' => mb_substr('sem resposta do Sicoob (' . $erro_rede . ')', 0, 255)];
        }
        if ($http === 401 && $tentativa === 0) {
            $renovar = true;
            continue;
        }
        break;
    }
    $dados = json_decode((string) $resp, true);
    $dados = is_array($dados) ? $dados : null;
    $erro  = null;
    if ($http < 200 || $http >= 300) {
        $detalhe = $dados['detail'] ?? $dados['title'] ?? $dados['mensagem'] ?? null;
        $erro = 'Sicoob respondeu ' . $http . (is_string($detalhe) && $detalhe !== '' ? ': ' . $detalhe : '');
        if ($http === 401 || $http === 403) {
            // Para achar a causa da recusa: o texto que o Sicoob devolveu e as permissões que vieram no token
            // (nomes como cob.read; nunca o token em si)
            $texto = trim(preg_replace('/[^\p{L}\p{N} _.,:;()\/-]/u', ' ', (string) $resp) ?? '');
            $texto = preg_replace('/\s+/', ' ', $texto) ?? '';
            if ($texto !== '' && !is_string($detalhe)) {
                $erro .= ' — resposta: ' . mb_substr($texto, 0, 100);
            }
            $erro .= ' — permissões no token: ' . (sicoob_token_escopo($cfg) !== '' ? sicoob_token_escopo($cfg) : 'não informadas');
        }
        $erro = mb_substr($erro, 0, 255);
    }
    return ['http' => $http, 'dados' => $dados, 'erro' => $erro];
}

/** Cria (ou recria, mesmo txid) a cobrança Pix imediata. $valor em reais; $expira_segundos conta a partir de agora. */
function sicoob_criar_cob(array $cfg, string $txid, float $valor, int $expira_segundos, string $cpf, string $nome, string $descricao): array
{
    return sicoob_requisicao($cfg, 'PUT', '/cob/' . rawurlencode($txid), [
        'calendario'         => ['expiracao' => $expira_segundos],
        'devedor'            => ['cpf' => $cpf, 'nome' => $nome],
        'valor'              => ['original' => number_format($valor, 2, '.', '')],
        'chave'              => (string) ($cfg['chave_pix'] ?? ''),
        'solicitacaoPagador' => mb_substr($descricao, 0, 140),
    ]);
}

function sicoob_consultar_cob(array $cfg, string $txid): array
{
    return sicoob_requisicao($cfg, 'GET', '/cob/' . rawurlencode($txid));
}

/** Cancela a cobrança que ainda não foi paga. */
function sicoob_cancelar_cob(array $cfg, string $txid): array
{
    return sicoob_requisicao($cfg, 'PATCH', '/cob/' . rawurlencode($txid), ['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);
}

/** Pix copia e cola da cobrança: o campo pixCopiaECola ou, se ele não veio, o brcode. */
function sicoob_copia_cola(array $dados): ?string
{
    $c = $dados['pixCopiaECola'] ?? $dados['brcode'] ?? null;
    return is_string($c) && $c !== '' ? $c : null;
}
