<?php
require_once __DIR__ . '/../bll/WorkPreferenceService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
        exit;
    }
    $choice = null;
    if ($method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data) || !is_string($data['regime_type'] ?? null)) throw new InvalidArgumentException('Choose Standard or Express.');
        $choice = $data['regime_type'];
    }
    echo json_encode(['ok' => true, 'preference' => (new WorkPreferenceService())->current($choice)]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    $status = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
    http_response_code($status);
    if ($status === 500) error_log((string) $e);
    echo json_encode(['ok' => false, 'error' => $status === 500 ? 'Could not load or save work preference. Please try again.' : $e->getMessage()]);
}
