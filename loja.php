<?php
session_start();
require_once __DIR__ . '/includes/funcoes.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/cupons.php';
require_once __DIR__ . '/includes/camisetas.php';
require_once __DIR__ . '/includes/loja_envios.php';
require_once __DIR__ . '/includes/pedidos.php';
require_once __DIR__ . '/includes/email_pagamento.php';

$ev         = evento();
$cfg_sicoob = sicoob_config();
$motivo     = loja_motivo_fechada($ev, date('Y-m-d'), $cfg_sicoob !== null); // null = aberta
$catalogo   = loja_catalogo($ev);
$cam        = $ev['camiseta'];

$erros = [];
$old   = ['nome' => '', 'cpf' => '', 'email' => '', 'whatsapp' => ''];
$qtds  = []; // quantidades digitadas, por "tipo|slug|tamanho" (para refazer a tela depois de um erro)

/* Processamento do pedido (preço, comissão e tamanhos são sempre refeitos pelo servidor, a partir do catálogo) */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($old) as $campo) {
        $old[$campo] = post_txt($campo);
    }
    $linhas = [];
    foreach (is_array($_POST['linhas'] ?? null) ? $_POST['linhas'] : [] as $l) {
        if (!is_array($l)) {
            continue;
        }
        $l = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $l);
        $qtd = $l['qtd'] ?? '';
        $linha = ['tipo' => $l['tipo'] ?? '', 'slug' => $l['slug'] ?? '', 'tamanho' => $l['tamanho'] ?? '', 'qtd' => $qtd];
        $qtds[$linha['tipo'] . '|' . $linha['slug'] . '|' . $linha['tamanho']] = $qtd;
        if ($qtd !== '' && $qtd !== '0') { // campos em branco ou zero são tamanhos que a pessoa não quis
            $linhas[] = $linha;
        }
    }

    if ($motivo !== null) {
        $erros[] = $motivo . '.';
    } elseif (!csrf_valido(post_txt('csrf'))) {
        $erros[] = 'Sua sessão expirou. Recarregue a página e envie o pedido novamente.';
    } else {
        try {
            $pdo = db();
            $r = pedido_criar($pdo, $old + ['site' => post_txt('site')], $linhas, $ev, ip_visitante());
            if (isset($r['erro'])) {
                $erros[] = $r['erro'];
            } else {
                unset($_SESSION['csrf']);
                // Fora da transação: o Sicoob e o e-mail podem levar alguns segundos. Falhas só ficam registradas;
                // o pedido está gravado e a página dele oferece "Tentar de novo".
                try {
                    if ($cfg_sicoob) {
                        pedido_gerar_pix($pdo, $cfg_sicoob, (int) $r['id']);
                    }
                    email_pedido_instrucoes_enviar($pdo, (int) $r['id'], email_site_base($_SERVER), email_config());
                } catch (Throwable $e) {
                    error_log('Pedal Solidário – pós-pedido (Pix/e-mail): ' . $e->getMessage());
                }
                header('Location: pedido.php?c=' . $r['codigo'] . '&pagar=1', true, 303);
                exit;
            }
        } catch (Throwable $e) {
            error_log('Pedal Solidário – erro no pedido da loja: ' . $e->getMessage());
            $erros[] = 'Não foi possível registrar o pedido agora. Tente de novo em instantes.';
        }
    }
}

/** Foto de um item: a enviada pelo painel, ou (camiseta) a arte padrão. */
function loja_foto(array $c, ?string $padrao): ?string
{
    $f = (string) $c['foto'];
    if ($f !== '' && ($c['tipo'] === 'camiseta' ? camiseta_imagem_valida($f, __DIR__) : loja_imagem_valida($f, __DIR__))) {
        return $f;
    }
    return $c['tipo'] === 'camiseta' ? $padrao : null;
}

$cam_arte   = imagem_opcional((string) ($cam['arte'] ?? ''));
$cam_tabela = imagem_opcional((string) ($cam['tabela'] ?? ''));
$aberta = $motivo === null;
if ($aberta) {
    $scripts_extra = ['assets/js/loja.js'];
}

$pagina = 'loja';
$titulo = 'Loja';
$descricao = 'Loja do ' . $ev['nome'] . ': camisetas e outros itens oficiais, com pagamento por Pix.';
require __DIR__ . '/includes/header.php';
$indice = 0;
?>

<div class="pagina-topo">
    <div class="wrap">
        <h1>Loja</h1>
        <p>Camisetas e itens oficiais do <?= e($ev['nome']) ?>. Qualquer pessoa pode comprar, mesmo sem se inscrever. Pagamento por Pix.</p>
    </div>
</div>

