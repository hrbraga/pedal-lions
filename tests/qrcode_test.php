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

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
