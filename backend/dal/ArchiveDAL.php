<?php
require_once __DIR__ . '/Database.php';

class ArchiveDAL
{
    public function completed(): array
    {
        return Database::getConnection()->query("SELECT o.order_id,o.client_id,o.pickup_address,o.dropoff_address,
            o.service_type,o.price,o.notes,pod.submitted_at AS archive_date,r.route_id,r.courier_id,u.name AS courier_name,
            client.name AS client_name,v.vehicle_id,CONCAT_WS(' ',v.brand,v.model) AS vehicle_name,v.license_plate,
            IF(OCTET_LENGTH(pod.photo_content)>0,1,0) AS has_photo,IF(OCTET_LENGTH(pod.signature_content)>0,1,0) AS has_signature
            FROM orders o JOIN proof_of_delivery pod ON pod.order_id=o.order_id
            LEFT JOIN route r ON r.route_id=(SELECT MAX(ro.route_id) FROM route_order ro JOIN route done ON done.route_id=ro.route_id WHERE ro.order_id=o.order_id AND done.route_status='completed')
            LEFT JOIN courier_profile cp ON cp.courier_id=r.courier_id LEFT JOIN user u ON u.user_id=cp.user_id
            JOIN client_profile cl ON cl.client_id=o.client_id JOIN user client ON client.user_id=cl.user_id
            LEFT JOIN route_vehicle rv ON rv.route_id=r.route_id AND rv.vehicle_id=(SELECT MIN(vehicle_id) FROM route_vehicle WHERE route_id=r.route_id)
            LEFT JOIN vehicle v ON v.vehicle_id=rv.vehicle_id
            WHERE o.order_status='delivered' AND (OCTET_LENGTH(pod.photo_content)>0 OR OCTET_LENGTH(pod.signature_content)>0 OR NULLIF(pod.photo,'') IS NOT NULL OR NULLIF(pod.signature,'') IS NOT NULL)
            ORDER BY pod.submitted_at DESC,o.order_id DESC")->fetchAll();
    }

    public function profiles(): array
    {
        return Database::getConnection()->query("SELECT CONCAT('user-',u.user_id) AS archive_key,u.role,u.name,u.email,u.phone,u.nif,
            IF(u.role='courier',cp.address,cl.address) AS address,
            IF(u.role='courier',CONCAT('COU-',cp.courier_id),CONCAT('CLI-',cl.client_id)) AS code,
            COALESCE(u.closed_at,u.blocked_at,cp.blocked_at,cp.rejected_at) AS archive_date,
            CASE WHEN u.closed_at IS NOT NULL THEN 'Account Closed' WHEN u.account_status='blocked' OR cp.blocked_at IS NOT NULL THEN 'Blocked' ELSE 'Registration Rejected' END AS status,
            COALESCE(u.closure_reason,u.block_reason,cp.block_reason,cp.rejection_reason) AS reason
            FROM user u LEFT JOIN courier_profile cp ON cp.user_id=u.user_id LEFT JOIN client_profile cl ON cl.user_id=u.user_id
            WHERE u.role IN ('courier','client') AND (u.closed_at IS NOT NULL OR u.account_status='blocked' OR cp.blocked_at IS NOT NULL OR cp.approval_status='rejected')
              AND NOT EXISTS(SELECT 1 FROM archived_account a WHERE a.account_id=u.user_id AND a.role=u.role)
            UNION ALL SELECT CONCAT('company-',company_id),'company',company_name,email,phone,nif_company,address,
                COALESCE(company_code,CONCAT('COMP-',company_id)),COALESCE(closed_at,blocked_at,rejected_at),
                CASE WHEN closed_at IS NOT NULL THEN 'Account Closed' WHEN account_status='blocked' THEN 'Blocked' ELSE 'Registration Rejected' END,COALESCE(closure_reason,block_reason,rejection_reason)
            FROM company c WHERE (closed_at IS NOT NULL OR account_status='blocked' OR approval_status='rejected')
              AND NOT EXISTS(SELECT 1 FROM archived_account a WHERE a.role='company' AND a.account_id=c.company_id)
            UNION ALL SELECT CONCAT('snapshot-',archive_id),role,name,email,phone,nif,address,code,archived_at,'Account Closed',reason FROM archived_account
            ORDER BY archive_date DESC,archive_key")->fetchAll();
    }

    public function vehicles(): array
    {
        return Database::getConnection()->query("SELECT CONCAT('vehicle-',v.vehicle_id) AS archive_key,v.vehicle_id,v.license_plate,v.brand,v.model,v.type_name,
            COALESCE(c.company_name,(SELECT GROUP_CONCAT(DISTINCT u.name SEPARATOR ', ') FROM courier_vehicle cv JOIN courier_profile cp ON cp.courier_id=cv.courier_id JOIN user u ON u.user_id=cp.user_id WHERE cv.vehicle_id=v.vehicle_id)) AS owner_name,
            IF(v.company_id IS NOT NULL,CONCAT('COMP-',v.company_id),(SELECT GROUP_CONCAT(DISTINCT CONCAT('COU-',courier_id) SEPARATOR ', ') FROM courier_vehicle WHERE vehicle_id=v.vehicle_id)) AS owner_code,
            COALESCE(v.deleted_at,v.blocked_at,v.rejected_at) AS archive_date,CASE WHEN v.deleted_at IS NOT NULL THEN 'Removed from Fleet' WHEN v.operational_status='blocked' THEN 'Blocked' ELSE 'Registration Rejected' END AS status,
            COALESCE(v.removal_reason,v.block_reason,v.rejection_reason) AS reason,v.approval_status,v.operational_status
            FROM vehicle v LEFT JOIN company c ON c.company_id=v.company_id WHERE v.deleted_at IS NOT NULL OR v.operational_status='blocked' OR v.approval_status='rejected'
            UNION ALL SELECT CONCAT('snapshot-',archive_id),vehicle_id,license_plate,brand,model,type_name,owner_name,owner_code,archived_at,'Removed from Fleet',reason,approval_status,operational_status FROM archived_vehicle
            ORDER BY archive_date DESC,archive_key")->fetchAll();
    }

    public function payouts(): array
    {
        $db=Database::getConnection();
        $rows=$db->query('SELECT * FROM courier_payout ORDER BY processed_at DESC,payout_id DESC')->fetchAll();
        $items=[];
        foreach($db->query('SELECT * FROM courier_payout_order ORDER BY payout_id,order_id')->fetchAll() as $item) $items[$item['payout_id']][]=$item;
        foreach($rows as &$row) $row['orders']=$items[$row['payout_id']]??[];
        unset($row);
        return $rows;
    }

    public function inbound(): array
    {
        $rows=Database::getConnection()->query("SELECT a.*,
            IF(p.payment_id IS NULL,a.order_id,p.order_id) AS order_id,
            IF(p.payment_id IS NULL,a.client_id,o.client_id) AS client_id,
            IF(p.payment_id IS NULL,a.client_name,u.name) AS client_name,
            IF(p.payment_id IS NULL,a.client_company,cp.company_name) AS client_company,
            IF(p.payment_id IS NULL,a.service_type,o.service_type) AS service_type
            FROM client_payment_archive a LEFT JOIN payment p ON p.payment_id=a.payment_id
            LEFT JOIN orders o ON o.order_id=p.order_id LEFT JOIN client_profile cp ON cp.client_id=o.client_id
            LEFT JOIN user u ON u.user_id=cp.user_id ORDER BY a.paid_at DESC,a.payment_id DESC")->fetchAll();
        foreach($rows as &$row)$row['amount']=(int)$row['amount_cents']/100;
        unset($row);return $rows;
    }

    public function recordPayout(array $group,int $staffId,string $at): int
    {
        $db=Database::getConnection();
        $stmt=$db->prepare('INSERT INTO courier_payout(courier_id,courier_name,period,gross_cents,fee_cents,net_cents,processed_by,processed_at) VALUES(?,?,?,?,?,?,?,?)');
        $stmt->execute([$group['courier_id'],$group['courier_name'],$group['period'],$group['gross_cents'],$group['fee_cents'],$group['net_cents'],$staffId,$at]);
        $id=(int)$db->lastInsertId();
        $stmt=$db->prepare('INSERT INTO courier_payout_order(payout_id,order_id,submitted_at,service_type,gross_cents,fee_cents,net_cents) VALUES(?,?,?,?,?,?,?)');
        foreach($group['orders'] as $order) $stmt->execute([$id,$order['order_id'],$order['submitted_at'],$order['service_type'],$order['gross_cents'],$order['fee_cents'],$order['net_cents']]);
        return $id;
    }
}
