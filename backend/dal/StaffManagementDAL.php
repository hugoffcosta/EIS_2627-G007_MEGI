<?php
require_once __DIR__.'/Database.php';
class StaffManagementDAL
{
    public function active(?int $staffId=null,bool $lock=false): array
    {
        $sql="SELECT sp.*,u.name,u.email,u.phone,u.nif,(u.profile_photo IS NOT NULL) AS has_photo
            FROM staff_profile sp JOIN user u ON u.user_id=sp.user_id
            WHERE sp.approval_status='approved' AND u.role='staff' AND u.account_status='active'
            AND u.closed_at IS NULL AND u.blocked_at IS NULL";
        $q=Database::getConnection()->prepare($sql.($staffId!==null?' AND sp.staff_id=?':'').($lock?' ORDER BY sp.staff_id FOR UPDATE':' ORDER BY u.name'));
        $q->execute($staffId===null?[]:[$staffId]);return $q->fetchAll();
    }
    public function clearOtherLeaders(string $department, int $staffId): void
    {
        $q=Database::getConnection()->prepare('UPDATE staff_profile SET is_department_lead=0 WHERE department=? AND staff_id<>? AND is_department_lead=1');
        $q->execute([$department,$staffId]);
    }

    public function save(int $userId,int $staffId,array $user,array $profile): void
    {
        $db=Database::getConnection();
        foreach([['user','user_id',$userId,$user],['staff_profile','staff_id',$staffId,$profile]]as[$table,$key,$id,$values]){
            $columns=array_keys($values);$q=$db->prepare('UPDATE '.$table.' SET '.implode(',',array_map(fn($c)=>$c.'=?',$columns)).' WHERE '.$key.'=?');
            $q->execute([...array_values($values),$id]);
        }
    }
}
