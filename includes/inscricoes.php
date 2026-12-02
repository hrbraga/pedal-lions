<?php
/**
 * Abertura das inscrições: fecham sozinhas depois do prazo ou quando as vagas acabam.
 * Prazo, vagas e o interruptor manual ficam em config/evento.php.
 */
require_once __DIR__ . '/funcoes.php';
require_once __DIR__ . '/db.php';

/**
 * Regra pura (sem banco, testada em tests/inscricoes_test.php).
 * Devolve null se as inscrições estão abertas, ou o motivo: 'encerradas' (prazo vencido), 'fechadas' (interruptor do
 * painel desligado antes do prazo), 'em_breve' (antes do início programado) ou 'esgotadas'.
 * $inicio: 'AAAA-MM-DDTHH:MM' (vazio = sem início programado); $agora: 'AAAA-MM-DD HH:MM'.
 * O prazo vale até o fim do dia; prazo vazio = sem prazo; vagas 0 = sem limite.
 */
function inscricoes_motivo_fechamento(bool $abertas, string $prazo_iso, int $vagas, int $ocupadas, string $hoje_iso,
    string $inicio = '', string $agora = ''): ?string
{
    if ($prazo_iso !== '' && $hoje_iso > $prazo_iso) {
        return 'encerradas';
    }
    if (!$abertas) {
        return 'fechadas';
    }
    if ($inicio !== '' && $agora !== '' && $agora < str_replace('T', ' ', $inicio)) {
        return 'em_breve';
    }
    if ($vagas > 0 && $ocupadas >= $vagas) {
        return 'esgotadas';
    }
    return null;
}

/**
 * Inscrições que ocupam vaga: as ativas (pagas e pendentes dentro do prazo; canceladas e expiradas não).
 * $mod null = todas; 'corrida' = categorias de corrida; 'bike' = o resto (inclusive categoria que não existe mais).
 * $categorias: padrão as do evento (passe outras para contar com os dados que vão ser salvos).
 */
function vagas_ocupadas(PDO $pdo, ?string $mod = null, ?array $categorias = null): int
{
    $sql = "SELECT COUNT(*) FROM inscricoes WHERE status IN ('pendente', 'pago')";
    $params = [];
    if ($mod !== null) {
        $slugs = slugs_corrida($categorias ?? (evento()['categorias'] ?? []));
        if (!$slugs) {
            if ($mod === 'corrida') {
                return 0;
            }
        } else {
            $marcas = [];
            foreach ($slugs as $n => $s) {
                $marcas[] = ":c$n";
                $params[":c$n"] = $s;
            }
            $sql .= ' AND categoria ' . ($mod === 'corrida' ? 'IN' : 'NOT IN') . ' (' . implode(', ', $marcas) . ')';
        }
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int) $st->fetchColumn();
}

/** Limite de vagas de cada modalidade (0 = sem limite). */
function vagas_por_modalidade(array $ev): array
{
    return ['bike' => (int) ($ev['inscricoes_vagas'] ?? 0), 'corrida' => (int) ($ev['inscricoes_vagas_corrida'] ?? 0)];
}

/**
 * Regra pura: o site todo está esgotado? Só quando há modalidade com categoria e TODAS as que têm categoria esgotaram.
 * $limites: ['bike' => ['vagas' => n, 'ocupadas' => n, 'tem_categoria' => bool], 'corrida' => [...]].
 */
function vagas_esgotadas_geral(array $limites): bool
{
    $alguma = false;
    foreach ($limites as $l) {
        if (empty($l['tem_categoria'])) {
            continue;
        }
        $alguma = true;
        if ($l['vagas'] <= 0 || $l['ocupadas'] < $l['vagas']) {
            return false;
        }
    }
    return $alguma;
}

/** Limites de cada modalidade com as vagas e categorias de $ev (conta no banco só onde há limite). */
function vagas_limites(PDO $pdo, array $ev): array
{
    $limites = [];
    foreach (vagas_por_modalidade($ev) as $mod => $vagas) {
        $limites[$mod] = [
            'vagas'         => $vagas,
            'ocupadas'      => $vagas > 0 ? vagas_ocupadas($pdo, $mod, $ev['categorias'] ?? []) : 0,
            'tem_categoria' => categorias_da_modalidade($ev['categorias'] ?? [], $mod) !== [],
        ];
    }
    return $limites;
}

