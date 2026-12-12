<?php
require_once __DIR__ . '/../dal/ProfileDAL.php';
require_once __DIR__ . '/AuthService.php';

class ProfileService
{
    private ProfileDAL $profiles;
    public function __construct(){ $this->profiles=new ProfileDAL(); }
    private function identity(): array
    {
        AuthService::startSession();$role=$_SESSION['role']??'';
        if(!in_array($role,['client','courier','company','staff','admin'],true))throw new RuntimeException('Not authenticated.',401);
        AuthService::requireRole($role);
        return [$role,(int)($_SESSION[$role==='company'?'company_id':'user_id']??0)];
    }
    private function load(string $role,int $id):array
    {
        $user=$this->profiles->find($role,$id);
        if(!$user)throw new RuntimeException('Profile not found.',401);return $user;
    }
    public function getMine():array
    {
        [$role,$id]=$this->identity();$user=$this->load($role,$id);
        $_SESSION['name']=$user['name'];$_SESSION['email']=$user['email'];$_SESSION['photo_url']=!empty($user['has_user_photo'])?'backend/api/profile.php?action=photo':null;
        return $this->publicData($user);
    }
    public function closeMine(array $data):array
    {
        [$role,$id]=$this->identity();
        if(!in_array($role,['client','courier','company'],true))throw new RuntimeException('This account type cannot be closed here.',403);
        if(($data['confirmed']??false)!==true)throw new InvalidArgumentException('Confirm that you want to permanently close your account.');
        if(isset($data['reason'])&&!is_string($data['reason']))throw new InvalidArgumentException('Enter a valid closure reason.');
        $reason=trim((string)($data['reason']??''));if(mb_strlen($reason)>1000)throw new InvalidArgumentException('The reason cannot exceed 1000 characters.');
        $this->profiles->closeAccount($role,$id,$reason?:'Closed by account owner');
        (new AuthService())->logout();
        return ['message'=>'Your account has been permanently closed.','redirect'=>['client'=>'Login Client_HTML.html','courier'=>'Login_Courier_HTML.html','company'=>'Login_Company_HTML.html'][$role]];
    }

