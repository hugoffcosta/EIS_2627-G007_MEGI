<?php
require_once __DIR__ . '/../dal/PricingDAL.php';
require_once __DIR__ . '/AuthService.php';

class PricingService
{
    public function get(): array
    {
        AuthService::requireRole('admin');
        return $this->publicData((new PricingDAL())->current());
    }

    /** Public simulator: expose rates only, without administrative identity. */
    public function simulatorRates(): array
    {
        $row = $this->publicData((new PricingDAL())->current());
        return array_intersect_key($row, array_flip([
            'setting_id', 'fee_base', 'rate_km', 'rate_kg',
            'express_multiplier', 'platform_commission_percent'
        ]));
    }

    public function save(array $data): array
    {
        $session = AuthService::requireRole('admin');
        $values = [];
        foreach (['fee_base' => [0, 9999.99], 'rate_km' => [0, 9999.99], 'rate_kg' => [0, 9999.99],
                  'express_multiplier' => [1, 99.99], 'platform_commission_percent' => [0, 100], 'weight_margin_percent' => [0, 999.99]] as $key => [$min, $max]) {
            $raw = $data[$key] ?? null;
            if (!is_scalar($raw) || is_bool($raw) || !is_numeric($raw)) throw new InvalidArgumentException("Enter a valid value for $key.");
            $number = (float) $raw;
            if (!is_finite($number) || $number < $min || $number > $max || abs($number * 100 - round($number * 100)) > 0.000001) {
                throw new InvalidArgumentException("$key must be between $min and $max, with at most two decimal places.");
            }
            $values[$key] = number_format($number, 2, '.', '');
        }
        $timeout = filter_var($data['priority_offer_timeout_minutes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($timeout === false || is_bool($data['priority_offer_timeout_minutes'] ?? null)) throw new InvalidArgumentException('Priority acceptance time must be a positive whole number of minutes.');
        $values['priority_offer_timeout_minutes'] = $timeout;
        $dal = new PricingDAL();
        Database::beginTransaction();
        try {
            $current = $dal->current(true);
            if ((int) ($data['setting_id'] ?? 0) !== (int) ($current['setting_id'] ?? 0)) {
                throw new DomainException('Pricing settings changed since you loaded this page. Reload the current values before saving.');
            }
            $dal->save((int) $session['admin_id'], $values);
            $saved = $this->publicData($dal->current());
            require_once __DIR__.'/../dal/DispatchDAL.php';
            (new DispatchDAL())->refreshPriorityDeadline((int)$saved['priority_offer_timeout_minutes']);
            Database::commit();
            return $saved;
        } catch (Throwable $e) { Database::rollBack(); throw $e; }
    }

    private function publicData(?array $row): array
    {
        if (!$row) throw new RuntimeException('Pricing settings have not been configured.');
        foreach (['fee_base', 'rate_km', 'rate_kg', 'express_multiplier', 'platform_commission_percent', 'weight_margin_percent'] as $key) $row[$key] = (float) $row[$key];
        $row['priority_offer_timeout_minutes'] = max(1, (int) ($row['priority_offer_timeout_minutes'] ?? 5));
        $row['setting_id'] = (int) $row['setting_id'];
        return $row;
    }
}
