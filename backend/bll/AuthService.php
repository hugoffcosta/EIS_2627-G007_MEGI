<?php
/**
 * Camada de Lógica de Negócio (BLL) - autenticação e registo.
 *
 * Aqui ficam as regras: validar os dados, encriptar e verificar a password,
 * confirmar o role e guardar o utilizador na sessão.
 * Não tem SQL: pede os dados à DAL (UserDAL).
 *
 * Exceções usadas (a API converte-as no código HTTP certo):
 *   InvalidArgumentException -> dados inválidos (400)
 *   DomainException          -> conflito, ex.: email já registado (409)
 *   RuntimeException         -> login recusado (401)
 */

require_once __DIR__ . '/../dal/UserDAL.php';
require_once __DIR__ . '/../dal/CompanyDAL.php';

class AuthService
{
    private UserDAL $users;
    private CompanyDAL $companies;

    public function __construct()
    {
        $this->users     = new UserDAL();
        $this->companies = new CompanyDAL();
    }

    /** Inicia a sessão PHP, se ainda não estiver iniciada. */
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    /**
     * Garante que quem fez o pedido está autenticado com o role indicado.
     * Devolve os dados da sessão (ex.: staff_id). Usado no início de cada API protegida.
     *   sem sessão   -> RuntimeException com código 401
     *   role errado  -> RuntimeException com código 403
     */
    public static function requireRole(string $role, bool $allowPasswordChange = false): array
    {
        self::startSession();
        if (empty($_SESSION['role'])) {
            throw new RuntimeException('Not authenticated.', 401);
        }
        if ($_SESSION['role'] !== $role) {
            throw new RuntimeException('Access denied.', 403);
        }
        if(in_array($role,['client','courier','company'],true)){
            $sql=$role==='company'?'SELECT closed_at,account_status,blocked_at FROM company WHERE company_id=?':'SELECT closed_at,account_status,blocked_at FROM user WHERE user_id=?';
            $stmt=Database::getConnection()->prepare($sql);$stmt->execute([$role==='company'?($_SESSION['company_id']??0):($_SESSION['user_id']??0)]);$account=$stmt->fetch();
            if($account&&($account['closed_at']!==null||$account['account_status']==='inactive'))throw new RuntimeException('This account has been closed.',403);
            if($account&&($account['account_status']==='blocked'||$account['blocked_at']!==null))throw new RuntimeException('This account is blocked. Contact TrustPort Staff.',403);
            if($role==='courier'){
                $parent=Database::getConnection()->prepare('SELECT c.account_status,c.blocked_at,c.closed_at FROM courier_profile cp JOIN company c ON c.company_id=cp.company_id WHERE cp.user_id=?');$parent->execute([$_SESSION['user_id']??0]);$company=$parent->fetch();
                if($company&&($company['account_status']==='inactive'||$company['closed_at']!==null))throw new RuntimeException('Your company account has been closed.',403);
                if($company&&($company['account_status']==='blocked'||$company['blocked_at']!==null))throw new RuntimeException('Your company account is blocked. Contact TrustPort Staff.',403);
            }
            if(!$account||$account['closed_at']!==null||($role==='courier'&&$account['account_status']!=='active'))throw new RuntimeException('This account is closed.',403);
        }
        if($role==='staff'){
            $q=Database::getConnection()->prepare('SELECT sp.approval_status,u.account_status,u.closed_at,u.blocked_at FROM staff_profile sp JOIN user u ON u.user_id=sp.user_id WHERE sp.staff_id=? AND u.user_id=?');$q->execute([$_SESSION['staff_id']??0,$_SESSION['user_id']??0]);$staff=$q->fetch();
            if(!$staff||$staff['approval_status']!=='approved'||$staff['account_status']!=='active'||$staff['closed_at']!==null||$staff['blocked_at']!==null)throw new RuntimeException('Your staff account is not approved or is inactive.',403);
        }
        // Initial password (123456) still in use: every endpoint is blocked until the user defines a new one.
        if (!$allowPasswordChange && !empty($_SESSION['must_change_password'])) {
            throw new RuntimeException('You must set a new password before continuing.', 403);
        }
        return $_SESSION;
    }

