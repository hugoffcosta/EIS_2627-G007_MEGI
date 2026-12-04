<?php
<<<<<<< HEAD
/**
 * API REST das encomendas. Responde sempre em JSON. Só para clientes autenticados.
 *
 *   POST api/orders.php?action=quote    corpo JSON com origem, destino e produtos -> distância e preço (não grava)
 *   POST api/orders.php?action=create   corpo JSON com a encomenda completa -> grava como 'pending'
 *   GET  api/orders.php?action=mine     encomendas do cliente autenticado
 *   POST api/orders.php?action=cancel   corpo JSON {"order_id": 12} -> cancela se ainda estiver por pagar
 */

require_once __DIR__ . '/../bll/OrderService.php';

header('Content-Type: application/json; charset=utf-8');

/** Envia uma resposta JSON com o código HTTP indicado e termina. */
function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

$method  = $_SERVER['REQUEST_METHOD'];
$action  = $_GET['action'] ?? '';
$service = new OrderService();

try {
    $data = json_decode(file_get_contents('php://input'), true) ?? [];

    if ($method === 'POST' && $action === 'quote') {
        respond(200, ['ok' => true] + $service->quote($data));
    }

    if ($method === 'POST' && $action === 'create') {
        respond(201, ['ok' => true] + $service->create($data));   // 201 = criado
    }

    if ($method === 'GET' && $action === 'mine') {
        respond(200, ['ok' => true, 'orders' => $service->listMine()]);
    }

    if ($method === 'POST' && $action === 'cancel') {
        $service->cancel((int) ($data['order_id'] ?? 0));
        respond(200, ['ok' => true]);
    }

        // ---- WP1: PAGAMENTO COM O MOCKGATEWAY ----
    if ($method === 'POST' && $action === 'pay') {
        // Página para onde o MockGateway devolve o cliente depois do pagamento
        $base = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']
              . dirname(dirname(dirname($_SERVER['SCRIPT_NAME'])));
        $returnUrl = rtrim($base, '/') . '/Menu_clientHTML.html';
        respond(200, ['ok' => true] + $service->pay((int) ($data['order_id'] ?? 0), (string) ($data['payment_method'] ?? ''), $returnUrl));
    }

    if ($method === 'POST' && $action === 'confirm_payment') {
        respond(200, ['ok' => true] + $service->confirmPayment((string) ($data['payment_intent'] ?? '')));
    }
    respond(404, ['ok' => false, 'error' => 'Endpoint not found.']);

} catch (PDOException $e) {
    respond(500, ['ok' => false, 'error' => 'Database error. Check that MySQL is running.']);
} catch (InvalidArgumentException $e) {
    respond(400, ['ok' => false, 'error' => $e->getMessage()]);   // dados inválidos
} catch (DomainException $e) {
    respond(409, ['ok' => false, 'error' => $e->getMessage()]);   // não é possível nesse estado
} catch (RuntimeException $e) {
    // 401 = sem sessão; 403 = sessão de outro tipo de conta; 500 = preços por configurar
    $code = in_array($e->getCode(), [403, 500, 502], true) ? $e->getCode() : 401;   // 502 = erro do MockGateway
    respond($code, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => 'Server error. Please try again.']);
=======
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
>>>>>>> ce6de3a8d7fed0142d9431cf822e0f7ec15eb901
}
