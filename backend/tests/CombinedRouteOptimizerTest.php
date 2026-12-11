<?php
require_once __DIR__.'/../bll/CombinedRouteOptimizer.php';
function demand(bool $ok,string $why): void {if(!$ok)throw new RuntimeException($why);}
function stops(int $count,float $weight=2): array {
    $out=[];for($i=0;$i<$count;$i++)foreach(['pickup','dropoff']as$j=>$kind)$out[]=['order_id'=>$i+1,'order'=>'ORD-'.($i+1),'kind'=>$kind,'point'=>[-8+$i*.01+$j*.002,40+$i*.01+$j*.003],'weight_kg'=>$weight,'volume_m3'=>1,'completed'=>false];return $out;
}
function distance(array $seq,array $m,int $fixed=0): float {$c=0;for($i=max(1,$fixed);$i<count($seq);$i++)$c+=$m[$seq[$i-1]][$seq[$i]];return $c;}
function feasible(array $nodes,array $seq,float $maxW,float $maxV): void {
    $picked=[];$delivered=[];$w=$v=0;foreach($seq as$i){$s=$nodes[$i];$id=$s['order_id'];if($s['kind']==='pickup'){demand(!isset($picked[$id]),'Duplicate pickup');$picked[$id]=1;$sign=1;}else{demand(isset($picked[$id])&&!isset($delivered[$id]),'Delivery before pickup');$delivered[$id]=1;$sign=-1;}$w+=$sign*$s['weight_kg'];$v+=$sign*$s['volume_m3'];demand($w<= $maxW+1e-6&&$v<=$maxV+1e-6&&$w>=-1e-6&&$v>=-1e-6,'Capacity violation');}demand(count($seq)===count($nodes),'Missing stop');
}
// Exhaustive independent enumeration, without memoization or lower bounds.
function brute(array $nodes,array $matrix,float $maxW,float $maxV): float {
    $best=INF;$n=count($nodes);
    $visit=function(array $path,array $used,array $aboard,float $w,float $v,float $cost)use(&$visit,&$best,$n,$nodes,$matrix,$maxW,$maxV){
        if(count($path)===$n){$best=min($best,$cost);return;}
        foreach($nodes as$i=>$s){if(isset($used[$i]))continue;$pickup=$s['kind']==='pickup';$id=$s['order_id'];if(!$pickup&&!isset($aboard[$id]))continue;
            $nw=$w+($pickup?1:-1)*$s['weight_kg'];$nv=$v+($pickup?1:-1)*$s['volume_m3'];if($nw>$maxW||$nv>$maxV)continue;
            $next=$used;$next[$i]=true;$load=$aboard;if($pickup)$load[$id]=true;else unset($load[$id]);$p=$path;$p[]=$i;
            $visit($p,$next,$load,$nw,$nv,$cost+($path?$matrix[end($path)][$i]:0));
        }
    };$visit([],[],[],0,0,0);return $best;
}
$optimizer=new CombinedRouteOptimizer();mt_srand(812);
for($test=0;$test<24;$test++){
    $n=1+$test%4;$nodes=stops($n,3);$m=[];for($i=0;$i<2*$n;$i++){for($j=0;$j<2*$n;$j++)$m[$i][$j]=$i===$j?0:mt_rand(1,1000);}
    $cap=['max_weight_kg'=>6,'max_vol_m3'=>2];$result=$optimizer->solve($nodes,$m,$cap);
    feasible($nodes,$result['sequence'],6,2);
    demand(abs(distance($result['sequence'],$m)-brute($nodes,$m,6,2))<1e-7,'Exact solver differs from exhaustive optimum');
}
echo "24 directed distance matrices match exhaustive optimal solutions.\n";
$nodes=stops(2,6);$m=[[0,10,1,20],[10,0,10,1],[1,20,0,10],[20,1,10,0]];
$result=$optimizer->solve($nodes,$m,['max_weight_kg'=>10,'max_vol_m3'=>2]);feasible($nodes,$result['sequence'],10,2);
demand($result['peak_weight_kg']===6.0,'Orders must be interleaved when their sum exceeds capacity');
$nodes[0]['completed']=true;$nodes[0]['completed_at']='2026-12-11 10:00:00';
$result=$optimizer->solve($nodes,$m,['max_weight_kg'=>10,'max_vol_m3'=>2],1);
demand($result['sequence'][0]===0&&$result['sequence'][1]===1,'Fixed pickup/initial onboard load not respected');
echo "Capacity interleaving and a fixed completed pickup verified.\n";
foreach([6,9]as$n){$nodes=stops($n);$m=[];foreach($nodes as$i=>$a)foreach($nodes as$j=>$b)$m[$i][$j]=$i===$j?0:abs($i-$j)*10+(($i+$j)%4);$t=microtime(true);$result=$optimizer->solve($nodes,$m,['max_weight_kg'=>6,'max_vol_m3'=>3]);feasible($nodes,$result['sequence'],6,3);demand($result['algorithm']===($n===6?'exact':'nearest_neighbor_reinsertion'),'Wrong algorithm');echo $n.' orders: '.$result['algorithm'].' verified in '.round(microtime(true)-$t,3)."s.\n";}
$calls=['table'=>0,'route'=>0];$nodes=stops(2);
$request=static function(string $url)use(&$calls){$service=str_contains($url,'/table/')?'table':'route';$calls[$service]++;if($service==='table')throw new RuntimeException('Offline table');$parts=explode('/',parse_url($url,PHP_URL_PATH));$points=array_map(fn($p)=>array_map('floatval',explode(',',$p)),end($parts)?explode(';',end($parts)):[]);return ['code'=>'Ok','routes'=>[['distance'=>12345,'geometry'=>['type'=>'LineString','coordinates'=>$points]]]];};
$result=(new CombinedRouteOptimizer($request))->optimizeCombinedRoute($nodes,['max_weight_kg'=>10,'max_vol_m3'=>4]);
demand($calls===['table'=>1,'route'=>1]&&$result['matrix_source']==='haversine'&&$result['routing_source']==='osrm_route'&&$result['distance_km']===12.345,'Fallback or request count incorrect');
$offline=new CombinedRouteOptimizer(static function($url){throw new RuntimeException('Offline');});$result=$offline->optimizeCombinedRoute($nodes,['max_weight_kg'=>10,'max_vol_m3'=>4]);
demand($result['routing_source']==='haversine'&&$result['distance_km']>0,'Full outage must produce a labelled estimate');
echo "Single Table + Route calls, matrix fallback and full outage estimates verified.\n";

