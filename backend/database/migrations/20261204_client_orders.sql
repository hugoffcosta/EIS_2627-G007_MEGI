-- Run once on existing installations. No application data is removed.
USE trustport;
ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS client_request_key VARCHAR(64) NULL UNIQUE,
    ADD COLUMN IF NOT EXISTS booking_details JSON NULL;
-- Preserve the precision accepted by the booking form.
ALTER TABLE product
    MODIFY weight_kg DECIMAL(9,3) NULL,
    MODIFY volume_m3 DECIMAL(9,6) NULL;