<section class="secao">
    <div class="wrap">
        <?php if (!$aberta && !$erros): ?>
            <p class="aviso aviso--erro"><strong><?= e($motivo) ?>.</strong></p>
            <p><a class="btn btn--azul" href="./">Voltar ao início</a></p>
        <?php elseif (!$aberta): ?>
            <div class="aviso aviso--erro"><strong>Não foi possível enviar o pedido.</strong>
                <ul><?php foreach ($erros as $erro): ?><li><?= e($erro) ?></li><?php endforeach; ?></ul>
            </div>
            <p><a class="btn btn--azul" href="./">Voltar ao início</a></p>
        <?php else: ?>
            <?php if ($erros): ?>
                <div class="aviso aviso--erro" role="alert"><strong>Não foi possível enviar o pedido.</strong>
                    <ul><?php foreach ($erros as $erro): ?><li><?= e($erro) ?></li><?php endforeach; ?></ul>
                </div>
            <?php endif; ?>

            <p class="dica">Compras até <strong><?= e(data_br((string) $cam['prazo_iso'])) ?></strong>. Informe a quantidade de cada tamanho que você quer e deixe em branco o resto.</p>

            <form id="form-loja" class="form inscricao loja" method="post" action="loja.php" novalidate>
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">

                <fieldset>
                    <legend>Escolha os itens</legend>
                    <div class="loja-produtos">
                        <?php foreach ($catalogo as $c): ?>
                            <?php
                            $foto   = loja_foto($c, $cam_arte);
                            $tabela = $c['tipo'] === 'camiseta' && $c['tabela'] !== '' && camiseta_imagem_valida($c['tabela'], __DIR__) ? $c['tabela'] : ($c['tipo'] === 'camiseta' ? $cam_tabela : null);
                            $tams   = $c['tamanhos'] === [] ? [''] : $c['tamanhos'];
                            ?>
                            <div class="loja-card">
                                <span class="loja-card__foto">
                                    <?php if ($foto): ?>
                                        <img src="<?= e($foto) ?>" alt="<?= e($c['nome']) ?>" loading="lazy">
                                    <?php else: ?>
                                        <span class="camiseta__vazio">Foto em breve</span>
                                    <?php endif; ?>
                                </span>
                                <strong class="loja-card__nome"><?= e($c['nome']) ?></strong>
                                <strong class="camiseta-card__preco"><?= e(moeda((float) $c['valor'])) ?></strong>
                                <div class="camiseta-card__links">
                                    <?php if ($foto): ?>
                                        <button type="button" class="link-botao" data-ampliar="<?= e($foto) ?>" data-titulo="<?= e($c['nome']) ?>">Ampliar foto</button>
                                    <?php endif; ?>
                                    <?php if ($tabela): ?>
                                        <button type="button" class="link-botao" data-ampliar="<?= e($tabela) ?>" data-titulo="<?= e('Tabela de medidas – ' . $c['nome']) ?>">Tabela de medidas</button>
                                    <?php endif; ?>
                                </div>
                                <div class="loja-tams<?= $c['tamanhos'] === [] ? ' loja-tams--unico' : '' ?>">
                                    <?php foreach ($tams as $t): ?>
                                        <?php $chave = $c['tipo'] . '|' . $c['slug'] . '|' . $t; ?>
                                        <label class="loja-tam">
                                            <span><?= $t === '' ? 'Quantidade' : e($t) ?></span>
                                            <input type="hidden" name="linhas[<?= $indice ?>][tipo]" value="<?= e($c['tipo']) ?>">
                                            <input type="hidden" name="linhas[<?= $indice ?>][slug]" value="<?= e($c['slug']) ?>">
                                            <input type="hidden" name="linhas[<?= $indice ?>][tamanho]" value="<?= e($t) ?>">
                                            <input type="number" inputmode="numeric" min="0" max="<?= LOJA_QTD_LINHA ?>" step="1" placeholder="0"
                                                   name="linhas[<?= $indice ?>][qtd]" value="<?= e($qtds[$chave] ?? '') ?>"
                                                   data-nome="<?= e($c['nome']) ?>" data-tamanho="<?= e($t) ?>" data-valor="<?= e(number_format((float) $c['valor'], 2, '.', '')) ?>"
                                                   aria-label="<?= e($c['nome'] . ($t !== '' ? ', tamanho ' . $t : '') . ': quantidade') ?>">
                                        </label>
                                        <?php $indice++; ?>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="loja-resumo" id="loja-resumo" aria-live="polite" hidden>
                        <strong>Seu pedido</strong>
                        <ul id="loja-resumo-lista"></ul>
                        <p class="loja-resumo__total">Total <b id="loja-resumo-total">R$ 0,00</b></p>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Seus dados</legend>
                    <div class="campos">
                        <div class="campo campo--cheio">
                            <label for="nome">Nome completo</label>
                            <input type="text" id="nome" name="nome" autocomplete="name" maxlength="200" value="<?= e($old['nome']) ?>" required>
                        </div>
                        <div class="campo">
                            <label for="cpf">CPF</label>
                            <input type="text" id="cpf" name="cpf" inputmode="numeric" maxlength="14" placeholder="000.000.000-00" value="<?= e($old['cpf']) ?>" required>
                        </div>
                        <div class="campo">
                            <label for="whatsapp">WhatsApp</label>
                            <input type="tel" id="whatsapp" name="whatsapp" autocomplete="tel-national" inputmode="tel" maxlength="15" placeholder="(00) 00000-0000" value="<?= e($old['whatsapp']) ?>">
                        </div>
                        <div class="campo campo--cheio">
                            <label for="email">E-mail</label>
                            <input type="email" id="email" name="email" autocomplete="email" maxlength="200" value="<?= e($old['email']) ?>" required>
                            <span class="dica">Enviamos o Pix e a confirmação para este e-mail.</span>
                        </div>
                        <div class="loja-isca" aria-hidden="true">
                            <label for="site">Não preencha este campo</label>
                            <input type="text" id="site" name="site" tabindex="-1" autocomplete="off">
                        </div>
                    </div>
                    <p class="dica">O pedido fica reservado por <?= (int) PAGAMENTO_PRAZO_HORAS ?> horas para o pagamento. Quem tem inscrição retira os itens junto com o kit; quem não tem retira no dia e local da retirada de kits, com documento e o código do pedido.</p>
                </fieldset>

                <button type="submit" class="btn btn--ouro" id="loja-enviar">Fazer o pedido e pagar com Pix</button>
            </form>

            <dialog id="modal-camiseta" class="modal" aria-labelledby="modal-camiseta-titulo">
                <button type="button" class="modal__fechar" data-fechar aria-label="Fechar">&times;</button>
                <h2 id="modal-camiseta-titulo"></h2>
                <img src="" alt="">
            </dialog>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
