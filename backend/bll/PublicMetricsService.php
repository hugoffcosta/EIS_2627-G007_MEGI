<?php
/**
 * Camada de Lógica de Negócio (BLL) - dados públicos (secção 3 do enunciado).
 *
 * Visitantes sem conta veem só números agregados:
 *   - rotas feitas no próprio dia
 *   - estafetas e veículos por tipo
 *   - entregas concluídas, estafetas aprovados e clientes registados
 */

require_once __DIR__ . '/../dal/PublicMetricsDAL.php';

class PublicMetricsService
{
    public function metrics(): array
    {
        $dal = new PublicMetricsDAL();

        // "Hoje" no fuso de Portugal, da meia-noite à meia-noite seguinte
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Lisbon'));

        $metrics = array_map('intval', $dal->totals());
        $ratings=$dal->courierRatings();
        $metrics['averageCourierRating']=(float)$ratings['averageCourierRating'];
        $metrics['courierRatingCount']=(int)$ratings['courierRatingCount'];
        $metrics['routesToday'] = $dal->routesBetween(
            $today->format('Y-m-d H:i:s'),
            $today->modify('+1 day')->format('Y-m-d H:i:s')
        );

        $fleet = array_map(static fn(array $row): array => [
            'type'     => $row['type_name'],
            'vehicles' => (int) $row['vehicles'],
            'couriers' => (int) $row['couriers'],
        ], $dal->fleetByType());

        return ['metrics' => $metrics, 'fleet' => $fleet, 'reviews' => $dal->recentReviews(), 'date' => $today->format('Y-m-d')];
    }
}
