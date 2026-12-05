# 2º Pedal Solidário – Lions Clube de Cornélio Procópio

## Como rodar no XAMPP
1. Copie a pasta `pedal-solidario` para `C:\xampp\htdocs\`.
2. Abra o XAMPP Control Panel e inicie o **Apache** (e o **MySQL**, a partir da Etapa 2).
3. Acesse http://localhost/pedal-solidario/

## Banco de dados (Etapa 2)
1. Inicie Apache e MySQL no XAMPP.
2. Abra http://localhost/phpmyadmin → crie o banco `pedal_solidario` (agrupamento `utf8mb4_unicode_ci`) → selecione-o → aba **Importar** → escolha `database/schema.sql` → **Importar**.
3. Copie `config/banco.exemplo.php` para `config/banco.php` (no XAMPP: usuário `root`, senha vazia, `debug` true). O `banco.php` não vai para o git.
4. Faça uma inscrição de teste e veja a tabela `inscricoes` no phpMyAdmin.

## Painel administrativo (Etapa 4)
1. Acesse http://localhost/pedal-solidario/admin/
2. No primeiro acesso, cadastre o usuário e a senha (mínimo de 10 caracteres). Essa tela se desativa sozinha depois.
3. Em **Administradores** você cria e remove usuários, altera a sua senha e redefine a de outra pessoa.
4. No painel: resumo, busca e filtros, detalhe de cada inscrito, confirmação manual de pagamento, camisetas por tamanho e exportação em CSV (Excel).

## Cupons de desconto
- Painel → **Cupons**: cria cupons (nome, código, % ou valor fixo, quantidade), edita, ativa/desativa e vê quem usou cada um.
- O desconto vale só para a inscrição, nunca para a camiseta.
- O banco se atualiza sozinho na primeira visita (tabelas/colunas dos cupons); o `schema.sql` já inclui tudo para instalações novas.

## Avatar "Eu vou!"
- Página `avatar.php` (menu **Eu vou!**, botão na home e chamada após a inscrição): a pessoa escolhe uma foto,
  ajusta atrás da moldura e compartilha ou baixa em **Feed 1:1** (1080×1080) ou **Stories 9:16** (1080×1920).
- Tudo acontece no navegador: a foto não é enviada ao servidor.
- Molduras: `assets/img/avatar/moldura-1x1.png` e `assets/img/avatar/moldura-9x16.png`. Devem ser PNG **com
  transparência real** no recorte, em 1080×1080 e 1080×1920. Para trocar a arte, substitua os arquivos mantendo os nomes.
- Testes dos cálculos de ajuste: `node --test` na raiz do projeto.

## Dados do Evento (painel)
- Painel → **Dados do Evento**: edita data, local, contatos, inscrições (prazo, vagas, taxa), camiseta, categorias,
  premiações, rotas, programação, perguntas frequentes e nome/link dos patrocinadores. O texto do regulamento continua em `regulamento.php`.
- Cada "Salvar" grava uma versão (tabela `evento_versoes`, criada sozinha); o **Histórico** guarda as 50 mais recentes e permite restaurar.
- `config/evento.php` passa a ser só o valor padrão: depois do primeiro "Salvar" no painel, valem os dados salvos.
  Se o banco estiver fora do ar, o site usa o arquivo.
- Mapas: cole o link da rota no Strava ou o código de incorporação; o site guarda só os dados da rota e monta o mapa.
- Categorias com inscritos não podem ser excluídas (podem ser renomeadas e ter o valor alterado).
- Testes: `php tests/evento_dados_test.php` e `php tests/evento_validar_test.php`.

## Mapas das rotas (Strava)
Pelo painel (Dados do Evento → Rotas) basta colar o link da rota. O método abaixo, direto no arquivo, continua valendo enquanto nada for salvo no painel.
No Strava: página da rota → menu "..." → **Embed** → copiar o código. Cole em `config/evento.php`, no campo `mapa_embed` da rota,
entre as linhas `<<<'HTML'` e `HTML,`.

## Publicar na Hostinger (Git pelo hPanel)
1. **PHP:** hPanel → Avançado → Configuração do PHP → versão **8.2** ou mais nova.
2. **Banco:** hPanel → Bancos de dados → Bancos de dados MySQL → crie banco e usuário (anote os nomes com prefixo e a senha).
   Depois, phpMyAdmin → escolha o banco → **Importar** → `database/schema.sql`.
3. **Código:** hPanel → Avançado → Git → repositório `git@github.com:hrbraga/pedal-lions.git`, branch `main`,
   pasta em branco (= `public_html`, que precisa estar vazia). Se o repositório for privado, copie a chave SSH que o hPanel
   mostra e cadastre no GitHub em Settings → Deploy keys (só leitura). Para atualizar: botão **Implantar** (ou ative a implantação automática).
4. **Conexão:** Gerenciador de Arquivos → `public_html/config/` → crie `banco.php` copiando `banco.exemplo.php` e preencha
   com os dados do passo 2 (`debug` false). Como ele não está no git, as atualizações não o apagam.
   **E-mail:** crie também `email.php` copiando `email.exemplo.php` e coloque a senha da caixa (hPanel → E-mails).
   Sem ele, o site não envia o aviso de pagamento confirmado (o painel mostra "e-mail não configurado").
   **Sicoob:** crie `sicoob.php` copiando `sicoob.exemplo.php` (veja "Pagamento (Sicoob Pix)" abaixo).
5. **HTTPS:** hPanel → Segurança → SSL → instale o certificado grátis e ative "Forçar HTTPS".
6. **Primeiro administrador:** abra `https://SEU-DOMINIO/admin/` → cadastre usuário e senha (a tela se desativa depois).
7. **Inscrições:** começam fechadas ("As inscrições ainda não estão abertas."). Abra no painel em Dados do Evento → Inscrições.
8. **Conferir a proteção:** `https://SEU-DOMINIO/.git/config`, `/database/schema.sql`, `/config/banco.php`, `/config/email.php` e `/config/sicoob.php` devem dar
   "não encontrado" (404). O `.htaccess` da raiz cuida disso; o de `uploads/` só deixa abrir imagens.
