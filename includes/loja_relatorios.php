<?php
/**
 * Relatórios da loja para a organização: pedido ao fornecedor (camisetas das inscrições + loja + produtos) e lista de
 * retirada por pessoa. As funções recebem arrays (testáveis sem banco); os carregadores abaixo leem do banco.
 * Só conta o que está pago; pedidos pendentes aparecem à parte (loja_pendentes).
 */
require_once __DIR__ . '/funcoes.php';

/** Nome do tamanho para exibir ('' = tamanho único). */
function loja_tamanho_rotulo(string $tam): string
{
    return $tam === '' ? 'Único' : $tam;
}

/** Nome do item pelo catálogo; senão o nome gravado; senão o identificador. */
function loja_nome_item(array $catalogo, string $tipo, string $slug, string $nome_gravado = ''): string
{
    foreach ($catalogo as $c) {
        if ($c['tipo'] === $tipo && $c['slug'] === $slug) {
            return (string) $c['nome'];
        }
    }
    if ($nome_gravado !== '') {
        return $nome_gravado;
    }
    return $slug !== '' ? $slug : ($tipo === 'camiseta' ? 'Camiseta' : '');
}

/**
 * Pedido ao fornecedor: uma linha por modelo de camiseta e por produto, com a quantidade por tamanho.
 * $inscricoes_pagas: linhas com camiseta_modelo e camiseta_tamanho. $itens_pagos: linhas de pedido_itens de pedidos pagos.
 * $catalogo (opcional, de loja_catalogo) dá os nomes e a ordem das linhas; o que não está nele vem depois.
 * Retorna [['tipo','slug','nome','tamanhos' => [tam => qtd], 'total']]; tamanho único = chave ''.
 */
function loja_fornecedor(array $inscricoes_pagas, array $itens_pagos, array $tamanhos, array $catalogo = []): array
{
    $linhas = [];
    $somar = function (string $tipo, string $slug, string $nome, string $tam, int $qtd) use (&$linhas, $catalogo): void {
        $k = $tipo . '|' . $slug;
        if (!isset($linhas[$k])) {
            $linhas[$k] = ['tipo' => $tipo, 'slug' => $slug, 'nome' => loja_nome_item($catalogo, $tipo, $slug, $nome), 'tamanhos' => [], 'total' => 0];
        }
        $linhas[$k]['tamanhos'][$tam] = ($linhas[$k]['tamanhos'][$tam] ?? 0) + $qtd;
        $linhas[$k]['total'] += $qtd;
    };
    foreach ($inscricoes_pagas as $i) {
        $tam = (string) ($i['camiseta_tamanho'] ?? '');
        if ($tam !== '') {
            $somar('camiseta', (string) ($i['camiseta_modelo'] ?? ''), '', $tam, 1);
        }
    }
    foreach ($itens_pagos as $it) {
        $qtd = (int) ($it['qtd'] ?? 0);
        if ($qtd > 0) {
            $somar((string) $it['tipo'], (string) $it['slug'], (string) ($it['nome'] ?? ''), (string) ($it['tamanho'] ?? ''), $qtd);
        }
    }
    $ordem = [];
    foreach ($catalogo as $c) {
        $ordem[] = $c['tipo'] . '|' . $c['slug'];
    }
    $resultado = [];
    foreach ($ordem as $k) {
        if (isset($linhas[$k])) {
            $resultado[] = $linhas[$k];
            unset($linhas[$k]);
        }
    }
    foreach ($linhas as $l) { // fora do catálogo (modelo removido, inscrição antiga)
        $resultado[] = $l;
    }
    // tamanhos de cada linha na ordem do evento
    foreach ($resultado as &$l) {
        $col = loja_fornecedor_colunas([$l], $tamanhos);
        $ordenado = [];
        foreach ($col as $t) {
            if (isset($l['tamanhos'][$t])) {
                $ordenado[$t] = $l['tamanhos'][$t];
            }
        }
        $l['tamanhos'] = $ordenado;
    }
    unset($l);
    return $resultado;
}

/** Colunas de tamanho da tabela: a ordem do evento, tamanhos fora da lista depois, e '' (Único) por último se houver. */
function loja_fornecedor_colunas(array $linhas, array $tamanhos): array
{
    $usados = [];
    foreach ($linhas as $l) {
        foreach (array_keys($l['tamanhos']) as $t) {
            $usados[(string) $t] = true;
        }
    }
    $cols = [];
    foreach ($tamanhos as $t) {
        $cols[] = (string) $t;
    }
    foreach (array_keys($usados) as $t) {
        if ($t !== '' && !in_array($t, $cols, true)) {
            $cols[] = $t;
        }
    }
    if (isset($usados[''])) {
        $cols[] = '';
    }
    return $cols;
}

/** Chave de ordenação por nome, sem acentos nem maiúsculas. */
function loja_chave_nome(string $nome): string
{
    return strtr(mb_strtolower($nome, 'UTF-8'), [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
    ]);
}

