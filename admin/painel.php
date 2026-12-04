<?php
require __DIR__ . '/_bootstrap.php';
require __DIR__ . '/_filtros.php';
require_once __DIR__ . '/../includes/pagamento.php';
admin_exigir('inscritos');

$ev = evento();
$por_pagina = 25;

[$onde, $params, $f] = montar_filtros($_GET);
$pagina_atual = max(1, (int) ($_GET['p'] ?? 1));

$linhas = [];
$total_filtrado = 0;
$resumo = ['pendente' => ['n' => 0, 'valor' => 0.0], 'pago' => ['n' => 0, 'valor' => 0.0], 'cancelado' => ['n' => 0, 'valor' => 0.0], 'expirado' => ['n' => 0, 'valor' => 0.0]];
$por_categoria = [];
$por_tamanho = [];
$erro_banco = null;

try {
    $pdo = db();

    // Totais gerais (não dependem dos filtros)
    foreach ($pdo->query('SELECT status, COUNT(*) AS n, COALESCE(SUM(valor_total),0) AS valor, COALESCE(SUM(valor_taxa),0) AS taxa FROM inscricoes GROUP BY status') as $r) {
        $resumo[$r['status']] = ['n' => (int) $r['n'], 'valor' => (float) $r['valor'], 'taxa' => (float) $r['taxa']];
    }
    foreach ($pdo->query('SELECT categoria, status, COUNT(*) AS n FROM inscricoes WHERE status IN (\'pendente\', \'pago\') GROUP BY categoria, status') as $r) {
        $por_categoria[$r['categoria']][$r['status']] = (int) $r['n'];
    }
    // Camisetas por modelo × tamanho ('' = inscrição de antes dos modelos)
    foreach ($pdo->query('SELECT COALESCE(camiseta_modelo, \'\') AS m, camiseta_tamanho AS t, status, COUNT(*) AS n FROM inscricoes WHERE camiseta_tamanho IS NOT NULL AND status IN (\'pendente\', \'pago\') GROUP BY m, camiseta_tamanho, status') as $r) {
        $por_tamanho[$r['m']][$r['t']][$r['status']] = (int) $r['n'];
    }

    // Lista filtrada
    $st = $pdo->prepare("SELECT COUNT(*) FROM inscricoes $onde");
    $st->execute($params);
    $total_filtrado = (int) $st->fetchColumn();

    $total_paginas = max(1, (int) ceil($total_filtrado / $por_pagina));
    $pagina_atual  = min($pagina_atual, $total_paginas);
    $offset        = ($pagina_atual - 1) * $por_pagina;

    $st = $pdo->prepare("SELECT id, codigo, nome, cpf, categoria, equipe, camiseta_tamanho, valor_total, status, email_pago_em, pagamento_alerta, pagamento_forma, criado_em,
                                COALESCE((SELECT p.metodo FROM pagamentos p WHERE p.mp_id = inscricoes.pagamento_mp_id LIMIT 1),
                                         IF(inscricoes.pagamento_txid IS NOT NULL, 'pix', NULL)) AS pag_metodo,
                                (SELECT p.parcelas FROM pagamentos p WHERE p.mp_id = inscricoes.pagamento_mp_id LIMIT 1) AS pag_parcelas
                         FROM inscricoes $onde
                         ORDER BY criado_em DESC, id DESC
                         LIMIT " . (int) $por_pagina . " OFFSET " . (int) $offset);
    $st->execute($params);
    $linhas = $st->fetchAll();
} catch (PDOException $e) {
    error_log('Pedal Solidário – erro no painel: ' . $e->getMessage());
    $erro_banco = banco_debug() ? $e->getMessage() : 'Não foi possível carregar os dados.';
    $total_paginas = 1;
}

// Query string dos filtros (para paginação e exportação)
$filtros_qs = http_build_query(array_filter($f, fn($v) => $v !== ''));
$voltar = 'painel.php' . ($filtros_qs !== '' || $pagina_atual > 1
    ? '?' . http_build_query(array_filter($f + ['p' => $pagina_atual > 1 ? $pagina_atual : ''], fn($v) => $v !== ''))
    : '');
function link_pagina(string $qs, int $p): string
{
    $partes = [];
    if ($qs !== '') { $partes[] = $qs; }
    if ($p > 1) { $partes[] = 'p=' . $p; }
    return 'painel.php' . ($partes ? '?' . implode('&', $partes) : '');
}

$titulo_admin = 'Inscritos';
$menu_ativo = 'inscritos';
require __DIR__ . '/_topo.php';
?>

<h1>Inscritos</h1>

<?php if ($erro_banco): ?>
    <p class="adm-aviso adm-aviso--erro">Erro ao consultar o banco: <?= e($erro_banco) ?></p>
<?php endif; ?>

<section class="adm-cards" aria-label="Resumo">
    <div class="adm-card">
        <span>Pagos</span>
        <strong><?= (int) $resumo['pago']['n'] ?></strong>
        <small><?= e(moeda($resumo['pago']['valor'])) ?> recebidos (<?= e(moeda((float) ($resumo['pago']['taxa'] ?? 0))) ?> de taxa)</small>
    </div>
    <div class="adm-card">
        <span>Pendentes</span>
        <strong><?= (int) $resumo['pendente']['n'] ?></strong>
        <small><?= e(moeda($resumo['pendente']['valor'])) ?> a receber (<?= e(moeda((float) ($resumo['pendente']['taxa'] ?? 0))) ?> de taxa)</small>
    </div>
    <div class="adm-card">
        <span>Cancelados</span>
        <strong><?= (int) $resumo['cancelado']['n'] ?></strong>
        <small>não entram nas contas</small>
    </div>
    <div class="adm-card">
        <span>Não pagas (expiradas)</span>
        <strong><?= (int) $resumo['expirado']['n'] ?></strong>
        <small>prazo de pagamento vencido; vaga liberada</small>
    </div>
    <div class="adm-card">
        <span>Total de inscrições</span>
        <strong><?= (int) ($resumo['pago']['n'] + $resumo['pendente']['n'] + $resumo['cancelado']['n'] + $resumo['expirado']['n']) ?></strong>
        <small>incluindo canceladas e expiradas</small>
    </div>
</section>

<section class="adm-duplo">
    <div>
        <h2>Por categoria</h2>
        <div class="adm-rolagem">
            <table class="adm-tabela adm-tabela--compacta">
                <thead><tr><th>Categoria</th><th class="num">Pagos</th><th class="num">Pendentes</th></tr></thead>
                <tbody>
                <?php foreach ($ev['categorias'] as $cat): ?>
                    <tr>
                        <td><?= e($cat['nome']) ?></td>
                        <td class="num"><?= (int) ($por_categoria[$cat['slug']]['pago'] ?? 0) ?></td>
                        <td class="num"><?= (int) ($por_categoria[$cat['slug']]['pendente'] ?? 0) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div>
        <h2>Camisetas por modelo e tamanho</h2>
        <?php
        // Linhas: os modelos atuais e, se houver, modelos removidos ou inscrições de antes dos modelos
        $tamanhos_cam = $ev['camiseta']['tamanhos'];
        $linhas_cam = array_column(camiseta_modelos($ev['camiseta']), 'slug');
        foreach (array_keys($por_tamanho) as $m) {
            if (!in_array((string) $m, $linhas_cam, true)) {
                $linhas_cam[] = (string) $m;
            }
        }
        $celula_cam = function (int $p, int $n): string {
            return $p . ($n > 0 ? ' (+' . $n . ')' : '');
        };
        $col_p = array_fill_keys($tamanhos_cam, 0);
        $col_n = array_fill_keys($tamanhos_cam, 0);
        ?>
        <p class="adm-nota">Pagas; entre parênteses, as pendentes.</p>
        <div class="adm-rolagem">
            <table class="adm-tabela adm-tabela--compacta" data-camisetas>
                <thead><tr><th>Modelo</th><?php foreach ($tamanhos_cam as $t): ?><th class="num"><?= e($t) ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead>
                <tbody>
                <?php foreach ($linhas_cam as $m): ?>
                    <?php $lin_p = 0; $lin_n = 0; ?>
                    <tr>
                        <td><?= e($m === '' ? 'Sem modelo' : camiseta_modelo_nome($m)) ?></td>
                        <?php foreach ($tamanhos_cam as $t): ?>
                            <?php $p = (int) ($por_tamanho[$m][$t]['pago'] ?? 0); $n = (int) ($por_tamanho[$m][$t]['pendente'] ?? 0);
                                  $lin_p += $p; $lin_n += $n; $col_p[$t] += $p; $col_n[$t] += $n; ?>
                            <td class="num"><?= e($celula_cam($p, $n)) ?></td>
                        <?php endforeach; ?>
                        <td class="num"><strong><?= e($celula_cam($lin_p, $lin_n)) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><th>Total</th>
                    <?php foreach ($tamanhos_cam as $t): ?><th class="num"><?= e($celula_cam($col_p[$t], $col_n[$t])) ?></th><?php endforeach; ?>
                    <th class="num"><?= e($celula_cam(array_sum($col_p), array_sum($col_n))) ?></th></tr></tfoot>
            </table>
        </div>
    </div>
</section>

<h2>Lista</h2>

<form method="get" class="adm-filtros" action="painel.php">
    <div>
        <label for="q">Buscar</label>
        <input type="search" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nome, CPF, e-mail, equipe ou código">
    </div>
    <div>
        <label for="status">Situação</label>
        <select id="status" name="status">
            <option value="">Todas</option>
            <?php foreach (STATUS_ROTULOS as $chave => $rotulo): ?>
                <option value="<?= e($chave) ?>"<?= $f['status'] === $chave ? ' selected' : '' ?>><?= e($rotulo) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label for="categoria">Categoria</label>
        <select id="categoria" name="categoria">
            <option value="">Todas</option>
            <?php foreach ($ev['categorias'] as $cat): ?>
                <option value="<?= e($cat['slug']) ?>"<?= $f['categoria'] === $cat['slug'] ? ' selected' : '' ?>><?= e($cat['nome']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label for="camiseta">Camiseta</label>
        <select id="camiseta" name="camiseta">
            <option value="">Todas</option>
            <option value="sim"<?= $f['camiseta'] === 'sim' ? ' selected' : '' ?>>Com camiseta</option>
            <option value="nao"<?= $f['camiseta'] === 'nao' ? ' selected' : '' ?>>Sem camiseta</option>
        </select>
    </div>
    <div class="adm-filtros__acoes">
        <button class="adm-btn" type="submit">Filtrar</button>
        <?php if ($filtros_qs !== ''): ?><a class="adm-btn adm-btn--claro" href="painel.php">Limpar</a><?php endif; ?>
        <?php if (admin_pode('exportar')): ?>
            <a class="adm-btn adm-btn--claro" href="exportar.php<?= $filtros_qs !== '' ? '?' . e($filtros_qs) : '' ?>">Exportar CSV</a>
            <a class="adm-btn adm-btn--claro" href="exportar_corrida.php" title="Inscrições pagas da corrida, por faixa etária e sexo">Lista da corrida (PDF)</a>
        <?php endif; ?>
    </div>
</form>

<p class="adm-contagem"><?= (int) $total_filtrado ?> <?= $total_filtrado === 1 ? 'inscrição encontrada' : 'inscrições encontradas' ?><?= $filtros_qs !== '' ? ' com os filtros aplicados' : '' ?>.</p>

<?php if (!$linhas): ?>
    <p class="adm-vazio">Nenhuma inscrição para mostrar.</p>
<?php else: ?>
    <div class="adm-rolagem">
        <table class="adm-tabela">
            <thead>
                <tr>
                    <th>Código</th><th>Nome</th><th>CPF</th><th>Categoria</th><th>Equipe</th>
                    <th>Camiseta</th><th class="num">Total</th><th>Situação</th><th>Inscrito em</th><th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($linhas as $l): ?>
                <?php $cat = categoria_por_slug($l['categoria']); ?>
                <tr>
                    <td><code><?= e($l['codigo']) ?></code></td>
                    <td><a href="inscrito.php?id=<?= (int) $l['id'] ?>"><?= e($l['nome']) ?></a></td>
                    <td><?= e(cpf_formatado($l['cpf'])) ?></td>
                    <td><?= e($cat['nome'] ?? $l['categoria']) ?></td>
                    <td><?= e($l['equipe'] ?? '') ?></td>
                    <td><?= e($l['camiseta_tamanho'] ?? '—') ?></td>
                    <td class="num"><?= e(moeda((float) $l['valor_total'])) ?></td>
                    <td><span class="adm-selo adm-selo--<?= e($l['status']) ?>"><?= e(STATUS_ROTULOS[$l['status']] ?? $l['status']) ?></span><?php $forma = pagamento_forma_situacao((string) $l['status'], $l['pag_metodo'] ?? null, $l['pag_parcelas'] ?? null, $l['pagamento_forma'] ?? null); ?><?php if ($forma !== ''): ?> <span class="adm-forma"><?= e($forma) ?></span><?php endif; ?><?php if ($l['status'] === 'pago' && empty($l['email_pago_em'])): ?> <span class="adm-selo adm-selo--alerta" title="Abra a inscrição para reenviar">e-mail não enviado</span><?php endif; ?><?php if (!empty($l['pagamento_alerta'])): ?> <span class="adm-selo adm-selo--alerta" title="Abra a inscrição para ver os detalhes"><?= e($l['pagamento_alerta']) ?></span><?php endif; ?></td>
                    <td><?= e(data_hora_br($l['criado_em'])) ?></td>
                    <td class="acoes">
                        <?php if ($l['status'] === 'pendente'): ?>
                            <form method="post" action="acao.php" onsubmit="return confirm('Confirmar o pagamento de <?= e(addslashes($l['nome'])) ?>?');">
                                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                <input type="hidden" name="acao" value="pago">
                                <input type="hidden" name="voltar" value="<?= e($voltar) ?>">
                                <?= pagamento_forma_select() ?>
                                <button class="adm-btn adm-btn--mini" type="submit">Confirmar pagamento</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($total_paginas > 1): ?>
        <nav class="adm-paginacao" aria-label="Paginação">
            <?php if ($pagina_atual > 1): ?>
                <a class="adm-btn adm-btn--claro" href="<?= e(link_pagina($filtros_qs, $pagina_atual - 1)) ?>">Anterior</a>
            <?php endif; ?>
            <span>Página <?= (int) $pagina_atual ?> de <?= (int) $total_paginas ?></span>
            <?php if ($pagina_atual < $total_paginas): ?>
                <a class="adm-btn adm-btn--claro" href="<?= e(link_pagina($filtros_qs, $pagina_atual + 1)) ?>">Próxima</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/_rodape.php'; ?>
