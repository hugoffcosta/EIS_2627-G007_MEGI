<?php
require_once __DIR__.'/Database.php';

class RatingDAL
{
    public function summary(int $courierId): array
    {
        $q=Database::getConnection()->prepare('SELECT COALESCE(ROUND(AVG(score),2),0) AS average_rating,COUNT(*) AS rating_count FROM review WHERE courier_id=?');$q->execute([$courierId]);$row=$q->fetch();
        return ['average_rating'=>(float)$row['average_rating'],'rating_count'=>(int)$row['rating_count']];
    }
    public function save(int $orderId,int $courierId,int $clientId,int $score,string $comment): array
    {
        $db=Database::getConnection();
        $q=$db->prepare('INSERT INTO review(order_id,courier_id,client_id,score,comment) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE courier_id=VALUES(courier_id),client_id=VALUES(client_id),score=VALUES(score),comment=VALUES(comment),updated_at=CURRENT_TIMESTAMP');
        $q->execute([$orderId,$courierId,$clientId,$score,$comment===''?null:$comment]);
        $q=$db->prepare('SELECT score,comment,created_at,updated_at FROM review WHERE order_id=?');$q->execute([$orderId]);$row=$q->fetch();$row['score']=(int)$row['score'];return $row;
    }
}
