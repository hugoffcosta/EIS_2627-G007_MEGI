<?php
/**
 * Camada de Acesso a Dados (DAL) - encomendas.
 *
 * Só tem SQL (sempre com prepare + execute). As regras (validação, preço,
 * distância) estão na BLL, em OrderService.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PricingDAL.php';

class OrderDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function statusOptions(): array
    {
        return $this->db->query('SELECT code, label, lifecycle_status, sort_order, is_terminal FROM order_status_option ORDER BY sort_order')->fetchAll();
    }

    /** Preços em vigor (a linha mais recente de pricing_settings, definida pelo admin). */
    public function findCurrentPricing(): ?array
    {
        return (new PricingDAL())->current();
    }

    /** Client receipts remain visible after delivery; payment approval is the source of truth. */
    public function findStaffClientPayments(): array
    {
        return $this->db->query(
            "SELECT p.payment_id, p.order_id, p.payment_method, p.payment_status,
                    p.transaction_reference, p.transaction_details, p.paid_at,
                    p.courier_amount, p.comission_amount, p.payment_type, o.price AS order_price,
                    o.rto_fee, o.rto_reason, o.service_type, o.client_id, u.name AS client_name,
                    cp.company_name AS client_company
             FROM payment p JOIN orders o ON o.order_id=p.order_id
             JOIN client_profile cp ON cp.client_id=o.client_id JOIN user u ON u.user_id=cp.user_id
             WHERE p.payment_type IN ('order','rto') AND p.payment_status='approved'
             ORDER BY p.paid_at DESC,p.payment_id DESC"
        )->fetchAll();
    }

    public function findCompletedPayoutOrders(?int $courierId = null, ?string $period = null, bool $lock = false): array
    {
        $sql =
            "SELECT o.order_id, o.service_type, o.price, pod.submitted_at,
                    DATE_FORMAT(pod.submitted_at,'%Y-%m') AS period,
                    r.courier_id, u.name AS courier_name, c.company_name,
                    o.platform_commission_percent, p.courier_amount, p.comission_amount, p.payment_id,
                    rto.rto_courier_amount, rto.rto_comission_amount
             FROM orders o JOIN proof_of_delivery pod ON pod.order_id=o.order_id
             JOIN route r ON r.route_id=(SELECT MAX(ro.route_id) FROM route_order ro
                 JOIN route done ON done.route_id=ro.route_id WHERE ro.order_id=o.order_id AND done.route_status='completed')
             JOIN courier_profile cp ON cp.courier_id=r.courier_id JOIN user u ON u.user_id=cp.user_id
             LEFT JOIN company c ON c.company_id=cp.company_id
             JOIN payment p ON p.payment_id=(SELECT MIN(approved.payment_id) FROM payment approved
                 WHERE approved.order_id=o.order_id AND approved.payment_type='order' AND approved.payment_status='approved')
             LEFT JOIN (SELECT order_id, SUM(courier_amount) AS rto_courier_amount, SUM(comission_amount) AS rto_comission_amount
                        FROM payment WHERE payment_type='rto' AND payment_status='approved' GROUP BY order_id) rto ON rto.order_id=o.order_id
             LEFT JOIN courier_payout_order settled ON settled.order_id=o.order_id
             WHERE o.order_status='delivered' AND pod.submitted_at IS NOT NULL
               AND settled.order_id IS NULL
               AND (OCTET_LENGTH(pod.photo_content)>0 OR OCTET_LENGTH(pod.signature_content)>0
                    OR NULLIF(pod.photo,'') IS NOT NULL OR NULLIF(pod.signature,'') IS NOT NULL)
             ";
        $params = [];
        if ($courierId !== null) { $sql .= ' AND r.courier_id=?'; $params[] = $courierId; }
        if ($period !== null) { $sql .= " AND DATE_FORMAT(pod.submitted_at,'%Y-%m')=?"; $params[] = $period; }
        $sql .= ' ORDER BY pod.submitted_at DESC,o.order_id DESC' . ($lock ? ' FOR UPDATE' : '');
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Entregas concluídas do estafeta, para as estatísticas da sua área. */
    public function findCourierDeliveries(int $courierId): array
    {
        $stmt = $this->db->prepare(
            "SELECT o.order_id, o.distance_km, o.price, o.platform_commission_percent,
                    COALESCE(pod.submitted_at, o.status_updated_at, o.created_at) AS delivered_at,
                    pay.courier_amount, (SELECT SUM(rp.courier_amount) FROM payment rp WHERE rp.order_id = o.order_id
                        AND rp.payment_type = 'rto' AND rp.payment_status = 'approved') AS rto_courier_amount,
                    v.vehicle_id, CONCAT_WS(' ', v.brand, v.model) AS vehicle_name,
                    v.license_plate, rev.score
             FROM orders o
             JOIN route r ON r.route_id = (SELECT MAX(ro.route_id) FROM route_order ro WHERE ro.order_id = o.order_id)
             LEFT JOIN proof_of_delivery pod ON pod.order_id = o.order_id
             LEFT JOIN payment pay ON pay.payment_id = (SELECT MIN(p.payment_id) FROM payment p
                 WHERE p.order_id = o.order_id AND p.payment_type = 'order' AND p.payment_status = 'approved')
             LEFT JOIN vehicle v ON v.vehicle_id = (SELECT MIN(rv.vehicle_id) FROM route_vehicle rv WHERE rv.route_id = r.route_id)
             LEFT JOIN review rev ON rev.order_id = o.order_id
             WHERE r.courier_id = ? AND o.order_status = 'delivered'
             ORDER BY delivered_at, o.order_id"
        );
        $stmt->execute([$courierId]);
        return $stmt->fetchAll();
    }

    public function storePod(int $orderId, ?array $photo, ?array $signature, string $at, ?array $pickupPoint): void
    {
        $stmt = $this->db->prepare('INSERT INTO proof_of_delivery
            (order_id, photo, signature, photo_content, photo_mime, signature_content, signature_mime, submitted_at, pickup_point_name, pickup_point_reason)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$orderId, $photo ? 'backend/api/orders.php?action=pod_image&order_id='.$orderId.'&kind=photo' : null,
            $signature ? 'backend/api/orders.php?action=pod_image&order_id='.$orderId.'&kind=signature' : null,
            $photo['content'] ?? null, $photo['mime'] ?? null, $signature['content'] ?? null, $signature['mime'] ?? null,
            $at, $pickupPoint['name'] ?? null, $pickupPoint['reason'] ?? null]);
    }

    public function findPod(int $orderId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM proof_of_delivery WHERE order_id=?');
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
    }

    /** Live dispatch information; the latest active route is the current assignment. */
    public function findStaffOperations(): array
    {
        return $this->db->query(
            "SELECT o.order_id, o.client_id, o.pickup_address, o.dropoff_address,
                    o.origin_lat, o.origin_long, o.dest_lat, o.dest_long, o.pickup_at,
                    o.expected_delivery_time, o.service_type, o.price, o.order_status,
                    o.courier_phase, o.status_updated_at, o.created_at, o.notes,
                    cu.name AS client_name, cp.company_name AS client_company,
                    r.route_id, r.courier_id, r.route_status, cour.name AS courier_name,
                    company.company_name, company.company_id,
                    v.vehicle_id, v.license_plate, CONCAT_WS(' ',v.brand,v.model) AS vehicle_name,
                    v.type_name AS vehicle_type,
                    s.incident_id, s.incident_type, s.incident_description,
                    s.incident_lat, s.incident_long, s.incident_address, s.delivery_outlook, s.reported_at, s.status AS incident_status
             FROM orders o JOIN client_profile cp ON cp.client_id=o.client_id
             JOIN user cu ON cu.user_id=cp.user_id
             LEFT JOIN route r ON r.route_id=(
                 SELECT MAX(ro.route_id) FROM route_order ro JOIN route current_route ON current_route.route_id=ro.route_id
                 WHERE ro.order_id=o.order_id AND current_route.route_status IN ('initiated','in_progress'))
             LEFT JOIN courier_profile courier ON courier.courier_id=r.courier_id
             LEFT JOIN user cour ON cour.user_id=courier.user_id
             LEFT JOIN company ON company.company_id=courier.company_id
             LEFT JOIN route_vehicle rv ON rv.route_id=r.route_id AND rv.vehicle_id=(
                 SELECT MIN(current_vehicle.vehicle_id) FROM route_vehicle current_vehicle
                 WHERE current_vehicle.route_id=r.route_id AND current_vehicle.end_time IS NULL)
             LEFT JOIN vehicle v ON v.vehicle_id=rv.vehicle_id
             LEFT JOIN sos_incident s ON s.incident_id=(
                 SELECT MAX(incident.incident_id) FROM sos_incident incident
                 WHERE incident.route_id=r.route_id AND incident.status IN ('open','in_progress'))
             WHERE o.order_status IN ('paid','assigned','in_transit','failed','rto')
             ORDER BY o.created_at DESC,o.order_id DESC"
        )->fetchAll();
    }

    /** Durable incident history, including assignments ended by staff. */
    public function incidentHistory(?int $courierId = null): array
    {
        $sql="SELECT s.*, ro.order_id, r.courier_id, u.name AS staff_name
              FROM sos_incident s JOIN route r ON r.route_id=s.route_id
              JOIN route_order ro ON ro.route_id=r.route_id
              LEFT JOIN staff_profile sp ON sp.staff_id=s.staff_id
              LEFT JOIN user u ON u.user_id=sp.user_id";
        if ($courierId !== null) $sql.=' WHERE r.courier_id=?';
        $stmt=$this->db->prepare($sql.' ORDER BY s.reported_at DESC,s.incident_id DESC');
        $stmt->execute($courierId === null ? [] : [$courierId]);
        return $stmt->fetchAll();
    }

    public function findStaffOperationProducts(): array
    {
        return $this->db->query(
            "SELECT op.order_id, op.quantity, p.description, p.weight_kg, p.volume_m3, c.name AS category
             FROM order_product op JOIN product p ON p.product_id=op.product_id
             JOIN category c ON c.category_id=p.category_id JOIN orders o ON o.order_id=op.order_id
             WHERE o.order_status IN ('paid','assigned','in_transit','failed','rto')
             ORDER BY op.order_id,p.product_id"
        )->fetchAll();
    }

    /** Actual approved, available fleet; never use vehicle_type defaults as booking limits. */
    public function findAvailableVehicleCapacities(): array
    {
        return $this->db->query("SELECT v.vehicle_id,v.max_weight_kg,v.max_vol_m3
            FROM vehicle v LEFT JOIN company c ON c.company_id=v.company_id
            WHERE v.approval_status='approved' AND v.operational_status='available'
              AND v.deleted_at IS NULL AND v.blocked_at IS NULL
              AND v.max_weight_kg>0 AND v.max_vol_m3>0
              AND ((v.company_id IS NOT NULL AND c.approval_status='approved'
                    AND c.account_status='active' AND c.closed_at IS NULL AND c.blocked_at IS NULL)
                OR (v.company_id IS NULL AND EXISTS (
                    SELECT 1 FROM courier_vehicle cv JOIN courier_profile cp ON cp.courier_id=cv.courier_id
                    JOIN user u ON u.user_id=cp.user_id
                    WHERE cv.vehicle_id=v.vehicle_id AND cv.is_active=1
                      AND cp.approval_status='approved' AND cp.account_status='active'
                      AND cp.removed_at IS NULL AND cp.blocked_at IS NULL
                      AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL
                      AND (cp.company_id IS NULL OR EXISTS (SELECT 1 FROM company parent
                           WHERE parent.company_id=cp.company_id AND parent.approval_status='approved'
                             AND parent.account_status='active' AND parent.closed_at IS NULL AND parent.blocked_at IS NULL)))))
            ORDER BY v.max_weight_kg DESC,v.max_vol_m3 DESC,v.vehicle_id")->fetchAll();
    }

    /** Grava a encomenda (estado 'pending'). Devolve o order_id. */
    public function createOrder(array $o): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO orders (client_id, pickup_address, dropoff_address, origin_lat, origin_long, dest_lat, dest_long,
                                 pickup_at, requested_delivery_at, expected_delivery_time, distance_km, service_type, price,
                                 pricing_setting_id, platform_commission_percent, order_status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->execute([
            $o['client_id'], $o['pickup_address'], $o['dropoff_address'],
            $o['origin_lat'], $o['origin_long'], $o['dest_lat'], $o['dest_long'],
            $o['pickup_at'], $o['requested_delivery_at'], $o['expected_delivery_time'], $o['distance_km'], $o['service_type'], $o['price'],
            $o['pricing_setting_id'] ?? null, $o['platform_commission_percent'] ?? 20, $o['notes'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** Grava um produto do cliente e liga-o à encomenda com a quantidade. */
    public function addProduct(int $orderId, int $clientId, array $p): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO product (client_id, category_id, description, weight_kg, volume_m3) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$clientId, $p['category_id'], $p['description'], $p['weight'], $p['volume']]);
        $productId = (int) $this->db->lastInsertId();

        $stmt = $this->db->prepare('INSERT INTO order_product (order_id, product_id, quantity) VALUES (?, ?, ?)');
        $stmt->execute([$orderId, $productId, $p['quantity']]);
    }

    /** Encomendas de um cliente, da mais recente para a mais antiga. */
    public function findByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            'SELECT order_id, pickup_address, dropoff_address, origin_lat, origin_long, dest_lat, dest_long,
                    pickup_at, requested_delivery_at, expected_delivery_time, distance_km, service_type, price, order_status, notes,
                    (SELECT MIN(p.paid_at) FROM payment p WHERE p.order_id = orders.order_id
                     AND p.payment_type = \'order\' AND p.payment_status = \'approved\') AS paid_at,
                    (SELECT pod.pickup_point_name FROM proof_of_delivery pod WHERE pod.order_id=orders.order_id) AS pickup_point_name,
                    (SELECT pod.pickup_point_reason FROM proof_of_delivery pod WHERE pod.order_id=orders.order_id) AS pickup_point_reason,
                    (SELECT rev.score FROM review rev WHERE rev.order_id=orders.order_id) AS review_score,
                    (SELECT rev.comment FROM review rev WHERE rev.order_id=orders.order_id) AS review_comment,
                    (SELECT rev.created_at FROM review rev WHERE rev.order_id=orders.order_id) AS review_created_at,
                    actual_weight_kg, rto_fee, rto_reason, delivery_code, code_validated_at, created_at, courier_phase, status_updated_at
             FROM orders
             WHERE client_id = ?
             ORDER BY created_at DESC, order_id DESC'
        );
        $stmt->execute([$clientId]);
        return $stmt->fetchAll();
    }

    /** Produtos de uma encomenda. */
    public function findProducts(int $orderId): array
    {
        $stmt = $this->db->prepare(
            'SELECT p.description, p.category_id, c.name AS category, p.weight_kg, p.volume_m3, op.quantity
             FROM order_product op
             JOIN product p ON p.product_id = op.product_id
             JOIN category c ON c.category_id = p.category_id
             WHERE op.order_id = ?'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    public function findMetadata(int $orderId): array
    {
        $stmt = $this->db->prepare(
            "SELECT r.courier_id, r.route_id, ro.stop_sequence, u.name AS courier_name, rv.vehicle_id,
                    CONCAT_WS(' ', v.brand, v.model) AS vehicle_name, v.license_plate
             FROM route_order ro JOIN route r ON r.route_id = ro.route_id
             JOIN courier_profile cp ON cp.courier_id = r.courier_id
             JOIN user u ON u.user_id = cp.user_id
             LEFT JOIN route_vehicle rv ON rv.route_id = r.route_id
             LEFT JOIN vehicle v ON v.vehicle_id = rv.vehicle_id
             WHERE ro.order_id = ? AND NOT EXISTS (SELECT 1 FROM orders waiting WHERE waiting.order_id=ro.order_id AND waiting.order_status='paid') ORDER BY r.route_id DESC, rv.vehicle_id LIMIT 1"
        );
        $stmt->execute([$orderId]);
        $metadata = $stmt->fetch() ?: [];
        $stmt = $this->db->prepare(
            "SELECT payment_method, payment_status, courier_amount, paid_at FROM payment WHERE order_id = ? AND payment_type = 'order'
             ORDER BY (payment_status = 'approved') DESC, payment_id DESC LIMIT 1"
        );
        $stmt->execute([$orderId]);
        $metadata += ($stmt->fetch() ?: []);
        $stmt = $this->db->prepare(
            "SELECT SUM(courier_amount) FROM payment WHERE order_id = ? AND payment_type = 'rto' AND payment_status = 'approved'"
        );
        $stmt->execute([$orderId]);
        $metadata['rto_courier_amount'] = $stmt->fetchColumn();
        return $metadata;
    }

    public function findEvents(int $orderId): array
    {
        $stmt = $this->db->prepare('SELECT phase, created_at FROM order_event WHERE order_id = ? ORDER BY event_id');
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    public function findFleet(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT v.* FROM vehicle v JOIN courier_profile cp ON cp.courier_id = ?
             WHERE v.deleted_at IS NULL AND v.operational_status<>\'blocked\' AND v.blocked_at IS NULL AND (EXISTS (SELECT 1 FROM courier_vehicle cv WHERE cv.vehicle_id = v.vehicle_id
                           AND cv.courier_id = cp.courier_id AND cv.is_active = 1)
                OR (cp.company_id IS NOT NULL AND v.company_id = cp.company_id))
             ORDER BY v.vehicle_id'
        );
        $stmt->execute([$courierId]);
        return $stmt->fetchAll();
    }

    public function lockOrder(int $orderId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM orders WHERE order_id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
    }

    public function lockVehicle(int $vehicleId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM vehicle WHERE vehicle_id = ? FOR UPDATE');
        $stmt->execute([$vehicleId]);
        return $stmt->fetch() ?: null;
    }

    public function findVehicleLoad(int $vehicleId): array
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(p.weight_kg * op.quantity), 0) AS weight,
                    COALESCE(SUM(p.volume_m3 * op.quantity), 0) AS volume
             FROM orders o JOIN order_product op ON op.order_id = o.order_id
             JOIN product p ON p.product_id = op.product_id
             WHERE o.order_status IN ('assigned','in_transit') AND EXISTS (
                 SELECT 1 FROM route_order ro JOIN route_vehicle rv ON rv.route_id = ro.route_id
                 JOIN route r ON r.route_id = ro.route_id
                 WHERE ro.order_id = o.order_id AND rv.vehicle_id = ? AND r.route_status IN ('initiated','in_progress'))"
        );
        $stmt->execute([$vehicleId]);
        return $stmt->fetch();
    }

    public function assign(int $orderId, int $courierId, int $vehicleId, string $at): void
    {
        $stmt = $this->db->prepare("INSERT INTO route (courier_id, accepted_at) VALUES (?, ?)");
        $stmt->execute([$courierId, $at]);
        $routeId = (int) $this->db->lastInsertId();
        $stmt = $this->db->prepare('INSERT INTO route_order (route_id, order_id, stop_sequence) VALUES (?, ?, 1)');
        $stmt->execute([$routeId, $orderId]);
        $stmt = $this->db->prepare('INSERT INTO route_vehicle (route_id, vehicle_id, start_time) VALUES (?, ?, ?)');
        $stmt->execute([$routeId, $vehicleId, $at]);
        $stmt = $this->db->prepare("UPDATE orders SET order_status = 'assigned', courier_phase = 'initiated', status_updated_at = ? WHERE order_id = ?");
        $stmt->execute([$at, $orderId]);
        $this->addEvent($orderId, $courierId, 'initiated', $at);
    }

    public function addEvent(int $orderId, int $courierId, string $phase, string $at): void
    {
        $stmt = $this->db->prepare('INSERT INTO order_event (order_id, courier_id, phase, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$orderId, $courierId, $phase, $at]);
    }

    public function updateCourierStatus(int $orderId, int $courierId, string $phase, string $status, string $at): void
    {
        $stmt = $this->db->prepare('UPDATE orders SET order_status = ?, courier_phase = ?, status_updated_at = ? WHERE order_id = ?');
        $stmt->execute([$status, $phase, $at, $orderId]);
        $terminal = in_array($phase, ['completed', 'cancelled'], true);

        // Rota atual da encomenda (WP2: a mesma rota pode ter várias encomendas)
        $stmt = $this->db->prepare(
            "SELECT r.route_id FROM route r JOIN route_order ro ON ro.route_id = r.route_id
             WHERE ro.order_id = ? AND r.courier_id = ? AND r.route_status IN ('initiated','in_progress')
             ORDER BY r.route_id DESC LIMIT 1"
        );
        $stmt->execute([$orderId, $courierId]);
        $routeId = $stmt->fetchColumn();

        if ($terminal) {
            $stmt = $this->db->prepare('UPDATE route_order SET execution_status = ?, delivered_at = ? WHERE order_id = ?');
            $stmt->execute([$phase === 'completed' ? 'delivered' : 'failed', $phase === 'completed' ? $at : null, $orderId]);
        }

        if ($routeId !== false) {
            // A rota só termina quando todas as suas encomendas estiverem entregues ou falhadas
            $stmt = $this->db->prepare(
                "SELECT SUM(execution_status = 'pending') AS pending, SUM(execution_status = 'delivered') AS delivered
                 FROM route_order WHERE route_id = ?"
            );
            $stmt->execute([$routeId]);
            $counts = $stmt->fetch();
            if ((int) $counts['pending'] > 0) {
                $stmt = $this->db->prepare("UPDATE route SET route_status = 'in_progress', started_at = COALESCE(started_at, ?) WHERE route_id = ?");
                $stmt->execute([$at, $routeId]);
            } else {
                $stmt = $this->db->prepare('UPDATE route SET route_status = ?, completed_at = ? WHERE route_id = ?');
                $stmt->execute([(int) $counts['delivered'] > 0 ? 'completed' : 'cancelled', $at, $routeId]);
                $stmt = $this->db->prepare('UPDATE route_vehicle SET end_time = ? WHERE route_id = ? AND end_time IS NULL');
                $stmt->execute([$at, $routeId]);
            }
        }
        $this->addEvent($orderId, $courierId, $phase, $at);
    }

    /** Calendar eligibility only; completed deliveries remain in the full courier history. */
    public function findScheduledOrderIds(int $courierId): array
    {
        $stmt=$this->db->prepare("SELECT o.order_id FROM orders o
            JOIN route_order ro ON ro.order_id=o.order_id
            JOIN route r ON r.route_id=ro.route_id
            WHERE r.courier_id=? AND r.route_status IN ('initiated','in_progress')
            AND r.route_id=(SELECT MAX(latest.route_id) FROM route_order latest WHERE latest.order_id=o.order_id)
            AND o.order_status IN ('assigned','in_transit','failed','rto')
            AND COALESCE(o.courier_phase,'initiated') NOT IN ('completed','delivered','cancelled','returned')");
        $stmt->execute([$courierId]);return array_map('intval',$stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function findByCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.*, u.name AS client_name FROM orders o
             JOIN client_profile cp ON cp.client_id = o.client_id JOIN user u ON u.user_id = cp.user_id
             WHERE EXISTS (SELECT 1 FROM route_order ro JOIN route r ON r.route_id = ro.route_id
                           WHERE ro.order_id = o.order_id AND r.courier_id = ? AND (r.route_status <> \'cancelled\' OR o.order_status=\'cancelled\') AND r.route_id=(SELECT MAX(latest.route_id) FROM route_order latest WHERE latest.order_id=o.order_id))
             ORDER BY o.order_id DESC'
        );
        $stmt->execute([$courierId]);
        return $stmt->fetchAll();
    }

    /** Cancela uma encomenda do cliente, só se ainda estiver 'pending' (por pagar). Devolve true se mudou. */
    public function cancelPending(int $orderId, int $clientId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET order_status = 'cancelled'
             WHERE order_id = ? AND client_id = ? AND order_status = 'pending'"
        );
        $stmt->execute([$orderId, $clientId]);
        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // WP1: PAGAMENTOS (tabela payment)
    // ------------------------------------------------------------------

    /** Uma encomenda do cliente (ou null se não existir ou for de outro cliente). */
    public function findOrderOfClient(int $orderId, int $clientId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT order_id, client_id, price, order_status FROM orders WHERE order_id = ? AND client_id = ?'
        );
        $stmt->execute([$orderId, $clientId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Regista uma tentativa de pagamento (estado 'pending') com a referência do MockGateway. */
    public function createPayment(int $orderId, string $method, string $reference, ?string $details = null): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO payment (order_id, payment_type, payment_method, payment_status, transaction_reference, transaction_details)
             VALUES (?, 'order', ?, 'pending', ?, ?)"
        );
        $stmt->execute([$orderId, $method, $reference, $details]);
    }

    /** Método usado na última tentativa de pagamento da encomenda (ou null). */
    public function findLastPaymentMethod(int $orderId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT payment_method FROM payment WHERE order_id = ? ORDER BY payment_id DESC LIMIT 1'
        );
        $stmt->execute([$orderId]);
        $method = $stmt->fetchColumn();
        return $method === false ? null : $method;
    }

    /** Pagamento pela referência do MockGateway, com os dados da encomenda. */
    public function findPaymentByReference(string $reference, bool $lock = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT p.payment_id, p.payment_status, p.payment_type, p.order_id, o.client_id, o.price, o.order_status,
                    o.service_type, o.pickup_at, o.requested_delivery_at, o.platform_commission_percent
             FROM payment p
             JOIN orders o ON o.order_id = p.order_id
             WHERE p.transaction_reference = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$reference]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Guarda a divisao calculada com a comissao configurada na encomenda. */
    public function approvePayment(int $paymentId, float $courierAmount, float $commission, string $paidAt): void
    {
        $stmt = $this->db->prepare(
            "UPDATE payment
             SET payment_status = 'approved', paid_at = ?, courier_amount = ?, comission_amount = ?
             WHERE payment_id = ? AND payment_status = 'pending'"
        );
        $stmt->execute([$paidAt, $courierAmount, $commission, $paymentId]);
    }

    public function setPaidSchedule(int $orderId, ?string $pickupAt, string $deliveryAt): void
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET pickup_at = ?, expected_delivery_time = ? WHERE order_id = ? AND order_status = 'pending'"
        );
        $stmt->execute([$pickupAt, $deliveryAt, $orderId]);
    }

    /** Marca o pagamento como recusado (cancelado na página do MockGateway). */
    public function declinePayment(int $paymentId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE payment SET payment_status = 'declined' WHERE payment_id = ? AND payment_status = 'pending'"
        );
        $stmt->execute([$paymentId]);
    }

    /** A encomenda passa de 'pending' a 'paid': a partir daqui fica visível para os estafetas. */
    public function markOrderPaid(int $orderId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET order_status = 'paid' WHERE order_id = ? AND order_status = 'pending'"
        );
        $stmt->execute([$orderId]);
        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // WP1: ENCOMENDAS VISÍVEIS PARA OS ESTAFETAS (só as pagas)
    // ------------------------------------------------------------------

    /**
     * Encomendas que um estafeta pode ver: estado 'paid' E com um pagamento da encomenda aprovado.
     * As duas condições juntas garantem que nenhuma encomenda por pagar chega aos estafetas.
     * Devolve tambem o cliente, peso/volume e o valor do estafeta guardado no pagamento.
     */
    public function findPaidForCouriers(): array
    {
        $stmt = $this->db->prepare(
            "SELECT o.order_id, o.pickup_address, o.dropoff_address,
                    o.origin_lat, o.origin_long, o.dest_lat, o.dest_long,
                    o.pickup_at, o.requested_delivery_at, o.expected_delivery_time, o.created_at, o.distance_km, o.service_type, o.price, o.notes,
                    u.name AS client_name,
                    pay.courier_amount, pay.paid_at,
                    COALESCE(t.total_weight_kg, 0) AS total_weight_kg,
                    COALESCE(t.total_volume_m3, 0) AS total_volume_m3,
                    t.cargo
             FROM orders o
             JOIN client_profile cp ON cp.client_id = o.client_id
             JOIN `user` u          ON u.user_id   = cp.user_id
             JOIN payment pay       ON pay.order_id = o.order_id
                                   AND pay.payment_type = 'order'
                                   AND pay.payment_status = 'approved'
             LEFT JOIN (
                 SELECT op.order_id,
                        SUM(p.weight_kg * op.quantity) AS total_weight_kg,
                        SUM(p.volume_m3 * op.quantity) AS total_volume_m3,
                        GROUP_CONCAT(CONCAT(op.quantity, ' x ', p.description) SEPARATOR ', ') AS cargo
                 FROM order_product op
                 JOIN product p ON p.product_id = op.product_id
                 GROUP BY op.order_id
             ) t ON t.order_id = o.order_id
             WHERE o.order_status = ?
             ORDER BY o.expected_delivery_time ASC, o.order_id ASC"
        );
        $stmt->execute(['paid']);
        return $stmt->fetchAll();
    }
}
