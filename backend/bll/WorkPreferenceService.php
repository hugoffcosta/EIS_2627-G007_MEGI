<?php
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../dal/Database.php';

class WorkPreferenceService
{
    public function current(?string $choice = null): ?array
    {
        $user = AuthService::requireRole('courier');
        if ($choice !== null && !in_array($choice, ['standard', 'express'], true)) {
            throw new InvalidArgumentException('Choose Standard or Express.');
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon'));
        $month = (int) $now->format('n');
        $year = (int) $now->format('Y');
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            // Serialize choices for this courier, including requests from different tabs.
            $lock = $db->prepare('SELECT courier_id FROM courier_profile WHERE courier_id = ? FOR UPDATE');
            $lock->execute([$user['courier_id']]);
            if (!$lock->fetch()) throw new RuntimeException('Courier profile not found.', 403);
            $query = $db->prepare('SELECT preference_id, courier_id, regime_type, month, year FROM work_preference WHERE courier_id = ? AND month = ? AND year = ? ORDER BY preference_id DESC LIMIT 1');
            $query->execute([$user['courier_id'], $month, $year]);
            $preference = $query->fetch() ?: null;
            if (!$preference && $choice !== null) {
                $insert = $db->prepare('INSERT INTO work_preference (courier_id, regime_type, month, year) VALUES (?, ?, ?, ?)');
                $insert->execute([$user['courier_id'], $choice, $month, $year]);
                $preference = ['preference_id' => (int) $db->lastInsertId(), 'courier_id' => (int) $user['courier_id'], 'regime_type' => $choice, 'month' => $month, 'year' => $year];
            }
            $db->commit();
            $_SESSION['work_preference'] = $preference;
            return $preference;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
