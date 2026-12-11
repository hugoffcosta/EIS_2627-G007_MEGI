<?php
/** Integration audit: php backend/tests/DispatchPriorityTest.php
 * Uses a rollback-only transaction, including all synthetic users/offers/settings.
 */
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../bll/DispatchService.php';
require_once __DIR__.'/../bll/OrderService.php';
require_once __DIR__.'/../bll/PricingService.php';
class DispatchAuditPDO extends PDO
{
    private int $depth=0;
    public function beginTransaction():bool{if(!$this->depth)parent::beginTransaction();else $this->exec('SAVEPOINT dispatch_audit_'.$this->depth);$this->depth++;return true;}
    public function commit():bool{$this->depth--;if(!$this->depth)return parent::commit();$this->exec('RELEASE SAVEPOINT dispatch_audit_'.$this->depth);return true;}
    public function rollBack():bool{$this->depth--;if(!$this->depth)return parent::rollBack();$this->exec('ROLLBACK TO SAVEPOINT dispatch_audit_'.$this->depth);return true;}
}
function verify($condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$db=new DispatchAuditPDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
(new ReflectionProperty(Database::class,'connection'))->setValue(null,$db);
session_save_path(sys_get_temp_dir());session_start();$originalSession=$_SESSION;
$q=static function(string $sql,array $args=[])use($db){$stmt=$db->prepare($sql);$stmt->execute($args);return $stmt;};
$now=new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon'));$at=$now->format('Y-m-d H:i:s');
$db->beginTransaction();
try{
    $db->exec('UPDATE courier_profile SET is_available=0');
    $client=(int)$db->query('SELECT client_id FROM client_profile LIMIT 1')->fetchColumn();
    $admin=$db->query('SELECT admin_id,user_id FROM admin_profile LIMIT 1')->fetch();
    $type=$db->query('SELECT type_name FROM vehicle_type LIMIT 1')->fetchColumn();
    $category=(int)$db->query('SELECT category_id FROM category LIMIT 1')->fetchColumn();
    verify($client&&$admin&&$type&&$category,'Import the existing application schema and reference data first.');
    $token=bin2hex(random_bytes(5));$hash=password_hash('Audit fixture only',PASSWORD_DEFAULT);
    $q("INSERT INTO company(company_name,email,password_hash,nif_company,approval_status,account_status) VALUES(?,?,?,?,'approved','active')",['Dispatch audit '.$token,'dispatch-company-'.$token.'@example.invalid',$hash,(string)random_int(800000000,899999999)]);$company=(int)$db->lastInsertId();
    $couriers=[];$vehicles=[];$users=[];
    for($i=0;$i<4;$i++){
        $q("INSERT INTO user(username,email,password_hash,name,role,account_status) VALUES(?,?,?,?,'courier','active')",['dispatch-'.$token.'-'.$i,'dispatch-'.$token.'-'.$i.'@example.invalid',$hash,'Dispatch fixture '.$i]);$users[$i]=(int)$db->lastInsertId();
        $lat=41+($i===0?.001:$i*.01);
        $q("INSERT INTO courier_profile(user_id,company_id,approval_status,is_available,current_lat,current_long,location_updated_at,base_lat,base_long) VALUES(?,?,'approved',1,?,-8,?,?, -8)",[$users[$i],$i===3?$company:null,$i===1?null:$lat,$at,$lat]);$couriers[$i]=(int)$db->lastInsertId();
        $q("INSERT INTO vehicle(company_id,type_name,license_plate,brand,model,max_weight_kg,max_vol_m3,approval_status,operational_status) VALUES(?,?,?,'Audit','Fixture',?,10,'approved','available')",[$i===3?$company:null,$type,substr($token,0,6).'-'.$i,$i===0?5:100]);$vehicles[$i]=(int)$db->lastInsertId();
        $q('INSERT INTO courier_vehicle(courier_id,vehicle_id,is_active) VALUES(?,?,1)',[$couriers[$i],$vehicles[$i]]);
        $q("INSERT INTO work_preference(courier_id,regime_type,month,year) VALUES(?,'standard',?,?)",[$couriers[$i],(int)$now->format('n'),(int)$now->format('Y')]);
    }
    $newOrder=static function(string $mode)use($q,$db,$client,$category,$now){
        $q("INSERT INTO orders(client_id,origin_lat,origin_long,dest_lat,dest_long,service_type,price,order_status,created_at,status_updated_at,expected_delivery_time) VALUES(?,41,-8,41.5,-8.5,?,25,'paid','2000-01-01','2000-01-01',?)",[$client,$mode,$now->modify('+2 days')->format('Y-m-d H:i:s')]);$id=(int)$db->lastInsertId();
        $q('INSERT INTO product(client_id,category_id,description,weight_kg,volume_m3) VALUES(?,?,?,5,0.5)',[$client,$category,'Dispatch fixture']);$product=(int)$db->lastInsertId();$q('INSERT INTO order_product(order_id,product_id,quantity) VALUES(?,?,2)',[$id,$product]);
        $q("INSERT INTO payment(order_id,payment_type,payment_method,payment_status,paid_at,courier_amount,comission_amount) VALUES(?,'order','card','approved',?,20,5)",[$id,$now->modify('-1 hour')->format('Y-m-d H:i:s')]);return $id;
    };
    $pending=static fn(int $id)=>$q("SELECT *,TIMESTAMPDIFF(SECOND,offered_at,expires_at) AS duration FROM dispatch_offer WHERE order_id=? AND response='pending'",[$id])->fetch();
    $login=static function(int $i)use($users,$couriers){$_SESSION=['role'=>'courier','user_id'=>$users[$i],'courier_id'=>$couriers[$i]];};
    $dispatch=new DispatchService();
    foreach(['standard','express'] as $mode){
        foreach($couriers as $cid)$q('UPDATE work_preference SET regime_type=? WHERE courier_id=?',[$mode,$cid]);
        $current=(new PricingDAL())->current();$q('UPDATE pricing_settings SET priority_offer_timeout_minutes=7 WHERE setting_id=?',[$current['setting_id']]);
        if($mode==='express')$q('UPDATE vehicle SET max_weight_kg=100,max_vol_m3=0.1 WHERE vehicle_id=?',[$vehicles[0]]);
        $id=$newOrder($mode);$dispatch->run();$offer=$pending($id);
        verify($offer&&(int)$offer['courier_id']===$couriers[1]&&(int)$offer['duration']===420,$mode.': wrong nearest eligible courier / DB timeout.');
        verify(isset($dispatch->offersForCourier($couriers[1])[$id])&&!isset($dispatch->offersForCourier($couriers[2])[$id]),$mode.': initial offer was not exclusive.');
        try{$dispatch->acceptOffer($id,$couriers[2],$mode);throw new RuntimeException('Non-priority courier accepted before deadline.');}catch(DomainException $e){}
        $_SESSION=['role'=>'admin','admin_id'=>$admin['admin_id'],'user_id'=>$admin['user_id']];$values=(new PricingDAL())->current();$values['priority_offer_timeout_minutes']=11;(new PricingService())->save($values);
        $offer=$pending($id);verify((int)$offer['duration']===660,$mode.': Admin change did not update pending deadline.');
        $shown=$dispatch->offersForCourier($couriers[1])[$id]??null;verify($shown&&$shown['seconds_left']>=655&&$shown['seconds_left']<=660&&!$shown['open_to_all'],$mode.': countdown differs from SQL deadline.');
        if($mode==='express'){
            $login(1);$dispatch->decline($id);verify(!$pending($id),': refusal created a second priority offer.');
            verify(!isset($dispatch->offersForCourier($couriers[2])[$id]),': refusal opened pool before deadline.');
        }
        $q('UPDATE dispatch_offer SET offered_at=?,expires_at=? WHERE offer_id=?',[$now->modify('-12 minutes')->format('Y-m-d H:i:s'),$now->modify('-1 minute')->format('Y-m-d H:i:s'),$offer['offer_id']]);
        $dispatch->run();verify(!$pending($id),$mode.': a second exclusive offer was created after expiry.');
        foreach([1,2,3] as $i){$shown=$dispatch->offersForCourier($couriers[$i])[$id]??null;verify($shown&&$shown['open_to_all']&&$shown['offer_id']===null&&$shown['seconds_left']===null,$mode.': eligible pool courier cannot see open order.');}
        verify(!isset($dispatch->offersForCourier($couriers[0])[$id]),$mode.': insufficient vehicle capacity admitted to pool.');
        $q('UPDATE work_preference SET regime_type=? WHERE courier_id=?',[$mode==='express'?'standard':'express',$couriers[2]]);
        verify(!isset($dispatch->offersForCourier($couriers[2])[$id]),$mode.': pool leaked across service regimes.');
        try{$dispatch->acceptOffer($id,$couriers[2],$mode);throw new RuntimeException('Wrong work regime accepted pool order.');}catch(DomainException $e){}
        $q('UPDATE work_preference SET regime_type=? WHERE courier_id=?',[$mode,$couriers[2]]);
        verify((int)$q('SELECT COUNT(*) FROM dispatch_offer WHERE order_id=?',[$id])->fetchColumn()===1,$mode.': queue restarted after initial window.');
        $login(3);(new OrderService())->accept($id,$vehicles[3]);verify($q('SELECT order_status FROM orders WHERE order_id=?',[$id])->fetchColumn()==='assigned',$mode.': far affiliate courier could not accept open order.');
        $login(2);try{(new OrderService())->accept($id,$vehicles[2]);throw new RuntimeException('Same order accepted twice.');}catch(DomainException $e){}
        echo strtoupper($mode).": nearest-only window, Admin timeout/countdown, whole eligible pool after expiry, capacity/regime filters and first acceptance PASS\n";
    }
    $method=new ReflectionMethod(DispatchService::class,'location');
    verify($method->invoke($dispatch,['current_lat'=>0,'current_long'=>0,'location_updated_at'=>$at])===[0.0,0.0],'Zero coordinates rejected.');
    verify($method->invoke($dispatch,['current_lat'=>41,'current_long'=>-8,'location_updated_at'=>'2000-01-01','last_lat'=>42,'last_lng'=>-7,'last_at'=>$at])===[42.0,-7.0],'Stale GPS overrides a newer confirmed delivery.');
}finally{
    $db->rollBack();$_SESSION=$originalSession;session_destroy();
}
echo "All audit fixtures rolled back; existing business data preserved.\n";
