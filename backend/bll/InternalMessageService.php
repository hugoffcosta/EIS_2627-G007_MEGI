<?php
require_once __DIR__.'/AuthService.php';
require_once __DIR__.'/../dal/ProfileDAL.php';
class InternalMessageService
{
    private function identity(): int
    {
        AuthService::startSession();$role=$_SESSION['role']??'';
        if(!in_array($role,['admin','staff','courier'],true))throw new RuntimeException('Access denied.',empty($role)?401:403);
        $session=AuthService::requireRole($role);$id=(int)($session['user_id']??0);
        $q=Database::getConnection()->prepare('SELECT u.user_id '.self::CONTACTS.' AND u.user_id=? AND u.role=?');$q->execute([$id,$role]);
        if(!$q->fetchColumn())throw new RuntimeException('Your account is not active.',403);return $id;
    }
    private const CONTACTS="FROM user u LEFT JOIN staff_profile sp ON sp.user_id=u.user_id
        LEFT JOIN admin_profile ap ON ap.user_id=u.user_id
        LEFT JOIN courier_profile cp ON cp.user_id=u.user_id LEFT JOIN company c ON c.company_id=cp.company_id
        WHERE u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL
        AND ((u.role='staff' AND sp.approval_status='approved') OR (u.role='admin' AND ap.admin_id IS NOT NULL)
          OR (u.role='courier' AND cp.approval_status='approved' AND cp.account_status='active'
              AND cp.removed_at IS NULL AND cp.blocked_at IS NULL
              AND (cp.company_id IS NULL OR (c.approval_status='approved' AND c.account_status='active'
                   AND c.closed_at IS NULL AND c.blocked_at IS NULL))))";
    /** Couriers communicate with support; existing Admin/Staff conversations remain available. */
    private function contactScope(): string
    {
        return ($_SESSION['role']??'')==='courier'?" AND u.role IN ('admin','staff')":'';
    }
    private function recipient(int $id,int $me): void
    {
        if($id<1||$id===$me)throw new InvalidArgumentException('Choose another available contact.');
        $q=Database::getConnection()->prepare('SELECT u.user_id '.self::CONTACTS.$this->contactScope().' AND u.user_id=?');$q->execute([$id]);
        if(!$q->fetchColumn())throw new RuntimeException('This contact is not available for internal messaging.',403);
    }
    public function contacts(): array
    {
        $me=$this->identity();$q=Database::getConnection()->prepare("SELECT u.user_id,u.name,u.role,sp.staff_id,ap.admin_id,cp.courier_id,cp.company_id,sp.job_title,(COALESCE(OCTET_LENGTH(u.profile_photo),0)>0 OR COALESCE(OCTET_LENGTH(cp.photo_content),0)>0) AS has_photo,
            (SELECT COUNT(*) FROM internal_message m WHERE m.sender_user_id=u.user_id AND m.recipient_user_id=? AND m.read_at IS NULL) AS unread_count,
            (SELECT m.body FROM internal_message m WHERE (m.sender_user_id=u.user_id AND m.recipient_user_id=?) OR (m.sender_user_id=? AND m.recipient_user_id=u.user_id) ORDER BY m.message_id DESC LIMIT 1) AS last_message,
            (SELECT MAX(m.created_at) FROM internal_message m WHERE (m.sender_user_id=u.user_id AND m.recipient_user_id=?) OR (m.sender_user_id=? AND m.recipient_user_id=u.user_id)) AS last_at
            ".self::CONTACTS.$this->contactScope().' AND u.user_id<>? ORDER BY unread_count DESC,last_at DESC,u.name');
        $q->execute([$me,$me,$me,$me,$me,$me]);$contacts=$q->fetchAll();
        foreach($contacts as &$contact)$contact['photo_url']=!empty($contact['has_photo'])?'backend/api/messages.php?action=photo&user_id='.(int)$contact['user_id']:null;
        unset($contact);return ['user_id'=>$me,'contacts'=>$contacts];
    }
    public function photo(int $peer): array
    {
        $me=$this->identity();$this->recipient($peer,$me);
        return (new ProfileDAL())->photo($peer);
    }
    public function conversation(int $peer,int $after=0,int $before=0): array
    {
        $me=$this->identity();$this->recipient($peer,$me);$db=Database::getConnection();
        $q=$db->prepare('SELECT message_id,sender_user_id,recipient_user_id,body,created_at,read_at FROM internal_message WHERE ((sender_user_id=? AND recipient_user_id=?) OR (sender_user_id=? AND recipient_user_id=?)) AND message_id>?'.($before>0?' AND message_id<?':'').' ORDER BY message_id '.($after>0?'ASC':'DESC').' LIMIT 100');
        $values=[$me,$peer,$peer,$me,max(0,$after)];if($before>0)$values[]=$before;
        $q->execute($values);$messages=$q->fetchAll();if($after<=0)$messages=array_reverse($messages);
        if($messages){$last=max(array_column($messages,'message_id'));$q=$db->prepare('UPDATE internal_message SET read_at=NOW() WHERE sender_user_id=? AND recipient_user_id=? AND read_at IS NULL AND message_id<=?');$q->execute([$peer,$me,$last]);}
        return ['user_id'=>$me,'messages'=>$messages,'has_earlier'=>$after<=0&&count($messages)===100];
    }
    public function send(array $data): array
    {
        $me=$this->identity();$peer=filter_var($data['recipient_user_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$peer)throw new InvalidArgumentException('Choose a contact.');$this->recipient($peer,$me);
        if(!is_string($data['body']??null))throw new InvalidArgumentException('Enter a message.');$body=trim($data['body']);
        if($body===''||mb_strlen($body)>5000)throw new InvalidArgumentException('Messages must contain between 1 and 5000 characters.');
        $db=Database::getConnection();$q=$db->prepare('INSERT INTO internal_message(sender_user_id,recipient_user_id,body) VALUES(?,?,?)');$q->execute([$me,$peer,$body]);return ['message_id'=>(int)$db->lastInsertId()];
    }
}
