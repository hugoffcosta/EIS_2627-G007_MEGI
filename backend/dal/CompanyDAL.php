<?php
/**
 * Camada de Acesso a Dados (DAL) - empresas.
 *
 * As empresas têm login próprio (email e password na tabela "company"),
 * por isso não estão na tabela "user".
 */

require_once __DIR__ . '/Database.php';

class CompanyDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Procura uma empresa pelo email. Devolve a empresa ou null. */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT company_id, company_code, company_name, email, password_hash, approval_status, closed_at, account_status, blocked_at
             FROM company
             WHERE email = ?'
        );
        $stmt->execute([$email]);
        $company = $stmt->fetch();

        return $company ?: null;
    }

    /** Procura uma empresa pelo código partilhado com os estafetas (ex.: COMP-2026-AB12CD34). */
    public function findByCode(string $code): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT company_id, company_code, company_name, approval_status, closed_at, account_status, blocked_at
             FROM company
             WHERE company_code = ?'
        );
        $stmt->execute([$code]);
        $company = $stmt->fetch();

        return $company ?: null;
    }

    public function emailExists(string $email): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM company WHERE email = ?');
        $stmt->execute([$email]);
        return (bool) $stmt->fetchColumn();
    }

    public function nifExists(string $nif): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM company WHERE nif_company = ?');
        $stmt->execute([$nif]);
        return (bool) $stmt->fetchColumn();
    }

    public function codeExists(string $code): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM company WHERE company_code = ?');
        $stmt->execute([$code]);
        return (bool) $stmt->fetchColumn();
    }

    /** Cria uma empresa (fica 'pending' até o staff aprovar). Devolve o company_id. */
    public function create(array $company): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO company (company_code, company_name, email, password_hash, nif_company, address, approval_status)
             VALUES (?, ?, ?, ?, ?, ?, \'pending\')'
        );
        $stmt->execute([
            $company['company_code'],
            $company['company_name'],
            $company['email'],
            $company['password_hash'],
            $company['nif_company'],
            $company['address'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    public function findPending(): array
    {
        return $this->db->query(
            "SELECT company_id, company_code, company_name, email, phone, nif_company, address, created_at
             FROM company
             WHERE approval_status = 'pending'
             ORDER BY created_at"
        )->fetchAll();
    }

    /** Aprova ou rejeita uma empresa que ainda está pendente. Devolve true se mudou. */
    public function setApprovalStatus(int $companyId, string $status, int $staffId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE company
             SET approval_status = ?, approved_at = ?, staff_id = ?
             WHERE company_id = ? AND approval_status = 'pending'"
        );
        $stmt->execute([$status, $status === 'approved' ? date('Y-m-d H:i:s') : null, $staffId, $companyId]);
        return $stmt->rowCount() > 0;
    }

    public function fleetDirectory(int $companyId): array
    {
        $q=$this->db->prepare('SELECT * FROM vehicle WHERE company_id=? ORDER BY vehicle_id');$q->execute([$companyId]);$vehicles=$q->fetchAll();
        $q=$this->db->prepare("SELECT cp.courier_id,cp.user_id,cp.is_available,cp.removed_at,cp.approval_status,u.name,u.email,u.phone,u.closed_at,
            (SELECT wp.regime_type FROM work_preference wp WHERE wp.courier_id=cp.courier_id AND wp.month=MONTH(CURRENT_DATE()) AND wp.year=YEAR(CURRENT_DATE()) ORDER BY wp.preference_id DESC LIMIT 1) AS regime_type,
            (SELECT COUNT(*) FROM route r JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id WHERE r.courier_id=cp.courier_id AND o.order_status='delivered') AS deliveries,
            (SELECT AVG(rev.score) FROM review rev JOIN route_order ro ON ro.order_id=rev.order_id JOIN route r ON r.route_id=ro.route_id WHERE r.courier_id=cp.courier_id) AS rating
            FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id WHERE cp.company_id=? ORDER BY u.name");$q->execute([$companyId]);$couriers=$q->fetchAll();
        $q=$this->db->prepare("SELECT o.order_id,o.order_status,o.courier_phase,o.service_type,o.pickup_address,o.dropoff_address,o.expected_delivery_time,o.created_at,o.distance_km,o.notes,r.courier_id,r.route_status,rv.vehicle_id,u.name AS client_name,
            (SELECT GROUP_CONCAT(CONCAT(op.quantity,'x ',p.description) SEPARATOR ', ') FROM order_product op JOIN product p ON p.product_id=op.product_id WHERE op.order_id=o.order_id) AS cargo
            FROM route r JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id
            JOIN courier_profile cp ON cp.courier_id=r.courier_id
            LEFT JOIN route_vehicle rv ON rv.route_id=r.route_id AND rv.vehicle_id=(SELECT MIN(vehicle_id) FROM route_vehicle WHERE route_id=r.route_id)
            LEFT JOIN vehicle v ON v.vehicle_id=rv.vehicle_id
            JOIN client_profile cl ON cl.client_id=o.client_id JOIN user u ON u.user_id=cl.user_id
            WHERE (cp.company_id=? OR v.company_id=?) AND r.route_id=(SELECT MAX(ro2.route_id) FROM route_order ro2 WHERE ro2.order_id=o.order_id)
            ORDER BY o.order_id DESC");$q->execute([$companyId,$companyId]);
        $orders=$q->fetchAll();
        $active=$this->db->prepare("SELECT cp.courier_id FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id
            WHERE cp.company_id=? AND cp.approval_status='approved' AND cp.removed_at IS NULL
              AND u.account_status='active' AND u.closed_at IS NULL");$active->execute([$companyId]);
        $activeVehicles=$this->db->prepare("SELECT vehicle_id FROM vehicle WHERE company_id=? AND approval_status='approved' AND deleted_at IS NULL AND operational_status NOT IN ('inactive','blocked') AND blocked_at IS NULL");$activeVehicles->execute([$companyId]);
        return ['vehicles'=>$vehicles,'couriers'=>$couriers,'orders'=>$orders,
            'active_courier_ids'=>array_map('intval',$active->fetchAll(PDO::FETCH_COLUMN)),
            'active_vehicle_ids'=>array_map('intval',$activeVehicles->fetchAll(PDO::FETCH_COLUMN))];
    }

    /** Serializes with acceptance locks, validates ownership, then changes state only. */
    public function removeFleetMember(int $companyId,string $kind,int $id,string $reason):void
    {
        $this->db->beginTransaction();
        try{
            $table=$kind==='vehicle'?'vehicle':'courier_profile';$key=$kind==='vehicle'?'vehicle_id':'courier_id';
            $q=$this->db->prepare("SELECT * FROM $table WHERE $key=? AND company_id=? FOR UPDATE");$q->execute([$id,$companyId]);$row=$q->fetch();
            if(!$row)throw new DomainException('This vehicle or courier does not belong to your company.');
            if($kind==='courier'){
                $q=$this->db->prepare('SELECT closed_at FROM user WHERE user_id=? FOR UPDATE');$q->execute([$row['user_id']]);$closed=$q->fetchColumn();
                if($closed!==null||$row['removed_at']!==null)throw new DomainException('This courier has already been deactivated.');
            }elseif($row['deleted_at']!==null)throw new DomainException('This vehicle has already been removed.');
            $join=$kind==='vehicle'?'JOIN route_vehicle rv ON rv.route_id=r.route_id':'';
            $where=$kind==='vehicle'?'rv.vehicle_id=? AND rv.end_time IS NULL':'r.courier_id=?';
            $q=$this->db->prepare("SELECT o.order_id FROM route r JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id $join WHERE $where AND r.route_status IN ('initiated','in_progress') AND o.order_status IN ('assigned','in_transit','failed','rto') LIMIT 1");$q->execute([$id]);
            if($q->fetchColumn()||($kind==='vehicle'&&$row['operational_status']==='in_use'))throw new DomainException($kind==='vehicle'?'This vehicle is In Service and cannot be removed until its active deliveries are finished.':'This courier has an active delivery and cannot be removed until it is finished.');
            $at=(new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
            if($kind==='vehicle'){
                $q=$this->db->prepare("UPDATE vehicle SET operational_status='inactive',deleted_at=?,removal_reason=? WHERE vehicle_id=?");$q->execute([$at,$reason,$id]);
                $q=$this->db->prepare('UPDATE courier_vehicle SET is_active=0 WHERE vehicle_id=?');$q->execute([$id]);
            }else{
                $q=$this->db->prepare('UPDATE courier_profile SET is_available=0,removed_at=?,removal_reason=? WHERE courier_id=?');$q->execute([$at,$reason,$id]);
                $q=$this->db->prepare('UPDATE user SET closed_at=?,closure_reason=? WHERE user_id=?');$q->execute([$at,$reason,$row['user_id']]);
                $q=$this->db->prepare('UPDATE courier_vehicle SET is_active=0 WHERE courier_id=?');$q->execute([$id]);
            }
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
