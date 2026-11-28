<?php
// 1. Adicionar saldo manual (para testes iniciais)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajustar_saldo'])) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO EstoqueSangue (IDInstituicao, IDTipoSanguineo, TipoComponente, QuantidadeBolsas)
            VALUES (:inst, :tipo, :comp, :qtd)
            ON DUPLICATE KEY UPDATE QuantidadeBolsas = QuantidadeBolsas + :qtd2
        ");
        $qtd = (int)$_POST['quantidade'];
        $stmt->execute([
            ':inst' => (int)$_POST['id_instituicao'],
            ':tipo' => (int)$_POST['id_tipo'],
            ':comp' => $_POST['componente'],
            ':qtd'  => $qtd,
            ':qtd2' => $qtd,
        ]);
        registrarAuditoria($pdo, (int)$user['IDUsuario'], (int)$_POST['id_instituicao'], 'ENTRADA_ESTOQUE', "Entrada manual de {$qtd} bolsa(s) de {$_POST['componente']}.");
        $mensagem = 'Saldo atualizado com sucesso!';
    } catch (PDOException $e) {
        $erro = 'Erro ao atualizar saldo: ' . $e->getMessage();
    }
}

// 2. Solicitar transferência (com validação clara antes de inserir)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['solicitar_transf'])) {
    try {
        $origem = (int)($_POST['origem'] ?? 0);
        $destino = (int)($_POST['destino'] ?? 0);
        $idTipo = (int)($_POST['id_tipo'] ?? 0);
        $comp = $_POST['componente'] ?? '';
        $qtd = (int)($_POST['quantidade'] ?? 0);

        if ($origem <= 0 || $destino <= 0) {
            throw new Exception('Selecione a instituição de origem e a de destino.');
        }
        if ($origem === $destino) {
            throw new Exception('A instituição fornecedora (Origem) e a recebedora (Destino) devem ser diferentes.');
        }
        if ($qtd <= 0) {
            throw new Exception('A quantidade solicitada deve ser maior que zero.');
        }

        // Verifica saldo disponível na origem antes mesmo de abrir o pedido
        $stSaldo = $pdo->prepare("
            SELECT COALESCE(QuantidadeBolsas, 0)
            FROM EstoqueSangue
            WHERE IDInstituicao = :orig AND IDTipoSanguineo = :tipo AND TipoComponente = :comp
        ");
        $stSaldo->execute([':orig' => $origem, ':tipo' => $idTipo, ':comp' => $comp]);
        $saldoDisponivel = (int)$stSaldo->fetchColumn();

        if ($saldoDisponivel < $qtd) {
            throw new Exception("Saldo insuficiente na instituição de origem! Disponível no momento: {$saldoDisponivel} bolsa(s) desse tipo/componente.");
        }

        $stmt = $pdo->prepare("
            INSERT INTO TransferenciaSangue (IDInstituicaoOrigem, IDInstituicaoDestino, IDTipoSanguineo, TipoComponente, QuantidadeSolicitada, IDSolicitante, Observacao)
            VALUES (:orig, :dest, :tipo, :comp, :qtd, :sol, :obs)
        ");
        $stmt->execute([
            ':orig' => $origem,
            ':dest' => $destino,
            ':tipo' => $idTipo,
            ':comp' => $comp,
            ':qtd'  => $qtd,
            ':sol'  => (int)$user['IDUsuario'],
            ':obs'  => trim($_POST['observacao'] ?? ''),
        ]);

        $idNovaTransf = (int)$pdo->lastInsertId();
        registrarAuditoria($pdo, (int)$user['IDUsuario'], $destino, 'TRANSFERENCIA_SOLICITADA', "Solicitação #{$idNovaTransf} de {$qtd} bolsa(s) de {$comp}.");
        $mensagem = "Pedido de transferência #{$idNovaTransf} enviado com sucesso! Aguardando aprovação.";
    } catch (Exception $e) {
        $erro = 'Não foi possível solicitar: ' . $e->getMessage();
    }
}

// 3. Aprovar ou Recusar
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['decidir_transf'])) {
    try {
        $idTransf = (int)$_POST['id_transferencia'];
        $decisao = $_POST['decisao'] ?? '';

        $stmt = $pdo->prepare("
            UPDATE TransferenciaSangue
            SET StatusTransferencia = :st, IDAprovador = :aprov
            WHERE IDTransferencia = :id AND StatusTransferencia = 'Pendente'
        ");
        $stmt->execute([
            ':st'    => $decisao,
            ':aprov' => (int)$user['IDUsuario'],
            ':id'    => $idTransf,
        ]);

        if ($stmt->rowCount() === 0) {
            throw new Exception('Esta transferência já foi processada ou não foi encontrada.');
        }

        $mensagem = "Transferência #{$idTransf} marcada como '{$decisao}' e saldos atualizados!";
    } catch (Exception $e) {
        $erro = 'Erro ao processar decisão: ' . $e->getMessage();
    }
}

$instituicoes = $pdo->query("SELECT IDInstituicao, Nome, Cidade FROM Instituicao WHERE Ativo = 1 ORDER BY Nome")->fetchAll();
$tipos = $pdo->query("SELECT IDTipo, CONCAT(ABO, FatorRH) AS Rotulo FROM TipoSanguineo ORDER BY IDTipo")->fetchAll();

// Consulta todo o estoque disponível para mostrar na tabela e alimentar o indicador dinâmico do formulário
$estoques = $pdo->query("
    SELECT e.IDInstituicao, i.Nome AS Instituicao, e.IDTipoSanguineo, CONCAT(ts.ABO, ts.FatorRH) AS Tipo,
           e.TipoComponente, e.QuantidadeBolsas, e.AtualizadoEm
    FROM EstoqueSangue e
    JOIN Instituicao i ON e.IDInstituicao = i.IDInstituicao
    JOIN TipoSanguineo ts ON e.IDTipoSanguineo = ts.IDTipo
    ORDER BY i.Nome ASC, ts.IDTipo ASC, e.TipoComponente ASC
")->fetchAll();

// Monta mapa JSON [IDInstituicao][IDTipoSanguineo][TipoComponente] => QuantidadeBolsas
$mapaEstoque = [];
foreach ($estoques as $item) {
    $mapaEstoque[$item['IDInstituicao']][$item['IDTipoSanguineo']][$item['TipoComponente']] = (int)$item['QuantidadeBolsas'];
}

$transferencias = $pdo->query("
    SELECT t.*, orig.Nome AS Origem, dest.Nome AS Destino, CONCAT(ts.ABO, ts.FatorRH) AS Tipo,
           sol.Nome AS Solicitante, apr.Nome AS Aprovador
    FROM TransferenciaSangue t
    JOIN Instituicao orig ON t.IDInstituicaoOrigem = orig.IDInstituicao
    JOIN Instituicao dest ON t.IDInstituicaoDestino = dest.IDInstituicao
    JOIN TipoSanguineo ts ON t.IDTipoSanguineo = ts.IDTipo
    JOIN Usuario sol ON t.IDSolicitante = sol.IDUsuario
    LEFT JOIN Usuario apr ON t.IDAprovador = apr.IDUsuario
    ORDER BY FIELD(t.StatusTransferencia, 'Pendente', 'Aprovada', 'Recusada'), t.IDTransferencia DESC
")->fetchAll();

// Define origem e destino padrão diferentes para evitar choque logo ao abrir a tela
$defaultOrigem = $instituicoes[0]['IDInstituicao'] ?? 1;
$defaultDestino = $user['IDInstituicao'] ?? ($instituicoes[1]['IDInstituicao'] ?? $defaultOrigem);
if ($defaultOrigem == $defaultDestino && count($instituicoes) > 1) {
    foreach ($instituicoes as $inst) {
        if ((int)$inst['IDInstituicao'] !== (int)$defaultDestino) {
            $defaultOrigem = (int)$inst['IDInstituicao'];
            break;
        }
    }
}
?>

<?php if ($mensagem): ?><div class="alert alert-ok"><?= htmlspecialchars($mensagem) ?></div><?php endif; ?>
<?php if ($erro): ?><div class="alert alert-err"><?= htmlspecialchars($erro) ?></div><?php endif; ?>

<div class="card">
    <h3>📦 Saldo Disponível por Instituição, Tipo Sanguíneo e Bolsa</h3>
    <?php if (empty($estoques)): ?>
        <p style="color:#64748b;">Nenhuma bolsa registrada no estoque ainda.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Instituição</th>
                    <th>Tipo Sanguíneo</th>
                    <th>Tipo de Bolsa (Componente)</th>
                    <th>Saldo Disponível</th>
                    <th>Última Atualização</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($estoques as $e): ?>
                    <?php
                    $qtd = (int)$e['QuantidadeBolsas'];
                    $badgeSaldo = $qtd === 0 ? 'b-red' : ($qtd < 5 ? 'b-yellow' : 'b-green');
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($e['Instituicao']) ?></strong></td>
                        <td><span class="badge b-red"><?= htmlspecialchars($e['Tipo']) ?></span></td>
                        <td><?= htmlspecialchars($e['TipoComponente']) ?></td>
                        <td><span class="badge <?= $badgeSaldo ?>" style="font-size:0.9rem;"><?= $qtd ?> bolsa(s)</span></td>
                        <td><small><?= date('d/m/Y H:i', strtotime($e['AtualizadoEm'])) ?></small></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="grid">
    <div class="card">
        <h3>🔄 Solicitar Transferência de Sangue</h3>
        <form method="post">
            <input type="hidden" name="solicitar_transf" value="1">
            <div style="margin-bottom:10px;">
                <label>Instituição Fornecedora (Origem)</label>
                <select name="origem" id="selOrigem" onchange="atualizarSaldoVisual()" required>
                    <?php foreach ($instituicoes as $i): ?>
                        <option value="<?= (int)$i['IDInstituicao'] ?>" <?= ((int)$defaultOrigem === (int)$i['IDInstituicao']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars("{$i['Nome']} ({$i['Cidade']})") ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:10px;">
                <label>Instituição Recebedora (Destino)</label>
                <select name="destino" id="selDestino" required>
                    <?php foreach ($instituicoes as $i): ?>
                        <option value="<?= (int)$i['IDInstituicao'] ?>" <?= ((int)$defaultDestino === (int)$i['IDInstituicao']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars("{$i['Nome']} ({$i['Cidade']})") ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid" style="margin-bottom:10px;">
                <div>
                    <label>Tipo Sanguíneo</label>
                    <select name="id_tipo" id="selTipo" onchange="atualizarSaldoVisual()" required>
                        <?php foreach ($tipos as $t): ?>
                            <option value="<?= (int)$t['IDTipo'] ?>"><?= htmlspecialchars($t['Rotulo']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Tipo de Bolsa</label>
                    <select name="componente" id="selComp" onchange="atualizarSaldoVisual()" required>
                        <option value="Concentrado de Hemacias">Concentrado de Hemácias</option>
                        <option value="Plaquetas">Plaquetas</option>
                        <option value="Plasma Fresco">Plasma Fresco</option>
                    </select>
                </div>
                <div>
                    <label>Quantidade</label>
                    <input type="number" name="quantidade" id="inpQtd" min="1" value="1" required>
                </div>
            </div>

            <div id="boxSaldoInfo" style="padding:10px 12px; border-radius:6px; margin-bottom:12px; font-size:0.9rem; font-weight:600; background:#f8fafc; border:1px solid #cbd5e1;">
                Saldo disponível na origem: <span id="lblSaldoOrigem">0</span> bolsa(s)
            </div>

            <div style="margin-bottom:10px;"><label>Observação / Justificativa</label><input type="text" name="observacao" placeholder="Ex: Reposição cirúrgica"></div>
            <button type="submit" class="btn" id="btnSolicitar">Enviar Pedido de Transferência</button>
        </form>
    </div>

    <div class="card">
        <h3>➕ Entrada Rápida de Saldo (Testes)</h3>
        <form method="post">
            <input type="hidden" name="ajustar_saldo" value="1">
            <div style="margin-bottom:10px;">
                <label>Instituição</label>
                <select name="id_instituicao" required>
                    <?php foreach ($instituicoes as $i): ?>
                        <option value="<?= (int)$i['IDInstituicao'] ?>"><?= htmlspecialchars($i['Nome']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid" style="margin-bottom:10px;">
                <div>
                    <label>Tipo Sanguíneo</label>
                    <select name="id_tipo" required>
                        <?php foreach ($tipos as $t): ?>
                            <option value="<?= (int)$t['IDTipo'] ?>"><?= htmlspecialchars($t['Rotulo']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Tipo de Bolsa</label>
                    <select name="componente" required>
                        <option value="Concentrado de Hemacias">Concentrado de Hemácias</option>
                        <option value="Plaquetas">Plaquetas</option>
                        <option value="Plasma Fresco">Plasma Fresco</option>
                    </select>
                </div>
                <div><label>Qtd Bolsas</label><input type="number" name="quantidade" min="1" value="5" required></div>
            </div>
            <button type="submit" class="btn btn-warn">Adicionar ao Estoque</button>
        </form>
    </div>
</div>

<div class="card">
    <h3>📋 Pedidos e Aprovações de Transferência</h3>
    <?php if (empty($transferencias)): ?>
        <p style="color:#64748b;">Nenhuma transferência solicitada até o momento.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Origem &rarr; Destino</th>
                    <th>Tipo / Bolsa</th>
                    <th>Qtd</th>
                    <th>Solicitante</th>
                    <th>Status</th>
                    <th>Ação</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($transferencias as $t): ?>
                    <tr>
                        <td>#<?= (int)$t['IDTransferencia'] ?></td>
                        <td><?= htmlspecialchars($t['Origem']) ?> &rarr; <strong><?= htmlspecialchars($t['Destino']) ?></strong></td>
                        <td><span class="badge b-red"><?= htmlspecialchars($t['Tipo']) ?></span> <?= htmlspecialchars($t['TipoComponente']) ?></td>
                        <td><strong><?= (int)$t['QuantidadeSolicitada'] ?></strong></td>
                        <td><?= htmlspecialchars($t['Solicitante']) ?></td>
                        <td>
                            <?php
                            $cls = $t['StatusTransferencia'] === 'Aprovada' ? 'b-green' : ($t['StatusTransferencia'] === 'Recusada' ? 'b-red' : 'b-yellow');
                            ?>
                            <span class="badge <?= $cls ?>"><?= htmlspecialchars($t['StatusTransferencia']) ?></span>
                        </td>
                        <td>
                            <?php if ($t['StatusTransferencia'] === 'Pendente'): ?>
                                <form method="post" style="display:flex; gap:5px;">
                                    <input type="hidden" name="decidir_transf" value="1">
                                    <input type="hidden" name="id_transferencia" value="<?= (int)$t['IDTransferencia'] ?>">
                                    <button type="submit" name="decisao" value="Aprovada" class="btn btn-sm btn-ok">Aprovar</button>
                                    <button type="submit" name="decisao" value="Recusada" class="btn btn-sm btn-danger">Recusar</button>
                                </form>
                            <?php else: ?>
                                <small><?= $t['Aprovador'] ? 'Por ' . htmlspecialchars($t['Aprovador']) : 'Finalizada' ?></small>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<script>
const estoqueMap = <?= json_encode($mapaEstoque, JSON_UNESCAPED_UNICODE) ?>;

function atualizarSaldoVisual() {
    const orig = document.getElementById('selOrigem').value;
    const tipo = document.getElementById('selTipo').value;
    const comp = document.getElementById('selComp').value;
    const lbl = document.getElementById('lblSaldoOrigem');
    const box = document.getElementById('boxSaldoInfo');
    const inpQtd = document.getElementById('inpQtd');

    let saldo = 0;
    if (estoqueMap[orig] && estoqueMap[orig][tipo] && estoqueMap[orig][tipo][comp] !== undefined) {
        saldo = parseInt(estoqueMap[orig][tipo][comp], 10);
    }

    lbl.textContent = saldo;

    if (saldo > 0) {
        box.style.background = '#dcfce7';
        box.style.borderColor = '#86efac';
        box.style.color = '#166534';
        inpQtd.max = saldo;
    } else {
        box.style.background = '#fee2e2';
        box.style.borderColor = '#fca5a5';
        box.style.color = '#991b1b';
        inpQtd.removeAttribute('max');
    }
}

atualizarSaldoVisual();
</script>
