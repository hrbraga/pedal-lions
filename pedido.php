<?php
require_once __DIR__ . '/includes/funcoes.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/pedidos.php';
require_once __DIR__ . '/includes/email_pagamento.php';

$ev     = evento();
$pedido = null;
$falha  = false;
$pix    = null;

$codigo = strtoupper(trim((string) ($_GET['c'] ?? '')));
try {
    $pdo    = db();
    $pedido = pedido_por_codigo($pdo, $codigo);
    $cfg_consulta = sicoob_config();
    // Pagou com a página fechada e a tarefa agendada ainda não passou? Confere no Sicoob antes de mostrar (no máximo a cada 10 s)
    if ($pedido && $cfg_consulta && in_array($pedido['status'], ['pendente', 'expirado'], true)) {
        try {
            pedido_consultar($pdo, $cfg_consulta, $pedido, email_site_base($_SERVER), email_config());
            $pedido = pedido_por_codigo($pdo, $codigo);
        } catch (Throwable $e) {
            error_log('Pedal Solidário – conferência do pagamento do pedido: ' . $e->getMessage());
        }
    }
    // Pendente com o prazo vencido e a tarefa agendada ainda não passou: mostra como encerrado (e não fica recarregando)
    if ($pedido && $pedido['status'] === 'pendente' && !empty($pedido['expira_em']) && strtotime((string) $pedido['expira_em']) <= time()) {
        pedidos_expirar($pdo);
        $pedido = pedido_por_codigo($pdo, $codigo);
    }
    if ($pedido && $pedido['status'] === 'pendente' && !empty($pedido['expira_em'])) {
        $pix = pedido_pix_atual($pdo, (int) $pedido['id']);
    }
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro ao consultar pedido: ' . $e->getMessage());
    $falha = true;
}
if (!$pedido && !$falha) {
    http_response_code(404);
}

$cfg_sicoob = sicoob_config();
$online   = $pedido && $cfg_sicoob && $pedido['status'] === 'pendente' && !empty($pedido['expira_em']);
$expirado = $pedido && $pedido['status'] === 'expirado';
$prazo_txt = $online ? date('d/m \à\s H\hi', strtotime((string) $pedido['expira_em'])) : '';
// E-mail mascarado (m*****@gmail.com), como na inscrição; CPF e WhatsApp nunca aparecem nesta página
$email_mascara = '';
if ($pedido && preg_match('/^(.)(.*)(@.+)$/u', (string) $pedido['email'], $m)) {
    $email_mascara = $m[1] . str_repeat('*', max(3, mb_strlen($m[2]))) . $m[3];
}
if ($online) {
    $scripts_extra = ['assets/js/pagamento.js'];
}

$pagina = 'loja';
$titulo = 'Pedido da loja';
$noindex = true;
require __DIR__ . '/includes/header.php';

$rotulos = ['pendente' => 'Aguardando pagamento', 'pago' => 'Pagamento confirmado', 'cancelado' => 'Cancelado', 'expirado' => 'Não pago (prazo encerrado)'];
$loja_aberta = loja_aberta($ev, date('Y-m-d'));
?>

<div class="pagina-topo">
    <div class="wrap">
        <h1><?= $pedido ? 'Pedido recebido' : 'Pedido não encontrado' ?></h1>
        <p><?= $pedido ? ($pedido['status'] === 'pago' ? 'Seu pagamento foi confirmado.'
            : ($expirado ? 'O prazo de pagamento deste pedido terminou.' : 'Falta só o pagamento para confirmar o seu pedido.'))
            : 'Confira o link ou volte para a loja.' ?></p>
    </div>
</div>

