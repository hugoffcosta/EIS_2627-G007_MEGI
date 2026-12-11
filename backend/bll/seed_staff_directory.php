<?php
// Explicit, repeatable demo setup; never runs from a web request.
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../dal/Database.php';
$schema=file_get_contents(__DIR__.'/../database/migration_category.sql');
if($schema===false||!preg_match('/-- BEGIN STAFF DIRECTORY SCHEMA\s*(.*?)-- END STAFF DIRECTORY SCHEMA/s',$schema,$match)){
 throw new RuntimeException('Staff directory schema was not found in migration_category.sql.');
}
$db=Database::getConnection();$db->exec($match[1]);
$rows=[
 ['Ana Silva','ana.silva','Operations and Partners','Operations Coordinator',1800,0],
 ['Rui Matos','rui.matos','SOS Assistance and Support','SOS Assistance and Safety Coordinator',1700,1],
 ['Gulias Almeida','gulias.almeida','Technology, Data and Sustainability','Platform Support Technician',1600,0],
 ['Joaquim Serra','joaquim.serra','Finance, HR and Customer Support','Human Resources Specialist',1600,0],
 ['Beatriz Maria Santos','beatriz.santos','Operations and Partners','Logistics and Routes Manager',1850,1],
 ['Diogo Jos\u00e9 Pereira','diogo.pereira','Operations and Partners','Onboarding and Partnerships Manager',1750,0],
 ['Nuno Miguel Henriques','nuno.henriques','Technology, Data and Sustainability','Systems / IT Developer',2100,1],
 ['In\u00eas Filipa Neto','ines.neto','Finance, HR and Customer Support','Financial and Billing Analyst',1850,1],
];
$db->beginTransaction();
try{
 foreach($rows as$i=>[$name,$login,$department,$title,$salary,$lead]){
  $name=json_decode('"'.$name.'"');$email=$login.'@trustport.pt';
  $q=$db->prepare("SELECT u.*,sp.staff_id FROM user u JOIN staff_profile sp ON sp.user_id=u.user_id WHERE u.name=? AND u.role='staff' FOR UPDATE");$q->execute([$name]);$existing=$q->fetch();
  $q=$db->prepare('SELECT user_id FROM user WHERE email=?');$q->execute([$email]);$owner=$q->fetchColumn();
  if($owner&&(!$existing||(int)$owner!==(int)$existing['user_id']))throw new RuntimeException('Email already in use: '.$email);
  $hash=password_hash('password123',PASSWORD_DEFAULT);
  if($existing){$userId=(int)$existing['user_id'];$staffId=(int)$existing['staff_id'];$q=$db->prepare("UPDATE user SET email=?,password_hash=?,must_change_password=0,account_status='active' WHERE user_id=?");$q->execute([$email,$hash,$userId]);}
  else{$q=$db->prepare("INSERT INTO user(username,email,password_hash,name,phone,nif,role,account_status,must_change_password) VALUES(?,?,?,?,?,?,'staff','active',0)");$q->execute([$login,$email,$hash,$name,'91010010'.$i,(string)(700000101+$i)]);$userId=(int)$db->lastInsertId();$q=$db->prepare("INSERT INTO staff_profile(user_id,admin_id,approval_status,approved_at) VALUES(?,1,'approved',NOW())");$q->execute([$userId]);$staffId=(int)$db->lastInsertId();}
  $q=$db->prepare("UPDATE staff_profile SET department=?,job_title=?,is_department_lead=?,approval_status='approved',
   nss=COALESCE(nss,?),birth_date=COALESCE(birth_date,'1990-04-12'),iban=COALESCE(iban,'PT50000201231234567890150'),
   contract_type=COALESCE(contract_type,'sem_termo'),monthly_salary=CASE WHEN monthly_salary IS NULL OR monthly_salary=0 THEN ? ELSE monthly_salary END
   WHERE staff_id=?");$q->execute([$department,$title,$lead,(string)(12000000001+$i),$salary,$staffId]);
 }
 $db->commit();echo "Eight approved staff configured; existing accounts reused.\n";
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
