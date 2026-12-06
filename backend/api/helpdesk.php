<?php
require_once __DIR__ . '/../dal/Database.php';
require_once __DIR__ . '/../bll/AuthService.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') {
        AuthService::requireRole('staff');
        $rows = Database::getConnection()->query('SELECT question_id, sender_name, sender_email, message, tag, status, created_at, reply, answered_at, answered_by FROM menu_question ORDER BY created_at DESC, question_id DESC')->fetchAll();
        echo json_encode(['ok' => true, 'questions' => $rows]);
    } elseif ($method === 'POST') {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 20000) throw new InvalidArgumentException('Message is too large.');
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) throw new InvalidArgumentException('Send a valid message.');
        if (($_GET['action'] ?? '') === 'reply') {
            $staff = AuthService::requireRole('staff');
            $id = filter_var($data['question_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $reply = $data['reply'] ?? null;
            if (!$id || !is_string($reply) || trim($reply) === '' || mb_strlen($reply) > 5000) throw new InvalidArgumentException('Enter a reply between 1 and 5000 characters.');
            $stmt = Database::getConnection()->prepare("UPDATE menu_question SET reply=?, status='answered', answered_at=NOW(), answered_by=? WHERE question_id=? AND status='pending'");
            $stmt->execute([$reply, $staff['staff_id'] ?? null, $id]);
            if ($stmt->rowCount() !== 1) {
                http_response_code(409); echo json_encode(['ok'=>false,'error'=>'This question was already answered or no longer exists. Reload the list.']); exit;
            }
            echo json_encode(['ok'=>true,'status'=>'answered']); exit;
        }
        foreach (['name','email','question'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key])) throw new InvalidArgumentException('Name, email and question are required.');
        }
        $name = trim($data['name']); $email = trim($data['email']); $message = $data['question'];
        if ($name === '' || mb_strlen($name) > 120 || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen(trim($message)) < 10 || mb_strlen($message) > 3000) {
            throw new InvalidArgumentException('Enter a name, a valid email and a question between 10 and 3000 characters.');
        }
        $stmt = Database::getConnection()->prepare('INSERT INTO menu_question (sender_name, sender_email, message) VALUES (?, ?, ?)');
        $stmt->execute([$name, $email, $message]);
        http_response_code(201);
        echo json_encode(['ok' => true, 'question_id' => (int) Database::getConnection()->lastInsertId()]);
    } else { http_response_code(405); header('Allow: GET, POST'); echo json_encode(['ok'=>false,'error'=>'Method not allowed.']); }
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
} catch (Throwable $e) {
    $code = in_array($e->getCode(), [401,403], true) ? $e->getCode() : 500;
    http_response_code($code);
    if ($code === 500) error_log('Helpdesk: ' . $e->getMessage());
    echo json_encode(['ok'=>false,'error'=>$code === 500 ? 'Could not load or save your message. Please try again.' : $e->getMessage()]);
}
