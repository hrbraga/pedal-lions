<?php
/**
 * QR-Code do Pix gerado no servidor (o Sicoob devolve só o "copia e cola").
 * Usa a biblioteca phpqrcode (lib/phpqrcode, LGPL) só para calcular a matriz de bits
 * e desenha o PNG aqui com GD, na memória: nada é gravado em disco.
 */
// A phpqrcode é antiga e, no PHP 8, solta avisos de "Deprecated" (ao carregar e ao gerar). Com o debug local
// mostrando todos os erros, eles sairiam no meio da página ou do JSON do pagamento_pix.php. Calamos só
// E_DEPRECATED em volta da biblioteca (sem mexer nela) e devolvemos o error_reporting como estava.
$qr_nivel_antes = error_reporting(error_reporting() & ~E_DEPRECATED);
try {
    require_once __DIR__ . '/../lib/phpqrcode/phpqrcode.php';
} finally {
    error_reporting($qr_nivel_antes);
    unset($qr_nivel_antes);
}

/**
 * Devolve o PNG do QR-Code (cerca de 300x300, margem de 4 módulos — a "zona de silêncio" que a norma do QR pede —, correção M) em base64,
 * pronto para "data:image/png;base64,...". Devolve null se o texto for vazio, se o GD
 * não estiver instalado ou se a geração falhar (o erro vai para o log, sem o texto).
 */
function qr_png_base64(string $texto): ?string
{
    if ($texto === '') {
        return null;
    }
    if (!function_exists('imagecreate')) {
        error_log('qr_png_base64: extensão GD ausente');
        return null;
    }
    $nivel_antes = error_reporting(error_reporting() & ~E_DEPRECATED); // ver o comentário do require acima
    try {
        $linhas = QRcode::text($texto, false, QR_ECLEVEL_M, 1, 0);
        $modulos = count($linhas);
        $margem = 4;
        $total = $modulos + 2 * $margem;
        $escala = max(1, (int)round(300 / $total));
        $lado = $total * $escala;

        $img = imagecreate($lado, $lado);
        $branco = imagecolorallocate($img, 255, 255, 255);
        $preto = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $branco);
        for ($y = 0; $y < $modulos; $y++) {
            for ($x = 0; $x < $modulos; $x++) {
                if ($linhas[$y][$x] === '1') {
                    $x0 = ($x + $margem) * $escala;
                    $y0 = ($y + $margem) * $escala;
                    imagefilledrectangle($img, $x0, $y0, $x0 + $escala - 1, $y0 + $escala - 1, $preto);
                }
            }
        }
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);
        return $png === false || $png === '' ? null : base64_encode($png);
    } catch (Throwable $e) {
        error_log('qr_png_base64: falha ao gerar o QR-Code (' . get_class($e) . ')');
        return null;
    } finally {
        error_reporting($nivel_antes);
    }
}
