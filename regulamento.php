<?php
$pagina = 'regulamento';
$titulo = 'Regulamentos';
$descricao = 'Regulamentos do pedal e da corrida do Bike & Run Solidário do Lions Clube de Cornélio Procópio.';
require __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/regulamento.php';

// Textos editados em Painel → Dados do Evento → Regulamentos (padrão em config/evento.php)
$secoes = ['bike' => 'REGULAMENTO BIKE', 'corrida' => 'REGULAMENTO CORRIDA'];
?>

<div class="pagina-topo">
    <div class="wrap">
        <h1>Regulamentos</h1>
        <p>Leia com atenção o regulamento da sua modalidade antes de se inscrever. Ao se inscrever, você declara que concorda com todas as regras dele.</p>
    </div>
</div>

<section class="secao">
    <div class="wrap">
        <nav class="regulamento-atalhos" aria-label="Regulamentos">
            <?php foreach ($secoes as $mod => $rotulo): ?>
                <a class="btn btn--azul btn--pequeno" href="#<?= e($mod) ?>"><?= e(MODALIDADES[$mod]) ?></a>
            <?php endforeach; ?>
        </nav>

        <?php foreach ($secoes as $mod => $rotulo): ?>
            <?php $html = regulamento_html((string) ($ev['regulamentos'][$mod] ?? ''), $ev, $mod); ?>
            <article id="<?= e($mod) ?>" class="regulamento">
                <h2 class="regulamento__titulo"><?= e($rotulo) ?></h2>
                <div class="texto">
                    <?= $html !== '' ? $html : '<p>Regulamento em breve.</p>' ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
