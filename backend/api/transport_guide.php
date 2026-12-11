<?php
require_once __DIR__.'/../bll/TransportGuideService.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){header('Allow: GET');http_response_code(405);exit;}
    $id=filter_var($_GET['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!$id)throw new InvalidArgumentException('Invalid order ID.');
    $guide=(new TransportGuideService())->load($id);$o=$guide['order'];$payment=$guide['payment'];
}catch(Throwable $e){
    $code=$e instanceof DomainException?404:($e instanceof InvalidArgumentException?400:(in_array($e->getCode(),[401,403],true)?$e->getCode():500));
    http_response_code($code);header('Content-Type: text/plain; charset=utf-8');
    if($code===500)error_log('Transport guide: '.$e->getMessage());
    echo $code===500?'Could not generate the transport guide. Please try again.':$e->getMessage();exit;
}
header('Content-Type: text/html; charset=utf-8');
function h($value): string{return htmlspecialchars((string)($value??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function value($value): string{return $value===null||$value===''?'Not recorded':h($value);}
function number($value,int $decimals=2): string{return $value===null?'Not recorded':h(number_format((float)$value,$decimals,'.',','));}
function dateLabel($date): string{if(!$date)return 'Not recorded';return h((new DateTimeImmutable($date,new DateTimeZone('Europe/Lisbon')))->format('d M Y, H:i'));}
function label($text): string{return value($text?ucwords(str_replace('_',' ',$text)):null);}
$issued=new DateTimeImmutable('now',new DateTimeZone('Europe/Lisbon'));
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>TrustPort · GT-ORD-<?=h($id)?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#e5efe8;color:#182b2d;font:13px/1.45 Arial,sans-serif}.toolbar{max-width:210mm;margin:20px auto;text-align:right}.toolbar button{border:0;border-radius:28px;background:#083e43;color:white;padding:13px 22px;font:inherit;font-weight:bold;cursor:pointer}.document{max-width:210mm;margin:0 auto 30px;background:white;padding:14mm;box-shadow:0 3px 20px #0001}header{display:flex;justify-content:space-between;gap:20px;border-bottom:3px solid #13866d;padding-bottom:14px}.brand{font-size:29px;font-weight:bold;color:#083e43}h1{font-size:19px;margin:6px 0}h2{font-size:12px;text-transform:uppercase;letter-spacing:.5px;color:#083e43;border-bottom:1px solid #dce5df;padding-bottom:5px;margin:19px 0 8px}.meta{text-align:right;font-size:11px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:8px 24px}.field{overflow-wrap:anywhere}.field b{display:block;font-size:11px;color:#526b64}table{width:100%;border-collapse:collapse;font-size:11px;margin:8px 0}th,td{text-align:left;padding:7px 5px;border-bottom:1px solid #dce5df;vertical-align:top;overflow-wrap:anywhere}th{background:#edf4ef}.totals{background:#f4f8f5;padding:9px;font-size:12px}.note{font-size:10px;color:#526b64}.signatures{display:grid;grid-template-columns:1fr 1fr;gap:30px;margin-top:35px}.signature{border-top:1px solid #526b64;padding-top:6px;min-height:44px}footer{margin-top:20px;font-size:10px;color:#526b64;border-top:1px solid #dce5df;padding-top:8px}
@page{size:A4;margin:12mm}@media print{body{background:white;font-size:11px}.toolbar{display:none}.document{max-width:none;padding:0;margin:0;box-shadow:none}h2{margin-top:13px}header,.grid,.totals,.signatures,tr{break-inside:avoid}thead{display:table-header-group}h2{break-after:avoid}.note{font-size:9px}table{font-size:10px}th,td{padding:5px}footer{margin-top:12px}}@media screen and (max-width:600px){.document{padding:20px}.toolbar{margin:12px}header{flex-wrap:wrap}.meta{text-align:left}.grid{gap:10px}.cargo{overflow-x:auto}table{min-width:560px}}
</style></head><body>
<div class="toolbar"><button type="button" onclick="window.print()">Print / Save as PDF</button></div>
<main class="document">
<header><div><div class="brand">TrustPort</div><h1>Transport Guide (Guia de Transporte)</h1><div>GT-ORD-<?=h($id)?></div></div><div class="meta">Issued: <?=h($issued->format('d M Y, H:i T'))?><br>Order: ORD-<?=h($id)?><br>Status: <?=label($o['order_status'])?><?php if($o['courier_phase']):?><br>Stage: <?=label($o['courier_phase'])?><?php endif?><br>Created: <?=dateLabel($o['created_at'])?></div></header>
<section><h2>Client / Sender</h2><div class="grid">
<div class="field"><b>Name</b><?=value($o['client_name'])?><?php if($o['client_company']):?><br><?=h($o['client_company'])?><?php endif?></div><div class="field"><b>NIF</b><?=value($o['client_nif'])?></div>
<div class="field"><b>Email</b><?=value($o['client_email'])?></div><div class="field"><b>Phone</b><?=value($o['client_phone'])?></div></div></section>
<section><h2>Transport details</h2><div class="grid">
<div class="field"><b>Pickup</b><?=value($o['pickup_address'])?></div><div class="field"><b>Destination</b><?=value($o['dropoff_address'])?></div>
<div class="field"><b>Estimated order distance</b><?=number($o['distance_km'])?><?= $o['distance_km']!==null?' km':''?></div><div class="field"><b>Service</b><?=label($o['service_type'])?></div>
<div class="field"><b>Scheduled pickup</b><?=dateLabel($o['pickup_at'])?></div><div class="field"><b>Expected delivery</b><?=dateLabel($o['expected_delivery_time'])?></div>
<?php if($o['requested_delivery_at']):?><div class="field"><b>Requested delivery date</b><?=dateLabel($o['requested_delivery_at'])?></div><?php endif?></div></section>
<section><h2>Assigned carrier &amp; vehicle</h2><div class="grid">
<div class="field"><b>Courier</b><?= $o['courier_user_id']?value($o['courier_name']):'Not assigned'?></div><div class="field"><b>Contact</b><?=value($o['courier_phone'])?></div>
<div class="field"><b>Carrier</b><?= $o['courier_user_id']?($o['company_id']?value($o['company_name']):'Independent'):'Not assigned'?><?php if($o['company_id']):?><br>Company NIF: <?=value($o['nif_company'])?><?php endif?></div>
<div class="field"><b>Vehicle / registration</b><?=value(trim(($o['brand']??'').' '.($o['model']??'')))?> / <?=value($o['license_plate'])?></div>
<div class="field"><b>Route</b><?= $o['route_id']?'RT-'.h($o['route_id']):'Not assigned'?></div></div></section>
<section><h2>Cargo / goods</h2><div class="cargo"><table><thead><tr><th>Item / description</th><th>Qty</th><th>Volume / unit (m³)</th><th>Weight / unit (kg)</th><th>Total weight (kg)</th><th>Volumetric (kg)</th><th>Chargeable (kg)</th></tr></thead><tbody>
<?php foreach($guide['items'] as $item):?><tr><td>#<?=h($item['product_id'])?> <?=value($item['description'])?></td><td><?=h($item['quantity'])?></td><td><?=number($item['volume_m3'],3)?></td><td><?=number($item['weight_kg'])?></td><td><?=number($item['total_weight'])?></td><td><?=number($item['volumetric_weight'])?></td><td><?=number($item['chargeable_weight'])?></td></tr><?php endforeach?>
<?php if(!$guide['items']):?><tr><td colspan="7">No goods recorded.</td></tr><?php endif?></tbody></table></div>
<div class="totals">Declared weight: <?=number($guide['declared_weight'])?> kg · <?= $o['actual_weight_kg']!==null?'Measured':'Declared (not yet weighed)'?> weight: <?=number($guide['actual_weight'])?> kg<br>Total volume: <?=number($guide['volume'],3)?> m³ · Volumetric weight: <?=number($guide['volumetric_weight'])?> kg · Chargeable weight: <?=number($guide['chargeable_weight'])?> kg</div>
<p class="note">Volumetric weight = volume × 200 kg/m³. Chargeable order weight = maximum of actual/declared weight and volumetric weight. Item weights are declared; weighing is recorded for the complete order. Individual length, width and height are not recorded in the product database.</p></section>
<section><h2>Financial / payment summary</h2><div class="grid"><div class="field"><b>Order total</b>€ <?=number($o['price'])?></div><div class="field"><b>Payment status</b><?=label($payment['payment_status']??null)?></div><div class="field"><b>Payment method</b><?=value(['card'=>'Card','mbway'=>'MB WAY','paypal'=>'PayPal','multibanco'=>'Multibanco'][$payment['payment_method']??'']??null)?></div><div class="field"><b>Payment date</b><?=dateLabel($payment['paid_at']??null)?></div></div></section>
<section><h2>Signatures / validation</h2><div class="signatures"><div class="signature">Pickup signature<br>Name: ____________________<br>Date / time: ____________________</div><div class="signature">Delivery signature<br>Name: ____________________<br>Date / time: ____________________</div></div></section>
<footer>TrustPort · GT-ORD-<?=h($id)?> · Generated from the current order record. All dates in Europe/Lisbon.</footer>
</main></body></html>
