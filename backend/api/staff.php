<?php
require_once __DIR__.'/../bll/StaffManagementService.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    $service=new StaffManagementService();$action=$_GET['action']??'';$method=$_SERVER['REQUEST_METHOD'];
    if($method==='GET'&&$action==='photo'){$photo=$service->photo((int)($_GET['staff_id']??0));if(empty($photo['content'])){http_response_code(404);exit;}header('Content-Type: '.$photo['mime']);echo $photo['content'];exit;}
    header('Content-Type: application/json; charset=utf-8');
    if($method==='GET')$result=$service->list();
    elseif($method==='POST'&&$action==='photo')$result=$service->uploadPhoto((int)($_POST['staff_id']??0),$_FILES['photo']??[]);
    elseif($method==='POST'){$data=json_decode(file_get_contents('php://input'),true);if(!is_array($data))throw new InvalidArgumentException('Invalid staff update.');$result=$service->update($data);}
    else{http_response_code(405);header('Allow: GET, POST');exit;}
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){$code=$e instanceof InvalidArgumentException?400:($e instanceof DomainException?409:(in_array($e->getCode(),[401,403],true)?$e->getCode():500));http_response_code($code);header('Content-Type: application/json; charset=utf-8');if($code===500)error_log('Staff management: '.$e->getMessage());echo json_encode(['ok'=>false,'error'=>$code===500?'Could not update staff information.':$e->getMessage()]);}
