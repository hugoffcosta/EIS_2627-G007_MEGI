<?php
/**
 * Camada de Lógica de Negócio (BLL) - WP2: Route Pooling & Merging.
 *
 * O estafeta escolhe várias encomendas ativas e junta-as numa só rota, feita por um dos seus veículos.
 * O servidor valida que o peso (kg) e o volume (m3) de TODAS as encomendas desse veículo
 * não ultrapassam a capacidade aprovada do veículo (vehicle_type fornece apenas os valores por defeito).
 * A ordem das paragens é a ordem em que o estafeta selecionou as encomendas.
 */

require_once __DIR__ . '/../dal/RouteDAL.php';
require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/RouteOptimizationService.php';

class RouteService
{
    private const MAX_ORDERS = 10;
    private RouteOptimizationService $optimizer;
    public function __construct(?RouteOptimizationService $optimizer=null){$this->optimizer=$optimizer??new RouteOptimizationService();}


    public function merge(array $orderIds, int $vehicleId): array
    {
        return $this->combine($orderIds, $vehicleId, true);
    }

    /** Same database calculations and ownership checks as merge, without changing routes. */
    public function preview(array $orderIds, int $vehicleId): array
    {
        return $this->combine($orderIds, $vehicleId, false);
    }

    private function combine(array $orderIds, int $vehicleId, bool $apply): array
    {
        $session = AuthService::requireRole('courier');
        $courierId = (int) $session['courier_id'];

        $ids = [];
        foreach ($orderIds as $id) {
            $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) throw new InvalidArgumentException('Choose valid orders.');
            if (!in_array($id, $ids, true)) $ids[] = $id;
        }
        if (count($ids) < 2) throw new InvalidArgumentException('Select at least two active orders to combine.');
        if (count($ids) > self::MAX_ORDERS) throw new InvalidArgumentException('A route can have at most ' . self::MAX_ORDERS . ' orders.');

        $dal = new RouteDAL();
        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');

