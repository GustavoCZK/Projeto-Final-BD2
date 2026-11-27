DROP DATABASE IF EXISTS hemocentro_db;
CREATE DATABASE hemocentro_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hemocentro_db;

-- 1. Domínio ABO e Rh
CREATE TABLE TipoSanguineo (
    id_tipo INT AUTO_INCREMENT PRIMARY KEY,
    abo VARCHAR(2) NOT NULL CHECK (abo IN ('A', 'B', 'AB', 'O')),
    fator_rh CHAR(1) NOT NULL CHECK (fator_rh IN ('+', '-')),
    UNIQUE KEY uk_abo_rh (abo, fator_rh)
) ENGINE=InnoDB;

-- 2. Matriz de compatibilidade por componente (Hemácias vs. Plasma)
CREATE TABLE CompatibilidadeSanguinea (
    id_tipo_doador INT NOT NULL,
    id_tipo_receptor INT NOT NULL,
    tipo_componente VARCHAR(30) NOT NULL CHECK (tipo_componente IN ('Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco')),
    compativel BOOLEAN NOT NULL DEFAULT TRUE,
    PRIMARY KEY (id_tipo_doador, id_tipo_receptor, tipo_componente),
    CONSTRAINT fk_comp_doador FOREIGN KEY (id_tipo_doador) REFERENCES TipoSanguineo(id_tipo),
    CONSTRAINT fk_comp_receptor FOREIGN KEY (id_tipo_receptor) REFERENCES TipoSanguineo(id_tipo)
) ENGINE=InnoDB;

-- 3. Cadastro de Doadores
CREATE TABLE Doador (
    id_doador INT AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(120) NOT NULL,
    cpf CHAR(11) NOT NULL UNIQUE,
    sexo CHAR(1) NOT NULL CHECK (sexo IN ('M', 'F')),
    data_nascimento DATE NOT NULL,
    id_tipo_sanguineo INT NOT NULL,
    data_ultima_doacao DATE NULL,
    status_aptidao VARCHAR(25) NOT NULL DEFAULT 'Apto'
        CHECK (status_aptidao IN ('Apto', 'Inapto Temporario', 'Inapto Definitivo')),
    data_fim_inaptidao DATE NULL,
    CONSTRAINT fk_doador_tipo FOREIGN KEY (id_tipo_sanguineo) REFERENCES TipoSanguineo(id_tipo),
    CONSTRAINT chk_inaptidao_temp CHECK (
        status_aptidao <> 'Inapto Temporario' OR data_fim_inaptidao IS NOT NULL
    )
) ENGINE=InnoDB;

-- 4. Registro de Doações
CREATE TABLE DoacaoSangue (
    id_doacao INT AUTO_INCREMENT PRIMARY KEY,
    id_doador INT NOT NULL,
    data_hora_coleta DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    volume_ml INT NOT NULL CHECK (volume_ml BETWEEN 400 AND 500),
    resultado_sorologia VARCHAR(25) NOT NULL DEFAULT 'Em Analise'
        CHECK (resultado_sorologia IN ('Em Analise', 'Liberado', 'Reagente')),
    CONSTRAINT fk_doacao_doador FOREIGN KEY (id_doador) REFERENCES Doador(id_doador)
) ENGINE=InnoDB;

-- 5. Bolsas Fracionadas
CREATE TABLE BolsaHemocomponente (
    id_bolsa INT AUTO_INCREMENT PRIMARY KEY,
    id_doacao INT NOT NULL,
    tipo_componente VARCHAR(30) NOT NULL
        CHECK (tipo_componente IN ('Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco')),
    data_validade DATE NOT NULL,
    status_bolsa VARCHAR(20) NOT NULL DEFAULT 'Quarentena'
        CHECK (status_bolsa IN ('Quarentena', 'Disponivel', 'Reservada', 'Transfundida', 'Descartada')),
    CONSTRAINT fk_bolsa_doacao FOREIGN KEY (id_doacao) REFERENCES DoacaoSangue(id_doacao),
    INDEX idx_bolsa_fefo (tipo_componente, status_bolsa, data_validade)
) ENGINE=InnoDB;

