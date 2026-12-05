<?php
require_once __DIR__ . '/Database.php';

class FleetDAL
{
    public function directory(): array
    {
        $db = Database::getConnection();
        $companies = $db->query("SELECT company_id, company_code, company_name, email, phone, address
                                FROM company WHERE approval_status='approved' ORDER BY company_name")->fetchAll();
        $couriers = $db->query("SELECT cp.courier_id, cp.company_id, cp.is_available, u.name, u.email, u.phone,
                cp.address, c.company_name,
                EXISTS (SELECT 1 FROM route r JOIN route_order ro ON ro.route_id=r.route_id
                        JOIN orders o ON o.order_id=ro.order_id
                        WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress')
                          AND o.order_status IN ('assigned','in_transit','failed','rto')) AS in_service,
                EXISTS (SELECT 1 FROM sos_incident s JOIN route r ON r.route_id=s.route_id
                        WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress')
                          AND s.status IN ('open','in_progress')) AS blocked
                FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id
                LEFT JOIN company c ON c.company_id=cp.company_id
                WHERE cp.approval_status='approved' ORDER BY u.name")->fetchAll();
        $vehicles = $db->query('SELECT vehicle_id, company_id, license_plate, brand, model, type_name,
                approval_status, operational_status, max_weight_kg, max_vol_m3,
                registration_doc, insurance_expiry_doc, inspection_expiry_doc FROM vehicle ORDER BY vehicle_id')->fetchAll();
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
