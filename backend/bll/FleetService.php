<?php
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../dal/FleetDAL.php';

class FleetService
{
    public function directory(): array
    {
        AuthService::requireRole('staff');
        $data = (new FleetDAL())->directory();
        $byId = [];
        foreach ($data['vehicles'] as $vehicle) $byId[$vehicle['vehicle_id']] = $vehicle;
        $linked = [];
        foreach ($data['links'] as $link) $linked[$link['courier_id']][$link['vehicle_id']] = true;
        $rows = [];
        $counts = ['vehicles' => 0, 'couriers' => count($data['couriers']), 'in_service' => 0, 'available' => 0, 'blocked' => 0];
        foreach ($data['couriers'] as $courier) {
            $vehicles = [];
            foreach ($byId as $id => $vehicle) {
                if (($courier['company_id'] !== null && $vehicle['company_id'] === $courier['company_id']) || isset($linked[$courier['courier_id']][$id])) $vehicles[$id] = $vehicle;
            }
            $usable = array_filter($vehicles, fn($v) => $v['approval_status'] === 'approved' && in_array($v['operational_status'], ['available', 'in_use'], true));
            $status = $courier['blocked'] ? 'Blocked' : ($courier['in_service'] ? 'In Service' : ($courier['is_available'] && $usable ? 'Available' : 'Unavailable'));
            if ($status === 'Blocked') $counts['blocked']++;
            if ($status === 'In Service') $counts['in_service']++;
            if ($status === 'Available') $counts['available']++;
            $rows[] = ['key' => 'courier-' . $courier['courier_id'], 'id' => (int) $courier['courier_id'],
                'name' => $courier['name'], 'code' => 'COU-' . $courier['courier_id'],
                'business_model' => $courier['company_id'] === null ? 'Independent' : 'Affiliate',
                'company_id' => $courier['company_id'], 'company_name' => $courier['company_name'],
                'nif' => $courier['nif'], 'iban' => $courier['iban'],
                'email' => $courier['email'], 'phone' => $courier['phone'], 'address' => $courier['address'],
                'status' => $status, 'vehicles' => array_values($vehicles)];
        }
        $companyRows = [];
        foreach ($data['companies'] as $company) {
            $vehicles = array_filter($byId, fn($v) => $v['company_id'] === $company['company_id']);
            $couriers = array_filter($rows, fn($r) => $r['company_id'] === $company['company_id']);
            $statuses = array_column($couriers, 'status');
            $status = in_array('Available', $statuses, true) ? 'Available' : (in_array('In Service', $statuses, true) ? 'In Service' : (in_array('Blocked', $statuses, true) ? 'Blocked' : 'Unavailable'));
            $companyRows[] = ['key' => 'company-' . $company['company_id'], 'id' => (int) $company['company_id'],
                'name' => $company['company_name'], 'code' => $company['company_code'] ?: 'COMP-' . $company['company_id'],
                'business_model' => 'Fleet Company', 'nif' => $company['nif'], 'iban' => $company['iban'], 'manager_name' => $company['manager_name'],
                'email' => $company['email'], 'phone' => $company['phone'],
                'address' => $company['address'], 'status' => $status, 'vehicles' => array_values($vehicles),
                'courier_count' => count($couriers)];
        }
        $rows = array_merge($companyRows, $rows);
        $ids = [];
        foreach ($rows as $row) foreach ($row['vehicles'] as $vehicle) $ids[$vehicle['vehicle_id']] = true;
        $counts['vehicles'] = count($ids);
        return ['rows' => $rows, 'counts' => $counts];
    }

    public function availability(?bool $available = null): bool
    {
        $user = AuthService::requireRole('courier');
        return (new FleetDAL())->availability((int) $user['courier_id'], $available);
    }
}
