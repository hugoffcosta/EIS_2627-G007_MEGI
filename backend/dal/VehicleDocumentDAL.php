<?php
require_once __DIR__ . '/Database.php';

/** Vehicle documents live entirely in SQL; chunks respect XAMPP's small packet limit. */
class VehicleDocumentDAL
{
    public function store(int $vehicleId, string $kind, array $file): string
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('INSERT INTO vehicle_document (vehicle_id, document_kind, file_name, mime_type, byte_size, sha256) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$vehicleId, $kind, $file['name'], $file['mime_type'], strlen($file['content']), hash('sha256', $file['content'])]);
        $id = (int) $db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO vehicle_document_chunk (document_id, chunk_index, content) VALUES (?, ?, ?)');
        foreach (str_split($file['content'], 256 * 1024) as $index => $chunk) {
            $stmt->execute([$id, $index, $chunk]);
        }
        return 'backend/api/vehicle_document.php?id=' . $id;
    }

    public function find(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT d.*, v.company_id FROM vehicle_document d JOIN vehicle v ON v.vehicle_id = d.vehicle_id WHERE d.document_id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function content(array $document): string
    {
        $stmt = Database::getConnection()->prepare('SELECT content FROM vehicle_document_chunk WHERE document_id = ? ORDER BY chunk_index');
        $stmt->execute([(int) $document['document_id']]);
        $content = '';
        while ($row = $stmt->fetch()) $content .= $row['content'];
        if (strlen($content) !== (int) $document['byte_size'] || hash('sha256', $content) !== $document['sha256']) {
            throw new RuntimeException('The stored document failed its integrity check.');
        }
        return $content;
    }

    public function courierCanRead(int $vehicleId, int $userId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT 1 FROM vehicle v JOIN courier_profile cp ON cp.user_id = ? WHERE v.vehicle_id = ?
             AND (EXISTS (SELECT 1 FROM courier_vehicle cv WHERE cv.vehicle_id = v.vehicle_id AND cv.courier_id = cp.courier_id)
                  OR (cp.company_id IS NOT NULL AND cp.company_id = v.company_id))'
        );
        $stmt->execute([$userId, $vehicleId]);
        return (bool) $stmt->fetchColumn();
    }
}
