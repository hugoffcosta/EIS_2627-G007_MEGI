<?php
require_once __DIR__.'/../bll/AdminDashboardService.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try{
 if($_SERVER['REQUEST_METHOD']==='POST'&&($_GET['action']??'')==='salary'){
  $data=json_decode(file_get_contents('php://input'),true);if(!is_array($data))throw new InvalidArgumentException('Invalid salary update.');(new AdminDashboardService())->saveSalary($data);echo json_encode(['ok'=>true]);exit;
 }
 if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);header('Allow: GET, POST');echo json_encode(['ok'=>false,'error'=>'Method not allowed.']);exit;}
 echo json_encode(['ok'=>true,'dashboard'=>(new AdminDashboardService())->metrics($_GET['period']??'month')],JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException $e){http_response_code(400);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){$code=in_array($e->getCode(),[401,403],true)?$e->getCode():500;http_response_code($code);if($code===500)error_log('Admin dashboard: '.$e->getMessage());echo json_encode(['ok'=>false,'error'=>$code===500?'Could not load current dashboard metrics.':$e->getMessage()]);}
