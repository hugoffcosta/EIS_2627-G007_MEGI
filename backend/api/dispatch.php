<?php
/**
 * API REST - WP3 (fila de despacho). Responde sempre em JSON.
 *
 *   POST api/dispatch.php?action=decline   (estafeta) {"order_id": 12}  recusa a proposta; passa ao seguinte
 *
 * As propostas do estafeta chegam por api/orders.php?action=available (só as que lhe foram propostas)
 * e aceitar continua a ser api/orders.php?action=accept (exige uma proposta válida).
 */

require_once __DIR__ . '/../bll/DispatchService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = $_GET['action'] ?? '';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'location') {
        $data=json_decode(file_get_contents('php://input'),true);if(!is_array($data))throw new InvalidArgumentException('Invalid location.');
        (new DispatchService())->saveLocation($data);echo json_encode(['ok'=>true]);exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'decline') {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        (new DispatchService())->decline((int) ($data['order_id'] ?? 0));
        echo json_encode(['ok' => true]);
        exit;
    }
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Endpoint not found.']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
} catch (DomainException $e) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    $code = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
    if ($code === 500) error_log('Dispatch API: ' . $e->getMessage());
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $code === 500 ? 'Server error. Please try again.' : $e->getMessage()]);
}
