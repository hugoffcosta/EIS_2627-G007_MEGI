<?php
/** Integration checks against existing fixtures. All row changes roll back; no users are created. */
require_once __DIR__.'/../bll/ReweighService.php';
require_once __DIR__.'/../bll/PricingService.php';
class WeightMarginTestPDO extends PDO {
    public function beginTransaction(): bool { $this->exec('SAVEPOINT weight_margin_service'); return true; }
    public function commit(): bool { $this->exec('RELEASE SAVEPOINT weight_margin_service'); return true; }
    public function rollBack(): bool { $this->exec('ROLLBACK TO SAVEPOINT weight_margin_service'); return true; }
}
function verifyMargin(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
ob_start();session_save_path(sys_get_temp_dir());session_start();
$db=new WeightMarginTestPDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset='.DB_CHARSET,DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$reflection=new ReflectionProperty(Database::class,'connection');$reflection->setAccessible(true);$original=Database::getConnection();$reflection->setValue(null,$db);
$db->exec('START TRANSACTION');
try {
    $fixture=$db->query("SELECT o.order_id,r.route_id,cp.courier_id,cp.user_id FROM orders o JOIN route_order ro ON ro.order_id=o.order_id JOIN route r ON r.route_id=ro.route_id JOIN courier_profile cp ON cp.courier_id=r.courier_id JOIN user u ON u.user_id=cp.user_id LEFT JOIN company c ON c.company_id=cp.company_id WHERE ro.route_id=(SELECT MAX(latest.route_id) FROM route_order latest WHERE latest.order_id=o.order_id) AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL AND (cp.company_id IS NULL OR (c.account_status='active' AND c.closed_at IS NULL AND c.blocked_at IS NULL)) AND EXISTS(SELECT 1 FROM order_product op WHERE op.order_id=o.order_id) LIMIT 1")->fetch();
    verifyMargin((bool)$fixture,'An existing order with an active courier is needed.');
    $id=(int)$fixture['order_id'];
    $exec=function(string $sql,array $args=[])use($db){$q=$db->prepare($sql);$q->execute($args);return $q;};
    $exec("UPDATE route SET route_status='initiated' WHERE route_id=?",[$fixture['route_id']]);
    $exec('UPDATE product p JOIN order_product op ON op.product_id=p.product_id SET p.weight_kg=10,op.quantity=1 WHERE op.order_id=?',[$id]);
    $declared=(float)(new ReweighDAL())->findDeclaredTotals($id)['declared_weight_kg'];
    $admin=$db->query('SELECT admin_id,user_id FROM admin_profile LIMIT 1')->fetch();
    $settings=(new PricingDAL())->current();$historicalId=(int)$settings['setting_id'];
    $courierSession=['role'=>'courier','user_id'=>(int)$fixture['user_id'],'courier_id'=>(int)$fixture['courier_id']];
    $reset=function()use($exec,$id,$historicalId){$exec("UPDATE orders SET order_status='assigned',courier_phase='picked_up',actual_weight_kg=NULL,rto_fee=NULL,rto_reason=NULL,distance_km=5,pricing_setting_id=? WHERE order_id=?",[$historicalId,$id]);};
    $saveMargin=function($value)use($admin){
        $_SESSION=['role'=>'admin','admin_id'=>(int)$admin['admin_id'],'user_id'=>(int)$admin['user_id']];
        $data=(new PricingService())->get();$data['weight_margin_percent']=$value;
        return (new PricingService())->save($data);
    };
    foreach([-1,1000,1.234]as$invalid){try{$saveMargin($invalid);throw new RuntimeException('Invalid margin accepted.');}catch(InvalidArgumentException $expected){}}
    foreach([['standard',5,1.05,false],['standard',5,1.051,true],['standard',5,0.9,false],['express',5,1.05,false],['express',5,1.051,true],['standard',0,1,false],['standard',0,1.001,true],['standard',10,1.06,false],['standard',2.5,1.03,true]]as[$regime,$margin,$factor,$rto]){
        $saved=$saveMargin($margin);verifyMargin($saved['weight_margin_percent']===$margin*1.0,'Margin did not persist through Admin settings.');
        $_SESSION=$courierSession;$reset();$exec('UPDATE orders SET service_type=? WHERE order_id=?',[$regime,$id]);
        $result=(new ReweighService())->measure($id,round($declared*$factor,2));
        verifyMargin($result['rto']===$rto,'Unexpected RTO result for '.$regime.' / '.$margin.'%.');
        verifyMargin($result['weight_margin_percent']===$margin*1.0,'Historical margin used instead of current margin.');
        verifyMargin(abs($result['maximum_weight_kg']-$declared*(1+$margin/100))<0.000001,'Incorrect permitted weight.');
        $weight=$exec('SELECT actual_weight_kg FROM orders WHERE order_id=?',[$id])->fetchColumn();verifyMargin(abs((float)$weight-$result['actual_weight_kg'])<0.000001,'Measurement was not stored.');
    }
    $reset();$exec("UPDATE orders SET courier_phase='in_transit' WHERE order_id=?",[$id]);$_SESSION=$courierSession;
    try{(new ReweighService())->measure($id,$declared);throw new RuntimeException('In Transit weighing was accepted.');}catch(RuntimeException $expected){verifyMargin($expected->getCode()===403,'Wrong rejection for In Transit.');}
} finally { $db->exec('ROLLBACK');$reflection->setValue(null,$original);session_destroy();ob_end_clean(); }
echo "Weight margin: Admin validation/persistence, Standard/Express boundaries, zero/decimal margins, live changes and Picked up restriction OK; changes rolled back.\n";
