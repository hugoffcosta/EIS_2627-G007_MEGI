<?php
require_once __DIR__.'/../bll/InternalMessageService.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');
try{
    $service=new InternalMessageService();$method=$_SERVER['REQUEST_METHOD'];
    if($method==='GET'&&($_GET['action']??'')==='photo'){
        $photo=$service->photo((int)($_GET['user_id']??0));
        if(empty($photo['content'])||!in_array($photo['mime']??'',['image/jpeg','image/png','image/webp'],true)){http_response_code(404);exit;}
        header('Content-Type: '.$photo['mime']);header('X-Content-Type-Options: nosniff');echo $photo['content'];exit;
    }
    if($method==='GET'&&($_GET['action']??'')==='conversation')$result=$service->conversation((int)($_GET['user_id']??0),max(0,(int)($_GET['after_id']??0)),max(0,(int)($_GET['before_id']??0)));
    elseif($method==='GET')$result=$service->contacts();
    elseif($method==='POST'){$data=json_decode(file_get_contents('php://input'),true);if(!is_array($data))throw new InvalidArgumentException('Invalid message.');$result=$service->send($data);}
    else{http_response_code(405);header('Allow: GET, POST');exit;}
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){$code=$e instanceof InvalidArgumentException?400:(in_array($e->getCode(),[401,403],true)?$e->getCode():500);http_response_code($code);if($code===500)error_log('Internal messages: '.$e->getMessage());echo json_encode(['ok'=>false,'error'=>$code===500?'Could not load or send messages. Please try again.':$e->getMessage()]);}
