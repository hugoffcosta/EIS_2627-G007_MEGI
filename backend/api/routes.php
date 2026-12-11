<?php
/**
 * API REST - WP2 (juntar encomendas numa rota). Responde sempre em JSON.
 *
 *   POST api/routes.php?action=merge  (estafeta) {"order_ids": [12, 15], "vehicle_id": 1}
 *   POST api/routes.php?action=preview (same payload; current database totals, no writes)
 *
 * As paragens de cada rota chegam ao estafeta em api/orders.php?action=courier_mine (route_id e stop_sequence).
 */

require_once __DIR__ . '/../bll/RouteService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = $_GET['action'] ?? '';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'optimize') {
        $data=json_decode(file_get_contents('php://input'),true);
        $id=filter_var($data['route_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$id)throw new InvalidArgumentException('Choose a valid route.');
        echo json_encode(['ok'=>true,'route_plan'=>(new RouteOptimizationService())->optimizeForCourier($id)]);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['merge', 'preview'], true)) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data) || !is_array($data['order_ids'] ?? null)) {
            throw new InvalidArgumentException('Select the orders to combine.');
        }
        $service = new RouteService();
        $result = $action === 'preview'
            ? $service->preview($data['order_ids'], (int) ($data['vehicle_id'] ?? 0))
            : $service->merge($data['order_ids'], (int) ($data['vehicle_id'] ?? 0));
        echo json_encode(['ok' => true] + $result);
        exit;
    }
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Endpoint not found.']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (DomainException $e) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    $code = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
    if ($code === 500) error_log('Routes API: ' . $e->getMessage());
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $code === 500 ? 'Server error. Please try again.' : $e->getMessage()]);
}
