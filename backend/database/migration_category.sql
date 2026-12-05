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
