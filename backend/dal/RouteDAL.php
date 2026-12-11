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
            "SELECT o.order_id, o.order_status, o.courier_phase, r.route_id, r.route_status,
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

    /** Use the approved vehicle's capacity; type values are defaults only. */
    public function lockVehicleCapacity(int $vehicleId): ?array
    {
        $q = $this->db->prepare(
            "SELECT v.vehicle_id, v.type_name, v.license_plate, v.approval_status, v.operational_status,
                    COALESCE(v.max_weight_kg, vt.max_weight_kg) AS max_weight_kg,
                    COALESCE(v.max_vol_m3, vt.max_vol_m3) AS max_vol_m3
             FROM vehicle v JOIN vehicle_type vt ON vt.type_name = v.type_name
             WHERE v.vehicle_id = ? FOR UPDATE"
        );
        $q->execute([$vehicleId]);
        return $q->fetch() ?: null;
    }

    /** Carga das outras encomendas ativas que já seguem neste veículo (fora das que vão ser juntadas). */
    public function otherLoadOnVehicle(int $vehicleId, array $excludeOrderIds, bool $onboardOnly=false): array
    {
        $marks = implode(',', array_fill(0, count($excludeOrderIds), '?'));
        $onboard=$onboardOnly?" AND (o.courier_phase IN ('picked_up','in_transit','delivery_day','rto') OR o.order_status='rto' OR (o.courier_phase IS NULL AND o.order_status='in_transit')) ":'';
        $q = $this->db->prepare(
            "SELECT COALESCE(SUM(COALESCE(o.actual_weight_kg, t.weight)), 0) AS weight,
                    COALESCE(SUM(t.volume), 0) AS volume, COUNT(*) AS order_count
             FROM orders o
             LEFT JOIN (SELECT op.order_id, SUM(p.weight_kg * op.quantity) AS weight, SUM(p.volume_m3 * op.quantity) AS volume
                   FROM order_product op JOIN product p ON p.product_id = op.product_id GROUP BY op.order_id) t
               ON t.order_id = o.order_id
             WHERE o.order_status IN ('assigned', 'in_transit', 'rto')
               $onboard
               AND o.order_id NOT IN ($marks)
               AND EXISTS (SELECT 1 FROM route_order ro
                           JOIN route r ON r.route_id = ro.route_id
                           JOIN route_vehicle rv ON rv.route_id = r.route_id AND rv.end_time IS NULL
                           WHERE ro.order_id = o.order_id AND rv.vehicle_id = ?
                             AND r.route_id = (SELECT MAX(current_ro.route_id) FROM route_order current_ro WHERE current_ro.order_id=o.order_id)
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

    public function optimizationRoute(int $routeId): ?array
    {
        $q=$this->db->prepare('SELECT * FROM route WHERE route_id=? FOR UPDATE');$q->execute([$routeId]);return $q->fetch()?:null;
    }

    public function optimizationOrders(int $routeId): array
    {
        $q=$this->db->prepare("SELECT o.order_id,o.order_status,o.courier_phase,o.status_updated_at,
            o.pickup_address,o.dropoff_address,o.origin_lat,o.origin_long,o.dest_lat,o.dest_long,
            ro.delivered_at,ro.execution_status,
            COALESCE(o.actual_weight_kg,t.weight,0) AS weight_kg,COALESCE(t.volume,0) AS volume_m3,
            (SELECT MIN(e.created_at) FROM order_event e WHERE e.order_id=o.order_id AND e.courier_id=r.courier_id
             AND e.phase IN ('picked_up','in_transit','delivery_day','completed') AND e.created_at>=COALESCE(
             (SELECT MAX(initial.created_at) FROM order_event initial WHERE initial.order_id=o.order_id
              AND initial.courier_id=r.courier_id AND initial.phase='initiated'),r.created_at)) AS picked_at
            FROM route_order ro JOIN route r ON r.route_id=ro.route_id JOIN orders o ON o.order_id=ro.order_id
            LEFT JOIN (SELECT op.order_id,SUM(p.weight_kg*op.quantity) AS weight,SUM(p.volume_m3*op.quantity) AS volume
                       FROM order_product op JOIN product p ON p.product_id=op.product_id GROUP BY op.order_id)t ON t.order_id=o.order_id
            WHERE ro.route_id=? AND ro.route_id=(SELECT MAX(current_ro.route_id) FROM route_order current_ro WHERE current_ro.order_id=o.order_id)
            ORDER BY o.order_id");$q->execute([$routeId]);return $q->fetchAll();
    }

    public function optimizationVehicle(int $routeId): ?array
    {
        $q=$this->db->prepare('SELECT vehicle_id FROM route_vehicle WHERE route_id=? AND end_time IS NULL ORDER BY start_time DESC LIMIT 1');
        $q->execute([$routeId]);$id=$q->fetchColumn();return $id===false?null:$this->lockVehicleCapacity((int)$id);
    }

    public function saveOptimization(int $routeId,array $plan,string $signature): void
    {
        $q=$this->db->prepare('UPDATE route SET distance_km=?,optimization_json=?,optimization_signature=?,optimized_at=NOW() WHERE route_id=?');
        $q->execute([$plan['distance_km'],json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION),$signature,$routeId]);
        $clear=$this->db->prepare('UPDATE route_order SET pickup_order=NULL,delivery_order=NULL WHERE route_id=?');$clear->execute([$routeId]);
        $order=[];$positions=[];
        foreach($plan['stops']as$index=>$stop){$id=(int)$stop['order_id'];$positions[$id][$stop['kind']]=$index+1;if(!isset($order[$id]))$order[$id]=count($order)+1;}
        $q=$this->db->prepare('UPDATE route_order SET pickup_order=?,delivery_order=?,stop_sequence=? WHERE route_id=? AND order_id=?');
        foreach($positions as$id=>$parts)$q->execute([$parts['pickup']??null,$parts['dropoff']??null,$order[$id],$routeId,$id]);
    }
}
