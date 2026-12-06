<?php
require_once __DIR__.'/../bll/AuthService.php';
require_once __DIR__.'/../dal/CompanyDAL.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
try{
    $session=AuthService::requireRole('company');$dal=new CompanyDAL();
    $action=$_GET['action']??'directory';$method=$_SERVER['REQUEST_METHOD'];
    if($method==='GET'&&$action==='directory'){$result=$dal->fleetDirectory((int)$session['company_id']);}
    elseif($method==='POST'&&in_array($action,['remove_vehicle','remove_courier'],true)){
        $data=json_decode(file_get_contents('php://input'),true);
        if(!is_array($data)||!filter_var($data['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))throw new InvalidArgumentException('Choose a valid vehicle or courier.');
        $reason=trim((string)($data['reason']??'Removed by company manager'));
        if($reason===''||mb_strlen($reason)>1000)throw new InvalidArgumentException('Provide a removal reason with up to 1000 characters.');
        $dal->removeFleetMember((int)$session['company_id'],$action==='remove_vehicle'?'vehicle':'courier',(int)$data['id'],$reason);
        $result=['message'=>'Removed successfully. The history has been preserved.'];
    }else{http_response_code(404);$result=['ok'=>false,'error'=>'Endpoint not found.'];}
    echo json_encode(array_merge(['ok'=>true],$result),JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){
    $code=$e instanceof InvalidArgumentException?400:($e instanceof DomainException?409:($e instanceof RuntimeException&&in_array($e->getCode(),[401,403])?$e->getCode():500));
    http_response_code($code);echo json_encode(['ok'=>false,'error'=>$code===500?'Could not update the fleet. Please try again.':$e->getMessage()]);
}
