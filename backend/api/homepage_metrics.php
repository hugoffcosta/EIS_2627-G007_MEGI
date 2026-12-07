<?php
/**
 * API pública (sem login) - números da página inicial.
 *   GET api/homepage_metrics.php  -> totais, rotas de hoje e estafetas/veículos por tipo
 */

require_once __DIR__ . '/../bll/PublicMetricsService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

try {
    echo json_encode(['ok' => true] + (new PublicMetricsService())->metrics());
} catch (Throwable $e) {
    error_log('Homepage metrics: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load current statistics.']);
}
