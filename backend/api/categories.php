<?php
/**
 * API REST das categorias de produto. Responde sempre em JSON.
 *
 *   GET api/categories.php   -> {"ok":true,"categories":[{"category_id":1,"name":"Clothing and textiles"}, ...]}
 *
 * Usada pelo formulário de nova encomenda do cliente para preencher o campo "Category".
 */

require_once __DIR__ . '/../dal/CategoryDAL.php';

header('Content-Type: application/json; charset=utf-8');

/** Envia uma resposta JSON com o código HTTP indicado e termina. */
function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respond(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

try {
    $categories = array_map(
        fn(array $row): array => ['category_id' => (int) $row['category_id'], 'name' => $row['name']],
        (new CategoryDAL())->findActive()
    );
    respond(200, ['ok' => true, 'categories' => $categories]);
} catch (PDOException $e) {
    respond(500, ['ok' => false, 'error' => 'Database error. Check that MySQL is running.']);
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => 'Server error. Please try again.']);
}
