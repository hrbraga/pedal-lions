<?php
/**
 * Lista da corrida em PDF: só inscrições pagas das categorias de corrida, distribuídas por faixa etária
 * (idade no dia da prova) e sexo. Layout em includes/corrida_pdf.php.
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/corrida_pdf.php';
admin_exigir('exportar');

$ev = evento();
$slugs = slugs_corrida($ev['categorias'] ?? []);
if (!$slugs) {
    flash('erro', 'Cadastre uma categoria de corrida em Dados do Evento.');
    header('Location: ' . admin_inicio());
    exit;
}

try {
    $marcas = implode(', ', array_fill(0, count($slugs), '?'));
    $st = db()->prepare("SELECT codigo, nome, sexo, nascimento, cidade, uf, equipe FROM inscricoes
                         WHERE status = 'pago' AND categoria IN ($marcas)");
    $st->execute($slugs);
    $pdf = corrida_pdf($ev, corrida_grupos($st->fetchAll(), (string) $ev['data_iso']), date('d/m/Y H:i'));
} catch (Throwable $e) {
    error_log('Pedal Solidário – PDF da corrida: ' . $e->getMessage());
    flash('erro', 'Não foi possível gerar o PDF.');
    header('Location: ' . admin_inicio());
    exit;
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="corrida-5km-' . date('Y-m-d-Hi') . '.pdf"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
exit;
