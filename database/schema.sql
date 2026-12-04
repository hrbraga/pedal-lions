-- Esquema do banco. No phpMyAdmin, SELECIONE o banco à esquerda e use Importar com este arquivo.
-- Não cria nem escolhe banco: assim funciona com qualquer nome (XAMPP: pedal_solidario; Hostinger: u000000000_pedal).
-- No XAMPP, crie antes o banco "pedal_solidario" (agrupamento utf8mb4_unicode_ci).

CREATE TABLE IF NOT EXISTS inscricoes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo CHAR(10) NOT NULL UNIQUE,
    nome VARCHAR(150) NOT NULL,
    cpf CHAR(11) NOT NULL,                      -- uma inscrição ATIVA por CPF (conferido no código); expiradas/canceladas não contam
    nascimento DATE NOT NULL,
    sexo ENUM('M','F') NOT NULL,
    email VARCHAR(150) NOT NULL,
    telefone VARCHAR(20) NOT NULL,
    cidade VARCHAR(100) NOT NULL,
    uf CHAR(2) NOT NULL,
    categoria VARCHAR(30) NOT NULL,
    equipe VARCHAR(80) NULL,
    camiseta_tamanho VARCHAR(4) NULL,           -- NULL = não comprou camiseta
    camiseta_modelo VARCHAR(20) NULL,           -- modelo escolhido (ex.: curta, longa)
    emerg_nome VARCHAR(150) NOT NULL,
    emerg_tel VARCHAR(20) NOT NULL,
    saude VARCHAR(300) NULL,
    aceite_regulamento TINYINT(1) NOT NULL DEFAULT 0,
    aceite_termo TINYINT(1) NOT NULL DEFAULT 0,
    valor_inscricao DECIMAL(8,2) NOT NULL,
    valor_camiseta DECIMAL(8,2) NOT NULL DEFAULT 0,
    valor_comissao DECIMAL(8,2) NOT NULL DEFAULT 0,   -- comissão sobre a camiseta (10%), repassada ao fornecedor/clube
    valor_desconto DECIMAL(8,2) NOT NULL DEFAULT 0,   -- desconto do cupom (só na inscrição)
    cupom_id INT UNSIGNED NULL,
    cupom_codigo VARCHAR(30) NULL,
    valor_taxa DECIMAL(8,2) NOT NULL DEFAULT 0,       -- taxa de administração (só sobre a inscrição)
    valor_total DECIMAL(8,2) NOT NULL,                -- inscrição + taxa - desconto + camiseta
    status ENUM('pendente','pago','cancelado','expirado') NOT NULL DEFAULT 'pendente',  -- expirado = não paga no prazo
    gateway_id VARCHAR(100) NULL,
    pago_em DATETIME NULL,
    expira_em DATETIME NULL,                         -- prazo para pagar (pagamento online); NULL = não expira
    pagamento_mp_id VARCHAR(30) NULL,                -- pagamento do Mercado Pago que quitou a inscrição
    pagamento_txid VARCHAR(35) NULL,                 -- cobrança Pix do Sicoob que quitou a inscrição
    pagamento_forma VARCHAR(20) NULL,                -- forma escolhida ao confirmar pelo painel (dinheiro, pix_mp, ...)
    pagamento_alerta VARCHAR(255) NULL,              -- destaque no painel (ex.: "paga sem vaga — devolver o dinheiro")
    email_pago_em DATETIME NULL,                     -- quando saiu o e-mail de pagamento confirmado
    email_pago_erro VARCHAR(255) NULL,               -- motivo da última falha no envio
    email_instr_em DATETIME NULL,                    -- quando saiu o e-mail de instruções de pagamento
    email_instr_erro VARCHAR(255) NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_status (status),
    INDEX idx_cpf (cpf),
    INDEX idx_categoria (categoria),
    INDEX idx_cupom (cupom_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admins (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    usuario VARCHAR(50) NOT NULL UNIQUE,
    senha_hash VARCHAR(255) NOT NULL,
    acesso_total TINYINT(1) NOT NULL DEFAULT 1,   -- 1 = todas as páginas do painel, inclusive as futuras
    paginas VARCHAR(255) NOT NULL DEFAULT '',     -- páginas liberadas quando não tem acesso total (ex.: "cupons,dados")
    trocar_senha TINYINT(1) NOT NULL DEFAULT 0,   -- 1 = senha definida por outra pessoa: troca obrigatória no próximo acesso
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cupons (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(100) NOT NULL,
    codigo VARCHAR(30) NOT NULL UNIQUE,
    tipo ENUM('percentual','fixo') NOT NULL,
    valor DECIMAL(8,2) NOT NULL,
    quantidade INT UNSIGNED NOT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cupom_tentativas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip (ip, criado_em)
) ENGINE=InnoDB;

-- Dados do Evento salvos pelo painel (cada gravação é uma versão; vale a de maior id)
CREATE TABLE IF NOT EXISTS evento_versoes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dados LONGTEXT NOT NULL,
    salvo_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    salvo_por VARCHAR(50) NOT NULL,
    restaurada_de INT UNSIGNED NULL
) ENGINE=InnoDB;

-- Financeiro: categorias de entrada/saída e lançamentos manuais (inscrições entram sozinhas no balancete)
CREATE TABLE IF NOT EXISTS fin_categorias (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo ENUM('entrada','saida') NOT NULL,
    nome VARCHAR(60) NOT NULL,
    ativa TINYINT(1) NOT NULL DEFAULT 1,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tipo_nome (tipo, nome)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fin_lancamentos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo ENUM('entrada','saida') NOT NULL,
    categoria_id INT UNSIGNED NOT NULL,
    data DATE NOT NULL,
    descricao VARCHAR(200) NOT NULL,
    valor DECIMAL(10,2) NOT NULL,
    criado_por VARCHAR(50) NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    alterado_por VARCHAR(50) NULL,
    alterado_em DATETIME NULL,
    INDEX idx_data (data),
    INDEX idx_categoria (categoria_id)
) ENGINE=InnoDB;

-- Pagamentos do Mercado Pago (uma linha por pagamento criado: Pix ou tentativa de cartão)
CREATE TABLE IF NOT EXISTS pagamentos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inscricao_id INT UNSIGNED NOT NULL,
    mp_id VARCHAR(30) NOT NULL UNIQUE,           -- id do pagamento no Mercado Pago
    metodo VARCHAR(20) NOT NULL,                 -- pix ou a bandeira do cartão (visa, master…)
    parcelas TINYINT UNSIGNED NULL,
    status VARCHAR(30) NOT NULL,                 -- status do Mercado Pago (pending, approved, rejected…)
    status_detalhe VARCHAR(60) NULL,
    valor DECIMAL(8,2) NOT NULL,
    taxa_mp DECIMAL(8,2) NULL,                   -- tarifa do Mercado Pago paga pelo clube (fee_details do recebedor)
    pix_copia_cola TEXT NULL,
    pix_qr_base64 MEDIUMTEXT NULL,
    pix_expira_em DATETIME NULL,
    consultado_em DATETIME NULL,                 -- última consulta à API feita pela página de pagamento
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_inscricao (inscricao_id)
) ENGINE=InnoDB;

