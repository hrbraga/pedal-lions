<?php
/**
 * Testes da modalidade (bike/corrida) das categorias e premiações (sem banco).
 * Rode com: php tests/modalidade_test.php   (no XAMPP: C:\xampp\php\php tests\modalidade_test.php)
 */
require __DIR__ . '/../includes/funcoes.php';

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

confere('sem modalidade = bike', modalidade_de([]), 'bike');
confere('corrida', modalidade_de(['modalidade' => 'corrida']), 'corrida');
confere('valor desconhecido = bike', modalidade_de(['modalidade' => 'xyz']), 'bike');

$cats = [['slug' => 'light', 'nome' => 'Light'], ['slug' => 'corrida-5km', 'nome' => 'Corrida 5km', 'modalidade' => 'corrida']];
confere('slugs da corrida', slugs_corrida($cats), ['corrida-5km']);
confere('categoria removida = bike', modalidade_da_categoria('sumiu', $cats), 'bike');
confere('categoria de corrida', modalidade_da_categoria('corrida-5km', $cats), 'corrida');
confere('categorias da bike', array_column(categorias_da_modalidade($cats, 'bike'), 'slug'), ['light']);
confere('categorias da corrida reindexadas', array_keys(categorias_da_modalidade($cats, 'corrida')), [0]);
confere('modalidades', MODALIDADES, ['bike' => 'Bike', 'corrida' => 'Corrida']);

echo $falhas ? "\n$falhas falha(s)\n" : "\ntodos passaram\n";
exit($falhas ? 1 : 0);
