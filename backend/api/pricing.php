<?php
require_once __DIR__ . '/../bll/PricingService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $service = new PricingService();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['ok' => true, 'pricing' => ($_GET['action'] ?? '') === 'simulator' ? $service->simulatorRates() : $service->get()]);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) throw new InvalidArgumentException('Send valid pricing values.');
        echo json_encode(['ok' => true, 'pricing' => $service->save($data)]);
    } else {
        http_response_code(405);
        header('Allow: GET, POST');
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (DomainException $e) {
    http_response_code(409); echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    $code = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
    http_response_code($code);
    if ($code === 500) error_log('Pricing API: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $code === 500 ? 'Could not load or save pricing settings.' : $e->getMessage()]);
}
