<?php
/**
 * Camada de Acesso a Dados (DAL) - importação e exportação CSV.
 *
 * Só SQL (prepare + execute). As validações e regras ficam em CsvService.
 * A palavra-passe (password_hash) nunca é exportada.
 */

require_once __DIR__ . '/Database.php';

class CsvDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    // ------------------------------------------------------------------
    // EXPORTAÇÃO
    // ------------------------------------------------------------------

    public function exportUsers(): array
    {
        return $this->db->query(
            "SELECT u.user_id, u.username, u.email, u.name, u.phone, u.nif, u.role, u.account_status,
                    COALESCE(cl.address, co.address) AS address,
                    COALESCE(cl.postal_code, co.postal_code) AS postal_code,
                    cl.client_type, cl.company_name, c.company_name AS courier_company,
                    co.approval_status AS courier_approval_status, u.created_at
             FROM user u
             LEFT JOIN client_profile cl ON cl.user_id = u.user_id
             LEFT JOIN courier_profile co ON co.user_id = u.user_id
             LEFT JOIN company c ON c.company_id = co.company_id
             WHERE u.role IN ('client', 'courier')
             ORDER BY u.user_id"
        )->fetchAll();
    }

    public function exportVehicles(): array
    {
        return $this->db->query(
            "SELECT v.vehicle_id, v.license_plate, v.type_name, v.brand, v.model, v.color, v.year, v.fuel_type,
                    v.max_weight_kg, v.max_vol_m3, c.company_name,
                    (SELECT GROUP_CONCAT(u.email SEPARATOR ' ') FROM courier_vehicle cv
                       JOIN courier_profile cp ON cp.courier_id = cv.courier_id
                       JOIN user u ON u.user_id = cp.user_id
                      WHERE cv.vehicle_id = v.vehicle_id AND cv.is_active = 1) AS courier_emails,
                    v.insurance_expiry_date, v.inspection_expiry_date,
                    v.approval_status, v.operational_status, v.created_at
             FROM vehicle v
             LEFT JOIN company c ON c.company_id = v.company_id
             WHERE v.deleted_at IS NULL
             ORDER BY v.vehicle_id"
        )->fetchAll();
    }

    public function exportOrders(): array
    {
        return $this->db->query(
            "SELECT o.order_id, u.email AS client_email, u.name AS client_name,
                    o.pickup_address, o.dropoff_address, o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.distance_km, o.service_type, o.price, o.order_status,
                    (SELECT COALESCE(SUM(p.weight_kg * op.quantity), 0) FROM order_product op
                       JOIN product p ON p.product_id = op.product_id WHERE op.order_id = o.order_id) AS declared_weight_kg,
                    (SELECT COALESCE(SUM(p.volume_m3 * op.quantity), 0) FROM order_product op
                       JOIN product p ON p.product_id = op.product_id WHERE op.order_id = o.order_id) AS total_volume_m3,
                    o.actual_weight_kg, o.rto_fee, o.pickup_at, o.expected_delivery_time, o.created_at
             FROM orders o
             JOIN client_profile cp ON cp.client_id = o.client_id
             JOIN user u ON u.user_id = cp.user_id
             ORDER BY o.order_id"
        )->fetchAll();
    }

    public function exportStaff(): array
    {
        return $this->db->query(
            "SELECT sp.staff_id, u.email, u.name, u.phone, u.nif, sp.birth_date, sp.department,
                    sp.address, sp.iban, sp.monthly_salary, sp.approval_status, u.account_status,
                    sp.approved_at, u.created_at
             FROM staff_profile sp
             JOIN user u ON u.user_id = sp.user_id
             ORDER BY sp.staff_id"
        )->fetchAll();
    }

    // ------------------------------------------------------------------
    // CONSULTAS DE APOIO À IMPORTAÇÃO
    // ------------------------------------------------------------------

    public function emailExists(string $email): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM user WHERE email = ?');
        $q->execute([$email]);
        return (bool) $q->fetchColumn();
    }

    public function nifExists(string $nif): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM user WHERE nif = ?');
        $q->execute([$nif]);
        return (bool) $q->fetchColumn();
    }

    public function usernameExists(string $username): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM user WHERE username = ?');
        $q->execute([$username]);
        return (bool) $q->fetchColumn();
    }

    public function plateExists(string $plate): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM vehicle WHERE license_plate = ?');
        $q->execute([$plate]);
        return (bool) $q->fetchColumn();
    }

    public function findVehicleType(string $type): ?array
    {
        $q = $this->db->prepare('SELECT type_name, max_weight_kg, max_vol_m3 FROM vehicle_type WHERE type_name = ?');
        $q->execute([$type]);
        return $q->fetch() ?: null;
    }

    public function findCompanyIdByCode(string $code): ?int
    {
        $q = $this->db->prepare('SELECT company_id FROM company WHERE company_code = ?');
        $q->execute([$code]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function findCourierIdByEmail(string $email): ?int
    {
        $q = $this->db->prepare('SELECT cp.courier_id FROM courier_profile cp JOIN user u ON u.user_id = cp.user_id WHERE u.email = ?');
        $q->execute([$email]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function findClientIdByEmail(string $email): ?int
    {
        $q = $this->db->prepare('SELECT cp.client_id FROM client_profile cp JOIN user u ON u.user_id = cp.user_id WHERE u.email = ?');
        $q->execute([$email]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function categoryIsActive(int $categoryId): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM category WHERE category_id = ? AND is_active = 1');
        $q->execute([$categoryId]);
        return (bool) $q->fetchColumn();
    }

    public function currentPricing(): ?array
    {
        return $this->db->query(
            'SELECT setting_id, fee_base, rate_km, rate_kg, express_multiplier, platform_commission_percent
             FROM pricing_settings ORDER BY updated_at DESC, setting_id DESC LIMIT 1'
        )->fetch() ?: null;
    }

    // ------------------------------------------------------------------
    // INSERÇÕES (a transação é aberta pela BLL)
    // ------------------------------------------------------------------

    public function insertUser(array $u): int
    {
        $q = $this->db->prepare(
            'INSERT INTO user (username, email, password_hash, name, phone, nif, role, account_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $q->execute([$u['username'], $u['email'], $u['password_hash'], $u['name'], $u['phone'],
                     $u['nif'], $u['role'], $u['account_status']]);
        return (int) $this->db->lastInsertId();
    }

    public function insertClientProfile(int $userId, array $p): int
    {
        $q = $this->db->prepare(
            'INSERT INTO client_profile (user_id, client_type, company_name, address, postal_code) VALUES (?, ?, ?, ?, ?)'
        );
        $q->execute([$userId, $p['client_type'], $p['company_name'], $p['address'], $p['postal_code']]);
        return (int) $this->db->lastInsertId();
    }

    /** O estafeta importado fica 'pending': o staff aprova-o como num registo normal. */
    public function insertCourierProfile(int $userId, array $p): int
    {
        $q = $this->db->prepare(
            "INSERT INTO courier_profile (user_id, company_id, address, postal_code, iban, approval_status)
             VALUES (?, ?, ?, ?, ?, 'pending')"
        );
        $q->execute([$userId, $p['company_id'], $p['address'], $p['postal_code'], $p['iban']]);
        return (int) $this->db->lastInsertId();
    }

    public function insertStaffProfile(int $userId, array $s, ?int $adminId, ?string $approvedAt): int
    {
        $q = $this->db->prepare(
            'INSERT INTO staff_profile (user_id, admin_id, birth_date, department, address, iban, monthly_salary,
                                        approval_status, approved_at, application_source)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'csv_import\')'
        );
        $q->execute([$userId, $adminId, $s['birth_date'], $s['department'], $s['address'], $s['iban'],
                     $s['monthly_salary'], $s['approval_status'], $approvedAt]);
        return (int) $this->db->lastInsertId();
    }

    public function insertVehicle(array $v): int
    {
        $q = $this->db->prepare(
            'INSERT INTO vehicle (company_id, type_name, license_plate, brand, color, year, model, fuel_type,
                                  max_weight_kg, max_vol_m3, insurance_expiry_date, inspection_expiry_date,
                                  approval_status, operational_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $q->execute([$v['company_id'], $v['type_name'], $v['license_plate'], $v['brand'], $v['color'], $v['year'],
                     $v['model'], $v['fuel_type'], $v['max_weight_kg'], $v['max_vol_m3'],
                     $v['insurance_expiry_date'], $v['inspection_expiry_date'],
                     $v['approval_status'], $v['approval_status'] === 'approved' ? 'available' : 'inactive']);
        return (int) $this->db->lastInsertId();
    }

    public function linkCourierVehicle(int $courierId, int $vehicleId): void
    {
        $q = $this->db->prepare('INSERT INTO courier_vehicle (courier_id, vehicle_id, is_active) VALUES (?, ?, 1)');
        $q->execute([$courierId, $vehicleId]);
    }

    /** A encomenda importada fica 'pending' (por pagar), tal como uma encomenda criada pelo cliente. */
    public function insertOrder(array $o): int
    {
        $q = $this->db->prepare(
            "INSERT INTO orders (client_id, pickup_address, dropoff_address, origin_lat, origin_long, dest_lat, dest_long,
                                 pickup_at, distance_km, service_type, price, pricing_setting_id,
                                 platform_commission_percent, order_status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $q->execute([$o['client_id'], $o['pickup_address'], $o['dropoff_address'], $o['origin_lat'], $o['origin_long'],
                     $o['dest_lat'], $o['dest_long'], $o['pickup_at'], $o['distance_km'], $o['service_type'],
                     $o['price'], $o['pricing_setting_id'], $o['platform_commission_percent'], $o['notes']]);
        return (int) $this->db->lastInsertId();
    }

    public function insertOrderProduct(int $orderId, int $clientId, array $p): void
    {
        $q = $this->db->prepare(
            'INSERT INTO product (client_id, category_id, description, weight_kg, volume_m3) VALUES (?, ?, ?, ?, ?)'
        );
        $q->execute([$clientId, $p['category_id'], $p['description'], $p['weight_kg'], $p['volume_m3']]);
        $productId = (int) $this->db->lastInsertId();

        $q = $this->db->prepare('INSERT INTO order_product (order_id, product_id, quantity) VALUES (?, ?, ?)');
        $q->execute([$orderId, $productId, $p['quantity']]);
    }
}