// A recommendation must never silently replace a valid courier selection.
$matrix=[[0,10,1,1],[10,0,10,1],[1,1,0,10],[1,1,10,0]];
$mock=static function($url)use($matrix){
    if(str_contains($url,'/table/'))return ['code'=>'Ok','distances'=>$matrix];
    $path=parse_url($url,PHP_URL_PATH);$points=array_map(fn($p)=>array_map('floatval',explode(',',$p)),explode(';',substr($path,strrpos($path,'/')+1)));
    return ['code'=>'Ok','routes'=>[['distance'=>21000,'geometry'=>['type'=>'LineString','coordinates'=>$points]]]];
};
$nodes=stops(2);$cap=['max_weight_kg'=>10,'max_vol_m3'=>4];$planner=new CombinedRouteOptimizer($mock);
$manual=$planner->optimizeCombinedRoute($nodes,$cap,[2,1]);
demand(array_column($manual['stops'],'order_id')===[2,2,1,1],'Courier selection was overwritten');
demand($manual['selection_mode']==='manual'&&$manual['recommendation']['saving_km']>0,'Missing recommendation/savings');
demand($manual['geometry']['coordinates']===array_column($manual['stops'],'point'),'Geometry is not in the applied stop order');
$recommended=$planner->optimizeCombinedRoute($nodes,$cap);
demand($recommended['selection_mode']==='recommended'&&$recommended['algorithm']==='exact','Explicit recommendation not applied');
$nodes[0]['completed']=true;
$manual=$planner->optimizeCombinedRoute($nodes,$cap,[2,1]);
demand($manual['stops'][0]['order_id']===1&&$manual['stops'][0]['completed'],'Completed pickup moved');
$limited=$planner->optimizeCombinedRoute($nodes,['max_weight_kg'=>3,'max_vol_m3'=>4],[2,1]);
demand(!$limited['recommendation']['manual_valid']&&$limited['recommendation']['manual_error'],'Unsafe manual sequence accepted');
echo "Manual choice, optional savings recommendation, matching geometry and completed stops verified.\n";
