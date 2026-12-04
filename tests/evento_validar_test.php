<?php
/**
 * Testes da validação dos Dados do Evento e do tratamento do mapa do Strava.
 * Rode com: php tests/evento_validar_test.php   (no XAMPP: C:\xampp\php\php tests\evento_validar_test.php)
 * Não usa o banco: parte dos valores de config/evento.php.
 */
require __DIR__ . '/../includes/evento_validar.php';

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

$atual = evento_padrao();
$atual = array_merge($atual, evento_datas($atual['data_iso']));

/** Monta um POST completo e válido a partir dos dados do evento (como o formulário do painel enviaria). */
function entrada_de(array $ev): array
{
    $mapa = function (array $r) {
        $m = $r['mapa'] ?? strava_extrair((string) ($r['mapa_embed'] ?? '')) ?? strava_extrair((string) ($r['mapa_url'] ?? ''));
        return $m ? strava_link($m) : '';
    };
    return [
        'geral' => [
            'nome' => $ev['nome'], 'organizador' => $ev['organizador'], 'data_iso' => $ev['data_iso'],
            'cidade' => $ev['cidade'], 'uf' => $ev['uf'], 'local_largada' => $ev['local_largada'],
        ],
        'inscricoes' => [
            'abertas' => '1', 'prazo_iso' => $ev['inscricoes_prazo_iso'], 'vagas' => (string) $ev['inscricoes_vagas'],
            'taxa' => (string) $ev['taxa_administracao']['percentual'], 'inicio' => '2026-12-01T12:00',
        ],
        'contato' => ['email' => $ev['contato']['email'], 'whatsapp' => '43 996759480', 'instagram' => '',
                      'grupo_whatsapp' => $ev['contato']['grupo_whatsapp'] ?? ''],
        'camiseta' => [
            'modelos' => [
                ['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => '130,00', 'comissao' => '1'],
                ['slug' => 'longa', 'nome' => 'Manga longa', 'valor' => '150,00', 'comissao' => '1'],
            ],
            'prazo_iso' => $ev['camiseta']['prazo_iso'], 'tamanhos' => $ev['camiseta']['tamanhos'],
        ],
        'categorias' => array_map(function ($c) {
            return ['slug' => $c['slug'], 'nome' => $c['nome'], 'valor' => number_format($c['valor'], 2, ',', ''), 'resumo' => $c['resumo']];
        }, $ev['categorias']),
        'premiacoes' => $ev['premiacoes'],
        'rotas' => array_map(function ($r) use ($mapa) {
            return ['nome' => $r['nome'], 'distancia' => $r['distancia'], 'altimetria' => $r['altimetria'],
                    'descricao' => $r['descricao'], 'mapa' => $mapa($r)];
        }, $ev['rotas']),
        'programacao' => $ev['programacao'],
        'faq' => $ev['faq'],
        'patrocinadores' => [['logo' => 'assets/img/patrocinadores/royal.png', 'nome' => 'Royal', 'url' => '']],
    ];
}

$valida = entrada_de($atual);
$v = function (array $entrada, array $com_inscricao = []) use ($atual) {
    return evento_validar($entrada, $atual, $com_inscricao);
};
/** Copia a entrada válida, troca um campo (caminho "secao.chave" ou "secao.i.chave") e devolve os erros. */
$erros = function (string $caminho, $valor, array $com_inscricao = []) use ($valida, $v) {
    $e = $valida;
    $ref = &$e;
    foreach (explode('.', $caminho) as $parte) {
        $ref = &$ref[$parte];
    }
    $ref = $valor;
    unset($ref);
    return $v($e, $com_inscricao)['erros'];
};

$r = $v($valida);
confere('entrada válida não tem erros', $r['erros'], []);
confere('valor com vírgula vira número', $r['dados']['categorias'][0]['valor'], 70.0);
confere('camiseta: modelos com valor em vírgula', $r['dados']['camiseta']['modelos'], [
    ['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => 130.0, 'foto' => '', 'tabela' => '', 'comissao' => true],
    ['slug' => 'longa', 'nome' => 'Manga longa', 'valor' => 150.0, 'foto' => '', 'tabela' => '', 'comissao' => true],
]);
confere('camiseta: não grava mais o valor único', array_key_exists('valor', $r['dados']['camiseta']), false);
confere('camiseta: modelo sem nome', isset($erros('camiseta.modelos.0.nome', '')['camiseta.modelos.0.nome']), true);
confere('camiseta: valor inválido', isset($erros('camiseta.modelos.1.valor', 'abc')['camiseta.modelos.1.valor']), true);
confere('camiseta: sem modelos', $erros('camiseta.modelos', [])['camiseta.modelos'] ?? null, 'Informe pelo menos um modelo de camiseta.');
$regata = $valida;
$regata['camiseta']['modelos'][] = ['slug' => '', 'nome' => 'Regata', 'valor' => '99,90'];
confere('camiseta: modelo novo ganha identificador do nome', $v($regata)['dados']['camiseta']['modelos'][2]['slug'] ?? null, 'regata');
$longos = $valida;
$longos['camiseta']['modelos'] = [
    ['slug' => '', 'nome' => 'Manga longa feminina premium', 'valor' => '170,00'],
    ['slug' => '', 'nome' => 'Manga longa feminina básica', 'valor' => '140,00'],
];
$slugs_longos = array_column($v($longos)['dados']['camiseta']['modelos'], 'slug');
confere('camiseta: nomes longos parecidos ganham identificadores diferentes', count(array_unique($slugs_longos)), 2);
confere('camiseta: identificador cabe na coluna (20)', max(array_map('strlen', $slugs_longos)) <= 20, true);

// Comissão do fornecedor: percentual da camiseta (0 a 100, com vírgula) e caixinha "gera comissão" por modelo
$sem_pct = $valida;
confere('validar: comissão padrão (sem o campo) grava 10', $v($sem_pct)['dados']['camiseta']['comissao_pct'] ?? null, 10.0);
$com_pct = $valida;
$com_pct['camiseta']['comissao_pct'] = '12,5';
confere('validar: comissão em vírgula', $v($com_pct)['dados']['camiseta']['comissao_pct'] ?? null, 12.5);
confere('validar: comissão acima de 100 dá erro', isset($erros('camiseta.comissao_pct', '150')['camiseta.comissao_pct']), true);
confere('validar: comissão inválida dá erro', isset($erros('camiseta.comissao_pct', 'abc')['camiseta.comissao_pct']), true);
$sem_caixa = $valida;
unset($sem_caixa['camiseta']['modelos'][1]['comissao']);
$desmarcada = $valida;
$desmarcada['camiseta']['modelos'][0]['comissao'] = '0';
$rm = $v($sem_caixa)['dados']['camiseta']['modelos'];
confere('validar: modelo sem caixinha não gera comissão', $rm[1]['comissao'], false);
confere('validar: caixinha desmarcada (0) não gera comissão', $v($desmarcada)['dados']['camiseta']['modelos'][0]['comissao'], false);
confere('validar: modelo novo do evento_padrao gera comissão', array_column(camiseta_modelos($atual['camiseta']), 'comissao'), [true, true]);
confere('comissão: modelo sem a chave (dados antigos) gera', camiseta_modelos(['modelos' => [['slug' => 'a', 'nome' => 'A', 'valor' => 10]]])[0]['comissao'], true);
confere('comissão: percentual padrão é 10', [camiseta_comissao_pct([]), camiseta_comissao_pct(['comissao_pct' => 7.5]), camiseta_comissao_pct(['comissao_pct' => 0])], [10.0, 7.5, 0.0]);
confere('comissão: modelo que gera', comissao_valor(['valor' => 130.0, 'comissao' => true], 10), 13.0);
confere('comissão: modelo da corrida (não gera)', comissao_valor(['valor' => 130.0, 'comissao' => false], 10), 0.0);
confere('comissão: arredonda em centavos', comissao_valor(['valor' => 99.9, 'comissao' => true], 12.5), 12.49);
$ev_com = ['comissao_pct' => 10, 'modelos' => [['slug' => 'curta', 'nome' => 'C', 'valor' => 130, 'comissao' => true], ['slug' => 'corrida', 'nome' => 'R', 'valor' => 90, 'comissao' => false]]];
confere('inscrição grava a comissão do modelo escolhido', [comissao_da_escolha($ev_com, 'curta'), comissao_da_escolha($ev_com, 'corrida'), comissao_da_escolha($ev_com, 'xyz'), comissao_da_escolha($ev_com, null)], [13.0, 0.0, 0.0, 0.0]);

// Versão salva antes dos modelos (só valor) mesclada com o padrão: valem os modelos do padrão
$mesclado = evento_mesclar(evento_padrao(), ['camiseta' => ['valor' => 130, 'prazo_iso' => '2027-02-20', 'tamanhos' => ['P', 'M']]]);
confere('camiseta: versão antiga usa os modelos do padrão', array_column(camiseta_modelos($mesclado['camiseta']), 'valor', 'slug'), ['curta' => 130.0, 'longa' => 150.0]);
confere('camiseta: formato antigo vira um modelo', camiseta_modelos(['valor' => 130]), [['slug' => 'camiseta', 'nome' => 'Camiseta', 'valor' => 130.0, 'foto' => '', 'tabela' => '', 'comissao' => true]]);

// Foto e tabela de medidas por modelo: só valem imagens enviadas pelo painel que existem no servidor
$pasta_cam = patro_raiz() . '/' . CAMISETA_ENVIOS;
$criou_pasta = !is_dir($pasta_cam) && mkdir($pasta_cam, 0777, true);
$img_teste = CAMISETA_ENVIOS . '/' . bin2hex(random_bytes(8)) . '.jpg';
file_put_contents(patro_raiz() . '/' . $img_teste, 'x');
$com_foto = $valida;
$com_foto['camiseta']['modelos'][0]['foto'] = $img_teste;
$com_foto['camiseta']['modelos'][1]['tabela'] = $img_teste;
$rf = $v($com_foto);
confere('camiseta: foto e tabela guardadas', [$rf['dados']['camiseta']['modelos'][0]['foto'], $rf['dados']['camiseta']['modelos'][1]['tabela']], [$img_teste, $img_teste]);
confere('camiseta: formulário traz a foto', evento_para_formulario($rf['dados'] + $atual)['camiseta']['modelos'][0]['foto'], $img_teste);
$sem_arquivo = $valida;
$sem_arquivo['camiseta']['modelos'][0]['foto'] = CAMISETA_ENVIOS . '/0000000000000000.jpg';
confere('camiseta: foto que sumiu do servidor dá erro', isset($v($sem_arquivo)['erros']['camiseta.modelos.0.foto']), true);
$fora = $valida;
$fora['camiseta']['modelos'][0]['tabela'] = '../config/banco.php';
confere('camiseta: caminho fora da pasta é recusado', isset($v($fora)['erros']['camiseta.modelos.0.tabela']), true);
[$ent, $err_env] = camiseta_receber_envios(['camiseta' => ['modelos' => [
    ['slug' => 'a', 'nome' => 'Ciclismo', 'valor' => '130', 'foto' => $img_teste, 'tabela' => '', 'comissao' => '1'],
    ['slug' => '', 'nome' => '', 'valor' => '', 'foto' => '', 'tabela' => ''],
    ['slug' => 'b', 'nome' => 'Corrida', 'valor' => '120'],
]]], [], patro_raiz());
confere('envio: modelo em branco sai da lista e a foto fica', [count($ent['camiseta']['modelos']), $ent['camiseta']['modelos'][0]['foto'], $err_env], [2, $img_teste, []]);
confere('envio: a caixinha de comissão atravessa', [$ent['camiseta']['modelos'][0]['comissao'], $ent['camiseta']['modelos'][1]['comissao']], ['1', '']);
unlink(patro_raiz() . '/' . $img_teste);
if ($criou_pasta) {
    rmdir($pasta_cam);
}
confere('camiseta: modelos guardados são lidos', array_column(camiseta_modelos(['modelos' => [['slug' => 'longa', 'nome' => 'Manga longa', 'valor' => 150]]]), 'valor', 'slug'), ['longa' => 150.0]);
confere('whatsapp formatado', $r['dados']['contato']['whatsapp'], '(43) 99675-9480');
confere('vagas vira inteiro', $r['dados']['inscricoes_vagas'], 300);
confere('taxa vira número', $r['dados']['taxa_administracao'], ['percentual' => 10.0]);
confere('abertas marcado = true', $r['dados']['inscricoes_abertas'], true);
confere('datas e local saem no nível de cima', [$r['dados']['data_iso'], $r['dados']['local_largada']], ['2027-03-14', 'Bosque Municipal de Cornélio Procópio']);

$sem_abertas = $valida;
unset($sem_abertas['inscricoes']['abertas']);
confere('abertas desmarcado = false', $v($sem_abertas)['dados']['inscricoes_abertas'], false);

confere('nome vazio', isset($erros('geral.nome', '  ')['geral.nome']), true);
confere('data inválida', isset($erros('geral.data_iso', '2027-02-30')['geral.data_iso']), true);
confere('UF inválida', isset($erros('geral.uf', 'XX')['geral.uf']), true);
confere('prazo depois do evento', isset($erros('inscricoes.prazo_iso', '2027-03-15')['inscricoes.prazo_iso']), true);
confere('prazo vazio = sem prazo', $erros('inscricoes.prazo_iso', ''), []);
confere('lista pública desligada por padrão', $v($valida)['dados']['lista_inscritos_publica'] ?? null, false);
$com_lista = $valida;
$com_lista['inscricoes']['lista_publica'] = '1';
confere('lista pública ligada', $v($com_lista)['dados']['lista_inscritos_publica'] ?? null, true);
confere('formulário traz a lista ligada', evento_para_formulario(array_merge($atual, ['lista_inscritos_publica' => true]))['inscricoes']['lista_publica'] ?? null, '1');
confere('formulário sem a lista', isset(evento_para_formulario(array_merge($atual, ['lista_inscritos_publica' => false]))['inscricoes']['lista_publica']), false);
confere('início guardado', $v($valida)['dados']['inscricoes_inicio'], '2026-12-01T12:00');
confere('início vazio = sem início programado', $erros('inscricoes.inicio', ''), []);
confere('início inválido', isset($erros('inscricoes.inicio', '2026-13-01T12:00')['inscricoes.inicio']), true);
confere('início sem hora', isset($erros('inscricoes.inicio', '2026-12-01')['inscricoes.inicio']), true);
confere('início depois do último dia', isset($erros('inscricoes.inicio', '2027-03-13T08:00')['inscricoes.inicio']), true);
confere('formulário traz o início', evento_para_formulario(array_merge($atual, ['inscricoes_inicio' => '2026-12-01T12:00']))['inscricoes']['inicio'], '2026-12-01T12:00');
confere('prazo camiseta depois do evento', isset($erros('camiseta.prazo_iso', '2027-04-01')['camiseta.prazo_iso']), true);
confere('vagas vazio', isset($erros('inscricoes.vagas', '')['inscricoes.vagas']), true);
confere('vagas negativo', isset($erros('inscricoes.vagas', '-5')['inscricoes.vagas']), true);
confere('valor negativo', isset($erros('categorias.0.valor', '-1')['categorias.0.valor']), true);
confere('valor texto', isset($erros('categorias.0.valor', 'abc')['categorias.0.valor']), true);
confere('taxa acima de 100', isset($erros('inscricoes.taxa', '101')['inscricoes.taxa']), true);
confere('e-mail inválido', isset($erros('contato.email', 'fulano@')['contato.email']), true);
confere('whatsapp curto', isset($erros('contato.whatsapp', '9967')['contato.whatsapp']), true);
confere('instagram sem https', isset($erros('contato.instagram', 'instagram.com/x')['contato.instagram']), true);
confere('instagram com https', $erros('contato.instagram', 'https://instagram.com/pedal'), []);
$grupo = 'https://chat.whatsapp.com/HyYQvEQrZI3EgD4SsUKgoY?s=sw&p=a&mlu=4&ilr=4';
confere('grupo do whatsapp vem do config', $atual['contato']['grupo_whatsapp'] ?? null, $grupo);
confere('grupo do whatsapp salvo', $r['dados']['contato']['grupo_whatsapp'] ?? null, $grupo);
confere('grupo do whatsapp vazio = sem quadro', $erros('contato.grupo_whatsapp', ''), []);
confere('grupo do whatsapp de outro site', isset($erros('contato.grupo_whatsapp', 'https://exemplo.com/x')['contato.grupo_whatsapp']), true);
confere('grupo do whatsapp sem https', isset($erros('contato.grupo_whatsapp', 'chat.whatsapp.com/abc')['contato.grupo_whatsapp']), true);
confere('formulário traz o grupo', evento_para_formulario($atual)['contato']['grupo_whatsapp'] ?? null, $grupo);
confere('hora inválida', isset($erros('programacao.0.hora', '7h30')['programacao.0.hora']), true);
confere('hora 24:00 inválida', isset($erros('programacao.0.hora', '24:00')['programacao.0.hora']), true);
confere('sem categorias', isset($erros('categorias', [])['categorias']), true);
confere('sem tamanhos', isset($erros('camiseta.tamanhos', [])['camiseta.tamanhos']), true);
confere('tamanho com 5 caracteres não cabe no banco (VARCHAR 4)', isset($erros('camiseta.tamanhos', ['XXXGG'])['camiseta.tamanhos']), true);
confere('tamanho com 4 caracteres', $erros('camiseta.tamanhos', ['XXGG']), []);
confere('tamanho repetido',isset($erros('camiseta.tamanhos', ['P', 'p'])['camiseta.tamanhos']), true);
confere('pergunta sem resposta', isset($erros('faq.0.r', '')['faq.0.r']), true);

$tamanhos = $valida;
$tamanhos['camiseta']['tamanhos'] = [' gg ', 'P', ''];
confere('tamanhos em maiúsculas e sem vazios', $v($tamanhos)['dados']['camiseta']['tamanhos'], ['GG', 'P']);

$item_vazio = $valida;
$item_vazio['faq'][] = ['p' => ' ', 'r' => ''];
confere('item de lista todo em branco é descartado', count($v($item_vazio)['dados']['faq']), count($valida['faq']));

$sem_rachao = $valida;
array_shift($sem_rachao['categorias']);
confere('categoria com inscritos removida', isset($v($sem_rachao, ['rachao'])['erros']['categorias']), true);
confere('categoria sem inscritos pode sair', $v($sem_rachao, ['hard'])['erros'], []);

$nova = $valida;
$nova['categorias'][] = ['slug' => '', 'nome' => 'Gravel Ação', 'valor' => '80', 'resumo' => ''];
confere('categoria nova ganha slug', $v($nova)['dados']['categorias'][4]['slug'], 'gravel-acao');
confere('slug repetido ganha sufixo', slug_de('Hard', ['hard']), 'hard-2');
confere('slug com sufixo ocupado', slug_de('Hard', ['hard', 'hard-2']), 'hard-3');
confere('slug de nome sem letras', slug_de('!!!', []), 'categoria');

$renomeada = $valida;
$renomeada['categorias'][0]['nome'] = 'Rachão Pro';
confere('slug de categoria existente não muda', $v($renomeada)['dados']['categorias'][0]['slug'], 'rachao');

$inventado = $valida;
$inventado['categorias'][3]['slug'] = 'xyz';
confere('slug inventado no POST é ignorado', $v($inventado)['dados']['categorias'][3]['slug'], 'e-bike-hard');

$duplicado = $valida;
$duplicado['categorias'][1]['slug'] = 'rachao';
confere('slug existente repetido no POST vira novo', $v($duplicado)['dados']['categorias'][1]['slug'], 'hard-2');

$embed1 = $atual['rotas'][0]['mapa_embed'];
confere('strava link', strava_extrair('https://www.strava.com/routes/3456363824372913536'), ['id' => '3456363824372913536']);
confere('strava link com barra e parâmetros', strava_extrair('strava.com/routes/123/?x=1'), ['id' => '123']);
confere('strava embed', strava_extrair($embed1), [
    'id' => '3456356447837639954', 'token' => '15S0cgPwjMxxv8HRKnFsKR5iP-Nu139ZdaQhXPnC5UI',
    'style' => 'standard', 'map_hash' => '11.95/-23.19164/-50.59554',
]);
confere('strava com script e onerror', strava_extrair('<div data-embed-type="route" data-embed-id="123" onerror="x()"></div><script>alert(1)</script>'), ['id' => '123']);
confere('strava token malicioso é descartado', strava_extrair('<div data-embed-type="route" data-embed-id="5" data-token="a&quot;><script>"></div>'), ['id' => '5']);
confere('strava de atividade (não rota) é recusado', strava_extrair('https://www.strava.com/activities/123'), null);
confere('strava lixo', strava_extrair('olá'), null);
$html = strava_html(['id' => '1', 'token' => '"><x', 'style' => 'standard']);
confere('strava html sem script', strpos($html, '<script'), false);
confere('strava html escapa', strpos($html, '"><x'), false);
confere('strava html tem o id', strpos($html, 'data-embed-id="1"') !== false, true);
confere('strava link canônico', strava_link(['id' => '9', 'token' => 't']), 'https://www.strava.com/routes/9');

confere('reabrir com o link mantém token', $r['dados']['rotas'][0]['mapa']['token'] ?? null, '15S0cgPwjMxxv8HRKnFsKR5iP-Nu139ZdaQhXPnC5UI');
confere('rota sai sem o código colado antigo', array_keys($r['dados']['rotas'][0]), ['nome', 'distancia', 'altimetria', 'descricao', 'mapa']);
confere('mapa vazio = sem mapa', $v((function ($e) { $e['rotas'][0]['mapa'] = ''; return $e; })($valida))['dados']['rotas'][0]['mapa'], null);
confere('mapa irreconhecível dá erro', isset($erros('rotas.0.mapa', 'olá')['rotas.0.mapa']), true);

$html_texto = $valida;
$html_texto['faq'][0]['r'] = '<b>oi</b>';
confere('texto com HTML fica como texto', $v($html_texto)['dados']['faq'][0]['r'], '<b>oi</b>');

$patro = $valida;
$patro['patrocinadores'] = [
    ['logo' => 'assets/img/patrocinadores/royal.png', 'nome' => 'Royal', 'url' => 'https://royal.com.br'],
    ['logo' => 'assets/img/patrocinadores/vital.jpg', 'nome' => 'Vital', 'url' => ''],
];
confere('patrocinadores: lista na ordem, link só quando há', $v($patro)['dados']['patrocinadores'], [
    ['logo' => 'assets/img/patrocinadores/royal.png', 'nome' => 'Royal', 'url' => 'https://royal.com.br'],
    ['logo' => 'assets/img/patrocinadores/vital.jpg', 'nome' => 'Vital'],
]);
confere('patrocinadores: não grava mais o formato antigo', array_key_exists('patrocinadores_info', $v($patro)['dados']), false);
foreach (['../config/banco.php', 'assets/img/patrocinadores/../../config/banco.php', 'uploads/patrocinadores/0123456789abcdef.php', 'https://x.com/a.png', ''] as $forjado) {
    confere("logo forjado recusado: $forjado", $erros('patrocinadores.0.logo', $forjado)['patrocinadores.0.logo'] ?? null, 'Envie o logo do patrocinador.');
}
confere('patrocinador sem nome', isset($erros('patrocinadores.0.nome', '')['patrocinadores.0.nome']), true);
confere('patrocinador com link inválido', isset($erros('patrocinadores.0.url', 'javascript:alert(1)')['patrocinadores.0.url']), true);

confere('site: lista salva na ordem, pula logo sumido, nome padrão',
    array_map(fn($p) => [$p['arquivo'], $p['nome']], patrocinadores_de(['patrocinadores' => [
        ['logo' => 'assets/img/patrocinadores/vital.jpg', 'nome' => 'Vital'],
        ['logo' => 'uploads/patrocinadores/ffffffffffffffff.png', 'nome' => 'Sumiu'],
        ['logo' => 'assets/img/patrocinadores/royal.png', 'nome' => ''],
    ]], patro_raiz())),
    [['assets/img/patrocinadores/vital.jpg', 'Vital'], ['assets/img/patrocinadores/royal.png', 'Patrocinador']]);
confere('site: lista vazia salva = nenhum patrocinador', patrocinadores_de(['patrocinadores' => []], patro_raiz()), []);

// Onde o valor arrecadado será usado (título, texto e fotos do carrossel)
@mkdir(patro_raiz() . '/uploads/causa', 0755, true);
$foto_teste = 'uploads/causa/' . bin2hex(random_bytes(8)) . '.jpg';
file_put_contents(patro_raiz() . '/' . $foto_teste, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
try {
    $ca = $valida;
    $ca['causa'] = ['titulo' => 'Para onde vai o dinheiro', 'texto' => 'Ações do Lions na cidade.'];
    $ca['causa_fotos'] = [['foto' => $foto_teste, 'legenda' => 'Campanha do agasalho'], ['foto' => $foto_teste, 'legenda' => '']];
    confere('causa: título, texto e fotos na ordem (legenda só quando há)', $v($ca)['dados']['causa'], [
        'titulo' => 'Para onde vai o dinheiro', 'texto' => 'Ações do Lions na cidade.',
        'fotos' => [['foto' => $foto_teste, 'legenda' => 'Campanha do agasalho'], ['foto' => $foto_teste]],
    ]);
    confere('causa: sem nada = título padrão, sem fotos', $v($valida)['dados']['causa'],
        ['titulo' => 'Onde o valor arrecadado será usado?', 'texto' => '', 'fotos' => []]);
    $ca2 = $ca;
    $ca2['causa_fotos'][1]['foto'] = 'uploads/causa/../patrocinadores/x.png';
    confere('causa: foto forjada recusada', $v($ca2)['erros']['causa_fotos.1.foto'] ?? null, 'Envie a foto.');
    $ca2 = $ca;
    $ca2['causa']['titulo'] = str_repeat('a', 121);
    confere('causa: título longo', isset($v($ca2)['erros']['causa.titulo']), true);
    $ca2 = $ca;
    $ca2['causa']['texto'] = str_repeat('a', 501);
    confere('causa: texto longo', isset($v($ca2)['erros']['causa.texto']), true);
    $ca2 = $ca;
    $ca2['causa_fotos'][0]['legenda'] = str_repeat('a', 151);
    confere('causa: legenda longa', isset($v($ca2)['erros']['causa_fotos.0.legenda']), true);
    $ca2 = $ca;
    $ca2['causa_fotos'] = array_fill(0, 13, ['foto' => $foto_teste, 'legenda' => '']);
    confere('causa: no máximo 12 fotos', $v($ca2)['erros']['causa_fotos'] ?? null, 'Use no máximo 12 fotos.');

    $form_causa = evento_para_formulario(['causa' => ['titulo' => 'T', 'texto' => 'X', 'fotos' => [['foto' => 'uploads/causa/ffffffffffffffff.jpg']]]] + $atual);
    confere('formulário: causa e fotos salvas (inclusive a que sumiu, para pedir de novo)',
        [$form_causa['causa'], $form_causa['causa_fotos']], [['titulo' => 'T', 'texto' => 'X'], [['foto' => 'uploads/causa/ffffffffffffffff.jpg', 'legenda' => '']]]);
    confere('formulário: sem nada salvo = título padrão', evento_para_formulario($atual)['causa']['titulo'], 'Onde o valor arrecadado será usado?');
} finally {
    @unlink(patro_raiz() . '/' . $foto_teste);
}
confere('site: sem lista = pasta antiga', count(patrocinadores_de(['patrocinadores_info' => []], patro_raiz())), 4);
confere('site: pasta antiga com nome e link do formato antigo',
    array_values(array_filter(patrocinadores_de(['patrocinadores_info' => ['royal.png' => ['nome' => 'Royal Ltda', 'url' => 'https://royal.com.br']]], patro_raiz()),
        fn($p) => $p['logo'] === 'assets/img/patrocinadores/royal.png'))[0]['url'] ?? null, 'https://royal.com.br');

$form = evento_para_formulario($atual);
$ida_volta = $v($form);
confere('formulário do evento atual valida sem erros', $ida_volta['erros'], []);
confere('ida e volta mantém categorias', $ida_volta['dados']['categorias'], $atual['categorias']);
confere('ida e volta mantém programação e FAQ', [$ida_volta['dados']['programacao'], $ida_volta['dados']['faq']], [$atual['programacao'], $atual['faq']]);
confere('ida e volta mantém o token do mapa', $ida_volta['dados']['rotas'][1]['mapa']['token'] ?? null, 'l13f0AIscPIsA_34ehX9L-n_FDQqmDkEVxv70Sxa3rc');
confere('formulário traz os logos da pasta antiga, com nome', array_column($form['patrocinadores'], 'logo'),
    ['assets/img/patrocinadores/Galdini.png', 'assets/img/patrocinadores/pebaaobruto.png', 'assets/img/patrocinadores/royal.png', 'assets/img/patrocinadores/vital.jpg']);
confere('formulário: nome de cada patrocinador preenchido', count(array_filter(array_column($form['patrocinadores'], 'nome'))), 4);
confere('ida e volta mantém os modelos de camiseta', $ida_volta['dados']['camiseta']['modelos'], camiseta_modelos($atual['camiseta']));
confere('ida e volta mantém a comissão', $ida_volta['dados']['camiseta']['comissao_pct'], camiseta_comissao_pct($atual['camiseta']));
confere('ida e volta mantém os patrocinadores', array_column($ida_volta['dados']['patrocinadores'], 'logo'), array_column($form['patrocinadores'], 'logo'));

// Logo cujo arquivo sumiu do servidor (ex.: mudança de hospedagem): o patrocinador continua no formulário,
// com nome e link, e o Salvar pede o logo de novo em vez de apagar o patrocinador sem aviso
$sumiu = $atual;
$sumiu['patrocinadores'] = [
    ['logo' => 'uploads/patrocinadores/ffffffffffffffff.png', 'nome' => 'Sumiu', 'url' => 'https://sumiu.com.br'],
    ['logo' => 'assets/img/patrocinadores/royal.png', 'nome' => 'Royal'],
];
$form_sumiu = evento_para_formulario($sumiu);
confere('logo sumido: patrocinador continua no formulário', $form_sumiu['patrocinadores'], [
    ['logo' => 'uploads/patrocinadores/ffffffffffffffff.png', 'nome' => 'Sumiu', 'url' => 'https://sumiu.com.br'],
    ['logo' => 'assets/img/patrocinadores/royal.png', 'nome' => 'Royal', 'url' => ''],
]);
confere('logo sumido: salvar pede o logo de novo', $v($form_sumiu)['erros']['patrocinadores.0.logo'] ?? null, 'Envie o logo do patrocinador.');
confere('taxa sem casas desnecessárias', $form['inscricoes']['taxa'], '10');
$fechado = $atual;
$fechado['inscricoes_abertas'] = false;
confere('inscrições fechadas = checkbox desmarcado', isset(evento_para_formulario($fechado)['inscricoes']['abertas']), false);


// Modalidade (bike/corrida) nas categorias e premiações
$e = $valida;
$e['categorias'][] = ['slug' => '', 'nome' => 'Corrida 5km', 'valor' => '50,00', 'resumo' => '', 'modalidade' => 'corrida'];
$r = $v($e);
confere('categoria de corrida salva', end($r['dados']['categorias'])['modalidade'], 'corrida');
confere('categoria sem modalidade enviada = bike', $r['dados']['categorias'][0]['modalidade'], 'bike');
confere('modalidade inválida na categoria', $erros('categorias.0.modalidade', 'hack')['categorias.0.modalidade'] ?? null, 'Escolha a modalidade.');
confere('modalidade inválida na premiação', $erros('premiacoes.0.modalidade', 'hack')['premiacoes.0.modalidade'] ?? null, 'Escolha a modalidade.');
$e = $valida;
$e['premiacoes'][0]['modalidade'] = 'corrida';
confere('premiação de corrida salva', $v($e)['dados']['premiacoes'][0]['modalidade'], 'corrida');
$e = $valida;
$e['categorias'][] = ['slug' => '', 'nome' => '', 'valor' => '', 'resumo' => '', 'modalidade' => 'bike'];
confere('item novo vazio com modalidade é ignorado', $v($e)['erros'], []);
confere('formulário: categoria antiga vem como bike', evento_para_formulario($atual)['categorias'][0]['modalidade'], 'bike');
confere('formulário: premiação antiga vem como bike', evento_para_formulario($atual)['premiacoes'][0]['modalidade'], 'bike');


// Vagas da corrida
confere('vagas da corrida inválidas', $erros('inscricoes.vagas_corrida', 'abc')['inscricoes.vagas_corrida'] ?? null, 'Informe o número de vagas da corrida (0 = sem limite).');
$e = $valida;
$e['inscricoes']['vagas_corrida'] = '40';
confere('vagas da corrida salvas', $v($e)['dados']['inscricoes_vagas_corrida'], 40);
confere('vagas da corrida em branco = sem limite', $v($valida)['dados']['inscricoes_vagas_corrida'], 0);
confere('formulário traz as vagas da corrida', evento_para_formulario(['inscricoes_vagas_corrida' => 25] + $atual)['inscricoes']['vagas_corrida'], '25');


// Regulamentos (texto livre no painel, até 30.000 caracteres)
confere('regulamento longo demais', $erros('regulamentos.bike', str_repeat('a', 30001))['regulamentos.bike'] ?? null, 'O regulamento passou de 30.000 caracteres.');
$e = $valida;
$e['regulamentos'] = ['bike' => "## Teste\n- item", 'corrida' => ''];
confere('regulamentos salvos', $v($e)['dados']['regulamentos'], ['bike' => "## Teste\n- item", 'corrida' => '']);
confere('formulário traz os regulamentos', evento_para_formulario(['regulamentos' => ['bike' => 'b', 'corrida' => 'c']] + $atual)['regulamentos'], ['bike' => 'b', 'corrida' => 'c']);

// Loja do evento: produtos extras (bandana etc.) e abertura
$com_loja = $valida;
$com_loja['loja'] = ['ativa' => '1', 'produtos' => [
    ['slug' => '', 'nome' => 'Bandana', 'valor' => '25,00', 'foto' => '', 'tamanhos' => ''],
]];
$r = $v($com_loja);
confere('loja: entrada válida sem erros', $r['erros'], []);
confere('loja: ativa gravada', $r['dados']['loja']['ativa'], true);
confere('loja: produto novo (slug do nome, sem tamanhos, comissão padrão true)', $r['dados']['loja']['produtos'],
    [['slug' => 'bandana', 'nome' => 'Bandana', 'valor' => 25.0, 'foto' => '', 'tamanhos' => [], 'comissao' => true]]);
confere('loja: sem a seção, fica fechada e sem produtos', $v($valida)['dados']['loja'], ['ativa' => false, 'produtos' => []]);

$e = $com_loja;
$e['loja']['produtos'][0]['tamanhos'] = ' p, m ,G ';
$e['loja']['produtos'][0]['comissao'] = '0';
$e['loja']['produtos'][0]['valor'] = '25';
$p = $v($e)['dados']['loja']['produtos'][0];
confere('loja: tamanhos separados por vírgula, em maiúsculas', $p['tamanhos'], ['P', 'M', 'G']);
confere('loja: caixinha desmarcada não gera comissão', $p['comissao'], false);

$e = $com_loja; $e['loja']['produtos'][0]['nome'] = '';
confere('loja: produto sem nome', isset($v($e)['erros']['loja.produtos.0.nome']), true);
foreach (['0', '0,00', 'abc', ''] as $valor_ruim) {
    $e = $com_loja; $e['loja']['produtos'][0]['valor'] = $valor_ruim;
    confere("loja: valor '$valor_ruim' dá erro", isset($v($e)['erros']['loja.produtos.0.valor']), true);
}
$e = $com_loja; $e['loja']['produtos'][0]['tamanhos'] = 'P, GGGGG';
confere('loja: tamanho com mais de 4 caracteres', isset($v($e)['erros']['loja.produtos.0.tamanhos']), true);
$e = $com_loja; $e['loja']['produtos'][0]['tamanhos'] = 'P, M, p';
confere('loja: tamanho repetido', isset($v($e)['erros']['loja.produtos.0.tamanhos']), true);

$e = $com_loja; $e['camiseta']['prazo_iso'] = '';
$er = $v($e)['erros'];
confere('loja: aberta sem prazo da camiseta', $er['loja.ativa'] ?? null, 'Defina o último dia para comprar camiseta para abrir a loja.');
$e = $com_loja; $e['loja']['ativa'] = '';
confere('loja: fechada não exige prazo', isset($v($e)['erros']['loja.ativa']), false);

$e = $com_loja; $e['loja']['produtos'][0]['slug'] = 'curta';
confere('loja: slug igual ao de uma camiseta é erro', isset($v($e)['erros']['loja.produtos.0.slug']), true);
$e = $com_loja; $e['loja']['produtos'][0]['nome'] = 'Curta';
confere('loja: slug gerado evita o de uma camiseta', $v($e)['dados']['loja']['produtos'][0]['slug'], 'curta-2');

$e = $com_loja;
$e['loja']['produtos'] = [
    ['slug' => '', 'nome' => 'Bandana', 'valor' => '25,00', 'foto' => '', 'tamanhos' => ''],
    ['slug' => '', 'nome' => 'Bandana', 'valor' => '30,00', 'foto' => '', 'tamanhos' => ''],
    ['slug' => 'bandana', 'nome' => 'Outra', 'valor' => '30,00', 'foto' => '', 'tamanhos' => ''],
];
$r = $v($e);
confere('loja: nomes iguais ganham slugs diferentes', array_column($r['dados']['loja']['produtos'], 'slug')[1] ?? null, 'bandana-2');
confere('loja: slug informado repetido entre produtos é erro', isset($r['erros']['loja.produtos.2.slug']), true);

$e = $com_loja; $e['loja']['produtos'][0]['foto'] = 'uploads/loja/0123456789abcdef.jpg';
confere('loja: foto que não está no servidor é erro', isset($v($e)['erros']['loja.produtos.0.foto']), true);
$e = $com_loja; $e['loja']['produtos'][] = ['slug' => '', 'nome' => '', 'valor' => '', 'foto' => '', 'tamanhos' => ''];
confere('loja: produto em branco é ignorado', $v($e)['erros'], []);

$f = evento_para_formulario(['loja' => ['ativa' => true, 'produtos' => [
    ['slug' => 'bandana', 'nome' => 'Bandana', 'valor' => 25, 'foto' => '', 'tamanhos' => ['P', 'M'], 'comissao' => false]]]] + $atual);
confere('formulário traz a loja', $f['loja'], ['ativa' => '1', 'produtos' => [
    ['slug' => 'bandana', 'nome' => 'Bandana', 'valor' => '25,00', 'foto' => '', 'tamanhos' => 'P, M', 'comissao' => '0']]]);
confere('formulário: loja ausente = sem produtos e fechada', evento_para_formulario($atual)['loja'], ['produtos' => []]);

// Recebimento das fotos dos produtos: item em branco sai da lista, sem arquivo enviado nada é recusado
[$rec, $erros_rec] = loja_receber_envios(['loja' => ['ativa' => '1', 'produtos' => [
    ['slug' => '', 'nome' => '', 'valor' => '', 'foto' => '', 'tamanhos' => ''],
    ['slug' => '', 'nome' => 'Bandana', 'valor' => '25,00', 'foto' => '', 'tamanhos' => 'P, M'],
]]], [], __DIR__ . '/..');
confere('loja envios: item em branco sai da lista', array_column($rec['loja']['produtos'], 'nome'), ['Bandana']);
confere('loja envios: sem arquivo, sem erros', $erros_rec, []);
confere('loja envios: pasta das fotos', LOJA_ENVIOS, 'uploads/loja');

echo $falhas ? "\n$falhas falha(s)\n" : "\ntodos passaram\n";
exit($falhas ? 1 : 0);