/** Modalidades esgotadas agora (banco fora do ar = nenhuma; o envio do formulário reconfere). */
function modalidades_esgotadas(?PDO $pdo = null): array
{
    try {
        $limites = vagas_limites($pdo ?? db(), evento());
    } catch (Throwable $e) {
        error_log('Pedal Solidário – não foi possível contar as vagas: ' . $e->getMessage());
        return [];
    }
    return array_keys(array_filter($limites, function ($l) {
        return $l['vagas'] > 0 && $l['ocupadas'] >= $l['vagas'];
    }));
}

function modalidade_texto_esgotada(string $mod): string
{
    return 'As vagas da ' . ($mod === 'corrida' ? 'corrida' : 'bike') . ' estão esgotadas.';
}

/** Mesma regra de inscricoes_motivo_fechamento, com as vagas valendo por modalidade. */
function inscricoes_motivo_de(array $ev, bool $esgotadas): ?string
{
    $motivo = inscricoes_motivo_fechamento(
        !empty($ev['inscricoes_abertas']),
        (string) ($ev['inscricoes_prazo_iso'] ?? ''),
        0,
        0,
        date('Y-m-d'),
        (string) ($ev['inscricoes_inicio'] ?? ''),
        date('Y-m-d H:i')
    );
    return $motivo ?? ($esgotadas ? 'esgotadas' : null);
}

/**
 * Situação das inscrições agora: null = abertas, ou 'encerradas' / 'fechadas' / 'em_breve' / 'esgotadas'.
 * 'esgotadas' só quando todas as modalidades esgotaram. Se o banco não responder, não fecha por vagas
 * (o envio do formulário reconfere com o banco).
 */
function inscricoes_fechamento(?PDO $pdo = null): ?string
{
    $ev = evento();
    $esgotadas = false;
    try {
        // Sem limite em nenhuma modalidade: nem abre conexão com o banco
        $esgotadas = max(vagas_por_modalidade($ev)) > 0 && vagas_esgotadas_geral(vagas_limites($pdo ?? db(), $ev));
    } catch (Throwable $e) {
        error_log('Pedal Solidário – não foi possível contar as vagas: ' . $e->getMessage());
    }
    return inscricoes_motivo_de($ev, $esgotadas);
}

/** Pega a trava de vagas: uma operação por vez reconta e grava (espera até 10 s). */
function travar_vagas(PDO $pdo): bool
{
    return (int) $pdo->query("SELECT GET_LOCK('pedal_solidario_vagas', 10)")->fetchColumn() === 1;
}

/** Solta a trava de vagas (GET_LOCK) pega no envio da inscrição. Pode ser chamada mais de uma vez. */
function liberar_trava_vagas(?PDO $pdo, bool &$trava): void
{
    if ($trava && $pdo) {
        try {
            $pdo->query("SELECT RELEASE_LOCK('pedal_solidario_vagas')");
        } catch (Throwable $e) {
            // a trava também se solta sozinha quando a conexão fecha
        }
    }
    $trava = false;
}

/** '2026-12-01T12:00' → '01/12/2026 às 12:00' (vazio ou inválido → ''). */
function inscricoes_inicio_texto(string $inicio): string
{
    $d = DateTime::createFromFormat('Y-m-d\TH:i', $inicio);
    return $d && $d->format('Y-m-d\TH:i') === $inicio ? $d->format('d/m/Y') . ' às ' . $d->format('H:i') : '';
}

/** Frase curta para o motivo do fechamento ($inicio: para o 'em_breve'). */
function inscricoes_texto_fechamento(string $motivo, string $inicio = ''): string
{
    if ($motivo === 'em_breve') {
        if ($inicio === '' && function_exists('evento')) {
            $inicio = (string) (evento()['inscricoes_inicio'] ?? '');
        }
        $quando = inscricoes_inicio_texto($inicio);
        return $quando !== '' ? 'Início das Inscrições: ' . $quando : 'As inscrições ainda não estão abertas.';
    }
    if ($motivo === 'esgotadas') {
        return 'As vagas estão esgotadas.';
    }
    return $motivo === 'fechadas' ? 'As inscrições ainda não estão abertas.' : 'As inscrições estão encerradas.';
}

/** O Salvar vai fazer as inscrições abrirem agora (estavam fechadas e passariam a abertas)? Pede confirmação. */
function inscricoes_abre_agora(?string $motivo_antes, ?string $motivo_depois): bool
{
    return $motivo_antes !== null && $motivo_depois === null;
}

/** Situação das inscrições com os dados que vão ser salvos (mesma regra de inscricoes_fechamento). */
function inscricoes_fechamento_de(array $dados, PDO $pdo): ?string
{
    return inscricoes_motivo_de($dados, vagas_esgotadas_geral(vagas_limites($pdo, $dados)));
}
