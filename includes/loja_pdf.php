<?php
/**
 * PDFs dos relatórios da loja: pedido ao fornecedor e lista de retirada (A4 paisagem, FPDF, texto em Windows-1252).
 * Os dados vêm prontos de includes/loja_relatorios.php (loja_fornecedor, loja_fornecedor_colunas, loja_retirada).
 */
require_once __DIR__ . '/corrida_pdf.php';      // FPDF, pdf_texto(), pdf_cortar()
require_once __DIR__ . '/loja_relatorios.php';  // loja_tamanho_rotulo()

/** FPDF com rodapé "Página x/y" e cabeçalho de tabela repetido no topo de cada página nova. */
class LojaPdf extends FPDF
{
    /** @var callable|null desenha o cabeçalho da tabela (null = nenhuma tabela em andamento) */
    public $cabecalho = null;

    public function Header()
    {
        if ($this->cabecalho) {
            ($this->cabecalho)($this);
        }
    }

    public function Footer()
    {
        $this->SetY(-12);
        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(110);
        $this->Cell(0, 6, pdf_texto('Página ') . $this->PageNo() . '/{nb}', 0, 0, 'R');
        $this->SetTextColor(0);
    }
}

function loja_pdf_novo(string $titulo, bool $comprimir): LojaPdf
{
    $pdf = new LojaPdf('L', 'mm', 'A4');
    $pdf->SetCompression($comprimir);
    $pdf->AliasNbPages();
    $pdf->SetMargins(10, 12, 10);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->SetTitle(pdf_texto($titulo));
    $pdf->AddPage();
    return $pdf;
}

/** Título do documento e as linhas de informação embaixo dele. */
function loja_pdf_topo(FPDF $pdf, string $titulo, array $linhas): void
{
    $pdf->SetFont('Helvetica', 'B', 15);
    $pdf->Cell(0, 8, pdf_texto($titulo), 0, 1);
    $pdf->SetFont('Helvetica', '', 10);
    foreach ($linhas as $l) {
        $pdf->Cell(0, 5, pdf_texto($l), 0, 1);
    }
    $pdf->Ln(3);
}

/** Linha de cabeçalho azul da tabela. $colunas: [[título, largura, alinhamento]]. */
function loja_pdf_cabecalho(FPDF $pdf, array $colunas): void
{
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->SetFillColor(10, 30, 77);
    $pdf->SetTextColor(255);
    foreach ($colunas as [$titulo, $larg, $alinha]) {
        $pdf->Cell($larg, 7, pdf_cortar($pdf, pdf_texto($titulo), $larg - 1), 0, 0, $alinha, true);
    }
    $pdf->Ln();
    $pdf->SetTextColor(0);
    $pdf->SetFont('Helvetica', '', 9);
}

/** Quebra o texto (já em Windows-1252) em linhas que cabem na largura (palavra longa demais é cortada). */
function loja_pdf_linhas(FPDF $pdf, string $s, float $largura): array
{
    $saida = [];
    foreach (explode("\n", $s) as $paragrafo) {
        $linha = '';
        foreach (preg_split('/ +/', trim($paragrafo)) as $palavra) {
            $teste = $linha === '' ? $palavra : $linha . ' ' . $palavra;
            if ($linha !== '' && $pdf->GetStringWidth($teste) > $largura) {
                $saida[] = $linha;
                $linha = $palavra;
            } else {
                $linha = $teste;
            }
        }
        $saida[] = pdf_cortar($pdf, $linha, $largura);
    }
    return $saida;
}

/**
 * Pedido ao fornecedor: uma linha por item (camiseta ou produto), quantidade por tamanho, total por coluna.
 * $linhas: saída de loja_fornecedor(); $colunas: loja_fornecedor_colunas(); $pendentes: pedidos da loja ainda pendentes.
 */
