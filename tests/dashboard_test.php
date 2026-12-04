<?php
/**
 * Testes das contas do Dashboard (sem banco).
 * Rode com: php tests/dashboard_test.php   (no XAMPP: C:\xampp\php\php tests\dashboard_test.php)
 */
require __DIR__ . '/../includes/dashboard.php';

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

confere('idade no dia do evento (já fez aniversário)', dash_idade('1990-03-10', '2027-03-14'), 37);
confere('idade no dia do evento (ainda não fez)', dash_idade('1990-03-20', '2027-03-14'), 36);
foreach ([[10, 'Até 17'], [17, 'Até 17'], [18, '18–29'], [29, '18–29'], [30, '30–39'], [45, '40–49'], [59, '50–59'], [60, '60+'], [80, '60+']] as [$i, $f]) {
    confere("faixa de $i anos", dash_faixa($i), $f);
}

$cats = [['slug' => 'light', 'nome' => 'Light'], ['slug' => 'hard', 'nome' => 'Hard']];
$modelos = [['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => 130.0], ['slug' => 'longa', 'nome' => 'Manga longa', 'valor' => 150.0]];
$tamanhos = ['P', 'M', 'G'];
$i = function ($status, $cat, $sexo, $nasc, $cidade, $equipe, $modelo, $tam, $criado) {
    return ['status' => $status, 'categoria' => $cat, 'sexo' => $sexo, 'nascimento' => $nasc, 'cidade' => $cidade, 'equipe' => $equipe,
            'camiseta_modelo' => $modelo, 'camiseta_tamanho' => $tam, 'criado_em' => $criado];
};
$insc = [
    $i('pago', 'light', 'M', '1990-01-01', 'Cornélio Procópio', 'Pedal Forte', 'curta', 'M', '2026-12-01 12:05:00'),
    $i('pago', 'light', 'F', '2010-01-01', 'cornelio procopio ', 'pedal forte', null, null, '2026-12-01 13:00:00'),
    $i('pendente', 'hard', 'M', '1960-06-01', 'Bandeirantes', '', 'longa', 'G', '2026-12-02 09:00:00'),
    $i('pendente', 'light', 'M', '1985-01-01', 'Londrina', 'Trilheiros', 'longa', 'G', '2026-12-02 10:00:00'),
    $i('cancelado', 'hard', 'F', '1990-01-01', 'Londrina', 'X', 'curta', 'P', '2026-12-02 11:00:00'),
];
$r = dash_resumo($insc, $cats, $modelos, $tamanhos, '2027-03-14', 300);

confere('totais (canceladas fora)', [$r['pagas'], $r['pendentes'], $r['total']], [2, 2, 4]);
confere('vagas restantes', $r['vagas_restantes'], 296);
confere('sem limite de vagas', dash_resumo($insc, $cats, $modelos, $tamanhos, '2027-03-14', 0)['vagas_restantes'], null);
confere('camisetas', [$r['camisetas']['pagas'], $r['camisetas']['pendentes']], [1, 2]);
// Comissão do fornecedor: só das camisetas pagas, em centavos (a pendente e a cancelada não contam)
$ic = function (string $status, ?string $tam, $comissao) use ($i) {
    return ['valor_comissao' => $comissao] + $i($status, 'light', 'M', '1990-01-01', 'X', '', $tam ? 'curta' : null, $tam, '2026-12-01 10:00:00');
};
$rc = dash_resumo([$ic('pago', 'M', '13.00'), $ic('pago', 'G', '13.00'), $ic('pago', null, '0.00'), $ic('pendente', 'M', '13.00'), $ic('cancelado', 'M', '13.00')], $cats, $modelos, $tamanhos, '2027-03-14', 0);
confere('dashboard: comissão das camisetas pagas', $rc['camisetas'], ['pagas' => 2, 'pendentes' => 1, 'comissao' => 2600]);
confere('dashboard: sem a coluna, comissão zero', $r['camisetas']['comissao'], 0);
confere('por categoria, na ordem do evento', $r['categorias'], [
    ['rotulo' => 'Light', 'pagas' => 2, 'pendentes' => 1], ['rotulo' => 'Hard', 'pagas' => 0, 'pendentes' => 1]]);
confere('por gênero', $r['genero'], [
    ['rotulo' => 'Masculino', 'pagas' => 1, 'pendentes' => 2], ['rotulo' => 'Feminino', 'pagas' => 1, 'pendentes' => 0]]);
confere('por idade (todas as faixas, na ordem)', array_map(function ($l) { return $l['rotulo'] . ':' . $l['pagas'] . '/' . $l['pendentes']; }, $r['idade']),
    ['Até 17:1/0', '18–29:0/0', '30–39:1/0', '40–49:0/1', '50–59:0/0', '60+:0/1']);
confere('camisetas por modelo e tamanho (só as que têm)', $r['camisetas_modelo'], [
    ['rotulo' => 'Manga curta – M', 'pagas' => 1, 'pendentes' => 0], ['rotulo' => 'Manga longa – G', 'pagas' => 0, 'pendentes' => 2]]);
confere('cidades juntam grafias, mais inscritos primeiro', $r['cidades'], [
    ['rotulo' => 'Cornélio Procópio', 'pagas' => 2, 'pendentes' => 0],
    ['rotulo' => 'Bandeirantes', 'pagas' => 0, 'pendentes' => 1],
    ['rotulo' => 'Londrina', 'pagas' => 0, 'pendentes' => 1]]);
confere('equipes e sem equipe', [$r['equipes'], $r['sem_equipe']], [[
    ['rotulo' => 'Pedal Forte', 'pagas' => 2, 'pendentes' => 0], ['rotulo' => 'Trilheiros', 'pagas' => 0, 'pendentes' => 1]], 1]);
confere('por dia', $r['por_dia'], [['data' => '2026-12-01', 'qtd' => 2], ['data' => '2026-12-02', 'qtd' => 2]]);

// Forma de pagamento (só pagas): Pix e cartão do Mercado Pago, formas do painel, cortesias (forma ou cupom de 100%)
$f = function (string $status, ?string $metodo, ?string $forma, ?int $cupom = null, float $insc = 85.0, float $desc = 0.0, ?string $txid = null) {
    return ['status' => $status, 'pag_metodo' => $metodo, 'pagamento_forma' => $forma, 'cupom_id' => $cupom,
            'valor_inscricao' => $insc, 'valor_desconto' => $desc, 'pagamento_txid' => $txid];
};
confere('grupo: Pix Sicoob pelo site', dash_forma_grupo($f('pago', 'pix', null, null, 85.0, 0.0, 'TX1')), 'Pix Sicoob');
confere('grupo: Pix Sicoob marcado no painel', dash_forma_grupo($f('pago', null, 'pix_sicoob')), 'Pix Sicoob');
confere('grupo: Pix Sicoob marcado e ligado à cobrança', dash_forma_grupo($f('pago', 'pix', 'pix_sicoob', null, 85.0, 0.0, 'TX2')), 'Pix Sicoob');
confere('grupo: Pix pelo site', dash_forma_grupo($f('pago', 'pix', null)), 'Pix Mercado Pago');
confere('grupo: Pix Mercado Pago marcado no painel', dash_forma_grupo($f('pago', null, 'pix_mp')), 'Pix Mercado Pago');
confere('grupo: cartão pelo site', dash_forma_grupo($f('pago', 'visa', null)), 'Cartão Mercado Pago');
confere('grupo: dinheiro', dash_forma_grupo($f('pago', null, 'dinheiro')), 'Dinheiro');
confere('grupo: maquininha', dash_forma_grupo($f('pago', null, 'cartao_maquininha')), 'Cartão (maquininha)');
confere('grupo: cortesia', dash_forma_grupo($f('pago', null, 'cortesia')), 'Cortesias');
confere('grupo: cupom de 100%', dash_forma_grupo($f('pago', null, null, 7, 85.0, 85.0)), 'Cortesias');
confere('grupo: cupom de 100% com camiseta paga no Pix', dash_forma_grupo($f('pago', 'pix', null, 7, 85.0, 85.0)), 'Cortesias');
confere('grupo: cupom parcial não é cortesia', dash_forma_grupo($f('pago', 'pix', null, 7, 85.0, 20.0)), 'Pix Mercado Pago');
confere('grupo: confirmada no painel sem forma', dash_forma_grupo($f('pago', null, null)), 'Não informada');
confere('grupo: pendente não entra', dash_forma_grupo($f('pendente', 'pix', null)), null);
$rf = dash_resumo([
    $f('pago', 'pix', null), $f('pago', 'pix', null), $f('pago', null, 'pix_mp'), $f('pago', 'master', null),
    $f('pago', null, 'dinheiro'), $f('pago', null, 'cortesia'), $f('pago', null, null, 3, 85.0, 85.0),
    $f('pago', 'pix', null, null, 85.0, 0.0, 'TX1'), $f('pago', null, 'pix_sicoob'),
    $f('pendente', null, null), $f('cancelado', null, 'dinheiro'),
], $cats, $modelos, $tamanhos, '2027-03-14', 0);
confere('formas: só as que têm, mais usadas primeiro', $rf['formas'], [
    ['rotulo' => 'Pix Mercado Pago', 'pagas' => 3, 'pendentes' => 0],
    ['rotulo' => 'Cortesias', 'pagas' => 2, 'pendentes' => 0],
    ['rotulo' => 'Pix Sicoob', 'pagas' => 2, 'pendentes' => 0],
    ['rotulo' => 'Cartão Mercado Pago', 'pagas' => 1, 'pendentes' => 0],
    ['rotulo' => 'Dinheiro', 'pagas' => 1, 'pendentes' => 0]]);
confere('formas: sem pagas, vazio', dash_resumo([$f('pendente', null, null)], $cats, $modelos, $tamanhos, '2027-03-14', 0)['formas'], []);

// Mais de 10 cidades: as 10 maiores e "Outras"
$muitas = [];
for ($k = 1; $k <= 12; $k++) {
    $muitas[] = $i('pago', 'light', 'M', '1990-01-01', "Cidade $k", '', null, null, '2026-12-01 10:00:00');
}
$muitas[] = $i('pago', 'light', 'M', '1990-01-01', 'Cidade 5', '', null, null, '2026-12-01 10:00:00');
$c = dash_resumo($muitas, $cats, $modelos, $tamanhos, '2027-03-14', 0)['cidades'];
confere('top 10 + Outras', [count($c), $c[0]['rotulo'], $c[0]['pagas'], end($c)['rotulo'], end($c)['pagas']], [11, 'Cidade 5', 2, 'Outras', 2]);


// Abas Geral / Bike / Corrida: filtra as inscrições pela modalidade da categoria
$cats_m = [['slug' => 'light', 'nome' => 'Light'], ['slug' => 'corrida-5km', 'nome' => 'Corrida 5km', 'modalidade' => 'corrida']];
$ins_m = [['categoria' => 'light'], ['categoria' => 'light'], ['categoria' => 'corrida-5km'], ['categoria' => 'sumiu']];
confere('aba corrida', count(dash_filtrar($ins_m, $cats_m, 'corrida')), 1);
confere('aba bike (categoria removida conta como bike)', count(dash_filtrar($ins_m, $cats_m, 'bike')), 3);
confere('aba geral sem filtro', count(dash_filtrar($ins_m, $cats_m, 'geral')), 4);
confere('filtro reindexa', array_keys(dash_filtrar($ins_m, $cats_m, 'corrida')), [0]);

// Loja: pedidos pagos e total vendido em centavos (pendente, expirado e cancelado não contam)
$pl = function (string $status, string $total) {
    return ['status' => $status, 'valor_total' => $total];
};
confere('dashboard: loja soma só pedidos pagos', dash_loja([$pl('pago', '140.00'), $pl('pago', '35.50'), $pl('pendente', '50.00'), $pl('cancelado', '50.00'), $pl('expirado', '50.00')]),
    ['pedidos' => 2, 'total' => 17550]);
confere('dashboard: loja sem pedidos', dash_loja([]), ['pedidos' => 0, 'total' => 0]);

echo $falhas ? "\n$falhas falha(s)\n" : "\nTudo certo\n";
exit($falhas ? 1 : 0);
