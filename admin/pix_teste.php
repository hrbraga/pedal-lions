<?php
/**
 * Pix de teste (só acesso total): gera no Sicoob uma cobrança de R$ 0,01 que vale 10 minutos, para conferir que a
 * integração funciona e que o dinheiro cai na conta. Fica em cobrancas com origem 'pedido' e ref_id 0: nenhuma
 * inscrição é tocada (a página, o cron e o painel só olham para cobranças de origem 'inscricao').
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/pagamento.php';
admin_exigir();

$acesso = admin_acesso();
if (!$acesso['total'] || $acesso['trocar']) {
    flash('erro', 'Só administradores com acesso total podem gerar o Pix de teste.');
    header('Location: ' . admin_inicio());
    exit;
}

$cfg  = sicoob_config();
$erro_banco = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valido(post_txt('csrf'))) {
        flash('erro', 'Sessão expirada. Tente novamente.');
        header('Location: pix_teste.php');
        exit;
    }
    try {
        if (!$cfg) {
            flash('erro', 'Pagamento online não configurado (config/sicoob.php).');
        } elseif (post_txt('acao') === 'criar') {
            $r = pagamento_pix_teste_criar(db(), $cfg, post_txt('cpf'), post_txt('nome'));
            if (is_array($r)) {
                flash('ok', 'Pix de teste gerado: pague R$ 0,01 em até 10 minutos e depois clique em "Consultar".');
            } else {
                flash('erro', 'O Pix de teste não foi gerado (' . $r . ').');
            }
        } elseif (post_txt('acao') === 'consultar') {
            $r = pagamento_pix_teste_consultar(db(), $cfg, post_txt('txid'));
            if ($r === null) {
                flash('ok', 'Consultado no Sicoob.');
            } else {
                flash('erro', 'Não consultado (' . $r . ').');
            }
        } else {
            flash('erro', 'Ação inválida.');
        }
    } catch (PDOException $e) {
        error_log('Pedal Solidário – erro no Pix de teste: ' . $e->getMessage());
        flash('erro', 'Não foi possível concluir a ação.' . (banco_debug() ? ' ' . $e->getMessage() : ''));
    }
    header('Location: pix_teste.php');
    exit;
}

$pix = null;
try {
    $pix = pagamento_pix_teste_ultimo(db());
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro ao abrir o Pix de teste: ' . $e->getMessage());
    $erro_banco = banco_debug() ? $e->getMessage() : 'Não foi possível carregar o Pix de teste.';
}

$titulo_admin = 'Pix de teste';
$menu_ativo   = 'pix_teste';
require __DIR__ . '/_topo.php';
?>

<h1>Pix de teste</h1>

<p>Gera uma cobrança Pix de <strong>R$ 0,01</strong> no Sicoob, válida por 10 minutos, para conferir que o pagamento
    online funciona e que o valor cai na conta. Não cria inscrição nem mexe em nenhuma.</p>

<?php if ($erro_banco): ?>
    <p class="adm-aviso adm-aviso--erro"><?= e($erro_banco) ?></p>
<?php endif; ?>

<?php if (!$cfg): ?>
    <p class="adm-aviso adm-aviso--erro" role="status">Pagamento online não configurado: falta o arquivo <code>config/sicoob.php</code> (veja o modelo <code>config/sicoob.exemplo.php</code>).</p>
<?php else: ?>
    <section>
        <h2>Gerar Pix de teste</h2>
        <form method="post" class="adm-form adm-form--cartao" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="acao" value="criar">
            <label for="pix-nome">Nome de quem vai pagar</label>
            <input type="text" id="pix-nome" name="nome" required minlength="3" maxlength="200">
            <label for="pix-cpf">CPF de quem vai pagar</label>
            <input type="text" id="pix-cpf" name="cpf" required inputmode="numeric" maxlength="14" placeholder="000.000.000-00">
            <button class="adm-btn" type="submit">Gerar Pix de R$ 0,01</button>
        </form>
    </section>
<?php endif; ?>

<?php if ($pix): ?>
    <section>
        <h2>Último Pix de teste</h2>
        <?php $situacao = pagamento_cobranca_situacao((string) $pix['status'], $pix['expira_em']); ?>
        <?php if ($pix['status'] === 'CONCLUIDA'): ?>
            <p class="adm-aviso adm-aviso--ok" role="status">Pix de teste pago. Confira o crédito de <?= e(moeda((float) ($pix['valor_pago'] ?? $pix['valor']))) ?> no extrato do Sicoob.</p>
        <?php endif; ?>
        <dl class="adm-dados">
            <dt>Situação</dt><dd data-pix-situacao><?= e($situacao) ?></dd>
            <dt>Valor</dt><dd><?= e(moeda((float) $pix['valor'])) ?></dd>
            <dt>Gerado em</dt><dd><?= e(data_hora_br($pix['criado_em'])) ?></dd>
            <dt>Vence em</dt><dd><?= e(data_hora_br($pix['expira_em'])) ?></dd>
            <dt>txid</dt><dd><code><?= e($pix['txid']) ?></code></dd>
            <?php if (!empty($pix['e2e_id'])): ?><dt>E2E</dt><dd><code><?= e($pix['e2e_id']) ?></code></dd><?php endif; ?>
            <?php if (!empty($pix['pago_em'])): ?><dt>Pago em</dt><dd><?= e(data_hora_br($pix['pago_em'])) ?> · <?= e(moeda((float) $pix['valor_pago'])) ?></dd><?php endif; ?>
            <?php if (!empty($pix['consultado_em'])): ?><dt>Consultado em</dt><dd><?= e(data_hora_br($pix['consultado_em'])) ?></dd><?php endif; ?>
        </dl>
        <?php if ($situacao === 'aguardando pagamento'): ?>
            <?php if (!empty($pix['qr_base64'])): ?>
                <p><img src="data:image/png;base64,<?= e((string) $pix['qr_base64']) ?>" alt="QR-Code do Pix de teste" width="220" height="220"></p>
            <?php endif; ?>
            <p><label for="pix-copia">Pix copia e cola</label><br>
                <input type="text" id="pix-copia" readonly value="<?= e((string) $pix['copia_cola']) ?>" size="60" onfocus="this.select()"></p>
        <?php endif; ?>
        <?php if ($cfg && in_array($pix['status'], ['ATIVA', 'CONCLUIDA'], true)): ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="acao" value="consultar">
                <input type="hidden" name="txid" value="<?= e($pix['txid']) ?>">
                <button class="adm-btn adm-btn--claro" type="submit">Consultar</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/_rodape.php'; ?>
