<?php
/**
 * Regulamentos (bike e corrida) editados no painel em texto simples (testado em tests/regulamento_test.php):
 *   "## Título"  → título;   linhas com "- " → lista;   **texto** → negrito;   linha em branco separa parágrafos.
 * Marcadores trocados pelos dados atuais do evento (o texto acompanha quando um preço ou prazo muda):
 *   no meio do texto: [nome] [organizador] [data] [cidade] [uf] [local_largada] [email] [taxa] [inscricoes_prazo]
 *   sozinhos numa linha: [categorias] e [premiacoes] (lista só da modalidade do regulamento).
 * Tudo é escapado antes: HTML digitado no painel aparece como texto.
 */
require_once __DIR__ . '/funcoes.php';

const REGULAMENTO_MAX = 30000;
const REGULAMENTO_MARCADORES = ['[nome]', '[organizador]', '[data]', '[cidade]', '[uf]', '[local_largada]', '[email]', '[taxa]',
                                '[inscricoes_prazo]', '[categorias]', '[premiacoes]'];

/** Frase de prazo/vagas das inscrições da modalidade ('' se não houver prazo nem limite). */
function regulamento_frase_prazo(array $ev, string $mod): string
{
    $prazo = (string) ($ev['inscricoes_prazo_iso'] ?? '');
    $vagas = (int) ($mod === 'corrida' ? ($ev['inscricoes_vagas_corrida'] ?? 0) : ($ev['inscricoes_vagas'] ?? 0));
    if ($prazo !== '' && $vagas > 0) {
        return 'As inscrições vão até ' . data_br($prazo) . " ou até o preenchimento das $vagas vagas, o que ocorrer primeiro.";
    }
    if ($prazo !== '') {
        return 'As inscrições vão até ' . data_br($prazo) . '.';
    }
    return $vagas > 0 ? "As inscrições vão até o preenchimento das $vagas vagas." : '';
}

/** Valores dos marcadores de texto, já escapados. */
function regulamento_valores(array $ev, string $mod): array
{
    $taxa = (float) ($ev['taxa_administracao']['percentual'] ?? 0);
    $v = [
        '[nome]'             => $ev['nome'] ?? '',
        '[organizador]'      => $ev['organizador'] ?? '',
        '[data]'             => $ev['data_curta'] ?? '',
        '[cidade]'           => $ev['cidade'] ?? '',
        '[uf]'               => $ev['uf'] ?? '',
        '[local_largada]'    => $ev['local_largada'] ?? '',
        '[email]'            => $ev['contato']['email'] ?? '',
        '[taxa]'             => rtrim(rtrim(number_format($taxa, 2, ',', ''), '0'), ',') . '%',
        '[inscricoes_prazo]' => regulamento_frase_prazo($ev, $mod),
    ];
    return array_map(function ($s) {
        return e((string) $s);
    }, $v);
}

/** Lista HTML de um marcador de bloco ([categorias] ou [premiacoes]) da modalidade. */
function regulamento_lista(string $marcador, array $ev, string $mod): string
{
    $itens = [];
    if ($marcador === '[categorias]') {
        foreach (categorias_da_modalidade($ev['categorias'] ?? [], $mod) as $c) {
            $itens[] = '<strong>' . e($c['nome']) . '</strong>: ' . e(moeda((float) $c['valor'])) . '.'
                . (trim((string) ($c['resumo'] ?? '')) !== '' ? ' ' . e($c['resumo']) : '');
        }
    } else {
        foreach ($ev['premiacoes'] ?? [] as $p) {
            if (modalidade_de($p) === $mod) {
                $itens[] = '<strong>' . e($p['titulo'] ?? '') . ':</strong> ' . e($p['regra'] ?? '')
                    . (!empty($p['premio']) ? '. ' . e($p['premio']) : '') . '.';
            }
        }
    }
    return $itens ? '<ul><li>' . implode('</li><li>', $itens) . '</li></ul>' : '';
}

/** Uma linha de texto: escapa, aplica negrito e troca os marcadores. */
function regulamento_inline(string $linha, array $valores): string
{
    $h = e($linha);
    $h = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $h);
    return strtr($h, $valores);
}

/** HTML do regulamento de uma modalidade ('bike' ou 'corrida'). */
function regulamento_html(string $texto, array $ev, string $mod): string
{
    $valores = regulamento_valores($ev, $mod);
    $html = '';
    $par = [];
    $lista = [];
    $fechar = function () use (&$html, &$par, &$lista) {
        $texto_par = trim(implode(' ', $par));
        if ($texto_par !== '') { // ex.: [inscricoes_prazo] sem prazo nem limite não deixa parágrafo vazio
            $html .= '<p>' . $texto_par . '</p>';
        }
        $par = [];
        $lista = array_filter($lista, function ($item) {
            return trim($item) !== ''; // ex.: "- [inscricoes_prazo]" sem prazo nem limite
        });
        if ($lista) {
            $html .= '<ul><li>' . implode('</li><li>', $lista) . '</li></ul>';
        }
        $lista = [];
    };
    foreach (preg_split('/\r\n|\r|\n/', $texto) as $linha) {
        $linha = trim($linha);
        if ($linha === '') {
            $fechar();
        } elseif (strpos($linha, '## ') === 0) {
            $fechar();
            $html .= '<h2>' . regulamento_inline(trim(substr($linha, 3)), $valores) . '</h2>';
        } elseif ($linha === '[categorias]' || $linha === '[premiacoes]') {
            $fechar();
            $html .= regulamento_lista($linha, $ev, $mod);
        } elseif (strpos($linha, '- ') === 0) {
            if ($par) {
                $fechar();
            }
            $lista[] = regulamento_inline(trim(substr($linha, 2)), $valores);
        } else {
            if ($lista) {
                $fechar();
            }
            $par[] = regulamento_inline($linha, $valores);
        }
    }
    $fechar();
    return $html;
}
