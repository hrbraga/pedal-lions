<?php
/**
 * Testes do pedido ao fornecedor e da lista de retirada da loja (funções puras + leitura do banco).
 * Linhas de teste no banco: nome "Teste LojaRel ...", códigos TSTLR… e LLR…; apagadas no fim.
 * Rode com: C:\xampp\php\php -d extension=gd tests\loja_relatorios_test.php
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/loja.php';
require_once __DIR__ . '/../includes/loja_relatorios.php';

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

$tamanhos = ['P', 'M', 'G'];
$catalogo = [
    ['tipo' => 'camiseta', 'slug' => 'curta', 'nome' => 'Manga curta', 'tamanhos' => $tamanhos],
    ['tipo' => 'camiseta', 'slug' => 'longa', 'nome' => 'Manga longa', 'tamanhos' => $tamanhos],
    ['tipo' => 'produto', 'slug' => 'bandana', 'nome' => 'Bandana', 'tamanhos' => []],
];
$insc = [
    ['codigo' => 'AAAAAAAAA1', 'cpf' => '52998224725', 'nome' => 'Ana Souza', 'camiseta_modelo' => 'curta', 'camiseta_tamanho' => 'M'],
    ['codigo' => 'AAAAAAAAA2', 'cpf' => '39053344705', 'nome' => 'Bruno Lima', 'camiseta_modelo' => 'curta', 'camiseta_tamanho' => 'G'],
    ['codigo' => 'AAAAAAAAA3', 'cpf' => '11144477735', 'nome' => 'Carla Dias', 'camiseta_modelo' => null, 'camiseta_tamanho' => null],
];
$ped_ana = ['codigo' => 'LAAAAAA2', 'cpf' => '52998224725', 'nome' => 'Ana S.', 'itens' => [
    ['tipo' => 'camiseta', 'slug' => 'curta', 'nome' => 'Manga curta', 'tamanho' => 'M', 'qtd' => 1],
    ['tipo' => 'produto', 'slug' => 'bandana', 'nome' => 'Bandana', 'tamanho' => '', 'qtd' => 2],
]];
$ped_davi = ['codigo' => 'LBBBBBB3', 'cpf' => '86288366757', 'nome' => 'Álvaro Teixeira', 'itens' => [
    ['tipo' => 'produto', 'slug' => 'bandana', 'nome' => 'Bandana', 'tamanho' => '', 'qtd' => 1],
]];
$itens = array_merge($ped_ana['itens'], $ped_davi['itens']);

// Fornecedor
$f = loja_fornecedor($insc, $itens, $tamanhos, $catalogo);
$por = [];
foreach ($f as $l) {
    $por[$l['tipo'] . '|' . $l['slug']] = $l;
}
confere('fornecedor: curta M soma inscrição e loja', $por['camiseta|curta']['tamanhos']['M'] ?? null, 2);
confere('fornecedor: curta G', $por['camiseta|curta']['tamanhos']['G'] ?? null, 1);
confere('fornecedor: curta total', $por['camiseta|curta']['total'], 3);
confere('fornecedor: bandana único', $por['produto|bandana']['tamanhos'][''] ?? null, 3);
confere('fornecedor: bandana total', $por['produto|bandana']['total'], 3);
confere('fornecedor: nome do modelo', $por['camiseta|curta']['nome'], 'Manga curta');
confere('fornecedor: modelo sem pedido não aparece', isset($por['camiseta|longa']), false);
confere('fornecedor: ordem do catálogo', array_column($f, 'slug'), ['curta', 'bandana']);
confere('fornecedor: inscrição sem camiseta ignorada', array_sum(array_column($f, 'total')), 6);
confere('fornecedor: vazio', loja_fornecedor([], [], $tamanhos, $catalogo), []);
$f2 = loja_fornecedor([['codigo' => 'X', 'cpf' => '1', 'nome' => 'Z', 'camiseta_modelo' => 'removida', 'camiseta_tamanho' => 'GG']], [], $tamanhos, $catalogo);
confere('fornecedor: modelo fora do catálogo aparece pelo slug', [$f2[0]['slug'], $f2[0]['nome'], $f2[0]['tamanhos']], ['removida', 'removida', ['GG' => 1]]);
$f3 = loja_fornecedor([['codigo' => 'X', 'cpf' => '1', 'nome' => 'Z', 'camiseta_modelo' => null, 'camiseta_tamanho' => 'M']], [], $tamanhos, $catalogo);
confere('fornecedor: inscrição antiga sem modelo', [$f3[0]['slug'], $f3[0]['nome'], $f3[0]['total']], ['', 'Camiseta', 1]);
confere('colunas de tamanho: ordem do evento e extras no fim',
    loja_fornecedor_colunas(array_merge($f, $f2), $tamanhos), ['P', 'M', 'G', 'GG', '']);
confere('colunas de tamanho: sem único quando não há', loja_fornecedor_colunas($f2, $tamanhos), ['P', 'M', 'G', 'GG']);

// Retirada
$r = loja_retirada($insc, [$ped_ana, $ped_davi], $catalogo);
confere('retirada: uma linha por CPF, só quem tem o que retirar', count($r), 3);
confere('retirada: ordenada por nome (acento)', array_column($r, 'nome'), ['Álvaro Teixeira', 'Ana Souza', 'Bruno Lima']);
$ana = $r[1];
confere('retirada: Ana com inscrição e pedido', [$ana['inscricao'], $ana['camiseta'], $ana['itens'], $ana['pedidos']],
    ['AAAAAAAAA1', 'Manga curta (M)', '1× Manga curta (M); 2× Bandana (Único)', 'LAAAAAA2']);
confere('retirada: comprador sem inscrição', [$r[0]['cpf'], $r[0]['inscricao'], $r[0]['camiseta'], $r[0]['itens'], $r[0]['pedidos']],
    ['86288366757', '', '', '1× Bandana (Único)', 'LBBBBBB3']);
confere('retirada: inscrito com camiseta e sem pedido', [$r[2]['camiseta'], $r[2]['itens'], $r[2]['pedidos']], ['Manga curta (G)', '', '']);
confere('retirada: inscrito sem camiseta e sem pedido fica fora', in_array('Carla Dias', array_column($r, 'nome'), true), false);
$r2 = loja_retirada([], [$ped_ana, ['codigo' => 'LCCCCCC4', 'cpf' => '529.982.247-25', 'nome' => 'Ana', 'itens' => [
    ['tipo' => 'produto', 'slug' => 'bandana', 'nome' => 'Bandana', 'tamanho' => '', 'qtd' => 3]]]], $catalogo);
confere('retirada: dois pedidos do mesmo CPF viram uma linha', count($r2), 1);
confere('retirada: itens somados', $r2[0]['itens'], '1× Manga curta (M); 5× Bandana (Único)');
confere('retirada: códigos dos pedidos', $r2[0]['pedidos'], 'LAAAAAA2, LCCCCCC4');
confere('retirada: vazia', loja_retirada([], [], $catalogo), []);

// Banco
$pdo = db();
$pdo->exec("SET collation_connection = 'utf8mb4_unicode_ci'");
function limpar(): void
{
    global $pdo;
    $pdo->exec("DELETE i FROM pedido_itens i JOIN pedidos p ON p.id = i.pedido_id WHERE p.nome LIKE 'Teste LojaRel%'");
    $pdo->exec("DELETE FROM pedidos WHERE nome LIKE 'Teste LojaRel%'");
    $pdo->exec("DELETE FROM inscricoes WHERE nome LIKE 'Teste LojaRel%'");
}
function encerrar(): void
{
    static $feito = false;
    if ($feito) {
        return;
    }
    $feito = true;
    try {
        limpar();
    } catch (Throwable $e) {
        try {
            global $pdo;
            $pdo = db();
            limpar();
        } catch (Throwable $e2) {
            echo "(limpeza do banco falhou: " . $e2->getMessage() . ")\n";
        }
    }
}
register_shutdown_function('encerrar');

try {
    limpar();
    $antes = loja_pendentes($pdo);
    $ins = $pdo->prepare("INSERT INTO inscricoes (codigo, nome, cpf, nascimento, sexo, email, telefone, cidade, uf, categoria,
            emerg_nome, emerg_tel, valor_inscricao, valor_total, status, pago_em, camiseta_modelo, camiseta_tamanho)
        VALUES (:c, :n, :cpf, '1990-01-01', 'F', 't@t.test', '43999999999', 'Cornélio', 'PR', 'light', 'Contato', '43988888888', 85.00, 85.00, :s, :pg, 'curta', 'M')");
    $ins->execute([':c' => 'TSTLR00001', ':n' => 'Teste LojaRel Paga', ':cpf' => '52998224725', ':s' => 'pago', ':pg' => date('Y-m-d H:i:s')]);
    $ins->execute([':c' => 'TSTLR00002', ':n' => 'Teste LojaRel Pendente', ':cpf' => '39053344705', ':s' => 'pendente', ':pg' => null]);
    $pd = $pdo->prepare("INSERT INTO pedidos (codigo, nome, cpf, email, valor_total, status, pago_em) VALUES (:c, :n, :cpf, 'p@t.test', 50.00, :s, :pg)");
    $it = $pdo->prepare("INSERT INTO pedido_itens (pedido_id, tipo, slug, nome, tamanho, qtd, valor_unit) VALUES (:p, 'produto', 'bandana', 'Bandana', '', 2, 25.00)");
    foreach ([['LLR00001', 'Teste LojaRel Pago', 'pago'], ['LLR00002', 'Teste LojaRel Pendente', 'pendente'], ['LLR00003', 'Teste LojaRel Cancelado', 'cancelado']] as [$c, $n, $s]) {
        $pd->execute([':c' => $c, ':n' => $n, ':cpf' => '86288366757', ':s' => $s, ':pg' => $s === 'pago' ? date('Y-m-d H:i:s') : null]);
        $it->execute([':p' => (int) $pdo->lastInsertId()]);
    }
    confere('banco: pendentes conta só pendente', loja_pendentes($pdo) - $antes, 1);
    $pagas = array_values(array_filter(loja_inscricoes_pagas($pdo), fn($i) => str_starts_with($i['nome'], 'Teste LojaRel')));
    confere('banco: inscrições pagas', array_column($pagas, 'codigo'), ['TSTLR00001']);
    confere('banco: inscrição traz modelo e tamanho', [$pagas[0]['camiseta_modelo'], $pagas[0]['camiseta_tamanho']], ['curta', 'M']);
    $peds = array_values(array_filter(loja_pedidos_pagos($pdo), fn($p) => str_starts_with($p['nome'], 'Teste LojaRel')));
    confere('banco: pedidos pagos', array_column($peds, 'codigo'), ['LLR00001']);
    confere('banco: pedido traz itens', [count($peds[0]['itens']), $peds[0]['itens'][0]['slug'], $peds[0]['itens'][0]['qtd']], [1, 'bandana', 2]);
} finally {
    encerrar();
}

echo $falhas === 0 ? "\nTudo certo\n" : "\n$falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
