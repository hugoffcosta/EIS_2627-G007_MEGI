<?php
require_once __DIR__ . '/Database.php';

class PricingDAL
{
    public function current(bool $lock = false): ?array
    {
        $row = Database::getConnection()->query(
            'SELECT setting_id, admin_id, fee_base, rate_km, rate_kg, express_multiplier,
                    platform_commission_percent, priority_offer_timeout_minutes, weight_margin_percent, updated_at FROM pricing_settings
             ORDER BY updated_at DESC, setting_id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '')
        )->fetch();
        return $row ?: null;
    }

    public function save(int $adminId, array $values): void
    {
        $stmt = Database::getConnection()->prepare(
            'INSERT INTO pricing_settings (admin_id, fee_base, rate_km, rate_kg, express_multiplier, platform_commission_percent, priority_offer_timeout_minutes, weight_margin_percent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$adminId, $values['fee_base'], $values['rate_km'], $values['rate_kg'],
                        $values['express_multiplier'], $values['platform_commission_percent'], $values['priority_offer_timeout_minutes'], $values['weight_margin_percent']]);
    }
}
