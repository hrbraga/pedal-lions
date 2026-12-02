<?php
/**
 * Corrida 5 km: distribuição automática por faixa etária (sem banco, testada em tests/corrida_test.php).
 * Idade completa no dia da prova; menores de 15 entram na primeira faixa.
 * Ordem dos grupos em todo lugar (dashboard, lista pública, PDF): por faixa e, dentro dela, masculino antes de feminino.
 */
require_once __DIR__ . '/lista_publica.php'; // lista_texto_busca()

/** id => [rótulo, idade mínima, idade máxima] */
const CORRIDA_FAIXAS = [
    'sub25' => ['Sub-15 a 25', 0, 25],
    '26-35' => ['26–35', 26, 35],
    '36-45' => ['36–45', 36, 45],
    '46-55' => ['46–55', 46, 55],
    '56'    => ['56+', 56, 200],
];
const CORRIDA_SEXOS = ['M' => 'Masc', 'F' => 'Fem'];

/** Idade completa na data (ex.: no dia da prova). */
function idade_na_data(string $nascimento, string $data): int
{
    return (int) (new DateTime($nascimento))->diff(new DateTime($data))->y;
}

/** Id da faixa para uma idade. */
function corrida_faixa(int $idade): string
{
    foreach (CORRIDA_FAIXAS as $id => [, $min, $max]) {
        if ($idade >= $min && $idade <= $max) {
            return $id;
        }
    }
    return '56';
}

/** Data AAAA-MM-DD válida? */
function corrida_data_valida(string $iso): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $iso);
    return $d && $d->format('Y-m-d') === $iso;
}

/**
 * Os 10 grupos (faixa × sexo) com as pessoas em ordem de nome e a idade no dia da prova.
 * Não filtra status nem categoria: quem chama passa só as inscrições que quer.
 * Cada grupo: ['faixa' => 'sub25', 'faixa_rotulo' => 'Sub-15 a 25', 'sexo' => 'M', 'pessoas' => [linha + 'idade', ...]].
 */
function corrida_grupos(array $inscritos, string $data_evento): array
{
    $grupos = [];
    foreach (CORRIDA_FAIXAS as $id => [$rotulo]) {
        foreach (array_keys(CORRIDA_SEXOS) as $sexo) {
            $grupos["$id|$sexo"] = ['faixa' => $id, 'faixa_rotulo' => $rotulo, 'sexo' => $sexo, 'pessoas' => []];
        }
    }
    foreach ($inscritos as $i) {
        $nasc = (string) ($i['nascimento'] ?? '');
        $sexo = (string) ($i['sexo'] ?? '');
        if (!corrida_data_valida($nasc) || !isset(CORRIDA_SEXOS[$sexo])) {
            continue;
        }
        $i['idade'] = idade_na_data($nasc, $data_evento);
        $grupos[corrida_faixa($i['idade']) . '|' . $sexo]['pessoas'][] = $i;
    }
    foreach ($grupos as &$g) {
        usort($g['pessoas'], function ($a, $b) {
            return strcmp(lista_texto_busca((string) $a['nome']), lista_texto_busca((string) $b['nome']));
        });
    }
    unset($g);
    return array_values($grupos);
}

/** Para o dashboard: 10 linhas ['rotulo' => 'Masc · Sub-15 a 25', 'pagas' => n, 'pendentes' => n]. */
function corrida_contagem(array $inscricoes, string $data_evento): array
{
    $linhas = [];
    foreach (corrida_grupos([], $data_evento) as $g) {
        $linhas[$g['faixa'] . '|' . $g['sexo']] = ['rotulo' => CORRIDA_SEXOS[$g['sexo']] . ' · ' . $g['faixa_rotulo'], 'pagas' => 0, 'pendentes' => 0];
    }
    $ativas = array_filter($inscricoes, function ($i) {
        return in_array($i['status'] ?? '', ['pago', 'pendente'], true);
    });
    foreach (corrida_grupos(array_values($ativas), $data_evento) as $g) {
        foreach ($g['pessoas'] as $pessoa) {
            $linhas[$g['faixa'] . '|' . $g['sexo']][$pessoa['status'] === 'pago' ? 'pagas' : 'pendentes']++;
        }
    }
    return array_values($linhas);
}
