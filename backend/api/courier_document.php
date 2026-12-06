<?php
require_once __DIR__.'/../bll/AuthService.php';
require_once __DIR__.'/../dal/CourierDocumentDAL.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    AuthService::startSession();$role=$_SESSION['role']??'';
    if(!in_array($role,['staff','admin','courier'],true)){http_response_code($role?403:401);exit('Access denied.');}
    $session=AuthService::requireRole($role);
    $dal=new CourierDocumentDAL();$document=$dal->find((int)($_GET['id']??$_GET['document_id']??0));
    if(!$document){http_response_code(404);exit('Document not found.');}
    if($role==='courier'&&(int)$document['user_id']!==(int)$session['user_id']){http_response_code(403);exit('Access denied.');}
    $content=$dal->content($document);header('Content-Type: '.$document['mime_type']);
    $disposition=($_GET['download']??'')==='1'?'attachment':'inline';
    header("Content-Disposition: $disposition; filename*=UTF-8''".rawurlencode($document['file_name']));
    header('Content-Length: '.strlen($content));echo $content;
}catch(Throwable $e){http_response_code(in_array($e->getCode(),[401,403],true)?$e->getCode():500);echo 'Could not load the courier document.';}
