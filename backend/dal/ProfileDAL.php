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
        $profileColumns=$role==='courier'?'p.courier_id,p.company_id,p.address,p.postal_code,p.city,p.iban,p.base_lat,p.base_long,p.birth_date,p.cc_number,p.profile_photo,(p.photo_content IS NOT NULL) AS has_photo':'p.*';
        $sql=$role==='company'
            ? 'SELECT *, company_name AS name, nif_company AS nif FROM company WHERE company_id=? AND closed_at IS NULL'
            : "SELECT $profileColumns,u.user_id,u.name,u.email,u.phone,u.nif,u.role,u.password_hash,(u.profile_photo IS NOT NULL) AS has_user_photo FROM user u JOIN $table p ON p.user_id=u.user_id WHERE u.user_id=? AND u.role=? AND u.closed_at IS NULL";
        $q=$this->db->prepare($sql);$q->execute($role==='company'?[$id]:[$id,$role]);
        $row=$q->fetch();if($row)$row['role']=$role;return $row?:null;
    }
    public function photo(int $id):array
    {
        $q=$this->db->prepare('SELECT profile_photo AS content,profile_photo_mime AS mime FROM user WHERE user_id=?');$q->execute([$id]);$photo=$q->fetch()?:[];
        if(!empty($photo['content']))return $photo;
        // Existing courier photos remain readable during the transition to user storage.
        $q=$this->db->prepare('SELECT photo_content AS content,photo_mime AS mime FROM courier_profile WHERE user_id=?');$q->execute([$id]);return $q->fetch()?:[];
    }
    public function savePhoto(int $id,?string $content,?string $mime):void
    {
        $q=$this->db->prepare('UPDATE user SET profile_photo=?,profile_photo_mime=? WHERE user_id=?');
        $q->bindValue(1,$content,$content===null?PDO::PARAM_NULL:PDO::PARAM_LOB);$q->bindValue(2,$mime);$q->bindValue(3,$id,PDO::PARAM_INT);$q->execute();
        if($content===null){$q=$this->db->prepare('UPDATE courier_profile SET photo_content=NULL,photo_mime=NULL,profile_photo=NULL WHERE user_id=?');$q->execute([$id]);}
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
    /** Validates and closes only the authenticated account, in a single transaction. */
    public function closeAccount(string $role,int $id,string $reason):void
    {
        $db=$this->db;$db->beginTransaction();
        try{
            $couriers=[];$vehicles=[];
            if($role==='company'){
                $q=$db->prepare('SELECT company_id,closed_at FROM company WHERE company_id=? FOR UPDATE');$q->execute([$id]);$account=$q->fetch();
                if(!$account||$account['closed_at']!==null)throw new DomainException('This account is already closed.');
                $q=$db->prepare('SELECT courier_id,user_id FROM courier_profile WHERE company_id=? ORDER BY courier_id FOR UPDATE');$q->execute([$id]);$couriers=$q->fetchAll();
                foreach($couriers as $courier){$q=$db->prepare('SELECT user_id FROM user WHERE user_id=? FOR UPDATE');$q->execute([$courier['user_id']]);}
                $q=$db->prepare('SELECT vehicle_id,operational_status FROM vehicle WHERE company_id=? AND deleted_at IS NULL ORDER BY vehicle_id FOR UPDATE');$q->execute([$id]);$vehicles=$q->fetchAll();
                $where='(cp.company_id=? OR v.company_id=?)';$params=[$id,$id];
            }elseif($role==='courier'){
                $q=$db->prepare('SELECT courier_id,user_id,company_id FROM courier_profile WHERE user_id=? FOR UPDATE');$q->execute([$id]);$courier=$q->fetch();
                if(!$courier)throw new DomainException('Courier profile not found.');$couriers=[$courier];
                $q=$db->prepare('SELECT closed_at FROM user WHERE user_id=? FOR UPDATE');$q->execute([$id]);$account=$q->fetch();
                if(!$account||$account['closed_at']!==null)throw new DomainException('This account is already closed.');
                if($courier['company_id']===null){
                    // Shared/reassigned vehicles are not owned exclusively by the closing account.
                    $q=$db->prepare("SELECT v.vehicle_id,v.operational_status FROM vehicle v WHERE v.company_id IS NULL AND v.deleted_at IS NULL
                        AND EXISTS(SELECT 1 FROM courier_vehicle cv WHERE cv.vehicle_id=v.vehicle_id AND cv.courier_id=? AND cv.is_active=1)
                        AND NOT EXISTS(SELECT 1 FROM courier_vehicle other WHERE other.vehicle_id=v.vehicle_id AND other.courier_id<>? AND other.is_active=1)
                        ORDER BY v.vehicle_id FOR UPDATE");$q->execute([$courier['courier_id'],$courier['courier_id']]);$vehicles=$q->fetchAll();
                }
                $where='r.courier_id=?';$params=[$courier['courier_id']];
            }else{
                $q=$db->prepare('SELECT closed_at FROM user WHERE user_id=? FOR UPDATE');$q->execute([$id]);$account=$q->fetch();
                if(!$account||$account['closed_at']!==null)throw new DomainException('This account is already closed.');
                $q=$db->prepare('SELECT client_id FROM client_profile WHERE user_id=? FOR UPDATE');$q->execute([$id]);$client=$q->fetchColumn();
                if(!$client)throw new DomainException('Client profile not found.');
                $q=$db->prepare("SELECT order_id FROM orders WHERE client_id=? AND order_status NOT IN ('delivered','cancelled','returned') LIMIT 1 FOR UPDATE");$q->execute([$client]);
                if($q->fetchColumn())throw new DomainException('You still have open orders, including any unpaid bookings. Cancel or complete them before closing your account.');
            }
            if($role!=='client'){
                $q=$db->prepare("SELECT o.order_id FROM route r JOIN courier_profile cp ON cp.courier_id=r.courier_id
                    JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id
                    LEFT JOIN route_vehicle rv ON rv.route_id=r.route_id LEFT JOIN vehicle v ON v.vehicle_id=rv.vehicle_id
                    WHERE $where AND r.route_status IN ('initiated','in_progress') AND o.order_status IN ('assigned','in_transit','failed','rto') LIMIT 1");$q->execute($params);
                if($q->fetchColumn()||array_filter($vehicles,fn($v)=>$v['operational_status']==='in_use'))throw new DomainException('You cannot close this account while there are active deliveries or In Service vehicles. Complete them first.');
            }
            $at=(new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
            if($role==='company'){
                $q=$db->prepare("UPDATE company SET account_status='inactive',closed_at=?,closure_reason=? WHERE company_id=?");$q->execute([$at,$reason,$id]);
            }elseif($role==='client'){
                $q=$db->prepare("UPDATE client_profile SET account_status='inactive',closed_at=?,closure_reason=? WHERE user_id=?");$q->execute([$at,$reason,$id]);
                $q=$db->prepare("UPDATE user SET account_status='inactive',closed_at=?,closure_reason=? WHERE user_id=?");$q->execute([$at,$reason,$id]);
            }
            foreach($couriers as $courier){
                $q=$db->prepare("UPDATE courier_profile SET account_status='inactive',is_available=0,removed_at=COALESCE(removed_at,?),removal_reason=COALESCE(removal_reason,?),closed_at=COALESCE(closed_at,?),closure_reason=COALESCE(closure_reason,?) WHERE courier_id=?");$q->execute([$at,$reason,$at,$reason,$courier['courier_id']]);
                $q=$db->prepare("UPDATE user SET account_status='inactive',closed_at=COALESCE(closed_at,?),closure_reason=COALESCE(closure_reason,?) WHERE user_id=?");$q->execute([$at,$reason,$courier['user_id']]);
                $q=$db->prepare('UPDATE courier_vehicle SET is_active=0 WHERE courier_id=?');$q->execute([$courier['courier_id']]);
            }
            foreach($vehicles as $vehicle){
                $q=$db->prepare("UPDATE vehicle SET operational_status='inactive',deleted_at=COALESCE(deleted_at,?),removal_reason=COALESCE(removal_reason,?) WHERE vehicle_id=?");$q->execute([$at,$reason,$vehicle['vehicle_id']]);
                $q=$db->prepare('UPDATE courier_vehicle SET is_active=0 WHERE vehicle_id=?');$q->execute([$vehicle['vehicle_id']]);
            }
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    private function update(string $table,string $key,int $id,array $values):void
    {
        if(!$values)return;
        $set=implode(',',array_map(fn($column)=>"`$column`=?",array_keys($values)));
        $q=$this->db->prepare("UPDATE $table SET $set WHERE $key=?");$q->execute([...array_values($values),$id]);
    }
}
