<?php
/**
 * Camada de Acesso a Dados (DAL) - encomendas.
 *
 * Só tem SQL (sempre com prepare + execute). As regras (validação, preço,
 * distância) estão na BLL, em OrderService.
 */

require_once __DIR__ . '/Database.php';

class OrderDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Preços em vigor (a linha mais recente de pricing_settings, definida pelo admin). */
    public function findCurrentPricing(): ?array
    {
        $row = $this->db->query(
            'SELECT fee_base, rate_km, rate_kg
             FROM pricing_settings
             ORDER BY updated_at DESC, setting_id DESC
             LIMIT 1'
        )->fetch();
        return $row ?: null;
    }

    /** Maior capacidade de um tipo de veículo (para recusar cargas que nenhum veículo leva). */
    public function findMaxVehicleCapacity(): array
    {
        $row = $this->db->query(
            'SELECT MAX(max_weight_kg) AS max_weight_kg, MAX(max_vol_m3) AS max_vol_m3 FROM vehicle_type'
        )->fetch();
        return ['weight' => (float) $row['max_weight_kg'], 'volume' => (float) $row['max_vol_m3']];
    }

    /** Grava a encomenda (estado 'pending'). Devolve o order_id. */
    public function createOrder(array $o): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO orders (client_id, pickup_address, dropoff_address, origin_lat, origin_long, dest_lat, dest_long,
                                 pickup_at, requested_delivery_at, expected_delivery_time, distance_km, service_type, price, order_status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->execute([
            $o['client_id'], $o['pickup_address'], $o['dropoff_address'],
            $o['origin_lat'], $o['origin_long'], $o['dest_lat'], $o['dest_long'],
            $o['pickup_at'], $o['requested_delivery_at'], $o['expected_delivery_time'], $o['distance_km'], $o['service_type'], $o['price'], $o['notes'],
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
                    actual_weight_kg, rto_fee, rto_reason, created_at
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
    public function createPayment(int $orderId, string $method, string $reference): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO payment (order_id, payment_type, payment_method, payment_status, transaction_reference)
             VALUES (?, 'order', ?, 'pending', ?)"
        );
        $stmt->execute([$orderId, $method, $reference]);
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
            'SELECT p.payment_id, p.payment_status, p.order_id, o.client_id, o.price, o.order_status,
                    o.service_type, o.pickup_at, o.requested_delivery_at
             FROM payment p
             JOIN orders o ON o.order_id = p.order_id
             WHERE p.transaction_reference = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$reference]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Marca o pagamento como aprovado e guarda a divisão 50% estafeta / 50% Trustport. */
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
     * Devolve também o cliente, os totais de peso/volume e o valor que o estafeta recebe (50%).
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
