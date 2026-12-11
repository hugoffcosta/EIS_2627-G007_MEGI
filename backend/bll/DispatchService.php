<?php
/**
 * Camada de Lógica de Negócio (BLL) - WP3: Dynamic Dispatch Queue & Proximity Allocation.
 *
 * A partir do momento em que o cliente cria a encomenda há uma janela de 5 minutos
 * (a encomenda só é proposta depois de paga, WP1):
 *   1. Durante esses 5 minutos, a encomenda é proposta APENAS ao estafeta disponível mais próximo
 *      do ponto de recolha (a localização de um estafeta é o destino da última entrega que fez).
 *      Se ele recusar, passa ao seguinte mais próximo, com o tempo que ainda resta da janela.
 *   2. Quando os 5 minutos acabam sem ninguém aceitar, a encomenda fica aberta a TODOS os estafetas
 *      elegíveis (regime do mês igual ao da encomenda e veículo com capacidade): o primeiro a aceitar fica com ela.
 *
 * Não há tarefas agendadas no servidor: a fila avança sempre que um estafeta pede
 * as suas propostas (a página do estafeta faz esse pedido de 5 em 5 segundos).
 */

require_once __DIR__ . '/../dal/DispatchDAL.php';
require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../dal/PricingDAL.php';

class DispatchService
{
    private function priorityMinutes(): int
    {
        $value = (int) ((new PricingDAL())->current()['priority_offer_timeout_minutes'] ?? 5);
        return $value > 0 ? $value : 5;
    }
    private const EARTH_RADIUS_KM = 6371;

    private DispatchDAL $dal;
    private OrderDAL $orders;

    public function __construct()
    {
        $this->dal = new DispatchDAL();
        $this->orders = new OrderDAL();
    }

    // ------------------------------------------------------------------
    // FILA DE DESPACHO
    // ------------------------------------------------------------------

    /** Fecha as propostas expiradas e propõe ao mais próximo as encomendas ainda dentro da janela. */
    public function run(): void
    {
        $now = $this->now();
        $this->dal->refreshPriorityDeadline($this->priorityMinutes());
        $this->dal->expireOverdue($now->format('Y-m-d H:i:s'));
        $this->dal->releaseUnavailable($now->format('Y-m-d H:i:s'));

        foreach ($this->dal->findOrdersInPriorityWindow($this->windowStart($now)) as $order) {
            Database::beginTransaction();
            try {
                if ($this->dal->lockOrderForOffer((int) $order['order_id'])) {
                    $this->offerToNearest($order, $now);
                }
                Database::commit();
            } catch (Throwable $e) {
                Database::rollBack();
                error_log('Dispatch ORD-' . $order['order_id'] . ': ' . $e->getMessage());
            }
        }
    }

    /** Escolhe o estafeta elegível mais próximo da recolha; a proposta dura até ao fim da janela de 5 minutos. */
    private function offerToNearest(array $order, DateTimeImmutable $now): void
    {
        $expires = (new DateTimeImmutable($order['queued_at'], $now->getTimezone()))->modify('+' . $this->priorityMinutes() . ' minutes');
        if ($expires <= $now) {
            return;   // a janela acabou entretanto: a encomenda fica aberta a todos
        }

        $candidates = $this->dal->findCandidates(
            (int) $order['order_id'], $order['service_type'], (int) $now->format('n'), (int) $now->format('Y')
        );
        foreach ($candidates as &$courier) {
            $courier['distance_km'] = $courier['last_lat'] === null ? null : $this->distanceKm(
                (float) $courier['last_lat'], (float) $courier['last_lng'],
                (float) $order['origin_lat'], (float) $order['origin_long']
            );
        }
        unset($courier);

        // Mais próximo primeiro. Quem ainda não fez nenhuma entrega não tem localização e fica no fim.
        usort($candidates, function (array $a, array $b): int {
            if ($a['distance_km'] === null || $b['distance_km'] === null) {
                return ($a['distance_km'] === null) <=> ($b['distance_km'] === null) ?: $a['courier_id'] <=> $b['courier_id'];
            }
            return $a['distance_km'] <=> $b['distance_km'] ?: $a['courier_id'] <=> $b['courier_id'];
        });

        foreach ($candidates as $courier) {
            $courierId = (int) $courier['courier_id'];
            if (!$this->hasVehicleFor($courierId, (float) $order['total_weight_kg'], (float) $order['total_volume_m3'])) {
                continue;
            }
            if (!$this->dal->lockCourierFree($courierId)) {
                continue;
            }
            $this->dal->createOffer(
                (int) $order['order_id'], $courierId,
                $courier['distance_km'] === null ? null : round($courier['distance_km'], 2),
                $now->format('Y-m-d H:i:s'), $expires->format('Y-m-d H:i:s')
            );
            return;
        }
        // Nenhum estafeta elegível de momento: volta a tentar no próximo pedido; no fim da janela fica aberta a todos.
    }

