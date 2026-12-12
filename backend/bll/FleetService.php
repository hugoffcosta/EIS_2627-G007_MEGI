<?php
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../dal/FleetDAL.php';
require_once __DIR__ . '/../dal/UserDAL.php';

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
                'user_id'=>(int)$courier['user_id'], 'name' => $courier['name'], 'code' => 'COU-' . $courier['courier_id'],
                'business_model' => $courier['company_id'] === null ? 'Independent' : 'Affiliate',
                'company_id' => $courier['company_id'], 'company_name' => $courier['company_name'],
                'nif' => $courier['nif'], 'iban' => $courier['iban'],
                'email' => $courier['email'], 'phone' => $courier['phone'], 'address' => $courier['address'],
                'rating'=>(float)$courier['rating'],'rating_count'=>(int)$courier['rating_count'], 'status' => $status, 'vehicles' => array_values($vehicles), 'work_mode' => $courier['work_mode']];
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

    public function block(array $data):array
    {
        AuthService::requireRole('staff');$kind=(string)($data['kind']??'');
        if(!in_array($kind,['company','courier','vehicle'],true))throw new InvalidArgumentException('Choose a valid block action.');
        $id=filter_var($data['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $reason=trim((string)($data['reason']??''));
        if(!$id||$reason===''||mb_strlen($reason)>1000)throw new InvalidArgumentException('Select a valid record and enter a reason with up to 1000 characters.');
        (new FleetDAL())->block($kind,$id,$reason);return ['message'=>ucfirst($kind).' blocked.'];
    }

    public function removeIndependentVehicle(array $data):array
    {
        $user=AuthService::requireRole('courier');
        $id=filter_var($data['vehicle_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$id)throw new InvalidArgumentException('Choose a valid vehicle.');
        $reason=trim((string)($data['reason']??'Removed by independent courier'));
        if($reason===''||mb_strlen($reason)>1000)throw new InvalidArgumentException('Provide a removal reason with up to 1000 characters.');
        (new FleetDAL())->removeIndependentVehicle((int)$user['courier_id'],$id,$reason);
        return ['message'=>'Vehicle removed. Its delivery history has been preserved.'];
    }

    public function availability(?bool $available = null): bool
    {
        $user = AuthService::requireRole('courier');
        return (new FleetDAL())->availability((int) $user['courier_id'], $available);
    }

    /** O staff muda o regime de trabalho (Standard/Express) do estafeta no mês atual. */
    public function setWorkMode(array $data): array
    {
        AuthService::requireRole('staff');
        $courierId = filter_var($data['courier_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $regime = $data['regime_type'] ?? '';
        if (!$courierId || !in_array($regime, ['standard', 'express'], true)) {
            throw new InvalidArgumentException('Choose a courier and Standard or Express.');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon'));
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $userId = (new FleetDAL())->setWorkMode($courierId, $regime, (int) $now->format('n'), (int) $now->format('Y'), $now->format('Y-m-d H:i:s'));
            if ($userId === null) throw new DomainException('Courier not found or not approved.');
            (new UserDAL())->createNotification($userId, null, 'work_mode', sprintf(
                'TrustPort staff changed your work mode for %s to %s.', $now->format('F Y'), $regime === 'express' ? 'Express' : 'Standard'));
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return ['courier_id' => $courierId, 'work_mode' => $regime];
    }
}