-- 6. Hospitais Parceiros e Requisições Transfusionais
CREATE TABLE HospitalParceiro (
    id_hospital INT AUTO_INCREMENT PRIMARY KEY,
    nome_hospital VARCHAR(150) NOT NULL,
    cnes VARCHAR(20) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE RequisicaoTransfusao (
    id_requisicao INT AUTO_INCREMENT PRIMARY KEY,
    id_hospital INT NOT NULL,
    id_tipo_receptor INT NOT NULL,
    tipo_componente VARCHAR(30) NOT NULL
        CHECK (tipo_componente IN ('Concentrado de Hemacias', 'Plaquetas', 'Plasma Fresco')),
    quantidade_solicitada INT NOT NULL CHECK (quantidade_solicitada > 0),
    status_requisicao VARCHAR(25) NOT NULL DEFAULT 'Pendente'
        CHECK (status_requisicao IN ('Pendente', 'Atendida Parcialmente', 'Concluida')),
    data_solicitacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_req_hospital FOREIGN KEY (id_hospital) REFERENCES HospitalParceiro(id_hospital),
    CONSTRAINT fk_req_tipo FOREIGN KEY (id_tipo_receptor) REFERENCES TipoSanguineo(id_tipo)
) ENGINE=InnoDB;

CREATE TABLE ItemRequisicaoBolsa (
    id_requisicao INT NOT NULL,
    id_bolsa INT NOT NULL,
    data_alocacao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_requisicao, id_bolsa),
    CONSTRAINT fk_irb_req FOREIGN KEY (id_requisicao) REFERENCES RequisicaoTransfusao(id_requisicao),
    CONSTRAINT fk_irb_bolsa FOREIGN KEY (id_bolsa) REFERENCES BolsaHemocomponente(id_bolsa)
) ENGINE=InnoDB;

-- =====================================================================
-- TRIGGERS DE VALIDAÇÃO CLÍNICA E CICLO DE VIDA
-- =====================================================================
DELIMITER $$

CREATE TRIGGER trg_validar_aptidao_doador
BEFORE INSERT ON DoacaoSangue
FOR EACH ROW
BEGIN
    DECLARE v_sexo CHAR(1);
    DECLARE v_status VARCHAR(25);
    DECLARE v_data_fim DATE;
    DECLARE v_ultima_doacao DATE;
    DECLARE v_dias_minimos INT;
    DECLARE v_data_coleta DATE;

    SELECT sexo, status_aptidao, data_fim_inaptidao, data_ultima_doacao
      INTO v_sexo, v_status, v_data_fim, v_ultima_doacao
      FROM Doador
     WHERE id_doador = NEW.id_doador;

    IF v_status = 'Inapto Definitivo' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Coleta bloqueada: doador com inaptidao definitiva.';
    END IF;

    SET v_data_coleta = DATE(COALESCE(NEW.data_hora_coleta, NOW()));

    IF v_status = 'Inapto Temporario' THEN
        IF v_data_fim IS NULL OR v_data_coleta <= v_data_fim THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Coleta bloqueada: doador em periodo de inaptidao temporaria.';
        END IF;
    END IF;

    IF v_ultima_doacao IS NOT NULL THEN
        SET v_dias_minimos = IF(v_sexo = 'M', 60, 90);
        IF DATEDIFF(v_data_coleta, v_ultima_doacao) < v_dias_minimos THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Coleta bloqueada: intervalo minimo entre doacoes nao atingido.';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_fracionar_bolsa
AFTER INSERT ON DoacaoSangue
FOR EACH ROW
BEGIN
    DECLARE v_data_coleta DATE;
    SET v_data_coleta = DATE(COALESCE(NEW.data_hora_coleta, NOW()));

    INSERT INTO BolsaHemocomponente (id_doacao, tipo_componente, data_validade, status_bolsa)
    VALUES
        (NEW.id_doacao, 'Concentrado de Hemacias', DATE_ADD(v_data_coleta, INTERVAL 42 DAY), 'Quarentena'),
        (NEW.id_doacao, 'Plaquetas', DATE_ADD(v_data_coleta, INTERVAL 5 DAY), 'Quarentena'),
        (NEW.id_doacao, 'Plasma Fresco', DATE_ADD(v_data_coleta, INTERVAL 365 DAY), 'Quarentena');

    UPDATE Doador
       SET data_ultima_doacao = v_data_coleta,
           status_aptidao = IF(status_aptidao = 'Inapto Temporario' AND v_data_coleta > data_fim_inaptidao, 'Apto', status_aptidao),
           data_fim_inaptidao = IF(status_aptidao = 'Apto', NULL, data_fim_inaptidao)
     WHERE id_doador = NEW.id_doador;
END$$

CREATE TRIGGER trg_atualizar_pos_sorologia
AFTER UPDATE ON DoacaoSangue
FOR EACH ROW
BEGIN
    IF OLD.resultado_sorologia <> NEW.resultado_sorologia THEN
        IF NEW.resultado_sorologia = 'Liberado' THEN
            UPDATE BolsaHemocomponente
               SET status_bolsa = 'Disponivel'
             WHERE id_doacao = NEW.id_doacao
               AND status_bolsa = 'Quarentena';
        ELSEIF NEW.resultado_sorologia = 'Reagente' THEN
            UPDATE BolsaHemocomponente
               SET status_bolsa = 'Descartada'
             WHERE id_doacao = NEW.id_doacao
               AND status_bolsa IN ('Quarentena', 'Disponivel', 'Reservada');

            UPDATE Doador
               SET status_aptidao = 'Inapto Definitivo',
                   data_fim_inaptidao = NULL
             WHERE id_doador = NEW.id_doador;
        END IF;
    END IF;
