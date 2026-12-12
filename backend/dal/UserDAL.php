<?php
/**
 * Camada de Acesso a Dados (DAL) - utilizadores.
 *
 * Só contém queries. Não decide nada (isso é trabalho da BLL).
 * Todas as queries usam parâmetros (?) para evitar SQL Injection.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/CourierDocumentDAL.php';

class UserDAL
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    // ------------------------------------------------------------------
    // LEITURA
    // ------------------------------------------------------------------

    /** Procura um utilizador pelo email. Devolve o utilizador ou null. */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT user_id, username, email, password_hash, name, phone, nif, role, created_at, closed_at, account_status, blocked_at
             FROM user
             WHERE email = ?'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        return $user ?: null;
    }

    /** Devolve o perfil de cliente de um utilizador (client_id, tipo, empresa, morada, código postal). */
    public function findClientProfile(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT client_id, client_type, company_name, address, postal_code
             FROM client_profile
             WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $profile = $stmt->fetch();

        return $profile ?: null;
    }

    /** Perfil de estafeta (courier_id e estado de aprovação). */
    public function findCourierProfile(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT courier_id, company_id, approval_status
             FROM courier_profile
             WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $profile = $stmt->fetch();

        return $profile ?: null;
    }

    /** Public profile of the authenticated courier; never returns password hashes. */
    public function findCourierAccount(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.name, u.email, u.phone, u.nif, u.role,
                    c.courier_id, c.company_id, c.birth_date, c.cc_number,
                    c.address, c.postal_code, c.approval_status
             FROM user u JOIN courier_profile c ON c.user_id = u.user_id
             WHERE u.user_id = ? AND u.role = ?'
        );
        $stmt->execute([$userId, 'courier']);
        return $stmt->fetch() ?: null;
    }

    /** Perfil de staff (staff_id e estado de aprovação). */
    public function findStaffProfile(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT staff_id, approval_status
             FROM staff_profile
             WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $profile = $stmt->fetch();

        return $profile ?: null;
    }

    /** Perfil de administrador (admin_id). */
    public function findAdminProfile(int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT admin_id
             FROM admin_profile
             WHERE user_id = ?'
        );
        $stmt->execute([$userId]);
        $profile = $stmt->fetch();

        return $profile ?: null;
    }

    /** true se já existir um utilizador com este email. */
    public function emailExists(string $email): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user WHERE email = ?');
        $stmt->execute([$email]);
        return (bool) $stmt->fetchColumn();
    }

    /** true se já existir um utilizador com este NIF. */
    public function nifExists(string $nif): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user WHERE nif = ?');
        $stmt->execute([$nif]);
        return (bool) $stmt->fetchColumn();
    }

    /** true se já existir um utilizador com este username. */
    public function usernameExists(string $username): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user WHERE username = ?');
        $stmt->execute([$username]);
        return (bool) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------
    // ESCRITA
    // ------------------------------------------------------------------

    /**
     * Cria uma linha em "user" e devolve o user_id.
     * Não abre transação: quem chama (a BLL) é que a controla.
     */
    public function createUser(array $user): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO user (username, email, password_hash, name, phone, nif, role, account_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $user['username'],
            $user['email'],
            $user['password_hash'],
            $user['name'],
            $user['phone'],
            $user['nif'],
            $user['role'],
            $user['role'] === 'courier' ? 'pending' : 'active',
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** Cria o perfil de estafeta (fica 'pending' até o staff aprovar). Devolve o courier_id. */
    public function createCourierProfile(array $profile): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO courier_profile
                (user_id, company_id, address, postal_code, iban, base_lat, base_long, approval_status,
                 profile_photo, iban_proof_doc, identity_doc, driving_license_doc,
                 criminal_record_doc, company_certificate_doc)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'pending\', ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $profile['user_id'],
            $profile['company_id'],            // pode ser null (estafeta independente)
            $profile['address'],
            $profile['postal_code'],
            $profile['iban'],
            $profile['base_lat'] ?? null,
            $profile['base_long'] ?? null,
            is_array($profile['profile_photo']) ? null : $profile['profile_photo'],         // os documentos podem ser null
            is_array($profile['iban_proof_doc']) ? null : $profile['iban_proof_doc'],
            is_array($profile['identity_doc']) ? null : $profile['identity_doc'],
            is_array($profile['driving_license_doc']) ? null : $profile['driving_license_doc'],
            is_array($profile['criminal_record_doc']) ? null : $profile['criminal_record_doc'],
            is_array($profile['company_certificate_doc']) ? null : $profile['company_certificate_doc'],
        ]);
        $courierId=(int)$this->db->lastInsertId();$documents=new CourierDocumentDAL();
        foreach(CourierDocumentDAL::COLUMNS as $column){
            if(!is_array($profile[$column]??null))continue;
            $url=$documents->store($courierId,$column,$profile[$column]);
            $q=$this->db->prepare("UPDATE courier_profile SET `$column`=? WHERE courier_id=?");$q->execute([$url,$courierId]);
        }
        return $courierId;
    }

    /**
     * Cria um cliente: uma linha em "user" e outra em "client_profile".
     * As duas inserções estão numa transação: ou ficam as duas gravadas, ou nenhuma.
     * Devolve o user_id e o client_id criados.
     */
    public function createClient(array $user, array $profile): array
    {
        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare(
                'INSERT INTO user (username, email, password_hash, name, phone, nif, role)
                 VALUES (?, ?, ?, ?, ?, ?, \'client\')'
            );
            $stmt->execute([
                $user['username'],
                $user['email'],
                $user['password_hash'],
                $user['name'],
                $user['phone'],
                $user['nif'],          // pode ser null
            ]);
            $userId = (int) $this->db->lastInsertId();

            $stmt = $this->db->prepare(
                'INSERT INTO client_profile (user_id, client_type, company_name, address, postal_code)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $userId,
                $profile['client_type'],
                $profile['company_name'],   // pode ser null
                $profile['address'],
                $profile['postal_code'],
            ]);
            $clientId = (int) $this->db->lastInsertId();

            $this->db->commit();

            return ['user_id' => $userId, 'client_id' => $clientId];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // APROVAÇÕES (painel do staff)
    // ------------------------------------------------------------------

    /** Estafetas à espera de aprovação, com os dados do utilizador e da empresa (se tiver). */
    public function findPendingCouriers(): array
    {
        return $this->db->query(
            "SELECT cp.courier_id, cp.user_id, u.name, u.email, u.phone, u.nif, u.created_at,
                    cp.address, cp.postal_code, cp.iban, cp.company_id,
                    c.company_name, c.company_code,
                    cp.profile_photo, cp.iban_proof_doc, cp.identity_doc, cp.driving_license_doc,
                    cp.criminal_record_doc, cp.company_certificate_doc
             FROM courier_profile cp
             JOIN user u ON u.user_id = cp.user_id
             LEFT JOIN company c ON c.company_id = cp.company_id
             WHERE cp.approval_status = 'pending' AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND u.closed_at IS NULL AND (cp.company_id IS NULL OR (c.account_status='active' AND c.blocked_at IS NULL))
             ORDER BY u.created_at"
        )->fetchAll();
    }

    /** user_id de um estafeta (para lhe enviar a notificação). */
    public function findCourierUserId(int $courierId): ?int
    {
        $stmt = $this->db->prepare('SELECT user_id FROM courier_profile WHERE courier_id = ?');
        $stmt->execute([$courierId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Aprova ou rejeita um estafeta que ainda está pendente. Devolve true se mudou. */
    public function setCourierApprovalStatus(int $courierId, string $status, int $staffId): bool
    {
        $guard=$this->db->prepare("SELECT cp.courier_id FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id
            WHERE cp.courier_id=? AND cp.approval_status='pending' AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND u.closed_at IS NULL AND u.account_status<>'blocked' AND (cp.company_id IS NULL OR EXISTS(SELECT 1 FROM company c WHERE c.company_id=cp.company_id AND c.account_status='active' AND c.blocked_at IS NULL)) FOR UPDATE");
        $guard->execute([$courierId]);if(!$guard->fetchColumn())return false;
        $stmt = $this->db->prepare(
            "UPDATE courier_profile
             SET approval_status = ?, approved_at = ?, staff_id = ?
             WHERE courier_id = ? AND approval_status = 'pending' AND removed_at IS NULL "
        );
        $stmt->execute([$status, $status === 'approved' ? date('Y-m-d H:i:s') : null, $staffId, $courierId]);
        return $stmt->rowCount() > 0;
    }

    /** Cria uma notificação para um utilizador OU para uma empresa. */
    public function createNotification(?int $userId, ?int $companyId, string $type, string $message): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO notification_center (user_id, company_id, type, message) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $companyId, $type, $message]);
    }
    
    // ------------------------------------------------------------------
    // APROVAÇÃO DE STAFF (painel do admin)
    // ------------------------------------------------------------------

    /** Staff à espera de aprovação pelo admin. */
    public function findPendingStaff(): array
    {
        $rows = $this->db->query(
            "SELECT sp.staff_id, sp.user_id, u.name, u.email, u.phone, u.nif, u.created_at, sp.approval_status,sp.address,sp.department,sp.experience,sp.notes,sp.birth_date,sp.cc_number,sp.iban,sp.application_source
             FROM staff_profile sp
             JOIN user u ON u.user_id = sp.user_id
             WHERE sp.approval_status = 'pending'
             ORDER BY u.created_at"
        )->fetchAll();
        foreach($rows as &$row){$q=$this->db->prepare('SELECT document_id,file_name,mime_type,file_size FROM staff_document WHERE staff_id=? ORDER BY document_id');$q->execute([$row['staff_id']]);$row['documents']=$q->fetchAll();}
        return $rows;
    }

    /** user_id de um membro do staff (para lhe enviar a notificação). */
    public function findStaffUserId(int $staffId): ?int
    {
        $stmt = $this->db->prepare('SELECT user_id FROM staff_profile WHERE staff_id = ?');
        $stmt->execute([$staffId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Aprova ou rejeita um membro do staff que ainda está pendente. Devolve true se mudou. */
    public function setStaffApprovalStatus(int $staffId, string $status, int $adminId, string $reason = ''): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE staff_profile
             SET approval_status = ?, approved_at = ?, admin_id = ?, rejected_at=?, rejection_reason=?
             WHERE staff_id = ? AND approval_status = 'pending'"
        );
        $stmt->execute([$status, $status === 'approved' ? date('Y-m-d H:i:s') : null, $adminId, $status==='rejected'?date('Y-m-d H:i:s'):null,$status==='rejected'?$reason:null, $staffId]);
        $changed=$stmt->rowCount()>0;
        if($changed){$update=$this->db->prepare('UPDATE user u JOIN staff_profile sp ON sp.user_id=u.user_id SET u.account_status=? WHERE sp.staff_id=?');$update->execute([$status==='approved'?'active':'rejected',$staffId]);}
        return $changed;
    }
    
    // ------------------------------------------------------------------
    // Mandatory change of the initial password (staff approved with 123456)
    // ------------------------------------------------------------------

    public function mustChangePassword(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT must_change_password FROM user WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function lockPasswordHash(int $userId): ?string
    {
        $stmt = $this->db->prepare('SELECT password_hash FROM user WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        return $hash === false ? null : (string) $hash;
    }

    public function setNewPassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->prepare('UPDATE user SET password_hash = ?, must_change_password = 0 WHERE user_id = ?');
        $stmt->execute([$passwordHash, $userId]);
    }
}
