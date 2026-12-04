/* 2º Pedal Solidário – modal de pagamento (Pix do Sicoob; a confirmação vem da consulta ao site a cada 5 s) */
(function () {
    'use strict';

    var modal = document.getElementById('pag-modal');
    if (!modal) {
        return;
    }
    var caixa = modal.querySelector('[role=dialog]');
    var codigo = modal.dataset.codigo;
    // Endereços da consulta e do "Tentar de novo": a inscrição é o padrão; o pedido da loja informa os dele no modal
    var urlStatus = modal.dataset.statusUrl || 'pagamento_status.php';
    var urlPix = modal.dataset.pixUrl || 'pagamento_pix.php';
    var expira = new Date(modal.dataset.expira);
    var ultimoFoco = null;
    var consulta = null;
    var contagem = null;
    var confirmado = false;

    /* ---------- Abrir e fechar ---------- */
    function focaveis() {
        return Array.prototype.filter.call(
            caixa.querySelectorAll('button, a[href], input, select, textarea, iframe, [tabindex]:not([tabindex="-1"])'),
            function (el) { return !el.disabled && el.offsetParent !== null; }
        );
    }
    function abrir() {
        ultimoFoco = document.activeElement;
        modal.hidden = false;
        document.body.classList.add('pag-aberto');
        // Foco no que o atleta vai usar: "Copiar" (ou "Tentar de novo" se o Pix não saiu)
        var f = focaveis();
        var primeiro = f.filter(function (el) { return el.matches('[data-pag-copiar], [data-pag-tentar]'); })[0] || f[0];
        if (primeiro) {
            primeiro.focus();
        }
        atualizarContagem();
        contagem = setInterval(atualizarContagem, 30000);
        consultar();
        consulta = setInterval(consultar, 5000);
    }
    function fechar() {
        if (confirmado) {
            location.reload();
            return;
        }
        modal.hidden = true;
        document.body.classList.remove('pag-aberto');
        clearInterval(consulta);
        clearInterval(contagem);
        if (ultimoFoco && ultimoFoco.focus) {
            ultimoFoco.focus();
        }
    }
    document.querySelectorAll('[data-pag-abrir]').forEach(function (b) { b.addEventListener('click', abrir); });
    modal.querySelectorAll('[data-pag-fechar]').forEach(function (b) { b.addEventListener('click', fechar); });
    modal.querySelectorAll('[data-pag-recarregar]').forEach(function (b) { b.addEventListener('click', function () { location.reload(); }); });
    document.addEventListener('keydown', function (e) {
        if (modal.hidden) {
            return;
        }
        if (e.key === 'Escape') {
            fechar();
        } else if (e.key === 'Tab') { // o foco não sai do modal
            var f = focaveis();
            if (!f.length) {
                return;
            }
            if (e.shiftKey && document.activeElement === f[0]) {
                e.preventDefault();
                f[f.length - 1].focus();
            } else if (!e.shiftKey && document.activeElement === f[f.length - 1]) {
                e.preventDefault();
                f[0].focus();
            }
        }
    });

    /* ---------- Pix: contagem, copiar, tentar de novo ---------- */
    function atualizarContagem() {
        var alvo = modal.querySelector('[data-pag-contagem]');
        var resta = Math.max(0, expira.getTime() - Date.now());
        if (resta <= 0) {
            location.reload(); // expirou: a página mostra o aviso de prazo encerrado
            return;
        }
        var min = Math.floor(resta / 60000);
        if (alvo) {
            alvo.textContent = 'faltam ' + Math.floor(min / 60) + 'h ' + (min % 60) + 'min';
        }
    }
    var copiar = modal.querySelector('[data-pag-copiar]');
    if (copiar) {
        copiar.addEventListener('click', function () {
            var campo = modal.querySelector('.pag-copia input');
            var feito = function () {
                copiar.textContent = 'Copiado!';
                setTimeout(function () { copiar.textContent = 'Copiar'; }, 2500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(campo.value).then(feito, function () { campo.select(); document.execCommand('copy'); feito(); });
            } else {
                campo.select();
                document.execCommand('copy');
                feito();
            }
        });
    }
    var tentar = modal.querySelector('[data-pag-tentar]');
    if (tentar) {
        tentar.addEventListener('click', function () {
            tentar.disabled = true;
            tentar.textContent = 'Gerando…';
            var corpo = new URLSearchParams();
            corpo.set('c', codigo);
            fetch(urlPix, { method: 'POST', body: corpo })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (d.ok && d.pix) {
                        modal.querySelector('.pag-qr').src = 'data:image/png;base64,' + d.pix.qr_base64;
                        modal.querySelector('.pag-copia input').value = d.pix.copia_cola;
                        modal.querySelector('[data-pag-pix]').hidden = false;
                        modal.querySelector('[data-pag-sem-pix]').hidden = true;
                    } else {
                        tentar.textContent = 'Tentar de novo';
                        tentar.disabled = false;
                    }
                })
                .catch(function () { tentar.textContent = 'Tentar de novo'; tentar.disabled = false; });
        });
    }

    /* ---------- Confirmação: pergunta ao site a cada 5 s ---------- */
    function mostrarConfirmado() {
        confirmado = true;
        clearInterval(consulta);
        clearInterval(contagem);
        modal.querySelector('[data-pag-etapa=pagar]').hidden = true;
        modal.querySelector('[data-pag-etapa=ok]').hidden = false;
        var titulo = modal.querySelector('.pag-ok h2');
        titulo.tabIndex = -1;
        titulo.focus();
    }
    function consultar() {
        fetch(urlStatus + '?c=' + encodeURIComponent(codigo), { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.status === 'pago') {
                    mostrarConfirmado();
                } else if (d.status === 'expirado' || d.status === 'cancelado') {
                    location.reload();
                }
            })
            .catch(function () { /* sem rede: tenta de novo na próxima */ });
    }

    if (modal.dataset.abrir === '1') {
        abrir();
    }
})();
