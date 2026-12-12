<?php
/**
 * API REST de autenticação. Responde sempre em JSON.
 *
 *   POST api/auth.php?action=login     corpo JSON: {"role":"client|courier|company|staff|admin","email":"...","password":"..."}
 *   POST api/auth.php?action=register  cliente: corpo JSON {"role":"client","name":"...","email":"...", ...}
 *                                      estafeta/empresa: FormData (multipart, com ficheiros) e role=courier|company
 *   POST api/auth.php?action=logout
 *   GET  api/auth.php?action=me        devolve o utilizador autenticado (ou 401)
 */

require_once __DIR__ . '/../bll/AuthService.php';
require_once __DIR__ . '/../bll/RegistrationService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

/** Envia uma resposta JSON com o código HTTP indicado e termina. */
function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

try {
    $auth = new AuthService();
    if ($method === 'POST' && $action === 'register_vehicle') {
        respond(201, ['ok' => true] + (new RegistrationService())->registerCourierVehicles($_POST, $_FILES));
    }
    if ($method === 'POST' && $action === 'register_company_vehicle') {
        respond(201, ['ok' => true] + (new RegistrationService())->registerCompanyVehicles($_POST, $_FILES));
    }
    if ($method === 'GET' && $action === 'vehicle_resubmission') {
        respond(200,['ok'=>true]+(new RegistrationService())->vehicleForResubmission((int)($_GET['vehicle_id']??0)));
    }
    if ($method === 'POST' && $action === 'resubmit_vehicle') {
        respond(200,['ok'=>true]+(new RegistrationService())->resubmitVehicle($_POST,$_FILES));
    }
    if ($method === 'POST' && $action === 'apply_staff') {
        respond(201,['ok'=>true]+(new RegistrationService())->applyStaff($_POST,$_FILES));
    }
    if ($method === 'GET' && $action === 'active_staff') {
        respond(200,['ok'=>true]+(new RegistrationService())->activeStaff());
    }
    // ---- MANDATORY CHANGE OF THE INITIAL PASSWORD (staff approved with 123456) ----
    //   POST api/auth.php?action=change_password  {"current_password","new_password","confirm_password"}
    if ($method === 'POST' && $action === 'change_password') {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $user = $auth->changeInitialPassword(
            (string) ($data['current_password'] ?? ''),
            (string) ($data['new_password'] ?? ''),
            (string) ($data['confirm_password'] ?? '')
        );
        respond(200, ['ok' => true, 'user' => $user]);
    }

    // ---- LOGIN ----
    if ($method === 'POST' && $action === 'login') {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $role = $data['role'] ?? '';

        // role: client, courier, company, staff ou admin
        $user = $auth->login($role, $data['email'] ?? '', $data['password'] ?? '');
        respond(200, ['ok' => true, 'user' => $user]);
    }

    // ---- REGISTO ----
    if ($method === 'POST' && $action === 'register') {
        // Estafeta e empresa enviam FormData (por causa dos ficheiros): os dados vêm em $_POST
        $role = $_POST['role'] ?? '';

        if ($role === 'courier') {
            $result = (new RegistrationService())->registerCourier($_POST, $_FILES);
            respond(201, ['ok' => true, 'status' => 'pending'] + $result);
        }

        if ($role === 'company') {
            $result = (new RegistrationService())->registerCompany($_POST, $_FILES);
            respond(201, ['ok' => true, 'status' => 'pending'] + $result);
        }

        // O cliente envia JSON
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        if (($data['role'] ?? '') === 'client') {
            $user = $auth->registerClient($data);
            respond(201, ['ok' => true, 'user' => $user]);   // 201 = criado
        }

        respond(400, ['ok' => false, 'error' => 'Unknown account type.']);
    }

    // ---- LOGOUT ----
    if ($method === 'POST' && $action === 'logout') {
        $auth->logout();
        respond(200, ['ok' => true]);
    }

    // ---- QUEM ESTÁ AUTENTICADO ----
    if ($method === 'GET' && $action === 'me') {
        $user = $auth->currentUser();
        if ($user === null) {
            respond(401, ['ok' => false, 'error' => 'Not authenticated.']);
        }
        respond(200, ['ok' => true, 'user' => $user]);
    }

        // ---- APROVAÇÕES DO STAFF (só com sessão de staff) ----
    if ($method === 'GET' && $action === 'pending') {
        respond(200, ['ok' => true] + (new RegistrationService())->listPendingApprovals());
    }

    if ($method === 'POST' && $action === 'decide') {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $result = (new RegistrationService())->decideApproval(
            (string) ($data['type'] ?? ''),
            (int) ($data['id'] ?? 0),
            (string) ($data['decision'] ?? ''),
            is_array($data['vehicle_dates'] ?? null) ? $data['vehicle_dates'] : [],
            (string) ($data['reason'] ?? '')
        );
        respond(200, ['ok' => true] + $result);
    }
        // ---- APROVAÇÃO DE STAFF PELO ADMIN (só com sessão de admin) ----
    if ($method === 'GET' && $action === 'pending_staff') {
        respond(200, ['ok' => true] + (new RegistrationService())->listPendingStaff());
    }

    if ($method === 'POST' && $action === 'decide_staff') {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $result = (new RegistrationService())->decideStaff(
            (int) ($data['id'] ?? 0),
            (string) ($data['decision'] ?? ''),
            (string) ($data['reason'] ?? '')
        );
        respond(200, ['ok' => true] + $result);
    }
    respond(404, ['ok' => false, 'error' => 'Endpoint not found.']);

} catch (PDOException $e) {
    error_log(sprintf('Auth API [%s] database error: %s', $action, $e->getMessage()));
    // Erro da base de dados (tem de vir antes de RuntimeException, porque é um tipo dela)
    $schemaError = in_array($e->errorInfo[1] ?? null, [1054, 1146], true);
    respond(500, ['ok' => false, 'error' => $schemaError
        ? 'The database schema is out of date. Please contact the administrator to apply the database migrations.'
        : 'A database error occurred. Please try again or contact the administrator.']);
} catch (InvalidArgumentException $e) {
    respond(400, ['ok' => false, 'error' => $e->getMessage()]);   // dados inválidos
} catch (DomainException $e) {
    respond(409, ['ok' => false, 'error' => $e->getMessage()]);   // conflito (ex.: email repetido)
} catch (RuntimeException $e) {
    // 401 = credenciais erradas ou sem sessão; 403 = sessão de outro tipo de conta
    respond(in_array($e->getCode(),[401,403,503],true) ? $e->getCode() : 401, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    respond(500, ['ok' => false, 'error' => 'Server error. Please try again.']);
}
