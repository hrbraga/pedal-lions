<?php
$pagina = 'inicio';
require_once __DIR__ . '/includes/inscricoes.php';
$fechamento = inscricoes_fechamento(); // null = abertas
require __DIR__ . '/includes/header.php';

$banner = imagem_opcional('banner.jpg'); // Se existir assets/img/banner.jpg, ele vira o fundo do topo.
?>

<section class="hero<?= $banner ? ' hero--imagem' : '' ?>"<?= $banner ? ' style="background-image:url(\'' . e($banner) . '\')"' : '' ?>>
    <div class="wrap hero__conteudo">
        <?php if ($logo): ?>
            <img class="hero__logo" src="<?= e($logo) ?>" alt="Lions Clube" width="321" height="303">
        <?php endif; ?>
        <p class="hero__org"><?= e($ev['organizador']) ?> apresenta</p>
        <h1>Bike & Run <span>Solidário</span></h1>
        <p class="hero__data"><?= e($ev['data_extenso']) ?> · <?= e($ev['cidade']) ?>, <?= e($ev['uf']) ?></p>

        <div class="hero__acoes">
            <?php if (!$fechamento): ?>
                <a class="btn btn--ouro" href="inscricao">Fazer minha inscrição</a>
            <?php endif; ?>
            <?php if ($fechamento === 'em_breve'): ?>
                <p class="hero__inicio"><?= e(inscricoes_texto_fechamento($fechamento)) ?></p>
            <?php endif; ?>
            <a class="btn btn--contorno" href="rotas">Ver rotas</a>
            <?php if (!empty($ev['lista_inscritos_publica'])): ?>
                <a class="btn btn--contorno" href="inscritos">Ver inscritos</a>
            <?php endif; ?>
            <a class="btn btn--contorno" href="avatar">Faça seu avatar!</a>
        </div>

        <p class="hero__contagem" data-contagem="<?= e($ev['data_iso']) ?>"></p>
    </div>

    <!-- Perfil de altimetria ilustrativo (não representa o percurso real) -->
    <div class="perfil" aria-hidden="true">
        <svg viewBox="0 0 1200 230" preserveAspectRatio="none" focusable="false">
            <defs>
                <linearGradient id="perfil-grad" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" stop-color="#F5B800" stop-opacity=".35"/>
                    <stop offset="1" stop-color="#F5B800" stop-opacity="0"/>
                </linearGradient>
            </defs>
            <path class="perfil__area" d="M0 175 C90 175 130 125 210 135 S330 62 410 95 S530 175 610 145 S730 42 830 74 S970 155 1050 115 S1150 85 1200 105 L1200 230 L0 230 Z"/>
            <path class="perfil__linha" pathLength="1" d="M0 175 C90 175 130 125 210 135 S330 62 410 95 S530 175 610 145 S730 42 830 74 S970 155 1050 115 S1150 85 1200 105"/>
            <circle class="perfil__ponto" cx="14" cy="175" r="7"/>
            <circle class="perfil__ponto" cx="1186" cy="104" r="7"/>
        </svg>
    </div>
</section>

<?php
$patrocinadores = patrocinadores();
shuffle($patrocinadores); // ordem sorteada a cada visita: ninguém fica sempre na frente (carrossel e modal)
?>
<?php if ($patrocinadores): ?>
<section class="patrocinio" aria-labelledby="patrocinio-titulo">
    <div class="wrap patrocinio__topo">
        <h2 id="patrocinio-titulo">Patrocinadores</h2>
    </div>

    <!-- Faixa de rolagem nativa: arrasta com o dedo e, com JavaScript, também anda sozinha em laço (assets/js/main.js) -->
    <div class="patrocinio__moldura">
        <div class="patrocinio__faixa" tabindex="0" role="region" aria-label="Logos dos patrocinadores">
            <ul class="patrocinio__lista">
                <?php foreach ($patrocinadores as $pat): ?>
                    <li class="patrocinio__item">
                        <?php if ($pat['url'] !== ''): ?>
                            <a href="<?= e($pat['url']) ?>" target="_blank" rel="noopener sponsored" aria-label="<?= e($pat['nome']) ?> (abre em nova aba)">
                                <img src="<?= e($pat['arquivo']) ?>" alt="<?= e($pat['nome']) ?>" loading="lazy" decoding="async">
                            </a>
                        <?php else: ?>
                            <img src="<?= e($pat['arquivo']) ?>" alt="<?= e($pat['nome']) ?>" loading="lazy" decoding="async">
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
</section>

