<?php
/**
 * Tarefa agendada: confere no Sicoob os Pix das inscrições e dos pedidos da loja ainda não confirmados, mesmo com a
 * página de pagamento fechada (o Sicoob não avisa o site; a confirmação é por consulta). Antes, expira os pedidos vencidos.
 * Consulta cada cobrança ATIVA e as inscrições expiradas nas últimas 48 h (Pix pago no último minuto),
 * respeitando o intervalo de 10 s por cobrança. Imprime uma linha: "consultadas N, pagas M".
 *
 * Só roda no terminal. No hPanel da Hostinger (Avançado → Cron Jobs), a cada 5 minutos:
 *   /usr/bin/php /home/<usuario>/public_html/cron/consultar_pix.php
 * O endereço do site, usado nos links dos e-mails, vem de 'site' em config/sicoob.php.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/../includes/funcoes.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/inscricoes.php';
require_once __DIR__ . '/../includes/pagamento.php';
require_once __DIR__ . '/../includes/email_pagamento.php';
require_once __DIR__ . '/../includes/pedidos.php';

$cfg = sicoob_config();
if ($cfg === null) {
    echo "Pix do Sicoob não configurado (config/sicoob.php): nada a consultar.\n";
    exit(0);
}
if ($cfg['site'] === '') {
    fwrite(STDERR, "config/sicoob.php sem 'site' (ex.: 'site' => 'https://lionsclubecornelio.com'): sem ele os e-mails sairiam com link quebrado.\n");
    exit(1);
}

try {
    $pdo = db();
    // Uma tarefa por vez: se a anterior ainda está rodando (Sicoob lento), esta sai sem fazer nada
    if ((int) $pdo->query("SELECT GET_LOCK('pedal_solidario_cron_pix', 0)")->fetchColumn() !== 1) {
        echo "consultadas 0, pagas 0 (outra execução em andamento)\n";
        exit(0);
    }
    try {
        // Pedidos da loja vencidos viram expirados (as inscrições já expiram ao abrir o banco, em db())
        try {
            pedidos_expirar($pdo);
        } catch (Throwable $e) {
            error_log('Pedal Solidário – expiração dos pedidos: ' . $e->getMessage());
        }
        $r = pagamento_consultar_pendentes($pdo, $cfg, vagas_por_modalidade(evento()), $cfg['site'], email_config());
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('pedal_solidario_cron_pix')");
    }
} catch (Throwable $e) {
    error_log('Pedal Solidário – tarefa do Pix: ' . $e->getMessage());
    fwrite(STDERR, 'Falhou: ' . $e->getMessage() . "\n");
    exit(1);
}

echo 'consultadas ' . $r['consultadas'] . ', pagas ' . $r['pagas'] . "\n";
exit(0);
