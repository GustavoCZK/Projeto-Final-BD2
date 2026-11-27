<?php
declare(strict_types=1);

class Database {
    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $host = 'localhost';
        $porta = '3306';
        $banco = 'hemocentro_db';
        $usuario = 'root';
        $senha = 'root'; // Altere para 'root' se o seu MySQL exigir senha

        try {
            $dsn = "mysql:host={$host};port={$porta};dbname={$banco};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            self::$instance = new PDO($dsn, $usuario, $senha, $options);
            return self::$instance;
        } catch (PDOException $e) {
            die("Erro na conexão com o banco de dados: " . $e->getMessage());
        }
    }
}

function getPDO(): PDO {
    return Database::getConnection();
}