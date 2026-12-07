<?php
require_once __DIR__ . '/../bll/FleetService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $service = new FleetService();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $data = ($_GET['action'] ?? '') === 'availability'
            ? ['available' => $service->availability()] : $service->directory();
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'block') {
        $body=json_decode(file_get_contents('php://input'),true);if(!is_array($body))throw new InvalidArgumentException('Invalid block request.');
        $data=$service->block($body);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'work_mode') {
        // Staff: mudar o regime (Standard/Express) do estafeta no mês atual
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) throw new InvalidArgumentException('Invalid work mode request.');
        $data = $service->setWorkMode($body);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'remove_vehicle') {
        $body=json_decode(file_get_contents('php://input'),true);
        if(!is_array($body))throw new InvalidArgumentException('Invalid vehicle removal request.');
        $data=$service->removeIndependentVehicle($body);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'availability') {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_bool($body['available'] ?? null)) throw new InvalidArgumentException('Availability must be true or false.');
        $data = ['available' => $service->availability($body['available'])];
    } else {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
        exit;
    }
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (DomainException $e) {
    http_response_code(409);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
} catch (Throwable $e) {
    $status = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
    http_response_code($status);
    if ($status === 500) error_log((string) $e);
    echo json_encode(['ok' => false, 'error' => $status === 500 ? 'Could not load fleet data. Please try again.' : $e->getMessage()]);
}