/**
 * Lista de retirada: uma linha por CPF com camiseta da inscrição paga e/ou itens de pedidos pagos, ordenada por nome
 * (inscrito sem camiseta e sem pedido fica fora).
 * $pedidos_pagos: [['codigo','cpf','nome','itens' => [linhas de pedido_itens]]].
 * Retorna [['cpf','nome','inscricao','camiseta','itens','pedidos']] (textos prontos; vazio quando não há).
 */
function loja_retirada(array $inscricoes, array $pedidos_pagos, array $catalogo = []): array
{
    $pessoas = [];
    $pessoa = function (string $cpf, string $nome) use (&$pessoas): string {
        $k = so_digitos($cpf);
        if (!isset($pessoas[$k])) {
            $pessoas[$k] = ['cpf' => $k, 'nome' => $nome, 'inscricao' => '', 'camiseta' => '', 'itens' => [], 'pedidos' => []];
        }
        return $k;
    };
    foreach ($inscricoes as $i) {
        $k = $pessoa((string) $i['cpf'], (string) $i['nome']);
        $pessoas[$k]['nome'] = (string) $i['nome']; // o nome da inscrição vale mais que o do pedido
        $pessoas[$k]['inscricao'] = (string) $i['codigo'];
        $tam = (string) ($i['camiseta_tamanho'] ?? '');
        if ($tam !== '') {
            $pessoas[$k]['camiseta'] = loja_nome_item($catalogo, 'camiseta', (string) ($i['camiseta_modelo'] ?? '')) . ' (' . $tam . ')';
        }
    }
    foreach ($pedidos_pagos as $p) {
        $k = $pessoa((string) $p['cpf'], (string) $p['nome']);
        $pessoas[$k]['pedidos'][] = (string) $p['codigo'];
        foreach ($p['itens'] as $it) {
            $chave = $it['tipo'] . '|' . $it['slug'] . '|' . ($it['tamanho'] ?? '');
            if (!isset($pessoas[$k]['itens'][$chave])) {
                $pessoas[$k]['itens'][$chave] = ['nome' => loja_nome_item($catalogo, (string) $it['tipo'], (string) $it['slug'], (string) ($it['nome'] ?? '')),
                                                 'tamanho' => (string) ($it['tamanho'] ?? ''), 'qtd' => 0];
            }
            $pessoas[$k]['itens'][$chave]['qtd'] += (int) $it['qtd'];
        }
    }
    $linhas = [];
    foreach ($pessoas as $p) {
        if ($p['camiseta'] === '' && !$p['itens']) {
            continue; // inscrito sem camiseta e sem pedido: não tem o que retirar aqui
        }
        $itens = [];
        foreach ($p['itens'] as $it) {
            $itens[] = $it['qtd'] . '× ' . $it['nome'] . ' (' . loja_tamanho_rotulo($it['tamanho']) . ')';
        }
        $linhas[] = ['cpf' => $p['cpf'], 'nome' => $p['nome'], 'inscricao' => $p['inscricao'], 'camiseta' => $p['camiseta'],
                     'itens' => implode('; ', $itens), 'pedidos' => implode(', ', $p['pedidos'])];
    }
    usort($linhas, fn($a, $b) => [loja_chave_nome($a['nome']), $a['cpf']] <=> [loja_chave_nome($b['nome']), $b['cpf']]);
    return $linhas;
}

/** Pedidos da loja ainda pendentes (para o aviso: podem virar pagos até o fim do prazo de pagamento). */
function loja_pendentes(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM pedidos WHERE status = 'pendente'")->fetchColumn();
}

/** Inscrições pagas (nome, CPF, código e camiseta escolhida). */
function loja_inscricoes_pagas(PDO $pdo): array
{
    return $pdo->query("SELECT codigo, nome, cpf, camiseta_modelo, camiseta_tamanho FROM inscricoes WHERE status = 'pago' ORDER BY nome, id")->fetchAll();
}

/** Pedidos pagos com os seus itens. */
function loja_pedidos_pagos(PDO $pdo): array
{
    $pedidos = [];
    foreach ($pdo->query("SELECT id, codigo, nome, cpf FROM pedidos WHERE status = 'pago' ORDER BY id") as $p) {
        $pedidos[(int) $p['id']] = ['codigo' => $p['codigo'], 'nome' => $p['nome'], 'cpf' => $p['cpf'], 'itens' => []];
    }
    if ($pedidos) {
        foreach ($pdo->query("SELECT i.pedido_id, i.tipo, i.slug, i.nome, i.tamanho, i.qtd FROM pedido_itens i
                              JOIN pedidos p ON p.id = i.pedido_id WHERE p.status = 'pago' ORDER BY i.id") as $it) {
            $pedidos[(int) $it['pedido_id']]['itens'][] = ['tipo' => $it['tipo'], 'slug' => $it['slug'], 'nome' => $it['nome'],
                                                          'tamanho' => $it['tamanho'], 'qtd' => (int) $it['qtd']];
        }
    }
    return array_values($pedidos);
}
