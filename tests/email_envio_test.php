<?php
/**
 * Testes do envio do e-mail por SMTP, contra o servidor falso tests/smtp_falso.php (sem internet).
 * Rode com: php tests/email_envio_test.php   (no XAMPP: C:\xampp\php\php tests\email_envio_test.php)
 */
require __DIR__ . '/../includes/email_pagamento.php';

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

$porta   = 25251;
$arquivo = sys_get_temp_dir() . '/smtp_falso_' . getmypid() . '.txt';
@unlink($arquivo);
$proc = proc_open([PHP_BINARY, __DIR__ . '/smtp_falso.php', (string) $porta, $arquivo], [], $pipes);
for ($k = 0; $k < 50 && !($s = @fsockopen('127.0.0.1', $porta, $en, $es, 0.2)); $k++) {
    usleep(100000);
}
if ($s) {
    fclose($s);
}

try {
    confere('sem arquivo de configuração', email_config(__DIR__ . '/nao-existe.php'), null);
    $quebrado = sys_get_temp_dir() . '/email_quebrado_' . getmypid() . '.php';
    file_put_contents($quebrado, "<?php return ['host' => 'smtp.hostinger.com' 'porta' => 465];
"); // falta a vírgula
    try {
        $r = email_config($quebrado);
    } catch (\Throwable $e) {
        $r = 'exceção: ' . get_class($e);
    }
    @unlink($quebrado);
    confere('arquivo de configuração com erro de digitação não derruba a página', $r, null);
    confere('sem configuração não envia', email_enviar(null, 'maria@t.test', 'Maria', ['assunto' => 'a', 'texto' => 'b', 'html' => 'c']), 'e-mail não configurado');

    $cfg = ['host' => '127.0.0.1', 'porta' => $porta, 'seguranca' => '', 'usuario' => 'contato@exemplo.test', 'senha' => 'x',
            'nome' => 'Lions Clube de Cornélio Procópio'];
    $msg = ['assunto' => 'Pagamento confirmado – 2º Pedal Solidário', 'texto' => "Olá, Maria!\n", 'html' => '<p>Olá, Maria!</p>'];
    // A conexão do teste acima (fsockopen) já foi atendida e fechada pelo servidor falso
    confere('envio aceito', email_enviar($cfg, 'maria@t.test', 'Maria Silva', $msg), null);
    $rec = (string) @file_get_contents($arquivo);
    foreach (['To: Maria Silva <maria@t.test>', 'contato@exemplo.test', 'multipart/alternative'] as $t) {
        confere("mensagem recebida contém $t", str_contains($rec, $t), true);
    }
    $cab = iconv_mime_decode_headers(preg_split('/\r?\n\r?\n/', $rec, 2)[0], ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: [];
    confere('remetente com o nome do Lions', $cab['From'] ?? null, 'Lions Clube de Cornélio Procópio <contato@exemplo.test>');
    confere('assunto em UTF-8', $cab['Subject'] ?? null, 'Pagamento confirmado – 2º Pedal Solidário');

    // Imagem anexada dentro do e-mail (logo): vai como parte "related" com Content-ID
    @unlink($arquivo);
    $logo = ['imagens' => ['logo-lions' => __DIR__ . '/../assets/img/logo.png'], 'html' => '<img src="cid:logo-lions">'] + $msg;
    confere('envio com logo aceito', email_enviar($cfg, 'maria@t.test', 'Maria', $logo), null);
    $rec = (string) @file_get_contents($arquivo);
    confere('logo vai anexado (multipart/related)', str_contains($rec, 'multipart/related'), true);
    confere('logo com Content-ID', str_contains($rec, 'Content-ID: <logo-lions>'), true);

    // Imagem gerada na hora (QR-Code do Pix, vindo em base64): também vai como parte "related"
    @unlink($arquivo);
    $qr = ['imagens_dados' => ['qr-pix' => ['dados' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='), 'tipo' => 'image/png']],
           'html' => '<img src="cid:qr-pix">'] + $msg;
    confere('envio com QR aceito', email_enviar($cfg, 'maria@t.test', 'Maria', $qr), null);
    confere('QR com Content-ID', str_contains((string) @file_get_contents($arquivo), 'Content-ID: <qr-pix>'), true);

    $r = email_enviar($cfg, 'nao-e-email', 'X', $msg);
    confere('endereço inválido dá erro', is_string($r) && $r !== '', true);

    $t0 = microtime(true);
    $r = email_enviar(['porta' => 25259] + $cfg, 'maria@t.test', 'Maria', $msg);
    confere('servidor fora do ar dá erro', is_string($r) && $r !== '', true);
    confere('erro cabe na coluna (até 255)', is_string($r) && mb_strlen($r) <= 255, true);
    confere('erro em menos de 20 s', microtime(true) - $t0 < 20, true);

    // Conexão SSL derrubada na negociação (o que a Hostinger faz às vezes): o motivo real vai junto do erro
    $r = email_enviar(['seguranca' => 'ssl'] + $cfg, 'maria@t.test', 'Maria', $msg);
    confere('SSL derrubado dá erro', is_string($r) && $r !== '', true);
    confere('SSL derrubado: erro traz o detalhe da conexão (' . $r . ')', is_string($r) && str_contains($r, 'stream_socket_client'), true);
    confere('SSL derrubado: erro cabe na coluna', is_string($r) && mb_strlen($r) <= 255, true);
    confere('SSL derrubado: motivo curto começa pela falha de conexão',
        email_motivo_curto((string) $r) !== '' && str_starts_with((string) $r, 'Não foi possível conectar ao servidor SMTP'), true);

    // Servidor fora do ar por um instante: tenta de novo e o e-mail sai
    @unlink($arquivo);
    $volta = proc_open([PHP_BINARY, __DIR__ . '/smtp_falso.php', '25255', $arquivo, 'atraso=3'], [], $p3);
    $t0 = microtime(true);
    $r = email_enviar(['porta' => 25255] + $cfg, 'maria@t.test', 'Maria', $msg);
    $tempo = microtime(true) - $t0;
    proc_terminate($volta);
    proc_close($volta);
    confere('servidor que volta logo: e-mail sai na nova tentativa (' . round($tempo, 1) . ' s)', $r, null);
    confere('servidor que volta logo: mensagem recebida uma vez', substr_count((string) @file_get_contents($arquivo), '====='), 1);

    // Servidor que aceita a conexão e trava: também tem de desistir em segundos
    $mudo = proc_open([PHP_BINARY, __DIR__ . '/smtp_falso.php', '25253', $arquivo . '.mudo', 'mudo'], [], $p2);
    usleep(500000);
    $t0 = microtime(true);
    $r = email_enviar(['porta' => 25253] + $cfg, 'maria@t.test', 'Maria', $msg);
    $tempo = microtime(true) - $t0;
    proc_terminate($mudo);
    proc_close($mudo);
    confere('servidor travado dá erro', is_string($r) && $r !== '', true);
    confere('servidor travado: erro em menos de 40 s (' . round($tempo) . ' s)', $tempo < 40, true);
} finally {
    proc_terminate($proc);
    proc_close($proc);
    @unlink($arquivo);
}

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
