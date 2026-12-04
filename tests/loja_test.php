<?php
/**
 * Testes do catálogo, do prazo e do carrinho da loja do evento, e do esquema dos pedidos.
 * Rode com: C:\xampp\php\php -d extension=gd tests\loja_test.php
 */
require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/loja.php';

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
    'camiseta' => [
        'modelos' => [
            ['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => 130.00, 'comissao' => true],
            ['slug' => 'longa', 'nome' => 'Manga longa', 'valor' => 150.00, 'comissao' => false],
        ],
        'comissao_pct' => 10,
        'prazo_iso' => '2027-02-20',
        'tamanhos' => ['P', 'M', 'G'],
    ],
    'loja' => ['ativa' => true, 'produtos' => [
        ['slug' => 'bandana', 'nome' => 'Bandana', 'valor' => 25.50, 'foto' => 'b.jpg', 'tamanhos' => [], 'comissao' => false],
    ]],
];

// Catálogo
$cat = loja_catalogo($ev);
confere('catálogo: 3 itens', count($cat), 3);
confere('catálogo: tipos', array_column($cat, 'tipo'), ['camiseta', 'camiseta', 'produto']);
confere('catálogo: camiseta com os tamanhos do evento', $cat[0]['tamanhos'], ['P', 'M', 'G']);
confere('catálogo: bandana sem tamanhos', $cat[2]['tamanhos'], []);
confere('catálogo: chaves', array_keys($cat[2]), ['tipo', 'slug', 'nome', 'valor', 'foto', 'tabela', 'tamanhos', 'comissao']);
confere('catálogo: sem bloco loja', count(loja_catalogo(['camiseta' => $ev['camiseta']])), 2);

// Aberta / motivo
confere('aberta: no último dia', loja_aberta($ev, '2027-02-20'), true);
confere('aberta: depois do prazo', loja_aberta($ev, '2027-02-21'), false);
$sem_prazo = $ev; $sem_prazo['camiseta']['prazo_iso'] = '';
confere('aberta: sem prazo', loja_aberta($sem_prazo, '2027-01-01'), false);
$desl = $ev; $desl['loja']['ativa'] = false;
confere('aberta: desligada', loja_aberta($desl, '2027-01-01'), false);
confere('aberta: sem bloco loja', loja_aberta(['camiseta' => $ev['camiseta']], '2027-01-01'), false);
confere('motivo: aberta', loja_motivo_fechada($ev, '2027-02-20', true), null);
confere('motivo: desligada', is_string(loja_motivo_fechada($desl, '2027-01-01', true)), true);
confere('motivo: sem prazo', is_string(loja_motivo_fechada($sem_prazo, '2027-01-01', true)), true);
confere('motivo: prazo passou', loja_motivo_fechada($ev, '2027-02-21', true), 'As vendas da loja terminaram em 20/02');
confere('motivo: sem Sicoob', loja_motivo_fechada($ev, '2027-02-20', false), 'Pagamento online indisponível no momento');

