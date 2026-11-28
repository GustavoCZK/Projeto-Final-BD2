<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';

$pdo = getPDO();

if (isset($_POST['trocar_usuario'])) {
    $id = (int)$_POST['trocar_usuario'];
    if ($id > 0) {
        $_SESSION['usuario_id'] = $id;
    } else {
        unset($_SESSION['usuario_id']);
    }
    header('Location: index.php');
    exit;
}

$user = usuarioAtual();
if (!$user) {
    $primeiro = $pdo->query("SELECT IDUsuario FROM Usuario WHERE Ativo = 1 ORDER BY IDUsuario ASC LIMIT 1")->fetchColumn();
    if ($primeiro) {
        $_SESSION['usuario_id'] = (int)$primeiro;
        $user = usuarioAtual();
    }
}

$ehAdmin = isAdmin($user);

// Define permissões de telas por perfil
$paginasPermitidas = $ehAdmin
    ? ['painel', 'usuarios', 'instituicoes', 'transferencias', 'agendamentos', 'compatibilidade']
    : ['agendamentos', 'compatibilidade'];

$paginaPadrao = $ehAdmin ? 'painel' : 'agendamentos';
$pagina = $_GET['p'] ?? $paginaPadrao;

// Bloqueia acesso direto via URL caso o perfil não tenha permissão
if (!in_array($pagina, $paginasPermitidas, true)) {
    $pagina = $paginaPadrao;
}

$todosUsuarios = $pdo->query("
    SELECT u.IDUsuario, u.Nome, u.Perfil, i.Nome AS Instituicao
    FROM Usuario u
    LEFT JOIN Instituicao i ON u.IDInstituicao = i.IDInstituicao
    WHERE u.Ativo = 1
    ORDER BY u.IDUsuario ASC
")->fetchAll();

$mensagem = '';
$erro = '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PlusVida - <?= $ehAdmin ? 'Painel Administrativo' : 'Portal do Cidadão' ?></title>
    <style>
        :root {
            --primary: <?= $ehAdmin ? '#b91c1c' : '#0f766e' ?>;
            --dark: <?= $ehAdmin ? '#1e293b' : '#134e4a' ?>;
            --bg: #f1f5f9;
            --card: #ffffff;
            --border: #cbd5e1;
        }
        * { box-sizing: border-box; font-family: system-ui, -apple-system, sans-serif; }
        body { margin: 0; background: var(--bg); color: #0f172a; display: flex; min-height: 100vh; }
        .sidebar { width: 250px; background: var(--dark); color: #fff; padding: 20px; display: flex; flex-direction: column; gap: 15px; }
        .sidebar h2 { margin: 0; color: <?= $ehAdmin ? '#f87171' : '#5eead4' ?>; font-size: 1.4rem; }
        .sidebar small { color: #94a3b8; display: block; margin-top: -10px; }
        .nav a { display: block; color: #e2e8f0; text-decoration: none; padding: 10px 12px; border-radius: 6px; margin-bottom: 4px; }
        .nav a:hover, .nav a.active { background: var(--primary); color: #fff; font-weight: 600; }
        .main { flex: 1; display: flex; flex-direction: column; }
        .topbar { background: var(--card); border-bottom: 1px solid var(--border); padding: 14px 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .content { padding: 24px; max-width: 1200px; width: 100%; margin: 0 auto; }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; padding: 20px; margin-bottom: 20px; }
        .card h3 { margin-top: 0; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }
        label { display: block; font-size: 0.85rem; font-weight: 600; margin-bottom: 4px; color: #475569; }
        input, select, textarea { width: 100%; padding: 8px 10px; border: 1px solid var(--border); border-radius: 6px; font-size: 0.95rem; }
        .btn { background: var(--primary); color: #fff; border: none; padding: 9px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .btn:hover { opacity: 0.9; }
        .btn-sm { padding: 5px 10px; font-size: 0.82rem; }
        .btn-ok { background: #15803d; }
        .btn-warn { background: #b45309; }
        .btn-danger { background: #b91c1c; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 0.9rem; }
        th, td { text-align: left; padding: 10px; border-bottom: 1px solid #e2e8f0; }
        th { background: #f8fafc; font-weight: 600; }
        .badge { padding: 3px 8px; border-radius: 12px; font-size: 0.78rem; font-weight: 600; background: #e2e8f0; }
        .b-red { background: #fee2e2; color: #991b1b; }
        .b-green { background: #dcfce7; color: #166534; }
        .b-yellow { background: #fef3c7; color: #92400e; }
        .b-teal { background: #ccfbf1; color: #115e59; }
        .alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; font-weight: 500; }
        .alert-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .alert-err { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    </style>
</head>
<body>
    <aside class="sidebar">
        <h2>🩸 PlusVida </h2>
        <small><?= $ehAdmin ? 'Módulo Administrativo' : 'Portal Doador / Receptor' ?></small>
        <nav class="nav">
            <?php if ($ehAdmin): ?>
                <a href="?p=painel" class="<?= $pagina === 'painel' ? 'active' : '' ?>">📊 Painel & Auditoria</a>
                <a href="?p=usuarios" class="<?= $pagina === 'usuarios' ? 'active' : '' ?>">👥 Usuários</a>
                <a href="?p=instituicoes" class="<?= $pagina === 'instituicoes' ? 'active' : '' ?>">🏥 Instituições</a>
                <a href="?p=transferencias" class="<?= $pagina === 'transferencias' ? 'active' : '' ?>">🔄 Saldo & Transferências</a>
                <a href="?p=agendamentos" class="<?= $pagina === 'agendamentos' ? 'active' : '' ?>">📅 Agendamentos</a>
                <a href="?p=compatibilidade" class="<?= $pagina === 'compatibilidade' ? 'active' : '' ?>">🧬 Compatibilidade</a>
            <?php else: ?>
                <a href="?p=agendamentos" class="<?= $pagina === 'agendamentos' ? 'active' : '' ?>">📅 Agendar Doação</a>
                <a href="?p=compatibilidade" class="<?= $pagina === 'compatibilidade' ? 'active' : '' ?>">🧬 Compatibilidade Sanguínea</a>
            <?php endif; ?>
        </nav>
    </aside>

    <div class="main">
        <header class="topbar">
            <div>
                <strong>Logado como:</strong> <?= htmlspecialchars($user['Nome'] ?? 'Nenhum') ?>
                <span class="badge <?= $ehAdmin ? 'b-red' : 'b-teal' ?>"><?= htmlspecialchars($user['Perfil'] ?? '-') ?></span>
                <?php if (!empty($user['TipoSanguineo'])): ?>
                    <span class="badge b-red">Tipo <?= htmlspecialchars($user['TipoSanguineo']) ?></span>
                <?php endif; ?>
                <?php if (!empty($user['NomeInstituicao'])): ?>
                    <span class="badge"><?= htmlspecialchars($user['NomeInstituicao']) ?></span>
                <?php endif; ?>
            </div>
            <form method="post" style="display:flex; gap:8px; align-items:center;">
                <label style="margin:0;">Simular Usuário:</label>
                <select name="trocar_usuario" onchange="this.form.submit()" style="width:auto;">
                    <?php foreach ($todosUsuarios as $u): ?>
                        <option value="<?= (int)$u['IDUsuario'] ?>" <?= ($user && (int)$user['IDUsuario'] === (int)$u['IDUsuario']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars("{$u['Nome']} ({$u['Perfil']})") ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </header>

        <div class="content">
            <?php
            require __DIR__ . "/paginas/{$pagina}.php";
            ?>
        </div>
    </div>
</body>
</html>
