<?php
/** SQL for one proximity priority window, followed by the eligible courier pool. */

require_once __DIR__ . '/Database.php';

class DispatchDAL
{
    /** Queue epoch: payment approval or a later return to dispatch after SOS. */
    private const QUEUED_AT = "GREATEST(o.created_at, pay.paid_at, COALESCE(o.status_updated_at, o.created_at))";

    /** Pagamento da encomenda aprovado (o primeiro). */
    private const PAID_JOIN = "JOIN (SELECT order_id, MIN(paid_at) AS paid_at FROM payment
                                     WHERE payment_type = 'order' AND payment_status = 'approved' GROUP BY order_id) pay
                                ON pay.order_id = o.order_id";

    /** Peso e volume declarados de cada encomenda. */
    private const TOTALS_JOIN = "LEFT JOIN (SELECT op.order_id, SUM(p.weight_kg * op.quantity) AS weight, SUM(p.volume_m3 * op.quantity) AS volume
                                           FROM order_product op JOIN product p ON p.product_id = op.product_id
                                           GROUP BY op.order_id) t ON t.order_id = o.order_id";

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Keep pending offers aligned with the configured priority window. */
    public function refreshPriorityDeadline(int $minutes, ?int $orderId = null): void
    {
        $q = $this->db->prepare("UPDATE dispatch_offer d JOIN orders o ON o.order_id = d.order_id
            SET d.expires_at = TIMESTAMPADD(MINUTE, ?, d.offered_at)
            WHERE d.response IN ('pending','declined') AND o.order_status = 'paid'
            AND d.expires_at > ?".($orderId!==null?' AND d.order_id=?':''));
        $at=(new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
        $q->execute($orderId!==null?[$minutes,$at,$orderId]:[$minutes,$at]);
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

    /** Se o estafeta ficou indisponível ou bloqueado, ou a encomenda deixou de estar paga, a proposta acaba. */
    public function releaseUnavailable(string $now): void
    {
        $this->db->prepare(
            "UPDATE dispatch_offer d
             JOIN courier_profile cp ON cp.courier_id = d.courier_id
             JOIN user u ON u.user_id=cp.user_id LEFT JOIN company c ON c.company_id=cp.company_id
             SET d.response = 'expired', d.responded_at = ?
             WHERE d.response = 'pending'
               AND (cp.is_available = 0 OR cp.blocked_at IS NOT NULL OR cp.removed_at IS NOT NULL OR cp.closed_at IS NOT NULL
                    OR cp.approval_status<>'approved' OR u.account_status<>'active' OR u.closed_at IS NOT NULL OR u.blocked_at IS NOT NULL
                    OR (cp.company_id IS NOT NULL AND (c.approval_status<>'approved' OR c.account_status<>'active' OR c.closed_at IS NOT NULL OR c.blocked_at IS NOT NULL)))"
        )->execute([$now]);

        $this->db->prepare(
            "UPDATE dispatch_offer d
             JOIN orders o ON o.order_id = d.order_id
             SET d.response = 'expired', d.responded_at = ?
             WHERE d.response = 'pending' AND o.order_status <> 'paid'"
        )->execute([$now]);
    }

    /** Paid orders which have not received their initial priority offer in this dispatch cycle. */
    public function findQueuedOrders(): array
    {
        $q = $this->db->prepare(
            "SELECT o.order_id, o.origin_lat, o.origin_long, o.service_type, " . self::QUEUED_AT . " AS queued_at,
                    COALESCE(t.weight, 0) AS total_weight_kg, COALESCE(t.volume, 0) AS total_volume_m3
             FROM orders o " . self::PAID_JOIN . " " . self::TOTALS_JOIN . "
             WHERE o.order_status = 'paid'
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer d WHERE d.order_id = o.order_id AND d.offered_at >= " . self::QUEUED_AT . ")
             ORDER BY queued_at, o.order_id"
        );
        $q->execute();
        return $q->fetchAll();
    }

    /** Bloqueia a encomenda e confirma que continua paga e sem proposta em curso. */
    public function lockOrderForOffer(int $orderId): bool
    {
        $q = $this->db->prepare("SELECT order_status FROM orders WHERE order_id = ? FOR UPDATE");
        $q->execute([$orderId]);
        if ($q->fetchColumn() !== 'paid') return false;

        $q=$this->db->prepare("SELECT 1 FROM orders o ".self::PAID_JOIN."
            JOIN dispatch_offer d ON d.order_id=o.order_id
            WHERE o.order_id=? AND d.offered_at >= ".self::QUEUED_AT." LIMIT 1");
        $q->execute([$orderId]);return !$q->fetchColumn();
    }

    /** Condições comuns a qualquer estafeta que pode receber encomendas deste regime no mês. */
    private const ELIGIBLE_COURIER = "cp.approval_status = 'approved' AND cp.is_available = 1
               AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND cp.closed_at IS NULL
               AND u.account_status = 'active' AND u.closed_at IS NULL AND u.blocked_at IS NULL
               AND (cp.company_id IS NULL OR (c.approval_status = 'approved' AND c.account_status = 'active'
                                              AND c.closed_at IS NULL AND c.blocked_at IS NULL))
               AND EXISTS (SELECT 1 FROM work_preference wp WHERE wp.courier_id = cp.courier_id
                           AND wp.month = ? AND wp.year = ? AND wp.regime_type = ?
                           AND wp.preference_id=(SELECT MAX(latest.preference_id) FROM work_preference latest WHERE latest.courier_id=wp.courier_id AND latest.month=wp.month AND latest.year=wp.year))";

    /**
     * Estafetas que podem receber a proposta prioritária, com a localização da última entrega:
     * elegíveis, sem outra proposta em curso e a quem esta encomenda ainda não foi proposta.
     */
    public function findCandidates(int $orderId, string $serviceType, int $month, int $year, string $queuedAt): array
    {
        $q = $this->db->prepare(
            "SELECT cp.courier_id, cp.current_lat, cp.current_long, cp.location_updated_at, cp.base_lat, cp.base_long,
                EXISTS(SELECT 1 FROM route active_route JOIN route_order active_order ON active_order.route_id=active_route.route_id JOIN orders active_delivery ON active_delivery.order_id=active_order.order_id
                  WHERE active_route.courier_id=cp.courier_id AND active_route.route_status IN ('initiated','in_progress')
                    AND active_delivery.order_status IN ('assigned','in_transit','failed','rto')) AS has_active_orders,
                last_drop.dest_lat AS last_lat, last_drop.dest_long AS last_lng, last_drop.status_updated_at AS last_at
             FROM courier_profile cp
             JOIN user u ON u.user_id = cp.user_id
             LEFT JOIN company c ON c.company_id = cp.company_id
             LEFT JOIN orders last_drop ON last_drop.order_id = (
                 SELECT ro.order_id FROM route_order ro JOIN route r ON r.route_id = ro.route_id
                 WHERE r.courier_id = cp.courier_id AND ro.execution_status = 'delivered'
                 ORDER BY ro.delivered_at DESC, ro.order_id DESC LIMIT 1)
             WHERE " . self::ELIGIBLE_COURIER . "
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer d WHERE d.courier_id = cp.courier_id AND d.response = 'pending')
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer d WHERE d.courier_id = cp.courier_id AND d.order_id = ? AND d.offered_at >= ?)"
        );
        $q->execute([$month, $year, $serviceType, $orderId, $queuedAt]);
        return $q->fetchAll();
    }

    /** O estafeta pode receber encomendas deste regime neste mês (disponível, aprovado, ativo)? */
    public function courierCanTake(int $courierId, string $serviceType, int $month, int $year): bool
    {
        $q = $this->db->prepare(
            "SELECT 1 FROM courier_profile cp JOIN user u ON u.user_id = cp.user_id
             LEFT JOIN company c ON c.company_id = cp.company_id
             WHERE cp.courier_id = ? AND " . self::ELIGIBLE_COURIER
        );
        $q->execute([$courierId, $month, $year, $serviceType]);
        return (bool) $q->fetchColumn();
    }

    /** Bloqueia o estafeta e confirma que continua sem proposta em curso. */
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

    /** Propostas prioritárias em curso para um estafeta (order_id => proposta). */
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

    /** First offer's deadline is the end of exclusivity for this dispatch cycle. */
    public function findOpenOrders(string $now): array
    {
        $q=$this->db->prepare("SELECT o.order_id,o.service_type,COALESCE(t.weight,0) AS total_weight_kg,
            COALESCE(t.volume,0) AS total_volume_m3 FROM orders o ".self::PAID_JOIN." ".self::TOTALS_JOIN."
            WHERE o.order_status='paid' AND
            (SELECT first_offer.expires_at FROM dispatch_offer first_offer WHERE first_offer.order_id=o.order_id
             AND first_offer.offered_at >= ".self::QUEUED_AT." ORDER BY first_offer.offer_id LIMIT 1)<=?");
        $q->execute([$now]);return $q->fetchAll();
    }
    public function isOpenToAll(int $orderId,string $now): bool
    {
        $q=$this->db->prepare("SELECT 1 FROM orders o ".self::PAID_JOIN."
            WHERE o.order_id=? AND o.order_status='paid' AND
            (SELECT first_offer.expires_at FROM dispatch_offer first_offer WHERE first_offer.order_id=o.order_id
             AND first_offer.offered_at >= ".self::QUEUED_AT." ORDER BY first_offer.offer_id LIMIT 1)<=?");
        $q->execute([$orderId,$now]);return (bool)$q->fetchColumn();
    }
    public function closeOffersForOrder(int $orderId,string $at): void
    {
        $q=$this->db->prepare("UPDATE dispatch_offer SET response='expired',responded_at=? WHERE order_id=? AND response='pending'");$q->execute([$at,$orderId]);
    }
    public function pendingOrders(): array
    {
        return $this->db->query("SELECT d.offer_id,d.courier_id,o.order_id,o.service_type,
            COALESCE(t.weight,0) AS total_weight_kg,COALESCE(t.volume,0) AS total_volume_m3
            FROM dispatch_offer d JOIN orders o ON o.order_id=d.order_id ".self::TOTALS_JOIN."
            WHERE d.response='pending' AND o.order_status='paid'")->fetchAll();
    }

    public function saveLocation(int $courierId,float $lat,float $lng,string $at): void
    {
        $q=$this->db->prepare('UPDATE courier_profile SET current_lat=?,current_long=?,location_updated_at=? WHERE courier_id=?');$q->execute([$lat,$lng,$at,$courierId]);
    }
}
