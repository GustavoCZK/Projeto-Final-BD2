<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function getPDO(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=hemocentro;charset=utf8mb4';
        $pdo = new PDO($dsn, 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function usuarioAtual(): ?array {
    if (empty($_SESSION['usuario_id'])) {
        return null;
    }
    $stmt = getPDO()->prepare("
        SELECT u.*, i.Nome AS NomeInstituicao, CONCAT(ts.ABO, ts.FatorRH) AS TipoSanguineo
        FROM Usuario u
        LEFT JOIN Instituicao i ON u.IDInstituicao = i.IDInstituicao
        LEFT JOIN TipoSanguineo ts ON u.IDTipoSanguineo = ts.IDTipo
        WHERE u.IDUsuario = :id AND u.Ativo = 1
    ");
    $stmt->execute([':id' => $_SESSION['usuario_id']]);
    $user = $stmt->fetch();
    return $user ?: null;
}

function isAdmin(?array $user): bool {
    if (!$user) return false;
    return in_array($user['Perfil'], ['Admin Sistema', 'Admin Orgao'], true);
}

function registrarAuditoria(PDO $pdo, ?int $idUsuario, ?int $idInstituicao, string $evento, string $descricao): void {
    $stmt = $pdo->prepare("
        INSERT INTO AuditoriaMovimentacao (IDUsuarioResponsavel, IDInstituicao, TipoEvento, Descricao)
        VALUES (:usr, :inst, :ev, :desc)
    ");
    $stmt->execute([
        ':usr' => $idUsuario,
        ':inst' => $idInstituicao,
        ':ev' => $evento,
        ':desc' => $descricao,
    ]);
}
