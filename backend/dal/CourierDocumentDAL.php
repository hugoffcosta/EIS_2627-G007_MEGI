<?php
require_once __DIR__.'/Database.php';

/** Complete courier documents live in SQL; profile columns retain authenticated URLs. */
class CourierDocumentDAL
{
    public const COLUMNS=['profile_photo','iban_proof_doc','identity_doc','driving_license_doc','criminal_record_doc','company_certificate_doc'];
    public function store(int $courierId,string $kind,array $file):string
    {
        if(!in_array($kind,self::COLUMNS,true))throw new InvalidArgumentException('Invalid courier document type.');
        $db=Database::getConnection();
        $q=$db->prepare('INSERT INTO courier_document(courier_id,document_kind,file_name,mime_type,file_size,sha256,content) VALUES(?,?,?,?,?,?,?)');
        $q->execute([$courierId,$kind,$file['name'],$file['mime_type'],strlen($file['content']),hash('sha256',$file['content']),$file['content']]);
        return 'backend/api/courier_document.php?id='.(int)$db->lastInsertId();
    }
    public function find(int $id):?array
    {
        $q=Database::getConnection()->prepare('SELECT d.*,cp.user_id FROM courier_document d JOIN courier_profile cp ON cp.courier_id=d.courier_id WHERE d.document_id=?');$q->execute([$id]);return $q->fetch()?:null;
    }
    public function content(array $document):string
    {
        $content=$document['content'];
        if(strlen($content)!==(int)$document['file_size']||!hash_equals($document['sha256'],hash('sha256',$content)))throw new RuntimeException('The stored courier document failed its integrity check.');
        return $content;
    }
}
