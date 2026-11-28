DROP DATABASE IF EXISTS hemocentro;
CREATE DATABASE hemocentro CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hemocentro;

CREATE TABLE TipoSanguineo (
    IDTipo INT AUTO_INCREMENT PRIMARY KEY,
    ABO VARCHAR(2) NOT NULL CHECK (ABO IN ('A', 'B', 'AB', 'O')),
    FatorRH CHAR(1) NOT NULL CHECK (FatorRH IN ('+', '-')),
    UNIQUE KEY uk_abo_rh (ABO, FatorRH)
) ENGINE=InnoDB;

CREATE TABLE CompatibilidadeSanguinea (
    IDTipoDoador INT NOT NULL,
    IDTipoReceptor INT NOT NULL,
    TipoComponente VARCHAR(30) NOT NULL CHECK (TipoComponente IN ('Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco')),
    Compativel BOOLEAN NOT NULL DEFAULT TRUE,
    PRIMARY KEY (IDTipoDoador, IDTipoReceptor, TipoComponente),
    FOREIGN KEY (IDTipoDoador) REFERENCES TipoSanguineo(IDTipo),
    FOREIGN KEY (IDTipoReceptor) REFERENCES TipoSanguineo(IDTipo)
) ENGINE=InnoDB;

CREATE TABLE Instituicao (
    IDInstituicao INT AUTO_INCREMENT PRIMARY KEY,
    Nome VARCHAR(150) NOT NULL,
    TipoInstituicao VARCHAR(30) NOT NULL CHECK (TipoInstituicao IN ('Hemocentro', 'Hospital', 'Clinica')),
    CNES VARCHAR(20) NOT NULL UNIQUE,
    Cidade VARCHAR(100) NOT NULL,
    Ativo BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE Usuario (
    IDUsuario INT AUTO_INCREMENT PRIMARY KEY,
    Nome VARCHAR(120) NOT NULL,
    CPF CHAR(11) NOT NULL UNIQUE,
    Email VARCHAR(120) NOT NULL UNIQUE,
    Perfil VARCHAR(20) NOT NULL CHECK (Perfil IN ('Admin Sistema', 'Admin Orgao', 'Doador', 'Receptor')),
    IDInstituicao INT NULL,
    IDTipoSanguineo INT NULL,
    Sexo CHAR(1) NULL CHECK (Sexo IN ('M', 'F')),
    DataNascimento DATE NULL,
    StatusAptidao VARCHAR(25) NOT NULL DEFAULT 'Apto' CHECK (StatusAptidao IN ('Apto', 'Inapto Temporario', 'Inapto Definitivo')),
    Ativo BOOLEAN NOT NULL DEFAULT TRUE,
    FOREIGN KEY (IDInstituicao) REFERENCES Instituicao(IDInstituicao),
    FOREIGN KEY (IDTipoSanguineo) REFERENCES TipoSanguineo(IDTipo),
    CONSTRAINT chk_vinculo_instituicao CHECK (
        (Perfil = 'Admin Sistema' AND IDInstituicao IS NULL) OR
        (Perfil <> 'Admin Sistema' AND IDInstituicao IS NOT NULL)
    )
) ENGINE=InnoDB;

CREATE TABLE EstoqueSangue (
    IDEstoque INT AUTO_INCREMENT PRIMARY KEY,
    IDInstituicao INT NOT NULL,
    IDTipoSanguineo INT NOT NULL,
    TipoComponente VARCHAR(30) NOT NULL CHECK (TipoComponente IN ('Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco')),
    QuantidadeBolsas INT NOT NULL DEFAULT 0 CHECK (QuantidadeBolsas >= 0),
    AtualizadoEm DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_estoque_inst_tipo (IDInstituicao, IDTipoSanguineo, TipoComponente),
    FOREIGN KEY (IDInstituicao) REFERENCES Instituicao(IDInstituicao),
    FOREIGN KEY (IDTipoSanguineo) REFERENCES TipoSanguineo(IDTipo)
) ENGINE=InnoDB;

CREATE TABLE TransferenciaSangue (
    IDTransferencia INT AUTO_INCREMENT PRIMARY KEY,
    IDInstituicaoOrigem INT NOT NULL,
    IDInstituicaoDestino INT NOT NULL,
    IDTipoSanguineo INT NOT NULL,
    TipoComponente VARCHAR(30) NOT NULL CHECK (TipoComponente IN ('Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco')),
    QuantidadeSolicitada INT NOT NULL CHECK (QuantidadeSolicitada > 0),
    StatusTransferencia VARCHAR(20) NOT NULL DEFAULT 'Pendente' CHECK (StatusTransferencia IN ('Pendente', 'Aprovada', 'Recusada')),
    IDSolicitante INT NOT NULL,
    IDAprovador INT NULL,
    DataSolicitacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    DataDecisao DATETIME NULL,
    Observacao VARCHAR(255) NULL,
    FOREIGN KEY (IDInstituicaoOrigem) REFERENCES Instituicao(IDInstituicao),
    FOREIGN KEY (IDInstituicaoDestino) REFERENCES Instituicao(IDInstituicao),
    FOREIGN KEY (IDTipoSanguineo) REFERENCES TipoSanguineo(IDTipo),
    FOREIGN KEY (IDSolicitante) REFERENCES Usuario(IDUsuario),
    FOREIGN KEY (IDAprovador) REFERENCES Usuario(IDUsuario),
    CONSTRAINT chk_inst_diferentes CHECK (IDInstituicaoOrigem <> IDInstituicaoDestino)
) ENGINE=InnoDB;

CREATE TABLE AgendamentoDoacao (
    IDAgendamento INT AUTO_INCREMENT PRIMARY KEY,
    IDDoador INT NOT NULL,
    IDInstituicao INT NOT NULL,
    IDAprovador INT NULL,
    DataHoraAgendada DATETIME NOT NULL,
    DataDecisao DATETIME NULL,
    StatusAgendamento VARCHAR(20) NOT NULL DEFAULT 'Solicitado'
        CHECK (StatusAgendamento IN ('Solicitado', 'Aprovado', 'Recusado', 'Concluido', 'Cancelado')),
    Observacao VARCHAR(255) NULL,
    FOREIGN KEY (IDDoador) REFERENCES Usuario(IDUsuario),
    FOREIGN KEY (IDInstituicao) REFERENCES Instituicao(IDInstituicao),
    FOREIGN KEY (IDAprovador) REFERENCES Usuario(IDUsuario)
) ENGINE=InnoDB;

CREATE TABLE AuditoriaMovimentacao (
    IDAuditoria INT AUTO_INCREMENT PRIMARY KEY,
    DataHora DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    IDUsuarioResponsavel INT NULL,
    IDInstituicao INT NULL,
    TipoEvento VARCHAR(50) NOT NULL,
    Descricao VARCHAR(255) NOT NULL,
    FOREIGN KEY (IDUsuarioResponsavel) REFERENCES Usuario(IDUsuario),
    FOREIGN KEY (IDInstituicao) REFERENCES Instituicao(IDInstituicao)
) ENGINE=InnoDB;

DELIMITER $$

CREATE TRIGGER trg_aprovar_transferencia
BEFORE UPDATE ON TransferenciaSangue
FOR EACH ROW
BEGIN
    DECLARE v_saldo_origem INT DEFAULT 0;

    IF OLD.StatusTransferencia = 'Pendente' AND NEW.StatusTransferencia = 'Aprovada' THEN
        SELECT COALESCE(QuantidadeBolsas, 0) INTO v_saldo_origem
        FROM EstoqueSangue
        WHERE IDInstituicao = NEW.IDInstituicaoOrigem
          AND IDTipoSanguineo = NEW.IDTipoSanguineo
          AND TipoComponente = NEW.TipoComponente;

        IF v_saldo_origem < NEW.QuantidadeSolicitada THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Transferencia bloqueada: saldo insuficiente na instituicao de origem.';
        END IF;

        UPDATE EstoqueSangue
        SET QuantidadeBolsas = QuantidadeBolsas - NEW.QuantidadeSolicitada
        WHERE IDInstituicao = NEW.IDInstituicaoOrigem
          AND IDTipoSanguineo = NEW.IDTipoSanguineo
          AND TipoComponente = NEW.TipoComponente;

        INSERT INTO EstoqueSangue (IDInstituicao, IDTipoSanguineo, TipoComponente, QuantidadeBolsas)
        VALUES (NEW.IDInstituicaoDestino, NEW.IDTipoSanguineo, NEW.TipoComponente, NEW.QuantidadeSolicitada)
        ON DUPLICATE KEY UPDATE QuantidadeBolsas = QuantidadeBolsas + NEW.QuantidadeSolicitada;

        SET NEW.DataDecisao = NOW();

        INSERT INTO AuditoriaMovimentacao (IDUsuarioResponsavel, IDInstituicao, TipoEvento, Descricao)
        VALUES (
            NEW.IDAprovador,
            NEW.IDInstituicaoOrigem,
            'TRANSFERENCIA_APROVADA',
            CONCAT('Transferencia #', NEW.IDTransferencia, ' aprovada: ', NEW.QuantidadeSolicitada, ' bolsa(s) de ', NEW.TipoComponente)
        );
    ELSEIF OLD.StatusTransferencia = 'Pendente' AND NEW.StatusTransferencia = 'Recusada' THEN
        SET NEW.DataDecisao = NOW();

        INSERT INTO AuditoriaMovimentacao (IDUsuarioResponsavel, IDInstituicao, TipoEvento, Descricao)
        VALUES (
            NEW.IDAprovador,
            NEW.IDInstituicaoOrigem,
            'TRANSFERENCIA_RECUSADA',
            CONCAT('Transferencia #', NEW.IDTransferencia, ' recusada.')
        );
    END IF;
END$$

DELIMITER $$

CREATE TRIGGER trg_concluir_agendamento
AFTER UPDATE ON AgendamentoDoacao
FOR EACH ROW
BEGIN
    DECLARE v_tipo INT;

    IF OLD.StatusAgendamento <> 'Concluido' AND NEW.StatusAgendamento = 'Concluido' THEN
        SELECT IDTipoSanguineo INTO v_tipo FROM Usuario WHERE IDUsuario = NEW.IDDoador;

        IF v_tipo IS NOT NULL THEN
            INSERT INTO EstoqueSangue (IDInstituicao, IDTipoSanguineo, TipoComponente, QuantidadeBolsas)
            VALUES (NEW.IDInstituicao, v_tipo, 'Concentrado de Hemacias', 1)
            ON DUPLICATE KEY UPDATE QuantidadeBolsas = QuantidadeBolsas + 1;
        END IF;

        INSERT INTO AuditoriaMovimentacao (IDUsuarioResponsavel, IDInstituicao, TipoEvento, Descricao)
        VALUES (
            NEW.IDDoador,
            NEW.IDInstituicao,
            'DOACAO_CONCLUIDA',
            CONCAT('Agendamento #', NEW.IDAgendamento, ' concluido. +1 bolsa adicionada ao estoque.')
        );
    END IF;
END$$

DELIMITER ;

INSERT INTO TipoSanguineo (ABO, FatorRH) VALUES
('O', '-'), ('O', '+'), ('A', '-'), ('A', '+'),
('B', '-'), ('B', '+'), ('AB', '-'), ('AB', '+');

INSERT INTO CompatibilidadeSanguinea (IDTipoDoador, IDTipoReceptor, TipoComponente, Compativel)
SELECT
    d.IDTipo, r.IDTipo, comp.TipoComponente,
    CASE
        WHEN comp.TipoComponente IN ('Concentrado de Hemacias', 'Plaquetas') THEN
            ((d.ABO = 'O') OR (d.ABO = 'A' AND r.ABO IN ('A', 'AB')) OR (d.ABO = 'B' AND r.ABO IN ('B', 'AB')) OR (d.ABO = 'AB' AND r.ABO = 'AB'))
            AND (d.FatorRH = '-' OR r.FatorRH = '+')
        ELSE
            ((d.ABO = 'AB') OR (d.ABO = 'A' AND r.ABO IN ('A', 'O')) OR (d.ABO = 'B' AND r.ABO IN ('B', 'O')) OR (d.ABO = 'O' AND r.ABO = 'O'))
            AND (d.FatorRH = '-' OR r.FatorRH = '+')
    END
FROM TipoSanguineo d
CROSS JOIN TipoSanguineo r
CROSS JOIN (
    SELECT 'Concentrado de Hemacias' AS TipoComponente
    UNION ALL SELECT 'Plaquetas'
    UNION ALL SELECT 'Plasma Fresco'
) comp;

INSERT INTO Instituicao (Nome, TipoInstituicao, CNES, Cidade) VALUES
('Hemocentro Regional Central', 'Hemocentro', '1000001', 'Fraiburgo'),
('Hospital Municipal Sao Lucas', 'Hospital', '2000002', 'Videira');

INSERT INTO Usuario (Nome, CPF, Email, Perfil, IDInstituicao, IDTipoSanguineo, Sexo, DataNascimento) VALUES
('Administrador Geral', '00000000001', 'admin@sistema.com', 'Admin Sistema', NULL, NULL, NULL, NULL),
('Gestor Hemocentro', '00000000002', 'gestor@hemocentro.com', 'Admin Orgao', 1, 1, 'M', '1985-04-10'),
('Carlos Doador', '00000000003', 'carlos@doador.com', 'Doador', 1, 1, 'M', '1992-08-20'),
('Mariana Receptora', '00000000004', 'mariana@receptor.com', 'Receptor', 2, 4, 'F', '1995-11-15');

INSERT INTO EstoqueSangue (IDInstituicao, IDTipoSanguineo, TipoComponente, QuantidadeBolsas) VALUES
(1, 1, 'Concentrado de Hemacias', 20),
(1, 4, 'Concentrado de Hemacias', 15),
(1, 1, 'Plaquetas', 8);
