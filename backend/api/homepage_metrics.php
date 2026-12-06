<?php
require_once __DIR__ . '/../dal/Database.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);header('Allow: GET');echo json_encode(['ok'=>false,'error'=>'Method not allowed.']);exit;
}
try {
    // Only aggregate counts are public; no account or delivery data is exposed.
    $row=Database::getConnection()->query("SELECT
      (SELECT COUNT(*) FROM orders o WHERE o.order_status='delivered' AND EXISTS (SELECT 1 FROM proof_of_delivery pod WHERE pod.order_id=o.order_id)) AS completedDeliveries,
      (SELECT COUNT(*) FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id
       LEFT JOIN company c ON c.company_id=cp.company_id
       WHERE cp.approval_status='approved' AND cp.account_status='active' AND cp.removed_at IS NULL AND cp.blocked_at IS NULL
       AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL
       AND (cp.company_id IS NULL OR (c.approval_status='approved' AND c.account_status='active' AND c.closed_at IS NULL AND c.blocked_at IS NULL))) AS approvedCarriers,
      (SELECT COUNT(*) FROM client_profile cp JOIN user u ON u.user_id=cp.user_id
       WHERE cp.account_status='active' AND cp.closed_at IS NULL AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL) AS registeredClients")->fetch();
    echo json_encode(['ok'=>true,'metrics'=>array_map('intval',$row)]);
} catch(Throwable $e) {
    error_log('Homepage metrics: '.$e->getMessage());http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>'Could not load current statistics.']);
}