9. **Logos enviados pelo painel** ficam em `uploads/patrocinadores/` (fora do git): a pasta precisa existir com permissão de
   escrita (o site a cria sozinho) e deve ser mantida ao mudar de hospedagem. Depois de enviar um logo, abra-o no navegador para conferir.
## Pagamento (Sicoob Pix)
O atleta paga com Pix num modal logo depois de se inscrever (QR Code e "copia e cola"). Não há cartão: só Pix, pela API do Sicoob.
O Sicoob não avisa o site: a confirmação é por consulta. A página de pagamento consulta sozinha enquanto está aberta, e a tarefa
agendada `cron/consultar_pix.php` consulta as pendentes a cada 5 minutos. Ao confirmar, a inscrição vira paga, o e-mail de
confirmação sai e o valor entra no Financeiro. Quem não paga em **6 horas** (`PAGAMENTO_PRAZO_HORAS` em `includes/pagamento.php`)
fica "Não paga (expirada)": a vaga, o CPF e o cupom são liberados.
1. **Credenciais:** em `config/`, copie `sicoob.exemplo.php` para `sicoob.php` (fora do git) e preencha `client_id`, `certificado`
   (caminho completo do .pfx), `senha`, `chave_pix` e `site` (endereço do site, sem barra no fim; a tarefa agendada precisa dele).
   `api` e `auth` são os de produção e não mudam (o sandbox do Sicoob não é só trocar esses endereços). Nunca coloque
   credenciais no git nem em conversas.
2. **Certificado:** guarde o arquivo .pfx **fora de `public_html`**, por exemplo em `/home/<usuario>/sicoob/` (Gerenciador de
   Arquivos → suba o arquivo nessa pasta) e use esse caminho em `certificado`. Certificado A1 ICP-Brasil cifrado com o
   algoritmo antigo RC2-40 não abre no OpenSSL 3 (o Pix falha com "falha de conexão/certificado"): converta-o para PEM com
   `openssl pkcs12 -legacy -in certificado.pfx -out cert.pem -clcerts -nokeys` e
   `openssl pkcs12 -legacy -in certificado.pfx -nocerts -out chave.pem`, suba os dois arquivos para a mesma pasta e preencha
   `certificado_pem` e `chave_pem` (em `senha`, a senha escolhida para a chave.pem). Os dois PEM preenchidos valem no lugar do .pfx.
   Num OpenSSL 1.1 (antigo) a opção `-legacy` não existe: rode os mesmos comandos sem ela.
3. **Tarefa agendada:** hPanel → Avançado → Cron Jobs → a cada 5 minutos, comando
   `/usr/bin/php /home/<usuario>/domains/<dominio>/public_html/cron/consultar_pix.php`
   (em "Ver saída" aparece o resumo: consultadas e pagas).
