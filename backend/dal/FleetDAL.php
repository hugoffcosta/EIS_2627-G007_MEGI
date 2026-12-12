<?php
require_once __DIR__ . '/Database.php';

class FleetDAL
{
    public function directory(): array
    {
        $db = Database::getConnection();
        $companies = $db->query("SELECT company_id, company_code, company_name, manager_name, iban, nif_company AS nif, email, phone, address
                                FROM company WHERE approval_status='approved' AND closed_at IS NULL AND account_status='active' AND blocked_at IS NULL ORDER BY company_name")->fetchAll();
        $couriers = $db->query("SELECT cp.courier_id, cp.company_id, cp.is_available, u.user_id, u.name, u.nif, u.email, u.phone,
                cp.address, cp.iban, c.company_name,
                (SELECT COALESCE(ROUND(AVG(rev.score),2),0) FROM review rev WHERE rev.courier_id=cp.courier_id) AS rating,
                (SELECT COUNT(*) FROM review rev WHERE rev.courier_id=cp.courier_id) AS rating_count,
                (SELECT wp.regime_type FROM work_preference wp WHERE wp.courier_id=cp.courier_id
                   AND wp.month=MONTH(CURDATE()) AND wp.year=YEAR(CURDATE()) ORDER BY wp.preference_id DESC LIMIT 1) AS work_mode,
                EXISTS (SELECT 1 FROM route r JOIN route_order ro ON ro.route_id=r.route_id
                        JOIN orders o ON o.order_id=ro.order_id
                        WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress')
                          AND o.order_status IN ('assigned','in_transit','failed','rto')) AS in_service,
                EXISTS (SELECT 1 FROM sos_incident s JOIN route r ON r.route_id=s.route_id
                        WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress')
                          AND s.status IN ('open','in_progress')) AS blocked
                FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id
                LEFT JOIN company c ON c.company_id=cp.company_id
                WHERE cp.approval_status='approved' AND cp.removed_at IS NULL AND u.account_status='active' AND u.closed_at IS NULL AND cp.blocked_at IS NULL AND (cp.company_id IS NULL OR (c.account_status='active' AND c.blocked_at IS NULL AND c.closed_at IS NULL)) ORDER BY u.name")->fetchAll();
        $vehicles = $db->query("SELECT v.vehicle_id, v.company_id, v.license_plate, v.brand, v.model, v.year, v.type_name,
                v.approval_status, v.operational_status, v.max_weight_kg, v.max_vol_m3,
                v.registration_doc, v.insurance_expiry_doc, v.inspection_expiry_doc,
                EXISTS (SELECT 1 FROM route_vehicle rv JOIN route r ON r.route_id=rv.route_id
                        JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id
                        WHERE rv.vehicle_id=v.vehicle_id AND rv.end_time IS NULL
                          AND r.route_status IN ('initiated','in_progress')
                          AND o.order_status IN ('assigned','in_transit','failed','rto')) AS in_service,
                EXISTS (SELECT 1 FROM route_vehicle rv JOIN route r ON r.route_id=rv.route_id
                        JOIN sos_incident s ON s.route_id=r.route_id
                        WHERE rv.vehicle_id=v.vehicle_id AND rv.end_time IS NULL
                          AND r.route_status IN ('initiated','in_progress') AND s.status IN ('open','in_progress')) AS blocked
                FROM vehicle v WHERE v.deleted_at IS NULL AND v.approval_status='approved'
                  AND v.operational_status NOT IN ('inactive','blocked') AND v.blocked_at IS NULL
                  AND (v.company_id IS NULL OR EXISTS(SELECT 1 FROM company owner WHERE owner.company_id=v.company_id AND owner.account_status='active' AND owner.blocked_at IS NULL AND owner.closed_at IS NULL)) ORDER BY v.vehicle_id")->fetchAll();
        $links = $db->query('SELECT courier_id, vehicle_id FROM courier_vehicle WHERE is_active=1')->fetchAll();
        return compact('companies', 'couriers', 'vehicles', 'links');
    }

    /** All state changes are atomic; locks serialize with accepting deliveries. */
    public function block(string $kind,int $id,string $reason):void
    {
        $db=Database::getConnection();$db->beginTransaction();
        try{
            $couriers=[];$vehicles=[];
            if($kind==='company'){
                $q=$db->prepare('SELECT * FROM company WHERE company_id=? FOR UPDATE');$q->execute([$id]);$company=$q->fetch();
                if(!$company||$company['approval_status']!=='approved'||$company['closed_at']!==null||$company['blocked_at']!==null)throw new DomainException('This company is no longer active.');
                $q=$db->prepare('SELECT cp.courier_id,cp.user_id FROM courier_profile cp WHERE cp.company_id=? AND cp.removed_at IS NULL ORDER BY cp.courier_id FOR UPDATE');$q->execute([$id]);$couriers=$q->fetchAll();
                $q=$db->prepare("SELECT vehicle_id,operational_status FROM vehicle WHERE company_id=? AND deleted_at IS NULL AND operational_status<>'inactive' ORDER BY vehicle_id FOR UPDATE");$q->execute([$id]);$vehicles=$q->fetchAll();
            }elseif($kind==='courier'){
                $q=$db->prepare('SELECT courier_id,user_id,blocked_at,removed_at,approval_status FROM courier_profile WHERE courier_id=? FOR UPDATE');$q->execute([$id]);$courier=$q->fetch();
                if(!$courier||$courier['approval_status']!=='approved'||$courier['blocked_at']!==null||$courier['removed_at']!==null)throw new DomainException('This courier is no longer active.');$couriers=[$courier];
            }else{
                $q=$db->prepare('SELECT vehicle_id,operational_status,deleted_at,blocked_at FROM vehicle WHERE vehicle_id=? FOR UPDATE');$q->execute([$id]);$vehicle=$q->fetch();
                if(!$vehicle||$vehicle['deleted_at']!==null||$vehicle['blocked_at']!==null||$vehicle['operational_status']==='inactive')throw new DomainException('This vehicle is no longer active.');$vehicles=[$vehicle];
            }
            foreach($couriers as $courier){
                $q=$db->prepare('SELECT closed_at FROM user WHERE user_id=? FOR UPDATE');$q->execute([$courier['user_id']]);
                if($kind==='courier'&&$q->fetchColumn()!==null)throw new DomainException('This courier account is closed.');
            }
            // Validate by assignment, not by a potentially stale availability badge.
            if($kind==='company'){$where='(cp.company_id=? OR v.company_id=?)';$params=[$id,$id];}
            elseif($kind==='courier'){$where='r.courier_id=?';$params=[$id];}
            else{$where='rv.vehicle_id=? AND rv.end_time IS NULL';$params=[$id];}
            $q=$db->prepare("SELECT o.order_id FROM route r JOIN courier_profile cp ON cp.courier_id=r.courier_id
                JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id
                LEFT JOIN route_vehicle rv ON rv.route_id=r.route_id LEFT JOIN vehicle v ON v.vehicle_id=rv.vehicle_id
                WHERE $where AND r.route_status IN ('initiated','in_progress') AND o.order_status IN ('assigned','in_transit','failed','rto') LIMIT 1");$q->execute($params);
            if($q->fetchColumn()||array_filter($vehicles,fn($v)=>$v['operational_status']==='in_use'))throw new DomainException('Blocking is not allowed while this '. $kind .' has an active delivery / In Service vehicle. Finish the deliveries first.');
            $at=(new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
            if($kind==='company'){$q=$db->prepare("UPDATE company SET account_status='blocked',blocked_at=?,block_reason=? WHERE company_id=?");$q->execute([$at,$reason,$id]);}
            foreach($couriers as $courier){
                $q=$db->prepare("UPDATE courier_profile SET account_status='blocked',blocked_at=COALESCE(blocked_at,?),block_reason=COALESCE(block_reason,?),is_available=0 WHERE courier_id=?");$q->execute([$at,$reason,$courier['courier_id']]);
                $q=$db->prepare("UPDATE user SET account_status=IF(closed_at IS NULL,'blocked','inactive'),blocked_at=COALESCE(blocked_at,?),block_reason=COALESCE(block_reason,?) WHERE user_id=?");$q->execute([$at,$reason,$courier['user_id']]);
            }
            foreach($vehicles as $vehicle){$q=$db->prepare("UPDATE vehicle SET operational_status='blocked',blocked_at=COALESCE(blocked_at,?),block_reason=COALESCE(block_reason,?) WHERE vehicle_id=?");$q->execute([$at,$reason,$vehicle['vehicle_id']]);}
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Only an independent courier can retire an exclusively assigned personal vehicle. */
    public function removeIndependentVehicle(int $courierId,int $vehicleId,string $reason):void
    {
        $db=Database::getConnection();$db->beginTransaction();
        try{
            // Same courier/vehicle lock order as acceptance, so removal cannot race a new delivery.
            $q=$db->prepare("SELECT company_id FROM courier_profile WHERE courier_id=? AND approval_status='approved' AND removed_at IS NULL FOR UPDATE");
            $q->execute([$courierId]);$courier=$q->fetch();
            if(!$courier||$courier['company_id']!==null)throw new RuntimeException('Only independent couriers can remove their own vehicles.',403);
            $q=$db->prepare('SELECT * FROM vehicle WHERE vehicle_id=? FOR UPDATE');$q->execute([$vehicleId]);$vehicle=$q->fetch();
            $q=$db->prepare('SELECT courier_id FROM courier_vehicle WHERE vehicle_id=? AND courier_id=? AND is_active=1 FOR UPDATE');$q->execute([$vehicleId,$courierId]);
            if(!$vehicle||$vehicle['company_id']!==null||!$q->fetchColumn())throw new RuntimeException('This vehicle is not assigned to your independent courier account.',403);
            if($vehicle['deleted_at']!==null||$vehicle['operational_status']==='inactive')throw new DomainException('This vehicle is already inactive or removed.');
            $q=$db->prepare("SELECT o.order_id FROM route_vehicle rv JOIN route r ON r.route_id=rv.route_id
                JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id
                WHERE rv.vehicle_id=? AND rv.end_time IS NULL AND r.route_status IN ('initiated','in_progress')
                  AND o.order_status IN ('assigned','in_transit','failed','rto') LIMIT 1");$q->execute([$vehicleId]);
            if($vehicle['operational_status']==='in_use'||$q->fetchColumn())throw new DomainException('This vehicle is In Service and cannot be removed until all active deliveries are finished.');
            $q=$db->prepare('SELECT courier_id FROM courier_vehicle WHERE vehicle_id=? AND courier_id<>? AND is_active=1 FOR UPDATE');$q->execute([$vehicleId,$courierId]);
            if($q->fetchColumn())throw new DomainException('This vehicle is shared with another courier. Contact Staff before removing it.');
            $at=(new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
            $q=$db->prepare("UPDATE vehicle SET operational_status='inactive',deleted_at=?,removal_reason=? WHERE vehicle_id=?");$q->execute([$at,$reason,$vehicleId]);
            $q=$db->prepare('UPDATE courier_vehicle SET is_active=0 WHERE vehicle_id=?');$q->execute([$vehicleId]);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    public function availability(int $courierId, ?bool $available = null): bool
    {
        $db = Database::getConnection();
        if ($available !== null) {
            $query = $db->prepare('UPDATE courier_profile SET is_available=? WHERE courier_id=?');
            $query->execute([(int) $available, $courierId]);
        }
        $query = $db->prepare('SELECT is_available FROM courier_profile WHERE courier_id=?');
        $query->execute([$courierId]);
        return (bool) $query->fetchColumn();
    }

    /**
     * O staff muda o regime (Standard/Express) do estafeta para o mês indicado.
     * As propostas em curso desse estafeta deixam de valer (podiam ser do regime antigo).
     * Devolve o user_id do estafeta (para a notificação) ou null se não existir.
     */
    public function setWorkMode(int $courierId, string $regime, int $month, int $year, string $at): ?int
    {
        $db = Database::getConnection();
        $q = $db->prepare("SELECT user_id FROM courier_profile WHERE courier_id=? AND approval_status='approved' AND removed_at IS NULL FOR UPDATE");
        $q->execute([$courierId]);
        $userId = $q->fetchColumn();
        if ($userId === false) return null;
        $q = $db->prepare('SELECT preference_id FROM work_preference WHERE courier_id=? AND month=? AND year=? ORDER BY preference_id DESC LIMIT 1');
        $q->execute([$courierId, $month, $year]);
        $preferenceId = $q->fetchColumn();
        if ($preferenceId === false) {
            $q = $db->prepare('INSERT INTO work_preference (courier_id, regime_type, month, year) VALUES (?, ?, ?, ?)');
            $q->execute([$courierId, $regime, $month, $year]);
        } else {
            $q = $db->prepare('UPDATE work_preference SET regime_type=? WHERE preference_id=?');
            $q->execute([$regime, $preferenceId]);
        }
        $q = $db->prepare("UPDATE dispatch_offer SET response='expired', responded_at=? WHERE courier_id=? AND response='pending'");
        $q->execute([$at, $courierId]);
        return (int) $userId;
    }
}
