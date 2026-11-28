<?php
// Horários comerciais disponíveis (de hora em hora)
$gradeHorarios = ['08:00', '09:00', '10:00', '11:00', '13:00', '14:00', '15:00', '16:00', '17:00'];

// 1. Criar Solicitação de Agendamento
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['agendar_doacao'])) {
    try {
        $idDoadorFinal = $ehAdmin ? (int)$_POST['id_doador'] : (int)$user['IDUsuario'];
        $idInst = (int)$_POST['id_instituicao'];
        $data = $_POST['data_agendamento'] ?? '';
        $hora = $_POST['hora_agendamento'] ?? '';

        if (!in_array($hora, $gradeHorarios, true) || empty($data)) {
            throw new Exception('Selecione uma data e um horário válido da grade (de hora em hora).');
        }

        // Monta o DATETIME exato com minuto/segundo zerados (escopo de 1 hora)
        $dataHoraExata = "{$data} {$hora}:00";

        if (strtotime($dataHoraExata) < time()) {
            throw new Exception('Não é possível solicitar agendamento para uma data/hora no passado.');
        }

        // Verifica se o horário já está ocupado naquela instituição (Solicitado, Aprovado ou Concluido)
        $chk = $pdo->prepare("
            SELECT COUNT(*) FROM AgendamentoDoacao
            WHERE IDInstituicao = :inst
              AND DataHoraAgendada = :dt
              AND StatusAgendamento IN ('Solicitado', 'Aprovado', 'Concluido')
        ");
        $chk->execute([':inst' => $idInst, ':dt' => $dataHoraExata]);

        if ((int)$chk->fetchColumn() > 0) {
            throw new Exception("O horário das {$hora} no dia " . date('d/m/Y', strtotime($data)) . " já está reservado nesta instituição. Escolha outro horário.");
        }

        // Se o Admin criar direto, já entra como Aprovado; se for usuário comum, entra como Solicitado
        $statusInicial = $ehAdmin ? 'Aprovado' : 'Solicitado';
        $idAprov = $ehAdmin ? (int)$user['IDUsuario'] : null;

        $stmt = $pdo->prepare("
            INSERT INTO AgendamentoDoacao (IDDoador, IDInstituicao, IDAprovador, DataHoraAgendada, DataDecisao, StatusAgendamento, Observacao)
            VALUES (:doador, :inst, :aprov, :dt, :decisao, :st, :obs)
        ");
        $stmt->execute([
            ':doador'  => $idDoadorFinal,
            ':inst'    => $idInst,
            ':aprov'   => $idAprov,
            ':dt'      => $dataHoraExata,
            ':decisao' => $ehAdmin ? date('Y-m-d H:i:s') : null,
            ':st'      => $statusInicial,
            ':obs'     => trim($_POST['observacao'] ?? ''),
        ]);

        registrarAuditoria($pdo, (int)$user['IDUsuario'], $idInst, 'AGENDAMENTO_SOLICITADO', "Solicitação de doação para {$dataHoraExata} ({$statusInicial}).");
        $mensagem = $ehAdmin ? 'Agendamento registrado e aprovado!' : 'Solicitação enviada! Aguarde a aprovação do administrador da instituição.';
    } catch (Exception $e) {
        $erro = $e->getMessage();
    }
}

// 2. Atualizar Status (Aprovar, Recusar, Concluir ou Cancelar)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['atualizar_agendamento'])) {
    $novoStatus = $_POST['status'] ?? '';
    $idAgendamento = (int)$_POST['id_agendamento'];

    try {
        if (!$ehAdmin) {
            // Usuário comum só pode cancelar sua própria solicitação/agendamento
            if ($novoStatus !== 'Cancelado') {
                throw new Exception('Permissão negada para alterar para este status.');
            }
            $stmt = $pdo->prepare("
                UPDATE AgendamentoDoacao
                SET StatusAgendamento = 'Cancelado'
                WHERE IDAgendamento = :id AND IDDoador = :usr AND StatusAgendamento IN ('Solicitado', 'Aprovado')
            ");
            $stmt->execute([':id' => $idAgendamento, ':usr' => (int)$user['IDUsuario']]);
        } else {
            // Admin Orgao só aprova agendamentos da sua própria instituição (Admin Sistema aprova qualquer um)
            $sql = "UPDATE AgendamentoDoacao SET StatusAgendamento = :st, IDAprovador = :aprov, DataDecisao = NOW() WHERE IDAgendamento = :id";
            $params = [':st' => $novoStatus, ':aprov' => (int)$user['IDUsuario'], ':id' => $idAgendamento];

            if ($user['Perfil'] === 'Admin Orgao') {
                $sql .= " AND IDInstituicao = :inst";
                $params[':inst'] = (int)$user['IDInstituicao'];
            }

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($stmt->rowCount() === 0) {
                throw new Exception('Não foi possível atualizar (verifique se o agendamento pertence à sua instituição).');
            }

            registrarAuditoria($pdo, (int)$user['IDUsuario'], $user['IDInstituicao'], 'AGENDAMENTO_' . strtoupper($novoStatus), "Agendamento #{$idAgendamento} alterado para {$novoStatus}.");
        }

        $mensagem = "Status do agendamento #{$idAgendamento} atualizado para '{$novoStatus}'.";
    } catch (Exception $e) {
        $erro = $e->getMessage();
    }
}

$instituicoes = $pdo->query("SELECT IDInstituicao, Nome, Cidade FROM Instituicao WHERE Ativo = 1 ORDER BY Nome")->fetchAll();

// Filtro de consultas por perfil
if ($ehAdmin) {
    $doadores = $pdo->query("
        SELECT u.IDUsuario, u.Nome, CONCAT(ts.ABO, ts.FatorRH) AS Tipo
        FROM Usuario u
        LEFT JOIN TipoSanguineo ts ON u.IDTipoSanguineo = ts.IDTipo
        WHERE u.Perfil IN ('Doador', 'Receptor') AND u.Ativo = 1
        ORDER BY u.Nome
    ")->fetchAll();

    // Admin Orgao vê os agendamentos da sua instituição; Admin Sistema vê todos
    $whereInst = ($user['Perfil'] === 'Admin Orgao') ? "WHERE a.IDInstituicao = " . (int)$user['IDInstituicao'] : "";

    $agendamentos = $pdo->query("
        SELECT a.*, u.Nome AS Doador, CONCAT(ts.ABO, ts.FatorRH) AS Tipo, i.Nome AS Instituicao, ap.Nome AS Aprovador
        FROM AgendamentoDoacao a
        JOIN Usuario u ON a.IDDoador = u.IDUsuario
        LEFT JOIN TipoSanguineo ts ON u.IDTipoSanguineo = ts.IDTipo
        JOIN Instituicao i ON a.IDInstituicao = i.IDInstituicao
        LEFT JOIN Usuario ap ON a.IDAprovador = ap.IDUsuario
        {$whereInst}
        ORDER BY FIELD(a.StatusAgendamento, 'Solicitado', 'Aprovado', 'Concluido', 'Recusado', 'Cancelado'), a.DataHoraAgendada ASC
    ")->fetchAll();
} else {
    $stAg = $pdo->prepare("
        SELECT a.*, i.Nome AS Instituicao, ap.Nome AS Aprovador
        FROM AgendamentoDoacao a
        JOIN Instituicao i ON a.IDInstituicao = i.IDInstituicao
        LEFT JOIN Usuario ap ON a.IDAprovador = ap.IDUsuario
        WHERE a.IDDoador = :usr
        ORDER BY a.DataHoraAgendada DESC
    ");
    $stAg->execute([':usr' => (int)$user['IDUsuario']]);
    $agendamentos = $stAg->fetchAll();
}
?>

<?php if ($mensagem): ?><div class="alert alert-ok"><?= htmlspecialchars($mensagem) ?></div><?php endif; ?>
<?php if ($erro): ?><div class="alert alert-err"><?= htmlspecialchars($erro) ?></div><?php endif; ?>

<div class="card">
    <h3>📅 <?= $ehAdmin ? 'Agendar Coleta Direta' : 'Solicitar Agendamento de Doação (Escopo de 1h)' ?></h3>
    <form method="post">
        <input type="hidden" name="agendar_doacao" value="1">
        <div class="grid">
            <?php if ($ehAdmin): ?>
                <div>
                    <label>Doador</label>
                    <select name="id_doador" required>
                        <?php foreach ($doadores as $d): ?>
                            <option value="<?= (int)$d['IDUsuario'] ?>">
                                <?= htmlspecialchars("{$d['Nome']} ({$d['Tipo']})") ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php else: ?>
                <div>
                    <label>Solicitante</label>
                    <input type="text" value="<?= htmlspecialchars($user['Nome'] . ($user['TipoSanguineo'] ? " ({$user['TipoSanguineo']})" : '')) ?>" disabled>
                </div>
            <?php endif; ?>

            <div>
                <label>Local da Coleta (Instituição)</label>
                <select name="id_instituicao" required>
                    <?php foreach ($instituicoes as $i): ?>
                        <option value="<?= (int)$i['IDInstituicao'] ?>" <?= ((int)$user['IDInstituicao'] === (int)$i['IDInstituicao']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars("{$i['Nome']} - {$i['Cidade']}") ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label>Data Desejada</label>
                <input type="date" name="data_agendamento" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('+1 day')) ?>" required>
            </div>

            <div>
                <label>Horário (Slots de 1 hora)</label>
                <select name="hora_agendamento" required>
                    <?php foreach ($gradeHorarios as $h): ?>
                        <option value="<?= $h ?>"><?= $h ?> às <?= date('H:i', strtotime($h . ' +1 hour')) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label>Observação (opcional)</label>
                <input type="text" name="observacao" placeholder="Ex: Disponível apenas nesse horário">
            </div>
        </div>
        <button type="submit" class="btn" style="margin-top:14px;">
            <?= $ehAdmin ? 'Confirmar e Aprovar' : 'Enviar Solicitação' ?>
        </button>
    </form>
</div>

<div class="card">
    <h3>📋 <?= $ehAdmin ? 'Solicitações e Agenda da Instituição' : 'Minhas Solicitações de Agendamento' ?></h3>
    <?php if (empty($agendamentos)): ?>
        <p style="color:#64748b;">Nenhum agendamento encontrado.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Data e Faixa Horária</th>
                    <?php if ($ehAdmin): ?><th>Doador</th><th>Tipo</th><?php endif; ?>
                    <th>Instituição</th>
                    <th>Status</th>
                    <th>Aprovado por</th>
                    <th>Ações</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($agendamentos as $a): ?>
                    <?php
                    $inicio = strtotime($a['DataHoraAgendada']);
                    $faixa = date('d/m/Y', $inicio) . ' • ' . date('H:i', $inicio) . ' - ' . date('H:i', strtotime('+1 hour', $inicio));
                    $cls = match ($a['StatusAgendamento']) {
                        'Solicitado' => 'b-yellow',
                        'Aprovado'   => 'b-teal',
                        'Concluido'  => 'b-green',
                        default      => 'b-red',
                    };
                    ?>
                    <tr>
                        <td>#<?= (int)$a['IDAgendamento'] ?></td>
                        <td><strong><?= $faixa ?></strong></td>
                        <?php if ($ehAdmin): ?>
                            <td><?= htmlspecialchars($a['Doador']) ?></td>
                            <td><span class="badge b-red"><?= htmlspecialchars($a['Tipo'] ?? '-') ?></span></td>
                        <?php endif; ?>
                        <td><?= htmlspecialchars($a['Instituicao']) ?></td>
                        <td><span class="badge <?= $cls ?>"><?= htmlspecialchars($a['StatusAgendamento']) ?></span></td>
                        <td><?= htmlspecialchars($a['Aprovador'] ?? '-') ?></td>
                        <td>
                            <form method="post" style="display:flex; gap:5px; flex-wrap:wrap;">
                                <input type="hidden" name="atualizar_agendamento" value="1">
                                <input type="hidden" name="id_agendamento" value="<?= (int)$a['IDAgendamento'] ?>">

                                <?php if ($ehAdmin): ?>
                                    <?php if ($a['StatusAgendamento'] === 'Solicitado'): ?>
                                        <button type="submit" name="status" value="Aprovado" class="btn btn-sm btn-ok">Aprovar</button>
                                        <button type="submit" name="status" value="Recusado" class="btn btn-sm btn-danger">Recusar</button>
                                    <?php elseif ($a['StatusAgendamento'] === 'Aprovado'): ?>
                                        <button type="submit" name="status" value="Concluido" class="btn btn-sm btn-ok">Concluir (+1 Bolsa)</button>
                                        <button type="submit" name="status" value="Cancelado" class="btn btn-sm btn-danger">Cancelar</button>
                                    <?php else: ?>
                                        <small>-</small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?php if (in_array($a['StatusAgendamento'], ['Solicitado', 'Aprovado'], true)): ?>
                                        <button type="submit" name="status" value="Cancelado" class="btn btn-sm btn-danger">Cancelar</button>
                                    <?php else: ?>
                                        <small>-</small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
