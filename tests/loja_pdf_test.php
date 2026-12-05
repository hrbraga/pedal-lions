<?php
/**
 * Testes dos PDFs da loja (pedido ao fornecedor e lista de retirada), sem banco.
 * Rode com: php tests/loja_pdf_test.php   (no XAMPP: C:\xampp\php\php tests\loja_pdf_test.php)
 */
require __DIR__ . '/../includes/loja_pdf.php';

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
$tem = function (string $pdf, string $texto): bool {
    return strpos($pdf, pdf_texto($texto)) !== false;
};

$ev = ['nome' => 'Bike & Run Solidário', 'data_curta' => '14/03/2027'];

// Fornecedor
$linhas = [
    ['tipo' => 'camiseta', 'slug' => 'curta', 'nome' => 'Manga curta', 'tamanhos' => ['M' => 2, 'G' => 1], 'total' => 3],
    ['tipo' => 'produto', 'slug' => 'bandana', 'nome' => 'Bandana', 'tamanhos' => ['' => 4], 'total' => 4],
];
$pdf = loja_pdf_fornecedor($ev, $linhas, ['P', 'M', 'G', ''], 2, '05/12/2026 10:00', false);
confere('fornecedor: é um PDF', substr($pdf, 0, 5), '%PDF-');
confere('fornecedor: título', $tem($pdf, 'Bike & Run Solidário – Pedido ao fornecedor'), true);
confere('fornecedor: item e tipo', $tem($pdf, 'Manga curta') && $tem($pdf, 'Camiseta') && $tem($pdf, 'Produto'), true);
confere('fornecedor: coluna tamanho único', $tem($pdf, 'Único'), true);
confere('fornecedor: total geral', strpos($pdf, '(7)') !== false, true);
confere('fornecedor: aviso de pendentes', $tem($pdf, '2 pedidos da loja ainda pendentes'), true);
$sem = loja_pdf_fornecedor($ev, [], ['P'], 0, 'x', false);
confere('fornecedor: vazio avisa', $tem($sem, 'Nada para pedir ainda.'), true);
confere('fornecedor: sem pendentes não avisa', $tem($sem, 'pendente'), false);
confere('fornecedor: comprimido continua PDF', substr(loja_pdf_fornecedor($ev, $linhas, ['M', 'G', ''], 0, 'x'), 0, 5), '%PDF-');
// muitos tamanhos ainda cabem na largura da página (paisagem: 277 mm úteis)
$muitos = ['PP', 'P', 'M', 'G', 'GG', 'XG', 'XGG', 'EG', 'EGG', '2', '4', '6', '8', '10', '12', '14', ''];
confere('fornecedor: muitos tamanhos', substr(loja_pdf_fornecedor($ev, $linhas, $muitos, 0, 'x', false), 0, 5), '%PDF-');

// Retirada
$ret = [
    ['cpf' => '52998224725', 'nome' => 'Ana Souza', 'inscricao' => 'AAAAAAAAA1', 'camiseta' => 'Manga curta (M)',
     'itens' => '1× Manga curta (M); 2× Bandana (Único)', 'pedidos' => 'LAAAAAA2'],
    ['cpf' => '86288366757', 'nome' => 'Álvaro Teixeira', 'inscricao' => '', 'camiseta' => '', 'itens' => '1× Bandana (Único)', 'pedidos' => 'LBBBBBB3'],
];
$pdf = loja_pdf_retirada($ev, $ret, '05/12/2026 10:00', false);
confere('retirada: é um PDF', substr($pdf, 0, 5), '%PDF-');
confere('retirada: título', $tem($pdf, 'Bike & Run Solidário – Lista de retirada'), true);
confere('retirada: total de pessoas', $tem($pdf, 'Pessoas: 2'), true);
confere('retirada: nome com acento', $tem($pdf, 'Álvaro Teixeira'), true);
confere('retirada: CPF formatado', $tem($pdf, '529.982.247-25'), true);
confere('retirada: camiseta da inscrição', $tem($pdf, 'Manga curta \(M\)'), true); // FPDF escapa os parênteses
confere('retirada: código do pedido', $tem($pdf, 'LBBBBBB3'), true);
confere('retirada: coluna para marcar a retirada', $tem($pdf, 'Retirou'), true);
confere('retirada: vazia avisa', $tem(loja_pdf_retirada($ev, [], 'x', false), 'Ninguém para retirar ainda.'), true);
// lista longa quebra página e repete o cabeçalho da tabela
$longa = array_fill(0, 60, $ret[0]);
$pl = loja_pdf_retirada($ev, $longa, 'x', false);
confere('retirada: lista longa tem mais de uma página', preg_match_all('/\/Type \/Page\b/', $pl) > 1, true);
confere('retirada: cabeçalho repetido na nova página', substr_count($pl, pdf_texto('(Camiseta da inscrição)')) > 1, true);

echo $falhas ? "\n$falhas falha(s)\n" : "\ntodos passaram\n";
exit($falhas ? 1 : 0);
