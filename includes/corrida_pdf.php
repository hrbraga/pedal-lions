<?php
/**
 * PDF da lista da corrida: quadro-resumo das faixas e uma tabela por faixa × sexo (só quem o chamador passar: pagas).
 * Gerado com FPDF (lib/fpdf), fonte Helvetica: o texto vai em Windows-1252 (acentos do português ok).
 */
require_once __DIR__ . '/corrida.php';
require_once __DIR__ . '/../lib/fpdf/fpdf.php';

const CORRIDA_PDF_COLUNAS = [ // título => [largura em mm, alinhamento]
    '#'         => [8, 'R'],
    'Nome'      => [76, 'L'],
    'Idade'     => [12, 'C'],
    'Cidade/UF' => [54, 'L'],
    'Equipe'    => [40, 'L'],
];

/**
 * UTF-8 → Windows-1252; o que não existe lá vira aproximação, some ou vira "?" (nunca falha nem apaga o texto).
 * No Linux (glibc) o iconv com //IGNORE pode devolver false ao descartar um caractere: aí vale o mb_convert_encoding.
 * $iconv: só para os testes simularem essa falha.
 */
function pdf_texto(string $s, ?callable $iconv = null): string
{
    $r = $iconv ? $iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s) : @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
    if ($r === false) {
        $anterior = mb_substitute_character();
        mb_substitute_character(0x3F); // '?'
        $r = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        mb_substitute_character($anterior);
    }
    return (string) $r;
}

/** Corta o texto (já em Windows-1252) para caber na largura, terminando em "…". */
function pdf_cortar(FPDF $pdf, string $s, float $largura): string
{
    if ($pdf->GetStringWidth($s) <= $largura) {
        return $s;
    }
    $reticencias = chr(133);
    while ($s !== '' && $pdf->GetStringWidth($s . $reticencias) > $largura) {
        $s = substr($s, 0, -1);
    }
    return rtrim($s) . $reticencias;
}

/** FPDF com rodapé "Página x/y" e cabeçalho da tabela repetido quando a página quebra no meio de um grupo. */
class CorridaPdf extends FPDF
{
    /** @var string título do grupo em andamento ('' = nenhum): repetido com "(continuação)" no topo da próxima página */
    public $grupo_atual = '';

