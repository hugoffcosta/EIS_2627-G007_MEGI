<?php
/**
 * Camada de Acesso a Dados (DAL) - números públicos da página inicial.
 *
 * Só contagens agregadas: nenhum dado de contas, moradas ou entregas é exposto.
 */

require_once __DIR__ . '/Database.php';

class PublicMetricsDAL
{
    /** Condições de um estafeta aprovado e ativo (com a empresa, se tiver, também ativa). */
    private const ACTIVE_COURIER = "cp.approval_status = 'approved' AND cp.account_status = 'active'
        AND cp.removed_at IS NULL AND cp.blocked_at IS NULL
        AND u.account_status = 'active' AND u.closed_at IS NULL AND u.blocked_at IS NULL
        AND (cp.company_id IS NULL OR (c.approval_status = 'approved' AND c.account_status = 'active'
                                       AND c.closed_at IS NULL AND c.blocked_at IS NULL))";

    /** Veículo aprovado e em uso na plataforma. */
    private const ACTIVE_VEHICLE = "v.approval_status = 'approved' AND v.deleted_at IS NULL AND v.blocked_at IS NULL";

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public function courierRatings(): array
    {
        return $this->db->query('SELECT COALESCE(ROUND(AVG(rev.score),1),0) AS averageCourierRating,COUNT(*) AS courierRatingCount FROM review rev JOIN courier_profile cp ON cp.courier_id=rev.courier_id')->fetch();
    }

    /** Latest submitted customer comments; no customer identity is published. */
    public function recentReviews(): array
    {
        return $this->db->query("SELECT rev.comment FROM review rev
            JOIN courier_profile cp ON cp.courier_id = rev.courier_id
            WHERE rev.comment IS NOT NULL AND TRIM(rev.comment) <> ''
            ORDER BY rev.created_at DESC, rev.review_id DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function totals(): array
    {
        return $this->db->query(
            "SELECT
               (SELECT COUNT(*) FROM orders o WHERE o.order_status = 'delivered'
                  AND EXISTS (SELECT 1 FROM proof_of_delivery pod WHERE pod.order_id = o.order_id)) AS completedDeliveries,
               (SELECT COUNT(*) FROM courier_profile cp JOIN user u ON u.user_id = cp.user_id
                  LEFT JOIN company c ON c.company_id = cp.company_id
                  WHERE " . self::ACTIVE_COURIER . ") AS approvedCarriers,
               (SELECT COUNT(*) FROM client_profile cp JOIN user u ON u.user_id = cp.user_id
                  WHERE cp.account_status = 'active' AND cp.closed_at IS NULL
                    AND u.account_status = 'active' AND u.closed_at IS NULL AND u.blocked_at IS NULL) AS registeredClients"
        )->fetch();
    }

    /** Rotas iniciadas hoje (aceites por um estafeta), exceto as canceladas. */
    public function routesBetween(string $from, string $until): int
    {
        $q = $this->db->prepare(
            "SELECT COUNT(*) FROM route
             WHERE route_status <> 'cancelled' AND COALESCE(accepted_at, created_at) >= ? AND COALESCE(accepted_at, created_at) < ?"
        );
        $q->execute([$from, $until]);
        return (int) $q->fetchColumn();
    }

    /**
     * Por tipo de veículo: quantos veículos aprovados existem e quantos estafetas ativos
     * os podem conduzir (veículo próprio ou da sua empresa).
     */
    public function fleetByType(): array
    {
        return $this->db->query(
            "SELECT vt.type_name,
                    (SELECT COUNT(*) FROM vehicle v WHERE v.type_name = vt.type_name AND " . self::ACTIVE_VEHICLE . ") AS vehicles,
                    (SELECT COUNT(DISTINCT cp.courier_id)
                       FROM courier_profile cp
                       JOIN user u ON u.user_id = cp.user_id
                       LEFT JOIN company c ON c.company_id = cp.company_id
                       JOIN vehicle v ON v.type_name = vt.type_name AND " . self::ACTIVE_VEHICLE . "
                        AND (EXISTS (SELECT 1 FROM courier_vehicle cv WHERE cv.vehicle_id = v.vehicle_id
                                     AND cv.courier_id = cp.courier_id AND cv.is_active = 1)
                             OR (cp.company_id IS NOT NULL AND v.company_id = cp.company_id))
                      WHERE " . self::ACTIVE_COURIER . ") AS couriers
             FROM vehicle_type vt
             ORDER BY vt.max_weight_kg, vt.type_name"
        )->fetchAll();
    }
}
