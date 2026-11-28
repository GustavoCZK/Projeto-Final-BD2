<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cadastrar_usuario'])) {
    $nome = trim($_POST['nome'] ?? '');
    $cpf = preg_replace('/\D/', '', $_POST['cpf'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $perfil = $_POST['perfil'] ?? '';
    $idInst = !empty($_POST['id_instituicao']) ? (int)$_POST['id_instituicao'] : null;
    $idTipo = !empty($_POST['id_tipo']) ? (int)$_POST['id_tipo'] : null;
    $sexo = !empty($_POST['sexo']) ? $_POST['sexo'] : null;
    $nasc = !empty($_POST['data_nascimento']) ? $_POST['data_nascimento'] : null;

    if ($perfil === 'Admin Sistema') {
        $idInst = null;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO Usuario (Nome, CPF, Email, Perfil, IDInstituicao, IDTipoSanguineo, Sexo, DataNascimento)
            VALUES (:nome, :cpf, :email, :perfil, :inst, :tipo, :sexo, :nasc)
        ");
        $stmt->execute([
            ':nome' => $nome, ':cpf' => $cpf, ':email' => $email, ':perfil' => $perfil,
            ':inst' => $idInst, ':tipo' => $idTipo, ':sexo' => $sexo, ':nasc' => $nasc
        ]);
        registrarAuditoria($pdo, (int)$user['IDUsuario'], $idInst, 'USUARIO_CRIADO', "Novo usuário '{$nome}' ({$perfil}) cadastrado.");
        $mensagem = 'Usuário cadastrado com sucesso!';
    } catch (PDOException $e) {
        $erro = 'Erro ao cadastrar: ' . $e->getMessage();
    }
}

$instituicoes = $pdo->query("SELECT IDInstituicao, Nome FROM Instituicao WHERE Ativo = 1 ORDER BY Nome")->fetchAll();
$tipos = $pdo->query("SELECT IDTipo, CONCAT(ABO, FatorRH) AS Rotulo FROM TipoSanguineo ORDER BY IDTipo")->fetchAll();
$usuarios = $pdo->query("
    SELECT u.*, i.Nome AS Instituicao, CONCAT(ts.ABO, ts.FatorRH) AS Tipo
    FROM Usuario u
    LEFT JOIN Instituicao i ON u.IDInstituicao = i.IDInstituicao
    LEFT JOIN TipoSanguineo ts ON u.IDTipoSanguineo = ts.IDTipo
    ORDER BY u.IDUsuario DESC
")->fetchAll();
?>

<?php if ($mensagem): ?><div class="alert alert-ok"><?= htmlspecialchars($mensagem) ?></div><?php endif; ?>
<?php if ($erro): ?><div class="alert alert-err"><?= htmlspecialchars($erro) ?></div><?php endif; ?>

<div class="card">
    <h3>➕ Cadastrar Usuário</h3>
    <form method="post">
        <input type="hidden" name="cadastrar_usuario" value="1">
        <div class="grid">
            <div><label>Nome Completo</label><input type="text" name="nome" required></div>
            <div><label>CPF (11 dígitos)</label><input type="text" name="cpf" maxlength="11" required></div>
            <div><label>E-mail</label><input type="email" name="email" required></div>
            <div>
                <label>Perfil</label>
                <select name="perfil" id="selPerfil" onchange="toggleInst()" required>
                    <option value="Admin Sistema">Admin Sistema (Sem instituição)</option>
                    <option value="Admin Orgao">Admin Órgão</option>
                    <option value="Doador">Doador</option>
                    <option value="Receptor">Receptor</option>
                </select>
            </div>
            <div id="boxInst" style="display:none;">
                <label>Instituição Vinculada</label>
                <select name="id_instituicao" id="selInst">
                    <option value="">Selecione...</option>
                    <?php foreach ($instituicoes as $i): ?>
                        <option value="<?= (int)$i['IDInstituicao'] ?>"><?= htmlspecialchars($i['Nome']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Tipo Sanguíneo</label>
                <select name="id_tipo">
                    <option value="">Não informado</option>
                    <?php foreach ($tipos as $t): ?>
                        <option value="<?= (int)$t['IDTipo'] ?>"><?= htmlspecialchars($t['Rotulo']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Sexo</label>
                <select name="sexo">
                    <option value="">Não informado</option>
                    <option value="M">Masculino</option>
                    <option value="F">Feminino</option>
                </select>
            </div>
            <div><label>Data de Nascimento</label><input type="date" name="data_nascimento"></div>
        </div>
        <button type="submit" class="btn" style="margin-top:14px;">Salvar Usuário</button>
    </form>
</div>

<div class="card">
    <h3>👥 Usuários Cadastrados</h3>
    <table>
        <thead><tr><th>ID</th><th>Nome</th><th>Perfil</th><th>Instituição</th><th>Tipo</th><th>E-mail</th></tr></thead>
        <tbody>
            <?php foreach ($usuarios as $u): ?>
                <tr>
                    <td>#<?= (int)$u['IDUsuario'] ?></td>
                    <td><?= htmlspecialchars($u['Nome']) ?></td>
                    <td><span class="badge"><?= htmlspecialchars($u['Perfil']) ?></span></td>
                    <td><?= htmlspecialchars($u['Instituicao'] ?? 'Sem vínculo (Global)') ?></td>
                    <td><?= $u['Tipo'] ? "<span class='badge b-red'>{$u['Tipo']}</span>" : '-' ?></td>
                    <td><?= htmlspecialchars($u['Email']) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
function toggleInst() {
    const p = document.getElementById('selPerfil').value;
    const box = document.getElementById('boxInst');
    const sel = document.getElementById('selInst');
    if (p === 'Admin Sistema') {
        box.style.display = 'none';
        sel.required = false;
        sel.value = '';
    } else {
        box.style.display = 'block';
        sel.required = true;
    }
}
toggleInst();
</script>