-- Cobranças Pix do Sicoob (da inscrição ou do pedido da loja)
CREATE TABLE IF NOT EXISTS cobrancas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    txid VARCHAR(35) NOT NULL UNIQUE,            -- identificador da cobrança no Sicoob
    origem ENUM('inscricao','pedido') NOT NULL,
    ref_id INT UNSIGNED NOT NULL,                -- id da inscrição ou do pedido
    valor DECIMAL(8,2) NOT NULL,
    status VARCHAR(40) NOT NULL,                 -- status da cobrança no Sicoob (ATIVA, CONCLUIDA…)
    copia_cola TEXT NULL,
    qr_base64 MEDIUMTEXT NULL,
    expira_em DATETIME NULL,
    e2e_id VARCHAR(40) NULL,                     -- id fim a fim do Pix recebido
    valor_pago DECIMAL(8,2) NULL,
    pago_em DATETIME NULL,
    consultado_em DATETIME NULL,                 -- última consulta à API feita pela página de pagamento
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ref (origem, ref_id),
    INDEX idx_status (status)
) ENGINE=InnoDB;

-- Loja do evento: pedidos e seus itens (camisetas avulsas e produtos)
CREATE TABLE IF NOT EXISTS pedidos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo CHAR(8) NOT NULL UNIQUE,
    nome VARCHAR(200) NOT NULL,
    cpf CHAR(11) NOT NULL,
    email VARCHAR(200) NOT NULL,
    whatsapp VARCHAR(20) NOT NULL DEFAULT '',
    inscricao_id INT UNSIGNED NULL,
    valor_total DECIMAL(8,2) NOT NULL,
    valor_comissao DECIMAL(8,2) NOT NULL DEFAULT 0,
    status VARCHAR(12) NOT NULL DEFAULT 'pendente',
    expira_em DATETIME NULL,
    pago_em DATETIME NULL,
    pagamento_txid VARCHAR(35) NULL,
    pagamento_forma VARCHAR(30) NULL,
    pagamento_alerta VARCHAR(255) NULL,
    email_pago_em DATETIME NULL,
    email_pago_erro VARCHAR(255) NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cpf (cpf),
    INDEX idx_status (status),
    INDEX idx_inscricao (inscricao_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pedido_itens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pedido_id INT UNSIGNED NOT NULL,
    tipo VARCHAR(10) NOT NULL,
    slug VARCHAR(60) NOT NULL,
    nome VARCHAR(120) NOT NULL,
    tamanho VARCHAR(4) NOT NULL DEFAULT '',
    qtd SMALLINT UNSIGNED NOT NULL,
    valor_unit DECIMAL(8,2) NOT NULL,
    comissao_unit DECIMAL(8,2) NOT NULL DEFAULT 0,
    INDEX idx_pedido (pedido_id)
) ENGINE=InnoDB;
