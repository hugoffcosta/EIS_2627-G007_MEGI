<?php
require_once __DIR__.'/AuthService.php';
require_once __DIR__.'/../dal/PricingDAL.php';

class AdminDashboardService
{
    private function percent(float $value,float $total):float {return $total>0?round($value/$total*100,1):0.0;}
    private function change(float $current,float $previous):float {return $previous>0?round(($current-$previous)/$previous*100,1):0.0;}

    public function saveSalary(array $data):void
    {
        AuthService::requireRole('admin');$id=filter_var($data['staff_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$salary=$data['monthly_salary']??null;
        if(!$id||!is_numeric($salary)||!is_finite((float)$salary)||(float)$salary<0||(float)$salary>9999999999.99||abs((float)$salary*100-round((float)$salary*100))>0.00001)throw new InvalidArgumentException('Enter a valid monthly salary with at most two decimal places.');
        $q=Database::getConnection()->prepare('UPDATE staff_profile sp JOIN user u ON u.user_id=sp.user_id SET sp.monthly_salary=? WHERE sp.staff_id=? AND sp.approval_status=\'approved\' AND u.account_status=\'active\' AND u.closed_at IS NULL');$q->execute([number_format((float)$salary,2,'.',''),$id]);
    }

    public function metrics(string $period='month'):array
    {
        AuthService::requireRole('admin');
        if(!in_array($period,['today','week','month'],true))throw new InvalidArgumentException('Invalid period.');
        $now=new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon'));
        $month=$now->modify('first day of this month')->setTime(0,0);
        $start=$period==='month'?$month:($period==='today'?$now->setTime(0,0):$now->modify('-6 days')->setTime(0,0));
        $end=$now->modify('+1 second');
        $previousStart=$period==='month'?$month->modify('-1 month'):$start->modify($period==='today'?'-1 day':'-7 days');
        $db=Database::getConnection();$db->beginTransaction();
        try{
            $pricing=(new PricingDAL())->current();
            if(!$pricing)throw new RuntimeException('Pricing settings are not configured.');
            $commission=(float)$pricing['platform_commission_percent'];
            $client=$db->query("SELECT COUNT(*) AS active FROM client_profile cp JOIN user u ON u.user_id=cp.user_id WHERE cp.account_status='active' AND cp.closed_at IS NULL AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL")->fetch();
            $q=$db->prepare("SELECT SUM(u.created_at>=? AND u.created_at<?) AS current_count,SUM(u.created_at>=? AND u.created_at<?) AS previous_count FROM user u JOIN client_profile cp ON cp.user_id=u.user_id");$q->execute([$month->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s'),$month->modify('-1 month')->format('Y-m-d H:i:s'),$month->format('Y-m-d H:i:s')]);$growth=$q->fetch();
            $couriers=$db->query("SELECT COUNT(*) AS total,COALESCE(SUM(cp.is_available=1 OR EXISTS(SELECT 1 FROM route r JOIN route_order ro ON ro.route_id=r.route_id JOIN orders o ON o.order_id=ro.order_id WHERE r.courier_id=cp.courier_id AND r.route_status IN ('initiated','in_progress') AND o.order_status IN ('assigned','in_transit','failed','rto'))),0) AS on_duty FROM courier_profile cp JOIN user u ON u.user_id=cp.user_id LEFT JOIN company c ON c.company_id=cp.company_id WHERE cp.approval_status='approved' AND cp.account_status='active' AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL AND (cp.company_id IS NULL OR (c.approval_status='approved' AND c.account_status='active' AND c.blocked_at IS NULL AND c.closed_at IS NULL))")->fetch();
            $staff=$db->query("SELECT sp.staff_id,COALESCE(sp.monthly_salary,0) AS monthly_salary,u.created_at,sp.approved_at FROM staff_profile sp JOIN user u ON u.user_id=sp.user_id WHERE sp.approval_status='approved' AND u.account_status='active' AND u.closed_at IS NULL AND u.blocked_at IS NULL")->fetchAll();
            $pending=(int)$db->query("SELECT COUNT(*) FROM staff_profile sp JOIN user u ON u.user_id=sp.user_id WHERE sp.approval_status='pending' AND u.account_status='pending' AND u.closed_at IS NULL AND u.blocked_at IS NULL")->fetchColumn();
            $payrollCents=array_sum(array_map(fn($s)=>(int)round((float)$s['monthly_salary']*100),$staff));
            $q=$db->prepare("SELECT o.order_id,o.order_status,pod.submitted_at,o.expected_delivery_time,
              EXISTS(SELECT 1 FROM route_order ro JOIN route r ON r.route_id=ro.route_id JOIN sos_incident s ON s.route_id=r.route_id WHERE ro.order_id=o.order_id AND r.route_status IN ('initiated','in_progress') AND s.status IN ('open','in_progress')) AS alert,
              EXISTS(SELECT 1 FROM route_order ro JOIN sos_incident s ON s.route_id=ro.route_id WHERE ro.order_id=o.order_id AND s.delivery_outlook='can_complete_delayed') AS was_delayed
              FROM orders o LEFT JOIN proof_of_delivery pod ON pod.order_id=o.order_id WHERE o.created_at>=? AND o.created_at<?");$q->execute([$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')]);$orders=$q->fetchAll();
            $distribution=['started'=>0,'progress'=>0,'completed'=>0,'canceled'=>0];$completed=$onTime=0;
            foreach($orders as $o){
                $status=$o['order_status'];
                if($status==='delivered'&&$o['submitted_at']){$completed++;if($o['expected_delivery_time']?$o['submitted_at']<=$o['expected_delivery_time']:!$o['alert']&&!$o['was_delayed'])$onTime++;}
                $key=$o['alert']||in_array($status,['cancelled','failed','rto','returned'],true)?'canceled':($status==='delivered'?'completed':(in_array($status,['pending','paid'],true)?'started':'progress'));
                $distribution[$key]++;
            }
            $percentages=[];foreach($distribution as $key=>$count)$percentages[$key]=['count'=>$count,'percent'=>$this->percent($count,count($orders))];
            // Every receipt is counted once. Archived receipts preserve cash history after a record is removed.
            $receipts=$db->query("SELECT a.payment_id,a.order_id,a.paid_at,a.amount_cents,a.courier_amount,a.comission_amount,o.platform_commission_percent FROM client_payment_archive a LEFT JOIN orders o ON o.order_id=a.order_id WHERE a.payment_status='approved'
              UNION ALL SELECT p.payment_id,p.order_id,p.paid_at,ROUND(COALESCE(p.courier_amount+p.comission_amount,IF(p.payment_type='rto',o.rto_fee,o.price))*100),p.courier_amount,p.comission_amount,o.platform_commission_percent FROM payment p JOIN orders o ON o.order_id=p.order_id WHERE p.payment_status='approved' AND NOT EXISTS(SELECT 1 FROM client_payment_archive a WHERE a.payment_id=p.payment_id)")->fetchAll();
            $costs=$db->query('SELECT cost_date,amount FROM operating_cost')->fetchAll();
            $summary=function(DateTimeImmutable $from,DateTimeImmutable $until)use($receipts,$commission,$staff,$costs):array{
                $gross=$courier=$fees=$expenses=0;$ids=[];
                foreach($receipts as $r){if(!$r['paid_at']||$r['paid_at']<$from->format('Y-m-d H:i:s')||$r['paid_at']>=$until->format('Y-m-d H:i:s'))continue;
                    $amount=(int)$r['amount_cents'];$gross+=$amount;$ids[$r['order_id']]=true;
                    $fee=$r['comission_amount']!==null?(int)round((float)$r['comission_amount']*100):(int)round($amount*(float)($r['platform_commission_percent']??$commission)/100);
                    $fees+=$fee;$courier+=$r['courier_amount']!==null?(int)round((float)$r['courier_amount']*100):$amount-$fee;
                }
                foreach($costs as $c)if($c['cost_date']>=$from->format('Y-m-d')&&$c['cost_date']<$until->format('Y-m-d H:i:s'))$expenses+=(int)round((float)$c['amount']*100);
                // Current recorded salaries; charge only staff already registered in that month.
                $salary=0;foreach($staff as $s)if(($s['approved_at']??$s['created_at'])<$until->format('Y-m-d H:i:s'))$salary+=(int)round((float)$s['monthly_salary']*100);
                return ['gross'=>$gross,'courier'=>$courier,'fees'=>$fees,'payroll'=>$salary,'expenses'=>$expenses,'count'=>count($ids),'average'=>count($ids)?$gross/count($ids):0];
            };
            $current=$summary($start,$end);$previous=$summary($previousStart,$start);
            $thisMonth=$summary($month,$end);$lastMonth=$summary($month->modify('-1 month'),$month);
            $months=[];$scale=0;
            for($i=3;$i>=0;$i--){$from=$month->modify("-$i months");$until=$i===0?$end:$from->modify('+1 month');$m=$summary($from,$until);$totalCost=$m['courier']+$m['payroll']+$m['expenses'];$scale=max($scale,$m['gross'],$totalCost);$months[]=['month'=>$from->format('Y-m'),'label'=>$from->format('M'),'revenue'=>$m['gross']/100,'costs'=>$totalCost/100];}
            foreach($months as &$m){$m['revenue_height']=$this->percent($m['revenue']*100,$scale);$m['costs_height']=$this->percent($m['costs']*100,$scale);}unset($m);
            $fleet=$db->query("SELECT vt.type_name,COUNT(*) AS total,
              SUM(v.operational_status IN ('available','in_use') AND v.blocked_at IS NULL) AS active,
              SUM(v.operational_status IN ('available','in_use') AND v.blocked_at IS NULL AND NOT EXISTS(SELECT 1 FROM route_vehicle rv JOIN route r ON r.route_id=rv.route_id JOIN sos_incident s ON s.route_id=r.route_id WHERE rv.vehicle_id=v.vehicle_id AND rv.end_time IS NULL AND r.route_status IN ('initiated','in_progress') AND s.status IN ('open','in_progress'))) AS operational
              FROM vehicle v JOIN vehicle_type vt ON vt.type_name=v.type_name LEFT JOIN company c ON c.company_id=v.company_id
              WHERE v.approval_status='approved' AND v.deleted_at IS NULL AND (v.company_id IS NOT NULL AND c.approval_status='approved' AND c.account_status='active' AND c.blocked_at IS NULL AND c.closed_at IS NULL OR v.company_id IS NULL AND EXISTS(SELECT 1 FROM courier_vehicle cv JOIN courier_profile cp ON cp.courier_id=cv.courier_id JOIN user u ON u.user_id=cp.user_id WHERE cv.vehicle_id=v.vehicle_id AND cv.is_active=1 AND cp.approval_status='approved' AND cp.removed_at IS NULL AND cp.blocked_at IS NULL AND cp.account_status='active' AND u.account_status='active' AND u.closed_at IS NULL AND (cp.company_id IS NULL OR EXISTS(SELECT 1 FROM company parent WHERE parent.company_id=cp.company_id AND parent.account_status='active' AND parent.closed_at IS NULL AND parent.blocked_at IS NULL)))) GROUP BY vt.type_name")->fetchAll();
            $categories=[];$operational=0;$fleetTotal=0;$fleetActive=0;
            foreach($fleet as $v){$fleetTotal+=(int)$v['total'];$fleetActive+=(int)$v['active'];$operational+=(int)$v['operational'];if((int)$v['active']>0)$categories[]=['type'=>$v['type_name'],'count'=>(int)$v['active']];}
            $q=$db->prepare('SELECT COUNT(*) FROM route WHERE accepted_at>=? AND accepted_at<?');$q->execute([$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')]);$routeCount=(int)$q->fetchColumn();
            $result=['period'=>$period,'generated_at'=>$now->format(DATE_ATOM),'core'=>['active_clients'=>(int)$client['active'],'clients_growth'=>$this->change((float)$growth['current_count'],(float)$growth['previous_count']),'couriers_on_duty'=>(int)$couriers['on_duty'],'courier_availability'=>$this->percent((float)$couriers['on_duty'],(float)$couriers['total']),'staff_count'=>count($staff),'pending_staff'=>$pending,'orders_count'=>count($orders),'routes_count'=>$routeCount,'on_time_percent'=>$this->percent($onTime,$completed)],
              'financial'=>['revenue'=>$current['gross']/100,'revenue_growth'=>$this->change($thisMonth['gross'],$lastMonth['gross']),'average_order_value'=>round($current['average']/100,2),'average_difference'=>round(($current['average']-$previous['average'])/100,2),'payroll'=>$payrollCents/100,'platform_revenue'=>$current['fees']/100,'operating_costs'=>$current['expenses']/100,'net_margin'=>$this->percent($current['fees']-$current['payroll']-$current['expenses'],$current['gross']),'commission_percent'=>$commission],
              'statuses'=>$percentages,'months'=>$months,'fleet'=>['categories'=>$categories,'efficiency'=>$this->percent($operational,$fleetTotal),'total'=>$fleetActive],
              'notes'=>['financial'=>'Costs include courier shares, current recorded monthly salaries and recorded operating expenses.','zero_comparison'=>'Growth is 0.0% when the previous period has no records.']];
            $db->commit();return $result;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
}
