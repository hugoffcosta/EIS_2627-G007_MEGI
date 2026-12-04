<?php
<<<<<<< HEAD
/**
 * Camada de Acesso a Dados (DAL) - encomendas.
 *
 * Só tem SQL (sempre com prepare + execute). As regras (validação, preço,
 * distância) estão na BLL, em OrderService.
 */

=======
>>>>>>> ce6de3a8d7fed0142d9431cf822e0f7ec15eb901
require_once __DIR__ . '/Database.php';

class OrderDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

<<<<<<< HEAD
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
                                 expected_delivery_time, distance_km, service_type, price, order_status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->execute([
            $o['client_id'], $o['pickup_address'], $o['dropoff_address'],
            $o['origin_lat'], $o['origin_long'], $o['dest_lat'], $o['dest_long'],
            $o['expected_delivery_time'], $o['distance_km'], $o['service_type'], $o['price'], $o['notes'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** Grava um produto do cliente e liga-o à encomenda com a quantidade. */
    public function addProduct(int $orderId, int $clientId, array $p): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO product (client_id, category, description, weight_kg, volume_m3) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$clientId, $p['category'], $p['description'], $p['weight'], $p['volume']]);
        $productId = (int) $this->db->lastInsertId();

        $stmt = $this->db->prepare('INSERT INTO order_product (order_id, product_id, quantity) VALUES (?, ?, ?)');
        $stmt->execute([$orderId, $productId, $p['quantity']]);
    }

    /** Encomendas de um cliente, da mais recente para a mais antiga. */
    public function findByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            'SELECT order_id, pickup_address, dropoff_address, origin_lat, origin_long, dest_lat, dest_long,
                    expected_delivery_time, distance_km, service_type, price, order_status, notes,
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
            'SELECT p.description, p.category, p.weight_kg, p.volume_m3, op.quantity
             FROM order_product op
             JOIN product p ON p.product_id = op.product_id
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
    public function findPaymentByReference(string $reference): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT p.payment_id, p.payment_status, p.order_id, o.client_id, o.price, o.order_status
             FROM payment p
             JOIN orders o ON o.order_id = p.order_id
             WHERE p.transaction_reference = ?'
        );
        $stmt->execute([$reference]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Marca o pagamento como aprovado e guarda a divisão 50% estafeta / 50% Trustport. */
    public function approvePayment(int $paymentId, float $courierAmount, float $commission): void
    {
        $stmt = $this->db->prepare(
            "UPDATE payment
             SET payment_status = 'approved', paid_at = ?, courier_amount = ?, comission_amount = ?
             WHERE payment_id = ? AND payment_status = 'pending'"
        );
        $stmt->execute([date('Y-m-d H:i:s'), $courierAmount, $commission, $paymentId]);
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
=======
    public function listForClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.*, u.name AS client_name, u.email AS client_email,
                (SELECT p.payment_method FROM payment p WHERE p.order_id = o.order_id AND p.payment_type = \'order\' ORDER BY p.payment_id DESC LIMIT 1) AS payment_method
             FROM orders o JOIN client_profile c ON c.client_id = o.client_id
             JOIN user u ON u.user_id = c.user_id
             WHERE o.client_id = ? ORDER BY o.created_at DESC, o.order_id DESC'
        );
        $stmt->execute([$clientId]);
        $orders = $stmt->fetchAll();
        $products = $this->db->prepare(
            'SELECT p.description, p.category, p.weight_kg, p.volume_m3, op.quantity
             FROM product p JOIN order_product op ON op.product_id = p.product_id WHERE op.order_id = ?'
        );
        foreach ($orders as &$order) {
            $products->execute([$order['order_id']]);
            $order['products'] = $products->fetchAll();
        }
        return $orders;
    }

    public function create(int $clientId, array $data): int
    {
        $this->db->beginTransaction();
        try {
            // A retry after a lost response must return the original order.
            $stmt = $this->db->prepare(
                'INSERT INTO orders (client_id, origin_lat, origin_long, dest_lat, dest_long,
                    expected_delivery_time, distance_km, service_type, price, client_request_key, booking_details)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE order_id = LAST_INSERT_ID(order_id)'
            );
            $stmt->execute([$clientId, $data['originLat'], $data['originLng'], $data['destLat'], $data['destLng'],
                $data['date'] . ' 18:00:00', $data['distance'], $data['serviceType'], $data['price'],
                $data['requestKey'], json_encode($data['details'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $orderId = (int) $this->db->lastInsertId();
            $owner = $this->db->prepare('SELECT client_id FROM orders WHERE order_id = ?');
            $owner->execute([$orderId]);
            if ((int) $owner->fetchColumn() !== $clientId) {
                throw new DomainException('This request key is already in use. Submit the order again.');
            }
            $existing = $this->db->prepare('SELECT COUNT(*) FROM order_product WHERE order_id = ?');
            $existing->execute([$orderId]);
            if ((int) $existing->fetchColumn() === 0) {
                $product = $this->db->prepare('INSERT INTO product (client_id, category, description, weight_kg, volume_m3) VALUES (?, ?, ?, ?, ?)');
                $link = $this->db->prepare('INSERT INTO order_product (order_id, product_id, quantity) VALUES (?, ?, ?)');
                foreach ($data['products'] as $item) {
                    $product->execute([$clientId, $item['category'], $item['description'], $item['weight'], $item['volume']]);
                    $link->execute([$orderId, $this->db->lastInsertId(), $item['quantity']]);
                }
                $payment = $this->db->prepare('INSERT INTO payment (order_id, payment_type, payment_method, payment_status) VALUES (?, \'order\', ?, \'pending\')');
                $payment->execute([$orderId, $data['paymentMethod']]);
            }
            $this->db->commit();
            return $orderId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function cancel(int $clientId, int $orderId): void
    {
        $stmt = $this->db->prepare("UPDATE orders SET order_status = 'cancelled'
            WHERE order_id = ? AND client_id = ? AND order_status = 'pending'");
        $stmt->execute([$orderId, $clientId]);
        if ($stmt->rowCount() !== 1) throw new DomainException('This order cannot be cancelled. Refresh the orders list.');
>>>>>>> ce6de3a8d7fed0142d9431cf822e0f7ec15eb901
    }
}