    public function photo():array
    {
        [$role,$id]=$this->identity();if($role==='company')throw new RuntimeException('Access denied.',403);
        $this->load($role,$id);return $this->profiles->photo($id);
    }
    public function uploadPhoto(array $file):array
    {
        [$role,$id]=$this->identity();if($role==='company')throw new RuntimeException('Access denied.',403);
        $image=self::validatedPhoto($file);$this->load($role,$id);$this->profiles->savePhoto($id,$image['content'],$image['mime']);return $this->getMine();
    }
    public static function validatedPhoto(array $file):array
    {
        $path=$file['tmp_name']??'';
        if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($path))throw new InvalidArgumentException('Choose a JPG, PNG or WEBP image up to 5 MB.');
        $content=file_get_contents($path);
        if($content===false||strlen($content)===0||strlen($content)>5*1024*1024)throw new InvalidArgumentException('Choose an image up to 5 MB.');
        $image=@getimagesizefromstring($content);$mime=$image['mime']??'';
        if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)||(new finfo(FILEINFO_MIME_TYPE))->buffer($content)!==$mime)throw new InvalidArgumentException('Choose a valid JPG, PNG or WEBP image.');
        return ['content'=>$content,'mime'=>$mime];
    }
    public function removePhoto():array
    {
        [$role,$id]=$this->identity();if($role==='company')throw new RuntimeException('Access denied.',403);
        $this->load($role,$id);$this->profiles->savePhoto($id,null,null);return $this->getMine();
    }
    public function updateMine(array $data):array
    {
        [$role,$id]=$this->identity();$user=$this->load($role,$id);
        $common=[];
        foreach(['name','email','phone','nif'] as $key)$common[$key]=trim((string)($data[$key]??$user[$key]??''));
        // Empty Staff/Client identity inputs keep the stored login/name; contact fields may be cleared.
        if(in_array($role,['staff','client'],true))foreach(['name','email'] as $key)if($common[$key]==='')$common[$key]=(string)$user[$key];
        $common['email']=strtolower($common['email']);
        if(mb_strlen($common['name'])<2||mb_strlen($common['name'])>($role==='company'?150:100))throw new InvalidArgumentException('Enter a name between 2 and 100 characters.');
        if(!filter_var($common['email'],FILTER_VALIDATE_EMAIL)||strlen($common['email'])>100)throw new InvalidArgumentException('Enter a valid email address.');
        $common['phone']=preg_replace('/[ ()-]/','',$common['phone']);
        if(str_starts_with($common['phone'],'+351'))$common['phone']=substr($common['phone'],4);
        if((!in_array($role,['staff','client'],true)||$common['phone']!=='')&&!preg_match('/^[29][0-9]{8}$/',$common['phone']))throw new InvalidArgumentException('Enter a Portuguese phone number with 9 digits.');
        if($common['nif']!==''&&!preg_match('/^[0-9]{9}$/',$common['nif']))throw new InvalidArgumentException('NIF must contain 9 digits.');
        if(in_array($role,['courier','company'],true)&&$common['nif']==='')throw new InvalidArgumentException('NIF is required.');
        foreach(['email','nif'] as $key)if($common[$key]!==''&&$this->profiles->used($role,$key,$common[$key],$id))throw new DomainException(ucfirst($key).' is already used by another account.');
        $common['nif']=$common['nif']?:null;
        $profile=[];
        $aliases=['postal'=>'postal_code','birth'=>'birth_date','citizen'=>'cc_number','company'=>'company_name'];
        foreach($aliases as $alias=>$key)if(array_key_exists($alias,$data)&&!array_key_exists($key,$data))$data[$key]=$data[$alias];
        $allowed=['address'=>255,'postal_code'=>10,'city'=>100];
        if($role!=='client')$allowed['iban']=34;
        if($role==='courier')$allowed+=['birth_date'=>10,'cc_number'=>20];
        if($role==='client')$allowed+=['company_name'=>150];
        if($role==='company')$allowed+=['manager_name'=>100];
        foreach($allowed as $key=>$max){
            if(!array_key_exists($key,$data))continue;
            $value=trim((string)$data[$key]);
            if($key==='iban')$value=strtoupper(preg_replace('/\s+/','',$value));
            if(mb_strlen($value)>$max)throw new InvalidArgumentException('Value too long: '.$key);
            if($key==='postal_code'&&$value!==''&&!preg_match('/^[0-9]{4}-[0-9]{3}$/',$value))throw new InvalidArgumentException('Postal code must use 0000-000 format.');
            if($key==='iban'&&$value!==''&&!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/',$value))throw new InvalidArgumentException('Enter a valid IBAN.');
            if($key==='address'&&in_array($role,['courier','company'],true)&&$value==='')throw new InvalidArgumentException('Address is required.');
            if($key==='birth_date'&&$value!==''){
                $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
                if(!$date||$date->format('Y-m-d')!==$value||$date>new DateTimeImmutable('-18 years'))throw new InvalidArgumentException('Enter a valid adult date of birth.');
            }
            if($key==='cc_number'&&$value!==''&&!preg_match('/^[0-9]{8}$/',$value))throw new InvalidArgumentException('Citizen card number must contain 8 digits.');
            $profile[$key]=$value?:null;
        }
        if($role==='courier'){
            $changedAddress=(array_key_exists('address',$data)||array_key_exists('postal_code',$data))&&(($user['base_lat']??null)===null||($user['base_long']??null)===null);
            foreach(['address','postal_code','city']as$key)if(array_key_exists($key,$profile)&&trim((string)$profile[$key])!==trim((string)($user[$key]??'')))$changedAddress=true;
            if($changedAddress){
                require_once __DIR__.'/AddressService.php';
                $location=(new AddressService())->resolve((string)($profile['address']??$user['address']),(string)($profile['postal_code']??$user['postal_code']),(string)($profile['city']??$user['city']??''));
                $profile['base_lat']=$location['base_lat'];$profile['base_long']=$location['base_long'];
            }
        }
        $current=(string)($data['current_password']??'');$new=(string)($data['new_password']??'');$confirm=(string)($data['confirm_password']??'');
        $changed=$new!==''||$confirm!=='';
        if($changed){
            if(!password_verify($current,$user['password_hash']))throw new InvalidArgumentException('The current password is incorrect.');
            if(strlen($new)<8||$new!==$confirm||$new===$current)throw new InvalidArgumentException('New passwords must match, have at least 8 characters and differ from the current password.');
            $common['password_hash']=password_hash($new,PASSWORD_DEFAULT);
        }
        Database::beginTransaction();
        try{$this->profiles->save($role,$id,$common,$profile);Database::commit();}
        catch(PDOException $e){Database::rollBack();if($e->getCode()==='23000')throw new DomainException('Email or NIF is already used by another account.');throw $e;}
        catch(Throwable $e){Database::rollBack();throw $e;}
        return ['profile'=>$this->getMine(),'password_changed'=>$changed];
    }
    private function publicData(array $u):array
    {
        // Explicit allowlist: never expose password hashes or private document content.
        $keys=['user_id','courier_id','company_id','client_id','staff_id','admin_id','name','email','phone','nif','role','address','postal_code','city','iban','birth_date','cc_number','company_name','manager_name','client_type','company_code','job_title','department','base_lat','base_long'];
        $out=array_intersect_key($u,array_flip($keys));
        $out['role_label']=['staff'=>'Staff','admin'=>'Administrator','client'=>'Client','company'=>'Fleet Company','courier'=>empty($u['company_id'])?'Independent Courier':'Affiliate Courier'][$u['role']];
        if($u['role']==='staff'&&!empty($u['job_title']))$out['role_label']=$u['job_title'];
        $out['code']=match($u['role']){'courier'=>'COU-'.$u['courier_id'],'client'=>'CLI-'.$u['client_id'],'company'=>$u['company_code']?:'COMP-'.$u['company_id'],'staff'=>sprintf('#STF-%03d',$u['staff_id']),'admin'=>sprintf('#ADM-%03d',$u['admin_id'])};
        if($u['role']==='client')unset($out['iban']);
        $out['photo_url']=!empty($u['has_user_photo'])?'backend/api/profile.php?action=photo':null;
        if($u['role']==='courier'){
            $out['photo_url']=(!empty($u['has_user_photo'])||!empty($u['has_photo']))?'backend/api/profile.php?action=photo':null;
            if(!$out['photo_url']&&!empty($u['profile_photo'])&&preg_match('#^backend/api/courier_document\.php\?id=[0-9]+$#',$u['profile_photo']))$out['photo_url']=$u['profile_photo'];
        }
        return $out;
    }
}
