<?php
/**
 * Camada de Acesso a Dados (DAL) - dados pessoais do próprio utilizador (staff e admin).
 *
 * Só contém queries. As regras (quem pode mudar o quê) estão na BLL (ProfileService).
 */

require_once __DIR__ . '/Database.php';

class ProfileDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /** Dados do utilizador; no staff junta o IBAN e o staff_id. */
    public function findById(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.name, u.email, u.phone, u.nif, u.role, u.password_hash,
                    s.staff_id, s.iban, a.admin_id
             FROM user u
             LEFT JOIN staff_profile s ON s.user_id = u.user_id
             LEFT JOIN admin_profile a ON a.user_id = u.user_id
             WHERE u.user_id = ?'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** true se o email já pertence a outro utilizador. */
    public function emailUsedByOther(string $email, int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user WHERE email = ? AND user_id <> ?');
        $stmt->execute([$email, $userId]);
        return $stmt->fetchColumn() !== false;
    }

    public function updateUser(int $userId, string $name, string $email, string $phone): void
    {
        $stmt = $this->db->prepare('UPDATE user SET name = ?, email = ?, phone = ? WHERE user_id = ?');
        $stmt->execute([$name, $email, $phone, $userId]);
    }

    public function updateStaffIban(int $userId, string $iban): void
    {
        $stmt = $this->db->prepare('UPDATE staff_profile SET iban = ? WHERE user_id = ?');
        $stmt->execute([$iban, $userId]);
    }

    public function updatePassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->prepare('UPDATE user SET password_hash = ? WHERE user_id = ?');
        $stmt->execute([$passwordHash, $userId]);
    }
}
