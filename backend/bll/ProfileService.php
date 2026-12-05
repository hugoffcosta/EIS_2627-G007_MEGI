<?php
/**
 * Camada de Lógica de Negócio (BLL) - "My Profile" do staff e do admin.
 *
 * Cada pessoa só vê e altera os SEUS dados: o user_id vem sempre da sessão,
 * nunca do pedido. Pode mudar nome, email, telefone, password e (staff) IBAN.
 * O NIF e o cargo só mudam pelo admin, por isso aqui são só de leitura.
 */

require_once __DIR__ . '/../dal/ProfileDAL.php';
require_once __DIR__ . '/AuthService.php';

class ProfileService
{
    private const ROLES = ['staff', 'admin'];

    private ProfileDAL $profiles;

    public function __construct()
    {
        $this->profiles = new ProfileDAL();
    }

    /** Dados do utilizador autenticado (sem a password). */
    public function getMine(): array
    {
        return $this->publicData($this->load($this->requireUser()));
    }

    /** Valida e grava as alterações do próprio utilizador. */
    public function updateMine(array $data): array
    {
        $userId = $this->requireUser();
        $user   = $this->load($userId);

        $name  = trim((string) ($data['name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));

        if (!preg_match('/^[\p{L}\p{M}\' .-]{3,100}$/u', $name)) {
            throw new InvalidArgumentException('The name may only contain letters and spaces (3 to 100 characters).');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 100) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        if (!preg_match('/^[29]\d{8}$/', $phone)) {
            throw new InvalidArgumentException('Enter a valid Portuguese phone number (9 digits, starting with 2 or 9).');
        }
        if ($this->profiles->emailUsedByOther($email, $userId)) {
            throw new DomainException('This email is already used by another account.');
        }

        $iban = null;
        if ($user['role'] === 'staff') {
            $iban = strtoupper(preg_replace('/\s+/', '', (string) ($data['iban'] ?? '')));
            if (!preg_match('/^PT50\d{21}$/', $iban)) {
                throw new InvalidArgumentException('Enter a valid Portuguese IBAN (PT50 followed by 21 digits).');
            }
        }

        // Password: só muda se algum dos três campos vier preenchido
        $current = (string) ($data['current_password'] ?? '');
        $new     = (string) ($data['new_password'] ?? '');
        $confirm = (string) ($data['confirm_password'] ?? '');
        $changePassword = $current !== '' || $new !== '' || $confirm !== '';
        if ($changePassword) {
            if (!password_verify($current, $user['password_hash'])) {
                throw new InvalidArgumentException('The current password is incorrect.');
            }
            if (mb_strlen($new) < 8) {
                throw new InvalidArgumentException('The new password must have at least 8 characters.');
            }
            if ($new !== $confirm) {
                throw new InvalidArgumentException('The new passwords do not match.');
            }
            if ($new === $current) {
                throw new InvalidArgumentException('The new password must be different from the current one.');
            }
        }

        Database::beginTransaction();
        try {
            $this->profiles->updateUser($userId, $name, $email, $phone);
            if ($iban !== null) {
                $this->profiles->updateStaffIban($userId, $iban);
            }
            if ($changePassword) {
                $this->profiles->updatePassword($userId, password_hash($new, PASSWORD_DEFAULT));
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        // O nome e o email aparecem nas páginas a partir da sessão
        $_SESSION['name']  = $name;
        $_SESSION['email'] = $email;

        return ['profile' => $this->publicData($this->load($userId)), 'password_changed' => $changePassword];
    }

    /** Só staff e admin com sessão iniciada. Devolve o user_id da sessão. */
    private function requireUser(): int
    {
        AuthService::startSession();
        if (empty($_SESSION['role']) || empty($_SESSION['user_id'])) {
            throw new RuntimeException('Not authenticated.', 401);
        }
        if (!in_array($_SESSION['role'], self::ROLES, true)) {
            throw new RuntimeException('Access denied.', 403);
        }
        return (int) $_SESSION['user_id'];
    }

    private function load(int $userId): array
    {
        $user = $this->profiles->findById($userId);
        if ($user === null) {
            throw new RuntimeException('Not authenticated.', 401);
        }
        return $user;
    }

    /** O que pode ir para o browser (nunca o password_hash). */
    private function publicData(array $u): array
    {
        $data = [
            'name'  => $u['name'],
            'email' => $u['email'],
            'phone' => (string) ($u['phone'] ?? ''),
            'nif'   => (string) ($u['nif'] ?? ''),
            'role'  => $u['role'],
            'role_label' => $u['role'] === 'admin' ? 'Administrator' : 'Staff',
            'code'  => $u['role'] === 'admin'
                ? sprintf('#ADM-%03d', (int) $u['admin_id'])
                : sprintf('#STF-%03d', (int) $u['staff_id']),
        ];
        if ($u['role'] === 'staff') {
            $data['iban'] = (string) ($u['iban'] ?? '');
        }
        return $data;
    }
}
