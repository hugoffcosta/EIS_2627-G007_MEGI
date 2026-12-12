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
ALTER TABLE product ADD COLUMN IF NOT EXISTS category_id INT NULL AFTER client_id;

-- Category conversion only applies to databases that still have the legacy text column.
DROP PROCEDURE IF EXISTS migrate_product_categories;
DELIMITER //
CREATE PROCEDURE migrate_product_categories()
BEGIN
 IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product' AND COLUMN_NAME='category') THEN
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


 END IF;
 UPDATE product SET category_id=7 WHERE category_id IS NULL;
 ALTER TABLE product MODIFY category_id INT NOT NULL;
 IF NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product' AND COLUMN_NAME='category_id' AND REFERENCED_TABLE_NAME='category') THEN
  ALTER TABLE product ADD CONSTRAINT fk_product_category FOREIGN KEY (category_id) REFERENCES category(category_id) ON DELETE RESTRICT;
 END IF;
 IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product' AND COLUMN_NAME='category') THEN
  ALTER TABLE product DROP COLUMN category;
 END IF;
END//
DELIMITER ;
CALL migrate_product_categories();
DROP PROCEDURE migrate_product_categories;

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
-- Conteudo completo num LONGBLOB. Configurar mysqld max_allowed_packet=16M.
-- Para migrar documentos existentes: executar apenas a seccao
-- MIGRACAO OPCIONAL no final de trustport_db.sql.
CREATE TABLE IF NOT EXISTS vehicle_document (
    document_id INT AUTO_INCREMENT PRIMARY KEY,
    vehicle_id INT NOT NULL,
    document_kind ENUM('registration','inspection','insurance') NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    content LONGBLOB NOT NULL,
    sha256 CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY vehicle_document_kind (vehicle_id, document_kind),
    FOREIGN KEY (vehicle_id) REFERENCES vehicle(vehicle_id) ON DELETE CASCADE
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
-- e-POD persisted atomically with order completion; monthly payouts use submitted_at.
ALTER TABLE proof_of_delivery
    ADD COLUMN IF NOT EXISTS photo_content LONGBLOB NULL,
    ADD COLUMN IF NOT EXISTS photo_mime VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS signature_content LONGBLOB NULL,
    ADD COLUMN IF NOT EXISTS signature_mime VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS pickup_point_name VARCHAR(160) NULL,
    ADD COLUMN IF NOT EXISTS pickup_point_reason VARCHAR(1000) NULL;

-- 16. Persistent staff archives and processed courier payouts (safe on existing data).
ALTER TABLE user ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL, ADD COLUMN IF NOT EXISTS closure_reason VARCHAR(1000) NULL;
ALTER TABLE company ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL, ADD COLUMN IF NOT EXISTS closure_reason VARCHAR(1000) NULL, ADD COLUMN IF NOT EXISTS rejected_at DATETIME NULL, ADD COLUMN IF NOT EXISTS rejection_reason VARCHAR(1000) NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS rejected_at DATETIME NULL, ADD COLUMN IF NOT EXISTS rejection_reason VARCHAR(1000) NULL;
ALTER TABLE vehicle ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL, ADD COLUMN IF NOT EXISTS removal_reason VARCHAR(1000) NULL, ADD COLUMN IF NOT EXISTS rejected_at DATETIME NULL, ADD COLUMN IF NOT EXISTS rejection_reason VARCHAR(1000) NULL;
CREATE TABLE IF NOT EXISTS courier_payout (
 payout_id INT AUTO_INCREMENT PRIMARY KEY, courier_id INT NOT NULL, courier_name VARCHAR(100) NOT NULL,
 period CHAR(7) NOT NULL, gross_cents BIGINT NOT NULL, fee_cents BIGINT NOT NULL, net_cents BIGINT NOT NULL,
 processed_by INT NOT NULL, processed_at DATETIME NOT NULL, INDEX courier_period(courier_id,period)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS courier_payout_order (
 payout_id INT NOT NULL, order_id INT NOT NULL, submitted_at DATETIME NOT NULL,
 service_type VARCHAR(30) NOT NULL, gross_cents BIGINT NOT NULL, fee_cents BIGINT NOT NULL, net_cents BIGINT NOT NULL,
 PRIMARY KEY(payout_id,order_id), UNIQUE KEY one_payout_per_order(order_id),
 FOREIGN KEY(payout_id) REFERENCES courier_payout(payout_id) ON DELETE CASCADE
) ENGINE=InnoDB;
-- Snapshot identifiers have no FK to live accounts/orders: financial history survives deletion.
CREATE TABLE IF NOT EXISTS archived_account (
 archive_id INT AUTO_INCREMENT PRIMARY KEY, account_id INT NOT NULL, role VARCHAR(20) NOT NULL,
 code VARCHAR(80) NOT NULL, name VARCHAR(150) NOT NULL, email VARCHAR(100), phone VARCHAR(20), nif VARCHAR(20), address VARCHAR(255),
 archived_at DATETIME NOT NULL, reason VARCHAR(1000), UNIQUE KEY one_account_snapshot(role,account_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS archived_vehicle (
 archive_id INT AUTO_INCREMENT PRIMARY KEY, vehicle_id INT NOT NULL UNIQUE,
 license_plate VARCHAR(20), brand VARCHAR(100), model VARCHAR(100), type_name VARCHAR(100),
 owner_name VARCHAR(500), owner_code VARCHAR(500), archived_at DATETIME NOT NULL, reason VARCHAR(1000),
 approval_status VARCHAR(30), operational_status VARCHAR(30)
) ENGINE=InnoDB;
DELIMITER //
CREATE OR REPLACE TRIGGER archive_user_before_delete BEFORE DELETE ON user FOR EACH ROW
BEGIN
 IF OLD.role IN ('courier','client') THEN
  INSERT INTO archived_account(account_id,role,code,name,email,phone,nif,address,archived_at,reason)
  VALUES(OLD.user_id,OLD.role,IF(OLD.role='courier',CONCAT('COU-',COALESCE((SELECT courier_id FROM courier_profile WHERE user_id=OLD.user_id),OLD.user_id)),CONCAT('CLI-',COALESCE((SELECT client_id FROM client_profile WHERE user_id=OLD.user_id),OLD.user_id))),OLD.name,OLD.email,OLD.phone,OLD.nif,
   IF(OLD.role='courier',(SELECT address FROM courier_profile WHERE user_id=OLD.user_id),(SELECT address FROM client_profile WHERE user_id=OLD.user_id)),COALESCE(OLD.closed_at,NOW()),COALESCE(OLD.closure_reason,'Account deleted'))
  ON DUPLICATE KEY UPDATE account_id=VALUES(account_id);
 END IF;
END//
CREATE OR REPLACE TRIGGER archive_company_before_delete BEFORE DELETE ON company FOR EACH ROW
BEGIN
 INSERT INTO archived_account(account_id,role,code,name,email,phone,nif,address,archived_at,reason)
 VALUES(OLD.company_id,'company',COALESCE(OLD.company_code,CONCAT('COMP-',OLD.company_id)),OLD.company_name,OLD.email,OLD.phone,OLD.nif_company,OLD.address,COALESCE(OLD.closed_at,NOW()),COALESCE(OLD.closure_reason,'Account deleted'))
 ON DUPLICATE KEY UPDATE account_id=VALUES(account_id);
END//
CREATE OR REPLACE TRIGGER archive_vehicle_before_delete BEFORE DELETE ON vehicle FOR EACH ROW
BEGIN
 INSERT INTO archived_vehicle(vehicle_id,license_plate,brand,model,type_name,owner_name,owner_code,archived_at,reason,approval_status,operational_status)
 VALUES(OLD.vehicle_id,OLD.license_plate,OLD.brand,OLD.model,OLD.type_name,
  IF(OLD.company_id IS NOT NULL,(SELECT company_name FROM company WHERE company_id=OLD.company_id),(SELECT GROUP_CONCAT(DISTINCT u.name SEPARATOR ', ') FROM courier_vehicle cv JOIN courier_profile cp ON cp.courier_id=cv.courier_id JOIN user u ON u.user_id=cp.user_id WHERE cv.vehicle_id=OLD.vehicle_id)),
  IF(OLD.company_id IS NOT NULL,CONCAT('COMP-',OLD.company_id),(SELECT GROUP_CONCAT(DISTINCT CONCAT('COU-',courier_id) SEPARATOR ', ') FROM courier_vehicle WHERE vehicle_id=OLD.vehicle_id)),
  COALESCE(OLD.deleted_at,NOW()),COALESCE(OLD.removal_reason,'Vehicle deleted'),OLD.approval_status,OLD.operational_status)
 ON DUPLICATE KEY UPDATE vehicle_id=VALUES(vehicle_id);
END//
CREATE OR REPLACE TRIGGER courier_rejection_timestamp BEFORE UPDATE ON courier_profile FOR EACH ROW
BEGIN
 IF NEW.approval_status='rejected' AND OLD.approval_status<>'rejected' THEN SET NEW.rejected_at=COALESCE(NEW.rejected_at,NOW()); END IF;
END//
CREATE OR REPLACE TRIGGER company_archive_timestamp BEFORE UPDATE ON company FOR EACH ROW
BEGIN
 IF NEW.approval_status='rejected' AND OLD.approval_status<>'rejected' THEN SET NEW.rejected_at=COALESCE(NEW.rejected_at,NOW()); END IF;
END//
CREATE OR REPLACE TRIGGER vehicle_archive_timestamp BEFORE UPDATE ON vehicle FOR EACH ROW
BEGIN
 IF NEW.approval_status='rejected' AND OLD.approval_status<>'rejected' THEN SET NEW.rejected_at=COALESCE(NEW.rejected_at,NOW()); END IF;
 IF NEW.deleted_at IS NOT NULL THEN SET NEW.operational_status='inactive'; END IF;
END//
DELIMITER ;

-- 17. Permanent inbound cashbook: receipt history survives account/order deletion.
CREATE TABLE IF NOT EXISTS client_payment_archive (
 payment_id INT PRIMARY KEY, order_id INT NOT NULL, client_id INT NOT NULL, client_name VARCHAR(150) NOT NULL,
 client_company VARCHAR(150) NULL, payment_method VARCHAR(30) NOT NULL, payment_status VARCHAR(30) NOT NULL,
 service_type VARCHAR(30) NOT NULL, transaction_reference VARCHAR(100), transaction_details VARCHAR(40), paid_at DATETIME NULL,
 amount_cents BIGINT NOT NULL, courier_amount DECIMAL(12,2) NULL, comission_amount DECIMAL(12,2) NULL
) ENGINE=InnoDB;
DELIMITER //
CREATE OR REPLACE TRIGGER archive_client_payment_insert AFTER INSERT ON payment FOR EACH ROW
BEGIN
 IF NEW.payment_status='approved' THEN
  INSERT INTO client_payment_archive SELECT NEW.payment_id,o.order_id,o.client_id,u.name,cp.company_name,NEW.payment_method,NEW.payment_status,o.service_type,NEW.transaction_reference,NEW.transaction_details,NEW.paid_at,ROUND(COALESCE(NEW.courier_amount+NEW.comission_amount,IF(NEW.payment_type='rto',o.rto_fee,o.price))*100),NEW.courier_amount,NEW.comission_amount FROM orders o JOIN client_profile cp ON cp.client_id=o.client_id JOIN user u ON u.user_id=cp.user_id WHERE o.order_id=NEW.order_id;
 END IF;
END//
CREATE OR REPLACE TRIGGER archive_client_payment_update AFTER UPDATE ON payment FOR EACH ROW
BEGIN
 IF NEW.payment_status='approved' OR EXISTS(SELECT 1 FROM client_payment_archive WHERE payment_id=NEW.payment_id) THEN
  INSERT INTO client_payment_archive SELECT NEW.payment_id,o.order_id,o.client_id,u.name,cp.company_name,NEW.payment_method,NEW.payment_status,o.service_type,NEW.transaction_reference,NEW.transaction_details,NEW.paid_at,ROUND(COALESCE(NEW.courier_amount+NEW.comission_amount,IF(NEW.payment_type='rto',o.rto_fee,o.price))*100),NEW.courier_amount,NEW.comission_amount FROM orders o JOIN client_profile cp ON cp.client_id=o.client_id JOIN user u ON u.user_id=cp.user_id WHERE o.order_id=NEW.order_id
  ON DUPLICATE KEY UPDATE payment_method=NEW.payment_method,payment_status=NEW.payment_status,transaction_reference=NEW.transaction_reference,transaction_details=NEW.transaction_details,paid_at=COALESCE(NEW.paid_at,paid_at),amount_cents=ROUND(COALESCE(NEW.courier_amount+NEW.comission_amount,amount_cents/100)*100),courier_amount=NEW.courier_amount,comission_amount=NEW.comission_amount;
 END IF;
END//
DELIMITER ;
INSERT IGNORE INTO client_payment_archive SELECT p.payment_id,o.order_id,o.client_id,u.name,cp.company_name,p.payment_method,p.payment_status,o.service_type,p.transaction_reference,p.transaction_details,p.paid_at,ROUND(COALESCE(p.courier_amount+p.comission_amount,IF(p.payment_type='rto',o.rto_fee,o.price))*100),p.courier_amount,p.comission_amount FROM payment p JOIN orders o ON o.order_id=p.order_id JOIN client_profile cp ON cp.client_id=o.client_id JOIN user u ON u.user_id=cp.user_id WHERE p.payment_status='approved';


-- Courier status catalogue: shared by courier controls, validation and staff tracking.
CREATE TABLE IF NOT EXISTS order_status_option (
    code VARCHAR(30) PRIMARY KEY,
    label VARCHAR(60) NOT NULL,
    lifecycle_status VARCHAR(30) NOT NULL,
    sort_order INT NOT NULL,
    is_terminal TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB;
INSERT IGNORE INTO order_status_option (code,label,lifecycle_status,sort_order,is_terminal) VALUES
('initiated','Initiated','assigned',0,0),
('picked_up','Picked up','in_transit',1,0),
('in_transit','In transit','in_transit',2,0),
('delivery_day','Delivery day','in_transit',3,0),
('completed','Completed','delivered',4,1),
('cancelled','Cancelled','cancelled',5,1);
-- Restore the explicit courier phase for legacy assignments without overwriting existing phases.
UPDATE orders SET courier_phase=CASE order_status
 WHEN 'assigned' THEN 'initiated' WHEN 'in_transit' THEN 'in_transit'
 WHEN 'delivered' THEN 'completed' END
WHERE courier_phase IS NULL AND order_status IN ('assigned','in_transit','delivered');

-- Persistent personal profile fields for every account type.
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
ALTER TABLE client_profile ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
-- Client profiles do not collect bank account details.
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS address VARCHAR(255) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS postal_code VARCHAR(10) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS address VARCHAR(255) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS postal_code VARCHAR(10) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS iban VARCHAR(34) NULL;
ALTER TABLE company ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
ALTER TABLE company ADD COLUMN IF NOT EXISTS iban VARCHAR(34) NULL;
ALTER TABLE company ADD COLUMN IF NOT EXISTS postal_code VARCHAR(10) NULL;
ALTER TABLE company ADD COLUMN IF NOT EXISTS manager_name VARCHAR(100) NULL;

ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS photo_content MEDIUMBLOB NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS photo_mime VARCHAR(100) NULL;

-- Company removal lifecycle; relationships and delivery history are retained.
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS removed_at DATETIME NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS removal_reason VARCHAR(1000) NULL;

-- Account state mirrors courier approval, independently of the immutable user role.
ALTER TABLE user ADD COLUMN IF NOT EXISTS account_status ENUM('pending','active','inactive','rejected') NOT NULL DEFAULT 'active';
UPDATE user u LEFT JOIN courier_profile cp ON cp.user_id=u.user_id
SET u.account_status=CASE WHEN u.closed_at IS NOT NULL THEN 'inactive'
 WHEN u.role='courier' AND cp.approval_status='pending' THEN 'pending'
 WHEN u.role='courier' AND cp.approval_status='rejected' THEN 'rejected' ELSE 'active' END;
DELIMITER //
CREATE OR REPLACE TRIGGER courier_account_state_insert AFTER INSERT ON courier_profile FOR EACH ROW
BEGIN
 UPDATE user SET account_status=CASE WHEN closed_at IS NOT NULL OR NEW.removed_at IS NOT NULL THEN 'inactive' WHEN NEW.approval_status='approved' THEN 'active' ELSE NEW.approval_status END WHERE user_id=NEW.user_id;
END//
CREATE OR REPLACE TRIGGER courier_account_state_update AFTER UPDATE ON courier_profile FOR EACH ROW
BEGIN
 UPDATE user SET account_status=CASE WHEN closed_at IS NOT NULL OR NEW.removed_at IS NOT NULL THEN 'inactive' WHEN NEW.approval_status='approved' THEN 'active' ELSE NEW.approval_status END WHERE user_id=NEW.user_id;
END//
CREATE OR REPLACE TRIGGER user_account_state_before_update BEFORE UPDATE ON user FOR EACH ROW
BEGIN
 IF NEW.closed_at IS NOT NULL THEN SET NEW.account_status='inactive'; END IF;
END//
DELIMITER ;

-- Complete courier validation documents: one binary value per document, no disk uploads.
CREATE TABLE IF NOT EXISTS courier_document (
 document_id INT AUTO_INCREMENT PRIMARY KEY,
 courier_id INT NOT NULL,
 document_kind ENUM('profile_photo','iban_proof_doc','identity_doc','driving_license_doc','criminal_record_doc','company_certificate_doc') NOT NULL,
 file_name VARCHAR(255) NOT NULL,
 mime_type VARCHAR(100) NOT NULL,
 file_size INT UNSIGNED NOT NULL,
 sha256 CHAR(64) NOT NULL,
 content LONGBLOB NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(courier_id,document_kind),
 FOREIGN KEY(courier_id) REFERENCES courier_profile(courier_id)
) ENGINE=InnoDB;

-- Staff blocking is distinct from approval/rejection and account closure.
ALTER TABLE user MODIFY account_status ENUM('pending','active','inactive','rejected','blocked') NOT NULL DEFAULT 'active', ADD COLUMN IF NOT EXISTS blocked_at DATETIME NULL, ADD COLUMN IF NOT EXISTS block_reason VARCHAR(1000) NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS account_status ENUM('pending','active','inactive','rejected','blocked') NOT NULL DEFAULT 'active', ADD COLUMN IF NOT EXISTS blocked_at DATETIME NULL, ADD COLUMN IF NOT EXISTS block_reason VARCHAR(1000) NULL;
ALTER TABLE company ADD COLUMN IF NOT EXISTS account_status ENUM('active','blocked') NOT NULL DEFAULT 'active', ADD COLUMN IF NOT EXISTS blocked_at DATETIME NULL, ADD COLUMN IF NOT EXISTS block_reason VARCHAR(1000) NULL;
ALTER TABLE vehicle MODIFY operational_status ENUM('available','in_use','maintenance','inactive','blocked') NOT NULL DEFAULT 'available', ADD COLUMN IF NOT EXISTS blocked_at DATETIME NULL, ADD COLUMN IF NOT EXISTS block_reason VARCHAR(1000) NULL;
UPDATE courier_profile SET account_status=CASE WHEN removed_at IS NOT NULL THEN 'inactive' WHEN approval_status='approved' THEN 'active' ELSE approval_status END;
DELIMITER //
CREATE OR REPLACE TRIGGER courier_account_state_insert AFTER INSERT ON courier_profile FOR EACH ROW
BEGIN
 UPDATE user SET account_status=CASE WHEN closed_at IS NOT NULL OR NEW.removed_at IS NOT NULL THEN 'inactive' WHEN NEW.blocked_at IS NOT NULL OR blocked_at IS NOT NULL THEN 'blocked' WHEN NEW.approval_status='approved' THEN 'active' ELSE NEW.approval_status END, blocked_at=COALESCE(NEW.blocked_at,blocked_at),block_reason=COALESCE(NEW.block_reason,block_reason) WHERE user_id=NEW.user_id;
END//
CREATE OR REPLACE TRIGGER courier_account_state_update AFTER UPDATE ON courier_profile FOR EACH ROW
BEGIN
 UPDATE user SET account_status=CASE WHEN closed_at IS NOT NULL OR NEW.removed_at IS NOT NULL THEN 'inactive' WHEN NEW.blocked_at IS NOT NULL OR blocked_at IS NOT NULL THEN 'blocked' WHEN NEW.approval_status='approved' THEN 'active' ELSE NEW.approval_status END, blocked_at=COALESCE(NEW.blocked_at,blocked_at),block_reason=COALESCE(NEW.block_reason,block_reason) WHERE user_id=NEW.user_id;
END//
CREATE OR REPLACE TRIGGER courier_profile_state_insert BEFORE INSERT ON courier_profile FOR EACH ROW
BEGIN
 SET NEW.account_status=CASE WHEN NEW.removed_at IS NOT NULL THEN 'inactive' WHEN NEW.blocked_at IS NOT NULL THEN 'blocked' WHEN NEW.approval_status='approved' THEN 'active' ELSE NEW.approval_status END;
END//
CREATE OR REPLACE TRIGGER courier_profile_state_update BEFORE UPDATE ON courier_profile FOR EACH ROW
BEGIN
 SET NEW.account_status=CASE WHEN NEW.removed_at IS NOT NULL THEN 'inactive' WHEN NEW.blocked_at IS NOT NULL THEN 'blocked' WHEN NEW.approval_status='approved' THEN 'active' ELSE NEW.approval_status END;
END//
CREATE OR REPLACE TRIGGER user_account_state_before_update BEFORE UPDATE ON user FOR EACH ROW
BEGIN
 IF NEW.closed_at IS NOT NULL THEN SET NEW.account_status='inactive'; ELSEIF NEW.blocked_at IS NOT NULL THEN SET NEW.account_status='blocked'; END IF;
END//
DELIMITER ;

-- Account closure keeps all history and relationships intact.
ALTER TABLE client_profile ADD COLUMN IF NOT EXISTS account_status ENUM('active','inactive') NOT NULL DEFAULT 'active', ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL, ADD COLUMN IF NOT EXISTS closure_reason VARCHAR(1000) NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL, ADD COLUMN IF NOT EXISTS closure_reason VARCHAR(1000) NULL;
ALTER TABLE company MODIFY account_status ENUM('active','blocked','inactive') NOT NULL DEFAULT 'active';

-- Public homepage questions received by the staff Helpdesk.
CREATE TABLE IF NOT EXISTS menu_question (
    question_id INT AUTO_INCREMENT PRIMARY KEY,
    sender_name VARCHAR(120) NOT NULL,
    sender_email VARCHAR(254) NOT NULL,
    message TEXT NOT NULL,
    tag VARCHAR(40) NOT NULL DEFAULT 'Menu question',
    status ENUM('pending','resolved') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Persist staff answers to homepage questions.
ALTER TABLE menu_question MODIFY status ENUM('pending','resolved','answered') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS reply TEXT NULL,
    ADD COLUMN IF NOT EXISTS answered_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS answered_by INT NULL;

-- SOS location entered by the courier.
ALTER TABLE sos_incident ADD COLUMN IF NOT EXISTS incident_address VARCHAR(500) NULL;

-- Staff decisions for resolved SOS incidents.
ALTER TABLE sos_incident ADD COLUMN IF NOT EXISTS resolution_action ENUM('return_to_pending','continue_delivery') NULL;

-- Courier delivery outlook and durable client notification state.
ALTER TABLE sos_incident ADD COLUMN IF NOT EXISTS delivery_outlook ENUM('can_complete','can_complete_delayed','cannot_complete') NULL;
ALTER TABLE notification_center ADD COLUMN IF NOT EXISTS read_at DATETIME NULL, ADD COLUMN IF NOT EXISTS dismissed_at DATETIME NULL;

-- Careers applications and full CV storage for administrator review.
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS address VARCHAR(255) NULL,
 ADD COLUMN IF NOT EXISTS department VARCHAR(120) NULL,
 ADD COLUMN IF NOT EXISTS experience TEXT NULL,
 ADD COLUMN IF NOT EXISTS notes TEXT NULL,
 ADD COLUMN IF NOT EXISTS application_source VARCHAR(40) NULL,
 ADD COLUMN IF NOT EXISTS rejected_at DATETIME NULL,
 ADD COLUMN IF NOT EXISTS rejection_reason VARCHAR(1000) NULL;
CREATE TABLE IF NOT EXISTS staff_document (
 document_id INT AUTO_INCREMENT PRIMARY KEY, staff_id INT NOT NULL,
 file_name VARCHAR(255) NOT NULL,mime_type VARCHAR(100) NOT NULL,file_size INT NOT NULL,
 sha256 CHAR(64) NOT NULL,content LONGBLOB NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(staff_id) REFERENCES staff_profile(staff_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
UPDATE user u JOIN staff_profile sp ON sp.user_id=u.user_id SET u.account_status=CASE sp.approval_status WHEN 'approved' THEN 'active' WHEN 'rejected' THEN 'rejected' ELSE 'pending' END WHERE u.role='staff' AND u.closed_at IS NULL AND u.blocked_at IS NULL;

-- Audit the demonstrative credentials email after administrator approval.
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS credentials_email_simulated_at DATETIME NULL;

-- Administrator dashboard: monthly salaries and recorded operating expenses.
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS monthly_salary DECIMAL(12,2) NOT NULL DEFAULT 0.00;
CREATE TABLE IF NOT EXISTS operating_cost (
 cost_id INT AUTO_INCREMENT PRIMARY KEY,cost_date DATE NOT NULL,
 amount DECIMAL(12,2) NOT NULL,description VARCHAR(255) NOT NULL,
 admin_id INT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(admin_id) REFERENCES admin_profile(admin_id) ON DELETE SET NULL,
 INDEX(cost_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Combined pickup/delivery route optimization (persistent stop order and road geometry).
ALTER TABLE route MODIFY COLUMN distance_km DECIMAL(10,3) NULL;
ALTER TABLE route ADD COLUMN IF NOT EXISTS optimization_json LONGTEXT NULL;
ALTER TABLE route ADD COLUMN IF NOT EXISTS optimization_signature CHAR(64) NULL;
ALTER TABLE route ADD COLUMN IF NOT EXISTS optimized_at DATETIME NULL;
ALTER TABLE route_order ADD COLUMN IF NOT EXISTS pickup_order INT NULL;
ALTER TABLE route_order ADD COLUMN IF NOT EXISTS delivery_order INT NULL;

-- Configurable priority courier acceptance window (minutes).
ALTER TABLE pricing_settings ADD COLUMN IF NOT EXISTS priority_offer_timeout_minutes INT NOT NULL DEFAULT 5;
UPDATE pricing_settings SET priority_offer_timeout_minutes = 5 WHERE priority_offer_timeout_minutes IS NULL OR priority_offer_timeout_minutes < 1;

-- Required by staff login and mandatory initial password replacement.
ALTER TABLE user ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;

-- Staff/Admin profile images are stored only as binary data in user.
ALTER TABLE user ADD COLUMN IF NOT EXISTS profile_photo MEDIUMBLOB NULL;
ALTER TABLE user ADD COLUMN IF NOT EXISTS profile_photo_mime VARCHAR(100) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS address VARCHAR(255) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS postal_code VARCHAR(10) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS iban VARCHAR(34) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS address VARCHAR(255) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS postal_code VARCHAR(10) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS city VARCHAR(100) NULL;
ALTER TABLE admin_profile ADD COLUMN IF NOT EXISTS iban VARCHAR(34) NULL;

-- BEGIN STAFF DIRECTORY SCHEMA
-- Staff employment information used by the Admin directory and organization chart.
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS job_title VARCHAR(150) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS nss VARCHAR(11) NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS contract_type ENUM('sem_termo','a_termo_certo','prestacao_servicos') NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS annual_leave_days INT NOT NULL DEFAULT 22;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS leave_days_taken INT NOT NULL DEFAULT 0;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS leave_periods TEXT NULL;
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS is_department_lead TINYINT(1) NOT NULL DEFAULT 0;
-- END STAFF DIRECTORY SCHEMA

-- A contract type is a single choice, never free text or a multi-value SET.
UPDATE staff_profile SET contract_type=CASE contract_type WHEN 'Permanent (Open-Ended)' THEN 'sem_termo' WHEN 'Fixed-Term' THEN 'a_termo_certo' WHEN 'Service Agreement' THEN 'prestacao_servicos' WHEN '' THEN NULL ELSE contract_type END;
ALTER TABLE staff_profile MODIFY COLUMN contract_type ENUM('sem_termo','a_termo_certo','prestacao_servicos') NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS internal_message (
    message_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sender_user_id INT NOT NULL,
    recipient_user_id INT NOT NULL,
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    INDEX idx_message_pair (sender_user_id,recipient_user_id,message_id),
    INDEX idx_message_unread (recipient_user_id,read_at,sender_user_id),
    FOREIGN KEY (sender_user_id) REFERENCES user(user_id),
    FOREIGN KEY (recipient_user_id) REFERENCES user(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Institutional issuer used by dynamically generated customer invoices.
CREATE TABLE IF NOT EXISTS invoice_issuer (
 issuer_id TINYINT UNSIGNED PRIMARY KEY,
 legal_name VARCHAR(150) NOT NULL,
 address VARCHAR(255) NULL,
 nif VARCHAR(20) NULL,
 support_email VARCHAR(150) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO invoice_issuer (issuer_id,legal_name,address,nif,support_email)
VALUES (1,'TrustPort Logistics','Faculty of Engineering of UPorto','901901901','geral@trustport.pt');

-- Persistent customer reviews: one review per order (existing UNIQUE order_id).
ALTER TABLE review ADD COLUMN IF NOT EXISTS courier_id INT NULL;
ALTER TABLE review ADD COLUMN IF NOT EXISTS client_id INT NULL;
ALTER TABLE review ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL;
CREATE INDEX IF NOT EXISTS idx_review_courier ON review(courier_id);
UPDATE review rev JOIN orders o ON o.order_id=rev.order_id
LEFT JOIN route r ON r.route_id=(SELECT MAX(ro.route_id) FROM route_order ro JOIN route done ON done.route_id=ro.route_id WHERE ro.order_id=o.order_id AND done.route_status<>'cancelled')
SET rev.client_id=COALESCE(rev.client_id,o.client_id),rev.courier_id=COALESCE(rev.courier_id,r.courier_id)
WHERE rev.client_id IS NULL OR rev.courier_id IS NULL;

-- Real dispatch location; optional base coordinates remain unset until provided.
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS current_lat DECIMAL(9,6) NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS current_long DECIMAL(9,6) NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS location_updated_at DATETIME NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS base_lat DECIMAL(9,6) NULL;
ALTER TABLE courier_profile ADD COLUMN IF NOT EXISTS base_long DECIMAL(9,6) NULL;

-- Preserve the original applicant contact when approval issues a corporate login.
ALTER TABLE staff_profile ADD COLUMN IF NOT EXISTS personal_email VARCHAR(255) NULL;
UPDATE staff_profile sp JOIN user u ON u.user_id=sp.user_id
SET sp.personal_email=u.email
WHERE sp.personal_email IS NULL AND u.email NOT LIKE '%@trustport.pt';

-- Staff may change provisional credentials voluntarily through My Profile.
UPDATE user SET must_change_password=0 WHERE role='staff';

-- Remove obsolete client bank account details; other profiles retain their IBAN.
ALTER TABLE client_profile DROP COLUMN IF EXISTS iban;

-- Live percentage tolerance for each new courier weighing (historical tariffs are unchanged).
ALTER TABLE pricing_settings ADD COLUMN IF NOT EXISTS weight_margin_percent DECIMAL(5,2) NOT NULL DEFAULT 5.00;
