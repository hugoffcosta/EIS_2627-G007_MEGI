<?php
/**
 * Camada de Lógica de Negócio (BLL) - registo de estafetas e empresas.
 *
 * Os dois registos chegam como formulário "multipart" (FormData), porque trazem ficheiros.
 * Ficam com approval_status = 'pending' até o staff aprovar, e por isso NÃO ficam autenticados.
 *
 * Exceções usadas (a API converte-as no código HTTP certo):
 *   InvalidArgumentException -> dados inválidos (400)
 *   DomainException          -> conflito, ex.: email já registado (409)
 */

require_once __DIR__ . '/../dal/Database.php';
require_once __DIR__ . '/../dal/UserDAL.php';
require_once __DIR__ . '/../dal/CompanyDAL.php';
require_once __DIR__ . '/../dal/VehicleDAL.php';
require_once __DIR__ . '/FileStorage.php';
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/AddressService.php';

class RegistrationService
{
    private UserDAL $users;
    private CompanyDAL $companies;
    private VehicleDAL $vehicles;
    private FileStorage $files;

    /** Combustível do formulário -> valor na BD */
    private const FUEL_MAP = ['diesel' => 'diesel', 'petrol' => 'gasoline', 'gas' => 'gas', 'electric' => 'electric', 'hybrid' => 'hybrid'];

    public function __construct()
    {
        $this->users     = new UserDAL();
        $this->companies = new CompanyDAL();
        $this->vehicles  = new VehicleDAL();
        $this->files     = new FileStorage();
    }

    // ------------------------------------------------------------------
    // ESTAFETA
    // ------------------------------------------------------------------

