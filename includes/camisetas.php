<?php
/**
 * Foto e tabela de medidas de cada modelo da camiseta, enviadas em Dados do Evento > Camiseta.
 * Ficam em uploads/camisetas/ com nome sorteado pelo site (o painel já reduz a imagem no navegador antes de enviar).
 * Precisa de includes/patrocinadores.php (envio_guardar).
 */

const CAMISETA_ENVIOS    = 'uploads/camisetas';
const CAMISETA_MAX_BYTES = 8 * 1024 * 1024;

/** O caminho aponta para uma imagem de camiseta enviada pelo painel e o arquivo existe? */
function camiseta_imagem_valida(string $imagem, string $raiz): bool
{
    return (bool) preg_match('#^' . CAMISETA_ENVIOS . '/[a-f0-9]{16}\.(png|jpg|webp)$#', $imagem) && is_file($raiz . '/' . $imagem);
}

/**
 * Recebe as imagens enviadas para os modelos (campos camiseta[modelos][N][foto_arquivo] e [tabela_arquivo]).
 * Cada imagem guardada entra no item (camiseta[modelos][N][foto] / [tabela]); modelos totalmente em branco saem
 * da lista, para que os números batam com os da validação. Devolve [entrada com a lista pronta, erros].
 */
function camiseta_receber_envios(array $post, array $files, string $raiz): array
{
    $itens = is_array($post['camiseta']['modelos'] ?? null) ? $post['camiseta']['modelos'] : [];
    $f = is_array($files['camiseta'] ?? null) ? $files['camiseta'] : null;
    $tipos = ['foto' => 'a foto', 'tabela' => 'a tabela'];
    $lista = [];
    $erros = [];
    foreach ($itens as $chave => $item) {
        if (!is_array($item)) {
            continue;
        }
        $item = [
            'slug'   => (string) ($item['slug'] ?? ''),
            'nome'   => (string) ($item['nome'] ?? ''),
            'valor'  => (string) ($item['valor'] ?? ''),
            'foto'   => trim((string) ($item['foto'] ?? '')),
            'tabela' => trim((string) ($item['tabela'] ?? '')),
            'comissao' => (string) ($item['comissao'] ?? ''), // caixinha "gera comissão": '1' ou '0'
        ];
        $envios = [];
        foreach ($tipos as $campo => $coisa) {
            $erro = $f['error']['modelos'][$chave][$campo . '_arquivo'] ?? null;
            if ($f === null || $erro === null || is_array($erro)) {
                continue;
            }
            $envios[$campo] = envio_guardar([
                'name'     => (string) ($f['name']['modelos'][$chave][$campo . '_arquivo'] ?? ''),
                'tmp_name' => (string) ($f['tmp_name']['modelos'][$chave][$campo . '_arquivo'] ?? ''),
                'error'    => (int) $erro,
                'size'     => (int) ($f['size']['modelos'][$chave][$campo . '_arquivo'] ?? 0),
            ], $raiz, CAMISETA_ENVIOS, CAMISETA_MAX_BYTES, $coisa);
            if (isset($envios[$campo]['caminho'])) {
                $item[$campo] = $envios[$campo]['caminho'];
            }
        }
        $vazio = trim($item['nome']) === '' && trim($item['valor']) === '' && $item['foto'] === '' && $item['tabela'] === '';
        if ($vazio) {
            foreach ($envios as $envio) {
                if (isset($envio['erro'])) {
                    $erros['camiseta.modelos'] = 'Uma imagem foi recusada: ' . $envio['erro'];
                }
            }
            continue;
        }
        foreach ($envios as $campo => $envio) {
            if (isset($envio['erro'])) {
                $erros['camiseta.modelos.' . count($lista) . '.' . $campo] = $envio['erro'];
            }
        }
        $lista[] = $item;
    }
    if (isset($post['camiseta']) && is_array($post['camiseta'])) {
        $post['camiseta']['modelos'] = $lista;
    }
    return [$post, $erros];
}
