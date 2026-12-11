<?php
/** php backend/tests/StaffApprovalCredentialsTest.php ? all fixtures are rolled back. */
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
ob_start();session_save_path(sys_get_temp_dir());session_start();
require_once __DIR__.'/../bll/RegistrationService.php';
require_once __DIR__.'/../bll/ProfileService.php';
class StaffApprovalTestPDO extends PDO
{
    private int $depth=0;
    public function beginTransaction():bool{if(!$this->depth)parent::beginTransaction();else $this->exec('SAVEPOINT staff_test_'.$this->depth);$this->depth++;return true;}
    public function commit():bool{$this->depth--;if(!$this->depth)return parent::commit();$this->exec('RELEASE SAVEPOINT staff_test_'.$this->depth);return true;}
    public function rollBack():bool{$this->depth--;if(!$this->depth)return parent::rollBack();$this->exec('ROLLBACK TO SAVEPOINT staff_test_'.$this->depth);return true;}
}
function verifyStaff($condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$db=new StaffApprovalTestPDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);(new ReflectionProperty(Database::class,'connection'))->setValue(null,$db);
$q=static function(string $sql,array $args=[])use($db){$stmt=$db->prepare($sql);$stmt->execute($args);return $stmt;};
$db->beginTransaction();
try{
    $admin=$db->query('SELECT admin_id,user_id FROM admin_profile LIMIT 1')->fetch();$adminSession=['role'=>'admin','admin_id'=>$admin['admin_id'],'user_id'=>$admin['user_id']];
    $token='staff.audit.'.bin2hex(random_bytes(5));$hash=password_hash('Old fixture password',PASSWORD_DEFAULT);
    foreach([$token,$token.'2'] as $local)$q("INSERT INTO user(username,email,password_hash,name,role,account_status) VALUES(?,?,?,'Collision fixture','client','active')",[$local,$local.'@trustport.pt',$hash]);
    $make=static function(string $personal,?string $preserved)use($q,$db,$hash){
        $q("INSERT INTO user(username,email,password_hash,name,role,account_status) VALUES(?,?,?,'Staff candidate fixture','staff','pending')",[bin2hex(random_bytes(8)),$personal,$hash]);$uid=(int)$db->lastInsertId();
        $q("INSERT INTO staff_profile(user_id,personal_email,application_source,approval_status) VALUES(?,?,'join_our_team','pending')",[$uid,$preserved]);return [(int)$db->lastInsertId(),$uid];
    };
    $service=new RegistrationService();$passwords=[];
    foreach(['mail.example','other.example'] as $i=>$domain){
        $personal=$token.'@'.$domain;[$sid,$uid]=$make($personal,$i===0?null:$personal);$_SESSION=$adminSession;
        $result=$service->decideStaff($sid,'approve');$password=$result['provisional_password'];$passwords[]=$password;
        verifyStaff($result['corporate_email']===$token.(string)($i+3).'@trustport.pt','Sequential email suffix incorrect');
        verifyStaff($result['personal_email']===$personal&&$result['name']==='Staff candidate fixture','Approval response missing identity');
        verifyStaff(strlen($password)===12&&preg_match('/[A-Z]/',$password)&&preg_match('/[a-z]/',$password)&&preg_match('/[0-9]/',$password),'Weak provisional password');
        $r=$q('SELECT u.email,u.password_hash,u.account_status,u.must_change_password,sp.personal_email,sp.approval_status FROM user u JOIN staff_profile sp ON sp.user_id=u.user_id WHERE u.user_id=?',[$uid])->fetch();
        verifyStaff(password_verify($password,$r['password_hash'])&&$r['password_hash']!==$password,'Hash not compatible with login');
        verifyStaff($r['personal_email']===$personal&&$r['account_status']==='active'&&$r['approval_status']==='approved'&&(int)$r['must_change_password']===0,'Activation or original personal email missing');
        try{$service->decideStaff($sid,'approve');throw new RuntimeException('Repeated approval revealed/regenerated credentials');}catch(DomainException $e){}
        (new AuthService())->login('staff',$result['corporate_email'],$password);verifyStaff((int)$_SESSION['user_id']===$uid&&$_SESSION['role']==='staff'&&empty($_SESSION['must_change_password']),'New staff cannot log in');
        try{(new AuthService())->login('staff',$personal,$password);throw new LogicException('Personal email still logs in');}catch(RuntimeException $e){}
        // An already-open browser session must not retain the old mandatory gate.
        $_SESSION['must_change_password']=true;AuthService::requireRole('staff');
        verifyStaff(empty($_SESSION['must_change_password']),'Legacy staff session is still blocked');
        $profile=new ProfileService();$profile->getMine();
        $optional=$profile->updateMine(['name'=>'','email'=>'','phone'=>'','iban'=>'','nif'=>'','address'=>'','postal_code'=>'','city'=>'']);
        verifyStaff($optional['password_changed']===false,'Empty profile inputs changed the password');
        $stored=$q('SELECT name,email,phone,password_hash FROM user WHERE user_id=?',[$uid])->fetch();
        verifyStaff($stored['name']==='Staff candidate fixture'&&$stored['email']===$result['corporate_email']&&$stored['phone']===''&&password_verify($password,$stored['password_hash']),'Optional fields corrupt identity or password');
        $profile->updateMine(['city'=>'Porto']);
        try{$profile->updateMine(['iban'=>'invalid']);throw new LogicException('Invalid optional IBAN accepted');}catch(InvalidArgumentException $e){}

        try{$profile->updateMine(['phone'=>'910123456','current_password'=>'Wrong password','new_password'=>'NewFixturePass42','confirm_password'=>'NewFixturePass42']);throw new LogicException('Wrong current password accepted');}catch(InvalidArgumentException $e){}
        try{$profile->updateMine(['phone'=>'910123456','current_password'=>$password,'new_password'=>'NewFixturePass42','confirm_password'=>'Mismatch42']);throw new LogicException('Mismatched confirmation accepted');}catch(InvalidArgumentException $e){}
        $updated=$profile->updateMine(['phone'=>'910123456','current_password'=>$password,'new_password'=>'NewFixturePass42','confirm_password'=>'NewFixturePass42']);
        verifyStaff($updated['password_changed']===true,'Profile password update failed');
        (new AuthService())->login('staff',$result['corporate_email'],'NewFixturePass42');
        try{(new AuthService())->login('staff',$result['corporate_email'],$password);throw new LogicException('Old provisional password still authenticates');}catch(RuntimeException $e){}

        $_SESSION=$adminSession;foreach($service->listPendingStaff()['staff'] as $pending)verifyStaff((int)$pending['staff_id']!==$sid,'Approved request remains pending');
    }
    verifyStaff($passwords[0]!==$passwords[1],'Provisioned passwords are reused');
    [$sid,$uid]=$make('rejected-'.$token.'@example.invalid',null);$_SESSION=$adminSession;$result=$service->decideStaff($sid,'reject','Fixture rejection');verifyStaff(!isset($result['provisional_password'])&&!isset($result['corporate_email']),'Rejected applicant received credentials');
    verifyStaff($q('SELECT account_status FROM user WHERE user_id=?',[$uid])->fetchColumn()==='rejected','Rejection changed activation rules');
}finally{$db->rollBack();session_destroy();ob_end_clean();}
echo "PASS: corporate suffixes, original personal email, one-time secure passwords, hashing, activation, real staff login, old-email denial, pending-list update, optional profile password change and rejection. All fixtures rolled back.\n";
