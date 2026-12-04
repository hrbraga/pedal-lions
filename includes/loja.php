<?php
/**
 * Regras da loja do evento: catálogo (camisetas + produtos), prazo, carrinho validado pelo servidor e código do pedido.
 * Preço e comissão vêm sempre do catálogo, nunca do formulário.
 */
require_once __DIR__ . '/funcoes.php';

/** Máximo de unidades por linha do carrinho e por pedido. */
const LOJA_QTD_LINHA  = 10;
const LOJA_QTD_PEDIDO = 20;

/** Catálogo da loja: camisetas do evento seguidas dos produtos de $ev['loja']['produtos']. */
function loja_catalogo(array $ev): array
{
    $cam = $ev['camiseta'] ?? [];
    $tamanhos_cam = array_values(array_map('strval', $cam['tamanhos'] ?? []));
    $itens = [];
    foreach (camiseta_modelos($cam) as $m) {
        $itens[] = ['tipo' => 'camiseta', 'slug' => $m['slug'], 'nome' => $m['nome'], 'valor' => (float) $m['valor'],
                    'foto' => $m['foto'], 'tabela' => $m['tabela'], 'tamanhos' => $tamanhos_cam, 'comissao' => $m['comissao']];
    }
    $produtos = $ev['loja']['produtos'] ?? [];
    foreach (is_array($produtos) ? $produtos : [] as $p) {
        if (!is_array($p) || (string) ($p['slug'] ?? '') === '') {
            continue;
        }
        $itens[] = ['tipo' => 'produto', 'slug' => (string) $p['slug'], 'nome' => (string) ($p['nome'] ?? ''),
                    'valor' => (float) ($p['valor'] ?? 0), 'foto' => (string) ($p['foto'] ?? ''), 'tabela' => '',
                    'tamanhos' => array_values(array_map('strval', is_array($p['tamanhos'] ?? null) ? $p['tamanhos'] : [])),
                    'comissao' => !array_key_exists('comissao', $p) || !empty($p['comissao'])];
    }
    return $itens;
}

/** Loja ligada e dentro do prazo (o último dia da camiseta vale até o fim do dia; sem prazo = fechada). */
function loja_aberta(array $ev, string $hoje_iso): bool
{
    $prazo = (string) ($ev['camiseta']['prazo_iso'] ?? '');
    return !empty($ev['loja']['ativa']) && $prazo !== '' && $hoje_iso <= $prazo;
}

/** Texto para o público quando a loja não pode vender; null = aberta. */
function loja_motivo_fechada(array $ev, string $hoje_iso, bool $tem_sicoob): ?string
{
    if (empty($ev['loja']['ativa'])) {
        return 'A loja está fechada no momento';
    }
    $prazo = (string) ($ev['camiseta']['prazo_iso'] ?? '');
    if ($prazo === '') {
        return 'A loja está fechada no momento';
    }
    if ($hoje_iso > $prazo) {
        $d = DateTime::createFromFormat('Y-m-d', $prazo);
        return 'As vendas da loja terminaram em ' . ($d ? $d->format('d/m') : $prazo);
    }
    if (!$tem_sicoob) {
        return 'Pagamento online indisponível no momento';
    }
    return null;
}

/**
 * Valida as linhas do formulário contra o catálogo e calcula o pedido.
 * Retorna ['itens' => [...linhas de pedido_itens sem ids], 'total' => float, 'comissao' => float, 'erro' => ?string].
 */
function loja_carrinho(array $linhas, array $catalogo, float $pct): array
{
    $falha = function (string $msg): array {
        return ['itens' => [], 'total' => 0.0, 'comissao' => 0.0, 'erro' => $msg];
    };
    $por_chave = [];
    foreach ($catalogo as $c) {
        $por_chave[$c['tipo'] . '|' . $c['slug']] = $c;
    }
    $itens = [];
    foreach ($linhas as $l) {
        $l = is_array($l) ? $l : [];
        $tipo = (string) ($l['tipo'] ?? '');
        $slug = (string) ($l['slug'] ?? '');
        $tam  = (string) ($l['tamanho'] ?? '');
        $q    = $l['qtd'] ?? 0;
        $c = $por_chave[$tipo . '|' . $slug] ?? null;
        if ($c === null) {
            return $falha('Há um produto inválido no carrinho.');
        }
        if (!is_int($q) && !(is_string($q) && preg_match('/^-?\d{1,4}$/', $q))) {
            return $falha('Quantidade inválida.');
        }
        $q = (int) $q;
        if ($q < 1 || $q > LOJA_QTD_LINHA) {
            return $falha('A quantidade de cada item deve ficar entre 1 e ' . LOJA_QTD_LINHA . '.');
        }
        if ($c['tamanhos'] === []) {
            if ($tam !== '') {
                return $falha('O produto ' . $c['nome'] . ' não tem tamanho.');
            }
        } elseif (!in_array($tam, $c['tamanhos'], true)) {
            return $falha('Escolha o tamanho de ' . $c['nome'] . '.');
        }
        $chave = $tipo . '|' . $slug . '|' . $tam;
        if (isset($itens[$chave])) {
            $itens[$chave]['qtd'] += $q;
            if ($itens[$chave]['qtd'] > LOJA_QTD_LINHA) {
                return $falha('A quantidade de cada item deve ficar entre 1 e ' . LOJA_QTD_LINHA . '.');
            }
        } else {
            $itens[$chave] = ['tipo' => $tipo, 'slug' => $slug, 'nome' => $c['nome'], 'tamanho' => $tam, 'qtd' => $q,
                              'valor_unit' => round((float) $c['valor'], 2), 'comissao_unit' => comissao_valor($c, $pct)];
        }
    }
    if ($itens === []) {
        return $falha('O carrinho está vazio.');
    }
    $unidades = 0;
    $total = 0.0;
    $comissao = 0.0;
    foreach ($itens as $i) {
        $unidades += $i['qtd'];
        $total    += $i['qtd'] * $i['valor_unit'];
        $comissao += $i['qtd'] * $i['comissao_unit'];
    }
    if ($unidades > LOJA_QTD_PEDIDO) {
        return $falha('Cada pedido pode ter no máximo ' . LOJA_QTD_PEDIDO . ' unidades.');
    }
    return ['itens' => array_values($itens), 'total' => round($total, 2), 'comissao' => round($comissao, 2), 'erro' => null];
}

/** Código do pedido: "L" + 7 caracteres sem I, O, 0 e 1 (fácil de ditar). A unicidade é garantida na gravação. */
function loja_codigo(): string
{
    $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $cod = 'L';
    for ($i = 0; $i < 7; $i++) {
        $cod .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    return $cod;
}
