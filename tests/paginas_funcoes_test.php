<?php
/**
 * Toda página (raiz e admin/) só chama funções definidas nos arquivos que ela carrega (require/require_once com __DIR__)
 * ou embutidas no PHP. Pega o "Call to undefined function" (erro 500) que só apareceria abrindo a página.
 * Uso: php tests/paginas_funcoes_test.php
 */
$raiz = dirname(__DIR__);
$falhas = 0;

function pf_incluidos(string $arq, array &$vistos): void
{
    $arq = realpath($arq);
    if (!$arq || isset($vistos[$arq])) {
        return;
    }
    $vistos[$arq] = true;
    if (preg_match_all("/require(?:_once)?\s*\(?\s*__DIR__\s*\.\s*'([^']+)'/", file_get_contents($arq), $m)) {
        foreach ($m[1] as $rel) {
            pf_incluidos(dirname($arq) . $rel, $vistos);
        }
    }
}

/** Funções definidas ($def = true) ou chamadas (nome => linha) no arquivo. */
function pf_nomes(string $arq, bool $def): array
{
    $t = token_get_all(file_get_contents($arq));
    $n = count($t);
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_STRING) {
            continue;
        }
        $j = $i - 1;
        while ($j >= 0 && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
            $j--;
        }
        $k = $i + 1;
        while ($k < $n && is_array($t[$k]) && $t[$k][0] === T_WHITESPACE) {
            $k++;
        }
        $antes = $t[$j] ?? null;
        $e_def = is_array($antes) && $antes[0] === T_FUNCTION;
        if ($def && $e_def) {
            $out[strtolower($t[$i][1])] = 1;
        }
        $metodo = is_array($antes) && in_array($antes[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true);
        if (!$def && !$e_def && !$metodo && ($t[$k] ?? null) === '(') {
            $out[strtolower($t[$i][1])] = $t[$i][2];
        }
    }
    return $out;
}

$paginas = array_merge(glob("$raiz/*.php"), glob("$raiz/admin/*.php"));
foreach ($paginas as $p) {
    if (basename($p)[0] === '_') {
        continue; // pedaços incluídos por outras páginas (_topo, _rodape, _filtros, _bootstrap)
    }
    $vistos = [];
    pf_incluidos($p, $vistos);
    $def = [];
    foreach ($vistos as $f => $_) {
        $def += pf_nomes($f, true);
    }
    $faltando = [];
    foreach ($vistos as $f => $_) {
        if (strpos($f, DIRECTORY_SEPARATOR . 'vendor') !== false || stripos($f, 'phpmailer') !== false) {
            continue; // biblioteca: chama extensões opcionais só quando existem
        }
        foreach (pf_nomes($f, false) as $fn => $linha) {
            if (!isset($def[$fn]) && !function_exists($fn)) {
                $faltando[] = "$fn() em " . basename($f) . ":$linha";
            }
        }
    }
    $nome = (basename(dirname($p)) === 'admin' ? 'admin/' : '') . basename($p);
    if ($faltando) {
        $falhas++;
        echo "FALHOU - $nome chama função não carregada: " . implode(', ', $faltando) . "\n";
    } else {
        echo "ok - $nome\n";
    }
}

if ($falhas) {
    echo "\n$falhas falha(s)\n";
    exit(1);
}
echo "\nTudo certo\n";
