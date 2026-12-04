<?php
/**
 * Testes do QR-Code do Pix gerado no servidor.
 * Rode com: C:\xampp\php\php -d extension=gd tests\qrcode_test.php
 */
require __DIR__ . '/../includes/qrcode.php';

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

$pix = '00020126580014br.gov.bcb.pix0136123e4567-e89b-12d3-a456-4266141740005204000053039865802BR5913Pedal Solidar6009SAO PAULO62070503***6304ABCD';
$b64 = qr_png_base64($pix);
confere('devolve texto', is_string($b64), true);
$bytes = base64_decode((string)$b64, true);
confere('é PNG', substr((string)$bytes, 0, 4), "\x89PNG");
$info = getimagesizefromstring((string)$bytes);
confere('imagem legível', $info !== false, true);
confere('quadrada', $info[0], $info[1]);
confere('largura >= 200', $info[0] >= 200, true);
confere('largura perto de 300', $info[0] <= 400, true);
confere('texto vazio -> null', qr_png_base64(''), null);

// Com todos os erros na tela (modo debug local), a biblioteca não pode sujar a saída com avisos de "Deprecated"
// (estragaria o JSON do pagamento_pix.php); e o error_reporting de quem chamou volta como estava.
$script = "<?php error_reporting(E_ALL); require " . var_export(realpath(__DIR__ . '/../includes/qrcode.php'), true) . "; "
        . '$r = qr_png_base64("abc"); echo is_string($r) ? "PNG" : "NULL", "|", error_reporting() === E_ALL ? "E_ALL" : error_reporting();';
$arq = tempnam(sys_get_temp_dir(), 'qrdebug');
file_put_contents($arq, $script);
$proc = proc_open([PHP_BINARY, '-d', 'extension=gd', '-d', 'display_errors=1', $arq], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $canos);
$saida = stream_get_contents($canos[1]) . stream_get_contents($canos[2]);
proc_close($proc);
@unlink($arq);
confere('debug: nenhum Deprecated na saída', str_contains((string) $saida, 'Deprecated'), false);
confere('debug: gera e devolve o error_reporting', trim((string) $saida), 'PNG|E_ALL');

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
