<?php
/**
 * Camada de Lógica de Negócio (BLL) - WP2: Route Pooling & Merging.
 *
 * O estafeta escolhe várias encomendas ativas e junta-as numa só rota, feita por um dos seus veículos.
 * O servidor valida que o peso (kg) e o volume (m3) de TODAS as encomendas desse veículo
 * não ultrapassam a capacidade (o menor valor entre o veículo e o seu tipo, vehicle_type).
 * A ordem das paragens é a ordem em que o estafeta selecionou as encomendas.
 */

require_once __DIR__ . '/../dal/RouteDAL.php';
require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/AuthService.php';

class RouteService
{
    private const MAX_ORDERS = 10;

    public function merge(array $orderIds, int $vehicleId): array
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
            $totalWeight = $weight + (float) $other['weight'];
            $totalVolume = $volume + (float) $other['volume'];
            $maxWeight = (float) $vehicle['max_weight_kg'];
            $maxVolume = (float) $vehicle['max_vol_m3'];
            if ($totalWeight > $maxWeight + 0.000001 || $totalVolume > $maxVolume + 0.000001) {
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

            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return [
            'route_id'      => $targetRoute,
            'orders'        => $ids,
            'weight_kg'     => round($totalWeight, 2),
            'volume_m3'     => round($totalVolume, 3),
            'max_weight_kg' => $maxWeight,
            'max_vol_m3'    => $maxVolume,
        ];
    }
}
