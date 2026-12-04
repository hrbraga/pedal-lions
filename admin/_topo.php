<?php
$titulo_admin = $titulo_admin ?? 'Painel';
$mostrar_menu = $mostrar_menu ?? true;
$menu_ativo   = $menu_ativo ?? '';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$logo_admin = imagem_opcional('logo.png');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($titulo_admin) ?> | Administração</title>
    <link rel="icon" href="../favicon.ico" sizes="any">
    <link rel="stylesheet" href="../<?= e(asset('assets/css/admin.css')) ?>">
</head>
<body>
<?php if ($mostrar_menu): ?>
<header class="adm-topo">
    <div class="adm-largura adm-topo__barra">
        <a class="adm-marca" href="<?= e(admin_inicio()) ?>">
            <?php if ($logo_admin): ?><img src="../<?= e($logo_admin) ?>" alt="" width="36" height="34"><?php endif; ?>
            <span>Administração</span>
        </a>
        <nav class="adm-menu" aria-label="Painel">
            <?php foreach (ACESSO_PAGINAS as $chave => $pag): ?>
                <?php if (admin_pode($chave) && ($pag['menu'] ?? true)): ?>
                    <a href="<?= e($pag['url']) ?>"<?= $menu_ativo === $chave ? ' aria-current="page"' : '' ?>><?= e($pag['rotulo']) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if (admin_acesso()['total'] && !admin_acesso()['trocar']): /* só acesso total, fora dos níveis de acesso */ ?>
                <a href="pix_teste.php"<?= $menu_ativo === 'pix_teste' ? ' aria-current="page"' : '' ?>>Pix de teste</a>
            <?php endif; ?>
            <a href="conta.php"<?= $menu_ativo === 'conta' ? ' aria-current="page"' : '' ?>>Minha conta</a>
            <a href="../" target="_blank" rel="noopener">Ver site</a>
            <a href="logout.php">Sair (<?= e($_SESSION['admin_usuario'] ?? '') ?>)</a>
        </nav>
    </div>
</header>
<?php endif; ?>
<main class="adm-largura adm-principal">
<?php if ($flash): ?>
    <p class="adm-aviso adm-aviso--<?= e($flash['tipo']) ?>" role="status"><?= e($flash['msg']) ?></p>
<?php endif; ?>
