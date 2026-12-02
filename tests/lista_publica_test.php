<?php
/**
 * Testes do agrupamento da lista pública de inscritos (sem banco).
 * Rode com: php tests/lista_publica_test.php   (no XAMPP: C:\xampp\php\php tests\lista_publica_test.php)
 */
require __DIR__ . '/../includes/lista_publica.php';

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

$categorias = [
    ['slug' => 'light', 'nome' => 'Light'],
    ['slug' => 'hard', 'nome' => 'Hard'],
];
$p = function ($nome, $cat, $sexo, $status = 'pago', $cidade = 'Cornélio Procópio', $equipe = '') {
    return ['nome' => $nome, 'categoria' => $cat, 'sexo' => $sexo, 'status' => $status, 'cidade' => $cidade, 'equipe' => $equipe];
};
$inscritos = [
    $p('Zé Carlos', 'light', 'M'),
    $p('Ana Souza', 'light', 'F', 'pago', 'Bandeirantes', 'Pedal Forte'),
    $p('Álvaro Lima', 'light', 'M'),
    $p('bruno dias', 'light', 'M'),
    $p('Pendente Silva', 'light', 'M', 'pendente'),
    $p('Cancelada Souza', 'hard', 'F', 'cancelado'),
    $p('Outro Evento', 'kids', 'M'),
];
$g = lista_grupos($categorias, $inscritos);

confere('quatro grupos, na ordem das categorias, Masc antes de Fem', array_column($g, 'titulo'), ['Light Masc', 'Light Fem', 'Hard Masc', 'Hard Fem']);
confere('quantidades (só pagas, categoria desconhecida fora)', array_column($g, 'qtd'), [3, 1, 0, 0]);
confere('ordem alfabética sem ligar para acento e maiúscula', array_column($g[0]['pessoas'], 'nome'), ['Álvaro Lima', 'bruno dias', 'Zé Carlos']);
confere('só nome, cidade e equipe', $g[1]['pessoas'][0], ['nome' => 'Ana Souza', 'cidade' => 'Bandeirantes', 'equipe' => 'Pedal Forte']);
confere('identificador do grupo', [$g[0]['id'], $g[3]['id']], ['light-m', 'hard-f']);
confere('texto para a busca (sem acento, minúsculo)', lista_texto_busca('Álvaro LIMA'), 'alvaro lima');


// Corrida: cada sexo dividido nas faixas etárias (idade no dia da prova), na mesma ordem do PDF
$cats_c = [['slug' => 'light', 'nome' => 'Light'], ['slug' => 'corrida-5km', 'nome' => 'Corrida 5km', 'modalidade' => 'corrida']];
$corredor = function ($nome, $sexo, $nasc, $status = 'pago') {
    return ['nome' => $nome, 'categoria' => 'corrida-5km', 'sexo' => $sexo, 'status' => $status, 'cidade' => 'Bandeirantes',
            'equipe' => '', 'nascimento' => $nasc];
};
$gc = lista_grupos($cats_c, [
    $corredor('Caio', 'M', '2010-01-01'),
    $corredor('Dora', 'F', '1990-01-01'),
    $corredor('Pendente', 'M', '2010-01-01', 'pendente'),
], '2027-03-14');
confere('bike 2 grupos + corrida 10 grupos', count($gc), 12);
confere('títulos da corrida com faixa', [$gc[2]['titulo'], $gc[3]['titulo'], $gc[11]['titulo']],
    ['Corrida 5km Masc · Sub-15 a 25', 'Corrida 5km Fem · Sub-15 a 25', 'Corrida 5km Fem · 56+']);
confere('id do grupo da corrida', [$gc[2]['id'], $gc[7]['id']], ['corrida-5km-sub25-m', 'corrida-5km-36-45-f']);
confere('corredor sem idade nem nascimento na página', $gc[2]['pessoas'], [['nome' => 'Caio', 'cidade' => 'Bandeirantes', 'equipe' => '']]);
confere('pendente fora da corrida', $gc[2]['qtd'], 1);
confere('Dora (37) em 36–45 Fem', array_column($gc[7]['pessoas'], 'nome'), ['Dora']);

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
