<?php
require_once __DIR__ . '/funcoes.php';
$ev     = evento();
$pagina = $pagina ?? '';
$titulo_pagina = !empty($titulo)
    ? $titulo . ' | ' . $ev['nome']
    : $ev['nome'] . ' · ' . $ev['organizador'];
$descricao_pagina = $descricao ?? ($ev['nome'] . ' do ' . $ev['organizador'] . '. ' . $ev['data_curta'] . ' em ' . $ev['cidade'] . '. Faça sua inscrição.');
$logo = imagem_opcional('logo.png');

// Prévia ao compartilhar o link (WhatsApp, Facebook, Instagram): endereços completos, como essas redes exigem
$base_site = site_base($_SERVER);
$url_pagina = preg_replace('#^(https?://[^/]+).*$#', '$1', $base_site) . strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');

$menu = [
    'inicio'      => ['./',              'Início'],
    // grupo: o terceiro elemento é a lista de subpáginas (vira um submenu)
    'info'        => ['', 'Informações', [
        'programacao' => ['programacao.php', 'Programação'],
        'rotas'       => ['rotas.php',       'Rotas'],
        'regulamento' => ['regulamento.php', 'Regulamentos'],
        'faq'         => ['faq.php',         'FAQ'],
    ]],
    'inscritos'   => ['inscritos.php',   'Lista de inscritos'],
    'avatar'      => ['avatar.php',      'Eu vou!'],
];
// A lista pública de inscritos só entra no menu quando liberada no painel
if (empty($ev['lista_inscritos_publica'])) {
    unset($menu['inscritos']);
}
// A loja só entra no menu enquanto está aberta (ligada e dentro do prazo)
require_once __DIR__ . '/loja.php';
require_once __DIR__ . '/sicoob.php';
if (loja_aberta($ev, date('Y-m-d')) && sicoob_config()) {
    $menu['loja'] = ['loja.php', 'Loja'];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo_pagina) ?></title>
    <meta name="description" content="<?= e($descricao_pagina) ?>">
    <?php if (!empty($noindex)): ?><meta name="robots" content="noindex"><?php endif; ?>
    <meta name="theme-color" content="#0A1E4D">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="pt_BR">
    <meta property="og:site_name" content="<?= e($ev['nome']) ?>">
    <meta property="og:title" content="<?= e($titulo_pagina) ?>">
    <meta property="og:description" content="<?= e($descricao_pagina) ?>">
    <meta property="og:url" content="<?= e($url_pagina) ?>">
    <meta property="og:image" content="<?= e($base_site . '/' . asset('assets/img/compartilhar.jpg')) ?>">
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="<?= e($ev['nome'] . ' – ' . $ev['data_extenso'] . ', ' . $ev['cidade']) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/img/favicon-32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="assets/img/favicon-16.png">
    <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset('assets/css/style.css')) ?>">
</head>
<body class="pagina-<?= e($pagina) ?>">
<a class="pular" href="#conteudo">Ir para o conteúdo</a>

<header class="topo">
    <div class="wrap topo__barra">
        <a class="marca" href="./" aria-label="<?= e($ev['nome']) ?> – página inicial">
            <?php if ($logo): ?>
                <img src="<?= e($logo) ?>" alt="Lions Clube" class="marca__logo" width="56" height="53">
            <?php endif; ?>
            <span class="marca__texto">
                <strong><?= e($ev['nome']) ?></strong>
                <small><?= e($ev['organizador']) ?></small>
            </span>
        </a>

        <button class="menu-botao" type="button" aria-expanded="false" aria-controls="menu-principal">
            <span class="menu-botao__linhas" aria-hidden="true"></span>
            <span class="sr-only">Abrir menu</span>
        </button>

        <nav id="menu-principal" class="menu" aria-label="Principal">
            <ul>
                <?php foreach ($menu as $chave => $item): ?>
                    <?php [$url, $rotulo] = $item; ?>
                    <?php if (!empty($item[2])): // grupo com submenu ?>
                        <?php $atual = isset($item[2][$pagina]); ?>
                        <li class="menu__grupo">
                            <button type="button" class="menu__grupo-botao<?= $atual ? ' atual' : '' ?>" aria-expanded="false" aria-controls="sub-<?= e($chave) ?>"><?= e($rotulo) ?></button>
                            <ul id="sub-<?= e($chave) ?>" class="menu__sub">
                                <?php foreach ($item[2] as $sub_chave => [$sub_url, $sub_rotulo]): ?>
                                    <li><a href="<?= e($sub_url) ?>"<?= $pagina === $sub_chave ? ' aria-current="page"' : '' ?>><?= e($sub_rotulo) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </li>
                        <?php continue; ?>
                    <?php endif; ?>
                    <?php $destaque = $chave === 'loja'; // a loja aparece como botão branco, ao lado do Inscreva-se ?>
                    <li<?= $destaque ? ' class="menu__cta"' : '' ?>>
                        <a<?= $destaque ? ' class="btn btn--branco btn--pequeno"' : '' ?> href="<?= e($url) ?>"<?= $pagina === $chave ? ' aria-current="page"' : '' ?>><?= e($rotulo) ?></a>
                    </li>
                <?php endforeach; ?>
                <li class="menu__cta">
                    <a class="btn btn--ouro btn--pequeno" href="inscricao.php"<?= $pagina === 'inscricao' ? ' aria-current="page"' : '' ?>>Inscreva-se</a>
                </li>
            </ul>
        </nav>
    </div>
</header>

<main id="conteudo">
