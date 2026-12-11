<?php
/** Pickup/delivery open-path optimization. Distances are directed (roads need not be symmetric). */
class CombinedRouteOptimizer
{
    private $request;
    public function __construct(?callable $request = null) { $this->request=$request; }

    private function json(string $url): array
    {
        if ($this->request) return ($this->request)($url);
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>5,
            CURLOPT_USERAGENT=>'TrustPort-RoutePlanner/1.0',CURLOPT_HTTPHEADER=>['Accept: application/json']]);
        $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if($body===false||$status!==200)throw new RuntimeException('OSRM unavailable.');
        $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
        if(($data['code']??'')!=='Ok')throw new RuntimeException('OSRM could not route these points.');
        return $data;
    }

    public static function haversine(array $a,array $b): float
    {
        $p=deg2rad($b[1]-$a[1]);$l=deg2rad($b[0]-$a[0]);
        $h=sin($p/2)**2+cos(deg2rad($a[1]))*cos(deg2rad($b[1]))*sin($l/2)**2;
        return 6371000*2*asin(sqrt(min(1,max(0,$h))));
    }

    /** Completed stops arrive in actual chronological order and remain a fixed prefix. */
    public function optimizeCombinedRoute(array $stops,array $capacity,?array $manualOrderIds=null): array
    {
        if(count($stops)>24)throw new DomainException('A combined route supports at most 12 orders.');
        foreach($stops as $stop){
            $p=$stop['point']??[];
            if(count($p)!==2||!is_numeric($p[0])||!is_numeric($p[1])||!is_finite((float)$p[0])||!is_finite((float)$p[1])||abs($p[0])>180||abs($p[1])>90)
                throw new DomainException('Every route stop needs valid stored GPS coordinates.');
        }
        $fixed=array_values(array_filter($stops,fn($s)=>!empty($s['completed'])));
        $pending=array_values(array_filter($stops,fn($s)=>empty($s['completed'])));
        $nodes=array_merge($fixed,$pending);$n=count($nodes);$fixedCount=count($fixed);
        $points=array_column($nodes,'point');$matrix=[];$matrixSource='osrm';
        if($n>1){
            try{
                // Exactly one Table request for all points; no per-leg HTTP requests.
                $data=$this->json('https://router.project-osrm.org/table/v1/driving/'.implode(';',array_map(fn($p)=>implode(',',$p),$points)).'?annotations=distance');
                $matrix=$data['distances']??[];
                if(count($matrix)!==$n)throw new RuntimeException('Invalid distance matrix.');
                foreach($matrix as &$row){
                    if(!is_array($row)||count($row)!==$n)throw new RuntimeException('Invalid matrix row.');
                    foreach($row as &$v){if($v===null){$v=INF;continue;}if(!is_numeric($v)||$v<0||!is_finite((float)$v))throw new RuntimeException('Invalid distance.');$v=(float)$v;}unset($v);
                }unset($row);
            }catch(Throwable $e){
                $matrixSource='haversine';$matrix=[];
                foreach($points as $a){$row=[];foreach($points as $b)$row[]=self::haversine($a,$b);$matrix[]=$row;}
            }
        }elseif($n===1)$matrix=[[0.0]];
        $recommended=$this->solve($nodes,$matrix,$capacity,$fixedCount);
        $solution=$recommended;$manualError=null;$manualSolution=null;
        if($manualOrderIds!==null){
            $rank=array_flip(array_map('intval',$manualOrderIds));
            $indices=$n?range(0,$n-1):[];
            $prefix=array_slice($indices,0,$fixedCount);$tail=array_slice($indices,$fixedCount);
            usort($tail,fn($a,$b)=>(($rank[(int)$nodes[$a]['order_id']]??PHP_INT_MAX)<=>($rank[(int)$nodes[$b]['order_id']]??PHP_INT_MAX))
                ?:($nodes[$a]['order_id']<=>$nodes[$b]['order_id'])?:($nodes[$a]['kind']==='pickup'?-1:1));
            $sequence=array_merge($prefix,$tail);
            try{$manualSolution=$this->validateSequence($nodes,$sequence,$capacity,$fixedCount);$solution=$manualSolution;}
            catch(DomainException $e){$manualError=$e->getMessage();}
        }
        $matrixCost=static function($seq)use($matrix):float{$cost=0.0;for($i=1;$i<count($seq);$i++)$cost+=$matrix[$seq[$i-1]][$seq[$i]];return $cost;};
        $recommendedMeters=$matrixCost($recommended['sequence']);
        $manualMeters=$manualSolution?$matrixCost($manualSolution['sequence']):null;
        if($manualMeters!==null&&$manualMeters<$recommendedMeters){
            $algorithm=$recommended['algorithm'];$recommended=$manualSolution;$recommended['algorithm']=$algorithm;
            $recommendedMeters=$manualMeters;
        }
        $recommendation=['stops'=>array_map(fn($i)=>$nodes[$i],$recommended['sequence']),
            'distance_km'=>is_finite($recommendedMeters)?round($recommendedMeters/1000,3):null,
            'manual_distance_km'=>$manualMeters!==null&&is_finite($manualMeters)?round($manualMeters/1000,3):null,
            'saving_km'=>$manualMeters!==null&&is_finite($manualMeters)&&is_finite($recommendedMeters)?round(max(0,$manualMeters-$recommendedMeters)/1000,3):null,
            'manual_valid'=>$manualError===null,'manual_error'=>$manualError,'matrix_source'=>$matrixSource,
            'algorithm'=>$recommended['algorithm']];

        $ordered=array_map(fn($i)=>$nodes[$i],$solution['sequence']);
        $labels=[];foreach($ordered as $position=>&$stop){$id=$stop['order_id'];if(!isset($labels[$id]))$labels[$id]=count($labels)+1;$stop['n']=$labels[$id];$stop['sequence']=$position+1;}unset($stop);
        $geometry=['type'=>'LineString','coordinates'=>array_column($ordered,'point')];
        $distance=0.0;$estimatedPast=false;for($i=1;$i<count($solution['sequence']);$i++){
            $leg=$matrix[$solution['sequence'][$i-1]][$solution['sequence'][$i]];
            if(!is_finite($leg)){$leg=self::haversine($ordered[$i-1]['point'],$ordered[$i]['point']);$estimatedPast=true;}
            $distance+=$leg;
        }
        $routingSource=$matrixSource==='osrm'?'osrm_table':'haversine';
        if($estimatedPast)$routingSource='haversine';
        if(count($ordered)>1){
            try{
                $data=$this->json('https://router.project-osrm.org/route/v1/driving/'.implode(';',array_map(fn($s)=>implode(',',$s['point']),$ordered)).'?overview=full&geometries=geojson&steps=false&continue_straight=false');
                $route=$data['routes'][0]??[];$coords=$route['geometry']['coordinates']??[];
                if(($route['geometry']['type']??'')!=='LineString'||count($coords)<2||!isset($route['distance'])||!is_numeric($route['distance'])||$route['distance']<0)throw new RuntimeException('Invalid road geometry.');
                foreach($coords as $p)if(count($p)!==2||!is_numeric($p[0])||!is_numeric($p[1])||abs($p[0])>180||abs($p[1])>90)throw new RuntimeException('Invalid road coordinates.');
                $geometry=$route['geometry'];$distance=(float)$route['distance'];$routingSource='osrm_route';
            }catch(Throwable $e){/* Keep the matrix distance and visibly mark a schematic line. */}
        }
        return ['stops'=>$ordered,'geometry'=>$geometry,'distance_km'=>round($distance/1000,3),
            'matrix_source'=>$matrixSource,'routing_source'=>$routingSource,'algorithm'=>$solution['algorithm'],
            'recommendation'=>$recommendation,'manual_order_ids'=>$manualOrderIds,'selection_mode'=>$manualOrderIds===null?'recommended':'manual',
            'optimal_for_matrix'=>$solution['algorithm']==='exact','peak_weight_kg'=>$solution['peak_weight_kg'],
            'peak_volume_m3'=>$solution['peak_volume_m3'],'completed_count'=>$fixedCount];
    }

    /** Validate a courier-selected sequence without silently replacing it. */
    private function validateSequence(array $nodes,array $sequence,array $capacity,int $fixedCount): array
    {
        $w=(float)($capacity['reserved_weight_kg']??0);$v=(float)($capacity['reserved_volume_m3']??0);
        $peakW=$w;$peakV=$v;$picked=[];
        foreach($sequence as $position=>$i){
            $stop=$nodes[$i];$id=$stop['order_id'];
            if($stop['kind']==='pickup'){$picked[$id]=true;$w+=$stop['weight_kg'];$v+=$stop['volume_m3'];}
            else{if(empty($picked[$id]))throw new DomainException('Every pickup must precede its delivery.');$w-=$stop['weight_kg'];$v-=$stop['volume_m3'];}
            if($position>=$fixedCount&&($w>$capacity['max_weight_kg']+1e-6||$v>$capacity['max_vol_m3']+1e-6))throw new DomainException('Your selected sequence exceeds vehicle capacity. Use the recommended sequence or choose another vehicle.');
            $peakW=max($peakW,$w);$peakV=max($peakV,$v);
        }
        return ['sequence'=>$sequence,'algorithm'=>'courier_selected','peak_weight_kg'=>$peakW,'peak_volume_m3'=>$peakV];
    }

    /** Exact branch-and-bound with state dominance for <=6 orders; feasible NN + reinsertion above that. */
    public function solve(array $nodes,array $matrix,array $capacity,int $fixedCount=0): array
    {
        $n=count($nodes);if(!$n)return ['sequence'=>[],'algorithm'=>'exact','peak_weight_kg'=>0.0,'peak_volume_m3'=>0.0];
        $maxW=(float)$capacity['max_weight_kg'];$maxV=(float)$capacity['max_vol_m3'];
        $baseW=(float)($capacity['reserved_weight_kg']??0);$baseV=(float)($capacity['reserved_volume_m3']??0);
        $pickups=[];$deliveries=[];
        foreach($nodes as $i=>$s){
            if(!in_array($s['kind'],['pickup','dropoff'],true)||(float)$s['weight_kg']<0||(float)$s['volume_m3']<0)throw new DomainException('Invalid route stop.');
            $key=(string)$s['order_id'];
            if($s['kind']==='pickup'){if(isset($pickups[$key]))throw new DomainException('Duplicate pickup.');$pickups[$key]=$i;}
            else{if(isset($deliveries[$key]))throw new DomainException('Duplicate delivery.');$deliveries[$key]=$i;}
        }
        foreach($deliveries as $key=>$i)if(!isset($pickups[$key]))throw new DomainException('A delivery must have its pickup.');
        foreach($pickups as $key=>$i)if(!isset($deliveries[$key]))throw new DomainException('A pickup must have its delivery.');
        $full=(1<<$n)-1;$initialMask=(1<<$fixedCount)-1;$initialW=$baseW;$initialV=$baseV;
        for($i=0;$i<$fixedCount;$i++){
            $s=$nodes[$i];if($s['kind']==='dropoff'&&$pickups[(string)$s['order_id']]>=$i)throw new DomainException('Completed delivery precedes its pickup.');
            $sign=$s['kind']==='pickup'?1:-1;$initialW+=$sign*(float)$s['weight_kg'];$initialV+=$sign*(float)$s['volume_m3'];
        }
        if($maxW<=0||$maxV<=0||$initialW>$maxW+1e-6||$initialV>$maxV+1e-6)throw new DomainException('The current onboard load exceeds vehicle capacity.');
        $next=static function(int $mask,int $last,float $w,float $v)use($nodes,$n,$pickups,$matrix,$maxW,$maxV):array{
            $out=[];foreach($nodes as $i=>$s){
                if($mask&(1<<$i))continue;
                if($s['kind']==='dropoff'&&!($mask&(1<<$pickups[(string)$s['order_id']])))continue;
                $sign=$s['kind']==='pickup'?1:-1;$nw=$w+$sign*(float)$s['weight_kg'];$nv=$v+$sign*(float)$s['volume_m3'];
                $d=$last<0?0.0:$matrix[$last][$i];
                if($nw< -1e-6||$nv< -1e-6||$nw>$maxW+1e-6||$nv>$maxV+1e-6||!is_finite($d))continue;
                $out[]=['i'=>$i,'w'=>$nw,'v'=>$nv,'d'=>$d];
            }
            usort($out,fn($a,$b)=>$a['d']<=>$b['d']?:$a['i']<=>$b['i']);return $out;
        };
        $cost=static function(array $seq)use($matrix,$fixedCount):float{
            $c=0.0;for($j=max(1,$fixedCount);$j<count($seq);$j++)$c+=$matrix[$seq[$j-1]][$seq[$j]];return $c;
        };
        $valid=static function(array $seq)use($nodes,$pickups,$baseW,$baseV,$maxW,$maxV,$fixedCount):bool{
            $mask=0;$w=$baseW;$v=$baseV;foreach($seq as $position=>$i){$s=$nodes[$i];if($s['kind']==='dropoff'&&!($mask&(1<<$pickups[(string)$s['order_id']])))return false;
                $sign=$s['kind']==='pickup'?1:-1;$w+=$sign*$s['weight_kg'];$v+=$sign*$s['volume_m3'];$mask|=1<<$i;
                if($position>=$fixedCount&&($w>$maxW+1e-6||$v>$maxV+1e-6||$w< -1e-6||$v< -1e-6))return false;
            }return true;
        };
        $prefix=$fixedCount?range(0,$fixedCount-1):[];$last=$fixedCount-1;$best=[];$bestCost=INF;
        // Trying each admissible first stop avoids a poor arbitrary depot when no current position exists.
        $starts=$next($initialMask,$last,$initialW,$initialV);
        if($initialMask===$full){$best=$prefix;$bestCost=0;}
        foreach($starts as $start){
            $seq=$prefix;$mask=$initialMask;$w=$initialW;$v=$initialV;$current=$last;$step=$start;
            while($step){$i=$step['i'];$seq[]=$i;$mask|=1<<$i;$w=$step['w'];$v=$step['v'];$current=$i;
                $choices=$next($mask,$current,$w,$v);$step=$choices[0]??null;}
            if($mask===$full&&$cost($seq)<$bestCost){$best=$seq;$bestCost=$cost($seq);}
        }
        $orderCount=count($pickups);$exact=$orderCount<=6;
        if($exact){
            $memo=[];$incoming=[];
            for($i=0;$i<$n;$i++){$incoming[$i]=INF;for($j=0;$j<$n;$j++)if($i!==$j)$incoming[$i]=min($incoming[$i],$matrix[$j][$i]);if(!is_finite($incoming[$i]))$incoming[$i]=0;}
            $visit=function(int $mask,int $current,float $w,float $v,float $distance,array $seq)use(&$visit,&$memo,&$best,&$bestCost,$full,$next,$incoming,$n):void{
                if($distance>=$bestCost-1e-8)return;
                if($mask===$full){$best=$seq;$bestCost=$distance;return;}
                $key=$mask.':'.$current;if(isset($memo[$key])&&$memo[$key]<=$distance)return;$memo[$key]=$distance;
                $bound=0.0;$largest=0.0;for($i=0;$i<$n;$i++)if(!($mask&(1<<$i))){$bound+=$incoming[$i];$largest=max($largest,$incoming[$i]);}
                if($current<0)$bound-=$largest; // The first stop of an open path has no incoming edge.
                if($distance+$bound>=$bestCost-1e-8)return;
                foreach($next($mask,$current,$w,$v)as$step){$path=$seq;$path[]=$step['i'];$visit($mask|(1<<$step['i']),$step['i'],$step['w'],$step['v'],$distance+$step['d'],$path);}
            };
            $visit($initialMask,$last,$initialW,$initialV,0.0,$prefix);
        }elseif($best){
            for($pass=0;$pass<25;$pass++){
                $improved=false;
                for($i=$fixedCount;$i<$n&&!$improved;$i++)for($j=$fixedCount;$j<$n;$j++){
                    if($i===$j)continue;$trial=$best;$node=array_splice($trial,$i,1)[0];array_splice($trial,$j,0,[$node]);
                    if(!$valid($trial))continue;$candidate=$cost($trial);
                    if($candidate<$bestCost-1e-8){$best=$trial;$bestCost=$candidate;$improved=true;break;}
                }
                if(!$improved)break;
            }
        }
        if(!$best)throw new DomainException('No reachable pickup/delivery sequence fits the vehicle capacity.');
        $w=$baseW;$v=$baseV;$peakW=$initialW;$peakV=$initialV;
        foreach($best as $position=>$i){$s=$nodes[$i];$sign=$s['kind']==='pickup'?1:-1;$w+=$sign*$s['weight_kg'];$v+=$sign*$s['volume_m3'];if($position>=$fixedCount){$peakW=max($peakW,$w);$peakV=max($peakV,$v);}}
        return ['sequence'=>$best,'algorithm'=>$exact?'exact':'nearest_neighbor_reinsertion','peak_weight_kg'=>round($peakW,3),'peak_volume_m3'=>round($peakV,6)];
    }
}
