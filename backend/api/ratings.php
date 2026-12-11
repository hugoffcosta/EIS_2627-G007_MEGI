<?php
require_once __DIR__.'/../bll/RatingService.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');
try{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST');exit;}
    $data=json_decode(file_get_contents('php://input'),true);
    if(!is_array($data))throw new InvalidArgumentException('Invalid rating.');
    echo json_encode(['ok'=>true]+(new RatingService())->save($data),JSON_THROW_ON_ERROR);
}catch(Throwable $e){$code=$e instanceof InvalidArgumentException?400:(in_array($e->getCode(),[401,403,409],true)?$e->getCode():500);http_response_code($code);if($code===500)error_log('Courier rating: '.$e->getMessage());echo json_encode(['ok'=>false,'error'=>$code===500?'Could not save your rating. Please try again.':$e->getMessage()]);}
