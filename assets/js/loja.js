/* Loja do evento: resumo do pedido com o total, máscaras de CPF e WhatsApp. O servidor refaz todas as contas. */
(function () {
    'use strict';

    var form = document.getElementById('form-loja');
    if (!form) {
        return;
    }
    var LIMITE_LINHA = 10;
    var LIMITE_PEDIDO = 20;
    var resumo = document.getElementById('loja-resumo');
    var lista = document.getElementById('loja-resumo-lista');
    var total = document.getElementById('loja-resumo-total');
    var botao = document.getElementById('loja-enviar');
    var campos = form.querySelectorAll('input[type=number][name$="[qtd]"]');

    function moeda(v) {
        return 'R$ ' + v.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }
    function soDigitos(v) { return v.replace(/\D/g, ''); }

    function atualizar() {
        var soma = 0;
        var unidades = 0;
        lista.innerHTML = '';
        campos.forEach(function (c) {
            var q = parseInt(c.value, 10);
            if (!(q > 0)) {
                return;
            }
            q = Math.min(q, LIMITE_LINHA);
            unidades += q;
            soma += q * parseFloat(c.dataset.valor);
            var li = document.createElement('li');
            li.textContent = q + ' × ' + c.dataset.nome + (c.dataset.tamanho ? ' (' + c.dataset.tamanho + ')' : '');
            lista.appendChild(li);
        });
        total.textContent = moeda(soma);
        resumo.hidden = unidades === 0;
        // Só avisa; quem recusa quantidade demais é o servidor
        resumo.classList.toggle('loja-resumo--excesso', unidades > LIMITE_PEDIDO);
        if (unidades > LIMITE_PEDIDO) {
            var aviso = document.createElement('li');
            aviso.className = 'loja-resumo__aviso';
            aviso.textContent = 'Cada pedido pode ter no máximo ' + LIMITE_PEDIDO + ' unidades.';
            lista.appendChild(aviso);
        }
        botao.disabled = unidades === 0 || unidades > LIMITE_PEDIDO;
    }
    campos.forEach(function (c) { c.addEventListener('input', atualizar); });
    atualizar();

    var cpf = document.getElementById('cpf');
    cpf.addEventListener('input', function () {
        var v = soDigitos(cpf.value).slice(0, 11);
        cpf.value = v.replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d)/, '$1.$2').replace(/(\d{3})(\d{1,2})$/, '$1-$2');
    });
    var tel = document.getElementById('whatsapp');
    tel.addEventListener('input', function () {
        var v = soDigitos(tel.value).slice(0, 11);
        if (v.length > 10) { v = v.replace(/(\d{2})(\d{5})(\d{4})/, '($1) $2-$3'); }
        else if (v.length > 6) { v = v.replace(/(\d{2})(\d{4})(\d{0,4})/, '($1) $2-$3'); }
        else if (v.length > 2) { v = v.replace(/(\d{2})(\d{0,5})/, '($1) $2'); }
        tel.value = v;
    });
})();
