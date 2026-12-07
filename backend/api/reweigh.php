<?php
/**
 * API REST - WP4 (re-pesagem e RTO). Responde sempre em JSON.
 *
 *   POST api/reweigh.php?action=measure  (estafeta) {"order_id": 12, "actual_weight_kg": 6.0}
 *   POST api/reweigh.php?action=pay_rto  (cliente)  {"order_id": 12} -> URL da página do MockGateway
 *
 * A confirmação do pagamento usa o endpoint do WP1: api/orders.php?action=confirm_payment
 * (o OrderService reencaminha para o ReweighService quando payment_type = 'rto').
 */

require_once __DIR__ . '/../bll/ReweighService.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    $service = new ReweighService();
    $data = json_decode(file_get_contents('php://input'), true) ?? [];

    if ($method === 'POST' && $action === 'measure') {
        respond(200, ['ok' => true] + $service->measure((int) ($data['order_id'] ?? 0), $data['actual_weight_kg'] ?? null));
    }

    if ($method === 'POST' && $action === 'pay_rto') {
        // Mesma página de regresso do WP1
        $base = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']
              . dirname(dirname(dirname($_SERVER['SCRIPT_NAME'])));
        $returnUrl = rtrim($base, '/') . '/Menu_clientHTML.html';
        respond(200, ['ok' => true] + $service->payRto((int) ($data['order_id'] ?? 0), $returnUrl));
    }

    respond(404, ['ok' => false, 'error' => 'Endpoint not found.']);

} catch (PDOException $e) {
    error_log('Reweigh API [' . $action . '] database error: ' . $e->getMessage());
    respond(500, ['ok' => false, 'error' => 'Could not complete the database operation. Please try again.']);
} catch (InvalidArgumentException $e) {
    respond(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (DomainException $e) {
    respond(409, ['ok' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    $code = in_array($e->getCode(), [403, 500, 502], true) ? $e->getCode() : 401;
    respond($code, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => 'Server error. Please try again.']);
}