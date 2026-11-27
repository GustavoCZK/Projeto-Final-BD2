<?php
declare(strict_types=1);

$dbPath = file_exists(__DIR__ . '/../config/database.php')
    ? __DIR__ . '/../config/database.php'
    : __DIR__ . '/config/database.php';

require_once $dbPath;

$pdo = getPDO();
$aba = $_GET['aba'] ?? 'painel';
$abasValidas = ['painel', 'doadores', 'coleta', 'sorologia', 'requisicoes'];
if (!in_array($aba, $abasValidas, true)) {
    $aba = 'painel';
}

$mensagem = '';
$erro = '';

// ==================== AÇÕES POST ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'cadastrar_doador') {
        $aba = 'doadores';
        $nome = trim($_POST['nome'] ?? '');
        $cpf = preg_replace('/\D/', '', $_POST['cpf'] ?? '');
        $sexo = $_POST['sexo'] ?? '';
        $nascimento = $_POST['data_nascimento'] ?? '';
        $idTipo = (int)($_POST['id_tipo_sanguineo'] ?? 0);
        $status = $_POST['status_aptidao'] ?? 'Apto';
        $dataFim = !empty($_POST['data_fim_inaptidao']) ? $_POST['data_fim_inaptidao'] : null;

        if ($nome === '' || strlen($cpf) !== 11 || !in_array($sexo, ['M', 'F'], true) || $idTipo <= 0) {
            $erro = 'Preencha todos os campos obrigatórios corretamente (CPF com 11 dígitos).';
        } elseif ($status === 'Inapto Temporario' && $dataFim === null) {
            $erro = 'Informe a data de término para doador Inapto Temporário.';
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO Doador (nome, cpf, sexo, data_nascimento, id_tipo_sanguineo, status_aptidao, data_fim_inaptidao)
                    VALUES (:nome, :cpf, :sexo, :nasc, :tipo, :status, :fim)
                ");
                $stmt->execute([
                    ':nome'   => $nome,
                    ':cpf'    => $cpf,
                    ':sexo'   => $sexo,
                    ':nasc'   => $nascimento,
                    ':tipo'   => $idTipo,
                    ':status' => $status,
                    ':fim'    => $status === 'Inapto Temporario' ? $dataFim : null,
                ]);
                $mensagem = 'Doador cadastrado com sucesso.';
            } catch (PDOException $e) {
                $erro = 'Erro ao cadastrar doador: ' . $e->getMessage();
            }
        }
    }

    if ($acao === 'registrar_doacao') {
        $aba = 'coleta';
        $idDoador = (int)($_POST['id_doador'] ?? 0);
        $volume = (int)($_POST['volume_ml'] ?? 450);

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO DoacaoSangue (id_doador, volume_ml) VALUES (:doador, :vol)");
            $stmt->execute([':doador' => $idDoador, ':vol' => $volume]);
            $idDoacao = (int)$pdo->lastInsertId();
            $pdo->commit();
            $mensagem = "Coleta #{$idDoacao} registrada. O trigger criou 3 bolsas em Quarentena.";
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $erro = 'Bloqueio do SGBD: ' . $e->getMessage();
        }
    }

    if ($acao === 'atualizar_sorologia') {
        $aba = 'sorologia';
        $idDoacao = (int)($_POST['id_doacao'] ?? 0);
        $resultado = $_POST['resultado_sorologia'] ?? '';

        if ($idDoacao > 0 && in_array($resultado, ['Em Analise', 'Liberado', 'Reagente'], true)) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("UPDATE DoacaoSangue SET resultado_sorologia = :res WHERE id_doacao = :id");
                $stmt->execute([':res' => $resultado, ':id' => $idDoacao]);
                $pdo->commit();
                $mensagem = "Sorologia da doação #{$idDoacao} atualizada para '{$resultado}'.";
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $erro = 'Erro ao atualizar sorologia: ' . $e->getMessage();
            }
        }
    }

    if ($acao === 'atender_requisicao') {
        $aba = 'requisicoes';
        $idHospital = (int)($_POST['id_hospital'] ?? 0);
        $idTipo = (int)($_POST['id_tipo_receptor'] ?? 0);
        $componente = $_POST['tipo_componente'] ?? '';
        $qtd = (int)($_POST['quantidade_solicitada'] ?? 0);

        if ($idHospital <= 0 || $idTipo <= 0 || $qtd <= 0 || !in_array($componente, ['Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco'], true)) {
            $erro = 'Dados da requisição inválidos.';
        } else {
            try {
                $pdo->beginTransaction();
                $ins = $pdo->prepare("
                    INSERT INTO RequisicaoTransfusao (id_hospital, id_tipo_receptor, tipo_componente, quantidade_solicitada)
                    VALUES (:hosp, :tipo, :comp, :qtd)
                ");
                $ins->execute([
                    ':hosp' => $idHospital,
                    ':tipo' => $idTipo,
                    ':comp' => $componente,
                    ':qtd'  => $qtd,
                ]);
                $idReq = (int)$pdo->lastInsertId();

                $call = $pdo->prepare("CALL sp_atender_requisicao(:id_req)");
                $call->execute([':id_req' => $idReq]);
                $call->closeCursor();

                $pdo->commit();

                $stReq = $pdo->prepare("SELECT status_requisicao FROM RequisicaoTransfusao WHERE id_requisicao = :id");
                $stReq->execute([':id' => $idReq]);
                $statusFinal = (string)$stReq->fetchColumn();

                $stBolsa = $pdo->prepare("SELECT id_bolsa FROM ItemRequisicaoBolsa WHERE id_requisicao = :id ORDER BY id_bolsa");
                $stBolsa->execute([':id' => $idReq]);
                $bolsas = $stBolsa->fetchAll(PDO::FETCH_COLUMN);

                $lista = $bolsas ? 'Bolsas FEFO: #' . implode(', #', $bolsas) : 'Nenhuma bolsa compatível disponível.';
                $mensagem = "Requisição #{$idReq} -> {$statusFinal}. {$lista}";
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $erro = 'Erro ao atender requisição: ' . $e->getMessage();
            }
        }
    }
}

