<?php
/**
 * Camada de Acesso a Dados (DAL) - WP4
 * Re-pesagem e gestão de encomendas RTO.
 *
 * Apenas consultas SQL. As regras de negócio
 * ficam na classe ReweighService.
 */

require_once __DIR__ . '/Database.php';

class ReweighDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Procura uma encomenda atribuída ao estafeta autenticado.
     * Bloqueia a encomenda durante a transação.
     */
    public function findAssignedOrder(
        int $orderId,
        int $courierId
    ): ?array {
        $stmt = $this->db->prepare(
            "SELECT o.*,
                    r.route_id,
                    cp.user_id AS client_user_id,
                    u.email AS client_email,
                    u.name AS client_name
             FROM orders o
             JOIN route_order ro ON ro.order_id = o.order_id
             JOIN route r ON r.route_id = ro.route_id
             JOIN client_profile cp ON cp.client_id = o.client_id
             JOIN user u ON u.user_id = cp.user_id
             WHERE o.order_id = ?
               AND r.courier_id = ?
               AND r.route_id = (
                   SELECT MAX(ro2.route_id)
                   FROM route_order ro2
                   WHERE ro2.order_id = o.order_id
               )
               AND r.route_status IN ('initiated', 'in_progress')
               AND o.order_status IN ('assigned', 'in_transit')
             LIMIT 1
             FOR UPDATE"
        );

        $stmt->execute([$orderId, $courierId]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Calcula o peso e volume declarados dos produtos.
     */
    public function findDeclaredTotals(int $orderId): array
    {
        $stmt = $this->db->prepare(
            "SELECT
                COALESCE(SUM(p.weight_kg * op.quantity), 0)
                    AS declared_weight_kg,
                COALESCE(SUM(p.volume_m3 * op.quantity), 0)
                    AS total_volume_m3
             FROM order_product op
             JOIN product p ON p.product_id = op.product_id
             WHERE op.order_id = ?"
        );

        $stmt->execute([$orderId]);

        return $stmt->fetch() ?: [
            'declared_weight_kg' => 0,
            'total_volume_m3' => 0
        ];
    }

    /**
     * Recupera as tarifas utilizadas na encomenda.
     * Mantém o histórico de preços original.
     */
    public function findPricing(?int $settingId): ?array
    {
        if ($settingId !== null) {
            $stmt = $this->db->prepare(
                "SELECT setting_id, fee_base, rate_km,
                        rate_kg, express_multiplier,
                        platform_commission_percent
                 FROM pricing_settings
                 WHERE setting_id = ?"
            );

            $stmt->execute([$settingId]);
            $pricing = $stmt->fetch();

            if ($pricing) {
                return $pricing;
            }
        }

        return $this->db->query(
            "SELECT setting_id, fee_base, rate_km,
                    rate_kg, express_multiplier,
                    platform_commission_percent
             FROM pricing_settings
             ORDER BY updated_at DESC, setting_id DESC
             LIMIT 1"
        )->fetch() ?: null;
    }

    /**
     * Guarda a re-pesagem e, quando aplicável,
     * coloca a encomenda em estado RTO.
     */
    public function saveMeasurement(
        int $orderId,
        int $courierId,
        float $actualWeight,
        float $rtoFee,
        ?string $reason,
        string $date
    ): bool {
        if ($rtoFee > 0) {
            $stmt = $this->db->prepare(
                "UPDATE orders
                 SET actual_weight_kg = ?,
                     rto_fee = ?,
                     rto_reason = ?,
                     order_status = 'rto',
                     status_updated_at = ?
                 WHERE order_id = ?
                   AND order_status IN ('assigned', 'in_transit')
                   AND courier_phase = 'picked_up'
                   AND actual_weight_kg IS NULL"
            );

            $stmt->execute([
                $actualWeight,
                $rtoFee,
                $reason,
                $date,
                $orderId
            ]);
        } else {
            $stmt = $this->db->prepare(
                "UPDATE orders
                 SET actual_weight_kg = ?,
                     rto_fee = NULL,
                     rto_reason = NULL,
                     status_updated_at = ?
                 WHERE order_id = ?
                   AND order_status IN ('assigned', 'in_transit')
                   AND courier_phase = 'picked_up'
                   AND actual_weight_kg IS NULL"
            );

            $stmt->execute([
                $actualWeight,
                $date,
                $orderId
            ]);
        }

        if ($stmt->rowCount() !== 1) {
            return false;
        }

        if ($rtoFee > 0) {
            $event = $this->db->prepare(
                "INSERT INTO order_event
                    (order_id, courier_id, phase, created_at)
                 VALUES (?, ?, 'rto', ?)"
            );

            $event->execute([$orderId, $courierId, $date]);
        }

        return true;
    }

    /**
     * Lista encomendas RTO pertencentes ao cliente.
     */
    public function findClientRtoOrders(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT o.order_id,
                    o.actual_weight_kg,
                    o.rto_fee,
                    o.rto_reason,
                    o.order_status,
                    o.price,
                    (
                        SELECT p.payment_status
                        FROM payment p
                        WHERE p.order_id = o.order_id
                          AND p.payment_type = 'rto'
                        ORDER BY p.payment_id DESC
                        LIMIT 1
                    ) AS rto_payment_status
             FROM orders o
             WHERE o.client_id = ?
               AND o.order_status = 'rto'
               AND o.rto_fee > 0
             ORDER BY o.order_id DESC"
        );

        $stmt->execute([$clientId]);

        return $stmt->fetchAll();
    }

    /**
     * Encomenda RTO de um cliente, para iniciar pagamento.
     */
    public function findRtoOrderForClient(
        int $orderId,
        int $clientId
    ): ?array {
        $stmt = $this->db->prepare(
            "SELECT o.order_id,
                    o.client_id,
                    o.rto_fee,
                    o.order_status,
                    o.platform_commission_percent,
                    cp.user_id AS client_user_id,
                    u.email AS client_email
             FROM orders o
             JOIN client_profile cp ON cp.client_id = o.client_id
             JOIN user u ON u.user_id = cp.user_id
             WHERE o.order_id = ?
               AND o.client_id = ?
               AND o.order_status = 'rto'
               AND o.rto_fee > 0
             FOR UPDATE"
        );

        $stmt->execute([$orderId, $clientId]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Verifica se o pagamento RTO já foi aprovado.
     */
    public function hasApprovedRtoPayment(int $orderId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*)
             FROM payment
             WHERE order_id = ?
               AND payment_type = 'rto'
               AND payment_status = 'approved'"
        );

        $stmt->execute([$orderId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Regista uma tentativa de pagamento RTO.
     */
    public function createRtoPayment(
        int $orderId,
        string $method,
        string $reference,
        ?string $details
    ): int {
        $stmt = $this->db->prepare(
            "INSERT INTO payment
                (order_id, payment_type, payment_method,
                 payment_status, transaction_reference,
                 transaction_details)
             VALUES (?, 'rto', ?, 'pending', ?, ?)"
        );

        $stmt->execute([
            $orderId,
            $method,
            $reference,
            $details
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Recupera um pagamento RTO pela referência do gateway.
     */
    public function findRtoPaymentByReference(
        string $reference,
        bool $lock = false
    ): ?array {
        $stmt = $this->db->prepare(
            "SELECT p.payment_id,
                    p.payment_status,
                    p.order_id,
                    o.client_id,
                    o.rto_fee,
                    o.platform_commission_percent,
                    cp.user_id AS client_user_id
             FROM payment p
             JOIN orders o ON o.order_id = p.order_id
             JOIN client_profile cp ON cp.client_id = o.client_id
             WHERE p.transaction_reference = ?
               AND p.payment_type = 'rto'"
             . ($lock ? ' FOR UPDATE' : '')
        );

        $stmt->execute([$reference]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Confirma o pagamento e guarda a divisão financeira.
     */
    public function approveRtoPayment(
        int $paymentId,
        float $courierAmount,
        float $commission,
        string $paidAt
    ): void {
        $stmt = $this->db->prepare(
            "UPDATE payment
             SET payment_status = 'approved',
                 paid_at = ?,
                 courier_amount = ?,
                 comission_amount = ?
             WHERE payment_id = ?
               AND payment_type = 'rto'
               AND payment_status = 'pending'"
        );

        $stmt->execute([
            $paidAt,
            $courierAmount,
            $commission,
            $paymentId
        ]);
    }

    /**
     * Regista um pagamento RTO recusado.
     */
    public function declineRtoPayment(int $paymentId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE payment
             SET payment_status = 'declined'
             WHERE payment_id = ?
               AND payment_type = 'rto'
               AND payment_status = 'pending'"
        );

        $stmt->execute([$paymentId]);
    }
        /**
     * Depois de pago o RTO, a encomenda volta ao estado em que estava
     * (o estado vem da fase do estafeta: initiated -> assigned, picked_up -> in_transit, ...).
     */
    public function releaseRtoOrder(int $orderId, string $date): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders o
             JOIN order_status_option s ON s.code = COALESCE(o.courier_phase, 'initiated')
             SET o.order_status = s.lifecycle_status,
                 o.status_updated_at = ?
             WHERE o.order_id = ?
               AND o.order_status = 'rto'"
        );

        $stmt->execute([$date, $orderId]);

        return $stmt->rowCount() === 1;
    }
}
