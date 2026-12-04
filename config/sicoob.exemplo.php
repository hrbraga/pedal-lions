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
 *
 * Certificado A1 (ICP-Brasil) que não abre: muitos .pfx vêm cifrados com o algoritmo antigo RC2-40,
 * que o OpenSSL 3 (o da hospedagem) recusa — o token falha com "falha de conexão/certificado: ...".
 * Converta o .pfx para PEM no seu computador (pede a senha do .pfx; a segunda também pede uma
 * senha nova para a chave, que vai em 'senha'):
 *     openssl pkcs12 -legacy -in certificado.pfx -out cert.pem -clcerts -nokeys
 *     openssl pkcs12 -legacy -in certificado.pfx -nocerts -out chave.pem
 * (num OpenSSL 1.1, antigo, a opção -legacy não existe: rode sem ela)
 * Suba cert.pem e chave.pem para fora da pasta pública e preencha 'certificado_pem' e 'chave_pem'
 * (com os dois preenchidos, 'certificado' é ignorado). Padrão continua sendo o .pfx em 'certificado'.
 * Sem este arquivo o site funciona como antes: não há pagamento por Pix pelo Sicoob.
 */
return [
    'client_id'   => '00000000-0000-0000-0000-000000000000',
    'certificado' => '/home/usuario/certificados/sicoob.pfx',
    'senha'       => 'senha-do-certificado', // do .pfx ou, no modo PEM, da chave.pem
    // Alternativa ao .pfx (ver acima): os dois arquivos PEM. Deixe comentado para usar o .pfx.
    // 'certificado_pem' => '/home/usuario/certificados/cert.pem',
    // 'chave_pem'       => '/home/usuario/certificados/chave.pem',
    'chave_pix'   => 'chave-pix-da-conta',
    // Endereço do site, sem barra no fim. A tarefa agendada (cron/consultar_pix.php) usa nos links dos
    // e-mails de confirmação; sem ele a tarefa não roda.
    'site'        => 'https://lionsclubecornelio.com',
    // Endereços da API de produção do Sicoob. Não mude: o sandbox do Sicoob não é só trocar estes
    // endereços (usa outro client_id, outras URLs e regras próprias, documentadas no portal de
    // desenvolvedores). Para testar sem dinheiro de verdade use o "Pix de teste" (R$ 0,01) do painel.
    // 'api'  => 'https://api.sicoob.com.br/pix/api/v2',
    // 'auth' => 'https://auth.sicoob.com.br/auth/realms/cooperado/protocol/openid-connect/token',
];
