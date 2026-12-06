<?php
require_once __DIR__ . '/Database.php';

class FleetDAL
{
    public function directory(): array
    {
        $db = Database::getConnection();
        $companies = $db->query("SELECT company_id, company_code, company_name, manager_name, iban, nif_company AS nif, email, phone, address
                                FROM company WHERE approval_status='approved' AND closed_at IS NULL ORDER BY company_name")->fetchAll();
        $couriers = $db->query("SELECT cp.courier_id, cp.company_id, cp.is_available, u.name, u.nif, u.email, u.phone,
                cp.address, cp.iban, c.company_name,
                EXISTS (SELECT 1 FROM route r JOIN route_order ro ON ro.route_id=r.route_id
                        JOIN orders o ON o.order_id=ro.order_id
                        WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress')
                          AND o.order_status IN ('assigned','in_transit','failed','rto')) AS in_service,
                EXISTS (SELECT 1 FROM sos_incident s JOIN route r ON r.route_id=s.route_id
                        WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress')
                          AND s.status IN ('open','in_progress')) AS blocked
                FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id
                LEFT JOIN company c ON c.company_id=cp.company_id
                WHERE cp.approval_status='approved' AND cp.removed_at IS NULL AND u.account_status='active' AND u.closed_at IS NULL ORDER BY u.name")->fetchAll();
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
                  AND v.operational_status <> 'inactive' ORDER BY v.vehicle_id")->fetchAll();
        $links = $db->query('SELECT courier_id, vehicle_id FROM courier_vehicle WHERE is_active=1')->fetchAll();
        return compact('companies', 'couriers', 'vehicles', 'links');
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
}