    public function Header()
    {
        if ($this->grupo_atual !== '') {
            $this->SetFont('Helvetica', 'B', 11);
            $this->Cell(0, 8, pdf_texto($this->grupo_atual . ' (continuação)'), 0, 1);
            corrida_pdf_cabecalho_tabela($this);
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

function corrida_pdf_cabecalho_tabela(FPDF $pdf): void
{
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->SetFillColor(10, 30, 77);
    $pdf->SetTextColor(255);
    foreach (CORRIDA_PDF_COLUNAS as $titulo => [$larg, $alinha]) {
        $pdf->Cell($larg, 7, pdf_texto($titulo), 0, 0, $alinha, true);
    }
    $pdf->Ln();
    $pdf->SetTextColor(0);
    $pdf->SetFont('Helvetica', '', 9);
}

/**
 * Bytes do PDF. $grupos: saída de corrida_grupos() (10 grupos, pessoas com nome, idade, cidade, uf, equipe). Sem o código da inscrição: ele abre a página da inscrição e a lista vai impressa.
 * $gerado_em: texto pronto ("02/12/2026 14:30"). $comprimir = false só para os testes lerem o texto.
 */
function corrida_pdf(array $ev, array $grupos, string $gerado_em, bool $comprimir = true): string
{
    $pdf = new CorridaPdf('P', 'mm', 'A4');
    $pdf->SetCompression($comprimir);
    $pdf->AliasNbPages();
    $pdf->SetMargins(10, 12, 10);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->SetTitle(pdf_texto(($ev['nome'] ?? '') . ' – Corrida 5 km'));
    $pdf->AddPage();

    // Cabeçalho do documento
    $total = 0;
    foreach ($grupos as $g) {
        $total += count($g['pessoas']);
    }
    $pdf->SetFont('Helvetica', 'B', 15);
    $pdf->Cell(0, 8, pdf_texto(($ev['nome'] ?? '') . ' – Corrida 5 km'), 0, 1);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(0, 5, pdf_texto('Prova: ' . ($ev['data_curta'] ?? '') . '   ·   Gerado em ' . $gerado_em), 0, 1);
    $pdf->Cell(0, 5, pdf_texto('Inscrições pagas: ' . $total), 0, 1);
    $pdf->Ln(4);

    // Quadro-resumo: faixa × sexo
    $cont = [];
    foreach ($grupos as $g) {
        $cont[$g['faixa']][$g['sexo']] = count($g['pessoas']);
    }
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->SetFillColor(10, 30, 77);
    $pdf->SetTextColor(255);
    foreach (['Faixa' => 50, 'Masculino' => 30, 'Feminino' => 30, 'Total' => 30] as $t => $l) {
        $pdf->Cell($l, 7, pdf_texto($t), 0, 0, $t === 'Faixa' ? 'L' : 'R', true);
    }
    $pdf->Ln();
    $pdf->SetTextColor(0);
    $pdf->SetFont('Helvetica', '', 9);
    $soma = ['M' => 0, 'F' => 0];
    foreach (CORRIDA_FAIXAS as $id => [$rotulo]) {
        $m = $cont[$id]['M'] ?? 0;
        $f = $cont[$id]['F'] ?? 0;
        $soma['M'] += $m;
        $soma['F'] += $f;
        $pdf->Cell(50, 6, pdf_texto($rotulo), 'B');
        $pdf->Cell(30, 6, (string) $m, 'B', 0, 'R');
        $pdf->Cell(30, 6, (string) $f, 'B', 0, 'R');
        $pdf->Cell(30, 6, (string) ($m + $f), 'B', 1, 'R');
    }
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->Cell(50, 6, 'Total');
    $pdf->Cell(30, 6, (string) $soma['M'], 0, 0, 'R');
    $pdf->Cell(30, 6, (string) $soma['F'], 0, 0, 'R');
    $pdf->Cell(30, 6, (string) ($soma['M'] + $soma['F']), 0, 1, 'R');
    $pdf->Ln(4);

    // Um bloco por grupo
    $sexos = ['M' => 'MASCULINO', 'F' => 'FEMININO'];
    foreach ($grupos as $g) {
        if ($pdf->GetY() > $pdf->GetPageHeight() - 45) { // título não fica sozinho no pé da página
            $pdf->AddPage();
        }
        $titulo = $sexos[$g['sexo']] . ' · ' . $g['faixa_rotulo'];
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->Cell(0, 8, pdf_texto($titulo . ' (' . count($g['pessoas']) . ')'), 0, 1);
        if (!$g['pessoas']) {
            $pdf->SetFont('Helvetica', 'I', 9);
            $pdf->Cell(0, 6, 'Nenhum inscrito', 0, 1);
            $pdf->Ln(2);
            continue;
        }
        corrida_pdf_cabecalho_tabela($pdf);
        $pdf->grupo_atual = $titulo;
        foreach ($g['pessoas'] as $n => $i) {
            $cidade = trim((string) ($i['cidade'] ?? '')) . (!empty($i['uf']) ? '/' . $i['uf'] : '');
            $valores = [(string) ($n + 1), (string) $i['nome'], (string) $i['idade'],
                        $cidade, (string) ($i['equipe'] ?? '')];
            $fundo = $n % 2 === 1;
            $pdf->SetFillColor(238, 242, 252);
            $c = 0;
            foreach (CORRIDA_PDF_COLUNAS as [$larg, $alinha]) {
                $pdf->Cell($larg, 6, pdf_cortar($pdf, pdf_texto($valores[$c++]), $larg - 2), 0, 0, $alinha, $fundo);
            }
            $pdf->Ln();
        }
        $pdf->grupo_atual = '';
        $pdf->Ln(3);
    }
    return $pdf->Output('S');
}
