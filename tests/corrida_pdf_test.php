<?php
/**
 * Testes do PDF da lista da corrida (sem banco).
 * Rode com: php tests/corrida_pdf_test.php   (no XAMPP: C:\xampp\php\php tests\corrida_pdf_test.php)
 */
require __DIR__ . '/../includes/corrida_pdf.php';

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

$ev = ['nome' => '2º Pedal Solidário', 'data_curta' => '14/03/2027'];
$p = function ($nome, $sexo, $nasc) {
    return ['codigo' => 'ABC1234567', 'nome' => $nome, 'sexo' => $sexo, 'nascimento' => $nasc, 'cidade' => 'Cornélio Procópio',
            'uf' => 'PR', 'equipe' => 'Pedal Forte'];
};
$grupos = corrida_grupos([
    $p('Maria da Conceição', 'F', '1990-01-01'),
    $p('Ana 🚴 Lima', 'F', '2005-01-01'),
    $p(str_repeat('Nome Muito Comprido ', 6), 'M', '1970-01-01'),
    $p('Łukasz Nowak', 'M', '1980-01-01'),
], '2027-03-14');

$pdf = corrida_pdf($ev, $grupos, '02/12/2026 14:30', false);
confere('é um PDF', substr($pdf, 0, 5), '%PDF-');
confere('título com a faixa', strpos($pdf, pdf_texto('Sub-15 a 25')) !== false, true);
confere('acento em Windows-1252', strpos($pdf, pdf_texto('Conceição')) !== false && strpos($pdf, "Concei\xE7\xE3o") !== false, true);
confere('grupo vazio avisa', strpos($pdf, 'Nenhum inscrito') !== false, true);
confere('sem o código da inscrição (folha impressa)', strpos($pdf, 'ABC1234567') === false && strpos($pdf, pdf_texto('Código')) === false, true);
confere('título do grupo em maiúsculas', strpos($pdf, pdf_texto('FEMININO · 36–45 \(1\)')) !== false, true); // FPDF escapa os parênteses
confere('cabeçalho do evento', strpos($pdf, pdf_texto('2º Pedal Solidário – Corrida 5 km')) !== false, true);
confere('total de pagos', strpos($pdf, 'Inscrições pagas: 4') !== false || strpos($pdf, pdf_texto('Inscrições pagas: 4')) !== false, true);
confere('emoji não quebra o texto', pdf_texto('Ana 🚴 Lima') !== '', true);
confere('caractere fora do Windows-1252 vira aproximação', pdf_texto('Łukasz') !== '', true);
// No Linux da Hostinger (glibc) o iconv com //IGNORE pode devolver false: o nome não pode sumir do PDF
$falha = function () { return false; };
confere('iconv falhou: nome continua', pdf_texto('Ana 🚴 Lima', $falha), 'Ana ? Lima');
confere('iconv falhou: acento continua em Windows-1252', pdf_texto('Conceição', $falha), "Concei\xE7\xE3o");
confere('comprimido por padrão continua PDF', substr(corrida_pdf($ev, $grupos, 'x'), 0, 5), '%PDF-');

$f = new FPDF();
$f->AddPage();
$f->SetFont('Helvetica', '', 9);
$cortado = pdf_cortar($f, str_repeat('a', 120), 62);
confere('nome longo termina com reticências', substr($cortado, -1), chr(133));
confere('nome longo cabe na coluna', $f->GetStringWidth($cortado) <= 62, true);
confere('nome curto não muda', pdf_cortar($f, pdf_texto('Zé'), 62), pdf_texto('Zé'));

echo $falhas ? "\n$falhas falha(s)\n" : "\ntodos passaram\n";
exit($falhas ? 1 : 0);
