<?php
/**
 * Camada de Acesso a Dados (DAL) - WP2: Route Pooling & Merging (1:N rota-encomendas).
 *
 * Só SQL. As validações (dono, estado, capacidade do veículo) estão em RouteService.
 */

require_once __DIR__ . '/Database.php';

class RouteDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Encomendas ativas do estafeta, bloqueadas para a junção: rota atual, estado,
     * peso/volume declarados e se a rota tem um SOS aberto.
     */
    public function lockActiveOrders(int $courierId, array $orderIds): array
    {
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $q = $this->db->prepare(
            "SELECT o.order_id, o.order_status, r.route_id, r.route_status,
                    COALESCE(o.actual_weight_kg, t.weight, 0) AS weight_kg, COALESCE(t.volume, 0) AS volume_m3,
                    EXISTS (SELECT 1 FROM sos_incident s WHERE s.route_id = r.route_id AND s.status IN ('open','in_progress')) AS has_sos
             FROM orders o
             JOIN route_order ro ON ro.order_id = o.order_id
             JOIN route r ON r.route_id = ro.route_id
             LEFT JOIN (SELECT op.order_id, SUM(p.weight_kg * op.quantity) AS weight, SUM(p.volume_m3 * op.quantity) AS volume
                        FROM order_product op JOIN product p ON p.product_id = op.product_id GROUP BY op.order_id) t
                    ON t.order_id = o.order_id
             WHERE o.order_id IN ($marks)
               AND r.courier_id = ?
               AND r.route_id = (SELECT MAX(ro2.route_id) FROM route_order ro2 WHERE ro2.order_id = o.order_id)
               AND ro.execution_status = 'pending'
             ORDER BY o.order_id
             FOR UPDATE"
        );
        $q->execute([...$orderIds, $courierId]);
        return $q->fetchAll();
    }

    /** Capacidade do veículo: o menor valor entre o veículo e o seu tipo (vehicle_type). */
    public function lockVehicleCapacity(int $vehicleId): ?array
    {
        $q = $this->db->prepare(
            "SELECT v.vehicle_id, v.type_name, v.license_plate, v.approval_status, v.operational_status,
                    LEAST(COALESCE(v.max_weight_kg, vt.max_weight_kg), vt.max_weight_kg) AS max_weight_kg,
                    LEAST(COALESCE(v.max_vol_m3, vt.max_vol_m3), vt.max_vol_m3) AS max_vol_m3
             FROM vehicle v JOIN vehicle_type vt ON vt.type_name = v.type_name
             WHERE v.vehicle_id = ? FOR UPDATE"
        );
        $q->execute([$vehicleId]);
        return $q->fetch() ?: null;
    }

    /** Carga das outras encomendas ativas que já seguem neste veículo (fora das que vão ser juntadas). */
    public function otherLoadOnVehicle(int $vehicleId, array $excludeOrderIds): array
    {
        $marks = implode(',', array_fill(0, count($excludeOrderIds), '?'));
        $q = $this->db->prepare(
            "SELECT COALESCE(SUM(COALESCE(o.actual_weight_kg, t.weight)), 0) AS weight, COALESCE(SUM(t.volume), 0) AS volume
             FROM orders o
             JOIN (SELECT op.order_id, SUM(p.weight_kg * op.quantity) AS weight, SUM(p.volume_m3 * op.quantity) AS volume
                   FROM order_product op JOIN product p ON p.product_id = op.product_id GROUP BY op.order_id) t
               ON t.order_id = o.order_id
             WHERE o.order_status IN ('assigned', 'in_transit', 'rto')
               AND o.order_id NOT IN ($marks)
               AND EXISTS (SELECT 1 FROM route_order ro
                           JOIN route r ON r.route_id = ro.route_id
                           JOIN route_vehicle rv ON rv.route_id = r.route_id AND rv.end_time IS NULL
                           WHERE ro.order_id = o.order_id AND rv.vehicle_id = ?
                             AND ro.execution_status = 'pending' AND r.route_status IN ('initiated', 'in_progress'))"
        );
        $q->execute([...$excludeOrderIds, $vehicleId]);
        return $q->fetch();
    }

    /** Passa a encomenda para a rota de destino, na posição indicada. */
    public function moveOrder(int $orderId, int $fromRouteId, int $toRouteId, int $sequence): void
    {
        if ($fromRouteId === $toRouteId) {
            $q = $this->db->prepare('UPDATE route_order SET stop_sequence = ? WHERE route_id = ? AND order_id = ?');
            $q->execute([$sequence, $toRouteId, $orderId]);
            return;
        }
        $q = $this->db->prepare('UPDATE route_order SET route_id = ?, stop_sequence = ? WHERE route_id = ? AND order_id = ?');
        $q->execute([$toRouteId, $sequence, $fromRouteId, $orderId]);
    }

    /** Uma rota que ficou sem encomendas deixa de existir (o veículo associado é apagado em cascata). */
    public function deleteIfEmpty(int $routeId): void
    {
        $q = $this->db->prepare('DELETE FROM route WHERE route_id = ? AND NOT EXISTS (SELECT 1 FROM route_order ro WHERE ro.route_id = ?)');
        $q->execute([$routeId, $routeId]);
    }

    /** Define o veículo que faz a rota. */
    public function setRouteVehicle(int $routeId, int $vehicleId, string $at): void
    {
        $q = $this->db->prepare('DELETE FROM route_vehicle WHERE route_id = ?');
        $q->execute([$routeId]);
        $q = $this->db->prepare('INSERT INTO route_vehicle (route_id, vehicle_id, start_time) VALUES (?, ?, ?)');
        $q->execute([$routeId, $vehicleId, $at]);
    }

    /** Se alguma encomenda da rota já saiu da origem, a rota está em curso. */
    public function refreshRouteStatus(int $routeId, string $at): void
    {
        $q = $this->db->prepare(
            "UPDATE route r SET r.route_status = IF(EXISTS (SELECT 1 FROM route_order ro JOIN orders o ON o.order_id = ro.order_id
                                                           WHERE ro.route_id = r.route_id AND o.order_status = 'in_transit'),
                                                    'in_progress', r.route_status),
                                r.started_at = COALESCE(r.started_at, ?)
             WHERE r.route_id = ?"
        );
        $q->execute([$at, $routeId]);
    }
}
