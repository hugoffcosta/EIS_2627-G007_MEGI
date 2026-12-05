-- =====================================================================
-- Trustport - Migração para quem JÁ TEM a base de dados "trustport" criada
-- (feedback do Sprint 1: categorias de produto numa tabela própria)
--
-- Como usar: phpMyAdmin -> base "trustport" -> separador "Importar"
--            -> escolher este ficheiro -> "Importar". Correr UMA VEZ.
-- Não apaga nenhuma tabela nem nenhuma encomenda.
-- Quem importar o trustport_db.sql de raiz (versão 5) não precisa disto.
-- =====================================================================

USE trustport;

-- 1. Tabela das categorias
CREATE TABLE IF NOT EXISTS category (
    category_id  INT AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(80)  NOT NULL UNIQUE,
    description  VARCHAR(255) NULL,
    is_active    BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT IGNORE INTO category (category_id, name, description) VALUES
(1, 'Clothing and textiles',              'Garments, footwear, fabrics and accessories'),
(2, 'Books and documents',                'Books, printed material and paperwork'),
(3, 'Household goods',                    'Home appliances, kitchenware and decoration'),
(4, 'Sports and leisure',                 'Sports equipment, toys and hobby items'),
(5, 'Components and industrial products', 'Spare parts, components and tools'),
(6, 'Perishables and food',               'Food and other goods with limited shelf life'),
(7, 'Other',                              'Items that do not fit any other category'),
(8, 'Electronics',                        'Computers, phones and other electronic devices');

-- 2. Nova coluna em product
ALTER TABLE product ADD COLUMN category_id INT NULL AFTER client_id;

-- 3. Converter o texto antigo em category_id
--    (nomes dos dados de teste em português -> categoria equivalente)
UPDATE product SET category_id = 8 WHERE category_id IS NULL AND TRIM(category) IN ('Eletrónica', 'Electrónica');
UPDATE product SET category_id = 2 WHERE category_id IS NULL AND TRIM(category) = 'Livros';
UPDATE product SET category_id = 1 WHERE category_id IS NULL AND TRIM(category) IN ('Roupa', 'Calçado');

--    textos que já são nomes de categorias
UPDATE product p JOIN category c ON c.name = TRIM(p.category)
   SET p.category_id = c.category_id
 WHERE p.category_id IS NULL;

--    outros textos escritos à mão passam a ser categorias novas (não se perde informação)
INSERT IGNORE INTO category (name)
SELECT DISTINCT TRIM(category) FROM product
 WHERE category_id IS NULL AND category IS NOT NULL AND TRIM(category) <> '';

UPDATE product p JOIN category c ON c.name = TRIM(p.category)
   SET p.category_id = c.category_id
 WHERE p.category_id IS NULL;

--    produtos sem categoria ficam em "Other"
UPDATE product SET category_id = 7 WHERE category_id IS NULL;

-- 4. Tornar obrigatória, ligar com chave estrangeira e retirar a coluna de texto
ALTER TABLE product MODIFY category_id INT NOT NULL;
ALTER TABLE product ADD CONSTRAINT fk_product_category
    FOREIGN KEY (category_id) REFERENCES category(category_id) ON DELETE RESTRICT;
ALTER TABLE product DROP COLUMN category;

-- 5. Campos da encomenda usados pelo OrderDAL (instalacoes existentes).
-- Este bloco pode ser executado isoladamente se a migracao de categorias ja foi aplicada.
-- Preserva os registos existentes; IF NOT EXISTS permite repetir este bloco no MariaDB.
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS pickup_address VARCHAR(255) NULL AFTER origin_lat,
    ADD COLUMN IF NOT EXISTS dropoff_address VARCHAR(255) NULL AFTER pickup_address,
    ADD COLUMN IF NOT EXISTS notes VARCHAR(500) NULL AFTER code_validated_at,
    ADD COLUMN IF NOT EXISTS pickup_at DATETIME NULL AFTER dest_long,
    ADD COLUMN IF NOT EXISTS requested_delivery_at DATETIME NULL AFTER pickup_at;

-- 6. Prazos contam a partir do primeiro pagamento aprovado da encomenda.
-- Express agendado: limite de 24h a partir da recolha marcada (ou pagamento, se posterior).
-- Standard: nao entregar antes de 48h, ou da data posterior pedida.
-- Apenas encomendas em curso; o historico de entregas nao e alterado.
UPDATE orders o
JOIN (
    SELECT order_id, MIN(paid_at) AS paid_at FROM payment
    WHERE payment_type = 'order' AND payment_status = 'approved' AND paid_at IS NOT NULL
    GROUP BY order_id
) p ON p.order_id = o.order_id
SET o.expected_delivery_time = CASE WHEN o.service_type = 'express'
        THEN DATE_ADD(GREATEST(p.paid_at, COALESCE(o.pickup_at, p.paid_at)), INTERVAL 24 HOUR)
        ELSE GREATEST(DATE_ADD(p.paid_at, INTERVAL 48 HOUR),
                      COALESCE(o.requested_delivery_at, DATE_ADD(p.paid_at, INTERVAL 48 HOUR)),
                      COALESCE(o.pickup_at, DATE_ADD(p.paid_at, INTERVAL 48 HOUR))) END
WHERE o.order_status IN ('paid', 'assigned', 'in_transit');

UPDATE orders SET expected_delivery_time = NULL WHERE order_status = 'pending';

-- 7. Estado do estafeta e historico partilhados com o cliente.
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS courier_phase VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS status_updated_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS order_event (
    event_id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    courier_id INT NOT NULL,
    phase VARCHAR(30) NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    FOREIGN KEY (courier_id) REFERENCES courier_profile(courier_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 8. Divisao dos pagamentos das encomendas: 80% estafeta, 20% TrustPort.
-- Mantem o preco pago pelo cliente. Nao altera pagamentos RTO, pendentes ou reembolsados.
UPDATE payment p
JOIN orders o ON o.order_id = p.order_id
SET p.courier_amount = ROUND(o.price * 0.80, 2),
    p.comission_amount = o.price - ROUND(o.price * 0.80, 2)
WHERE p.payment_type = 'order' AND p.payment_status = 'approved';

-- 9. Preferencia de servico: apenas Express ou Standard.
-- Os antigos regimes de horario nao sao tipos de servico: passam a Standard.
-- Preserva courier_id, month e year, e mantem escolhas Express/Standard ja existentes.
ALTER TABLE work_preference MODIFY regime_type
    ENUM('full_time','part_time','weekends','flexible','express','standard') NOT NULL;

UPDATE work_preference SET regime_type = 'standard'
WHERE regime_type NOT IN ('express', 'standard');

ALTER TABLE work_preference MODIFY regime_type ENUM('express','standard') NOT NULL;

-- 10. Nova tabela de precos progressivos; preserva precos de encomendas ja criadas.
ALTER TABLE pricing_settings
    ADD COLUMN IF NOT EXISTS rate_km_after_50 DECIMAL(6,2) NOT NULL DEFAULT 0.45,
    ADD COLUMN IF NOT EXISTS rate_kg_after_50 DECIMAL(6,2) NOT NULL DEFAULT 0.08,
    ADD COLUMN IF NOT EXISTS rate_kg_after_500 DECIMAL(6,2) NOT NULL DEFAULT 0.04,
    ADD COLUMN IF NOT EXISTS express_multiplier DECIMAL(4,2) NOT NULL DEFAULT 1.40;

INSERT INTO pricing_settings (admin_id, fee_base, rate_km, rate_km_after_50, rate_kg, rate_kg_after_50, rate_kg_after_500, express_multiplier)
SELECT NULL, 3.50, 0.60, 0.45, 0.15, 0.08, 0.04, 1.40
WHERE NOT EXISTS (
    SELECT 1 FROM (
        SELECT * FROM pricing_settings ORDER BY updated_at DESC, setting_id DESC LIMIT 1
    ) current_pricing
    WHERE fee_base = 3.50 AND rate_km = 0.60 AND rate_km_after_50 = 0.45
      AND rate_kg = 0.15 AND rate_kg_after_50 = 0.08 AND rate_kg_after_500 = 0.04
      AND express_multiplier = 1.40
);

-- 11. Documentos dos veiculos: metadados e conteudo binario em SQL.
-- Blocos de 256 KB permitem ficheiros ate 5 MB mesmo com max_allowed_packet de 1 MB.
CREATE TABLE IF NOT EXISTS vehicle_document (
    document_id INT AUTO_INCREMENT PRIMARY KEY,
    vehicle_id INT NOT NULL,
    document_kind ENUM('registration','inspection','insurance') NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(80) NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY vehicle_document_kind (vehicle_id, document_kind),
    FOREIGN KEY (vehicle_id) REFERENCES vehicle(vehicle_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vehicle_document_chunk (
    document_id INT NOT NULL,
    chunk_index INT UNSIGNED NOT NULL,
    content MEDIUMBLOB NOT NULL,
    PRIMARY KEY (document_id, chunk_index),
    FOREIGN KEY (document_id) REFERENCES vehicle_document(document_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 12. Tarifas lineares e comissao configuraveis no painel do Administrador.
ALTER TABLE pricing_settings ADD COLUMN IF NOT EXISTS platform_commission_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00;
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS pricing_setting_id INT NULL,
    ADD COLUMN IF NOT EXISTS platform_commission_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00;

INSERT INTO pricing_settings (admin_id, fee_base, rate_km, rate_kg, express_multiplier, platform_commission_percent)
SELECT NULL, 2.50, 0.40, 0.30, 1.40, 20.00
WHERE NOT EXISTS (
    SELECT 1 FROM (
        SELECT * FROM pricing_settings ORDER BY updated_at DESC, setting_id DESC LIMIT 1
    ) current_pricing
    WHERE fee_base = 2.50 AND rate_km = 0.40 AND rate_kg = 0.30
      AND express_multiplier = 1.40 AND platform_commission_percent = 20.00
);
-- Masked payment references (no raw financial credentials).
ALTER TABLE payment ADD COLUMN IF NOT EXISTS transaction_details VARCHAR(40) NULL;
