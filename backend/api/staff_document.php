<?php
require_once __DIR__.'/../bll/AuthService.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
 AuthService::requireRole('admin');$q=Database::getConnection()->prepare('SELECT * FROM staff_document WHERE document_id=?');$q->execute([(int)($_GET['id']??0)]);$doc=$q->fetch();
 if(!$doc){http_response_code(404);exit('Document not found.');}
 if(strlen($doc['content'])!==(int)$doc['file_size']||hash('sha256',$doc['content'])!==$doc['sha256'])throw new RuntimeException('Document integrity check failed.');
 header('Content-Type: '.$doc['mime_type']);header('Content-Length: '.strlen($doc['content']));header("Content-Disposition: ".(($_GET['download']??'')==='1'?'attachment':'inline')."; filename*=UTF-8''".rawurlencode($doc['file_name']));echo $doc['content'];
}catch(Throwable $e){$code=in_array($e->getCode(),[401,403],true)?$e->getCode():500;http_response_code($code);echo $code===500?'Could not load document.':$e->getMessage();}
