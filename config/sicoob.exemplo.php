<?php
/**
 * MODELO da configuração do Sicoob (pagamento das inscrições por Pix, API Pix do Banco Sicoob).
 *
 * Copie este arquivo para config/sicoob.php e preencha. O sicoob.php NÃO vai para o git
 * (as credenciais ficam só no servidor).
 *
 * Onde achar:
 *   - client_id: portal de desenvolvedores do Sicoob (developers.sicoob.com.br) → sua aplicação →
 *     "Client ID" (Consumer Key). Ative nela as APIs Pix (cob.read, cob.write, pix.read).
 *   - certificado e senha: o certificado digital da aplicação, arquivo .pfx (P12), e a senha dele,
 *     emitidos/cadastrados no Internet Banking Sicoob (Pix API) ou no portal. Guarde o .pfx FORA da
 *     pasta pública (fora de public_html), por exemplo /home/usuario/certificados/sicoob.pfx, e
 *     informe o caminho completo abaixo.
 *   - chave_pix: a chave Pix da conta que recebe (CNPJ, e-mail, telefone ou chave aleatória),
 *     exatamente como cadastrada no Sicoob.
 * Sem este arquivo o site funciona como antes: não há pagamento por Pix pelo Sicoob.
 */
return [
    'client_id'   => '00000000-0000-0000-0000-000000000000',
    'certificado' => '/home/usuario/certificados/sicoob.pfx',
    'senha'       => 'senha-do-certificado',
    'chave_pix'   => 'chave-pix-da-conta',
    // Endereço do site, sem barra no fim. A tarefa agendada (cron/consultar_pix.php) usa nos links dos
    // e-mails de confirmação; sem ele a tarefa não roda.
    'site'        => 'https://lionsclubecornelio.com',
    // Só mude se o Sicoob orientar (ex.: ambiente de testes/sandbox). Padrões abaixo:
    // 'api'  => 'https://api.sicoob.com.br/pix/api/v2',
    // 'auth' => 'https://auth.sicoob.com.br/auth/realms/cooperado/protocol/openid-connect/token',
];
