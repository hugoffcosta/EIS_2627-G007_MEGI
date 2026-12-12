-- =====================================================================
-- Trustport - Courier Management System (CMS)
-- EIS 2026/27 - Grupo 7 (MEGI) - Sprint 2
-- Script físico da base de dados (MySQL / MariaDB - XAMPP)
-- Baseado no DiagramaER_SIE_Group7
-- Versão 2 (23/11/2026): acrescenta o que o enunciado do Sprint 2 pede
--   - pricing_settings (preços definidos pelo admin)
--   - dispatch_offer (WP3 - propostas com 60 s)
--   - capacidade em vehicle_type (WP2)
--   - distância, re-pesagem/RTO (WP4) e código de entrega (WP5) em orders
--   - payment_type em payment (pagamento da encomenda ou do RTO)
--   - is_available em courier_profile (WP3)
-- Versão 3 (23/11/2026):
--   - client_type (individual/business) e company_name em client_profile
-- Versão 4 (23/11/2026): registo de estafeta e empresa
--   - company_code em company (ID que a empresa partilha com os estafetas)
--   - documentos do estafeta em courier_profile (foto, IBAN, CC, carta, registo criminal, certificado da empresa)
--   - registration_doc em vehicle e 'gas' no fuel_type
-- Versão 5 (05/12/2026): feedback do Sprint 1
--   - tabela category: as categorias de produto passam a estar na base de dados
--     (product.category_id com chave estrangeira, em vez de texto livre)
--
-- Como usar: phpMyAdmin -> separador "Importar" -> escolher este ficheiro -> "Executar"
-- Password de todos os utilizadores de teste: password123
-- =====================================================================

DROP DATABASE IF EXISTS trustport;
CREATE DATABASE trustport CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE trustport;

-- ---------------------------------------------------------------------
-- 1. UTILIZADORES E PERFIS
-- ---------------------------------------------------------------------

