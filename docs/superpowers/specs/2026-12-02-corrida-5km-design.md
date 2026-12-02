# Corrida 5 km junto com o Pedal — design

## Por quê

O evento passa a ter uma corrida de rua de 5 km além do pedal. A inscrição continua sendo a mesma página: a organização
cria em Dados do Evento uma categoria "Corrida 5km" e um modelo de camiseta "Camisa corrida". O sistema precisa saber de
que modalidade é cada inscrição para separar vagas, dashboard, financeiro e regulamento, e para distribuir os corredores
por faixa etária na lista em PDF.

## Decidido com a organização

- **Modalidades:** Bike (as categorias de hoje) e Corrida (uma categoria, "Corrida 5km").
- **Uma modalidade por pessoa:** os horários batem, então não dá para fazer as duas. A regra atual (uma inscrição ativa
  por CPF) já garante isso e não muda.
- **Camisetas:** todos os modelos ficam abertos para todos (ciclista pode comprar a camisa da corrida e vice-versa).
  Nada muda na camiseta além de cadastrar o modelo novo pelo painel.
- **Vagas separadas** para bike e corrida; cada uma esgota sozinha.
- **Dashboard separado** por bike e corrida.
- **Regulamentos:** a página vira "Regulamentos" (menu, rodapé, aba do navegador), com duas seções intituladas
  **REGULAMENTO BIKE** e **REGULAMENTO CORRIDA**. Os dois textos são editáveis no painel.
- **Faixas da corrida**, distribuídas automaticamente: **Sub-15 a 25**, **26–35**, **36–45**, **46–55**, **56+**.
  Menores de 15 podem se inscrever e entram na primeira faixa. Cada faixa separada em masculino e feminino.
- **Distribuição por faixa** aparece no dashboard e numa exportação nova da corrida, **em PDF**, gerado com **FPDF**.

## Abordagens consideradas (PDF)

- **FPDF (escolhida):** um arquivo PHP no repositório, sem instalar nada na Hostinger; o botão baixa o PDF pronto.
  Acentos exigem converter para Windows-1252 (suficiente para português).
- Página para imprimir + "Salvar como PDF" do navegador: sem dependência, mas não é um PDF baixado; depende do usuário.
- Dompdf: layout HTML mais rico, mas centenas de arquivos e dependências para uma lista de tabelas.

## Não-objetivos

- Inscrição em duas modalidades pela mesma pessoa.
- Cronometragem/resultados da corrida.
- Restringir modelos de camiseta por modalidade.
- Faixas etárias para a bike (o dashboard da bike segue com as faixas genéricas de hoje).

## Design

### 1. Modalidade da categoria
- Cada categoria em Dados do Evento ganha o campo **Modalidade** (select: Bike / Corrida). Categorias sem o campo
  (as de hoje, e `config/evento.php`) valem como **bike**.
- Constante `MODALIDADES = ['bike' => 'Bike', 'corrida' => 'Corrida']` e helper `categoria_modalidade(slug)` em
  `includes/funcoes.php`. A modalidade de uma inscrição é a da sua categoria (sem coluna nova no banco).
- `premiacoes` também ganham **Modalidade** (padrão bike), para o regulamento de cada modalidade listar só as suas.

### 2. Vagas por modalidade
- `inscricoes_vagas` passa a ser as vagas da **bike**; nova chave `inscricoes_vagas_corrida` (0 = sem limite).
  Em Dados do Evento → Inscrições: "Vagas bike" e "Vagas corrida".
- `vagas_ocupadas($pdo, $modalidade)` conta pagas+pendentes das categorias daquela modalidade.
- `inscricoes_fechamento()` (site inteiro) só diz "esgotadas" quando **todas** as modalidades com limite esgotaram e
  não há modalidade sem limite. Nova `modalidade_esgotada($modalidade)`.
- Formulário: categorias de modalidade esgotada aparecem desabilitadas com "vagas esgotadas". O envio reconfere a vaga
  da modalidade da categoria escolhida, sob a mesma trava (`travar_vagas` continua única: simples e correto).
- Pagamento atrasado (`pagamento_tem_vaga`) e confirmação manual no painel (`admin/acao.php`) conferem a vaga da
  modalidade da inscrição.
- Regulamento/home que citam "N vagas" usam a da modalidade.

### 3. Faixas da corrida
- `includes/corrida.php`: `CORRIDA_FAIXAS = ['Sub-15 a 25' => [0,25], '26–35' => [26,35], '36–45' => [36,45],
  '46–55' => [46,55], '56+' => [56,200]]`, `corrida_faixa($nascimento, $data_evento)` (idade completa no dia da prova,
  reaproveitando `dash_idade`) e `corrida_grupos($categorias, $inscritos)` → grupos ordenados Masculino/Feminino × faixa,
  pessoas por nome. Funções puras, com teste em `tests/corrida_test.php`.

