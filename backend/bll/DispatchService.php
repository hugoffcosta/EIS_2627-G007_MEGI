<?php
/** One exclusive offer for the nearest eligible courier, then the whole eligible pool. */
require_once __DIR__.'/../dal/DispatchDAL.php';
require_once __DIR__.'/../dal/OrderDAL.php';
require_once __DIR__.'/../dal/PricingDAL.php';
require_once __DIR__.'/AuthService.php';

class DispatchService
{
    private const EARTH_RADIUS_KM=6371;
    private DispatchDAL $dal;
    private OrderDAL $orders;
    public function __construct(){$this->dal=new DispatchDAL();$this->orders=new OrderDAL();}
    private function priorityMinutes(): int
    {
        $row=(new PricingDAL())->current();$value=(int)($row['priority_offer_timeout_minutes']??0);
        if($value<1)throw new RuntimeException('Configure a positive priority acceptance time in Order Settings.');
        return $value;
    }
    private function now(): DateTimeImmutable{return new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon'));}
    public function run(): void
    {
        $now=$this->now();$at=$now->format('Y-m-d H:i:s');$minutes=$this->priorityMinutes();
        $this->dal->refreshPriorityDeadline($minutes);
        $this->dal->expireOverdue($at);$this->dal->releaseUnavailable($at);
        foreach($this->dal->pendingOrders() as $offer){
            $courier=(int)$offer['courier_id'];
            if(!$this->dal->courierCanTake($courier,$offer['service_type'],(int)$now->format('n'),(int)$now->format('Y'))
                || !$this->hasVehicleFor($courier,(float)$offer['total_weight_kg'],(float)$offer['total_volume_m3']))$this->dal->respond((int)$offer['offer_id'],'expired',$at);
        }
        foreach($this->dal->findQueuedOrders() as $order){
            Database::beginTransaction();
            try{
                if($this->dal->lockOrderForOffer((int)$order['order_id']))$this->offerToNearest($order,$now,$minutes);
                Database::commit();
            }catch(Throwable $e){Database::rollBack();error_log('Dispatch ORD-'.$order['order_id'].': '.$e->getMessage());}
        }
    }
    /** Prefer a recent real position, then last confirmed drop-off, then registered base. */
    private function location(array $courier): ?array
    {
        $valid=static fn($lat,$lng)=>$lat!==null&&$lng!==null&&is_numeric($lat)&&is_numeric($lng)&&abs((float)$lat)<=90&&abs((float)$lng)<=180;
        // With no active delivery, priority starts at the saved registration address.
        if(empty($courier['has_active_orders'])&&$valid($courier['base_lat']??null,$courier['base_long']??null))return [(float)$courier['base_lat'],(float)$courier['base_long']];
        if($valid($courier['current_lat']??null,$courier['current_long']??null)
            && (empty($courier['last_at'])||($courier['location_updated_at']??'')>=($courier['last_at']??'')))return [(float)$courier['current_lat'],(float)$courier['current_long']];
        if($valid($courier['last_lat']??null,$courier['last_lng']??null))return [(float)$courier['last_lat'],(float)$courier['last_lng']];
        if($valid($courier['base_lat']??null,$courier['base_long']??null))return [(float)$courier['base_lat'],(float)$courier['base_long']];
        return null;
    }
    private function offerToNearest(array $order,DateTimeImmutable $now,int $minutes): void
    {
        $candidates=$this->dal->findCandidates((int)$order['order_id'],$order['service_type'],(int)$now->format('n'),(int)$now->format('Y'),$order['queued_at']);
        foreach($candidates as &$courier){$point=$this->location($courier);$courier['distance_km']=$point===null?null:$this->distanceKm($point[0],$point[1],(float)$order['origin_lat'],(float)$order['origin_long']);}unset($courier);
        usort($candidates,static function($a,$b){
            if($a['distance_km']===null||$b['distance_km']===null)return ($a['distance_km']===null)<=>($b['distance_km']===null)?:$a['courier_id']<=>$b['courier_id'];
            return $a['distance_km']<=>$b['distance_km']?:$a['courier_id']<=>$b['courier_id'];
        });
        foreach($candidates as $courier){
            $id=(int)$courier['courier_id'];
            if(!$this->hasVehicleFor($id,(float)$order['total_weight_kg'],(float)$order['total_volume_m3'])||!$this->dal->lockCourierFree($id))continue;
            if(!$this->dal->courierCanTake($id,$order['service_type'],(int)$now->format('n'),(int)$now->format('Y')))continue;
            // One priority interval starts when the nearest courier receives the initial offer.
            $expires=$now->modify('+'.$minutes.' minutes');
            $this->dal->createOffer((int)$order['order_id'],$id,$courier['distance_km']===null?null:round($courier['distance_km'],2),$now->format('Y-m-d H:i:s'),$expires->format('Y-m-d H:i:s'));
            return;
        }
    }
    private function hasVehicleFor(int $courierId,float $weight,float $volume): bool
    {
        foreach($this->orders->findFleet($courierId) as $vehicle){
            if($vehicle['approval_status']!=='approved'||!in_array($vehicle['operational_status'],['available','in_use'],true))continue;
            $load=$this->orders->findVehicleLoad((int)$vehicle['vehicle_id']);
            if((float)$load['weight']+$weight<=(float)$vehicle['max_weight_kg']+0.000001
                &&(float)$load['volume']+$volume<=(float)$vehicle['max_vol_m3']+0.000001)return true;
        }
        return false;
    }
    private function distanceKm(float $lat1,float $lng1,float $lat2,float $lng2): float
    {
        $a=sin(deg2rad($lat2-$lat1)/2)**2+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin(deg2rad($lng2-$lng1)/2)**2;
        $a=max(0.0,min(1.0,$a));return self::EARTH_RADIUS_KM*2*atan2(sqrt($a),sqrt(1-$a));
    }
    public function offersForCourier(int $courierId): array
    {
        $this->run();$now=$this->now();$result=[];
        foreach($this->dal->findPendingForCourier($courierId,$now->format('Y-m-d H:i:s')) as $id=>$offer){
            $expires=new DateTimeImmutable($offer['expires_at'],$now->getTimezone());
            $result[$id]=['offer_id'=>(int)$offer['offer_id'],'distance_km'=>$offer['distance_km'],
                'seconds_left'=>max(0,$expires->getTimestamp()-$now->getTimestamp()),'expires_at'=>$expires->format(DATE_ATOM),'open_to_all'=>false];
        }
        foreach($this->dal->findOpenOrders($now->format('Y-m-d H:i:s')) as $order){
            $id=(int)$order['order_id'];
            if(!$this->dal->courierCanTake($courierId,$order['service_type'],(int)$now->format('n'),(int)$now->format('Y'))
                || !$this->hasVehicleFor($courierId,(float)$order['total_weight_kg'],(float)$order['total_volume_m3']))continue;
            $result[$id]=['offer_id'=>null,'distance_km'=>null,'seconds_left'=>null,'expires_at'=>null,'open_to_all'=>true];
        }
        return $result;
    }
    /** Called under the existing order lock in OrderService::accept(). */
    public function acceptOffer(int $orderId,int $courierId,string $serviceType): void
    {
        $now=$this->now();$at=$now->format('Y-m-d H:i:s');
        $this->dal->refreshPriorityDeadline($this->priorityMinutes(),$orderId);
        if(!$this->dal->courierCanTake($courierId,$serviceType,(int)$now->format('n'),(int)$now->format('Y')))throw new DomainException('Go available and use the work mode of this order to accept it.');
        if($this->dal->isOpenToAll($orderId,$at)){$this->dal->closeOffersForOrder($orderId,$at);return;}
        $offer=$this->dal->lockPendingOffer($orderId,$courierId,$at);
        if(!$offer)throw new DomainException('This order is still reserved for the nearest eligible courier until the priority deadline.');
        $this->dal->respond((int)$offer['offer_id'],'accepted',$at);
    }
    public function decline(int $orderId): void
    {
        $session=AuthService::requireRole('courier');$at=$this->now()->format('Y-m-d H:i:s');
        Database::beginTransaction();
        try{
            $order=$this->orders->lockOrder($orderId);
            if(!$order||$order['order_status']!=='paid')throw new DomainException('This delivery proposal is no longer available.');
            $this->dal->refreshPriorityDeadline($this->priorityMinutes(),$orderId);
            $offer=$this->dal->lockPendingOffer($orderId,(int)$session['courier_id'],$at);
            if(!$offer)throw new DomainException('This delivery proposal has already expired.');
            $this->dal->respond((int)$offer['offer_id'],'declined',$at);Database::commit();
        }catch(Throwable $e){Database::rollBack();throw $e;}
        $this->run();
    }
    public function saveLocation(array $data): void
    {
        $session=AuthService::requireRole('courier');$lat=$data['lat']??null;$lng=$data['lng']??null;
        if(!is_numeric($lat)||!is_numeric($lng)||abs((float)$lat)>90||abs((float)$lng)>180)throw new InvalidArgumentException('Use valid latitude and longitude coordinates.');
        $this->dal->saveLocation((int)$session['courier_id'],(float)$lat,(float)$lng,$this->now()->format('Y-m-d H:i:s'));
    }
}
