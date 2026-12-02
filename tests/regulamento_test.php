<?php
/**
 * Testes do texto dos regulamentos (formato simples + marcadores), sem banco.
 * Rode com: php tests/regulamento_test.php   (no XAMPP: C:\xampp\php\php tests\regulamento_test.php)
 */
require __DIR__ . '/../includes/regulamento.php';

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

$ev = [
    'nome' => '2º Pedal Solidário', 'organizador' => 'Lions Clube', 'data_curta' => '14/03/2027', 'cidade' => 'Cornélio Procópio',
    'uf' => 'PR', 'local_largada' => 'Bosque Municipal', 'contato' => ['email' => 'contato@exemplo.com'],
    'inscricoes_prazo_iso' => '2027-03-12', 'inscricoes_vagas' => 300, 'inscricoes_vagas_corrida' => 0,
    'categorias' => [
        ['slug' => 'light', 'nome' => 'Light', 'valor' => 60.0, 'resumo' => 'Percurso curto.'],
        ['slug' => 'corrida-5km', 'nome' => 'Corrida 5km', 'valor' => 50.0, 'resumo' => 'Corrida de rua.', 'modalidade' => 'corrida'],
    ],
    'premiacoes' => [
        ['titulo' => 'Light', 'regra' => '1º ao 5º', 'premio' => 'Troféu'],
        ['titulo' => 'Corrida', 'regra' => 'por faixa', 'premio' => 'Medalha', 'modalidade' => 'corrida'],
    ],
];
$h = function (string $t, string $mod = 'bike') use ($ev) {
    return regulamento_html($t, $ev, $mod);
};

confere('título', $h('## Título'), '<h2>Título</h2>');
confere('lista', $h("- a\n- b"), '<ul><li>a</li><li>b</li></ul>');
confere('negrito', $h('**x** y'), '<p><strong>x</strong> y</p>');
confere('parágrafos separados por linha em branco', $h("um\ndois\n\ntrês"), '<p>um dois</p><p>três</p>');
confere('título seguido de texto no mesmo bloco', $h("## A\ntexto"), '<h2>A</h2><p>texto</p>');
confere('script vira texto', strpos($h('<script>alert(1)</script>'), '&lt;script&gt;') !== false && strpos($h('<script>alert(1)</script>'), '<script>') === false, true);
confere('marcadores de texto', $h('Em [cidade]/[uf], dia [data]'), '<p>Em Cornélio Procópio/PR, dia 14/03/2027</p>');
confere('marcador com valor que tem HTML é escapado', regulamento_html('[nome]', ['nome' => '<b>X</b>'] + $ev, 'bike'), '<p>&lt;b&gt;X&lt;/b&gt;</p>');
confere('marcador desconhecido fica como está', $h('[xyz]'), '<p>[xyz]</p>');
confere('texto vazio', $h("  \n "), '');
confere('categorias só da modalidade (corrida)', $h('[categorias]', 'corrida'),
    '<ul><li><strong>Corrida 5km</strong>: R$ 50,00. Corrida de rua.</li></ul>');
confere('categorias da bike não trazem a corrida', strpos($h('[categorias]'), 'Corrida') === false, true);
confere('premiações da bike sem a corrida', $h('[premiacoes]'), '<ul><li><strong>Light:</strong> 1º ao 5º. Troféu.</li></ul>');
confere('prazo e vagas da bike', $h('[inscricoes_prazo]'), '<p>As inscrições vão até 12/03/2027 ou até o preenchimento das 300 vagas, o que ocorrer primeiro.</p>');
confere('prazo da corrida (sem limite de vagas)', $h('[inscricoes_prazo]', 'corrida'), '<p>As inscrições vão até 12/03/2027.</p>');
confere('e-mail', $h('[email]'), '<p>contato@exemplo.com</p>');
confere('prazo vazio não gera parágrafo vazio', regulamento_html('[inscricoes_prazo]', ['inscricoes_prazo_iso' => '', 'inscricoes_vagas' => 0] + $ev, 'bike'), '');
confere('item de lista vazio some', regulamento_html("- a\n- [inscricoes_prazo]",['inscricoes_prazo_iso' => '', 'inscricoes_vagas' => 0] + $ev, 'bike'), '<ul><li>a</li></ul>');

echo $falhas ? "\n$falhas falha(s)\n" : "\ntodos passaram\n";
exit($falhas ? 1 : 0);
