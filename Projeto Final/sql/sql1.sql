USE hemocentro_db;

INSERT INTO TipoSanguineo (abo, fator_rh) VALUES
('O', '-'), ('O', '+'),
('A', '-'), ('A', '+'),
('B', '-'), ('B', '+'),
('AB', '-'), ('AB', '+');

-- Popula matriz de compatibilidade para todos os pares e componentes
INSERT INTO CompatibilidadeSanguinea (id_tipo_doador, id_tipo_receptor, tipo_componente, compativel)
SELECT
    d.id_tipo,
    r.id_tipo,
    comp.tipo_componente,
    CASE
        WHEN comp.tipo_componente IN ('Concentrado de Hemacias', 'Plaquetas') THEN
            (
                (d.abo = 'O')
                OR (d.abo = 'A' AND r.abo IN ('A', 'AB'))
                OR (d.abo = 'B' AND r.abo IN ('B', 'AB'))
                OR (d.abo = 'AB' AND r.abo = 'AB')
            )
            AND (d.fator_rh = '-' OR r.fator_rh = '+')
        ELSE -- Plasma Fresco (doador universal AB, receptor universal O)
            (
                (d.abo = 'AB')
                OR (d.abo = 'A' AND r.abo IN ('A', 'O'))
                OR (d.abo = 'B' AND r.abo IN ('B', 'O'))
                OR (d.abo = 'O' AND r.abo = 'O')
            )
            AND (d.fator_rh = '-' OR r.fator_rh = '+')
    END AS compativel
FROM TipoSanguineo d
CROSS JOIN TipoSanguineo r
CROSS JOIN (
    SELECT 'Concentrado de Hemacias' AS tipo_componente
    UNION ALL SELECT 'Plaquetas'
    UNION ALL SELECT 'Plasma Fresco'
) comp;

INSERT INTO HospitalParceiro (nome_hospital, cnes) VALUES
('Hospital Regional do Oeste', '2538190'),
('Hospital Sao Lucas', '7412098');

-- Doadores iniciais (IDs 1 a 3)
INSERT INTO Doador (nome, cpf, sexo, data_nascimento, id_tipo_sanguineo, data_ultima_doacao, status_aptidao) VALUES
('Carlos Eduardo Silva', '11122233344', 'M', '1992-05-14', 1, DATE_SUB(CURDATE(), INTERVAL 75 DAY), 'Apto'), -- O-
('Mariana Costa', '22233344455', 'F', '1996-09-21', 4, DATE_SUB(CURDATE(), INTERVAL 110 DAY), 'Apto'), -- A+
('Rafael Souza', '33344455566', 'M', '1988-01-30', 8, NULL, 'Apto'); -- AB+

-- Doações iniciais liberadas para testar FEFO e requisição
INSERT INTO DoacaoSangue (id_doador, data_hora_coleta, volume_ml, resultado_sorologia) VALUES
(1, DATE_SUB(NOW(), INTERVAL 10 DAY), 450, 'Em Analise'),
(2, DATE_SUB(NOW(), INTERVAL 4 DAY), 450, 'Em Analise');

UPDATE DoacaoSangue SET resultado_sorologia = 'Liberado' WHERE id_doacao IN (1, 2);