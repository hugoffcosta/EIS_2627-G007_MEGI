<?php
/**
 * API - importação e exportação CSV (só administrador).
 *
 *   GET  api/csv.php?action=export&entity=users|vehicles|orders|staff    descarrega o CSV com os dados atuais
 *   GET  api/csv.php?action=template&entity=...                          descarrega um modelo para preencher
 *   POST api/csv.php?action=import&entity=...   (multipart, campo "file") importa o ficheiro
 */

require_once __DIR__ . '/../bll/CsvService.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$entity = (string) ($_GET['entity'] ?? '');

function respondJson(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $service = new CsvService();

    if ($method === 'GET' && in_array($action, ['export', 'template'], true)) {
        $file = $action === 'export' ? $service->export($entity) : $service->template($entity);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $file['content'];
        exit;
    }

    if ($method === 'POST' && $action === 'import') {
        $result = $service->import($entity, $_FILES['file'] ?? null);
        if ($result['errors']) {
            respondJson(422, ['ok' => false, 'error' => 'No rows were imported. Fix the errors and try again.'] + $result);
        }
        respondJson(200, ['ok' => true] + $result);
    }

    respondJson(404, ['ok' => false, 'error' => 'Endpoint not found.']);

} catch (InvalidArgumentException $e) {
    respondJson(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (PDOException $e) {
    error_log('CSV API [' . $action . '] database error: ' . $e->getMessage());
    respondJson(500, ['ok' => false, 'error' => 'Could not complete the database operation. No rows were imported.']);
} catch (Throwable $e) {
    $code = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 500;
    if ($code === 500) error_log('CSV API: ' . $e->getMessage());
    respondJson($code, ['ok' => false, 'error' => $code === 500 ? 'Server error. Please try again.' : $e->getMessage()]);
}
