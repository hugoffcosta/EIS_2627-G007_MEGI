<?php
require_once __DIR__ . '/../bll/AuthService.php';
require_once __DIR__ . '/../dal/VehicleDocumentDAL.php';

AuthService::startSession();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
try {
    if (empty($_SESSION['role'])) { http_response_code(401); exit('Not authenticated.'); }
    AuthService::requireRole($_SESSION['role']);
    $documents = new VehicleDocumentDAL();
    $document = $documents->find((int) ($_GET['document_id'] ?? $_GET['id'] ?? 0));
    if (!$document) { http_response_code(404); exit('Document not found.'); }
    $role = $_SESSION['role'];
    $allowed = in_array($role, ['staff', 'admin'], true)
        || ($role === 'courier' && $documents->courierCanRead((int) $document['vehicle_id'], (int) $_SESSION['user_id']))
        || ($role === 'company' && $document['company_id'] !== null && (int) $document['company_id'] === (int) $_SESSION['company_id']);
    if (!$allowed) { http_response_code(403); exit('Access denied.'); }
    $content = $documents->content($document);
    header('Content-Type: ' . $document['mime_type']);
    $disposition = ($_GET['download'] ?? '') === '1' ? 'attachment' : 'inline';
    header("Content-Disposition: $disposition; filename*=UTF-8''" . rawurlencode($document['file_name']));
    header('Content-Length: ' . strlen($content));
    echo $content;
} catch (Throwable $e) {
    error_log('Vehicle document error: ' . $e->getMessage());
    $status=in_array($e->getCode(),[401,403],true)?$e->getCode():500;
    http_response_code($status);
    echo $status===500?'Could not load the document.':$e->getMessage();
}