    /**
     * Regista um estafeta, os seus veículos (opcionais) e os documentos.
     * $post = $_POST, $files = $_FILES
     */
    public function registerCourier(array $post, array $files): array
    {
        // 1. Dados pessoais
        $name     = trim($post['full_name'] ?? '');
        $email    = strtolower(trim($post['email'] ?? ''));
        $phone    = trim($post['phone'] ?? '');
        $nif      = trim($post['nif'] ?? '');
        $address  = trim($post['address'] ?? '');
        $district = trim($post['city'] ?? '');
        $postal   = trim($post['postal_code'] ?? '');
        $iban     = strtoupper(trim($post['iban'] ?? ''));
        $password = $post['password'] ?? '';
        $confirm  = $post['password_confirmation'] ?? '';
        $affiliated  = ($post['company_affiliation'] ?? 'no') === 'yes';
        $companyCode = strtoupper(trim($post['company_id'] ?? ''));

        if (mb_strlen($name) < 3 || preg_match('/[^\p{L}\p{M} ]/u', $name)) {
            throw new InvalidArgumentException('Full name must have at least 3 characters and contain only letters and spaces.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        $this->validatePassword($password, $confirm);
        if (!preg_match('/^[0-9]{9}$/', $phone)) {
            throw new InvalidArgumentException('Phone number must have 9 digits.');
        }
        if (!preg_match('/^[0-9]{9}$/', $nif)) {
            throw new InvalidArgumentException('NIF must have 9 digits.');
        }
        if ($address === '') {
            throw new InvalidArgumentException('Address is required.');
        }
        if (!preg_match('/^[0-9]{4}-[0-9]{3}$/', $postal)) {
            throw new InvalidArgumentException('Postal code must use the format 0000-000.');
        }
        if (!preg_match('/^[A-Z]{2}[0-9]+$/', $iban) || strlen($iban) > 34) {
            throw new InvalidArgumentException('IBAN must start with two uppercase letters followed by numbers, without spaces.');
        }

        // 2. Regras de negócio: email e NIF únicos; empresa tem de existir
        if ($this->users->emailExists($email)) {
            throw new DomainException('There is already an account with this email.');
        }
        if ($this->users->nifExists($nif)) {
            throw new DomainException('There is already an account with this NIF.');
        }
        $companyId = null;
        if ($affiliated) {
            if ($companyCode === '') {
                throw new InvalidArgumentException('Enter the Company ID of the company you work for.');
            }
            $company = $this->companies->findByCode($companyCode);
            if ($company === null || $company['approval_status'] !== 'approved' || $company['closed_at'] !== null || $company['account_status']!=='active' || $company['blocked_at']!==null) {
                throw new InvalidArgumentException('There is no company with this Company ID. Check the ID with your company.');
            }
            $companyId = (int) $company['company_id'];
        }

        // Coordinates are resolved on the server, never trusted from browser fields.
        $baseLocation=(new AddressService())->resolve($address,$postal,$district);

        // 3. Veículos (opcionais) - valida todos antes de gravar
        $vehicles = $this->readVehicles($post, $files);

        try {
            // 4. Guardar os documentos do estafeta
            $docs = [
                'profile_photo'           => $this->files->readForDatabase($files['profile_photo'] ?? null, 'Profile photo', true),
                'iban_proof_doc'          => $this->files->readForDatabase($files['iban_proof'] ?? null, 'IBAN proof'),
                'identity_doc'            => $this->files->readForDatabase($files['identity_document'] ?? null, 'Identification document'),
                'driving_license_doc'     => $this->files->readForDatabase($files['driving_license'] ?? null, 'Driving licence'),
                'criminal_record_doc'     => $this->files->readForDatabase($files['criminal_record_document'] ?? null, 'Criminal record certificate'),
                'company_certificate_doc' => $affiliated
                    ? $this->files->readForDatabase($files['company_certificate'] ?? null, 'Company affiliation certificate')
                    : null,
            ];
            $vehicles = $this->saveVehicleDocuments($vehicles);

            // 5. Gravar tudo numa transação: ou fica tudo gravado, ou nada
            Database::beginTransaction();

            if($companyId!==null){
                $guard=Database::getConnection()->prepare('SELECT account_status,blocked_at,closed_at FROM company WHERE company_id=? FOR UPDATE');$guard->execute([$companyId]);$parent=$guard->fetch();
                if(!$parent||$parent['account_status']!=='active'||$parent['blocked_at']!==null||$parent['closed_at']!==null)throw new DomainException('This company is blocked or inactive.');
            }
            $userId = $this->users->createUser([
                'username'      => $this->generateUsername($email),
                'email'         => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'name'          => $name,
                'phone'         => $phone,
                'nif'           => $nif,
                'role'          => 'courier',
            ]);

            $courierId = $this->users->createCourierProfile(array_merge([
                'user_id'     => $userId,
                'company_id'  => $companyId,
                // courier_profile não tem distrito: fica junto à morada
                'address'     => $district !== '' ? "$address, $district" : $address,
                'postal_code' => $postal,
                'base_lat' => $baseLocation['base_lat'],
                'base_long' => $baseLocation['base_long'],
                'iban'        => $iban,
            ], $docs));

            foreach ($vehicles as $vehicle) {
                $vehicle['company_id'] = null;   // veículo do próprio estafeta
                $vehicleId = $this->vehicles->create($vehicle);
                $this->vehicles->linkToCourier($courierId, $vehicleId);
            }

            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return ['courier_id' => $courierId, 'vehicles' => count($vehicles)];
    }

    // ------------------------------------------------------------------
    // EMPRESA
    // ------------------------------------------------------------------

    /** Regista uma empresa e a sua frota (opcional). Devolve o company_code gerado. */
    public function registerCompany(array $post, array $files): array
    {
        $name     = trim($post['company_name'] ?? '');
        $nif      = trim($post['company_nif'] ?? '');
        $email    = strtolower(trim($post['email'] ?? ''));
        $address  = trim($post['registered_office_address'] ?? '');
        $password = $post['password'] ?? '';
        $confirm  = $post['password_confirmation'] ?? '';

        if (mb_strlen($name) < 2) {
            throw new InvalidArgumentException('Company name is required.');
        }
        if (!preg_match('/^[0-9]{9}$/', $nif)) {
            throw new InvalidArgumentException('The company tax number must have 9 digits.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        if ($address === '') {
            throw new InvalidArgumentException('Registered office address is required.');
        }
        $this->validatePassword($password, $confirm);

        if ($this->companies->emailExists($email)) {
            throw new DomainException('There is already a company with this email.');
        }
        if ($this->companies->nifExists($nif)) {
            throw new DomainException('There is already a company with this tax number.');
        }

        $vehicles = $this->readVehicles($post, $files);

        try {
            $vehicles = $this->saveVehicleDocuments($vehicles);

            Database::beginTransaction();

            $code = $this->generateCompanyCode();
            $companyId = $this->companies->create([
                'company_code'  => $code,
                'company_name'  => $name,
                'email'         => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'nif_company'   => $nif,
                'address'       => $address,
            ]);

            foreach ($vehicles as $vehicle) {
                $vehicle['company_id'] = $companyId;   // frota da empresa
                $this->vehicles->create($vehicle);
            }

            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return ['company_id' => $companyId, 'company_code' => $code, 'vehicles' => count($vehicles)];
    }

    // ------------------------------------------------------------------
    // AUXILIARES
    // ------------------------------------------------------------------

    /** Adds vehicles for the authenticated courier; staff must approve each vehicle. */
    public function registerCourierVehicles(array $post, array $files): array
    {
        $session = AuthService::requireRole('courier');
        $courier = $this->users->findCourierAccount((int) $session['user_id']);
        if (!$courier || $courier['approval_status'] !== 'approved') {
            throw new DomainException('Only approved couriers can register vehicles.');
        }
        $vehicles = $this->readVehicles($post, $files);
        if (!$vehicles) throw new InvalidArgumentException('Add at least one vehicle.');
        if (count($vehicles) > 20) throw new InvalidArgumentException('Submit no more than 20 vehicles at a time.');
        $ids = [];
        try {
            $vehicles = $this->saveVehicleDocuments($vehicles);
            Database::beginTransaction();
            $guard=Database::getConnection()->prepare('SELECT removed_at FROM courier_profile WHERE courier_id=? FOR UPDATE');$guard->execute([(int)$courier['courier_id']]);$profile=$guard->fetch();
            $guard=Database::getConnection()->prepare('SELECT closed_at,account_status FROM user WHERE user_id=? FOR UPDATE');$guard->execute([(int)$session['user_id']]);$account=$guard->fetch();
            if(!$profile||$profile['removed_at']!==null||!$account||$account['closed_at']!==null||$account['account_status']!=='active')throw new DomainException('This account is closed or inactive.');

            foreach ($vehicles as $vehicle) {
                // This form registers the courier's own vehicles, even when company-affiliated.
                $vehicle['company_id'] = null;
                $id = $this->vehicles->create($vehicle);
                $this->vehicles->linkToCourier((int) $courier['courier_id'], $id);
                $ids[] = $id;
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }
        return ['vehicle_ids' => $ids, 'vehicles' => count($ids), 'status' => 'pending'];
    }

    /** New fleet vehicles use the existing document validation and atomic SQL upload. */
    public function registerCompanyVehicles(array $post,array $files):array
    {
        $session=AuthService::requireRole('company');
        $vehicles=$this->readVehicles($post,$files);
        if(!$vehicles||count($vehicles)>20)throw new InvalidArgumentException('Submit between 1 and 20 vehicles.');
        $vehicles=$this->saveVehicleDocuments($vehicles);$ids=[];
        Database::beginTransaction();
        try{
            $q=Database::getConnection()->prepare('SELECT approval_status,closed_at,account_status,blocked_at FROM company WHERE company_id=? FOR UPDATE');
            $q->execute([(int)$session['company_id']]);$company=$q->fetch();
            if(!$company||$company['approval_status']!=='approved'||$company['closed_at']!==null||$company['account_status']!=='active'||$company['blocked_at']!==null)throw new DomainException('Only approved, active companies can register fleet vehicles.');
            foreach($vehicles as $vehicle){$vehicle['company_id']=(int)$session['company_id'];$ids[]=$this->vehicles->create($vehicle);}
            Database::commit();
        }catch(Throwable $e){Database::rollBack();throw $e;}
        return ['vehicle_ids'=>$ids,'vehicles'=>count($ids),'status'=>'pending'];
    }

    /** Only the owning company or independent courier may edit a rejected vehicle. */
    private function rejectedVehicle(int $id, bool $lock = false): array
    {
        AuthService::startSession();$role=$_SESSION['role']??'';
        if(!in_array($role,['company','courier'],true))throw new RuntimeException('Access denied.',403);
        $session=AuthService::requireRole($role);$db=Database::getConnection();
        if($role==='company'){
            $q=$db->prepare('SELECT company_id FROM company WHERE company_id=? AND approval_status=\'approved\' AND account_status=\'active\' AND closed_at IS NULL AND blocked_at IS NULL'.($lock?' FOR UPDATE':''));$q->execute([$session['company_id']]);
        }else{
            $q=$db->prepare('SELECT courier_id FROM courier_profile WHERE courier_id=? AND company_id IS NULL AND approval_status=\'approved\' AND removed_at IS NULL AND blocked_at IS NULL'.($lock?' FOR UPDATE':''));$q->execute([$session['courier_id']]);
        }
        if(!$q->fetch())throw new RuntimeException('Only active vehicle owners can resubmit vehicles.',403);
        $q=$db->prepare('SELECT * FROM vehicle WHERE vehicle_id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);$v=$q->fetch();
        $owned=$v&&$role==='company'&&$v['company_id']!==null&&(int)$v['company_id']===(int)$session['company_id'];
        if($v&&$role==='courier'&&$v['company_id']===null){
            $q=$db->prepare('SELECT courier_id FROM courier_vehicle WHERE vehicle_id=? AND is_active=1');$q->execute([$id]);$owners=$q->fetchAll(PDO::FETCH_COLUMN);
            $owned=count($owners)===1&&(int)$owners[0]===(int)$session['courier_id'];
        }
        if(!$owned)throw new RuntimeException('This vehicle does not belong to your account.',403);
        if($v['approval_status']!=='rejected'||$v['deleted_at']!==null||$v['blocked_at']!==null||$v['operational_status']==='blocked')throw new DomainException('Only rejected vehicles can be resubmitted.');
        return $v;
    }

    public function vehicleForResubmission(int $id): array
    {
        $vehicle=$this->rejectedVehicle($id);
        $q=Database::getConnection()->prepare('SELECT document_id,document_kind,file_name,mime_type,file_size FROM vehicle_document WHERE vehicle_id=? ORDER BY document_id');$q->execute([$id]);
        return ['vehicle'=>$vehicle,'documents'=>$q->fetchAll()];
    }

    public function resubmitVehicle(array $post,array $files): array
    {
        $id=filter_var($post['vehicle_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$id)throw new InvalidArgumentException('Invalid vehicle.');
        $this->rejectedVehicle($id);
        $read=$this->readVehicles($post,$files,$id);
        if(count($read)!==1)throw new InvalidArgumentException('Resubmit one vehicle at a time.');
        $v=$this->saveVehicleDocuments($read)[0];
        $remove=json_decode($post['remove_document_ids']??'[]',true);
        if(!is_array($remove)||count($remove)>100)throw new InvalidArgumentException('Invalid document selection.');
        foreach($remove as $doc)if(!is_int($doc)||$doc<1)throw new InvalidArgumentException('Invalid document ID.');
        $db=Database::getConnection();$db->beginTransaction();
        try{
            $this->rejectedVehicle($id,true);
            $q=$db->prepare("SELECT 1 FROM route_order ro JOIN route r ON r.route_id=ro.route_id JOIN route_vehicle rv ON rv.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id WHERE rv.vehicle_id=? AND r.route_status IN ('initiated','in_progress') AND o.order_status IN ('assigned','in_transit','failed','rto') LIMIT 1");$q->execute([$id]);
            if($q->fetch())throw new DomainException('A vehicle in service cannot be resubmitted.');
            $q=$db->prepare('SELECT document_id,document_kind FROM vehicle_document WHERE vehicle_id=? FOR UPDATE');$q->execute([$id]);$docs=$q->fetchAll();
            $ids=array_map('intval',array_column($docs,'document_id'));
            if(array_diff($remove,$ids))throw new InvalidArgumentException('A selected document does not belong to this vehicle.');
            foreach($remove as $doc){$q=$db->prepare('DELETE FROM vehicle_document WHERE vehicle_id=? AND document_id=?');$q->execute([$id,$doc]);}
            $dal=new VehicleDocumentDAL();
            foreach(['registration_doc'=>'registration','inspection_doc'=>'inspection','insurance_doc'=>'insurance'] as $field=>$kind)if(is_array($v[$field]))$dal->store($id,$kind,$v[$field]);
            $q=$db->prepare('SELECT document_id,document_kind FROM vehicle_document WHERE vehicle_id=? ORDER BY document_id');$q->execute([$id]);$refs=[];
            foreach($q->fetchAll() as $doc)$refs[$doc['document_kind']]='backend/api/vehicle_document.php?id='.$doc['document_id'];
            foreach(['registration','inspection','insurance'] as $kind)if(!isset($refs[$kind]))throw new InvalidArgumentException('Keep or upload the required '.$kind.' certificate.');
            $q=$db->prepare("UPDATE vehicle SET type_name=?,license_plate=?,brand=?,model=?,color=?,year=?,fuel_type=?,max_weight_kg=?,max_vol_m3=?,registration_doc=?,inspection_expiry_doc=?,insurance_expiry_doc=?,approval_status='pending',operational_status='inactive',rejected_at=NULL,rejection_reason=NULL,approved_at=NULL,staff_id=NULL,insurance_expiry_date=NULL,inspection_expiry_date=NULL WHERE vehicle_id=?");
            $q->execute([$v['type_name'],$v['license_plate'],$v['brand'],$v['model'],$v['color'],$v['year'],$v['fuel_type'],$v['max_weight_kg'],$v['max_vol_m3'],$refs['registration'],$refs['inspection'],$refs['insurance'],$id]);
            $db->commit();return ['vehicle_id'=>$id,'status'=>'pending'];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    public function applyStaff(array $post,array $files): array
    {
        $values=[];
        foreach(['name'=>100,'email'=>100,'phone'=>20,'address'=>255,'nif'=>9,'department'=>120,'experience'=>5000,'notes'=>2000] as $key=>$max){
            $value=$post[$key]??'';if(!is_string($value)||mb_strlen($value)>$max)throw new InvalidArgumentException('Invalid '.$key.'.');$values[$key]=trim($value);
        }
        if($values['name']===''||!filter_var($values['email'],FILTER_VALIDATE_EMAIL)||!preg_match('/^\+?[0-9 ()-]{9,20}$/D',$values['phone']))throw new InvalidArgumentException('Enter your name, a valid email and phone number.');
        if($values['nif']!==''&&!preg_match('/^[0-9]{9}$/D',$values['nif']))throw new InvalidArgumentException('NIF must contain nine digits.');
        // Pending accounts cannot log in; the administrator activates these initial credentials.
        $password=bin2hex(random_bytes(32));
        if($this->users->findByEmail($values['email']))throw new DomainException('This email is already registered.');
        $file=$files['cv']??null;
        if(!$file||($file['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('Upload your CV.');
        $size=filesize($file['tmp_name']);$extension=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $types=['pdf'=>['application/pdf'],'doc'=>['application/msword','application/CDFV2','application/x-ole-storage'],'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip']];
        if(!$size||$size>5*1024*1024||!isset($types[$extension])||!in_array($mime,$types[$extension],true))throw new InvalidArgumentException('Upload a valid PDF, DOC or DOCX CV up to 5 MB.');
        if($extension==='docx'){
            try {
                // Phar reads the ZIP directory without extracting files to disk.
                $archive=new PharData($file['tmp_name'],0,null,Phar::ZIP);
                $valid=isset($archive['[Content_Types].xml'])&&isset($archive['word/document.xml']);
                unset($archive);
            } catch(Throwable $e) { $valid=false; }
            if(!$valid)throw new InvalidArgumentException('Invalid DOCX file.');
        }
        $mime=['pdf'=>'application/pdf','doc'=>'application/msword','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document'][$extension];
        $content=file_get_contents($file['tmp_name']);if($content===false)throw new RuntimeException('Could not read the CV.');
        $db=Database::getConnection();$db->beginTransaction();
        try{
            $uid=$this->users->createUser(['username'=>$this->generateUsername($values['email']),'email'=>$values['email'],'password_hash'=>password_hash($password,PASSWORD_DEFAULT),'name'=>$values['name'],'phone'=>$values['phone'],'nif'=>$values['nif']?:null,'role'=>'staff']);
            $q=$db->prepare("UPDATE user SET account_status='pending' WHERE user_id=?");$q->execute([$uid]);
            $q=$db->prepare("INSERT INTO staff_profile(user_id,address,department,experience,notes,personal_email,application_source,approval_status) VALUES (?,?,?,?,?,?,'join_our_team','pending')");$q->execute([$uid,$values['address']?:null,$values['department']?:null,$values['experience']?:null,$values['notes']?:null,$values['email']]);$sid=(int)$db->lastInsertId();
            $q=$db->prepare('INSERT INTO staff_document(staff_id,file_name,mime_type,file_size,sha256,content) VALUES (?,?,?,?,?,?)');$q->execute([$sid,basename(str_replace('\\','/',$file['name'])),$mime,$size,hash('sha256',$content),$content]);
            $db->commit();return ['staff_id'=>$sid,'status'=>'pending'];
        }catch(PDOException $e){if($db->inTransaction())$db->rollBack();if($e->getCode()==='23000')throw new DomainException('This email or NIF is already registered.');throw $e;}
        catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    public function activeStaff(): array
    {
        require_once __DIR__.'/StaffManagementService.php';
        return (new StaffManagementService())->list();
    }

    /** Password: 8+ caracteres, uma maiúscula e um número (igual ao formulário). */
    private function validatePassword(string $password, string $confirm): void
    {
        if (strlen($password) < 8 || !preg_match('/\p{Lu}/u', $password) || !preg_match('/[0-9]/', $password)) {
            throw new InvalidArgumentException('Password must have at least 8 characters, one uppercase letter and one number.');
        }
        if ($password !== $confirm) {
            throw new InvalidArgumentException('The passwords do not match.');
        }
    }

    /**
     * Lê os veículos do formulário (vehicles[0][brand], vehicles[1][brand], ...).
     * Cartões vazios são ignorados. Devolve só os dados já validados.
     */
    private function readVehicles(array $post, array $files, int $exceptId = 0): array
    {
        $result = [];
        $plates = [];

        foreach ($post['vehicles'] ?? [] as $index => $v) {
            $v = array_map(fn($value) => is_string($value) ? trim($value) : $value, (array) $v);

            // Cartão vazio (o estafeta/empresa não quis registar veículo)
            $textFields = ['vehicle_type', 'brand', 'model', 'vehicle_color', 'vehicle_year', 'license_plate', 'fuel_type', 'max_weight', 'max_volume'];
            $hasData = false;
            foreach ($textFields as $field) {
                if (($v[$field] ?? '') !== '') { $hasData = true; break; }
            }
            if (!$hasData) {
                continue;
            }

            $n      = count($result) + 1;
            $type   = $v['vehicle_type'] ?? '';
            $plate  = strtoupper($v['license_plate'] ?? '');
            $fuel   = $v['fuel_type'] ?? '';
            $year   = $v['vehicle_year'] ?? '';
            $weight = str_replace(',', '.', $v['max_weight'] ?? '');
            $volume = str_replace(',', '.', $v['max_volume'] ?? '');

            if ($type === '' || !$this->vehicles->typeExists($type)) {
                throw new InvalidArgumentException("Vehicle $n: select a vehicle type.");
            }
            if (!preg_match('/^(?:[A-Z]{2}|[0-9]{2})-(?:[A-Z]{2}|[0-9]{2})-(?:[A-Z]{2}|[0-9]{2})$/', $plate)) {
                throw new InvalidArgumentException("Vehicle $n: use the licence plate format XX-XX-XX (e.g. AA-12-BB).");
            }
            if (in_array($plate, $plates, true)) {
                throw new InvalidArgumentException("Vehicle $n: this licence plate is repeated in the request.");
            }
            if ($this->vehicles->plateExists($plate, $exceptId)) {
                throw new DomainException("Vehicle $n: there is already a vehicle with the licence plate $plate.");
            }
            if (($v['brand'] ?? '') === '' || ($v['model'] ?? '') === '') {
                throw new InvalidArgumentException("Vehicle $n: brand and model are required.");
            }
            if (!preg_match('/^\d{4}$/', $year) || (int) $year < 2000 || (int) $year > 2026) {
                throw new InvalidArgumentException("Vehicle $n: enter a year between 2000 and 2026.");
            }
            if (!isset(self::FUEL_MAP[$fuel])) {
                throw new InvalidArgumentException("Vehicle $n: select a fuel type.");
            }
            if (!is_numeric($weight) || (float) $weight <= 0 || !is_numeric($volume) || (float) $volume <= 0) {
                throw new InvalidArgumentException("Vehicle $n: maximum weight and volume must be greater than zero.");
            }

            $plates[] = $plate;
            $result[] = [
                'type_name'     => $type,
                'license_plate' => $plate,
                'brand'         => $v['brand'],
                'model'         => $v['model'],
                'color'         => ($v['vehicle_color'] ?? '') !== '' ? $v['vehicle_color'] : null,
                'year'          => (int) $year,
                'fuel_type'     => self::FUEL_MAP[$fuel],
                'max_weight_kg' => (float) $weight,
                'max_vol_m3'    => (float) $volume,
                // ficheiros deste veículo (guardados mais tarde, em saveVehicleDocuments)
                'files' => [
                    'registration_doc' => $this->vehicleFile($files, $index, 'vehicle_registration_document'),
                    'inspection_doc'   => $this->vehicleFile($files, $index, 'vehicle_inspection_document'),
                    'insurance_doc'    => $this->vehicleFile($files, $index, 'vehicle_insurance_document'),
                ],
            ];
        }

        return $result;
    }

    /** Reads vehicle documents for transactional SQL storage in VehicleDAL::create(). */
    private function saveVehicleDocuments(array $vehicles): array
    {
        foreach ($vehicles as $i => $vehicle) {
            $n = $i + 1;
            $vehicles[$i]['registration_doc'] = $this->files->readForDatabase($vehicle['files']['registration_doc'], "Vehicle $n registration certificate");
            $vehicles[$i]['inspection_doc']   = $this->files->readForDatabase($vehicle['files']['inspection_doc'], "Vehicle $n inspection certificate");
            $vehicles[$i]['insurance_doc']    = $this->files->readForDatabase($vehicle['files']['insurance_doc'], "Vehicle $n insurance certificate");
            unset($vehicles[$i]['files']);
        }
        return $vehicles;
    }

    /**
     * Vai buscar um ficheiro de um veículo a $_FILES.
     * Com nomes como vehicles[0][vehicle_insurance_document], o PHP organiza $_FILES assim:
     *   $_FILES['vehicles']['name'][0]['vehicle_insurance_document']
     *   $_FILES['vehicles']['tmp_name'][0]['vehicle_insurance_document'] ...
     */
    private function vehicleFile(array $files, $index, string $field): ?array
    {
        if (!isset($files['vehicles']['error'][$index][$field])) {
            return null;
        }
        $file = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
            $file[$key] = $files['vehicles'][$key][$index][$field];
        }
        return $file;
    }

    /** Username a partir do email; se já existir acrescenta um número. */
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

    /** Código único da empresa, ex.: COMP-2026-AB12CD34 */
    private function generateCompanyCode(): string
    {
        do {
            $code = 'COMP-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
        } while ($this->companies->codeExists($code));

        return $code;
    }

    // ------------------------------------------------------------------
    // APROVAÇÕES PELO STAFF
    //   - só o staff (autenticado) pode ver e decidir pedidos
    //   - um veículo só é aprovado com as datas de validade do seguro e da
    //     inspeção preenchidas e não expiradas
    //   - ao aprovar uma empresa/estafeta, os veículos com datas válidas são
    //     aprovados juntamente; os outros ficam pendentes
    //   - ao rejeitar uma empresa/estafeta, os veículos pendentes também são rejeitados
    //   - quem é aprovado/rejeitado recebe uma notificação
    // ------------------------------------------------------------------

    /** Todos os pedidos pendentes, com os alertas de seguro/inspeção já calculados. */
    public function listPendingApprovals(): array
    {
        AuthService::requireRole('staff');

        $companies = $this->companies->findPending();
        foreach ($companies as &$company) {
            $company['vehicles'] = $this->withDateAlerts($this->vehicles->findPendingOfCompany((int) $company['company_id']));
        }
        unset($company);

        $couriers = $this->users->findPendingCouriers();
        foreach ($couriers as &$courier) {
            $courier['vehicles'] = $this->withDateAlerts($this->vehicles->findPendingOfCourier((int) $courier['courier_id']));
        }
        unset($courier);

        return [
            'companies' => $companies,
            'couriers'  => $couriers,
            'vehicles'  => $this->withDateAlerts($this->vehicles->findPendingOfApprovedOwners()),
        ];
    }

    /**
     * Aprova ou rejeita um pedido.
     * $type: 'company', 'courier' ou 'vehicle' | $decision: 'approve' ou 'reject'
     * $vehicleDates: [vehicle_id => ['insurance' => 'AAAA-MM-DD', 'inspection' => 'AAAA-MM-DD']]
     */
    public function decideApproval(string $type, int $id, string $decision, array $vehicleDates = [], string $reason = ''): array
    {
        $session = AuthService::requireRole('staff');
        $staffId = (int) $session['staff_id'];

        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid decision.');
        }
        $status = $decision === 'approve' ? 'approved' : 'rejected';
        $reason = trim($reason);
        $reasonText = $reason !== '' ? " Reason: $reason" : '';

        Database::beginTransaction();
        try {
            if ($type === 'company') {
                $vehicles = $this->vehicles->findPendingOfCompany($id);
                if (!$this->companies->setApprovalStatus($id, $status, $staffId)) {
                    throw new DomainException('This request was already handled or no longer exists.');
                }
                $result = $this->decideOwnerVehicles($vehicles, $status, $vehicleDates, $staffId);
                $this->users->createNotification(null, $id, 'approval', $status === 'approved'
                    ? 'Your company registration was approved. You can now log in.'
                    : 'Your company registration was not approved.' . $reasonText);

            } elseif ($type === 'courier') {
                $vehicles = $this->vehicles->findPendingOfCourier($id);
                if (!$this->users->setCourierApprovalStatus($id, $status, $staffId)) {
                    throw new DomainException('This request was already handled or no longer exists.');
                }
                $result = $this->decideOwnerVehicles($vehicles, $status, $vehicleDates, $staffId);
                $this->users->createNotification($this->users->findCourierUserId($id), null, 'approval', $status === 'approved'
                    ? 'Your courier registration was approved. You can now log in.'
                    : 'Your courier registration was not approved.' . $reasonText);

            } elseif ($type === 'vehicle') {
                $owner = $this->vehicles->findOwner($id);
                if ($owner === null) {
                    throw new DomainException('This vehicle no longer exists.');
                }
                $insurance = $inspection = null;
                if ($status === 'approved') {
                    // Usa as datas escritas pelo staff ou, se não vierem, as que já estão na BD
                    $dates = $this->resolveVehicleDates($owner, $vehicleDates[$id] ?? []);
                    if ($dates['error'] !== null) {
                        throw new InvalidArgumentException("Vehicle {$owner['license_plate']}: {$dates['error']}.");
                    }
                    $insurance  = $dates['insurance'];
                    $inspection = $dates['inspection'];
                }
                if (!$this->vehicles->setApprovalStatus($id, $status, $staffId, $insurance, $inspection)) {
                    throw new DomainException('This request was already handled or no longer exists.');
                }
                $this->users->createNotification(
                    $owner['company_id'] === null ? (int) $owner['user_id'] : null,
                    $owner['company_id'] !== null ? (int) $owner['company_id'] : null,
                    'vehicle',
                    $status === 'approved'
                        ? "Your vehicle {$owner['license_plate']} was approved."
                        : "Your vehicle {$owner['license_plate']} was not approved." . $reasonText
                );
                $result = [];

            } else {
                throw new InvalidArgumentException('Invalid request type.');
            }

            Database::commit();
            return ['status' => $status] + $result;
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Veículos que vêm com uma empresa/estafeta:
     * rejeitar o dono rejeita todos; aprovar aprova os que têm datas válidas.
     */
    private function decideOwnerVehicles(array $vehicles, string $status, array $vehicleDates, int $staffId): array
    {
        $approved = [];
        $pending  = [];
        foreach ($vehicles as $vehicle) {
            $id = (int) $vehicle['vehicle_id'];
            if ($status === 'rejected') {
                $this->vehicles->setApprovalStatus($id, 'rejected', $staffId);
                continue;
            }
            $dates = $this->resolveVehicleDates($vehicle, $vehicleDates[$id] ?? []);
            if ($dates['error'] === null) {
                $this->vehicles->setApprovalStatus($id, 'approved', $staffId, $dates['insurance'], $dates['inspection']);
                $approved[] = $vehicle['license_plate'];
            } else {
                $pending[] = $vehicle['license_plate'] . ' (' . $dates['error'] . ')';
            }
        }
        return ['vehicles_approved' => $approved, 'vehicles_still_pending' => $pending];
    }

    /** Escolhe as datas (enviadas ou já guardadas) e verifica se existem e não expiraram. */
    private function resolveVehicleDates(array $vehicle, array $sent): array
    {
        $insurance  = trim($sent['insurance'] ?? '') ?: $vehicle['insurance_expiry_date'];
        $inspection = trim($sent['inspection'] ?? '') ?: $vehicle['inspection_expiry_date'];

        $error = null;
        foreach (['insurance' => $insurance, 'inspection' => $inspection] as $label => $date) {
            $parsed = $date ? DateTime::createFromFormat('Y-m-d', $date) : false;
            if (!$date) {
                $error = "$label expiry date is missing";
            } elseif ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                $error = "$label expiry date is invalid";
            } elseif ($date < date('Y-m-d')) {
                $error = "$label has expired";
            }
            if ($error !== null) {
                break;
            }
        }
        return ['insurance' => $insurance, 'inspection' => $inspection, 'error' => $error];
    }

    /** Acrescenta a cada veículo o estado do seguro e da inspeção: ok, expired ou missing. */
    private function withDateAlerts(array $vehicles): array
    {
        $today = date('Y-m-d');
        foreach ($vehicles as &$v) {
            $docs=Database::getConnection()->prepare('SELECT document_id,document_kind,file_name,mime_type,file_size FROM vehicle_document WHERE vehicle_id=? ORDER BY document_id');$docs->execute([(int)$v['vehicle_id']]);$v['documents']=$docs->fetchAll();
            foreach (['insurance', 'inspection'] as $field) {
                $date = $v[$field . '_expiry_date'];
                $v[$field . '_status'] = !$date ? 'missing' : ($date < $today ? 'expired' : 'ok');
            }
        }
        unset($v);
        return $vehicles;
    }
    
    // ------------------------------------------------------------------
    // APROVAÇÃO DE STAFF (painel do admin)
    // O staff só consegue fazer login depois de o admin o aprovar.
    // ------------------------------------------------------------------

    /** Lista o staff pendente (só o admin pode ver). */
    public function listPendingStaff(): array
    {
        AuthService::requireRole('admin');
        return ['staff' => $this->users->findPendingStaff()];
    }

    /** CSPRNG-generated, readable password, disclosed only in the approval response. */
    private function staffProvisionalPassword(): string
    {
        $alphabet='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        do{$password='';for($i=0;$i<12;$i++)$password.=$alphabet[random_int(0,strlen($alphabet)-1)];}
        while(!preg_match('/[A-Z]/',$password)||!preg_match('/[a-z]/',$password)||!preg_match('/[0-9]/',$password));
        return $password;
    }

    /** Aprova ou rejeita um membro do staff e envia-lhe uma notificação. */
    public function decideStaff(int $staffId, string $decision, string $reason = ''): array
    {
        $session = AuthService::requireRole('admin');
        $adminId = (int) $session['admin_id'];

        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid decision.');
        }
        $status = $decision === 'approve' ? 'approved' : 'rejected';
        $reason = trim($reason);
        if(mb_strlen($reason)>1000)throw new InvalidArgumentException('Use no more than 1000 characters for the rejection reason.');

        Database::beginTransaction();
        try {
            $db=Database::getConnection();
            // Serialize automatic email allocation across all administrators.
            $db->query('SELECT admin_id FROM admin_profile ORDER BY admin_id LIMIT 1 FOR UPDATE')->fetchColumn();
            $q=$db->prepare("SELECT sp.user_id,sp.personal_email,u.email,u.name FROM staff_profile sp JOIN user u ON u.user_id=sp.user_id WHERE sp.staff_id=? AND sp.approval_status='pending' AND u.role='staff' FOR UPDATE");$q->execute([$staffId]);$applicant=$q->fetch();
            if(!$applicant)throw new DomainException('This request was already handled or no longer exists.');
            $personal=$applicant['personal_email']?:$applicant['email'];
            $q=$db->prepare('UPDATE staff_profile SET personal_email=? WHERE staff_id=?');$q->execute([$personal,$staffId]);
            if (!$this->users->setStaffApprovalStatus($staffId, $status, $adminId, $reason)) throw new DomainException('This request was already handled or no longer exists.');
            $credentials=[];
            if($status==='approved'){
                $local=strtolower(preg_replace('/\s+/', '', explode('@',$personal,2)[0]));
                $base=trim(preg_replace('/[^a-z0-9._+-]/','',$local),'.');$base=preg_replace('/\.+/','.',$base);if($base==='')$base='staff';
                $password=$this->staffProvisionalPassword();$hash=password_hash($password,PASSWORD_DEFAULT);
                $check=$db->prepare('SELECT user_id FROM user WHERE email=? AND user_id<>?');
                $update=$db->prepare('UPDATE user SET email=?,password_hash=?,must_change_password=0 WHERE user_id=?');
                for($suffix=1;;$suffix++){
                    $tail=$suffix===1?'':(string)$suffix;
                    $email=rtrim(substr($base,0,100-strlen('@trustport.pt')-strlen($tail)),'.').$tail.'@trustport.pt';
                    $check->execute([$email,$applicant['user_id']]);if($check->fetchColumn())continue;
                    try{$update->execute([$email,$hash,$applicant['user_id']]);break;}
                    catch(PDOException $e){if(($e->errorInfo[1]??null)!==1062)throw $e;}
                }
                $credentials=['name'=>$applicant['name'],'personal_email'=>$personal,'corporate_email'=>$email,'provisional_password'=>$password];
            }
            $this->users->createNotification((int)$applicant['user_id'], null, 'approval', $status === 'approved'
                ? 'Your staff registration was approved. Use the corporate email and provisional password supplied by the administrator. You can change your password in My Profile using your provisional password as the current password.'
                : 'Your staff registration was not approved.' . ($reason !== '' ? " Reason: $reason" : ''));
            Database::commit();
            return ['status' => $status]+$credentials;
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }
    }
