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
