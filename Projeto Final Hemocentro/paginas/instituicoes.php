<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cadastrar_inst'])) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO Instituicao (Nome, TipoInstituicao, CNES, Cidade)
            VALUES (:nome, :tipo, :cnes, :cidade)
        ");
        $stmt->execute([
            ':nome' => trim($_POST['nome']),
            ':tipo' => $_POST['tipo'],
            ':cnes' => trim($_POST['cnes']),
            ':cidade' => trim($_POST['cidade']),
        ]);
        $idNova = (int)$pdo->lastInsertId();
        registrarAuditoria($pdo, (int)$user['IDUsuario'], $idNova, 'INSTITUICAO_CRIADA', "Instituição '{$_POST['nome']}' cadastrada.");
        $mensagem = 'Instituição cadastrada com sucesso!';
    } catch (PDOException $e) {
        $erro = 'Erro ao cadastrar instituição: ' . $e->getMessage();
    }
}

$lista = $pdo->query("
    SELECT i.*, (SELECT COUNT(*) FROM Usuario u WHERE u.IDInstituicao = i.IDInstituicao) AS qtd_usuarios
    FROM Instituicao i
    ORDER BY i.IDInstituicao DESC
")->fetchAll();
?>

<?php if ($mensagem): ?><div class="alert alert-ok"><?= htmlspecialchars($mensagem) ?></div><?php endif; ?>
<?php if ($erro): ?><div class="alert alert-err"><?= htmlspecialchars($erro) ?></div><?php endif; ?>

<div class="card">
    <h3>🏥 Cadastrar Instituição</h3>
    <form method="post">
        <input type="hidden" name="cadastrar_inst" value="1">
        <div class="grid">
            <div><label>Nome da Instituição</label><input type="text" name="nome" required></div>
            <div>
                <label>Tipo</label>
                <select name="tipo" required>
                    <option value="Hemocentro">Hemocentro</option>
                    <option value="Hospital">Hospital</option>
                    <option value="Clinica">Clínica</option>
                </select>
            </div>
            <div><label>CNES</label><input type="text" name="cnes" required></div>
            <div><label>Cidade</label><input type="text" name="cidade" required></div>
        </div>
        <button type="submit" class="btn" style="margin-top:14px;">Salvar Instituição</button>
    </form>
</div>

<div class="card">
    <h3>📋 Instituições Cadastradas</h3>
    <table>
        <thead><tr><th>ID</th><th>Nome</th><th>Tipo</th><th>CNES</th><th>Cidade</th><th>Usuários Vinculados</th></tr></thead>
        <tbody>
            <?php foreach ($lista as $i): ?>
                <tr>
                    <td>#<?= (int)$i['IDInstituicao'] ?></td>
                    <td><?= htmlspecialchars($i['Nome']) ?></td>
                    <td><span class="badge"><?= htmlspecialchars($i['TipoInstituicao']) ?></span></td>
                    <td><?= htmlspecialchars($i['CNES']) ?></td>
                    <td><?= htmlspecialchars($i['Cidade']) ?></td>
                    <td><?= (int)$i['qtd_usuarios'] ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
