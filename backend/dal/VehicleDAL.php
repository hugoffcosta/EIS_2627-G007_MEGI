<?php
/**
 * Camada de Acesso a Dados (DAL) - veículos.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/VehicleDocumentDAL.php';

class VehicleDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** true se já existir um veículo com esta matrícula. */
    public function plateExists(string $plate, int $exceptId = 0): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicle WHERE license_plate = ? AND vehicle_id <> ?');
        $stmt->execute([$plate, $exceptId]);
        return (bool) $stmt->fetchColumn();
    }

    /** true se o tipo de veículo existir na tabela vehicle_type. */
    public function typeExists(string $typeName): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicle_type WHERE type_name = ?');
        $stmt->execute([$typeName]);
        return (bool) $stmt->fetchColumn();
    }

    /** Cria um veículo (fica 'pending' até o staff aprovar). Devolve o vehicle_id. */
    public function create(array $v): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO vehicle
                (company_id, type_name, license_plate, brand, color, year, model, fuel_type,
                 max_weight_kg, max_vol_m3, registration_doc, inspection_expiry_doc, insurance_expiry_doc,
                 approval_status, operational_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', \'inactive\')'
        );
        $stmt->execute([
            $v['company_id'],          // null se for de um estafeta independente
            $v['type_name'],
            $v['license_plate'],
            $v['brand'],
            $v['color'],
            $v['year'],
            $v['model'],
            $v['fuel_type'],
            $v['max_weight_kg'],
            $v['max_vol_m3'],
            is_array($v['registration_doc']) ? null : $v['registration_doc'],
            is_array($v['inspection_doc']) ? null : $v['inspection_doc'],
            is_array($v['insurance_doc']) ? null : $v['insurance_doc'],
        ]);
        $id = (int) $this->db->lastInsertId();
        $documents = new VehicleDocumentDAL();
        foreach (['registration_doc' => 'registration', 'inspection_doc' => 'inspection', 'insurance_doc' => 'insurance'] as $field => $kind) {
            if (is_array($v[$field])) {
                $url = $documents->store($id, $kind, $v[$field]);
                $column = ['registration_doc' => 'registration_doc', 'inspection_doc' => 'inspection_expiry_doc', 'insurance_doc' => 'insurance_expiry_doc'][$field];
                $update = $this->db->prepare("UPDATE vehicle SET $column = ? WHERE vehicle_id = ?");
                $update->execute([$url, $id]);
            }
        }
        return $id;
    }

    /** Associa um veículo a um estafeta (tabela courier_vehicle). */
    public function linkToCourier(int $courierId, int $vehicleId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO courier_vehicle (courier_id, vehicle_id, is_active) VALUES (?, ?, TRUE)'
        );
        $stmt->execute([$courierId, $vehicleId]);
    }

    // ------------------------------------------------------------------
    // APROVAÇÕES (painel do staff)
    // ------------------------------------------------------------------

    /** Colunas de veículo usadas nas listagens das aprovações */
    private const APPROVAL_COLUMNS =
        'v.vehicle_id, v.type_name, v.license_plate, v.brand, v.model, v.color, v.year, v.fuel_type,
         v.max_weight_kg, v.max_vol_m3, v.insurance_expiry_date, v.inspection_expiry_date,
         v.registration_doc, v.insurance_expiry_doc, v.inspection_expiry_doc, v.created_at';

    /** Veículos pendentes de uma empresa. */
    public function findPendingOfCompany(int $companyId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::APPROVAL_COLUMNS . '
             FROM vehicle v
             WHERE v.company_id = ? AND v.approval_status = \'pending\' AND v.deleted_at IS NULL'
        );
        $stmt->execute([$companyId]);
        return $stmt->fetchAll();
    }

    /** Veículos pendentes de um estafeta (ligados pela tabela courier_vehicle). */
    public function findPendingOfCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::APPROVAL_COLUMNS . '
             FROM vehicle v
             JOIN courier_vehicle cv ON cv.vehicle_id = v.vehicle_id
             WHERE cv.courier_id = ? AND v.approval_status = \'pending\' AND v.deleted_at IS NULL'
        );
        $stmt->execute([$courierId]);
        return $stmt->fetchAll();
    }

    /** Veículos pendentes cujo dono (empresa ou estafeta) JÁ está aprovado. */
    public function findPendingOfApprovedOwners(): array
    {
        return $this->db->query(
            "SELECT " . self::APPROVAL_COLUMNS . ", v.company_id,
                    c.company_name, u.name AS courier_name
             FROM vehicle v
             LEFT JOIN company c          ON c.company_id = v.company_id
             LEFT JOIN courier_vehicle cv ON cv.vehicle_id = v.vehicle_id
             LEFT JOIN courier_profile cp ON cp.courier_id = cv.courier_id
             LEFT JOIN user u             ON u.user_id = cp.user_id
             WHERE v.approval_status = 'pending' AND v.deleted_at IS NULL
               AND ( (v.company_id IS NOT NULL AND c.approval_status = 'approved' AND c.closed_at IS NULL AND c.account_status='active' AND c.blocked_at IS NULL)
                  OR (v.company_id IS NULL AND cp.approval_status = 'approved' AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND u.closed_at IS NULL AND u.account_status='active') )
             ORDER BY v.created_at"
        )->fetchAll();
    }

    /** Dono de um veículo (company_id ou user_id do estafeta) e as datas atuais. */
    public function findOwner(int $vehicleId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT v.license_plate, v.company_id, cp.user_id,
                    v.insurance_expiry_date, v.inspection_expiry_date
             FROM vehicle v
             LEFT JOIN courier_vehicle cv ON cv.vehicle_id = v.vehicle_id
             LEFT JOIN courier_profile cp ON cp.courier_id = cv.courier_id
             WHERE v.vehicle_id = ?'
        );
        $stmt->execute([$vehicleId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Aprova ou rejeita um veículo pendente. Ao aprovar grava as datas de validade
     * do seguro e da inspeção e o veículo passa a 'available'. Devolve true se mudou.
     */
    public function setApprovalStatus(int $vehicleId, string $status, int $staffId, ?string $insurance = null, ?string $inspection = null): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE vehicle
             SET approval_status = ?, approved_at = ?, staff_id = ?,
                 insurance_expiry_date  = COALESCE(?, insurance_expiry_date),
                 inspection_expiry_date = COALESCE(?, inspection_expiry_date),
                 operational_status = ?
             WHERE vehicle_id = ? AND approval_status = 'pending' AND deleted_at IS NULL AND blocked_at IS NULL
               AND (company_id IS NULL OR EXISTS(SELECT 1 FROM company c WHERE c.company_id=vehicle.company_id AND c.account_status='active' AND c.blocked_at IS NULL))"
        );
        $approved = $status === 'approved';
        $stmt->execute([
            $status,
            $approved ? date('Y-m-d H:i:s') : null,
            $staffId,
            $insurance,
            $inspection,
            $approved ? 'available' : 'inactive',
            $vehicleId,
        ]);
        return $stmt->rowCount() > 0;
    }
    }
