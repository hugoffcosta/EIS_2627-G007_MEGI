<?php
/**
 * Camada de Acesso a Dados (DAL) - WP5: código de entrega (orders.delivery_code).
 *
 * Só SQL. A geração e a validação do código estão em DeliveryCodeService.
 */

require_once __DIR__ . '/Database.php';

class DeliveryCodeDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function saveCode(int $orderId, string $code): void
    {
        $q = $this->db->prepare('UPDATE orders SET delivery_code = ?, code_validated_at = NULL WHERE order_id = ?');
        $q->execute([$code, $orderId]);
    }

    public function markValidated(int $orderId, string $at): void
    {
        $q = $this->db->prepare('UPDATE orders SET code_validated_at = ? WHERE order_id = ?');
        $q->execute([$at, $orderId]);
    }

    /** Utilizador (cliente) dono da encomenda, para lhe enviar a notificação com o código. */
    public function findClientUserId(int $orderId): ?int
    {
        $q = $this->db->prepare(
            'SELECT cp.user_id FROM orders o JOIN client_profile cp ON cp.client_id = o.client_id WHERE o.order_id = ?'
        );
        $q->execute([$orderId]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Código de uma encomenda do cliente autenticado (null se não for dele). */
    public function findForClient(int $orderId, int $clientId): ?array
    {
        $q = $this->db->prepare(
            'SELECT o.order_id, o.delivery_code, o.code_validated_at, o.order_status, o.dropoff_address, u.name AS client_name
             FROM orders o JOIN client_profile cp ON cp.client_id = o.client_id JOIN user u ON u.user_id = cp.user_id
             WHERE o.order_id = ? AND o.client_id = ?'
        );
        $q->execute([$orderId, $clientId]);
        return $q->fetch() ?: null;
    }
}
