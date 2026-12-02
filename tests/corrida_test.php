<?php
/**
 * Testes das faixas etárias da corrida (sem banco).
 * Rode com: php tests/corrida_test.php   (no XAMPP: C:\xampp\php\php tests\corrida_test.php)
 */
require __DIR__ . '/../includes/corrida.php';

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

$prova = '2027-03-14';

// Idade completa no dia da prova: quem faz aniversário no dia já conta a idade nova
confere('aniversário no dia da prova conta a idade nova', idade_na_data('2001-03-14', $prova), 26);
confere('aniversário no dia seguinte ainda não conta', idade_na_data('2001-03-15', $prova), 25);

confere('12 anos entra na Sub-15 a 25', corrida_faixa(12), 'sub25');
confere('25 anos = Sub-15 a 25', corrida_faixa(25), 'sub25');
confere('26 anos = 26–35', corrida_faixa(26), '26-35');
confere('55 anos = 46–55', corrida_faixa(55), '46-55');
confere('56 anos = 56+', corrida_faixa(56), '56');
confere('90 anos = 56+', corrida_faixa(90), '56');
confere('idade absurda = 56+', corrida_faixa(250), '56');
confere('rótulos na ordem', array_column(CORRIDA_FAIXAS, 0), ['Sub-15 a 25', '26–35', '36–45', '46–55', '56+']);

$p = function ($nome, $sexo, $nasc) {
    return ['nome' => $nome, 'sexo' => $sexo, 'nascimento' => $nasc, 'cidade' => 'Bandeirantes'];
};
$g = corrida_grupos([
    $p('Zé', 'M', '2010-05-01'),
    $p('Ana', 'F', '1990-01-01'),
    $p('Álvaro', 'M', '2008-06-01'),
    $p('Bia', 'F', ''),
], $prova);
confere('sempre 10 grupos', count($g), 10);
confere('1º grupo é Sub-15 a 25 masculino', [$g[0]['faixa'], $g[0]['faixa_rotulo'], $g[0]['sexo']], ['sub25', 'Sub-15 a 25', 'M']);
confere('nomes em ordem sem acento', array_column($g[0]['pessoas'], 'nome'), ['Álvaro', 'Zé']);
confere('idade calculada', array_column($g[0]['pessoas'], 'idade'), [18, 16]);
confere('colunas extras preservadas', $g[0]['pessoas'][0]['cidade'], 'Bandeirantes');
confere('2º grupo é Sub-15 a 25 feminino, vazio', [$g[1]['sexo'], $g[1]['pessoas']], ['F', []]);
confere('Ana (37) em 36–45 feminino', array_column($g[5]['pessoas'], 'nome'), ['Ana']);
confere('sem nascimento fica de fora', array_sum(array_map(function ($x) { return count($x['pessoas']); }, $g)), 3);

$c = corrida_contagem([
    ['status' => 'pendente', 'sexo' => 'M', 'nascimento' => '2001-03-14'],
    ['status' => 'pago', 'sexo' => 'F', 'nascimento' => '2001-03-15'],
    ['status' => 'cancelado', 'sexo' => 'F', 'nascimento' => '2001-03-15'],
], $prova);
confere('contagem tem 10 linhas', count($c), 10);
confere('rótulo da contagem', $c[2]['rotulo'], 'Masc · 26–35');
confere('pendente contada', [$c[2]['pagas'], $c[2]['pendentes']], [0, 1]);
confere('paga contada, cancelada não', [$c[1]['rotulo'], $c[1]['pagas'], $c[1]['pendentes']], ['Fem · Sub-15 a 25', 1, 0]);

echo $falhas ? "\n$falhas falha(s)\n" : "\ntodos passaram\n";
exit($falhas ? 1 : 0);
