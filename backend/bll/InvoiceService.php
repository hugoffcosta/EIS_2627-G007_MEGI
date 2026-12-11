<?php
require_once __DIR__.'/TransportGuideService.php';

/** Customer invoice data; all monetary reconciliation is performed in cents. */
class InvoiceService
{
    public static function cents($amount): int
    {
        if(!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D',(string)$amount,$m))throw new RuntimeException('Invalid recorded payment amount.',409);
        return ($m[1]==='-'?-1:1)*((int)$m[2]*100+(int)str_pad($m[3]??'',2,'0'));
    }
    public static function vatBreakdown(int $gross): array
    {
        $net=intdiv($gross*100+61,123);
        return ['net_cents'=>$net,'vat_cents'=>$gross-$net,'total_cents'=>$gross];
    }
    public function load(int $id): array
    {
        $session=AuthService::requireRole('client');
        if($id<1)throw new InvalidArgumentException('Invalid order ID.');
        $db=Database::getConnection();
        // Check ownership before disclosing the order state or loading personal data.
        $q=$db->prepare('SELECT o.order_status,o.pricing_setting_id,cp.address,cp.postal_code FROM orders o JOIN client_profile cp ON cp.client_id=o.client_id WHERE o.order_id=? AND cp.user_id=?');$q->execute([$id,$session['user_id']??0]);$row=$q->fetch();
        if(!$row)throw new RuntimeException('Order not found or access denied.',403);
        if($row['order_status']!=='delivered')throw new RuntimeException('Invoices are only available for completed deliveries.',409);
        $guide=(new TransportGuideService())->load($id);
        $q=$db->prepare("SELECT payment_id,payment_type,payment_method,payment_status,transaction_reference,paid_at,courier_amount,comission_amount FROM payment WHERE order_id=? AND payment_status='approved' ORDER BY payment_id");$q->execute([$id]);$payments=$q->fetchAll();
        $total=0;$orderTotal=0;$rtoTotal=0;$hasOrder=false;
        foreach($payments as &$payment){
            if($payment['courier_amount']===null||$payment['comission_amount']===null)throw new RuntimeException('The settled payment amount is missing. Please contact support.',409);
            $payment['amount_cents']=self::cents($payment['courier_amount'])+self::cents($payment['comission_amount']);$total+=$payment['amount_cents'];
            if($payment['payment_type']==='order'){$hasOrder=true;$orderTotal+=$payment['amount_cents'];}else $rtoTotal+=$payment['amount_cents'];
        }unset($payment);
        if(!$hasOrder||$total<0)throw new RuntimeException('No settled order payment is available for this invoice.',409);
        $q=$db->prepare("SELECT (SELECT MIN(created_at) FROM order_event WHERE order_id=? AND phase='picked_up') AS picked_up_at,
            COALESCE((SELECT submitted_at FROM proof_of_delivery WHERE order_id=?),
            (SELECT MAX(created_at) FROM order_event WHERE order_id=? AND phase='completed'),
            (SELECT MAX(r.completed_at) FROM route_order ro JOIN route r ON r.route_id=ro.route_id WHERE ro.order_id=? AND r.route_status='completed')) AS delivered_at");$q->execute([$id,$id,$id,$id]);$dates=$q->fetch();
        if(!$dates['delivered_at'])throw new RuntimeException('The delivery completion date is missing. Please contact support.',409);
        $pricing=null;
        if($row['pricing_setting_id']){$q=$db->prepare('SELECT fee_base,rate_km,rate_kg,express_multiplier FROM pricing_settings WHERE setting_id=?');$q->execute([$row['pricing_setting_id']]);$pricing=$q->fetch()?:null;}
        $costs=[];
        if($pricing){
            $base=(float)$pricing['fee_base'];$distance=(float)$guide['order']['distance_km']*(float)$pricing['rate_km'];
            // Pricing at booking uses declared cargo, not a subsequent courier weighing.
            $bookingWeight=max($guide['declared_weight'],$guide['volumetric_weight']);$weight=$bookingWeight*(float)$pricing['rate_kg'];
            $costs[]=['label'=>'Base transport fee','cents'=>(int)round($base*100)];
            $costs[]=['label'=>'Road distance: '.$guide['order']['distance_km'].' km × €'.$pricing['rate_km'].'/km','cents'=>(int)round($distance*100)];
            $costs[]=['label'=>'Chargeable booking weight: '.number_format($bookingWeight,2,'.','').' kg × €'.$pricing['rate_kg'].'/kg','cents'=>(int)round($weight*100)];
            if($guide['order']['service_type']==='express')$costs[]=['label'=>'Express supplement (×'.$pricing['express_multiplier'].')','cents'=>(int)round(($base+$distance+$weight)*((float)$pricing['express_multiplier']-1)*100)];
            $difference=$orderTotal-array_sum(array_column($costs,'cents'));
            if($difference!==0)$costs[]=['label'=>'Recorded payment / tariff reconciliation','cents'=>$difference];
        }else $costs[]=['label'=>'Transport service — historical tariff breakdown not recorded','cents'=>$orderTotal];
        if($rtoTotal)$costs[]=['label'=>'Approved additional transport / RTO payments','cents'=>$rtoTotal];
        $issuer=$db->query('SELECT legal_name,address,nif,support_email FROM invoice_issuer WHERE issuer_id=1')->fetch();
        return $guide+['client_address'=>$row['address'],'client_postal_code'=>$row['postal_code'],'issuer'=>$issuer?:[],
            'number'=>'INV-'.substr($dates['delivered_at'],0,4).'-'.$id,'dates'=>$dates,'payments'=>$payments,'costs'=>$costs,'historical_pricing_available'=>$pricing!==null]+self::vatBreakdown($total);
    }
}