        Database::beginTransaction();
        try {
            $rows = $dal->lockActiveOrders($courierId, $ids);
            if (count($rows) !== count($ids)) {
                throw new DomainException('Only your own active orders can be combined.');
            }
            // Existing members of the target route remain on it; include them in preview and capacity checks.
            $targetId=0;foreach($rows as$row)if((int)$row['order_id']===$ids[0])$targetId=(int)$row['route_id'];
            foreach($dal->optimizationOrders($targetId)as$row){
                $id=(int)$row['order_id'];
                if(in_array($row['order_status'],['assigned','in_transit'],true)&&!in_array($id,$ids,true))$ids[]=$id;
            }
            if(count($ids)>self::MAX_ORDERS)throw new InvalidArgumentException('A route can have at most '.self::MAX_ORDERS.' active orders.');
            $rows=$dal->lockActiveOrders($courierId,$ids);
            if(count($rows)!==count($ids))throw new DomainException('The route changed. Reload your orders before combining.');
            $byId = [];
            $weight = $volume = 0.0;
            foreach ($rows as $row) {
                if (!in_array($row['order_status'], ['assigned', 'in_transit'], true)) {
                    throw new DomainException("ORD-{$row['order_id']} cannot be combined in its current status (RTO or finished).");
                }
                if (!in_array($row['route_status'], ['initiated', 'in_progress'], true)) {
                    throw new DomainException("ORD-{$row['order_id']} is not on an active route.");
                }
                if ((int) $row['has_sos']) {
                    throw new DomainException("ORD-{$row['order_id']} has an open SOS and must be resolved by staff first.");
                }
                $byId[(int) $row['order_id']] = $row;
                $weight += (float) $row['weight_kg'];
                $volume += (float) $row['volume_m3'];
            }

            // O veículo tem de ser do estafeta (ou da empresa dele) e estar aprovado
            $allowed = array_map('intval', array_column((new OrderDAL())->findFleet($courierId), 'vehicle_id'));
            $vehicle = $dal->lockVehicleCapacity($vehicleId);
            if ($vehicle === null || !in_array($vehicleId, $allowed, true) || $vehicle['approval_status'] !== 'approved'
                || !in_array($vehicle['operational_status'], ['available', 'in_use'], true)) {
                throw new DomainException('Choose an approved vehicle assigned to you or your company.');
            }

            // Validação da capacidade: encomendas juntadas + outras que já seguem neste veículo
            $other = $dal->otherLoadOnVehicle($vehicleId, $ids);
            $aboard = $dal->otherLoadOnVehicle($vehicleId, $ids, true);
            $totalWeight = $weight + (float) $other['weight'];
            $totalVolume = $volume + (float) $other['volume'];
            $maxWeight = (float) $vehicle['max_weight_kg'];
            $maxVolume = (float) $vehicle['max_vol_m3'];
            if ($maxWeight <= 0 || $maxVolume <= 0) {
                throw new DomainException('The selected vehicle has no valid registered capacity. Contact staff.');
            }
            // Pending pickups need not all be on board simultaneously: deliveries can free capacity.
            $onboardWeight=(float)$aboard['weight'];$onboardVolume=(float)$aboard['volume'];$fits=true;
            foreach($rows as$row){
                if(in_array($row['courier_phase'],['picked_up','in_transit','delivery_day','completed','rto'],true)){
                    $onboardWeight+=(float)$row['weight_kg'];$onboardVolume+=(float)$row['volume_m3'];
                }
                if((float)$row['weight_kg']+(float)$aboard['weight']>$maxWeight+1e-6||(float)$row['volume_m3']+(float)$aboard['volume']>$maxVolume+1e-6)$fits=false;
            }
            $fits=$fits&&$onboardWeight<=$maxWeight+1e-6&&$onboardVolume<=$maxVolume+1e-6;
            $capacity = [
                'orders' => $ids, 'selected_weight_kg' => round($weight, 3), 'selected_volume_m3' => round($volume, 6),
                'other_weight_kg' => round((float) $other['weight'], 3), 'other_volume_m3' => round((float) $other['volume'], 6),
                'other_order_count' => (int) $other['order_count'], 'weight_kg' => round($totalWeight, 3),
                'volume_m3' => round($totalVolume, 6), 'max_weight_kg' => $maxWeight, 'max_vol_m3' => $maxVolume,
                'fits' => $fits,
            ];
            if (!$apply) {
                if($fits){
                    $previewRows=[];$routeIds=array_unique(array_column($rows,'route_id'));
                    foreach($routeIds as$id)foreach($dal->optimizationOrders((int)$id)as$row)if((int)$id===$targetId||in_array((int)$row['order_id'],$ids,true))$previewRows[]=$row;
                    $plan=$this->optimizer->buildPlan($previewRows,[
                        'max_weight_kg'=>$maxWeight,'max_vol_m3'=>$maxVolume,
                        'reserved_weight_kg'=>(float)$aboard['weight'],'reserved_volume_m3'=>(float)$aboard['volume']],$ids,'recommended');
                    $capacity['route_plan']=$plan;
                }
                Database::commit();
                return $capacity;
            }
            if (!$fits) {
                throw new DomainException(sprintf(
                    'Vehicle %s cannot carry this route: %.2f kg / %.3f m3 needed, limit %.2f kg / %.3f m3.',
                    $vehicle['license_plate'], $totalWeight, $totalVolume, $maxWeight, $maxVolume
                ));
            }

            // A rota da primeira encomenda escolhida passa a ser a rota única
            $targetRoute = (int) $byId[$ids[0]]['route_id'];
            $oldRoutes = [];
            foreach ($ids as $position => $id) {
                $from = (int) $byId[$id]['route_id'];
                $dal->moveOrder($id, $from, $targetRoute, $position + 1);
                if ($from !== $targetRoute) $oldRoutes[$from] = true;
            }
            foreach (array_keys($oldRoutes) as $routeId) {
                $dal->deleteIfEmpty($routeId);
            }
            $dal->setRouteVehicle($targetRoute, $vehicleId, $now);
            $dal->refreshRouteStatus($targetRoute, $now);
            $optimizer=$this->optimizer;
            $plan=$optimizer->optimizeRoute($targetRoute,true,$ids,'recommended');
            foreach(array_keys($oldRoutes)as$routeId)$optimizer->optimizeRoute((int)$routeId,true);

            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return [
            'route_id'      => $targetRoute,
            'route_plan'    => $plan,
        ] + $capacity;
    }
}
