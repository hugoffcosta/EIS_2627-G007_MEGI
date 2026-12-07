<?php
/**
 * Camada de Lógica de Negócio (BLL) - WP3: Dynamic Dispatch Queue & Proximity Allocation.
 *
 * Quando uma encomenda está paga, o servidor propõe-na ao estafeta disponível mais próximo
 * do ponto de recolha. A localização de um estafeta é a do destino da última entrega que fez.
 * O estafeta tem 60 segundos para aceitar ou recusar; se recusar ou não responder,
 * a proposta passa ao estafeta seguinte mais próximo.
 *
 * Não há tarefas agendadas no servidor: a fila avança sempre que um estafeta pede
 * as suas propostas (a página do estafeta faz esse pedido de 5 em 5 segundos).
 */

require_once __DIR__ . '/../dal/DispatchDAL.php';
require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/AuthService.php';

class DispatchService
{
    public const RESPONSE_SECONDS = 60;
    private const COOLDOWN_MINUTES = 10;    // depois deste tempo, quem recusou pode voltar a receber a mesma encomenda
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

    /** Fecha as propostas expiradas e envia uma proposta a cada encomenda paga que ainda não a tem. */
    public function run(): void
    {
        $now = $this->now();
        $this->dal->expireOverdue($now->format('Y-m-d H:i:s'));
        $this->dal->releaseUnavailable($now->format('Y-m-d H:i:s'));

        foreach ($this->dal->findOrdersWaitingForOffer() as $order) {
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

    /** Escolhe o estafeta elegível mais próximo da recolha e cria a proposta com 60 segundos. */
    private function offerToNearest(array $order, DateTimeImmutable $now): void
    {
        $cooldown = $now->modify('-' . self::COOLDOWN_MINUTES . ' minutes')->format('Y-m-d H:i:s');
        $candidates = $this->dal->findCandidates(
            (int) $order['order_id'], $order['service_type'], (int) $now->format('n'), (int) $now->format('Y'), $cooldown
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
                $now->format('Y-m-d H:i:s'),
                $now->modify('+' . self::RESPONSE_SECONDS . ' seconds')->format('Y-m-d H:i:s')
            );
            return;
        }
        // Nenhum estafeta elegível de momento: a encomenda continua na fila e é tentada no próximo pedido.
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

    /** Avança a fila e devolve as propostas em curso do estafeta autenticado (order_id => proposta). */
    public function offersForCourier(int $courierId): array
    {
        $this->run();
        $now = $this->now();
        $offers = $this->dal->findPendingForCourier($courierId, $now->format('Y-m-d H:i:s'));
        foreach ($offers as &$offer) {
            $expires = new DateTimeImmutable($offer['expires_at'], $now->getTimezone());
            $offer['seconds_left'] = max(0, $expires->getTimestamp() - $now->getTimestamp());
        }
        unset($offer);
        return $offers;
    }

    /** Usado por OrderService::accept() dentro da sua transação: só aceita com uma proposta válida. */
    public function acceptOffer(int $orderId, int $courierId): void
    {
        $now = $this->now()->format('Y-m-d H:i:s');
        $offer = $this->dal->lockPendingOffer($orderId, $courierId, $now);
        if ($offer === null) {
            throw new DomainException('This delivery proposal has expired or was sent to another courier.');
        }
        $this->dal->respond((int) $offer['offer_id'], 'accepted', $now);
    }

    /** O estafeta recusa a proposta: passa logo ao estafeta seguinte mais próximo. */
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

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon'));
    }
}