    /** O estafeta tem pelo menos um veículo aprovado com capacidade livre para esta encomenda? */
    private function hasVehicleFor(int $courierId, float $weight, float $volume): bool
    {
        foreach ($this->orders->findFleet($courierId) as $vehicle) {
            if ($vehicle['approval_status'] !== 'approved' || !in_array($vehicle['operational_status'], ['available', 'in_use'], true)) {
                continue;
            }
            $load = $this->orders->findVehicleLoad((int) $vehicle['vehicle_id']);
            if ((float) $load['weight'] + $weight <= (float) $vehicle['max_weight_kg'] + 0.000001
                && (float) $load['volume'] + $volume <= (float) $vehicle['max_vol_m3'] + 0.000001) {
                return true;
            }
        }
        return false;
    }

    /** Distância em linha reta (fórmula de Haversine), em km. */
    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return self::EARTH_RADIUS_KM * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    // ------------------------------------------------------------------
    // ESTAFETA
    // ------------------------------------------------------------------

    /**
     * Avança a fila e devolve o que o estafeta pode ver (order_id => dados):
     *   - as propostas prioritárias que lhe foram feitas (com os segundos que faltam);
     *   - as encomendas abertas a todos para as quais tem regime e capacidade.
     */
    public function offersForCourier(int $courierId): array
    {
        $this->run();
        $now = $this->now();
        $result = [];

        foreach ($this->dal->findPendingForCourier($courierId, $now->format('Y-m-d H:i:s')) as $orderId => $offer) {
            $expires = new DateTimeImmutable($offer['expires_at'], $now->getTimezone());
            $result[$orderId] = [
                'offer_id'     => (int) $offer['offer_id'],
                'distance_km'  => $offer['distance_km'],
                'seconds_left' => max(0, $expires->getTimestamp() - $now->getTimestamp()),
                'open_to_all'  => false,
            ];
        }

        $month = (int) $now->format('n');
        $year = (int) $now->format('Y');
        $canTake = [];
        foreach ($this->dal->findOpenOrders($this->windowStart($now)) as $order) {
            $id = (int) $order['order_id'];
            if (isset($result[$id])) continue;
            $type = $order['service_type'];
            $canTake[$type] ??= $this->dal->courierCanTake($courierId, $type, $month, $year);
            if ($canTake[$type] && $this->hasVehicleFor($courierId, (float) $order['total_weight_kg'], (float) $order['total_volume_m3'])) {
                $result[$id] = ['offer_id' => null, 'distance_km' => null, 'seconds_left' => null, 'open_to_all' => true];
            }
        }
        return $result;
    }

    /**
     * Usado por OrderService::accept() dentro da sua transação.
     * Aceita se o estafeta tem a proposta prioritária em curso, ou se a encomenda já está aberta a todos.
     */
    public function acceptOffer(int $orderId, int $courierId, string $serviceType): void
    {
        $now = $this->now();
        $at = $now->format('Y-m-d H:i:s');

        $this->dal->refreshPriorityDeadline($this->priorityMinutes());
        $offer = $this->dal->lockPendingOffer($orderId, $courierId, $at);
        if ($offer !== null) {
            $this->dal->respond((int) $offer['offer_id'], 'accepted', $at);
            return;
        }
        if (!$this->dal->isOpenToAll($orderId, $this->windowStart($now))) {
            throw new DomainException('This order is reserved for the nearest courier during its first ' . $this->priorityMinutes() . ' minutes.');
        }
        if (!$this->dal->courierCanTake($courierId, $serviceType, (int) $now->format('n'), (int) $now->format('Y'))) {
            throw new DomainException('Go available and use the work mode of this order to accept it.');
        }
        $this->dal->closeOffersForOrder($orderId, $at);
    }

    /** O estafeta recusa a proposta prioritária: passa logo ao estafeta seguinte mais próximo. */
    public function decline(int $orderId): void
    {
        $session = AuthService::requireRole('courier');
        $now = $this->now()->format('Y-m-d H:i:s');

        Database::beginTransaction();
        try {
            $offer = $this->dal->lockPendingOffer($orderId, (int) $session['courier_id'], $now);
            if ($offer === null) {
                throw new DomainException('This delivery proposal has already expired.');
            }
            $this->dal->respond((int) $offer['offer_id'], 'declined', $now);
            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }
        $this->run();
    }

    /** Encomendas que entraram na fila antes deste momento já passaram a janela de prioridade. */
    private function windowStart(DateTimeImmutable $now): string
    {
        return $now->modify('-' . $this->priorityMinutes() . ' minutes')->format('Y-m-d H:i:s');
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon'));
    }
}