    // ------------------------------------------------------------------
    // LOGIN
    // ------------------------------------------------------------------

    /**
     * Login de qualquer tipo de conta.
     * $role: 'client', 'courier', 'company', 'staff' ou 'admin'
     * Devolve os dados públicos do utilizador autenticado.
     */
    public function login(string $role, string $email, string $password): array
    {
        $email = trim($email);

        // 1. Validar os dados recebidos
        if (!in_array($role, ['client', 'courier', 'company', 'staff', 'admin'], true)) {
            throw new InvalidArgumentException('Unknown account type.');
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        if ($password === '') {
            throw new InvalidArgumentException('Password is required.');
        }

        // 2. As empresas têm login próprio, na tabela "company"
        if ($role === 'company') {
            return $this->loginCompany($email, $password);
        }

        // 3. Procurar o utilizador e verificar a password (encriptada com password_hash)
        $user = $this->users->findByEmail($email);
        if ($user === null || !password_verify($password, $user['password_hash'])) {
            // Mesma mensagem nos dois casos, para não revelar que emails existem
            throw new RuntimeException('Incorrect email or password.');
        }

        // 4. Confirmar que a conta é do tipo da página de login usada
        if($user['closed_at']!==null||$user['account_status']==='inactive')throw new RuntimeException('This account has been closed.',403);
        if($user['account_status']==='blocked'||$user['blocked_at']!==null)throw new RuntimeException('This account is blocked. Contact TrustPort Staff.',403);
        if($user['closed_at']!==null)throw new RuntimeException('This account is closed.',403);
        if ($user['role'] !== $role) {
            $article = $role === 'admin' ? 'an' : 'a';
            throw new RuntimeException("This account is not $article $role account. Use the correct login page.");
        }

        // 5. Ler o perfil e aplicar as regras de aprovação de cada tipo
        $userId = (int) $user['user_id'];
        $extra  = [];

        switch ($role) {
            case 'client':
                $profile = $this->users->findClientProfile($userId);
                if ($profile === null) {
                    throw new RuntimeException('Client profile not found.');
                }
                $extra = ['client_id' => (int) $profile['client_id']];
                break;

            case 'courier':
                // O estafeta só entra depois de aprovado pelo staff
                $profile = $this->users->findCourierProfile($userId);
                if ($profile === null) {
                    throw new RuntimeException('Courier profile not found.');
                }
                $this->checkApproval($profile['approval_status'], 'our staff');
                $extra = [
                    'courier_id' => (int) $profile['courier_id'],
                    'company_id' => $profile['company_id'] !== null ? (int) $profile['company_id'] : null,
                ];
                break;

            case 'staff':
                // O staff só entra depois de aprovado pelo admin
                $profile = $this->users->findStaffProfile($userId);
                if ($profile === null) {
                    throw new RuntimeException('Staff profile not found.');
                }
                $this->checkApproval($profile['approval_status'], 'the administrator');
                $extra = ['staff_id' => (int) $profile['staff_id']];
                // Approved with the default password: a new password is mandatory before using the panel
                if ($this->users->mustChangePassword($userId)) {
                    $extra['must_change_password'] = true;
                }
                break;

            case 'admin':
                $profile = $this->users->findAdminProfile($userId);
                if ($profile === null) {
                    throw new RuntimeException('Admin profile not found.');
                }
                $extra = ['admin_id' => (int) $profile['admin_id']];
                break;
        }

        // 6. Guardar na sessão
        $this->startUserSession($userId, $role, $user['name'], $user['email'], $extra);

        return $this->currentUser();
    }

    /** Mantido para compatibilidade: login de cliente. */
    public function loginClient(string $email, string $password): array
    {
        return $this->login('client', $email, $password);
    }

    /** Login de uma empresa (tabela "company"). Só entra se estiver aprovada pelo staff. */
    private function loginCompany(string $email, string $password): array
    {
        $company = $this->companies->findByEmail($email);
        if ($company === null || !password_verify($password, $company['password_hash'])) {
            throw new RuntimeException('Incorrect email or password.');
        }

        if($company['closed_at']!==null||$company['account_status']==='inactive')throw new RuntimeException('This account has been closed.',403);
        if ($company['account_status']==='blocked'||$company['blocked_at']!==null)throw new RuntimeException('This company account is blocked. Contact TrustPort Staff.',403);
        $this->checkApproval($company['approval_status'], 'our staff');
        if($company['closed_at']!==null)throw new RuntimeException('This account is closed.',403);

        // As empresas não têm user_id: guarda-se o company_id
        $this->startUserSession(null, 'company', $company['company_name'], $company['email'], [
            'company_id' => (int) $company['company_id'],
        ]);

        return $this->currentUser();
    }

    /** Recusa o login de contas pendentes ou rejeitadas. */
    private function checkApproval(string $status, string $approvedBy): void
    {
        if ($status === 'pending') {
            throw new RuntimeException('Your account is still waiting for approval by ' . $approvedBy . '.');
        }
        if ($status !== 'approved') {
            throw new RuntimeException('Your registration was not approved. Please contact us for more information.');
        }
    }

    // ------------------------------------------------------------------
    // REGISTO
    // ------------------------------------------------------------------

    /**
     * Regista um cliente novo e deixa-o logo autenticado.
     * $data tem: name, email, phone, nif (opcional), client_type (individual/business),
     *            company_name (obrigatório se business), address, postal_code, city, password
     */
    public function registerClient(array $data): array
    {
        // 1. Limpar os dados recebidos
        $name     = trim($data['name'] ?? '');
        $email    = strtolower(trim($data['email'] ?? ''));
        $phone    = trim($data['phone'] ?? '');
        $nif      = trim($data['nif'] ?? '');
        $type     = strtolower(trim($data['client_type'] ?? ''));
        $company  = trim($data['company_name'] ?? '');
        $address  = trim($data['address'] ?? '');
        $postal   = trim($data['postal_code'] ?? '');
        $city     = trim($data['city'] ?? '');
        $password = $data['password'] ?? '';

        // 2. Validar (o browser já valida, mas o servidor nunca confia no browser)
        if (mb_strlen($name) < 3) {
            throw new InvalidArgumentException('Full name must have at least 3 characters.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        if (!preg_match('/^[0-9]{9}$/', $phone)) {
            throw new InvalidArgumentException('Phone number must have 9 digits.');
        }
        if ($nif !== '' && !preg_match('/^[0-9]{9}$/', $nif)) {
            throw new InvalidArgumentException('NIF must have 9 digits.');
        }
        if (!in_array($type, ['individual', 'business'], true)) {
            throw new InvalidArgumentException('Select a client type (Individual or Business).');
        }
        if ($type === 'business' && $company === '') {
            throw new InvalidArgumentException('Company name is required for business clients.');
        }
        if ($address === '' || $city === '') {
            throw new InvalidArgumentException('Street address and city are required.');
        }
        if (!preg_match('/^[0-9]{4}-[0-9]{3}$/', $postal)) {
            throw new InvalidArgumentException('Postal code must use the format 0000-000.');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException('Password must have at least 8 characters.');
        }

        // 3. Regras de negócio: email e NIF não podem estar repetidos
        if ($this->users->emailExists($email)) {
            throw new DomainException('There is already an account with this email.');
        }
        if ($nif !== '' && $this->users->nifExists($nif)) {
            throw new DomainException('There is already an account with this NIF.');
        }

        // 4. Gravar (a password é encriptada antes de ir para a BD)
        $ids = $this->users->createClient(
            [
                'username'      => $this->generateUsername($email),
                'email'         => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'name'          => $name,
                'phone'         => $phone,
                'nif'           => $nif === '' ? null : $nif,
            ],
            [
                'client_type'  => $type,
                'company_name' => $company === '' ? null : $company,
                // A tabela client_profile não tem cidade: fica junta à morada
                'address'     => $address . ', ' . $city,
                'postal_code' => $postal,
            ]
        );

        // 5. Deixar o cliente autenticado, para entrar logo no menu
        $this->startUserSession($ids['user_id'], 'client', $name, $email, [
            'client_id' => $ids['client_id'],
        ]);

        return $this->currentUser();
    }

    /**
     * Cria um username a partir do email (ex.: "sofia.lima@mail.pt" -> "sofia.lima").
     * Se já existir, acrescenta um número: "sofia.lima2", "sofia.lima3"...
     */
    private function generateUsername(string $email): string
    {
        $base = preg_replace('/[^a-z0-9._]/', '', strstr($email, '@', true));
        $base = substr($base !== '' ? $base : 'user', 0, 45);

        $username = $base;
        $n = 2;
        while ($this->users->usernameExists($username)) {
            $username = $base . $n;
            $n++;
        }
        return $username;
    }

    // ------------------------------------------------------------------
    // SESSÃO
    // ------------------------------------------------------------------

    /** Guarda o utilizador na sessão (com um id de sessão novo, contra "session fixation"). */
    private function startUserSession(?int $userId, string $role, string $name, string $email, array $extra = []): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION = array_merge([
            'user_id' => $userId,
            'role'    => $role,
            'name'    => $name,
            'email'   => $email,
        ], $extra);
    }

    /** Termina a sessão. */
    public function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    /** Devolve o utilizador autenticado (sem dados sensíveis) ou null. */
    public function currentUser(): ?array
    {
        self::startSession();
        if (empty($_SESSION['role'])) {
            return null;
        }
        if (!empty($_SESSION['must_change_password'])) {
            // Only what the page needs to show the mandatory password change
            $session = self::requireRole($_SESSION['role'], true);
            return ['role' => $session['role'], 'name' => $session['name'], 'email' => $session['email'],
                    'must_change_password' => true];
        }
        self::requireRole($_SESSION['role']);

        require_once __DIR__ . '/ProfileService.php';
        return (new ProfileService())->getMine();
    }

    /**
     * Mandatory change of the initial password (staff approved with 123456).
     * The current password is checked again; the new one must have 8+ characters,
     * an uppercase letter and a number, match the confirmation and differ from the initial one.
     */
    public function changeInitialPassword(string $current, string $new, string $confirm): array
    {
        $session = self::requireRole($_SESSION['role'] ?? '', true);
        if (empty($session['must_change_password']) || empty($session['user_id'])) {
            throw new DomainException('There is no pending password change for this account.');
        }
        if (strlen($new) < 8 || !preg_match('/\p{Lu}/u', $new) || !preg_match('/[0-9]/', $new)) {
            throw new InvalidArgumentException('The new password must have at least 8 characters, one uppercase letter and one number.');
        }
        if ($new !== $confirm) {
            throw new InvalidArgumentException('The new passwords do not match.');
        }
        if ($new === $current || $new === '123456') {
            throw new InvalidArgumentException('Choose a password different from the initial one.');
        }

        $userId = (int) $session['user_id'];
        Database::beginTransaction();
        try {
            $hash = $this->users->lockPasswordHash($userId);
            if ($hash === null || !password_verify($current, $hash)) {
                throw new InvalidArgumentException('The current password is incorrect.');
            }
            $this->users->setNewPassword($userId, password_hash($new, PASSWORD_DEFAULT));
            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        session_regenerate_id(true);
        unset($_SESSION['must_change_password']);
        return $this->currentUser();
    }
}