// Carrinho
$pct = 10.0;
$r = loja_carrinho([['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 1, 'valor' => 1.0]], $cat, $pct);
confere('carrinho: sem erro', $r['erro'], null);
confere('carrinho: preço do catálogo', $r['total'], 130.0);
confere('carrinho: comissão 10% de 130', $r['comissao'], 13.0);
confere('carrinho: item', $r['itens'][0], ['tipo' => 'camiseta', 'slug' => 'curta', 'nome' => 'Manga curta', 'tamanho' => 'M', 'qtd' => 1, 'valor_unit' => 130.0, 'comissao_unit' => 13.0]);
$r = loja_carrinho([['tipo' => 'camiseta', 'slug' => 'longa', 'tamanho' => 'G', 'qtd' => 2]], $cat, $pct);
confere('carrinho: modelo sem comissão', [$r['total'], $r['comissao']], [300.0, 0.0]);
$r = loja_carrinho([['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 1]], $cat, $pct);
confere('carrinho: produto sem tamanho', [$r['erro'], $r['total']], [null, 25.5]);
$r = loja_carrinho([
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 1],
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 2],
], $cat, $pct);
confere('carrinho: linhas iguais somam', [count($r['itens']), $r['itens'][0]['qtd'], $r['total'], $r['comissao']], [1, 3, 390.0, 39.0]);
$r = loja_carrinho([
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 1],
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'G', 'qtd' => 1],
], $cat, $pct);
confere('carrinho: tamanhos diferentes ficam separados', count($r['itens']), 2);

$invalidos = [
    'slug inexistente'         => [['tipo' => 'produto', 'slug' => 'nada', 'tamanho' => '', 'qtd' => 1]],
    'tipo trocado'             => [['tipo' => 'produto', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 1]],
    'tamanho fora da lista'    => [['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'XG', 'qtd' => 1]],
    'camiseta sem tamanho'     => [['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => '', 'qtd' => 1]],
    'tamanho em produto único' => [['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => 'M', 'qtd' => 1]],
    'qtd 0'                    => [['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 0]],
    'qtd negativa'             => [['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => -1]],
    'qtd 11'                   => [['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 11]],
    'carrinho vazio'           => [],
    '21 unidades'              => [
        ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 10],
        ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 10],
        ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'P', 'qtd' => 1],
    ],
    'soma da mesma linha > 10' => [
        ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 6],
        ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 6],
    ],
];
foreach ($invalidos as $nome => $linhas) {
    $r = loja_carrinho($linhas, $cat, $pct);
    confere("carrinho recusa: $nome", is_string($r['erro']) && $r['erro'] !== '', true);
}
$r = loja_carrinho([
    ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 10],
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 10],
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'P', 'qtd' => 0],
], $cat, $pct);
confere('carrinho recusa: qtd 0 numa linha extra', is_string($r['erro']), true);
$r = loja_carrinho([
    ['tipo' => 'produto', 'slug' => 'bandana', 'tamanho' => '', 'qtd' => 10],
    ['tipo' => 'camiseta', 'slug' => 'curta', 'tamanho' => 'M', 'qtd' => 10],
], $cat, $pct);
confere('carrinho: exatamente 20 unidades', $r['erro'], null);

// Código
$ok = true;
for ($i = 0; $i < 200; $i++) {
    $ok = $ok && preg_match('/^L[A-HJ-NP-Z2-9]{7}$/', loja_codigo()) === 1;
}
confere('código: formato', $ok, true);

// Esquema
$pdo = db();
$pdo->exec("SET collation_connection = 'utf8mb4_unicode_ci'");
confere('esquema: tabela pedidos', (bool) $pdo->query("SHOW TABLES LIKE 'pedidos'")->fetch(), true);
confere('esquema: tabela pedido_itens', (bool) $pdo->query("SHOW TABLES LIKE 'pedido_itens'")->fetch(), true);
$cols = array_column($pdo->query("SHOW COLUMNS FROM pedidos")->fetchAll(), 'Field');
confere('esquema: colunas de pedidos', array_diff(['id','codigo','nome','cpf','email','whatsapp','inscricao_id','valor_total','valor_comissao','status','expira_em','pago_em','pagamento_txid','pagamento_forma','pagamento_alerta','email_pago_em','email_pago_erro','ip','criado_em','atualizado_em'], $cols), []);
$cols = array_column($pdo->query("SHOW COLUMNS FROM pedido_itens")->fetchAll(), 'Field');
confere('esquema: colunas de pedido_itens', array_diff(['id','pedido_id','tipo','slug','nome','tamanho','qtd','valor_unit','comissao_unit'], $cols), []);
$padrao = (require __DIR__ . '/../config/evento.php')['loja'] ?? null;
confere('config: bloco loja padrão', $padrao, ['ativa' => false, 'produtos' => []]);

echo $falhas === 0 ? "Tudo certo\n" : "$falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
