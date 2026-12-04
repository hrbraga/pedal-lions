<?php
/**
 * Antigo aviso (webhook) do Mercado Pago. O pagamento agora é só por Pix do Sicoob, confirmado por consulta
 * (página de pagamento e cron/consultar_pix.php); este endereço ainda está cadastrado no painel do Mercado Pago,
 * então só responde 200 para eles não ficarem tentando de novo. Não processa nada.
 */
header('Content-Type: application/json');
http_response_code(200);
echo json_encode(['ok' => true]);
