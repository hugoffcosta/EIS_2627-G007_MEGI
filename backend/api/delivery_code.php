<?php
/**
 * API - WP5: ficheiro .txt com o código de entrega (só o cliente dono da encomenda).
 *   GET api/delivery_code.php?order_id=12  -> descarrega trustport_ORD-12_delivery_code.txt
 */

require_once __DIR__ . '/../bll/DeliveryCodeService.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        throw new InvalidArgumentException('Method not allowed.');
    }
    $file = (new DeliveryCodeService())->textFile((int) ($_GET['order_id'] ?? 0));
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $file['content'];
} catch (Throwable $e) {
    $code = $e instanceof DomainException ? 404 : (in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 400);
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
