<?php
/**
 * API REST das encomendas. Responde sempre em JSON. Clientes autenticados; a ação 'available' é só para estafetas.
 *
 *   POST api/orders.php?action=quote    corpo JSON com origem, destino e produtos -> distância e preço (não grava)
 *   POST api/orders.php?action=create   corpo JSON com a encomenda completa -> grava como 'pending'
 *   GET  api/orders.php?action=mine     encomendas do cliente autenticado
 *   POST api/orders.php?action=cancel   corpo JSON {"order_id": 12} -> cancela se ainda estiver por pagar
 *   POST api/orders.php?action=pay      inicia o pagamento no MockGateway (WP1)
 *   POST api/orders.php?action=confirm_payment  confirma o resultado do pagamento (WP1)
 *   GET  api/orders.php?action=available  (estafeta) encomendas PAGAS, prontas a aceitar (WP1)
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

try {
    $service = new OrderService();
    if ($method === 'GET' && $action === 'staff_archive') {
        header('Cache-Control: no-store');
        respond(200, ['ok' => true] + $service->staffArchive());
    }
    if ($method === 'POST' && $action === 'process_payout') {
        $body=json_decode(file_get_contents('php://input'),true);
        if(!is_array($body))throw new InvalidArgumentException('Invalid payout selection.');
        respond(200,['ok'=>true]+$service->processPayout($body));
    }
    if ($method === 'POST' && $action === 'submit_pod') {
        $service->submitPod((int) ($_POST['order_id'] ?? 0), $_FILES, $_POST);
        respond(200, ['ok' => true]);
    }
    if ($method === 'GET' && in_array($action, ['pod', 'pod_image'], true)) {
        $orderId = (int) ($_GET['order_id'] ?? 0);
        $proof = $service->pod($orderId);
        header('Cache-Control: private, no-store');
        if ($action === 'pod_image') {
            $kind = $_GET['kind'] ?? '';
            if (!in_array($kind, ['photo','signature'], true) || empty($proof[$kind.'_content'])) respond(404, ['ok' => false, 'error' => 'POD image not found.']);
            header('Content-Type: '.$proof[$kind.'_mime']);
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: inline');
            header('Content-Length: '.strlen($proof[$kind.'_content']));
            echo $proof[$kind.'_content'];
            exit;
        }
        $base = 'backend/api/orders.php?action=pod_image&order_id='.$orderId.'&kind=';
        respond(200, ['ok' => true, 'pod' => !$proof ? null : [
            'submitted_at' => $proof['submitted_at'], 'photo_url' => !empty($proof['photo_content']) ? $base.'photo' : null,
            'signature_url' => !empty($proof['signature_content']) ? $base.'signature' : null,
            'pickup_point_name' => $proof['pickup_point_name'], 'pickup_point_reason' => $proof['pickup_point_reason']]]);
    }
    if ($method === 'GET' && $action === 'staff_payments') {
        header('Cache-Control: no-store');
        respond(200, ['ok' => true] + $service->staffClientPayments());
    }
    if ($method === 'GET' && $action === 'staff_operations') {
        header('Cache-Control: no-store');
        respond(200, ['ok' => true] + $service->staffOperations());
    }
    $data = json_decode(file_get_contents('php://input'), true) ?? [];

    if ($method === 'GET' && $action === 'courier_sos') {
        header('Cache-Control: no-store');
        respond(200,['ok'=>true,'incidents'=>$service->courierIncidents()]);
    }

    if ($action === 'client_notifications' && in_array($method,['GET','POST'],true)) {
        respond(200,['ok'=>true,'notifications'=>$service->clientNotifications($method==='POST'?$data:null)]);
    }

    if ($method === 'POST' && in_array($action, ['sos','requeue_sos','continue_sos'], true)) {
        $service->incidentAction($data, $action === 'requeue_sos', $action === 'continue_sos');
        respond(200, ['ok'=>true]);
    }

    if ($method === 'POST' && $action === 'quote') {
        respond(200, ['ok' => true] + $service->quote($data));
    }

    if ($method === 'POST' && $action === 'create') {
        respond(201, ['ok' => true] + $service->create($data));   // 201 = criado
    }

    if ($method === 'GET' && $action === 'mine') {
        respond(200, ['ok' => true, 'orders' => $service->listMine()]);
    }

    if ($method === 'GET' && $action === 'fleet') {
        respond(200, ['ok' => true, 'vehicles' => $service->fleet()]);
    }
    if ($method === 'GET' && $action === 'courier_stats') {
        respond(200, ['ok' => true] + $service->courierStatistics());
    }
    if ($method === 'GET' && $action === 'courier_mine') {
        respond(200, ['ok' => true, 'orders' => $service->courierOrders(), 'status_options' => $service->statusOptions()]);
    }
    if ($method === 'POST' && $action === 'accept') {
        $service->accept((int) ($data['order_id'] ?? 0), (int) ($data['vehicle_id'] ?? 0));
        respond(200, ['ok' => true]);
    }
    if ($method === 'POST' && $action === 'status') {
        $service->updateStatus((int) ($data['order_id'] ?? 0), (string) ($data['status'] ?? ''));
        respond(200, ['ok' => true]);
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
        if (!is_array($data['payment_details'] ?? null)) throw new InvalidArgumentException('Payment details are required.');
        respond(200, ['ok' => true] + $service->pay((int) ($data['order_id'] ?? 0), (string) ($data['payment_method'] ?? ''), $returnUrl, $data['payment_details']));
    }

    if ($method === 'POST' && $action === 'confirm_payment') {
        respond(200, ['ok' => true] + $service->confirmPayment((string) ($data['payment_intent'] ?? '')));
    }
    // ---- WP1: o estafeta só vê encomendas pagas ----
    if ($method === 'GET' && $action === 'available') {
        header('Cache-Control: no-store');
        respond(200, ['ok' => true, 'orders' => $service->listAvailableForCourier(),
            'priority_offer_timeout_minutes' => $service->courierPriorityMinutes()]);
    }

    respond(404, ['ok' => false, 'error' => 'Endpoint not found.']);

} catch (PDOException $e) {
    error_log(sprintf('Orders API [%s] database error: %s', $action, $e->getMessage()));
    $sqlState = (string) $e->getCode();
    $connectionError = strncmp($sqlState, '08', 2) === 0
        || in_array((int) ($e->errorInfo[1] ?? 0), [1045, 1049, 2002, 2003, 2006, 2013], true);
    $schemaError = in_array($sqlState, ['42S02', '42S22'], true);
    $message = $connectionError
        ? 'Database connection unavailable. Please contact the administrator.'
        : ($schemaError
            ? 'The database schema is out of date. Please contact the administrator to apply the database migrations.'
            : 'Could not complete the database operation. Please try again or contact the administrator.');
    respond(500, ['ok' => false, 'error' => $message]);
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
}