### 4. Exportação PDF da corrida
- FPDF em `lib/fpdf/` (fpdf.php + fontes padrão), versionado. Texto convertido com
  `iconv('UTF-8', 'windows-1252//TRANSLIT', …)`.
- `admin/exportar_corrida.php`, permissão `exportar`. Botão "Lista da corrida (PDF)" ao lado do exportar CSV no painel.
- Só inscrições **pagas** de categorias de corrida. Conteúdo:
  - Cabeçalho: nome do evento, "Corrida 5 km", data da prova, gerado em dd/mm/aaaa hh:mm, total de pagos.
  - Quadro-resumo: faixa × Masculino/Feminino/Total.
  - Uma seção por grupo (ex.: "MASCULINO · Sub-15 a 25 (12)"), tabela: #, Código, Nome, Idade, Cidade/UF, Equipe.
    Grupos vazios aparecem com "Nenhum inscrito". Rodapé com página x/y.
- Arquivo `corrida-5km-AAAA-MM-DD-HHMM.pdf`.
- CSV existente ganha colunas **Modalidade** e **Faixa corrida** (vazia para bike).

### 4b. Lista pública de inscritos
- A corrida entra na lista pública **com as faixas** (decisão da organização): em vez de "Corrida 5km Masc/Fem", os
  grupos da corrida são "Corrida Masc · Sub-15 a 25", "Corrida Fem · Sub-15 a 25", … até 56+, na mesma ordem do PDF.
  Bike segue por categoria × sexo. `lista_grupos` passa a usar `corrida_grupos` para categorias de corrida, e
  `lista_inscritos_pagos` traz `nascimento` só para calcular a faixa (a idade e a data não aparecem na página).
  A busca por nome continua valendo em todos os grupos.

### 5. Dashboard
- Seletor no topo: **Geral / Bike / Corrida** (parâmetro `?mod=`). Filtra as inscrições pela modalidade antes do
  `dash_resumo`; categorias filtradas também.
- Vagas restantes: na visão da modalidade, as dela; no Geral, as duas lado a lado.
- Na visão Corrida, gráfico **"Faixas da corrida"** (faixa × sexo, pagas/pendentes) no lugar do gráfico de idade
  genérico.

### 6. Financeiro
- No balancete, o valor automático "Inscrições" vira **"Inscrições bike"** e **"Inscrições corrida"** (chamada de
  `fin_automaticos` recebe a categoria). Taxa, camisetas, tarifas e canceladas seguem como hoje.

### 7. Regulamentos editáveis
- Dados do Evento ganha seção **Regulamentos** com dois campos de texto grandes (bike e corrida), salvos na mesma
  versão JSON (`regulamentos.bike`, `regulamentos.corrida`) — histórico e restauração vêm de graça.
- Formato simples: `## Título`, linhas com `- ` viram lista, `**negrito**`, linha em branco separa parágrafos.
  Tudo escapado; nada de HTML livre.
- Marcadores trocados pelos dados atuais: `[nome]`, `[organizador]`, `[data]`, `[cidade]`, `[uf]`, `[local_largada]`,
  `[email]`, `[taxa]`, `[categorias]` (lista da modalidade, com preço e resumo), `[premiacoes]` (da modalidade),
  `[inscricoes_prazo]` (frase de prazo/vagas da modalidade). Uma dica no painel lista os marcadores.
- Padrão em `config/evento.php`: o texto de bike é o regulamento atual convertido para esse formato; o da corrida é uma
  minuta adaptada (sem capacete/bicicleta, percurso 5 km, idade mínima conforme acima) marcada "Minuta para revisão",
  para a organização substituir.
- `regulamento.php`: título "Regulamentos", seções `#bike` e `#corrida` com âncoras e atalhos no topo.
- Aceite no formulário: "Li e concordo com o regulamento da minha modalidade" (link para `regulamento.php`); o termo
  passa a dizer "assumo os riscos da atividade" (sem "ciclismo").
- FAQ e textos que citam "regulamento" seguem funcionando (mesmo arquivo).

## Restrições

- PHP sem Composer, deploy automático do `main` para a Hostinger: nada que exija instalação no servidor.
- Dados do Evento continuam com `config/evento.php` como reserva quando o banco cai.
- Categoria com inscrições não pode ser removida (regra atual); mudar a modalidade dela é permitido, mas o painel avisa.

## Decisões minhas (para conferir)

- Vagas da corrida começam em 0 (= sem limite) até a organização definir.
- PDF só com pagas; pendentes ficam de fora.
- Premiações ganham modalidade, para cada regulamento listar as suas.
- Trava de vagas continua única para as duas modalidades.
