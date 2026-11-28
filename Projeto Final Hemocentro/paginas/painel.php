<?php
$resumoEstoque = $pdo->query("
    SELECT i.Nome AS Instituicao, CONCAT(ts.ABO, ts.FatorRH) AS Tipo, e.TipoComponente, e.QuantidadeBolsas
    FROM EstoqueSangue e
    JOIN Instituicao i ON e.IDInstituicao = i.IDInstituicao
    JOIN TipoSanguineo ts ON e.IDTipoSanguineo = ts.IDTipo
    ORDER BY i.Nome, ts.IDTipo, e.TipoComponente
")->fetchAll();

$auditorias = $pdo->query("
    SELECT a.*, u.Nome AS Usuario, i.Nome AS Instituicao
    FROM AuditoriaMovimentacao a
    LEFT JOIN Usuario u ON a.IDUsuarioResponsavel = u.IDUsuario
    LEFT JOIN Instituicao i ON a.IDInstituicao = i.IDInstituicao
    ORDER BY a.IDAuditoria DESC
    LIMIT 30
")->fetchAll();

$stats = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM Usuario WHERE Ativo = 1) AS total_usuarios,
        (SELECT COUNT(*) FROM Instituicao WHERE Ativo = 1) AS total_inst,
        (SELECT COALESCE(SUM(QuantidadeBolsas), 0) FROM EstoqueSangue) AS total_bolsas,
        (SELECT COUNT(*) FROM TransferenciaSangue WHERE StatusTransferencia = 'Pendente') AS transf_pendentes
")->fetch();
?>

<div class="grid" style="margin-bottom:20px;">
    <div class="card"><strong>Total de Bolsas em Rede</strong><h2><?= (int)$stats['total_bolsas'] ?></h2></div>
    <div class="card"><strong>Transferências Pendentes</strong><h2><?= (int)$stats['transf_pendentes'] ?></h2></div>
    <div class="card"><strong>Instituições Ativas</strong><h2><?= (int)$stats['total_inst'] ?></h2></div>
    <div class="card"><strong>Usuários Ativos</strong><h2><?= (int)$stats['total_usuarios'] ?></h2></div>
</div>

<div class="card">
    <h3>📦 Saldo Geral por Instituição</h3>
    <table>
        <thead><tr><th>Instituição</th><th>Tipo</th><th>Componente</th><th>Bolsas Disponíveis</th></tr></thead>
        <tbody>
            <?php foreach ($resumoEstoque as $r): ?>
                <tr>
                    <td><?= htmlspecialchars($r['Instituicao']) ?></td>
                    <td><span class="badge b-red"><?= htmlspecialchars($r['Tipo']) ?></span></td>
                    <td><?= htmlspecialchars($r['TipoComponente']) ?></td>
                    <td><strong><?= (int)$r['QuantidadeBolsas'] ?></strong></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h3>🛡️ Auditoria e Movimentações Recentes</h3>
    <table>
        <thead><tr><th>Data/Hora</th><th>Evento</th><th>Instituição</th><th>Responsável</th><th>Descrição</th></tr></thead>
        <tbody>
            <?php foreach ($auditorias as $a): ?>
                <tr>
                    <td><?= date('d/m/Y H:i', strtotime($a['DataHora'])) ?></td>
                    <td><span class="badge"><?= htmlspecialchars($a['TipoEvento']) ?></span></td>
                    <td><?= htmlspecialchars($a['Instituicao'] ?? 'Global') ?></td>
                    <td><?= htmlspecialchars($a['Usuario'] ?? 'Sistema') ?></td>
                    <td><?= htmlspecialchars($a['Descricao']) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