function loja_pdf_fornecedor(array $ev, array $linhas, array $colunas, int $pendentes, string $gerado_em, bool $comprimir = true): string
{
    $titulo = ($ev['nome'] ?? '') . ' – Pedido ao fornecedor';
    $pdf = loja_pdf_novo($titulo, $comprimir);
    $info = ['Gerado em ' . $gerado_em . '   ·   Camisetas das inscrições pagas somadas às da loja, e os demais produtos (só o que está pago).'];
    if ($pendentes > 0) {
        $info[] = 'Atenção: ' . $pendentes . ($pendentes === 1 ? ' pedido da loja ainda pendente' : ' pedidos da loja ainda pendentes')
                . ' (não ' . ($pendentes === 1 ? 'entra' : 'entram') . ' nas contas abaixo).';
    }
    loja_pdf_topo($pdf, $titulo, $info);
    if (!$linhas) {
        $pdf->SetFont('Helvetica', 'I', 10);
        $pdf->Cell(0, 6, pdf_texto('Nada para pedir ainda.'), 0, 1);
        return $pdf->Output('S');
    }

    // 277 mm úteis: item 80, tipo 24, total 18; o resto dividido entre os tamanhos (no máximo 20 mm cada)
    $larg_tam = count($colunas) ? min(20, (277 - 80 - 24 - 18) / count($colunas)) : 20;
    $cab = [['Item', 80, 'L'], ['Tipo', 24, 'L']];
    foreach ($colunas as $c) {
        $cab[] = [loja_tamanho_rotulo((string) $c), $larg_tam, 'C'];
    }
    $cab[] = ['Total', 18, 'R'];
    loja_pdf_cabecalho($pdf, $cab);
    $pdf->cabecalho = function (FPDF $p) use ($cab) { loja_pdf_cabecalho($p, $cab); };

    $soma = array_fill_keys(array_map('strval', $colunas), 0);
    $geral = 0;
    $pdf->SetFillColor(238, 242, 252);
    foreach ($linhas as $n => $l) {
        $fundo = $n % 2 === 1;
        $pdf->Cell(80, 7, pdf_cortar($pdf, pdf_texto((string) $l['nome']), 79), 0, 0, 'L', $fundo);
        $pdf->Cell(24, 7, $l['tipo'] === 'camiseta' ? 'Camiseta' : 'Produto', 0, 0, 'L', $fundo);
        foreach ($colunas as $c) {
            $q = (int) ($l['tamanhos'][(string) $c] ?? 0);
            $soma[(string) $c] += $q;
            $pdf->Cell($larg_tam, 7, $q > 0 ? (string) $q : '', 0, 0, 'C', $fundo);
        }
        $geral += (int) $l['total'];
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(18, 7, (string) (int) $l['total'], 0, 1, 'R', $fundo);
        $pdf->SetFont('Helvetica', '', 9);
    }
    $pdf->cabecalho = null;
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->Cell(104, 7, 'Total', 'T');
    foreach ($colunas as $c) {
        $pdf->Cell($larg_tam, 7, (string) $soma[(string) $c], 'T', 0, 'C');
    }
    $pdf->Cell(18, 7, (string) $geral, 'T', 1, 'R');
    return $pdf->Output('S');
}

/**
 * Lista de retirada para imprimir: uma linha por pessoa (saída de loja_retirada()), com a coluna "Retirou" para marcar.
 * Itens e camiseta quebram em mais de uma linha quando não cabem.
 */
function loja_pdf_retirada(array $ev, array $linhas, string $gerado_em, bool $comprimir = true): string
{
    $titulo = ($ev['nome'] ?? '') . ' – Lista de retirada';
    $pdf = loja_pdf_novo($titulo, $comprimir);
    loja_pdf_topo($pdf, $titulo, [
        'Evento: ' . ($ev['data_curta'] ?? '') . '   ·   Gerado em ' . $gerado_em . '   ·   Pessoas: ' . count($linhas),
        'Só quem tem camiseta da inscrição paga ou itens da loja pagos. Confira o documento; quem comprou na loja apresenta o código do pedido.',
    ]);
    if (!$linhas) {
        $pdf->SetFont('Helvetica', 'I', 10);
        $pdf->Cell(0, 6, pdf_texto('Ninguém para retirar ainda.'), 0, 1);
        return $pdf->Output('S');
    }

    $cab = [['#', 8, 'R'], ['Nome', 62, 'L'], ['CPF', 28, 'L'], ['Camiseta da inscrição', 48, 'L'],
            ['Itens da loja', 79, 'L'], ['Pedidos', 32, 'L'], ['Retirou', 20, 'C']];
    loja_pdf_cabecalho($pdf, $cab);
    $pdf->cabecalho = function (FPDF $p) use ($cab) { loja_pdf_cabecalho($p, $cab); };
    $alt = 5;
    foreach ($linhas as $n => $l) {
        $celulas = [
            [(string) ($n + 1)],
            loja_pdf_linhas($pdf, pdf_texto((string) $l['nome']), 60),
            [cpf_formatado((string) $l['cpf'])],
            loja_pdf_linhas($pdf, pdf_texto((string) $l['camiseta']), 46),
            loja_pdf_linhas($pdf, pdf_texto(str_replace('; ', "\n", (string) $l['itens'])), 77),
            loja_pdf_linhas($pdf, pdf_texto(str_replace(', ', "\n", (string) $l['pedidos'])), 30),
            [''],
        ];
        $h = max(array_map('count', $celulas)) * $alt + 2;
        if ($pdf->GetY() + $h > $pdf->GetPageHeight() - 16) {
            $pdf->AddPage(); // o Header repete o cabeçalho da tabela
        }
        $x = $pdf->GetX();
        $y = $pdf->GetY();
        if ($n % 2 === 1) {
            $pdf->SetFillColor(238, 242, 252);
            $pdf->Rect($x, $y, 277, $h, 'F');
        }
        foreach ($celulas as $i => $texto) {
            [, $larg, $alinha] = $cab[$i];
            foreach ($texto as $k => $t) {
                $pdf->SetXY($x, $y + 1 + $k * $alt);
                $pdf->Cell($larg, $alt, $t, 0, 0, $alinha);
            }
            if ($i === 6) { // quadradinho para marcar
                $pdf->Rect($x + $larg / 2 - 2.5, $y + 1.5, 5, 5);
            }
            $x += $larg;
        }
        $pdf->SetXY(10, $y + $h); // próxima linha, na margem esquerda
        $pdf->Line(10, $y + $h, 287, $y + $h);
    }
    $pdf->cabecalho = null;
    return $pdf->Output('S');
}
