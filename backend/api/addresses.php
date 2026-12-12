<?php
require_once __DIR__.'/../bll/AddressService.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try {
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);echo json_encode(['ok'=>false,'error'=>'Method not allowed.']);exit;}
    $service=new AddressService();
    if(($_GET['action']??'')==='resolve'){
        foreach(['address','postal_code','city']as$key)if(isset($_GET[$key])&&!is_string($_GET[$key]))throw new InvalidArgumentException('Enter valid address fields.');
        $result=$service->resolve($_GET['address']??'',$_GET['postal_code']??'',$_GET['city']??'');
        echo json_encode(['ok'=>true]+$result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
    }
    $query=$_GET['q']??'';
    if(!is_string($query)||!preg_match('//u',$query)||mb_strlen(trim($query))>200)throw new InvalidArgumentException('Enter an address of up to 200 characters.');
    $query=trim(preg_replace('/\s+/u',' ',$query));
    $result=mb_strlen($query)<3?['places'=>[]]:$service->search($query);
    echo json_encode(['ok'=>true]+$result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}catch(InvalidArgumentException $e){http_response_code(422);echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);}
catch(Throwable $e){http_response_code(503);error_log('Address service: '.$e->getMessage());echo json_encode(['ok'=>false,'error'=>'Address services are temporarily unavailable. Please try again.']);}
