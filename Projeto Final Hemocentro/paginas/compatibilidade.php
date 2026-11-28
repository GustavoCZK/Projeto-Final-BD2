<?php
$tipos = $pdo->query("SELECT IDTipo, CONCAT(ABO, FatorRH) AS Rotulo FROM TipoSanguineo ORDER BY IDTipo")->fetchAll();
$tipoSelecionado = (int)($_GET['tipo'] ?? ($user['IDTipoSanguineo'] ?? 1));
$componenteSelecionado = $_GET['comp'] ?? 'Concentrado de Hemacias';

$podeReceberDe = $pdo->prepare("
    SELECT CONCAT(ts.ABO, ts.FatorRH) AS Tipo
    FROM CompatibilidadeSanguinea cs
    JOIN TipoSanguineo ts ON cs.IDTipoDoador = ts.IDTipo
    WHERE cs.IDTipoReceptor = :tipo AND cs.TipoComponente = :comp AND cs.Compativel = 1
    ORDER BY ts.IDTipo
");
$podeReceberDe->execute([':tipo' => $tipoSelecionado, ':comp' => $componenteSelecionado]);
$doadoresCompativeis = $podeReceberDe->fetchAll(PDO::FETCH_COLUMN);

$podeDoarPara = $pdo->prepare("
    SELECT CONCAT(ts.ABO, ts.FatorRH) AS Tipo
    FROM CompatibilidadeSanguinea cs
    JOIN TipoSanguineo ts ON cs.IDTipoReceptor = ts.IDTipo
    WHERE cs.IDTipoDoador = :tipo AND cs.TipoComponente = :comp AND cs.Compativel = 1
    ORDER BY ts.IDTipo
");
$podeDoarPara->execute([':tipo' => $tipoSelecionado, ':comp' => $componenteSelecionado]);
$receptoresCompativeis = $podeDoarPara->fetchAll(PDO::FETCH_COLUMN);
?>

<div class="card">
    <h3>🧬 Consulta de Compatibilidade Sanguínea</h3>
    <form method="get" class="grid" style="align-items:end;">
        <input type="hidden" name="p" value="compatibilidade">
        <div>
            <label>Selecione o Tipo Sanguíneo</label>
            <select name="tipo">
                <?php foreach ($tipos as $t): ?>
                    <option value="<?= (int)$t['IDTipo'] ?>" <?= $tipoSelecionado === (int)$t['IDTipo'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($t['Rotulo']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label>Hemocomponente</label>
            <select name="comp">
                <option value="Concentrado de Hemacias" <?= $componenteSelecionado === 'Concentrado de Hemacias' ? 'selected' : '' ?>>Concentrado de Hemácias</option>
                <option value="Plaquetas" <?= $componenteSelecionado === 'Plaquetas' ? 'selected' : '' ?>>Plaquetas</option>
                <option value="Plasma Fresco" <?= $componenteSelecionado === 'Plasma Fresco' ? 'selected' : '' ?>>Plasma Fresco</option>
            </select>
        </div>
        <div><button type="submit" class="btn">Consultar Matriz</button></div>
    </form>
</div>

<div class="grid">
    <div class="card">
        <h3>📥 Pode RECEBER de:</h3>
        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:10px;">
            <?php foreach ($doadoresCompativeis as $t): ?>
                <span class="badge b-green" style="font-size:1.1rem; padding:8px 14px;"><?= htmlspecialchars($t) ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card">
        <h3>📤 Pode DOAR para:</h3>
        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:10px;">
            <?php foreach ($receptoresCompativeis as $t): ?>
                <span class="badge b-red" style="font-size:1.1rem; padding:8px 14px;"><?= htmlspecialchars($t) ?></span>
            <?php endforeach; ?>
        </div>
    </div>
</div>
