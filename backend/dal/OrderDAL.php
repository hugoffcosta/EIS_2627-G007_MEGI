<?php
require_once __DIR__ . '/Database.php';

class OrderDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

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
    }
}
