<?php
/**
 * Camada de Lógica de Negócio (BLL) - importação e exportação CSV (secção 6 do enunciado).
 *
 * Entidades: users (clientes e estafetas), vehicles, orders e staff. Só o administrador tem acesso.
 *
 * Exportar: devolve as linhas da base de dados em CSV (separador ';', UTF-8 com BOM para abrir no Excel).
 * Importar: lê o ficheiro, valida TODAS as linhas e só grava se não houver erros (uma única transação).
 *   - users:    cria user + client_profile ou courier_profile (o estafeta fica 'pending' até o staff aprovar)
 *   - staff:    cria user + staff_profile
 *   - vehicles: cria o veículo e, se indicado, liga-o ao estafeta (courier_vehicle)
 *   - orders:   cria a encomenda 'pending' (por pagar) com um produto; o preço segue a fórmula da secção 5
 */

require_once __DIR__ . '/../dal/CsvDAL.php';
require_once __DIR__ . '/AuthService.php';

class CsvService
{
    public const ENTITIES = ['users', 'vehicles', 'orders', 'staff'];

    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_ROWS = 1000;
    private const DEFAULT_PASSWORD = 'password123';
    private const VOLUMETRIC_FACTOR = 200;

    /** Colunas aceites na importação (as marcadas em REQUIRED são obrigatórias). */
    private const IMPORT_COLUMNS = [
        'users'    => ['email', 'name', 'role', 'phone', 'nif', 'password', 'address', 'postal_code',
                       'client_type', 'company_name', 'company_code', 'iban'],
        'staff'    => ['email', 'name', 'phone', 'nif', 'password', 'birth_date', 'department', 'address',
                       'iban', 'monthly_salary', 'approval_status'],
        'vehicles' => ['license_plate', 'type_name', 'brand', 'model', 'color', 'year', 'fuel_type',
                       'max_weight_kg', 'max_vol_m3', 'company_code', 'courier_email',
                       'insurance_expiry_date', 'inspection_expiry_date', 'approval_status'],
        'orders'   => ['client_email', 'pickup_address', 'dropoff_address', 'origin_lat', 'origin_long',
                       'dest_lat', 'dest_long', 'distance_km', 'service_type', 'pickup_at',
                       'product_description', 'category_id', 'quantity', 'weight_kg', 'volume_m3', 'notes'],
    ];
    private const REQUIRED = [
        'users'    => ['email', 'name', 'role'],
        'staff'    => ['email', 'name'],
        'vehicles' => ['license_plate', 'type_name', 'brand', 'model'],
        'orders'   => ['client_email', 'pickup_address', 'dropoff_address', 'origin_lat', 'origin_long',
                       'dest_lat', 'dest_long', 'distance_km', 'product_description', 'weight_kg', 'volume_m3'],
    ];

    private const FUEL_TYPES = ['gasoline', 'diesel', 'electric', 'hybrid', 'gas', 'none'];

    private CsvDAL $dal;

    public function __construct()
    {
        $this->dal = new CsvDAL();
    }

    // ------------------------------------------------------------------
    // EXPORTAR
    // ------------------------------------------------------------------

    /** Devolve ['filename' => ..., 'content' => texto CSV]. */
    public function export(string $entity): array
    {
        AuthService::requireRole('admin');
        $this->checkEntity($entity);

        $rows = match ($entity) {
            'users'    => $this->dal->exportUsers(),
            'vehicles' => $this->dal->exportVehicles(),
            'orders'   => $this->dal->exportOrders(),
            'staff'    => $this->dal->exportStaff(),
        };
        $header = $rows ? array_keys($rows[0]) : $this->emptyExportHeader($entity);

        return [
            'filename' => 'trustport_' . $entity . '_' . date('Y-m-d') . '.csv',
            'content'  => $this->toCsv($header, $rows),
        ];
    }

