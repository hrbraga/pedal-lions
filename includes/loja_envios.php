<?php
/**
 * Foto de cada produto da loja, enviada em Dados do Evento > Loja.
 * Ficam em uploads/loja/ com nome sorteado pelo site (o painel já reduz a imagem no navegador antes de enviar).
 * Precisa de includes/patrocinadores.php (envio_guardar).
 */

const LOJA_ENVIOS    = 'uploads/loja';
const LOJA_MAX_BYTES = 8 * 1024 * 1024;

/** O caminho aponta para uma foto de produto enviada pelo painel e o arquivo existe? */
function loja_imagem_valida(string $imagem, string $raiz): bool
{
    return (bool) preg_match('#^' . LOJA_ENVIOS . '/[a-f0-9]{16}\.(png|jpg|webp)$#', $imagem) && is_file($raiz . '/' . $imagem);
}

/**
 * Recebe as fotos enviadas para os produtos (campos loja[produtos][N][foto_arquivo]).
 * A foto guardada entra no item (loja[produtos][N][foto]); produtos totalmente em branco saem da lista,
 * para que os números batam com os da validação. Devolve [entrada com a lista pronta, erros].
 */
function loja_receber_envios(array $post, array $files, string $raiz): array
{
    $itens = is_array($post['loja']['produtos'] ?? null) ? $post['loja']['produtos'] : [];
    $f = is_array($files['loja'] ?? null) ? $files['loja'] : null;
    $lista = [];
    $erros = [];
    foreach ($itens as $chave => $item) {
        if (!is_array($item)) {
            continue;
        }
        $item = [
            'slug'     => (string) ($item['slug'] ?? ''),
            'nome'     => (string) ($item['nome'] ?? ''),
            'valor'    => (string) ($item['valor'] ?? ''),
            'foto'     => trim((string) ($item['foto'] ?? '')),
            'tamanhos' => is_string($item['tamanhos'] ?? null) ? $item['tamanhos'] : '',
            'comissao' => (string) ($item['comissao'] ?? ''), // caixinha "gera comissão": '1' ou '0'
        ];
        $envio = null;
        $erro = $f['error']['produtos'][$chave]['foto_arquivo'] ?? null;
        if ($erro !== null && !is_array($erro)) {
            $envio = envio_guardar([
                'name'     => (string) ($f['name']['produtos'][$chave]['foto_arquivo'] ?? ''),
                'tmp_name' => (string) ($f['tmp_name']['produtos'][$chave]['foto_arquivo'] ?? ''),
                'error'    => (int) $erro,
                'size'     => (int) ($f['size']['produtos'][$chave]['foto_arquivo'] ?? 0),
            ], $raiz, LOJA_ENVIOS, LOJA_MAX_BYTES, 'a foto');
            if (isset($envio['caminho'])) {
                $item['foto'] = $envio['caminho'];
            }
        }
        $vazio = trim($item['nome']) === '' && trim($item['valor']) === '' && $item['foto'] === '' && trim($item['tamanhos']) === '';
        if ($vazio) {
            if (isset($envio['erro'])) {
                $erros['loja.produtos'] = 'Uma imagem foi recusada: ' . $envio['erro'];
            }
            continue;
        }
        if (isset($envio['erro'])) {
            $erros['loja.produtos.' . count($lista) . '.foto'] = $envio['erro'];
        }
        $lista[] = $item;
    }
    if (isset($post['loja']) && is_array($post['loja'])) {
        $post['loja']['produtos'] = $lista;
    }
    return [$post, $erros];
}
