<?php
/**
 * API REST do perfil do utilizador autenticado. Responde sempre em JSON.
 *
 *   GET  api/profile.php?action=me       dados pessoais de quem tem sessão
 *   POST api/profile.php?action=update   corpo JSON {"name","email","phone","iban"(staff),
 *                                        "current_password","new_password","confirm_password"}
 *
 * Cada utilizador só altera os seus dados: o servidor usa o user_id/company_id da sessão.
 */

require_once __DIR__ . '/../bll/ProfileService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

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
    $service = new ProfileService();
    if($method==='POST'&&$action==='close'){
        $data=json_decode(file_get_contents('php://input'),true);if(!is_array($data))throw new InvalidArgumentException('Invalid closure request.');
        respond(200,['ok'=>true]+$service->closeMine($data));
    }
    if ($method==='GET' && $action==='photo'){
        $photo=$service->photo();if(empty($photo['content']))respond(404,['ok'=>false,'error'=>'Profile photo not found.']);
        header('Content-Type: '.$photo['mime']);header('X-Content-Type-Options: nosniff');echo $photo['content'];exit;
    }
    if ($method==='POST' && $action==='remove_photo')respond(200,['ok'=>true,'profile'=>$service->removePhoto()]);
    if ($method==='POST' && $action==='photo')respond(200,['ok'=>true,'profile'=>$service->uploadPhoto($_FILES['photo']??[])]);

    if ($method === 'GET' && $action === 'me') {
        respond(200, ['ok' => true, 'profile' => $service->getMine()]);
    }

    if ($method === 'POST' && $action === 'update') {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        respond(200, ['ok' => true] + $service->updateMine($data));
    }

    respond(404, ['ok' => false, 'error' => 'Endpoint not found.']);

} catch (PDOException $e) {
    respond(500, ['ok' => false, 'error' => 'Database error. Check that MySQL is running.']);
} catch (InvalidArgumentException $e) {
    respond(400, ['ok' => false, 'error' => $e->getMessage()]);   // dados inválidos
} catch (DomainException $e) {
    respond(409, ['ok' => false, 'error' => $e->getMessage()]);   // email já usado
} catch (RuntimeException $e) {
    respond(in_array($e->getCode(),[401,403,503],true) ? $e->getCode() : 401, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => 'Server error. Please try again.']);
}