    /** Ficheiro modelo (só o cabeçalho e uma linha de exemplo) para preencher e importar. */
    public function template(string $entity): array
    {
        AuthService::requireRole('admin');
        $this->checkEntity($entity);

        $examples = [
            'users'    => ['ana.sousa@mail.pt', 'Ana Sousa', 'client', '912345678', '234567891', '', 'Rua do Almada 10, Porto',
                           '4050-032', 'individual', '', '', ''],
            'staff'    => ['joana.reis@trustport.pt', 'Joana Reis', '913456789', '245678912', '', '1994-05-20',
                           'Operations', 'Rua de Ceuta 5, Porto', 'PT50000201231234567890159', '1200.00', 'approved'],
            'vehicles' => ['AB-12-CD', 'van', 'Renault', 'Master', 'White', '2022', 'diesel', '', '', 'COMP-2026-RAPID001',
                           '', '2027-12-31', '2027-06-30', 'approved'],
            'orders'   => ['sofia.lima@mail.pt', 'FEUP, Rua Dr. Roberto Frias, Porto', 'Avenida dos Aliados, Porto',
                           '41.178000', '-8.596000', '41.148300', '-8.611000', '4.20', 'standard', '2026-12-20 10:00',
                           'Caixa de livros', '2', '1', '3.00', '0.020', ''],
        ];

        return [
            'filename' => 'trustport_' . $entity . '_template.csv',
            'content'  => $this->toCsv(self::IMPORT_COLUMNS[$entity], [$examples[$entity]]),
        ];
    }

    // ------------------------------------------------------------------
    // IMPORTAR
    // ------------------------------------------------------------------

