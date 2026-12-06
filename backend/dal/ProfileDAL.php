<?php
require_once __DIR__ . '/Database.php';

class ProfileDAL
{
    private PDO $db;
    private const TABLES = ['courier'=>'courier_profile','client'=>'client_profile','staff'=>'staff_profile','admin'=>'admin_profile','company'=>'company'];
    public function __construct() { $this->db = Database::getConnection(); }
    public function find(string $role, int $id): ?array
    {
        $table=self::TABLES[$role];
        $profileColumns=$role==='courier'?'p.courier_id,p.company_id,p.address,p.postal_code,p.city,p.iban,p.birth_date,p.cc_number,p.profile_photo,(p.photo_content IS NOT NULL) AS has_photo':'p.*';
        $sql=$role==='company'
            ? 'SELECT *, company_name AS name, nif_company AS nif FROM company WHERE company_id=? AND closed_at IS NULL'
            : "SELECT $profileColumns,u.user_id,u.name,u.email,u.phone,u.nif,u.role,u.password_hash FROM user u JOIN $table p ON p.user_id=u.user_id WHERE u.user_id=? AND u.role=? AND u.closed_at IS NULL";
        $q=$this->db->prepare($sql);$q->execute($role==='company'?[$id]:[$id,$role]);
        $row=$q->fetch();if($row)$row['role']=$role;return $row?:null;
    }
    public function photo(int $id):array
    {
        $q=$this->db->prepare('SELECT photo_content AS content,photo_mime AS mime FROM courier_profile WHERE user_id=?');$q->execute([$id]);return $q->fetch()?:[];
    }
    public function savePhoto(int $id,string $content,string $mime):void
    {
        $q=$this->db->prepare('UPDATE courier_profile SET photo_content=?,photo_mime=? WHERE user_id=?');$q->execute([$content,$mime,$id]);
    }
    public function used(string $role, string $field, string $value, int $id): bool
    {
        $table=$role==='company'?'company':'user';$key=$role==='company'?'company_id':'user_id';
        $column=$role==='company'&&$field==='nif'?'nif_company':$field;
        if(!in_array($column,['email','nif','nif_company'],true))throw new LogicException('Invalid identity field');
        $q=$this->db->prepare("SELECT 1 FROM $table WHERE $column=? AND $key<>?");$q->execute([$value,$id]);return (bool)$q->fetchColumn();
    }
    public function save(string $role, int $id, array $common, array $profile): void
    {
        if($role==='company') {
            $common['company_name']=$common['name'];unset($common['name']);
            $common['nif_company']=$common['nif'];unset($common['nif']);
            $this->update('company','company_id',$id,array_merge($common,$profile));
        }else{
            $this->update('user','user_id',$id,$common);
            $this->update(self::TABLES[$role],'user_id',$id,$profile);
        }
    }
    private function update(string $table,string $key,int $id,array $values):void
    {
        if(!$values)return;
        $set=implode(',',array_map(fn($column)=>"`$column`=?",array_keys($values)));
        $q=$this->db->prepare("UPDATE $table SET $set WHERE $key=?");$q->execute([...array_values($values),$id]);
    }
}
