<?php
require_once __DIR__ . '/../bll/OrderService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function orderResponse(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

try {
    AuthService::requireRole('client');
    $service = new OrderService();
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') orderResponse(200, ['ok' => true, 'orders' => $service->list()]);
    if ($method !== 'POST') orderResponse(405, ['ok' => false, 'error' => 'Method not allowed.']);
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        orderResponse(415, ['ok' => false, 'error' => 'Send the order as JSON.']);
    }
    $data = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new InvalidArgumentException('Invalid order.');
    if (($_GET['action'] ?? '') === 'cancel') {
        $id = $data['orderId'] ?? null;
        if (!is_int($id) || $id < 1) throw new InvalidArgumentException('Invalid order ID.');
        $service->cancel($id);
        orderResponse(200, ['ok' => true, 'orders' => $service->list()]);
    }
    orderResponse(201, ['ok' => true, 'order' => $service->create($data)]);
} catch (PDOException $e) {
    error_log('Orders API: ' . $e->getMessage());
    orderResponse(500, ['ok' => false, 'error' => 'Could not save or load orders. Check MySQL and the database migrations.']);
} catch (JsonException | InvalidArgumentException $e) {
    orderResponse(400, ['ok' => false, 'error' => $e instanceof JsonException ? 'Invalid JSON.' : $e->getMessage()]);
} catch (DomainException $e) {
    orderResponse(409, ['ok' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    orderResponse(in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Orders API: ' . $e->getMessage());
    orderResponse(500, ['ok' => false, 'error' => 'Could not process the order. Please try again.']);
}