4. **Testar:** faça uma inscrição de valor baixo, pague o Pix e confira que a página muda sozinha para "paga".
5. **Tarifas:** se o Sicoob cobrar tarifa pelo Pix, lance em Financeiro como lançamento manual (o site não calcula tarifas).
   **Devoluções:** um Pix devolvido depois da confirmação não é detectado automaticamente; trate à mão no painel (cancele a
   inscrição e ajuste o Financeiro).
6. **Comissão do site:** em Dados do Evento → Camiseta, "Comissão do site (%)" (padrão 10%) e "Gera comissão" por
   modelo. Aparece no Financeiro como saída (despesa: o clube paga ao site) em "Comissão do site" (soma a das camisetas das inscrições e a dos itens da loja).
- Sem `config/sicoob.php` o site funciona como antes: inscrição pendente sem prazo e confirmação manual no painel.
- No painel: "Não paga (expirada)", a forma de pagamento ("Pix Sicoob"), o botão "Consultar agora" e alertas como
  "paga sem vaga — devolver o dinheiro" e "pagamento em duplicidade — devolver o dinheiro".
- Testes: `php tests/sicoob_test.php` e `php tests/pagamento_test.php` (usam um Sicoob falso, sem internet; precisam da extensão GD
  para o QR Code: `php -d extension=gd tests/sicoob_test.php`). No XAMPP local, habilite `extension=gd` no php.ini para o QR aparecer.

## Loja
- **Abrir a loja:** Painel → Dados do Evento → Loja: marque "Loja aberta" e cadastre os produtos (nome, valor, tamanhos, foto,
  "gera comissão"). Desligada ou fora do prazo, a loja fica fechada e o link "Loja" some do menu.
- **Prazo:** a loja fecha sozinha no mesmo prazo da camiseta (Dados do Evento → Camiseta, "vale até o fim do dia");
  sem prazo de camiseta, fica fechada. Pagamento por Pix do Sicoob, no mesmo prazo de pagamento da inscrição.
- **Retirada:** quem tem inscrição retira o pedido junto com o kit; quem não tem retira no mesmo dia e local da retirada de kits,
  com documento e o código do pedido.
- **Painel → Pedidos:** lista, detalhe, confirmar pagamento à mão e cancelar (o clube reembolsa pedido cancelado).
- **Relatórios (Pedidos → "Pedido ao fornecedor" e "Lista de retirada"):** o pedido ao fornecedor soma camisetas das inscrições e itens
  da loja por modelo e tamanho; a lista de retirada junta, por pessoa, o kit e os itens pagos (CSV e impressão).
- **Tarefa agendada:** o mesmo cron `cron/consultar_pix.php` já confere os Pix dos pedidos e expira os vencidos; nada a configurar.
- **Financeiro e Dashboard:** pedidos pagos entram no Financeiro como "Loja do evento" (e a comissão, como saída, em "Comissão do site")
  no dia do pagamento; o Dashboard mostra pedidos pagos e, só com a permissão Financeiro, o total vendido.

## Onde editar
- `config/evento.php`: datas, valores, rotas, programação, FAQ, contatos.
- Inscrições: fecham sozinhas após `inscricoes_prazo_iso` (vale até o fim do dia) ou ao atingir `inscricoes_vagas`
  (contam as pagas e as pendentes dentro do prazo; cancelar ou expirar libera a vaga). `inscricoes_abertas => false` fecha antes.
  Teste da regra: `php tests/inscricoes_test.php`.
- `assets/img/logo.png`: logo do Lions (topo, home e rodapé). Favicon: `favicon.ico` na raiz e arquivos `favicon-*.png` / `apple-touch-icon.png` em `assets/img/`.
- `assets/img/camiseta.jpg`: arte da camiseta (abre ampliada em modal).
- `assets/img/tabela-tamanhos.png`: tabela de tamanhos (abre em modal).
- Camiseta (valor, prazo, tamanhos): bloco `camiseta` em `config/evento.php`.
- `assets/img/banner.jpg`: imagem de fundo do topo da home (opcional).
- `database/schema.sql`: banco de dados (Etapa 2).

## Etapas
1. Layout e páginas (feito)
2. Gravação das inscrições no MySQL (feito)
3. Pagamento por Pix pelo Sicoob
4. Painel administrativo (feito)
5. E-mail de confirmação, LGPD e testes
