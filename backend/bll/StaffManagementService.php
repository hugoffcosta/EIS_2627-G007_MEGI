<?php
require_once __DIR__.'/AuthService.php';
require_once __DIR__.'/ProfileService.php';
require_once __DIR__.'/../dal/StaffManagementDAL.php';
class StaffManagementService
{
    public const DEPARTMENTS=['Operations and Partners','SOS Assistance and Support','Technology, Data and Sustainability','Finance, HR and Customer Support'];
    private function record(int $id,bool $lock=false): array
    {
        AuthService::requireRole('admin');$rows=(new StaffManagementDAL())->active($id,$lock);
        if(!$rows)throw new DomainException('Active staff member not found.');return $rows[0];
    }
    private function publicRecord(array $row): array
    {
        $row['photo_url']=!empty($row['has_photo'])?'backend/api/staff.php?action=photo&staff_id='.(int)$row['staff_id']:null;
        return $row;
    }
    public function list(): array
    {
        AuthService::requireRole('admin');return ['staff'=>array_map(fn($r)=>$this->publicRecord($r),(new StaffManagementDAL())->active())];
    }
    public function update(array $data): array
    {
        AuthService::requireRole('admin');$id=filter_var($data['staff_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$id)throw new InvalidArgumentException('Choose a valid staff member.');
        $user=[];$profile=[];
        foreach(['name'=>100,'email'=>100,'phone'=>20,'nif'=>9]as$key=>$max){$value=trim((string)($data[$key]??''));if($value===''||mb_strlen($value)>$max)throw new InvalidArgumentException('Enter a valid '.$key.'.');$user[$key]=$key==='email'?strtolower($value):$value;}
        if(!filter_var($user['email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid email address.');
        if(!preg_match('/^[29][0-9]{8}$/',$user['phone'])||!preg_match('/^[0-9]{9}$/',$user['nif']))throw new InvalidArgumentException('Enter a valid phone number and a 9-digit NIF.');
        foreach(['nss'=>11,'job_title'=>150,'department'=>120,'iban'=>34,'leave_periods'=>2000]as$key=>$max){$value=trim((string)($data[$key]??''));if(mb_strlen($value)>$max)throw new InvalidArgumentException('Value too long: '.$key);$profile[$key]=$value?:null;}
        if(!$profile['job_title']||!in_array($profile['department'],self::DEPARTMENTS,true))throw new InvalidArgumentException('Enter a job title and choose a department.');
        if($profile['nss']!==null&&!preg_match('/^[0-9]{11}$/',$profile['nss']))throw new InvalidArgumentException('NSS must contain 11 digits.');
        $profile['iban']=strtoupper(preg_replace('/\s+/','',$profile['iban']??''))?:null;
        if($profile['iban']!==null&&!preg_match('/^PT50[0-9]{21}$/',$profile['iban']))throw new InvalidArgumentException('Enter a valid Portuguese IBAN.');
        $dob=(string)($data['birth_date']??'');$date=DateTimeImmutable::createFromFormat('!Y-m-d',$dob);
        if($dob!==''&&(!$date||$date->format('Y-m-d')!==$dob||$date>new DateTimeImmutable('-18 years')))throw new InvalidArgumentException('Enter a valid adult date of birth.');$profile['birth_date']=$dob?:null;
        $salary=filter_var($data['monthly_salary']??null,FILTER_VALIDATE_FLOAT);if($salary===false||!is_finite($salary)||$salary<0||$salary>999999.99)throw new InvalidArgumentException('Enter a valid monthly salary.');$profile['monthly_salary']=number_format($salary,2,'.','');
        foreach(['annual_leave_days','leave_days_taken']as$key){$value=filter_var($data[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>366]]);if($value===false)throw new InvalidArgumentException('Enter valid leave days.');$profile[$key]=$value;}
        if($profile['leave_days_taken']>$profile['annual_leave_days'])throw new InvalidArgumentException('Leave taken cannot exceed the annual entitlement.');
        $contract=$data['contract_type']??'';if(!in_array($contract,['','sem_termo','a_termo_certo','prestacao_servicos'],true))throw new InvalidArgumentException('Choose a valid contract type.');$profile['contract_type']=$contract?:null;
        $profile['is_department_lead']=!empty($data['is_department_lead'])?1:0;
        $db=Database::getConnection();$db->beginTransaction();
        try{
            $dal=new StaffManagementDAL();
            // Lock in a consistent order, so concurrent Admin edits cannot create two leaders.
            $locked=$dal->active(null,true);
            $matches=array_values(array_filter($locked,fn($member)=>(int)$member['staff_id']===$id));
            if(!$matches)throw new DomainException('Active staff member not found.');
            $row=$matches[0];
            $used=new ProfileDAL();foreach(['email','nif']as$key)if($used->used('staff',$key,$user[$key],(int)$row['user_id']))throw new DomainException(ucfirst($key).' already belongs to another account.');
            if($profile['is_department_lead'])$dal->clearOtherLeaders($profile['department'],$id);
            $dal->save((int)$row['user_id'],$id,$user,$profile);
            $staff=$dal->active();
            foreach(array_unique(array_filter([$row['department'],$profile['department']]))as$department){
                $members=array_filter($staff,fn($member)=>$member['department']===$department);
                $leaders=array_filter($members,fn($member)=>(int)$member['is_department_lead']===1);
                if($members&&count($leaders)!==1)throw new DomainException('Each department must have exactly one Leader. Assign another Leader before removing or moving the current Leader.');
            }
            $result=$this->publicRecord($this->record($id));
            $list=array_map(fn($member)=>$this->publicRecord($member),$staff);
            $db->commit();return ['staff'=>$result,'staff_list'=>$list];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    public function photo(int $id): array {$row=$this->record($id);return (new ProfileDAL())->photo((int)$row['user_id']);}
    public function uploadPhoto(int $id,array $file): array
    {
        $row=$this->record($id);$image=ProfileService::validatedPhoto($file);
        (new ProfileDAL())->savePhoto((int)$row['user_id'],$image['content'],$image['mime']);return ['staff'=>$this->publicRecord($this->record($id))];
    }
}
