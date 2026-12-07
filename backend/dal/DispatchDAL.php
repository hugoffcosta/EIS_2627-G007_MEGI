<?php
/**
 * Camada de Acesso a Dados (DAL) - WP3: fila de despacho (tabela dispatch_offer).
 *
 * Só SQL. A escolha do estafeta mais próximo e as regras dos 60 segundos
 * estão em DispatchService.
 */

require_once __DIR__ . '/Database.php';

class DispatchDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Propostas sem resposta cujo prazo acabou passam a 'expired'. */
    public function expireOverdue(string $now): void
    {
        $q = $this->db->prepare(
            "UPDATE dispatch_offer SET response = 'expired', responded_at = expires_at
             WHERE response = 'pending' AND expires_at <= ?"
        );
        $q->execute([$now]);
    }

    /** Se o estafeta ficou indisponível ou bloqueado, a proposta passa para o seguinte. */
    public function releaseUnavailable(string $now): void
    {
        $this->db->prepare(
            "UPDATE dispatch_offer d
             JOIN courier_profile cp ON cp.courier_id = d.courier_id
             SET d.response = 'expired', d.responded_at = ?
             WHERE d.response = 'pending'
               AND (cp.is_available = 0 OR cp.blocked_at IS NOT NULL OR cp.removed_at IS NOT NULL OR cp.closed_at IS NOT NULL)"
        )->execute([$now]);

        // Encomendas que deixaram de estar pagas (canceladas, devolvidas à fila, etc.)
        $this->db->prepare(
            "UPDATE dispatch_offer d
             JOIN orders o ON o.order_id = d.order_id
             SET d.response = 'expired', d.responded_at = ?
             WHERE d.response = 'pending' AND o.order_status <> 'paid'"
        )->execute([$now]);
    }

    /**
     * Encomendas pagas (com pagamento aprovado) que ainda não têm proposta em curso.
     * As mais antigas primeiro, para ninguém ficar esquecido na fila.
     */
    public function findOrdersWaitingForOffer(): array
    {
        return $this->db->query(
            "SELECT o.order_id, o.origin_lat, o.origin_long, o.service_type,
                    COALESCE(t.weight, 0) AS total_weight_kg, COALESCE(t.volume, 0) AS total_volume_m3
             FROM orders o
             LEFT JOIN (
                 SELECT op.order_id, SUM(p.weight_kg * op.quantity) AS weight, SUM(p.volume_m3 * op.quantity) AS volume
                 FROM order_product op JOIN product p ON p.product_id = op.product_id
                 GROUP BY op.order_id
             ) t ON t.order_id = o.order_id
             WHERE o.order_status = 'paid'
               AND EXISTS (SELECT 1 FROM payment p WHERE p.order_id = o.order_id
                           AND p.payment_type = 'order' AND p.payment_status = 'approved')
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer d WHERE d.order_id = o.order_id AND d.response = 'pending')
             ORDER BY o.order_id"
        )->fetchAll();
    }

    /** Bloqueia a encomenda e confirma que continua paga e sem proposta em curso. */
    public function lockOrderForOffer(int $orderId): bool
    {
        $q = $this->db->prepare("SELECT order_status FROM orders WHERE order_id = ? FOR UPDATE");
        $q->execute([$orderId]);
        if ($q->fetchColumn() !== 'paid') return false;

        $q = $this->db->prepare("SELECT 1 FROM dispatch_offer WHERE order_id = ? AND response = 'pending'");
        $q->execute([$orderId]);
        return !$q->fetchColumn();
    }

    /**
     * Estafetas que podem receber a proposta, com a localização da última entrega (dest_lat/dest_long).
     *   - aprovados, ativos, disponíveis e com a empresa (se tiverem) ativa
     *   - com o regime do mês (Standard/Express) igual ao da encomenda
     *   - sem outra proposta em curso
     *   - que não recusaram nem deixaram expirar esta encomenda há menos de $cooldownSince
     */
    public function findCandidates(int $orderId, string $serviceType, int $month, int $year, string $cooldownSince): array
    {
        $q = $this->db->prepare(
            "SELECT cp.courier_id, last_drop.dest_lat AS last_lat, last_drop.dest_long AS last_lng
             FROM courier_profile cp
             JOIN user u ON u.user_id = cp.user_id
             LEFT JOIN company c ON c.company_id = cp.company_id
             LEFT JOIN orders last_drop ON last_drop.order_id = (
                 SELECT ro.order_id FROM route_order ro JOIN route r ON r.route_id = ro.route_id
                 WHERE r.courier_id = cp.courier_id AND ro.execution_status = 'delivered'
                 ORDER BY ro.delivered_at DESC, ro.order_id DESC LIMIT 1)
             WHERE cp.approval_status = 'approved' AND cp.is_available = 1
               AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND cp.closed_at IS NULL
               AND u.account_status = 'active' AND u.closed_at IS NULL AND u.blocked_at IS NULL
               AND (cp.company_id IS NULL OR (c.approval_status = 'approved' AND c.account_status = 'active'
                                              AND c.closed_at IS NULL AND c.blocked_at IS NULL))
               AND EXISTS (SELECT 1 FROM work_preference wp WHERE wp.courier_id = cp.courier_id
                           AND wp.month = ? AND wp.year = ? AND wp.regime_type = ?)
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer d WHERE d.courier_id = cp.courier_id AND d.response = 'pending')
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer d WHERE d.courier_id = cp.courier_id AND d.order_id = ?
                               AND d.response IN ('declined', 'expired') AND d.responded_at > ?)"
        );
        $q->execute([$month, $year, $serviceType, $orderId, $cooldownSince]);
        return $q->fetchAll();
    }

    /** Bloqueia o estafeta e confirma que continua sem proposta em curso (evita duas propostas em simultâneo). */
    public function lockCourierFree(int $courierId): bool
    {
        $q = $this->db->prepare('SELECT courier_id FROM courier_profile WHERE courier_id = ? FOR UPDATE');
        $q->execute([$courierId]);
        if (!$q->fetchColumn()) return false;

        $q = $this->db->prepare("SELECT 1 FROM dispatch_offer WHERE courier_id = ? AND response = 'pending'");
        $q->execute([$courierId]);
        return !$q->fetchColumn();
    }

    public function createOffer(int $orderId, int $courierId, ?float $distanceKm, string $offeredAt, string $expiresAt): void
    {
        $q = $this->db->prepare(
            "INSERT INTO dispatch_offer (order_id, courier_id, distance_km, offered_at, expires_at, response)
             VALUES (?, ?, ?, ?, ?, 'pending')"
        );
        $q->execute([$orderId, $courierId, $distanceKm, $offeredAt, $expiresAt]);
    }

    /** Propostas em curso para um estafeta (order_id => proposta). */
    public function findPendingForCourier(int $courierId, string $now): array
    {
        $q = $this->db->prepare(
            "SELECT offer_id, order_id, distance_km, offered_at, expires_at
             FROM dispatch_offer
             WHERE courier_id = ? AND response = 'pending' AND expires_at > ?"
        );
        $q->execute([$courierId, $now]);
        $offers = [];
        foreach ($q->fetchAll() as $offer) {
            $offers[(int) $offer['order_id']] = $offer;
        }
        return $offers;
    }

    /** A proposta válida deste estafeta para esta encomenda (bloqueada para a resposta). */
    public function lockPendingOffer(int $orderId, int $courierId, string $now): ?array
    {
        $q = $this->db->prepare(
            "SELECT offer_id, expires_at FROM dispatch_offer
             WHERE order_id = ? AND courier_id = ? AND response = 'pending' AND expires_at > ?
             ORDER BY offer_id DESC LIMIT 1 FOR UPDATE"
        );
        $q->execute([$orderId, $courierId, $now]);
        return $q->fetch() ?: null;
    }

    public function respond(int $offerId, string $response, string $at): void
    {
        $q = $this->db->prepare(
            "UPDATE dispatch_offer SET response = ?, responded_at = ? WHERE offer_id = ? AND response = 'pending'"
        );
        $q->execute([$response, $at, $offerId]);
    }
}
