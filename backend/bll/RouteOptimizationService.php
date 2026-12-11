<?php
require_once __DIR__.'/../dal/RouteDAL.php';
require_once __DIR__.'/CombinedRouteOptimizer.php';
require_once __DIR__.'/AuthService.php';

class RouteOptimizationService
{
    private CombinedRouteOptimizer $optimizer;
    public function __construct(?CombinedRouteOptimizer $optimizer=null){$this->optimizer=$optimizer??new CombinedRouteOptimizer();}

    public function optimizeForCourier(int $routeId): ?array
    {
        $session=AuthService::requireRole('courier');$db=Database::getConnection();$db->beginTransaction();
        try{
            $route=(new RouteDAL())->optimizationRoute($routeId);
            if(!$route||(int)$route['courier_id']!==(int)$session['courier_id'])throw new RuntimeException('This route is not assigned to you.',403);
            $plan=$this->optimizeRoute($routeId,true);$db->commit();return $plan;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Caller may already own the mutation transaction. Signature caching prevents network calls on polling. */
    public function optimizeRoute(int $routeId,bool $force=false,?array $orderIds=null,?string $selectionMode=null): ?array
    {
        $db=Database::getConnection();$own=!$db->inTransaction();if($own)$db->beginTransaction();
        try{
            $dal=new RouteDAL();$route=$dal->optimizationRoute($routeId);
            if(!$route||!in_array($route['route_status'],['initiated','in_progress'],true)){if($own)$db->commit();return null;}
            $rows=$dal->optimizationOrders($routeId);
            if(count($rows)<2&&empty($route['optimization_json'])){if($own)$db->commit();return null;}
            $vehicle=$dal->optimizationVehicle($routeId);if(!$vehicle)throw new DomainException('An active route vehicle is required.');
            $ids=array_map('intval',array_column($rows,'order_id'));
            $other=$ids?$dal->otherLoadOnVehicle((int)$vehicle['vehicle_id'],$ids,true):['weight'=>0,'volume'=>0];
            $capacity=['max_weight_kg'=>(float)$vehicle['max_weight_kg'],'max_vol_m3'=>(float)$vehicle['max_vol_m3'],
                'reserved_weight_kg'=>(float)$other['weight'],'reserved_volume_m3'=>(float)$other['volume']];
            $old=json_decode($route['optimization_json']??'',true);
            $selectionMode=$selectionMode??($old['selection_mode']??'recommended');
            $orderIds=$orderIds??($old['manual_order_ids']??$ids);
            $signature=hash('sha256',json_encode([$rows,$vehicle['vehicle_id'],$capacity,$selectionMode,$orderIds],JSON_THROW_ON_ERROR));
            $estimated=is_array($old)&&(($old['matrix_source']??'')==='haversine'||($old['routing_source']??'')!=='osrm_route');
            $expired=$estimated&&strtotime($route['optimized_at']??'1970-01-01')<time()-300;
            if(!$force&&!$expired&&$route['optimization_signature']===$signature&&is_array($old)){if($own)$db->commit();return $old;}
            $plan=$this->buildPlan($rows,$capacity,$orderIds,$selectionMode);
            if(empty($plan['recommendation']['manual_valid'])&&$selectionMode==='manual')throw new DomainException($plan['recommendation']['manual_error']);
            $plan['route_id']=$routeId;$plan['vehicle_id']=(int)$vehicle['vehicle_id'];$plan['signature']=$signature;
            $plan['capacity']=$capacity;$plan['optimized_at']=(new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
            $dal->saveOptimization($routeId,$plan,$signature);
            if($own)$db->commit();return $plan;
        }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
    }
    /** Shared read-only preview and saved plan calculation, using current SQL rows. */
    public function buildPlan(array $rows,array $capacity,array $orderIds,string $selectionMode='manual'): array
    {
            $stops=[];
            foreach($rows as$row){
                if(in_array($row['order_status'],['pending','paid','cancelled','returned'],true))continue;
                $delivered=$row['order_status']==='delivered'||$row['execution_status']==='delivered';
                $picked=$delivered||in_array($row['courier_phase'],['picked_up','in_transit','delivery_day','completed','rto'],true);
                $base=['order_id'=>(int)$row['order_id'],'order'=>'ORD-'.$row['order_id'],'weight_kg'=>(float)$row['weight_kg'],'volume_m3'=>(float)$row['volume_m3']];
                $stops[]=$base+['kind'=>'pickup','point'=>[(float)$row['origin_long'],(float)$row['origin_lat']],
                    'address'=>$row['pickup_address'],'completed'=>$picked,'completed_at'=>$picked?($row['picked_at']??$row['status_updated_at']):null];
                $stops[]=$base+['kind'=>'dropoff','point'=>[(float)$row['dest_long'],(float)$row['dest_lat']],
                    'address'=>$row['dropoff_address'],'completed'=>$delivered,'completed_at'=>$delivered?($row['delivered_at']??$row['status_updated_at']):null];
            }
            // Actual event chronology, not the previously proposed visit order, fixes already visited locations.
            usort($stops,static function($a,$b){
                if($a['completed']!==$b['completed'])return $a['completed']?-1:1;
                if($a['completed'])return strcmp($a['completed_at']??'',$b['completed_at']??'')?:($a['order_id']<=>$b['order_id'])?:($a['kind']==='pickup'?-1:1);
                return $a['order_id']<=>$b['order_id']?:($a['kind']==='pickup'?-1:1);
            });
            return $this->optimizer->optimizeCombinedRoute($stops,$capacity,$selectionMode==='manual'?$orderIds:null);
    }
}