// ==================== CONSULTAS ====================
$kpis = $pdo->query("
    SELECT
        SUM(CASE WHEN status_bolsa = 'Disponivel' AND data_validade >= CURDATE() THEN 1 ELSE 0 END) AS disponiveis,
        SUM(CASE WHEN status_bolsa = 'Quarentena' THEN 1 ELSE 0 END) AS quarentena,
        SUM(CASE WHEN status_bolsa = 'Disponivel' AND data_validade BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 2 DAY) THEN 1 ELSE 0 END) AS vencendo_48h,
        SUM(CASE WHEN status_bolsa = 'Reservada' THEN 1 ELSE 0 END) AS reservadas
    FROM BolsaHemocomponente
")->fetch();

$estoque = $pdo->query("SELECT * FROM vw_estoque_critico")->fetchAll();
$tipos = $pdo->query("SELECT id_tipo, CONCAT(abo, fator_rh) AS rotulo FROM TipoSanguineo ORDER BY id_tipo")->fetchAll();
$hospitais = $pdo->query("SELECT id_hospital, nome_hospital FROM HospitalParceiro ORDER BY nome_hospital")->fetchAll();

$doadores = $pdo->query("
    SELECT d.*, CONCAT(ts.abo, ts.fator_rh) AS tipo_sanguineo
    FROM Doador d
    JOIN TipoSanguineo ts ON d.id_tipo_sanguineo = ts.id_tipo
    ORDER BY d.id_doador DESC
")->fetchAll();

$doacoes = $pdo->query("
    SELECT ds.*, d.nome AS doador, CONCAT(ts.abo, ts.fator_rh) AS tipo
    FROM DoacaoSangue ds
    JOIN Doador d ON ds.id_doador = d.id_doador
    JOIN TipoSanguineo ts ON d.id_tipo_sanguineo = ts.id_tipo
    ORDER BY ds.id_doacao DESC
")->fetchAll();

$bolsas = $pdo->query("
    SELECT b.*, CONCAT(ts.abo, ts.fator_rh) AS tipo_doador, d.nome AS doador
    FROM BolsaHemocomponente b
    JOIN DoacaoSangue ds ON b.id_doacao = ds.id_doacao
    JOIN Doador d ON ds.id_doador = d.id_doador
    JOIN TipoSanguineo ts ON d.id_tipo_sanguineo = ts.id_tipo
    ORDER BY FIELD(b.status_bolsa, 'Disponivel', 'Quarentena', 'Reservada', 'Transfundida', 'Descartada'),
             b.data_validade ASC, b.id_bolsa ASC
")->fetchAll();

$requisicoes = $pdo->query("
    SELECT r.*, h.nome_hospital, CONCAT(ts.abo, ts.fator_rh) AS tipo_receptor,
           GROUP_CONCAT(CONCAT('#', irb.id_bolsa) ORDER BY irb.id_bolsa SEPARATOR ', ') AS bolsas
    FROM RequisicaoTransfusao r
    JOIN HospitalParceiro h ON r.id_hospital = h.id_hospital
    JOIN TipoSanguineo ts ON r.id_tipo_receptor = ts.id_tipo
    LEFT JOIN ItemRequisicaoBolsa irb ON r.id_requisicao = irb.id_requisicao
    GROUP BY r.id_requisicao
    ORDER BY r.id_requisicao DESC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>HemoVida - Gestão de Banco de Sangue</title>
  <link rel="stylesheet" href="./assets/style.css">
</head>
<body>
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-icon">+</div>
      <div>
        <h2>HemoVida</h2>
        <span>Hemocentro • MySQL 8</span>
      </div>
    </div>
    <nav class="nav">
      <a href="?aba=painel" class="<?= $aba === 'painel' ? 'active' : '' ?>">📊 Painel & Estoque</a>
      <a href="?aba=doadores" class="<?= $aba === 'doadores' ? 'active' : '' ?>">🧑‍⚕️ Doadores</a>
      <a href="?aba=coleta" class="<?= $aba === 'coleta' ? 'active' : '' ?>">🩸 Coleta & Fracionamento</a>
      <a href="?aba=sorologia" class="<?= $aba === 'sorologia' ? 'active' : '' ?>">🔬 Sorologia</a>
      <a href="?aba=requisicoes" class="<?= $aba === 'requisicoes' ? 'active' : '' ?>">🏥 Requisições FEFO</a>
    </nav>
    <div class="sidebar-foot">UNOESC • Banco de Dados II</div>
  </aside>

  <div class="main">
    <header class="topbar">
      <div>
        <h1>Gestão de Banco de Sangue</h1>
        <p>Controle transacional, quarentena sorológica e alocação FEFO</p>
      </div>
      <a href="?aba=coleta" class="btn btn-primary">+ Nova Coleta</a>
    </header>

    <div class="content">
      <?php if ($mensagem): ?>
        <div class="alert alert-ok"><?= htmlspecialchars($mensagem) ?></div>
      <?php endif; ?>
      <?php if ($erro): ?>
        <div class="alert alert-err"><?= htmlspecialchars($erro) ?></div>
      <?php endif; ?>

      <div class="kpi-grid">
        <div class="kpi">
          <div class="label">Disponíveis</div>
          <div class="val"><?= (int)($kpis['disponiveis'] ?? 0) ?></div>
        </div>
        <div class="kpi">
          <div class="label">Em Quarentena</div>
          <div class="val"><?= (int)($kpis['quarentena'] ?? 0) ?></div>
        </div>
        <div class="kpi danger">
          <div class="label">Vencendo &le; 48h</div>
          <div class="val"><?= (int)($kpis['vencendo_48h'] ?? 0) ?></div>
        </div>
        <div class="kpi">
          <div class="label">Reservadas</div>
          <div class="val"><?= (int)($kpis['reservadas'] ?? 0) ?></div>
        </div>
      </div>

      <?php if ($aba === 'painel'): ?>
        <div class="card">
          <h2>Estoque Crítico (vw_estoque_critico)</h2>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Tipo</th><th>Componente</th><th>Disponível</th><th>Vencendo &le; 48h</th><th>Situação</th></tr>
              </thead>
              <tbody>
                <?php foreach ($estoque as $e):
                  $cls = match ($e['situacao_estoque']) {
                    'NORMAL' => 'b-ok',
                    'ALERTA - ESTOQUE BAIXO' => 'b-warn',
                    default => 'b-err',
                  };
                ?>
                  <tr>
                    <td><span class="badge b-blood"><?= htmlspecialchars($e['tipo_sanguineo']) ?></span></td>
                    <td><?= htmlspecialchars($e['tipo_componente'] ?? '-') ?></td>
                    <td><strong><?= (int)$e['total_disponivel'] ?></strong></td>
                    <td><?= (int)$e['vencendo_48h'] ?></td>
                    <td><span class="badge <?= $cls ?>"><?= htmlspecialchars($e['situacao_estoque']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <h2>Bolsas Cadastradas (Ordenação FEFO)</h2>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Bolsa</th><th>Doação</th><th>Doador</th><th>Tipo</th><th>Componente</th><th>Validade</th><th>Status</th></tr>
              </thead>
              <tbody>
                <?php foreach ($bolsas as $b):
                  $st = match ($b['status_bolsa']) {
                    'Disponivel' => 'b-ok',
                    'Quarentena' => 'b-warn',
                    'Reservada'  => 'b-info',
                    default      => 'b-err',
                  };
                ?>
                  <tr>
                    <td>#<?= (int)$b['id_bolsa'] ?></td>
                    <td>#<?= (int)$b['id_doacao'] ?></td>
                    <td><?= htmlspecialchars($b['doador']) ?></td>
                    <td><span class="badge b-blood"><?= htmlspecialchars($b['tipo_doador']) ?></span></td>
                    <td><?= htmlspecialchars($b['tipo_componente']) ?></td>
                    <td><?= date('d/m/Y', strtotime($b['data_validade'])) ?></td>
                    <td><span class="badge <?= $st ?>"><?= htmlspecialchars($b['status_bolsa']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($aba === 'doadores'): ?>
        <div class="card">
          <h2>Cadastrar Doador</h2>
          <form method="post" action="?aba=doadores">
            <input type="hidden" name="acao" value="cadastrar_doador">
            <div class="grid-form">
              <div class="field"><label>Nome</label><input type="text" name="nome" required></div>
              <div class="field"><label>CPF (11 dígitos)</label><input type="text" name="cpf" maxlength="11" required></div>
              <div class="field">
                <label>Sexo</label>
                <select name="sexo" required>
                  <option value="M">Masculino (mín. 60 dias)</option>
                  <option value="F">Feminino (mín. 90 dias)</option>
                </select>
              </div>
              <div class="field"><label>Nascimento</label><input type="date" name="data_nascimento" required></div>
              <div class="field">
                <label>Tipo Sanguíneo</label>
                <select name="id_tipo_sanguineo" required>
                  <?php foreach ($tipos as $t): ?>
                    <option value="<?= (int)$t['id_tipo'] ?>"><?= htmlspecialchars($t['rotulo']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label>Aptidão</label>
                <select name="status_aptidao">
                  <option value="Apto">Apto</option>
                  <option value="Inapto Temporario">Inapto Temporário</option>
                  <option value="Inapto Definitivo">Inapto Definitivo</option>
                </select>
              </div>
              <div class="field"><label>Fim Inaptidão (se temporário)</label><input type="date" name="data_fim_inaptidao"></div>
            </div>
            <div style="margin-top: 14px;"><button type="submit" class="btn btn-primary">Salvar Doador</button></div>
          </form>
        </div>

        <div class="card">
          <h2>Doadores</h2>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>ID</th><th>Nome</th><th>CPF</th><th>Sexo</th><th>Tipo</th><th>Última Doação</th><th>Aptidão</th></tr>
              </thead>
              <tbody>
                <?php foreach ($doadores as $d): ?>
                  <tr>
                    <td>#<?= (int)$d['id_doador'] ?></td>
                    <td><?= htmlspecialchars($d['nome']) ?></td>
                    <td><?= htmlspecialchars($d['cpf']) ?></td>
                    <td><?= htmlspecialchars($d['sexo']) ?></td>
                    <td><span class="badge b-blood"><?= htmlspecialchars($d['tipo_sanguineo']) ?></span></td>
                    <td><?= $d['data_ultima_doacao'] ? date('d/m/Y', strtotime($d['data_ultima_doacao'])) : 'Nunca' ?></td>
                    <td><?= htmlspecialchars($d['status_aptidao']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($aba === 'coleta'): ?>
        <div class="card">
          <h2>Registrar Coleta de Sangue</h2>
          <form method="post" action="?aba=coleta">
            <input type="hidden" name="acao" value="registrar_doacao">
            <div class="grid-form">
              <div class="field">
                <label>Doador</label>
                <select name="id_doador" required>
                  <?php foreach ($doadores as $d): ?>
                    <option value="<?= (int)$d['id_doador'] ?>">
                      <?= htmlspecialchars("{$d['nome']} ({$d['tipo_sanguineo']}) - {$d['status_aptidao']}") ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field"><label>Volume (400 a 500 mL)</label><input type="number" name="volume_ml" min="400" max="500" value="450" required></div>
            </div>
            <div style="margin-top: 14px;"><button type="submit" class="btn btn-primary">Confirmar Coleta</button></div>
          </form>
        </div>

        <div class="card">
          <h2>Doações Registradas</h2>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>ID</th><th>Doador</th><th>Tipo</th><th>Data/Hora</th><th>Volume</th><th>Sorologia</th></tr>
              </thead>
              <tbody>
                <?php foreach ($doacoes as $h): ?>
                  <tr>
                    <td>#<?= (int)$h['id_doacao'] ?></td>
                    <td><?= htmlspecialchars($h['doador']) ?></td>
                    <td><span class="badge b-blood"><?= htmlspecialchars($h['tipo']) ?></span></td>
                    <td><?= date('d/m/Y H:i', strtotime($h['data_hora_coleta'])) ?></td>
                    <td><?= (int)$h['volume_ml'] ?> mL</td>
                    <td><?= htmlspecialchars($h['resultado_sorologia']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($aba === 'sorologia'): ?>
        <div class="card">
          <h2>Triagem Sorológica</h2>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>Doação</th><th>Doador</th><th>Tipo</th><th>Status Atual</th><th>Atualizar</th></tr>
              </thead>
              <tbody>
                <?php foreach ($doacoes as $row): ?>
                  <tr>
                    <td>#<?= (int)$row['id_doacao'] ?></td>
                    <td><?= htmlspecialchars($row['doador']) ?></td>
                    <td><span class="badge b-blood"><?= htmlspecialchars($row['tipo']) ?></span></td>
                    <td><?= htmlspecialchars($row['resultado_sorologia']) ?></td>
                    <td>
                      <form method="post" action="?aba=sorologia" style="display:flex; gap:8px;">
                        <input type="hidden" name="acao" value="atualizar_sorologia">
                        <input type="hidden" name="id_doacao" value="<?= (int)$row['id_doacao'] ?>">
                        <select name="resultado_sorologia">
                          <option value="Em Analise" <?= $row['resultado_sorologia'] === 'Em Analise' ? 'selected' : '' ?>>Em Análise</option>
                          <option value="Liberado" <?= $row['resultado_sorologia'] === 'Liberado' ? 'selected' : '' ?>>Liberado</option>
                          <option value="Reagente" <?= $row['resultado_sorologia'] === 'Reagente' ? 'selected' : '' ?>>Reagente</option>
                        </select>
                        <button type="submit" class="btn btn-primary btn-sm">Salvar</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($aba === 'requisicoes'): ?>
        <div class="card">
          <h2>Requisição Transfusional (FEFO)</h2>
          <form method="post" action="?aba=requisicoes">
            <input type="hidden" name="acao" value="atender_requisicao">
            <div class="grid-form">
              <div class="field">
                <label>Hospital</label>
                <select name="id_hospital" required>
                  <?php foreach ($hospitais as $h): ?>
                    <option value="<?= (int)$h['id_hospital'] ?>"><?= htmlspecialchars($h['nome_hospital']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label>Tipo do Receptor</label>
                <select name="id_tipo_receptor" required>
                  <?php foreach ($tipos as $t): ?>
                    <option value="<?= (int)$t['id_tipo'] ?>"><?= htmlspecialchars($t['rotulo']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label>Componente</label>
                <select name="tipo_componente" required>
                  <option value="Concentrado de Hemacias">Concentrado de Hemácias</option>
                  <option value="Plaquetas">Plaquetas</option>
                  <option value="Plasma Fresco">Plasma Fresco</option>
                </select>
              </div>
              <div class="field"><label>Quantidade</label><input type="number" name="quantidade_solicitada" min="1" value="1" required></div>
            </div>
            <div style="margin-top: 14px;"><button type="submit" class="btn btn-primary">Reservar Bolsas (FEFO)</button></div>
          </form>
        </div>

        <div class="card">
          <h2>Requisições</h2>
          <div class="table-wrap">
            <table>
              <thead>
                <tr><th>ID</th><th>Hospital</th><th>Receptor</th><th>Componente</th><th>Qtd</th><th>Status</th><th>Bolsas</th></tr>
              </thead>
              <tbody>
                <?php foreach ($requisicoes as $req): ?>
                  <tr>
                    <td>#<?= (int)$req['id_requisicao'] ?></td>
                    <td><?= htmlspecialchars($req['nome_hospital']) ?></td>
                    <td><span class="badge b-blood"><?= htmlspecialchars($req['tipo_receptor']) ?></span></td>
                    <td><?= htmlspecialchars($req['tipo_componente']) ?></td>
                    <td><?= (int)$req['quantidade_solicitada'] ?></td>
                    <td><?= htmlspecialchars($req['status_requisicao']) ?></td>
                    <td><?= htmlspecialchars($req['bolsas'] ?? '-') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</body>
</html>