CREATE TABLE user (
    user_id        INT AUTO_INCREMENT PRIMARY KEY,
    username       VARCHAR(50)  NOT NULL UNIQUE,
    email          VARCHAR(100) NOT NULL UNIQUE,
    password_hash  VARCHAR(255) NOT NULL,
    name           VARCHAR(100) NOT NULL,
    phone          VARCHAR(20),
    nif            CHAR(9)      UNIQUE,
    role           ENUM('admin','staff','courier','client') NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE admin_profile (
    admin_id  INT AUTO_INCREMENT PRIMARY KEY,
    user_id   INT NOT NULL UNIQUE,
    FOREIGN KEY (user_id) REFERENCES user(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- O admin aprova o staff
CREATE TABLE staff_profile (
    staff_id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL UNIQUE,
    admin_id         INT NULL,
    birth_date       DATE,
    cc_number        VARCHAR(20),
    approval_status  ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    approved_at      DATETIME NULL,
    iban             VARCHAR(34),
    FOREIGN KEY (user_id)  REFERENCES user(user_id) ON DELETE CASCADE,
    FOREIGN KEY (admin_id) REFERENCES admin_profile(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE client_profile (
    client_id    INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL UNIQUE,
    client_type  ENUM('individual','business') NOT NULL DEFAULT 'individual',
    company_name VARCHAR(150) NULL,               -- obrigatório quando client_type = 'business'
    address      VARCHAR(255),
    postal_code  VARCHAR(10),
    FOREIGN KEY (user_id) REFERENCES user(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- A empresa tem login próprio; o staff aprova a empresa
CREATE TABLE company (
    company_id       INT AUTO_INCREMENT PRIMARY KEY,
    company_code     VARCHAR(20) NULL UNIQUE,         -- ex.: COMP-2026-AB12CD34, partilhado com os estafetas
    staff_id         INT NULL,
    company_name     VARCHAR(150) NOT NULL,
    email            VARCHAR(100) NOT NULL UNIQUE,
    phone            VARCHAR(20),
    password_hash    VARCHAR(255) NOT NULL,
    nif_company      CHAR(9) NOT NULL UNIQUE,
    address          VARCHAR(255),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approval_status  ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    approved_at      DATETIME NULL,
    FOREIGN KEY (staff_id) REFERENCES staff_profile(staff_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- O estafeta pode pertencer a uma empresa (ou ser independente: company_id NULL); o staff aprova-o
CREATE TABLE courier_profile (
    courier_id       INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL UNIQUE,
    company_id       INT NULL,
    staff_id         INT NULL,
    birth_date       DATE,
    cc_number        VARCHAR(20),
    license_number   VARCHAR(30),
    address          VARCHAR(255),
    postal_code      VARCHAR(10),
    approval_status  ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    approved_at      DATETIME NULL,
    iban             VARCHAR(34),
    is_available     BOOLEAN NOT NULL DEFAULT TRUE,   -- WP3: só recebe propostas se estiver disponível
    -- Documentos enviados no registo (caminho do ficheiro em backend/uploads)
    profile_photo            VARCHAR(255) NULL,
    iban_proof_doc           VARCHAR(255) NULL,
    identity_doc             VARCHAR(255) NULL,
    driving_license_doc      VARCHAR(255) NULL,
    criminal_record_doc      VARCHAR(255) NULL,
    company_certificate_doc  VARCHAR(255) NULL,
    FOREIGN KEY (user_id)    REFERENCES user(user_id) ON DELETE CASCADE,
    FOREIGN KEY (company_id) REFERENCES company(company_id) ON DELETE SET NULL,
    FOREIGN KEY (staff_id)   REFERENCES staff_profile(staff_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE work_preference (
    preference_id  INT AUTO_INCREMENT PRIMARY KEY,
    courier_id     INT NOT NULL,
    regime_type    ENUM('express','standard') NOT NULL,
    month          TINYINT NOT NULL CHECK (month BETWEEN 1 AND 12),
    year           SMALLINT NOT NULL,
    FOREIGN KEY (courier_id) REFERENCES courier_profile(courier_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2. VEÍCULOS
-- ---------------------------------------------------------------------

-- WP2: o enunciado diz que o limite de capacidade vem do tipo de veículo
CREATE TABLE vehicle_type (
    type_name               VARCHAR(30) PRIMARY KEY,
    vehicle_certification   VARCHAR(100),
    max_weight_kg           DECIMAL(8,2) NOT NULL,
    max_vol_m3              DECIMAL(6,2) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE vehicle (
    vehicle_id              INT AUTO_INCREMENT PRIMARY KEY,
    company_id              INT NULL,
    type_name               VARCHAR(30) NOT NULL,
    staff_id                INT NULL,
    license_plate           VARCHAR(10) NOT NULL UNIQUE,
    brand                   VARCHAR(50),
    color                   VARCHAR(30),
    year                    SMALLINT,
    model                   VARCHAR(50),
    fuel_type               ENUM('gasoline','diesel','electric','hybrid','gas','none'),
    max_weight_kg           DECIMAL(8,2),
    max_vol_m3              DECIMAL(6,2),
    insurance_expiry_date   DATE,
    inspection_expiry_date  DATE,
    insurance_expiry_doc    VARCHAR(255),
    inspection_expiry_doc   VARCHAR(255),
    registration_doc        VARCHAR(255),                -- certificado de matrícula
    approval_status         ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    approved_at             DATETIME NULL,
    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    operational_status      ENUM('available','in_use','maintenance','inactive') NOT NULL DEFAULT 'available',
    FOREIGN KEY (company_id) REFERENCES company(company_id) ON DELETE SET NULL,
    FOREIGN KEY (type_name)  REFERENCES vehicle_type(type_name) ON UPDATE CASCADE,
    FOREIGN KEY (staff_id)   REFERENCES staff_profile(staff_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Documentos dos veiculos guardados em SQL (incluindo o conteudo binario).
CREATE TABLE vehicle_document (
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

CREATE TABLE courier_vehicle (
    courier_id   INT NOT NULL,
    vehicle_id   INT NOT NULL,
    assigned_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_active    BOOLEAN NOT NULL DEFAULT TRUE,
    PRIMARY KEY (courier_id, vehicle_id),
    FOREIGN KEY (courier_id) REFERENCES courier_profile(courier_id) ON DELETE CASCADE,
    FOREIGN KEY (vehicle_id) REFERENCES vehicle(vehicle_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3. PRODUTOS E ENCOMENDAS
-- ("order" é palavra reservada em SQL, por isso a tabela chama-se "orders")
-- ---------------------------------------------------------------------

-- Categorias de produto: ficam na base de dados para se poderem acrescentar sem mudar o código.
-- is_active = 0 esconde a categoria nas novas encomendas sem estragar os produtos que já a usam.
CREATE TABLE category (
    category_id  INT AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(80)  NOT NULL UNIQUE,
    description  VARCHAR(255) NULL,
    is_active    BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE product (
    product_id   INT AUTO_INCREMENT PRIMARY KEY,
    client_id    INT NOT NULL,
    category_id  INT NOT NULL,
    description  VARCHAR(255),
    weight_kg    DECIMAL(8,2),
    volume_m3    DECIMAL(6,3),
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (client_id)   REFERENCES client_profile(client_id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES category(category_id)     ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE orders (
    order_id                INT AUTO_INCREMENT PRIMARY KEY,
    client_id               INT NOT NULL,
    origin_lat              DECIMAL(9,6) NOT NULL,
    pickup_address          VARCHAR(255) NULL,               -- morada de recolha
    dropoff_address         VARCHAR(255) NULL,               -- morada de entrega
    origin_long             DECIMAL(9,6) NOT NULL,
    dest_lat                DECIMAL(9,6) NOT NULL,
    dest_long               DECIMAL(9,6) NOT NULL,
    pickup_at               DATETIME NULL,                  -- data e hora de recolha pedidas pelo cliente
    requested_delivery_at   DATETIME NULL,                  -- Standard: nao entregar antes desta data (opcional)
    courier_phase           VARCHAR(30) NULL,
    status_updated_at       DATETIME NULL,
    expected_delivery_time  DATETIME,
    distance_km             DECIMAL(8,2),                    -- distância por estrada (OSRM)
    service_type            ENUM('standard','express','same_day') NOT NULL DEFAULT 'standard',
    price                   DECIMAL(10,2) NOT NULL,
    pricing_setting_id      INT NULL,
    platform_commission_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    order_status            ENUM('pending','paid','assigned','in_transit','delivered','failed','cancelled','rto','returned') NOT NULL DEFAULT 'pending',
    attempt                 TINYINT NOT NULL DEFAULT 0,
    -- WP4: re-pesagem e retorno à origem (RTO)
    actual_weight_kg        DECIMAL(8,2) NULL,               -- peso medido pelo estafeta na recolha
    rto_fee                 DECIMAL(10,2) NULL,              -- valor em falta que o cliente tem de pagar
    rto_reason              VARCHAR(255) NULL,               -- explicação mostrada ao cliente
    -- WP5: código de entrega (só obrigatório para equipas de 5)
    delivery_code           CHAR(6) NULL,
    code_validated_at       DATETIME NULL,
        notes                   VARCHAR(500) NULL,               -- observações do cliente
    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (client_id) REFERENCES client_profile(client_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE order_event (
    event_id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    courier_id INT NOT NULL,
    phase VARCHAR(30) NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    FOREIGN KEY (courier_id) REFERENCES courier_profile(courier_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE order_product (
    order_id    INT NOT NULL,
    product_id  INT NOT NULL,
    quantity    INT NOT NULL DEFAULT 1 CHECK (quantity > 0),
    PRIMARY KEY (order_id, product_id),
    FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES product(product_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE payment (
    payment_id             INT AUTO_INCREMENT PRIMARY KEY,
    order_id               INT NOT NULL,
    payment_type           ENUM('order','rto') NOT NULL DEFAULT 'order',   -- pagamento da encomenda ou do valor em falta (WP4)
    payment_method         ENUM('card','mbway','paypal','multibanco') NOT NULL,
    payment_status         ENUM('pending','approved','declined','refunded') NOT NULL DEFAULT 'pending',
    transaction_reference  VARCHAR(100) UNIQUE,
    transaction_details    VARCHAR(40) NULL, -- masked reference only; never card number or CVV
    paid_at                DATETIME NULL,
    courier_amount         DECIMAL(10,2),
    comission_amount       DECIMAL(10,2),
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE proof_of_delivery (
    pod_id        INT AUTO_INCREMENT PRIMARY KEY,
    order_id      INT NOT NULL UNIQUE,
    photo         VARCHAR(255),
    signature     VARCHAR(255),
    photo_content LONGBLOB NULL,
    photo_mime VARCHAR(100) NULL,
    signature_content LONGBLOB NULL,
    signature_mime VARCHAR(100) NULL,
    pickup_point_name VARCHAR(160) NULL,
    pickup_point_reason VARCHAR(1000) NULL,
    submitted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE review (
    review_id   INT AUTO_INCREMENT PRIMARY KEY,
    order_id    INT NOT NULL UNIQUE,
    score       TINYINT NOT NULL CHECK (score BETWEEN 1 AND 5),
    comment     TEXT,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 4. ROTAS
-- ---------------------------------------------------------------------

CREATE TABLE route (
    route_id      INT AUTO_INCREMENT PRIMARY KEY,
    courier_id    INT NOT NULL,
    route_status  ENUM('initiated','in_progress','completed','cancelled') NOT NULL DEFAULT 'initiated',
    accepted_at   DATETIME NULL,
    started_at    DATETIME NULL,
    completed_at  DATETIME NULL,
    distance_km   DECIMAL(8,2),
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (courier_id) REFERENCES courier_profile(courier_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE route_order (
    route_id          INT NOT NULL,
    order_id          INT NOT NULL,
    stop_sequence     INT NOT NULL,
    execution_status  ENUM('pending','delivered','failed') NOT NULL DEFAULT 'pending',
    delivered_at      DATETIME NULL,
    PRIMARY KEY (route_id, order_id),
    FOREIGN KEY (route_id) REFERENCES route(route_id) ON DELETE CASCADE,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE route_vehicle (
    route_id    INT NOT NULL,
    vehicle_id  INT NOT NULL,
    start_time  DATETIME NULL,
    end_time    DATETIME NULL,
    PRIMARY KEY (route_id, vehicle_id),
    FOREIGN KEY (route_id)   REFERENCES route(route_id) ON DELETE CASCADE,
    FOREIGN KEY (vehicle_id) REFERENCES vehicle(vehicle_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE sos_incident (
    incident_id           INT AUTO_INCREMENT PRIMARY KEY,
    route_id              INT NOT NULL,
    staff_id              INT NULL,
    incident_type         ENUM('accident','breakdown','theft','health','other') NOT NULL,
    incident_description  TEXT,
    incident_lat          DECIMAL(9,6),
    incident_long         DECIMAL(9,6),
    reported_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status                ENUM('open','in_progress','resolved') NOT NULL DEFAULT 'open',
    resolved_at           DATETIME NULL,
    FOREIGN KEY (route_id) REFERENCES route(route_id) ON DELETE CASCADE,
    FOREIGN KEY (staff_id) REFERENCES staff_profile(staff_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5. DESPACHO (WP3) E PREÇOS
-- ---------------------------------------------------------------------

-- WP3: proposta enviada ao estafeta mais próximo, com 60 segundos para responder
CREATE TABLE dispatch_offer (
    offer_id      INT AUTO_INCREMENT PRIMARY KEY,
    order_id      INT NOT NULL,
    courier_id    INT NOT NULL,
    distance_km   DECIMAL(8,2),                    -- distância do estafeta ao ponto de recolha
    offered_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at    DATETIME NOT NULL,               -- offered_at + 60 segundos
    response      ENUM('pending','accepted','declined','expired') NOT NULL DEFAULT 'pending',
    responded_at  DATETIME NULL,
    FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
    FOREIGN KEY (courier_id) REFERENCES courier_profile(courier_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Preços definidos pelo admin. A linha mais recente é a que está em vigor;
-- as anteriores ficam como histórico.
CREATE TABLE pricing_settings (
    setting_id  INT AUTO_INCREMENT PRIMARY KEY,
    admin_id    INT NULL,
    fee_base    DECIMAL(6,2) NOT NULL,    -- taxa fixa (€)
    rate_km     DECIMAL(6,2) NOT NULL,    -- EUR/km, equacao linear
    rate_kg     DECIMAL(6,2) NOT NULL,    -- EUR/kg taxavel, equacao linear
    express_multiplier DECIMAL(4,2) NOT NULL DEFAULT 1.40,
    platform_commission_percent DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (admin_id) REFERENCES admin_profile(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6. NOTIFICAÇÕES (para um utilizador OU para uma empresa)
-- ---------------------------------------------------------------------

CREATE TABLE notification_center (
    notification_id  INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NULL,
    company_id       INT NULL,
    type             VARCHAR(50) NOT NULL,
    message          TEXT NOT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)    REFERENCES user(user_id) ON DELETE CASCADE,
    FOREIGN KEY (company_id) REFERENCES company(company_id) ON DELETE CASCADE
) ENGINE=InnoDB;


-- =====================================================================
-- DADOS DE TESTE
-- Password de todos: password123
-- =====================================================================

SET @pw = '$2y$10$MmJzi3wCXtlr3WKJ/GXMPe5.n6Za/VP8GXEopuvKznUHyHxH4GU9e';

INSERT INTO user (user_id, username, email, password_hash, name, phone, nif, role) VALUES
(1, 'admin',      'admin@trustport.pt',      @pw, 'Administrador Trustport', '910000001', '200000001', 'admin'),
(2, 'staff.ana',  'ana.staff@trustport.pt',  @pw, 'Ana Ribeiro',             '910000002', '200000002', 'staff'),
(3, 'staff.rui',  'rui.staff@trustport.pt',  @pw, 'Rui Matos',               '910000003', '200000003', 'staff'),
(4, 'joao.silva', 'joao.silva@mail.pt',      @pw, 'João Silva',              '920000004', '200000004', 'courier'),
(5, 'marta.costa','marta.costa@mail.pt',     @pw, 'Marta Costa',             '920000005', '200000005', 'courier'),
(6, 'pedro.reis', 'pedro.reis@mail.pt',      @pw, 'Pedro Reis',              '920000006', '200000006', 'courier'),
(7, 'sofia.lima', 'sofia.lima@mail.pt',      @pw, 'Sofia Lima',              '930000007', '200000007', 'client'),
(8, 'tiago.melo', 'tiago.melo@mail.pt',      @pw, 'Tiago Melo',              '930000008', '200000008', 'client');

INSERT INTO admin_profile (admin_id, user_id) VALUES (1, 1);

INSERT INTO staff_profile (staff_id, user_id, admin_id, birth_date, cc_number, approval_status, approved_at, iban) VALUES
(1, 2, 1, '1990-04-12', '12345678 9ZZ1', 'approved', '2026-11-03 10:00:00', 'PT50000201231234567890154'),
(2, 3, NULL, '1995-09-30', '23456789 1ZZ2', 'pending', NULL,               'PT50000201231234567890155');

INSERT INTO client_profile (client_id, user_id, client_type, company_name, address, postal_code) VALUES
(1, 7, 'individual', NULL,                'Rua de Santa Catarina 100, Porto', '4000-447'),
(2, 8, 'business',   'Melo & Filhos, Lda', 'Avenida da Boavista 1500, Porto',  '4100-114');

INSERT INTO company (company_id, company_code, staff_id, company_name, email, phone, password_hash, nif_company, address, approval_status, approved_at) VALUES
(1, 'COMP-2026-RAPID001', 1,    'Rapid Porto Logística', 'geral@rapidporto.pt', '220000001', @pw, '500000001', 'Rua do Freixo 50, Porto',  'approved', '2026-11-04 09:30:00'),
(2, 'COMP-2026-NORTE002', NULL, 'Norte Express',         'info@norteexpress.pt','220000002', @pw, '500000002', 'Rua da Constituição 200, Porto', 'pending', NULL);

INSERT INTO courier_profile (courier_id, user_id, company_id, staff_id, birth_date, cc_number, license_number, address, postal_code, approval_status, approved_at, iban) VALUES
(1, 4, 1,    1,    '1998-02-15', '34567891 2ZZ3', 'P-1234567', 'Rua de Cedofeita 20, Porto', '4050-180', 'approved', '2026-11-05 11:00:00', 'PT50000201231234567890156'),
(2, 5, NULL, 1,    '2000-07-22', '45678912 3ZZ4', 'P-2345678', 'Rua do Bonjardim 300, Porto','4000-114', 'approved', '2026-11-05 11:15:00', 'PT50000201231234567890157'),
(3, 6, 1,    NULL, '1997-12-01', '56789123 4ZZ5', 'P-3456789', 'Rua de Camões 80, Porto',    '4000-144', 'pending',  NULL,                  'PT50000201231234567890158');

INSERT INTO work_preference (courier_id, regime_type, month, year) VALUES
(1, 'standard', 11, 2026),
(2, 'standard', 11, 2026),
(3, 'standard', 12, 2026);

INSERT INTO vehicle_type (type_name, vehicle_certification, max_weight_kg, max_vol_m3) VALUES
('bicycle',    'Nenhuma',             15.00,  0.05),
('motorcycle', 'Carta categoria A',   30.00,  0.10),
('car',        'Carta categoria B',  300.00,  0.80),
('van',        'Carta categoria B',  800.00,  3.50),
('truck',      'Carta categoria C', 3500.00, 20.00);

INSERT INTO vehicle (vehicle_id, company_id, type_name, staff_id, license_plate, brand, color, year, model, fuel_type, max_weight_kg, max_vol_m3, insurance_expiry_date, inspection_expiry_date, approval_status, approved_at, operational_status) VALUES
(1, 1,    'van',        1,    'AA-12-BB', 'Renault', 'Branco',  2021, 'Kangoo', 'diesel',   800.00, 3.50, '2027-06-30', '2027-03-15', 'approved', '2026-11-05 12:00:00', 'available'),
(2, NULL, 'motorcycle', 1,    'CC-34-DD', 'Honda',   'Vermelho',2022, 'PCX 125','gasoline',  30.00, 0.10, '2027-01-31', '2027-05-20', 'approved', '2026-11-05 12:10:00', 'available'),
(3, 1,    'car',        NULL, 'EE-56-FF', 'Peugeot', 'Cinzento',2018, '208',    'gasoline', 300.00, 0.80, '2026-10-31', '2026-09-30', 'pending',  NULL,                  'inactive');

INSERT INTO courier_vehicle (courier_id, vehicle_id, is_active) VALUES
(1, 1, TRUE),
(2, 2, TRUE);

INSERT INTO category (category_id, name, description) VALUES
(1, 'Clothing and textiles',              'Garments, footwear, fabrics and accessories'),
(2, 'Books and documents',                'Books, printed material and paperwork'),
(3, 'Household goods',                    'Home appliances, kitchenware and decoration'),
(4, 'Sports and leisure',                 'Sports equipment, toys and hobby items'),
(5, 'Components and industrial products', 'Spare parts, components and tools'),
(6, 'Perishables and food',               'Food and other goods with limited shelf life'),
(7, 'Other',                              'Items that do not fit any other category'),
(8, 'Electronics',                        'Computers, phones and other electronic devices');

INSERT INTO product (product_id, client_id, category_id, description, weight_kg, volume_m3) VALUES
(1, 1, 8, 'Portátil 15 polegadas', 2.50, 0.010),
(2, 1, 2, 'Caixa de livros',       8.00, 0.030),
(3, 2, 1, 'Encomenda de roupa',    1.20, 0.015),
(4, 2, 1, 'Caixa de sapatos',      1.20, 0.004);

-- Coordenadas reais no Porto (FEUP, Aliados, Boavista, Foz)
-- Preços calculados com a fórmula do enunciado:
-- Base linear 2,50 + km x 0,40 + MAX(peso real, volume x 200) x 0,30.
-- Express = Base x 1,40. Comissao inicial: TrustPort 20%, editavel pelo admin.
INSERT INTO orders (order_id, client_id, origin_lat, origin_long, dest_lat, dest_long, distance_km, expected_delivery_time, service_type, price, order_status, attempt) VALUES
(1, 1, 41.178000, -8.596000, 41.148300, -8.611000, 4.20, '2026-11-18 18:00:00', 'express',  6.90, 'delivered',  1),
(2, 1, 41.148300, -8.611000, 41.157600, -8.629100, 2.80, '2026-11-19 12:00:00', 'standard',  8.42, 'in_transit', 1),
(3, 2, 41.157600, -8.629100, 41.151600, -8.674500, 4.10, '2026-11-20 17:00:00', 'standard',  5.04, 'pending',    0);

-- Exemplo de RTO (WP4): o cliente declarou 1,2 kg mas o estafeta mediu 6 kg
INSERT INTO orders (order_id, client_id, origin_lat, origin_long, dest_lat, dest_long, distance_km, expected_delivery_time, service_type, price, order_status, attempt, actual_weight_kg, rto_fee, rto_reason) VALUES
(4, 2, 41.151600, -8.674500, 41.178000, -8.596000, 9.50, '2026-11-24 15:00:00', 'standard', 6.66, 'rto', 1, 6.00, 5.24,
 'Peso real (6,00 kg) superior ao declarado (1,20 kg). Diferenca de preco: 1,44 EUR + distancia origem-destino: 3,80 EUR.');

-- Moradas das encomendas de teste
UPDATE orders SET pickup_address = 'FEUP, Rua Dr. Roberto Frias, Porto',  dropoff_address = 'Avenida dos Aliados, Porto' WHERE order_id = 1;
UPDATE orders SET pickup_address = 'Avenida dos Aliados, Porto',          dropoff_address = 'Rotunda da Boavista, Porto' WHERE order_id = 2;
UPDATE orders SET pickup_address = 'Rotunda da Boavista, Porto',          dropoff_address = 'Avenida do Brasil, Foz do Douro, Porto' WHERE order_id = 3;
UPDATE orders SET pickup_address = 'Avenida do Brasil, Foz do Douro, Porto', dropoff_address = 'FEUP, Rua Dr. Roberto Frias, Porto' WHERE order_id = 4;

INSERT INTO order_product (order_id, product_id, quantity) VALUES
(1, 1, 1),
(2, 2, 2),
(3, 3, 1),
(4, 4, 1);

-- Divisao 80% estafeta / 20% TrustPort (comissao); arredondamento a centimos.
INSERT INTO payment (order_id, payment_type, payment_method, payment_status, transaction_reference, paid_at, courier_amount, comission_amount) VALUES
(1, 'order', 'card',  'approved', 'MOCK-TX-0001', '2026-11-18 09:00:00', 5.52, 1.38),
(2, 'order', 'mbway', 'approved', 'MOCK-TX-0002', '2026-11-18 10:30:00', 6.74, 1.68),
(4, 'order', 'card',  'approved', 'MOCK-TX-0003', '2026-11-23 09:00:00', 5.33, 1.33),
(4, 'rto',   'card',  'pending',  NULL,           NULL,                  NULL, NULL);

INSERT INTO route (route_id, courier_id, route_status, accepted_at, started_at, completed_at, distance_km) VALUES
(1, 1, 'completed',   '2026-11-18 09:15:00', '2026-11-18 09:30:00', '2026-11-18 10:05:00', 4.20),
(2, 2, 'in_progress', '2026-11-18 11:00:00', '2026-11-18 11:10:00', NULL,                  2.80);

INSERT INTO route_order (route_id, order_id, stop_sequence, execution_status, delivered_at) VALUES
(1, 1, 1, 'delivered', '2026-11-18 10:05:00'),
(2, 2, 1, 'pending',   NULL);

INSERT INTO route_vehicle (route_id, vehicle_id, start_time, end_time) VALUES
(1, 1, '2026-11-18 09:30:00', '2026-11-18 10:05:00'),
(2, 2, '2026-11-18 11:10:00', NULL);

INSERT INTO proof_of_delivery (order_id, photo, signature, submitted_at) VALUES
(1, 'uploads/pod/order1.jpg', 'uploads/pod/order1_sig.png', '2026-11-18 10:05:00');

INSERT INTO review (order_id, score, comment) VALUES
(1, 5, 'Entrega rápida e estafeta muito simpático.');

INSERT INTO sos_incident (route_id, staff_id, incident_type, incident_description, incident_lat, incident_long, status) VALUES
(2, 1, 'breakdown', 'Pneu furado na Rua de Júlio Dinis.', 41.155000, -8.625000, 'in_progress');

INSERT INTO notification_center (user_id, company_id, type, message) VALUES
(4,    NULL, 'route',    'Foi-lhe atribuída uma nova rota.'),
(7,    NULL, 'delivery', 'A sua encomenda #1 foi entregue.'),
(NULL, 1,    'vehicle',  'O seguro do veículo EE-56-FF expirou.'),
(8,    NULL, 'rto',      'A encomenda #4 está retida: o peso real é superior ao declarado. Pague 5,24 EUR para continuar.'),
(3,    NULL, 'approval', 'O seu registo de staff aguarda aprovação.');

-- Preços em vigor (valores do exemplo do enunciado)
INSERT INTO pricing_settings (admin_id, fee_base, rate_km, rate_kg, express_multiplier, platform_commission_percent) VALUES
(1, 2.50, 0.40, 0.30, 1.40, 20.00);

-- WP3: a encomenda 2 foi proposta primeiro ao João (recusou) e depois à Marta (aceitou)
INSERT INTO dispatch_offer (order_id, courier_id, distance_km, offered_at, expires_at, response, responded_at) VALUES
(2, 1, 0.80, '2026-11-18 10:31:00', '2026-11-18 10:32:00', 'declined', '2026-11-18 10:31:25'),
(2, 2, 1.30, '2026-11-18 10:32:00', '2026-11-18 10:33:00', 'accepted', '2026-11-18 10:32:40');

-- ---------------------------------------------------------------------
-- MIGRACAO OPCIONAL: documentos antigos em chunks para um unico LONGBLOB.
-- Numa instalacao nova esta seccao nao altera dados nem configuracao.
-- Para uma base existente, executar APENAS esta seccao na base pretendida;
-- o script completo acima recria a base de dados e os dados de exemplo.
-- Configurar mysqld max_allowed_packet=16M para persistir apos reiniciar.
-- ---------------------------------------------------------------------
DELIMITER //
CREATE PROCEDURE migrate_vehicle_documents_to_blob()
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'vehicle_document_chunk') THEN
        SET GLOBAL max_allowed_packet = 16777216;
        SET SESSION group_concat_max_len = 16777216;

        IF EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = DATABASE() AND table_name = 'vehicle_document'
                     AND column_name = 'byte_size') THEN
            ALTER TABLE vehicle_document CHANGE byte_size file_size INT UNSIGNED NOT NULL;
        END IF;
        ALTER TABLE vehicle_document MODIFY mime_type VARCHAR(100) NOT NULL;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                       WHERE table_schema = DATABASE() AND table_name = 'vehicle_document'
                         AND column_name = 'content') THEN
            ALTER TABLE vehicle_document ADD content LONGBLOB NULL;
        END IF;

        UPDATE vehicle_document d
        JOIN (
            SELECT document_id, GROUP_CONCAT(content ORDER BY chunk_index SEPARATOR '') AS full_content
            FROM vehicle_document_chunk GROUP BY document_id
        ) old_document ON old_document.document_id = d.document_id
        SET d.content = old_document.full_content;

        IF EXISTS (SELECT 1 FROM vehicle_document
                   WHERE content IS NULL OR OCTET_LENGTH(content) <> file_size
                      OR SHA2(content, 256) <> sha256) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Document migration failed integrity validation; original chunks retained.';
        END IF;
        ALTER TABLE vehicle_document MODIFY content LONGBLOB NOT NULL;
        DROP TABLE vehicle_document_chunk;
    END IF;
END//
DELIMITER ;
CALL migrate_vehicle_documents_to_blob();
DROP PROCEDURE migrate_vehicle_documents_to_blob;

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

-- Staff approved by the admin start with the default password 123456 and must define their own at the first login.
ALTER TABLE user ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;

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