END$$

-- =====================================================================
-- STORED PROCEDURE FEFO COM FOR UPDATE SKIP LOCKED
-- =====================================================================
CREATE PROCEDURE sp_atender_requisicao(IN p_id_requisicao INT)
BEGIN
    DECLARE v_tipo_receptor INT;
    DECLARE v_componente VARCHAR(30);
    DECLARE v_qtd_solicitada INT;
    DECLARE v_bolsa_id INT;
    DECLARE v_alocadas INT DEFAULT 0;
    DECLARE v_done INT DEFAULT 0;

    DECLARE cur_bolsas CURSOR FOR
        SELECT b.id_bolsa
          FROM BolsaHemocomponente b
          JOIN DoacaoSangue ds ON b.id_doacao = ds.id_doacao
          JOIN Doador d ON ds.id_doador = d.id_doador
          JOIN CompatibilidadeSanguinea cs
            ON cs.id_tipo_doador = d.id_tipo_sanguineo
           AND cs.id_tipo_receptor = v_tipo_receptor
           AND cs.tipo_componente = b.tipo_componente
           AND cs.compativel = TRUE
         WHERE b.tipo_componente = v_componente
           AND b.status_bolsa = 'Disponivel'
           AND b.data_validade >= CURDATE()
         ORDER BY b.data_validade ASC, b.id_bolsa ASC
         FOR UPDATE OF b SKIP LOCKED;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;

    SELECT id_tipo_receptor, tipo_componente, quantidade_solicitada
      INTO v_tipo_receptor, v_componente, v_qtd_solicitada
      FROM RequisicaoTransfusao
     WHERE id_requisicao = p_id_requisicao;

    OPEN cur_bolsas;
    read_loop: LOOP
        IF v_alocadas >= v_qtd_solicitada THEN
            LEAVE read_loop;
        END IF;

        FETCH cur_bolsas INTO v_bolsa_id;
        IF v_done = 1 THEN
            LEAVE read_loop;
        END IF;

        UPDATE BolsaHemocomponente
           SET status_bolsa = 'Reservada'
         WHERE id_bolsa = v_bolsa_id;

        INSERT INTO ItemRequisicaoBolsa (id_requisicao, id_bolsa)
        VALUES (p_id_requisicao, v_bolsa_id);

        SET v_alocadas = v_alocadas + 1;
    END LOOP;
    CLOSE cur_bolsas;

    UPDATE RequisicaoTransfusao
       SET status_requisicao = CASE
           WHEN v_alocadas = v_qtd_solicitada THEN 'Concluida'
           WHEN v_alocadas > 0 THEN 'Atendida Parcialmente'
           ELSE 'Pendente'
       END
     WHERE id_requisicao = p_id_requisicao;
END$$

DELIMITER ;

-- =====================================================================
-- VIEW DE MONITORAMENTO DE ESTOQUE CRÍTICO
-- =====================================================================
CREATE OR REPLACE VIEW vw_estoque_critico AS
SELECT
    CONCAT(ts.abo, ts.fator_rh) AS tipo_sanguineo,
    b.tipo_componente,
    COUNT(b.id_bolsa) AS total_disponivel,
    SUM(CASE WHEN b.data_validade <= DATE_ADD(CURDATE(), INTERVAL 2 DAY) THEN 1 ELSE 0 END) AS vencendo_48h,
    CASE
        WHEN COUNT(b.id_bolsa) < 5 THEN 'CRITICO - ACIONAR DOADORES'
        WHEN COUNT(b.id_bolsa) < 15 THEN 'ALERTA - ESTOQUE BAIXO'
        ELSE 'NORMAL'
    END AS situacao_estoque
FROM TipoSanguineo ts
LEFT JOIN Doador d ON d.id_tipo_sanguineo = ts.id_tipo
LEFT JOIN DoacaoSangue ds ON ds.id_doador = d.id_doador
LEFT JOIN BolsaHemocomponente b
       ON b.id_doacao = ds.id_doacao
      AND b.status_bolsa = 'Disponivel'
      AND b.data_validade >= CURDATE()
GROUP BY ts.id_tipo, ts.abo, ts.fator_rh, b.tipo_componente
ORDER BY total_disponivel ASC;