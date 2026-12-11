<?php
require_once __DIR__.'/AuthService.php';
require_once __DIR__.'/../dal/RatingDAL.php';

class RatingService
{
    public function save(array $data): array
    {
        $session=AuthService::requireRole('client');
        $id=filter_var($data['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $score=$data['rating']??null;$comment=$data['comment']??'';
        if(!$id||!is_int($score)||$score<1||$score>5||!is_string($comment)||mb_strlen(trim($comment))>500)throw new InvalidArgumentException('Choose a rating from 1 to 5 and a comment of up to 500 characters.');
        $db=Database::getConnection();$db->beginTransaction();
        try{
            $q=$db->prepare('SELECT o.order_status,o.client_id FROM orders o JOIN client_profile cp ON cp.client_id=o.client_id WHERE o.order_id=? AND cp.user_id=? FOR UPDATE');$q->execute([$id,$session['user_id']??0]);$order=$q->fetch();
            if(!$order)throw new RuntimeException('Order not found or access denied.',403);
            if($order['order_status']!=='delivered')throw new RuntimeException('Only completed deliveries can be rated.',409);
            // Attribute the review to the courier who completed the service, never to a declined/cancelled offer.
            $q=$db->prepare("SELECT r.courier_id FROM route r JOIN route_order ro ON ro.route_id=r.route_id WHERE ro.order_id=? AND r.route_status<>'cancelled' ORDER BY r.route_id DESC LIMIT 1");$q->execute([$id]);$courierId=(int)$q->fetchColumn();
            if(!$courierId)throw new RuntimeException('The completed delivery has no assigned courier record.',409);
            $dal=new RatingDAL();$rating=$dal->save($id,$courierId,(int)$order['client_id'],$score,trim($comment));$summary=$dal->summary($courierId);
            $db->commit();return ['rating'=>$rating,'courier_id'=>$courierId]+$summary;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
}
