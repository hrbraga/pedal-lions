# phpqrcode

Gerador de QR-Code em PHP (LGPL v3, texto em `LICENSE`).

- Origem: https://raw.githubusercontent.com/t0k4rt/phpqrcode/master/phpqrcode.php (repositório https://github.com/t0k4rt/phpqrcode), baixado em 2026-12-04
- Versão: PHP QR Code 1.1.4, build de arquivo único ("merged")
- Revisado: sem chamadas de rede, sem eval/exec. Esta build já vem com cache em disco e log desligados
  (`QR_CACHEABLE`, `QR_CACHE_DIR` e `QR_LOG_DIR` = false); nada é gravado em disco.
- Arquivo mantido sem alterações. O site só usa `QRcode::text()` (matriz de bits) e desenha o PNG
  em `includes/qrcode.php`, sem usar as funções da biblioteca que enviam cabeçalhos HTTP.