    public function import(string $entity, ?array $file): array
    {
        $session = AuthService::requireRole('admin');
        $this->checkEntity($entity);
        $rows = $this->readCsv($file, $entity);

        $errors = [];
        $created = 0;
        $seen = [];   // evita duplicados dentro do próprio ficheiro

        Database::beginTransaction();
        try {
            foreach ($rows as $line => $row) {
                try {
                    match ($entity) {
                        'users'    => $this->importUser($row, $seen),
                        'staff'    => $this->importStaff($row, $seen, isset($session['admin_id']) ? (int) $session['admin_id'] : null),
                        'vehicles' => $this->importVehicle($row, $seen),
                        'orders'   => $this->importOrder($row),
                    };
                    $created++;
                } catch (InvalidArgumentException $e) {
                    $errors[] = "Line $line: " . $e->getMessage();
                    if (count($errors) >= 50) {
                        $errors[] = 'Too many errors: import stopped.';
                        break;
                    }
                }
            }

            if ($errors) {
                Database::rollBack();
                return ['imported' => 0, 'errors' => $errors];
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return ['imported' => $created, 'errors' => []];
    }

    private function importUser(array $r, array &$seen): void
    {
        $role = strtolower($r['role']);
        if (!in_array($role, ['client', 'courier'], true)) {
            throw new InvalidArgumentException('role must be "client" or "courier" (use the staff file for staff).');
        }
        $userId = $this->dal->insertUser($this->newUser($r, $role, $role === 'courier' ? 'pending' : 'active', $seen));

        if ($role === 'client') {
            $type = strtolower($r['client_type'] ?: 'individual');
            if (!in_array($type, ['individual', 'business'], true)) {
                throw new InvalidArgumentException('client_type must be "individual" or "business".');
            }
            if ($type === 'business' && $r['company_name'] === '') {
                throw new InvalidArgumentException('company_name is required for business clients.');
            }
            $this->dal->insertClientProfile($userId, [
                'client_type'  => $type,
                'company_name' => $type === 'business' ? $this->limit($r['company_name'], 150, 'company_name') : null,
                'address'      => $this->optional($r['address'], 255, 'address'),
                'postal_code'  => $this->postalCode($r['postal_code']),
            ]);
            return;
        }

        $companyId = null;
        if ($r['company_code'] !== '') {
            $companyId = $this->dal->findCompanyIdByCode($r['company_code']);
            if ($companyId === null) {
                throw new InvalidArgumentException("company_code \"{$r['company_code']}\" does not exist.");
            }
        }
        $this->dal->insertCourierProfile($userId, [
            'company_id'  => $companyId,
            'address'     => $this->optional($r['address'], 255, 'address'),
            'postal_code' => $this->postalCode($r['postal_code']),
            'iban'        => $this->iban($r['iban']),
        ]);
    }

    private function importStaff(array $r, array &$seen, ?int $adminId): void
    {
        $status = strtolower($r['approval_status'] ?: 'approved');
        if (!in_array($status, ['approved', 'pending'], true)) {
            throw new InvalidArgumentException('approval_status must be "approved" or "pending".');
        }
        $salary = $r['monthly_salary'] === '' ? 0.0 : $this->number($r['monthly_salary'], 'monthly_salary', 0, 9999999);

        $userId = $this->dal->insertUser($this->newUser($r, 'staff', $status === 'approved' ? 'active' : 'pending', $seen));
        $this->dal->insertStaffProfile($userId, [
            'birth_date'      => $this->date($r['birth_date'], 'birth_date'),
            'department'      => $this->optional($r['department'], 120, 'department'),
            'address'         => $this->optional($r['address'], 255, 'address'),
            'iban'            => $this->iban($r['iban']),
            'monthly_salary'  => number_format($salary, 2, '.', ''),
            'approval_status' => $status,
        ], $status === 'approved' ? $adminId : null, $status === 'approved' ? $this->now() : null);
    }

    private function importVehicle(array $r, array &$seen): void
    {
        $plate = strtoupper($r['license_plate']);
        if (!preg_match('/^(?:[A-Z]{2}|[0-9]{2})-(?:[A-Z]{2}|[0-9]{2})-(?:[A-Z]{2}|[0-9]{2})$/D', $plate)) {
            throw new InvalidArgumentException('license_plate must use the XX-XX-XX format (e.g. AA-12-BB).');
        }
        if (isset($seen['plate'][$plate]) || $this->dal->plateExists($plate)) {
            throw new InvalidArgumentException("license plate $plate already exists.");
        }
        $seen['plate'][$plate] = true;

        $type = $this->dal->findVehicleType(strtolower($r['type_name']));
        if ($type === null) {
            throw new InvalidArgumentException("type_name \"{$r['type_name']}\" does not exist (bicycle, motorcycle, car, van or truck).");
        }
        $fuel = strtolower($r['fuel_type'] ?: 'none');
        if ($fuel === 'petrol') $fuel = 'gasoline';
        if (!in_array($fuel, self::FUEL_TYPES, true)) {
            throw new InvalidArgumentException('fuel_type must be one of: ' . implode(', ', self::FUEL_TYPES) . '.');
        }
        $status = strtolower($r['approval_status'] ?: 'pending');
        if (!in_array($status, ['approved', 'pending'], true)) {
            throw new InvalidArgumentException('approval_status must be "approved" or "pending".');
        }
        $year = null;
        if ($r['year'] !== '') {
            $year = filter_var($r['year'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1950, 'max_range' => (int) date('Y') + 1]]);
            if ($year === false) throw new InvalidArgumentException('year is not valid.');
        }

        $companyId = null;
        if ($r['company_code'] !== '') {
            $companyId = $this->dal->findCompanyIdByCode($r['company_code']);
            if ($companyId === null) throw new InvalidArgumentException("company_code \"{$r['company_code']}\" does not exist.");
        }
        $courierId = null;
        if ($r['courier_email'] !== '') {
            $courierId = $this->dal->findCourierIdByEmail(strtolower($r['courier_email']));
            if ($courierId === null) throw new InvalidArgumentException("courier_email \"{$r['courier_email']}\" is not a registered courier.");
        }
        if ($companyId === null && $courierId === null) {
            throw new InvalidArgumentException('give a company_code or a courier_email (the vehicle needs an owner).');
        }

        // Sem capacidade no ficheiro, usa a do tipo de veículo (vehicle_type)
        $weight = $r['max_weight_kg'] === '' ? (float) $type['max_weight_kg'] : $this->number($r['max_weight_kg'], 'max_weight_kg', 0.01, 99999);
        $volume = $r['max_vol_m3'] === '' ? (float) $type['max_vol_m3'] : $this->number($r['max_vol_m3'], 'max_vol_m3', 0.01, 9999);

        $vehicleId = $this->dal->insertVehicle([
            'company_id'             => $companyId,
            'type_name'              => $type['type_name'],
            'license_plate'          => $plate,
            'brand'                  => $this->limit($r['brand'], 50, 'brand'),
            'model'                  => $this->limit($r['model'], 50, 'model'),
            'color'                  => $this->optional($r['color'], 30, 'color'),
            'year'                   => $year,
            'fuel_type'              => $fuel,
            'max_weight_kg'          => $weight,
            'max_vol_m3'             => $volume,
            'insurance_expiry_date'  => $this->date($r['insurance_expiry_date'], 'insurance_expiry_date'),
            'inspection_expiry_date' => $this->date($r['inspection_expiry_date'], 'inspection_expiry_date'),
            'approval_status'        => $status,
        ]);
        if ($courierId !== null) {
            $this->dal->linkCourierVehicle($courierId, $vehicleId);
        }
    }

    private function importOrder(array $r): void
    {
        $clientId = $this->dal->findClientIdByEmail(strtolower($r['client_email']));
        if ($clientId === null) {
            throw new InvalidArgumentException("client_email \"{$r['client_email']}\" is not a registered client.");
        }
        $originLat = $this->number($r['origin_lat'], 'origin_lat', -90, 90);
        $originLng = $this->number($r['origin_long'], 'origin_long', -180, 180);
        $destLat   = $this->number($r['dest_lat'], 'dest_lat', -90, 90);
        $destLng   = $this->number($r['dest_long'], 'dest_long', -180, 180);
        $km        = $this->number($r['distance_km'], 'distance_km', 0.01, 5000);

        $service = strtolower($r['service_type'] ?: 'standard');
        if (!in_array($service, ['standard', 'express'], true)) {
            throw new InvalidArgumentException('service_type must be "standard" or "express".');
        }
        $categoryId = $r['category_id'] === '' ? 7 : filter_var($r['category_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($categoryId === false || !$this->dal->categoryIsActive($categoryId)) {
            throw new InvalidArgumentException('category_id does not exist.');
        }
        $quantity = $r['quantity'] === '' ? 1 : filter_var($r['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
        if ($quantity === false) throw new InvalidArgumentException('quantity must be a whole number from 1 to 999.');
        $weight = $this->number($r['weight_kg'], 'weight_kg', 0.001, 99999);
        $volume = $this->number($r['volume_m3'], 'volume_m3', 0.000001, 999);

        $pickupAt = null;
        if ($r['pickup_at'] !== '') {
            $date = DateTime::createFromFormat('Y-m-d H:i', $r['pickup_at']) ?: DateTime::createFromFormat('Y-m-d H:i:s', $r['pickup_at']);
            if (!$date) throw new InvalidArgumentException('pickup_at must use the format YYYY-MM-DD HH:MM.');
            $pickupAt = $date->format('Y-m-d H:i:s');
        }

        // Preço com a fórmula do enunciado (secção 5), usando a distância do ficheiro
        $pricing = $this->dal->currentPricing();
        if ($pricing === null) {
            throw new RuntimeException('Prices are not configured yet.', 500);
        }
        $chargeable = max($weight * $quantity, $volume * $quantity * self::VOLUMETRIC_FACTOR);
        $base = (float) $pricing['fee_base'] + $km * (float) $pricing['rate_km'] + $chargeable * (float) $pricing['rate_kg'];
        $price = round($base * ($service === 'express' ? (float) $pricing['express_multiplier'] : 1.0), 2);

        $orderId = $this->dal->insertOrder([
            'client_id'                   => $clientId,
            'pickup_address'              => $this->limit($r['pickup_address'], 255, 'pickup_address'),
            'dropoff_address'             => $this->limit($r['dropoff_address'], 255, 'dropoff_address'),
            'origin_lat'                  => round($originLat, 6),
            'origin_long'                 => round($originLng, 6),
            'dest_lat'                    => round($destLat, 6),
            'dest_long'                   => round($destLng, 6),
            'pickup_at'                   => $pickupAt,
            'distance_km'                 => round($km, 2),
            'service_type'                => $service,
            'price'                       => $price,
            'pricing_setting_id'          => (int) $pricing['setting_id'],
            'platform_commission_percent' => (float) $pricing['platform_commission_percent'],
            'notes'                       => $this->optional($r['notes'], 500, 'notes'),
        ]);
        $this->dal->insertOrderProduct($orderId, $clientId, [
            'category_id' => $categoryId,
            'description' => $this->limit($r['product_description'], 255, 'product_description'),
            'weight_kg'   => round($weight, 2),
            'volume_m3'   => round($volume, 3),
            'quantity'    => $quantity,
        ]);
    }

    // ------------------------------------------------------------------
    // REGRAS AUXILIARES
    // ------------------------------------------------------------------

    /** Valida os campos comuns a todos os utilizadores e devolve a linha para a tabela user. */
    private function newUser(array $r, string $role, string $accountStatus, array &$seen): array
    {
        $email = strtolower($r['email']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            throw new InvalidArgumentException('email is not valid.');
        }
        if (isset($seen['email'][$email]) || $this->dal->emailExists($email)) {
            throw new InvalidArgumentException("email $email is already registered.");
        }
        $nif = $r['nif'] !== '' ? $r['nif'] : null;
        if ($nif !== null) {
            if (!preg_match('/^[0-9]{9}$/D', $nif)) throw new InvalidArgumentException('nif must have 9 digits.');
            if (isset($seen['nif'][$nif]) || $this->dal->nifExists($nif)) throw new InvalidArgumentException("nif $nif is already registered.");
            $seen['nif'][$nif] = true;
        }
        $phone = $r['phone'] !== '' ? $r['phone'] : null;
        if ($phone !== null && !preg_match('/^\+?[0-9 ]{9,20}$/D', $phone)) {
            throw new InvalidArgumentException('phone is not valid.');
        }
        $password = $r['password'] !== '' ? $r['password'] : self::DEFAULT_PASSWORD;
        if (strlen($password) < 8) throw new InvalidArgumentException('password must have at least 8 characters.');
        $seen['email'][$email] = true;

        return [
            'username'       => $this->username($email, $seen),
            'email'          => $email,
            'password_hash'  => password_hash($password, PASSWORD_DEFAULT),
            'name'           => $this->limit($r['name'], 100, 'name'),
            'phone'          => $phone,
            'nif'            => $nif,
            'role'           => $role,
            'account_status' => $accountStatus,
        ];
    }

    /** Username a partir do email; se já existir acrescenta um número. */
    private function username(string $email, array &$seen): string
    {
        $base = substr(preg_replace('/[^a-z0-9._]/', '', strtolower(strstr($email, '@', true))) ?: 'user', 0, 40);
        $name = $base;
        for ($i = 2; isset($seen['username'][$name]) || $this->dal->usernameExists($name); $i++) {
            $name = $base . $i;
        }
        $seen['username'][$name] = true;
        return $name;
    }

    private function readCsv(?array $file, string $entity): array
    {
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException('Choose a CSV file.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('The file could not be uploaded.');
        }
        if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv') {
            throw new InvalidArgumentException('Use a .csv file.');
        }
        $size = filesize($file['tmp_name']);
        if (!$size || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('Use a non-empty CSV file up to 2 MB.');
        }

        $handle = fopen($file['tmp_name'], 'r');
        $first = fgets($handle);
        if ($first === false) throw new InvalidArgumentException('The file is empty.');
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);   // BOM do Excel
        // O Excel em português grava com ';'; aceita também ','
        $delimiter = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        $header = array_map(fn($h) => strtolower(trim($h)), str_getcsv($first, $delimiter));

        $allowed = self::IMPORT_COLUMNS[$entity];
        $unknown = array_diff(array_filter($header, fn($h) => $h !== ''), $allowed);
        if ($unknown) {
            fclose($handle);
            throw new InvalidArgumentException('Unknown column(s): ' . implode(', ', $unknown) . '. Expected: ' . implode(', ', $allowed) . '.');
        }
        $missing = array_diff(self::REQUIRED[$entity], $header);
        if ($missing) {
            fclose($handle);
            throw new InvalidArgumentException('Missing required column(s): ' . implode(', ', $missing) . '.');
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($handle, 0, $delimiter)) !== false) {
            $line++;
            if ($values === [null] || implode('', array_map('trim', $values)) === '') continue;   // linha vazia
            $row = array_fill_keys($allowed, '');
            foreach ($header as $i => $column) {
                if ($column !== '') $row[$column] = trim((string) ($values[$i] ?? ''));
            }
            foreach (self::REQUIRED[$entity] as $column) {
                if ($row[$column] === '') {
                    fclose($handle);
                    throw new InvalidArgumentException("Line $line: $column is required.");
                }
            }
            $rows[$line] = $row;
            if (count($rows) > self::MAX_ROWS) {
                fclose($handle);
                throw new InvalidArgumentException('A file can have at most ' . self::MAX_ROWS . ' rows.');
            }
        }
        fclose($handle);

        if (!$rows) throw new InvalidArgumentException('The file has no data rows.');
        return $rows;
    }

    private function toCsv(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");   // BOM: o Excel reconhece os acentos
        fputcsv($out, $header, ';');
        foreach ($rows as $row) {
            fputcsv($out, array_map([$this, 'safeCell'], array_values($row)), ';');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /** Evita que o Excel execute fórmulas vindas dos dados (CSV injection). */
    private function safeCell($value): string
    {
        $value = (string) ($value ?? '');
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) && !is_numeric($value)) {
            return "'" . $value;
        }
        return $value;
    }

    private function emptyExportHeader(string $entity): array
    {
        return match ($entity) {
            'users'    => ['user_id', 'username', 'email', 'name', 'phone', 'nif', 'role', 'account_status'],
            'vehicles' => ['vehicle_id', 'license_plate', 'type_name', 'brand', 'model'],
            'orders'   => ['order_id', 'client_email', 'pickup_address', 'dropoff_address', 'price', 'order_status'],
            'staff'    => ['staff_id', 'email', 'name', 'approval_status'],
        };
    }

    private function checkEntity(string $entity): void
    {
        if (!in_array($entity, self::ENTITIES, true)) {
            throw new InvalidArgumentException('Choose users, vehicles, orders or staff.');
        }
    }

    private function number(string $value, string $field, float $min, float $max): float
    {
        $number = filter_var(str_replace(',', '.', $value), FILTER_VALIDATE_FLOAT);
        if ($number === false || $number < $min || $number > $max) {
            throw new InvalidArgumentException("$field must be a number between $min and $max.");
        }
        return $number;
    }

    private function date(string $value, string $field): ?string
    {
        if ($value === '') return null;
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("$field must use the format YYYY-MM-DD.");
        }
        return $value;
    }

    private function postalCode(string $value): ?string
    {
        if ($value === '') return null;
        if (!preg_match('/^[0-9]{4}-[0-9]{3}$/D', $value)) {
            throw new InvalidArgumentException('postal_code must use the format 0000-000.');
        }
        return $value;
    }

    private function iban(string $value): ?string
    {
        $value = strtoupper(str_replace(' ', '', $value));
        if ($value === '') return null;
        if (!preg_match('/^[A-Z]{2}[0-9A-Z]{13,32}$/D', $value)) {
            throw new InvalidArgumentException('iban is not valid.');
        }
        return $value;
    }

    private function limit(string $value, int $max, string $field): string
    {
        if ($value === '' || mb_strlen($value) > $max) {
            throw new InvalidArgumentException("$field is required (up to $max characters).");
        }
        return $value;
    }

    private function optional(string $value, int $max, string $field): ?string
    {
        if ($value === '') return null;
        if (mb_strlen($value) > $max) throw new InvalidArgumentException("$field can have at most $max characters.");
        return $value;
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
    }
}
