<?php
require_once __DIR__.'/AuthService.php';

/** Read-only transport document. Never creates a file or changes order state. */
class TransportGuideService
{
    public function load(int $id): array
    {
        AuthService::startSession();
        $role=$_SESSION['role']??'';
        if(!in_array($role,['staff','admin','courier','client'],true))throw new RuntimeException('Access denied.',empty($role)?401:403);
        $session=AuthService::requireRole($role);
        if($id<1)throw new InvalidArgumentException('Invalid order ID.');
        $db=Database::getConnection();
        $active=$db->prepare("SELECT user_id FROM user WHERE user_id=? AND role=? AND account_status='active' AND closed_at IS NULL AND blocked_at IS NULL");$active->execute([$session['user_id']??0,$role]);
        if(!$active->fetchColumn())throw new RuntimeException('Your account is not active.',403);
        $q=$db->prepare("SELECT o.order_id,o.created_at,o.order_status,o.courier_phase,o.service_type,
            o.pickup_address,o.dropoff_address,o.distance_km,o.pickup_at,o.expected_delivery_time,
            o.requested_delivery_at,o.actual_weight_kg,o.price,
            cu.user_id AS client_user_id,cu.name AS client_name,cu.nif AS client_nif,cu.email AS client_email,cu.phone AS client_phone,
            cl.company_name AS client_company,r.route_id,r.route_status,
            cr.user_id AS courier_user_id,cr.company_id,du.name AS courier_name,du.phone AS courier_phone,
            c.company_name,c.nif_company,v.brand,v.model,v.license_plate
            FROM orders o JOIN client_profile cl ON cl.client_id=o.client_id JOIN user cu ON cu.user_id=cl.user_id
            LEFT JOIN route r ON r.route_id=(SELECT MAX(ro.route_id) FROM route_order ro JOIN route rr ON rr.route_id=ro.route_id WHERE ro.order_id=o.order_id AND rr.route_status<>'cancelled')
            LEFT JOIN courier_profile cr ON cr.courier_id=r.courier_id LEFT JOIN user du ON du.user_id=cr.user_id
            LEFT JOIN company c ON c.company_id=cr.company_id
            LEFT JOIN vehicle v ON v.vehicle_id=(SELECT rv.vehicle_id FROM route_vehicle rv WHERE rv.route_id=r.route_id ORDER BY (rv.end_time IS NULL) DESC,rv.start_time DESC,rv.vehicle_id DESC LIMIT 1)
            WHERE o.order_id=?");
        $q->execute([$id]);$order=$q->fetch();
        if(!$order)throw new DomainException('Order not found.');
        if(($role==='client'&&(int)$order['client_user_id']!==(int)($session['user_id']??0))||
           ($role==='courier'&&(int)$order['courier_user_id']!==(int)($session['user_id']??0)))throw new RuntimeException('Access denied for this order.',403);
        $q=$db->prepare('SELECT p.product_id,p.description,p.weight_kg,p.volume_m3,op.quantity FROM order_product op JOIN product p ON p.product_id=op.product_id WHERE op.order_id=? ORDER BY p.product_id');
        $q->execute([$id]);$items=$q->fetchAll();$weight=0;$volume=0;
        foreach($items as &$item){$item['total_weight']=(float)$item['weight_kg']*(int)$item['quantity'];$item['total_volume']=(float)$item['volume_m3']*(int)$item['quantity'];$item['volumetric_weight']=$item['total_volume']*200;$item['chargeable_weight']=max($item['total_weight'],$item['volumetric_weight']);$weight+=$item['total_weight'];$volume+=$item['total_volume'];}unset($item);
        $actual=$order['actual_weight_kg']!==null?(float)$order['actual_weight_kg']:$weight;
        $q=$db->prepare("SELECT payment_method,payment_status,paid_at FROM payment WHERE order_id=? AND payment_type='order' ORDER BY (payment_status='approved') DESC,payment_id DESC LIMIT 1");$q->execute([$id]);
        return ['order'=>$order,'items'=>$items,'payment'=>$q->fetch()?:[], 'actual_weight'=>$actual,'declared_weight'=>$weight,'volume'=>$volume,'volumetric_weight'=>$volume*200,'chargeable_weight'=>max($actual,$volume*200)];
    }
}
