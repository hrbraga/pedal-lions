<?php
/**
 * DADOS DO EVENTO (valores padrão)
 * Tudo que aparece no site (datas, valores, rotas, programação, FAQ) parte daqui.
 * Depois que alguém salvar em Painel → Dados do Evento, os valores salvos lá valem por cima destes;
 * a partir daí, mude pelo painel. Este arquivo continua valendo se o banco de dados estiver fora do ar.
 * As datas exibidas (14/03/2027 e "Domingo, 14 de março de 2027") são calculadas de data_iso.
 *
 * Itens marcados com "A confirmar" ainda precisam ser definidos pela organização.
 */
$taxa_pct = 10; // taxa de administração (%), cobrada sobre o valor da inscrição (não inclui a camiseta)

return [

    'nome'         => '2º Pedal Solidário',
    'organizador'  => 'Lions Clube de Cornélio Procópio',
    'cidade'       => 'Cornélio Procópio',
    'uf'           => 'PR',
    'data_iso'     => '2027-03-14',
    'data_curta'   => '14/03/2027',
    'data_extenso' => 'Domingo, 14 de março de 2027',
    'local_largada' => 'Bosque Municipal de Cornélio Procópio',

    // Inscrições: fecham sozinhas depois do prazo (vale até o fim do dia) ou quando as vagas acabam.
    // Para mudar o prazo ou o número de vagas, altere só os dois valores abaixo.
    'inscricoes_prazo_iso' => '2027-03-12',  // último dia (AAAA-MM-DD); '' = sem prazo
    'inscricoes_vagas'     => 300,           // vagas da BIKE; ocupam vaga as inscrições pagas e pendentes (canceladas liberam); 0 = sem limite
    'inscricoes_vagas_corrida' => 0,         // vagas da CORRIDA (mesma regra); 0 = sem limite
    // Abertas, com início programado: antes do dia e hora abaixo, o site mostra "Início das Inscrições: …" e não aceita
    // inscrição; no minuto marcado, abrem sozinhas. false = fechadas ("As inscrições ainda não estão abertas.").
    'inscricoes_abertas' => true,
    'inscricoes_inicio'  => '2026-12-01T12:00',
    // Lista pública de inscritos (página Inscritos, só pagas): liberada pelo painel em Dados do Evento → Inscrições.
    'lista_inscritos_publica' => false,  // AAAA-MM-DDTHH:MM (horário de Brasília); '' = sem início programado

    // Contatos exibidos no rodapé e no FAQ.
    'contato' => [
        'email'    => 'pebaaobruto@gmail.com',
        'whatsapp' => '(43) 99675-9480',
        'instagram' => '',                        // Ex.: https://instagram.com/seuperfil
        // Link de convite do grupo de WhatsApp (atalho na home). Vazio = o atalho não aparece.
        'grupo_whatsapp' => 'https://chat.whatsapp.com/HyYQvEQrZI3EgD4SsUKgoY?s=sw&p=a&mlu=4&ilr=4',
    ],

    // Patrocinadores: agora são cuidados no painel (Dados do Evento → Patrocinadores): enviar, trocar, ordenar e excluir.
    // Enquanto nada for salvo lá, o site mostra os logos da pasta assets/img/patrocinadores/ com nome e link abaixo
    // (formato antigo, pelo NOME DO ARQUIVO). Exemplo:
    //   '01-empresa-x.png' => ['nome' => 'Empresa X', 'url' => 'https://www.empresax.com.br'],
    'patrocinadores_info' => [
    ],

    // Taxa de administração: calculada sobre o valor CHEIO da inscrição (o cupom não a reduz).
    // A camiseta é isenta. Para mudar o percentual, altere $taxa_pct no topo deste arquivo.
    'taxa_administracao' => [
        'percentual' => $taxa_pct,
    ],

    // Camiseta oficial (compra opcional, à parte da inscrição)
    'camiseta' => [
        // Modelos e preços (escolhidos na inscrição). Depois do primeiro Salvar no painel, valem os de Dados do Evento.
        // 'comissao' => false nos modelos que o fornecedor não paga comissão (ex.: camiseta da corrida)
        'modelos'    => [
            ['slug' => 'curta', 'nome' => 'Manga curta', 'valor' => 130.00, 'comissao' => true],
            ['slug' => 'longa', 'nome' => 'Manga longa', 'valor' => 150.00, 'comissao' => true],
        ],
        // Comissão (%) que o fornecedor repassa ao clube sobre as camisetas vendidas
        'comissao_pct' => 10,
        // Último dia para comprar (inclusive). Para alterar, mude apenas esta data (AAAA-MM-DD).
        'prazo_iso'  => '2027-02-20',
        'tamanhos'   => ['PP', 'P', 'M', 'G', 'GG', 'XG', 'XXG'],
        // Coloque os arquivos em assets/img/ com estes nomes. Enquanto não existirem, aparece um aviso no lugar.
        'arte'       => 'camiseta.png',
        'tabela'     => 'tabela-tamanhos.png',
    ],

    // Loja do evento (camisetas avulsas e outros produtos); os produtos são cadastrados em Dados do Evento
    'loja' => ['ativa' => false, 'produtos' => []],

    // Modalidades e valores
    'categorias' => [
        [
            'slug'   => 'rachao',
            'nome'   => 'Rachão',
            'valor'  => 70.00,
            'resumo' => 'Categoria competitiva, com premiação até o 5º colocado geral.',
            'modalidade' => 'bike',
        ],
        [
            'slug'   => 'hard',
            'nome'   => 'Hard',
            'valor'  => 60.00,
            'resumo' => 'Percurso mais longo e exigente, para quem já pedala com frequência.',
            'modalidade' => 'bike',
        ],
        [
            'slug'   => 'light',
            'nome'   => 'Light',
            'valor'  => 60.00,
            'resumo' => 'Percurso mais curto e tranquilo, para pedalar em ritmo leve.',
            'modalidade' => 'bike',
        ],
        [
            'slug'   => 'ebike-hard',
            'nome'   => 'E-bike Hard',
            'valor'  => 60.00, // A confirmar: valor da categoria E-bike
            'resumo' => 'Bicicletas elétricas no percurso Hard.',
            'modalidade' => 'bike',
        ],
    ],

    // Premiações
    'premiacoes' => [
        [
            'titulo' => 'Rachão',
            'regra'  => '1º ao 5º lugar geral, masculino e feminino',
            'premio' => 'Troféu do 1º ao 5º; em dinheiro, no masculino e no feminino: 1º R$ 250,00, 2º R$ 150,00 e 3º R$ 100,00',
            'modalidade' => 'bike',
        ],
        [
            'titulo' => 'Hard e Light',
            'regra'  => '1º ao 5º lugar geral, masculino e feminino',
            'premio' => 'Troféu',
            'modalidade' => 'bike',
        ],
        [
            'titulo' => 'E-bikes Hard',
            'regra'  => '1º ao 3º lugar geral, masculino e feminino',
            'premio' => 'Troféu',
            'modalidade' => 'bike',
        ],
        [
            'titulo' => 'Maiores equipes',
            'regra'  => '1º ao 3º lugar',
            'premio' => 'Troféu',
            'modalidade' => 'bike',
        ],
    ],

    // Rotas (distâncias e altimetria ainda não definidas)
    'rotas' => [
        [
            'nome'       => 'Light',
            'distancia'  => '24 km',
            'altimetria' => '490 m',
            'descricao'  => 'Percurso para pedalar em ritmo leve, aberto a quem está começando.',
            
            'mapa_embed' => <<<'HTML'

<div class="strava-embed-placeholder" data-embed-type="route" data-embed-id="3456356447837639954" data-full-width="true" data-style="standard" data-map-hash="11.95/-23.19164/-50.59554" data-from-embed="true" data-token="15S0cgPwjMxxv8HRKnFsKR5iP-Nu139ZdaQhXPnC5UI"></div><script src="https://strava-embeds.com/embed.js"></script>


HTML,
            'mapa_url'   => '',
        ],
        [
            'nome'       => 'Hard / Rachão / E-bikes',
            'distancia'  => '42 km',
            'altimetria' => '860 m',
            'descricao'  => 'Percurso mais longo e com maior exigência física.',
            'mapa_embed' => <<<'HTML'

<div class="strava-embed-placeholder" data-embed-type="route" data-embed-id="3456363824372913536" data-full-width="true" data-style="standard" data-from-embed="false" data-token="l13f0AIscPIsA_34ehX9L-n_FDQqmDkEVxv70Sxa3rc"></div><script src="https://strava-embeds.com/embed.js"></script>
HTML,
            'mapa_url'   => 'https://www.strava.com/routes/3456363824372913536',
        ],
    ],

    // Programação (horários a definir pela organização)
    'programacao' => [
        ['hora' => '6:00', 'titulo' => 'Retirada de kits',           'desc' => 'Apresente um documento com foto e o comprovante de inscrição.'],
        ['hora' => '6:30', 'titulo' => 'Café da Manhã',   'desc' => 'Chegada dos participantes, check-in e aquecimento.'],
        ['hora' => '7:15', 'titulo' => 'Briefing de segurança',      'desc' => 'Orientações sobre o percurso, sinalização e pontos de apoio.'],
        ['hora' => '7:30', 'titulo' => 'Largada Rachão',             'desc' => ''],
        ['hora' => '7:40', 'titulo' => 'Largada Hard e E-bikes',     'desc' => ''],
        ['hora' => '7:50', 'titulo' => 'Largada Light',              'desc' => ''],
        ['hora' => '10:30', 'titulo' => 'Sorteios', 'desc' => 'Sorteio de Brindes para os participantes que completarem o percurso.'],
        ['hora' => '10:45', 'titulo' => 'Premiação',                  'desc' => 'Entrega de troféus e premiações por categoria e equipes.'],
        ['hora' => '12:00', 'titulo' => 'Encerramento',                  'desc' => 'Finalização do evento e agradecimentos aos participantes.'],

    ],

    // Regulamentos (página Regulamentos). Depois do primeiro Salvar no painel, valem os textos de Dados do Evento.
    // Formato: "## Título", linhas com "- " viram lista, **negrito**, linha em branco separa parágrafos.
    // Marcadores: [nome] [organizador] [data] [cidade] [uf] [local_largada] [email] [taxa] [inscricoes_prazo];
    // [categorias] e [premiacoes] sozinhos numa linha listam os da modalidade.
    'regulamentos' => [
        'bike' => <<<'TXT'
**Minuta para revisão.** Os textos dos itens 9 a 11 (termo de responsabilidade, uso de imagem e proteção de dados) ainda passarão por revisão jurídica.

## 1. O evento
O [nome] é um evento de ciclismo de caráter solidário, promovido pelo [organizador], que acontecerá em [data], em [cidade], [uf]. Local de largada: [local_largada].

## 2. Categorias
[categorias]
O evento não é uma prova de velocidade em via fechada. Os percursos são inteiramente em estrada de terra.

## 3. Inscrição e pagamento
- A inscrição é feita exclusivamente pelo site oficial do evento.
- A inscrição só é efetivada após a confirmação do pagamento. Enquanto o pagamento não for confirmado, a inscrição fica pendente e não garante vaga nem kit.
- Sobre o valor da inscrição incide taxa de administração de [taxa], somada ao pagamento. Eventual cupom de desconto abate apenas o valor da inscrição, sem alterar a taxa, exceto quando o cupom cobre 100% da inscrição: nesse caso a taxa também é isenta. A camiseta, quando adquirida, não tem taxa nem desconto.
- O participante é responsável por informar dados corretos. Os dados informados serão usados para a organização do evento e a classificação.
- [inscricoes_prazo]

## 4. Cancelamento e transferência
- Não há reembolso do valor pago.
- Em caso de tempo severo, o evento poderá ser transferido para outra data, a ser definida e divulgada na semana do evento. As inscrições continuam válidas para a nova data.
- A inscrição pode ser transferida para outra pessoa até 12/03/2027, mediante solicitação à organização.

## 5. Idade mínima e menores de idade
Não há idade mínima. Menores de 18 anos só poderão participar com autorização expressa, por escrito, assinada pelo pai, pela mãe ou pelo responsável legal, entregue na retirada do kit.

## 6. Equipamentos e segurança
- O uso de capacete é obrigatório durante todo o percurso.
- A bicicleta deve estar em boas condições, com freios e pneus funcionando.
- É dever do participante respeitar a sinalização, as orientações da organização e a legislação de trânsito.
- Recomenda-se levar água, documento e o contato de emergência.
- Todos os participantes com inscrição confirmada contam com seguro atleta durante o evento, incluído no kit.
- Bicicletas elétricas participam somente na categoria E-bike Hard. Não há regras de potência para as e-bikes.

## 7. Retirada do kit
A retirada é feita mediante documento com foto e comprovante de inscrição. Local, datas e horários serão divulgados na página de Programação.

O kit é composto por placa de identificação, pulseira, abraçadeiras (fita Hellermann) para fixar a placa, gel energético, brindes e seguro atleta. A camiseta oficial não faz parte do kit: ela é opcional e adquirida à parte, no momento da inscrição.

## 8. Classificação e premiação
[premiacoes]
A cronometragem será feita manualmente por duas equipes da organização. Em caso de empate, vence quem tiver o melhor tempo na subida do Bosque. Para a premiação por equipes, todos os integrantes devem informar o mesmo nome de equipe na inscrição.

## 9. Termo de responsabilidade
Ao se inscrever, o participante declara que:
- está em boas condições de saúde e apto à prática de ciclismo na distância e na categoria escolhidas, e que foi orientado a fazer avaliação médica prévia;
- conhece os riscos da atividade, como quedas, terreno irregular, estrada de terra, poeira ou lama e mudanças de clima, e participa por livre e espontânea vontade;
- é responsável pelo próprio equipamento, inclusive pelo uso do capacete e pelas condições da bicicleta;
- vai respeitar a legislação de trânsito, a sinalização e as orientações da organização, e sabe que pode ser retirado do percurso em caso de comportamento que coloque em risco a si ou aos outros;
- autoriza a organização a providenciar atendimento de primeiros socorros e, se necessário, remoção para atendimento médico.

Nos limites da lei, a organização, os patrocinadores e os apoiadores não se responsabilizam por acidentes, danos ou problemas de saúde decorrentes do descumprimento deste regulamento, das leis de trânsito ou de condição de saúde não informada, nem por perda, furto ou dano de equipamentos e objetos pessoais.

No caso de participante menor de 18 anos, este termo é assumido pelo pai, pela mãe ou pelo responsável legal que assina a autorização.

## 10. Uso de imagem
O participante autoriza, de forma gratuita e sem limite de prazo ou de território, o uso de sua imagem, nome e voz captados em fotos, vídeos e transmissões do evento. O uso se destina à divulgação do evento e de suas próximas edições, das ações do [organizador] e dos patrocinadores e apoiadores, em site, redes sociais, imprensa e material impresso.

O participante não terá direito a remuneração por esse uso. Ele pode pedir a retirada de uma publicação específica dos canais da organização pelos contatos oficiais do evento.

## 11. Proteção de dados (LGPD)
O [organizador] é o responsável pelos dados pessoais coletados na inscrição e os trata conforme a Lei Geral de Proteção de Dados (Lei 13.709/2018).
- **Dados coletados:** nome, CPF, data de nascimento, sexo, e-mail, telefone, cidade e estado, categoria, equipe, tamanho da camiseta, contato de emergência e, se informadas, observações de saúde.
- **Para que são usados:** realizar e confirmar a inscrição, processar o pagamento, identificar o participante na retirada do kit, organizar as largadas, divulgar a classificação, comunicar informações do evento e prestar atendimento em caso de emergência.
- **Dados de saúde:** são dados sensíveis, usados apenas para o atendimento em caso de emergência, com acesso restrito à organização.
- **Resultados:** nome, categoria, equipe e colocação podem ser publicados na classificação e na premiação.
- **Compartilhamento:** os dados não são vendidos. São compartilhados apenas com a empresa que processa os pagamentos, na medida necessária, e com autoridades, quando exigido por lei.
- **Guarda:** os dados ficam em ambiente protegido, com acesso restrito à organização, e são mantidos por até 12 meses após o evento, salvo o que precisar ser guardado por mais tempo para cumprir obrigações legais, como os registros de pagamento.
- **Seus direitos:** o participante pode pedir acesso, correção, exclusão ou informações sobre o uso dos seus dados pelo e-mail [email]. A exclusão antes do evento implica o cancelamento da inscrição, sem reembolso.
- **Cookies:** o site usa apenas os cookies necessários ao seu funcionamento. A página de rotas exibe mapas do Strava, que seguem a política de privacidade do próprio Strava.
- **Foto do “Eu vou!”:** a foto usada para montar a imagem “Eu vou!” não é enviada ao site; ela é processada apenas no aparelho do participante.

## 12. Casos omissos
Situações não previstas neste regulamento serão decididas pela comissão organizadora do evento.
TXT,
        'corrida' => <<<'TXT'
**Minuta para revisão.** Este texto ainda será substituído pelo regulamento oficial da corrida.

## 1. A prova
A Corrida 5 km acontece junto com o [nome], promovido pelo [organizador], em [data], em [cidade], [uf]. Local de largada: [local_largada]. É uma corrida de rua de 5 km, de caráter solidário.

## 2. Categoria e valor
[categorias]
Por causa dos horários, não é possível se inscrever na corrida e no pedal ao mesmo tempo.

## 3. Inscrição e pagamento
- A inscrição é feita exclusivamente pelo site oficial do evento.
- A inscrição só é efetivada após a confirmação do pagamento. Enquanto o pagamento não for confirmado, a inscrição fica pendente e não garante vaga nem kit.
- Sobre o valor da inscrição incide taxa de administração de [taxa], somada ao pagamento. Eventual cupom de desconto abate apenas o valor da inscrição, sem alterar a taxa, exceto quando o cupom cobre 100% da inscrição: nesse caso a taxa também é isenta. A camiseta, quando adquirida, não tem taxa nem desconto.
- O participante é responsável por informar dados corretos, principalmente a data de nascimento, que define a faixa etária.
- [inscricoes_prazo]

## 4. Cancelamento e transferência
- Não há reembolso do valor pago.
- Em caso de tempo severo, o evento poderá ser transferido para outra data, a ser definida e divulgada na semana do evento. As inscrições continuam válidas para a nova data.
- A inscrição pode ser transferida para outra pessoa até 12/03/2027, mediante solicitação à organização.

## 5. Faixas etárias
Os corredores são distribuídos automaticamente, pela idade completa no dia da prova, nas faixas: Sub-15 a 25, 26 a 35, 36 a 45, 46 a 55 e 56 anos ou mais, separadas em masculino e feminino. Menores de 15 anos podem participar e entram na faixa Sub-15 a 25.

Menores de 18 anos só poderão participar com autorização expressa, por escrito, assinada pelo pai, pela mãe ou pelo responsável legal, entregue na retirada do kit.

## 6. Segurança
- É dever do participante respeitar o percurso, a sinalização e as orientações da organização.
- Recomenda-se levar água, documento e o contato de emergência.
- Todos os participantes com inscrição confirmada contam com seguro atleta durante o evento, incluído no kit.

## 7. Retirada do kit
A retirada é feita mediante documento com foto e comprovante de inscrição. Local, datas e horários serão divulgados na página de Programação. A camiseta oficial não faz parte do kit: ela é opcional e adquirida à parte, no momento da inscrição.

## 8. Classificação e premiação
[premiacoes]

## 9. Termo de responsabilidade
Ao se inscrever, o participante declara que:
- está em boas condições de saúde e apto à prática de corrida na distância escolhida, e que foi orientado a fazer avaliação médica prévia;
- conhece os riscos da atividade, como quedas, terreno irregular e mudanças de clima, e participa por livre e espontânea vontade;
- vai respeitar a sinalização e as orientações da organização, e sabe que pode ser retirado do percurso em caso de comportamento que coloque em risco a si ou aos outros;
- autoriza a organização a providenciar atendimento de primeiros socorros e, se necessário, remoção para atendimento médico.

Nos limites da lei, a organização, os patrocinadores e os apoiadores não se responsabilizam por acidentes, danos ou problemas de saúde decorrentes do descumprimento deste regulamento ou de condição de saúde não informada, nem por perda, furto ou dano de objetos pessoais.

No caso de participante menor de 18 anos, este termo é assumido pelo pai, pela mãe ou pelo responsável legal que assina a autorização.

## 10. Uso de imagem e proteção de dados
Valem para a corrida as mesmas regras de uso de imagem e de proteção de dados (LGPD) descritas no regulamento do pedal, nos itens 10 e 11.

## 11. Casos omissos
Situações não previstas neste regulamento serão decididas pela comissão organizadora do evento.
TXT,
    ],

    // Perguntas frequentes
    'faq' => [
        [
            'p' => 'Quem pode participar?',
            'r' => 'Qualquer pessoa que consiga completar o percurso da categoria escolhida. Menores de 18 anos precisam de autorização assinada pelo responsável (veja o regulamento).',
        ],
        [
            'p' => 'Qual categoria devo escolher?',
            'r' => 'Se você está começando ou prefere pedalar sem pressa, escolha a Light. A Hard é mais longa e exigente. O Rachão é a categoria competitiva. Bicicletas elétricas participam na categoria E-bike Hard.',
        ],
        [
            'p' => 'Quanto custa a inscrição?',
            'r' => 'R$ 60,00 para Hard e Light e R$ 70,00 para o Rachão. Sobre o valor da inscrição incide uma taxa de administração de ' . $taxa_pct . '%, somada no pagamento. A camiseta é opcional, em manga curta ou manga longa (o preço de cada modelo aparece na página de inscrição), e não tem taxa nem desconto. O resumo da página de inscrição mostra o total exato.',
        ],
        [
            'p' => 'Minha inscrição já está confirmada depois de preencher o formulário?',
            'r' => 'Não. A inscrição só é efetivada após a confirmação do pagamento. Enquanto isso, ela fica com o status pendente.',
        ],
        [
            'p' => 'Como e quando retiro meu kit?',
            'r' => 'As informações de local e horário da retirada serão divulgadas na página de Programação e enviadas por e-mail aos inscritos com pagamento confirmado.',
        ],
        [
            'p' => 'O capacete é obrigatório?',
            'r' => 'Sim. O uso de capacete durante todo o percurso é obrigatório. Consulte o regulamento para os demais itens de segurança.',
        ],
        [
            'p' => 'Posso participar com bicicleta elétrica?',
            'r' => 'Sim, na categoria E-bike Hard, que tem classificação e premiação próprias.',
        ],
        [
            'p' => 'Como funciona a premiação por equipes?',
            'r' => 'As três maiores equipes recebem premiação. Para contar para a sua equipe, informe o mesmo nome de equipe no momento da inscrição.',
        ],
        [
            'p' => 'Posso transferir ou cancelar minha inscrição?',
            'r' => 'Não há reembolso do valor pago. A inscrição pode ser transferida para outra pessoa até 12/03/2027, mediante solicitação à organização.',
        ],
        [
            'p' => 'O que acontece em caso de chuva?',
            'r' => 'Em caso de tempo severo, o evento poderá ser transferido para outra data, a ser definida e divulgada na semana do evento pelos canais oficiais. As inscrições continuam válidas para a nova data.',
        ],
        [
            'p' => 'Para onde vai o valor arrecadado?',
            'r' => 'O pedal é uma ação solidária promovida pelo Lions Clube de Cornélio Procópio. A destinação do valor arrecadado será informada aqui. A confirmar.',
        ],
    ],
];