<?php $sorteado = $patrocinadores[0]; // a lista já vem embaralhada: o primeiro é o sorteado desta visita ?>
<!-- Modal do patrocinador sorteado: abre ao entrar na página (uma vez por visita) e fecha sozinho em 5 s (assets/js/main.js) -->
<dialog id="modal-patrocinio" class="modal modal--patrocinio" aria-label="Patrocinador oficial: <?= e($sorteado['nome']) ?>">
    <button type="button" class="modal__fechar" data-fechar aria-label="Fechar">&times;</button>
    <div class="patro-modal">
        <img class="patro-modal__moldura" src="<?= e(asset('assets/img/moldura-patrocinador.jpg')) ?>" alt="" width="900" height="900">
        <div class="patro-modal__logo">
            <?php if ($sorteado['url'] !== ''): ?>
                <a href="<?= e($sorteado['url']) ?>" target="_blank" rel="noopener sponsored" aria-label="<?= e($sorteado['nome']) ?> (abre em nova aba)">
                    <img src="<?= e($sorteado['arquivo']) ?>" alt="<?= e($sorteado['nome']) ?>" decoding="async">
                </a>
            <?php else: ?>
                <img src="<?= e($sorteado['arquivo']) ?>" alt="<?= e($sorteado['nome']) ?>" decoding="async">
            <?php endif; ?>
        </div>
        <span class="patro-modal__tempo" aria-hidden="true"></span>
    </div>
    <button type="button" class="btn btn--ouro patro-modal__fechar" data-fechar>Fechar</button>
</dialog>
<?php endif; ?>

<section class="secao">
    <div class="wrap">
        <?php
        $cats_bike    = categorias_da_modalidade($ev['categorias'], 'bike');
        $cats_corrida = categorias_da_modalidade($ev['categorias'], 'corrida');
        ?>
        <?php if ($cats_bike || $cats_corrida): ?>
            <h2>Escolha sua modalidade</h2>
            <?php // a corrida vem antes do pedal; cada modalidade só aparece se tiver categoria ?>
            <?php foreach ([['Corrida 5 km', $cats_corrida], ['Pedal', $cats_bike]] as [$titulo_mod, $cats_mod]): ?>
                <?php if (!$cats_mod) continue; ?>
                <h3 class="modalidades__titulo"><?= e($titulo_mod) ?></h3>
                <ul class="modalidades">
                    <?php foreach ($cats_mod as $cat): ?>
                        <li>
                            <h3><?= e($cat['nome']) ?></h3>
                            <span class="preco"><?= e(moeda($cat['valor'])) ?></span>
                            <p><?= e($cat['resumo']) ?></p>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        <?php endif; ?>
        <p class="nota-valores">Sobre o valor da inscrição incide taxa de administração de <?= e(taxa_rotulo()) ?>, somada no pagamento. O cupom de desconto vale só para a inscrição. A camiseta é opcional e não tem taxa nem desconto.</p>
    </div>
</section>

