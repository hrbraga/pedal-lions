/**
 * Avatar "Eu vou!": cálculos puros (sem DOM), usados por avatar.js e pelos testes.
 *
 * Estado de ajuste de um formato: { zoom, x, y }
 *   - x, y: canto superior esquerdo da foto, em pixels da imagem final (saída);
 *   - escala real da foto = escalaBase(foto, saida) * zoom.
 */
(function (raiz) {
    'use strict';

    var ZOOM_MAX = 4;
    var LADO_MAX_FOTO = 2160;

    var FORMATOS = {
        feed: {
            largura: 1080,
            altura: 1080,
            moldura: 'assets/img/avatar/moldura-1x1.png',
            arquivo: 'pedal-solidario-eu-vou-feed.png'
        },
        stories: {
            largura: 1080,
            altura: 1920,
            moldura: 'assets/img/avatar/moldura-9x16.png',
            arquivo: 'pedal-solidario-eu-vou-stories.png'
        }
    };

    /**
     * `area` é a janela da moldura ({x, y, w, h}) ou, sem ela, a saída inteira ({w, h}, com x = y = 0).
     * Escala que faz a foto cobrir a área (zoom 1).
     */
    function escalaBase(foto, area) {
        return Math.max(area.w / foto.w, area.h / foto.h);
    }

    function entre(v, min, max) {
        return Math.min(max, Math.max(min, v));
    }

    /** Menor zoom: a foto inteira cabe na área (pode sobrar fundo nas laterais ou em cima e embaixo). */
    function zoomMinimo(foto, area) {
        return Math.min(area.w / foto.w, area.h / foto.h) / escalaBase(foto, area);
    }

    /**
     * Zoom em [zoomMinimo, ZOOM_MAX]. Em cada eixo: se a foto é maior que a área, ela cobre a área inteira;
     * se é menor, fica toda dentro da área.
     */
    function limitar(estado, foto, area) {
        var zoom = entre(estado.zoom, zoomMinimo(foto, area), ZOOM_MAX);
        var s = escalaBase(foto, area) * zoom;
        var ax = area.x || 0, ay = area.y || 0;
        var x1 = ax, x2 = ax + area.w - foto.w * s;
        var y1 = ay, y2 = ay + area.h - foto.h * s;
        return {
            zoom: zoom,
            x: entre(estado.x, Math.min(x1, x2), Math.max(x1, x2)),
            y: entre(estado.y, Math.min(y1, y2), Math.max(y1, y2))
        };
    }

    /** Zoom 1 (cobrindo a janela, ou a saída se não houver janela) com o centro da foto no centro dela. */
    function estadoInicial(foto, saida, buraco) {
        var area = buraco || saida;
        var s = escalaBase(foto, area);
        var cx = (area.x || 0) + area.w / 2;
        var cy = (area.y || 0) + area.h / 2;
        return limitar({ zoom: 1, x: cx - (foto.w * s) / 2, y: cy - (foto.h * s) / 2 }, foto, area);
    }

    function mover(estado, dx, dy, foto, area) {
        return limitar({ zoom: estado.zoom, x: estado.x + dx, y: estado.y + dy }, foto, area);
    }

    /** Muda o zoom mantendo fixo o ponto da foto que está sob `ponto` (coordenadas da saída). */
    function zoomEm(estado, novoZoom, ponto, foto, area) {
        var base = escalaBase(foto, area);
        var zoom = entre(novoZoom, zoomMinimo(foto, area), ZOOM_MAX);
        var sAntes = base * estado.zoom;
        var sDepois = base * zoom;
        var fx = (ponto.x - estado.x) / sAntes;
        var fy = (ponto.y - estado.y) / sAntes;
        return limitar({ zoom: zoom, x: ponto.x - fx * sDepois, y: ponto.y - fy * sDepois }, foto, area);
    }

    /** Retângulo envolvente dos pixels com alfa < limiar (dados RGBA de getImageData). */
    function areaTransparente(rgba, largura, altura, limiar) {
        if (limiar === undefined) limiar = 10;
        var x0 = largura, y0 = altura, x1 = -1, y1 = -1;
        for (var y = 0; y < altura; y++) {
            for (var x = 0; x < largura; x++) {
                if (rgba[(y * largura + x) * 4 + 3] < limiar) {
                    if (x < x0) x0 = x;
                    if (x > x1) x1 = x;
                    if (y < y0) y0 = y;
                    if (y > y1) y1 = y;
                }
            }
        }
        return x1 < 0 ? null : { x: x0, y: y0, w: x1 - x0 + 1, h: y1 - y0 + 1 };
    }

    /** Reduz (nunca amplia) mantendo a proporção, com o lado maior <= maxLado. */
    function reduzirDimensoes(w, h, maxLado) {
        if (maxLado === undefined) maxLado = LADO_MAX_FOTO;
        var f = Math.min(1, maxLado / Math.max(w, h));
        return { w: Math.round(w * f), h: Math.round(h * f) };
    }

    var api = {
        ZOOM_MAX: ZOOM_MAX,
        LADO_MAX_FOTO: LADO_MAX_FOTO,
        FORMATOS: FORMATOS,
        escalaBase: escalaBase,
        zoomMinimo: zoomMinimo,
        limitar: limitar,
        estadoInicial: estadoInicial,
        mover: mover,
        zoomEm: zoomEm,
        areaTransparente: areaTransparente,
        reduzirDimensoes: reduzirDimensoes
    };

    raiz.AvatarGeometria = api;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
