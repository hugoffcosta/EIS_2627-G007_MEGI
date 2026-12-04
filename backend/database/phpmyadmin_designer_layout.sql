-- Disposicao visual do Designer; nao altera a base de dados trustport.
-- Executar separadamente do script de criacao da aplicacao.
START TRANSACTION;
INSERT INTO phpmyadmin.pma__pdf_pages (db_name, page_descr)
SELECT 'trustport', 'trustport'
WHERE NOT EXISTS (
    SELECT 1 FROM phpmyadmin.pma__pdf_pages
    WHERE db_name = 'trustport' AND page_descr = 'trustport'
);
SET @layout_page = (SELECT MIN(page_nr) FROM phpmyadmin.pma__pdf_pages
    WHERE db_name = 'trustport' AND page_descr = 'trustport');
INSERT INTO phpmyadmin.pma__table_coords
    (db_name, table_name, pdf_page_number, x, y) VALUES
('trustport', 'admin_profile', @layout_page, 80, 60),
('trustport', 'pricing_settings', @layout_page, 80, 220),
('trustport', 'staff_profile', @layout_page, 460, 60),
('trustport', 'user', @layout_page, 1020, 60),
('trustport', 'client_profile', @layout_page, 1600, 60),
('trustport', 'product', @layout_page, 2200, 60),
('trustport', 'company', @layout_page, 80, 480),
('trustport', 'notification_center', @layout_page, 600, 400),
('trustport', 'courier_profile', @layout_page, 1020, 420),
('trustport', 'dispatch_offer', @layout_page, 1600, 400),
('trustport', 'order_product', @layout_page, 2200, 400),
('trustport', 'vehicle_type', @layout_page, 80, 950),
('trustport', 'vehicle', @layout_page, 480, 850),
('trustport', 'courier_vehicle', @layout_page, 1080, 1050),
('trustport', 'route', @layout_page, 1550, 850),
('trustport', 'orders', @layout_page, 2200, 700),
('trustport', 'work_preference', @layout_page, 1020, 1300),
('trustport', 'sos_incident', @layout_page, 80, 1520),
('trustport', 'route_vehicle', @layout_page, 700, 1520),
('trustport', 'route_order', @layout_page, 1580, 1300),
('trustport', 'proof_of_delivery', @layout_page, 2200, 1300),
('trustport', 'review', @layout_page, 2620, 1300),
('trustport', 'payment', @layout_page, 2200, 1580)
ON DUPLICATE KEY UPDATE x = VALUES(x), y = VALUES(y);
COMMIT;