<section class="secao">
    <div class="wrap">
        <?php if ($pedido): ?>

            <?php if ($pedido['status'] === 'pago'): ?>
                <p class="aviso aviso--ok"><strong>Pagamento confirmado.</strong> Não há valor a pagar. <?= e(email_pedido_retirada($pedido)) ?></p>
            <?php elseif ($online): ?>
                <div class="aviso pag-aviso">
                    <p><strong>Seu pedido está reservado até <?= e($prazo_txt) ?>.</strong> Pague com Pix para confirmar: a confirmação sai na hora. Depois do prazo, o pedido é cancelado.</p>
                    <p><button type="button" class="btn btn--ouro btn--pequeno" data-pag-abrir>Pagar agora</button></p>
                </div>
            <?php elseif ($expirado): ?>
                <div class="aviso aviso--erro">
                    <p><strong>O prazo de pagamento terminou e o pedido foi encerrado.</strong> Se ainda quiser comprar, faça um novo pedido.</p>
                    <?php if ($loja_aberta): ?>
                        <p><a class="btn btn--azul btn--pequeno" href="loja.php">Voltar à loja</a></p>
                    <?php endif; ?>
                </div>
            <?php elseif ($pedido['status'] === 'cancelado'): ?>
                <p class="aviso aviso--erro"><strong>Pedido cancelado.</strong> Em caso de dúvida, fale com a organização.</p>
            <?php else: ?>
                <p class="aviso"><strong>Pagamento online indisponível no momento.</strong> Fale com a organização para combinar o pagamento deste pedido.</p>
            <?php endif; ?>

            <div class="recibo">
                <p class="recibo__codigo">Código do pedido <strong><?= e($pedido['codigo']) ?></strong></p>
                <dl class="recibo__dados">
                    <dt>Comprador</dt>
                    <dd><?= e($pedido['nome']) ?></dd>
                </dl>
                <ul class="pedido-itens">
                    <?php foreach ($pedido['itens'] as $i): ?>
                        <li>
                            <span><?= (int) $i['qtd'] ?> × <?= e($i['nome']) ?><?= (string) $i['tamanho'] !== '' ? ' (' . e($i['tamanho']) . ')' : '' ?></span>
                            <b><?= e(moeda((int) $i['qtd'] * (float) $i['valor_unit'])) ?></b>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <dl class="recibo__dados">
                    <dt>Total</dt>
                    <dd class="recibo__total"><?= e(moeda((float) $pedido['valor_total'])) ?></dd>
                    <dt>Situação</dt>
                    <dd><span class="selo selo--<?= e($pedido['status']) ?>"><?= e($rotulos[$pedido['status']] ?? $pedido['status']) ?></span></dd>
                </dl>
                <p class="dica"><strong>Retirada:</strong> <?= e(email_pedido_retirada($pedido)) ?> Guarde este código: ele identifica o seu pedido.</p>
            </div>

            <p><a class="btn btn--azul" href="./">Voltar ao início</a></p>

        <?php elseif ($falha): ?>
            <p class="aviso aviso--erro">Não foi possível consultar o pedido agora. Tente novamente em instantes.</p>
            <p><a class="btn btn--azul" href="./">Voltar ao início</a></p>
        <?php else: ?>
            <p class="aviso aviso--erro">Não encontramos um pedido com esse código.</p>
            <p><a class="btn btn--azul" href="loja.php">Ir para a loja</a></p>
        <?php endif; ?>
    </div>
</section>

<?php if ($online): ?>
<div class="pag-modal" id="pag-modal" hidden
     data-codigo="<?= e($pedido['codigo']) ?>"
     data-expira="<?= e(date('c', strtotime((string) $pedido['expira_em']))) ?>"
     data-status-url="pedido_status.php"
     data-pix-url="pedido_pix.php"
     data-abrir="<?= isset($_GET['pagar']) ? '1' : '0' ?>">
    <div class="pag-modal__veu" data-pag-fechar></div>
    <div class="pag-modal__caixa" role="dialog" aria-modal="true" aria-labelledby="pag-titulo">
        <div class="pag-modal__topo">
            <img src="<?= e(asset('assets/img/logo.png')) ?>" alt="" width="36" height="34">
            <div class="pag-modal__titulo">
                <strong id="pag-titulo">Pagamento do pedido</strong>
                <small>Pedido <?= e($pedido['codigo']) ?> · <?= e($pedido['nome']) ?></small>
            </div>
            <button type="button" class="pag-modal__fechar" data-pag-fechar aria-label="Fechar">×</button>
        </div>

        <div class="pag-modal__corpo" data-pag-etapa="pagar">
            <div class="pag-resumo"><span>Total a pagar</span><b><?= e(moeda((float) $pedido['valor_total'])) ?></b></div>
            <div class="pag-painel" id="pag-painel-pix">
                <h2 class="pag-painel__titulo">Pague com Pix</h2>
                <div data-pag-pix<?= $pix ? '' : ' hidden' ?>>
                    <img class="pag-qr" alt="QR-Code do Pix" width="200" height="200"
                         src="<?= $pix ? 'data:image/png;base64,' . e((string) $pix['qr_base64']) : '' ?>">
                    <p class="pag-prazo">Pague até <b><?= e($prazo_txt) ?></b> · <span data-pag-contagem></span></p>
                    <div class="pag-copia">
                        <input type="text" readonly aria-label="Pix copia e cola" value="<?= e((string) ($pix['copia_cola'] ?? '')) ?>">
                        <button type="button" class="btn btn--ouro" data-pag-copiar>Copiar</button>
                    </div>
                    <ol class="pag-passos">
                        <li>Abra o app do seu banco e escolha Pix.</li>
                        <li>Leia o QR-Code ou cole o código.</li>
                        <li>Pronto: esta tela confirma sozinha.</li>
                    </ol>
                    <p class="pag-esperando"><span class="pag-pulso" aria-hidden="true"></span>Aguardando o pagamento…</p>
                </div>
                <div class="pag-falha" data-pag-sem-pix<?= $pix ? ' hidden' : '' ?>>
                    <p>Não foi possível gerar o Pix agora.</p>
                    <button type="button" class="btn btn--azul" data-pag-tentar>Tentar de novo</button>
                    <p class="pag-nota">Seu pedido continua reservado até <?= e($prazo_txt) ?>.</p>
                </div>
            </div>
        </div>

        <div class="pag-ok" data-pag-etapa="ok" hidden>
            <div class="pag-ok__circ" aria-hidden="true"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7"/></svg></div>
            <h2>Pagamento confirmado!</h2>
            <p>Seu pedido no <b><?= e($ev['nome']) ?></b> está confirmado.</p>
            <span class="pag-ok__codigo"><?= e($pedido['codigo']) ?></span>
            <p>Enviamos a confirmação para <b><?= e($email_mascara) ?></b>.</p>
            <p><?= e(email_pedido_retirada($pedido)) ?></p>
            <button type="button" class="pag-link" data-pag-recarregar>Fechar</button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