<section class="secao secao--azul" id="premiacao">
    <div class="wrap">
        <h2>Premiação</h2>
        <p class="secao__intro">Quem cruzar a chegada entre os primeiros sobe ao pódio.</p>

        <?php
        // Separadas por modalidade; o título do grupo só aparece quando há premiações das duas
        $premios_por_mod = [];
        foreach ($ev['premiacoes'] as $p) {
            $premios_por_mod[modalidade_de($p)][] = $p;
        }
        $rotulos_premio = ['bike' => 'Pedal', 'corrida' => 'Corrida'];
        ?>
        <?php foreach ($rotulos_premio as $mod_p => $rot_p): ?>
            <?php if (empty($premios_por_mod[$mod_p])) continue; ?>
            <?php if (count($premios_por_mod) > 1): ?><h3 class="premios__grupo"><?= e($rot_p) ?></h3><?php endif; ?>
            <div class="premios">
                <?php foreach ($premios_por_mod[$mod_p] as $p): ?>
                    <div>
                        <h3><?= e($p['titulo']) ?></h3>
                        <p><?= e($p['regra']) ?></p>
                        <?php if (!empty($p['premio'])): ?>
                            <p class="premios__tipo"><?= e($p['premio']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="secao">
    <div class="wrap">
        <h2>Tudo sobre o evento</h2>
        <div class="atalhos">
            <a href="rotas"><strong>Rotas</strong><span>Distância, altimetria e mapa de cada percurso</span></a>
            <a href="programacao"><strong>Programação</strong><span>Horários de kits, largadas e premiação</span></a>
            <a href="regulamento"><strong>Regulamentos</strong><span>Regras do pedal e da corrida, segurança e termo de responsabilidade</span></a>
            <?php if (!empty($ev['contato']['grupo_whatsapp'])): ?>
                <a href="<?= e($ev['contato']['grupo_whatsapp']) ?>" target="_blank" rel="noopener"><strong>Grupo de Whatsapp</strong><span>Comunicação e informações sobre o evento</span></a>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="secao secao--papel chamada">
    <div class="wrap">
        <?php $causa = causa_de($ev, patro_raiz()); ?>
        <?php if ($causa['fotos']): ?>
            <?php $n_fotos = count($causa['fotos']); ?>
            <!-- Carrossel: rolagem nativa (arrasta com o dedo); com JavaScript ganha setas, bolinhas e troca automática (assets/js/main.js) -->
            <div class="causa" role="region" aria-roledescription="carrossel" aria-labelledby="causa-titulo" data-carrossel>
                <h2 id="causa-titulo"><?= e($causa['titulo']) ?></h2>
                <?php if ($causa['texto'] !== ''): ?>
                    <p class="causa__texto"><?= nl2br(e($causa['texto'])) ?></p>
                <?php endif; ?>
                <div class="causa__palco">
                    <div class="causa__faixa" tabindex="0" aria-label="Fotos (arraste para o lado)" data-carrossel-faixa>
                        <?php foreach ($causa['fotos'] as $k => $foto): ?>
                            <figure class="causa__slide" role="group" aria-roledescription="foto" aria-label="<?= $k + 1 ?> de <?= $n_fotos ?>">
                                <div class="causa__moldura">
                                    <img src="<?= e($foto['arquivo']) ?>" alt="<?= e($foto['legenda'] !== '' ? $foto['legenda'] : 'Ação do Lions Clube de Cornélio Procópio') ?>"
                                         <?= $k === 0 ? '' : 'loading="lazy"' ?> decoding="async">
                                </div>
                                <?php if ($foto['legenda'] !== ''): ?>
                                    <figcaption aria-hidden="true"><?= e($foto['legenda']) ?></figcaption>
                                <?php endif; ?>
                            </figure>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($n_fotos > 1): ?>
                        <button type="button" class="causa__seta causa__seta--ant" aria-label="Foto anterior" data-carrossel-ant hidden>&#8249;</button>
                        <button type="button" class="causa__seta causa__seta--prox" aria-label="Próxima foto" data-carrossel-prox hidden>&#8250;</button>
                    <?php endif; ?>
                </div>
                <?php if ($n_fotos > 1): ?>
                    <div class="causa__controles" data-carrossel-controles hidden>
                        <div class="causa__pontos">
                            <?php for ($k = 0; $k < $n_fotos; $k++): ?>
                                <button type="button" class="causa__ponto" aria-label="Foto <?= $k + 1 ?>" data-carrossel-ponto="<?= $k ?>"></button>
                            <?php endfor; ?>
                        </div>
                        <button type="button" class="causa__pausa" aria-pressed="false" data-carrossel-pausa>Pausar</button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <h2>Pedale por uma boa causa</h2>
        <p>A inscrição só é confirmada após o pagamento. Garanta a sua e chame os amigos para formar uma equipe.</p>
        <?php if (!$fechamento): ?>
            <a class="btn btn--azul" href="inscricao">Fazer minha inscrição</a>
        <?php else: ?>
            <p><strong><?= e(inscricoes_texto_fechamento($fechamento)) ?></strong></p>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
