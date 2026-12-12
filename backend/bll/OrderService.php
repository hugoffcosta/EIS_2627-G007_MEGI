<?php
/**
 * Camada de Lógica de Negócio (BLL) - encomendas do cliente.
 *
 * Regras do enunciado (secção 5, "Courier Order Pricing Model"):
 *   Peso volumétrico (kg) = Volume (m3) x 200
 *   Peso faturável (kg)   = MAX(peso real total, peso volumétrico total)
 *   Base = Fee_base + distancia OSRM x Rate_km + peso taxavel x Rate_kg.
 *   Standard = Base x 1,0; Express = Base x multiplicador configurado.
 *   Tarifas e comissao sao definidas pelo administrador em pricing_settings.
 *
 * A distância é a distância por ESTRADA entre origem e destino, pedida pelo servidor
 * à API OSRM (OpenStreetMap). O preço é sempre calculado aqui, no servidor:
 * o valor mostrado no browser é só uma pré-visualização e nunca é aceite do cliente.
 * A encomenda fica gravada como 'pending' (por pagar) até o pagamento (WP1).
 */

require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/../dal/CategoryDAL.php';
require_once __DIR__ . '/../dal/ArchiveDAL.php';
require_once __DIR__ . '/AuthService.php';

class OrderService
{
    private const VOLUMETRIC_FACTOR = 200;   // 1 m3 = 200 kg (enunciado, secção 5.1)
    private const OSRM_URL = 'https://router.project-osrm.org/route/v1/driving/';
    private const SERVICE_MAP = ['standard' => 'standard', 'express' => 'express', 'priority' => 'express'];

    private OrderDAL $orders;
    private CategoryDAL $categories;

    public function __construct()
    {
        $this->orders     = new OrderDAL();
        $this->categories = new CategoryDAL();
    }

    // ------------------------------------------------------------------
    // PREÇO (pré-visualização, sem gravar)
    // ------------------------------------------------------------------

    /** Calcula a distância e o preço de uma encomenda, sem a gravar. */
    public function quote(array $data): array
    {
        AuthService::requireRole('client');
        $order = $this->validate($data, false);
        return $this->price($order);
    }

    // ------------------------------------------------------------------
    // CRIAR ENCOMENDA
    // ------------------------------------------------------------------

    /** Valida, calcula o preço no servidor e grava a encomenda com os produtos (estado 'pending'). */
    public function create(array $data): array
    {
        $session  = AuthService::requireRole('client');
        $clientId = (int) $session['client_id'];

        $order = $this->validate($data, true);
        $quote = $this->price($order);

        Database::beginTransaction();
        try {
            $guard=Database::getConnection()->prepare('SELECT closed_at FROM user WHERE user_id=? FOR UPDATE');$guard->execute([(int)$session['user_id']]);$account=$guard->fetch();
            if(!$account||$account['closed_at']!==null)throw new DomainException('This account has been closed.');

            $orderId = $this->orders->createOrder([
                'client_id'              => $clientId,
                'pickup_address'         => $order['pickup_address'],
                'dropoff_address'        => $order['dropoff_address'],
                'origin_lat'             => $order['origin'][0],
                'origin_long'            => $order['origin'][1],
                'dest_lat'               => $order['dest'][0],
                'dest_long'              => $order['dest'][1],
                'pickup_at'              => $order['pickup_at'],
                'requested_delivery_at'  => $order['requested_delivery_at'],
                'expected_delivery_time' => $order['expected_delivery_time'],
                'distance_km'            => $quote['distance_km'],
                'service_type'           => $order['service_type'],
                'price'                  => $quote['price'],
                'pricing_setting_id'     => $quote['pricing_setting_id'],
                'platform_commission_percent' => $quote['platform_commission_percent'],
                'notes'                  => $order['notes'],
            ]);
            foreach ($order['products'] as $product) {
                $this->orders->addProduct($orderId, $clientId, $product);
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return ['order_id' => $orderId, 'status' => 'pending',
                'pickup_at' => $order['pickup_at'],
                'expected_delivery_time' => $order['expected_delivery_time']] + $quote;
    }

    // ------------------------------------------------------------------
    // LISTAR E CANCELAR (cada cliente só vê e mexe nas suas encomendas)
    // ------------------------------------------------------------------

    /** Encomendas do cliente autenticado, com os produtos e os totais. */
    public function listMine(): array
    {
        $session = AuthService::requireRole('client');
        $rows = $this->orders->findByClient((int) $session['client_id']);

        foreach ($rows as &$row) {
            $row = $row + $this->orders->findMetadata((int) $row['order_id']);
            $row['events'] = $this->orders->findEvents((int) $row['order_id']);
            $row['products'] = $this->orders->findProducts((int) $row['order_id']);
            $weight = $volume = 0.0;
            foreach ($row['products'] as $p) {
                $weight += (float) $p['weight_kg'] * (int) $p['quantity'];
                $volume += (float) $p['volume_m3'] * (int) $p['quantity'];
            }
            $row['total_weight_kg'] = round($weight, 3);
            $row['total_volume_m3'] = round($volume, 4);
        }
        unset($row);
        return $rows;
    }

    public function fleet(): array
    {
        $session = AuthService::requireRole('courier');
        return array_map(static fn(array $v): array => [
            'vehicle_id' => (int) $v['vehicle_id'], 'license_plate' => $v['license_plate'],
            'brand' => $v['brand'], 'model' => $v['model'],
            'approval_status' => $v['approval_status'], 'operational_status' => $v['operational_status'],
            'max_weight_kg' => (float) $v['max_weight_kg'], 'max_vol_m3' => (float) $v['max_vol_m3'],
        ], $this->orders->findFleet((int) $session['courier_id']));
    }

    public function courierOrders(): array
    {
        $session = AuthService::requireRole('courier');
        $rows = $this->orders->findByCourier((int) $session['courier_id']);
        $scheduled=array_fill_keys($this->orders->findScheduledOrderIds((int)$session['courier_id']),true);
        foreach ($rows as &$row) {
            $id = (int) $row['order_id'];
            $row['schedule_eligible']=isset($scheduled[$id]);
            $row += $this->orders->findMetadata($id);
            // WP5: o estafeta só sabe que a encomenda tem código; o código em si é do destinatário
            $row['has_delivery_code'] = !empty($row['delivery_code']);
            unset($row['delivery_code']);
            $row['events'] = $this->orders->findEvents($id);
            $products = $this->orders->findProducts($id);
            $row['origin_lng'] = $row['origin_long'];
            $row['dest_lng'] = $row['dest_long'];
            $row['total_weight_kg'] = $row['total_volume_m3'] = 0;
            $cargo = [];
            foreach ($products as $p) {
                $row['total_weight_kg'] += (float) $p['weight_kg'] * (int) $p['quantity'];
                $row['total_volume_m3'] += (float) $p['volume_m3'] * (int) $p['quantity'];
                $cargo[] = $p['quantity'] . ' x ' . $p['description'];
            }
            $row['cargo'] = implode(', ', $cargo);
        }
        unset($row);
        require_once __DIR__.'/RouteOptimizationService.php';
        $planned=[];$optimizer=new RouteOptimizationService();
        foreach($rows as &$row){
            $routeId=(int)($row['route_id']??0);
            if(!$routeId||isset($planned[$routeId])||!in_array($row['order_status'],['assigned','in_transit','failed','rto'],true))continue;
            $planned[$routeId]=true;
            try{$plan=$optimizer->optimizeRoute($routeId);if($plan)$row['route_plan']=$plan;}
            catch(DomainException $e){$row['route_optimization_error']=$e->getMessage();}
        }
        unset($row);
        return $rows;
    }

    /** Estatísticas do estafeta a partir das entregas concluídas na base de dados. */
    public function courierStatistics(): array
    {
        $session = AuthService::requireRole('courier');
        $deliveries = [];
        foreach ($this->orders->findCourierDeliveries((int) $session['courier_id']) as $row) {
            $price = (float) $row['price'];
            $percent = (float) ($row['platform_commission_percent'] ?? 20);
            // O estafeta recebe a parte gravada quando o pagamento foi aprovado.
            $earnings = $row['courier_amount'] !== null
                ? (float) $row['courier_amount']
                : round($price * (100 - $percent) / 100, 2);
            $earnings = round($earnings + (float) ($row['rto_courier_amount'] ?? 0), 2);
            $deliveries[] = [
                'order_id' => (int) $row['order_id'],
                'delivered_at' => str_replace(' ', 'T', (string) $row['delivered_at']),
                'distance_km' => $row['distance_km'] === null ? 0.0 : (float) $row['distance_km'],
                'earnings' => $earnings,
                'vehicle_id' => $row['vehicle_id'] === null ? null : (int) $row['vehicle_id'],
                'vehicle' => trim(implode(' · ', array_filter([$row['vehicle_name'], $row['license_plate']]))),
                'rating' => $row['score'] === null ? null : (int) $row['score'],
            ];
        }
        require_once __DIR__.'/../dal/RatingDAL.php';
        return ['deliveries' => $deliveries,'rating_summary'=>(new RatingDAL())->summary((int)$session['courier_id'])];
    }

    public function staffClientPayments(): array
    {
        AuthService::requireRole('staff');
        $rows = $this->orders->findStaffClientPayments();
        foreach ($rows as &$payment) {
            // Use the amounts fixed on approval, not today's tariffs or commission rate.
            $hasSplit = $payment['courier_amount'] !== null && $payment['comission_amount'] !== null;
            $payment['amount'] = $hasSplit
                ? (round((float) $payment['courier_amount'] * 100) + round((float) $payment['comission_amount'] * 100)) / 100
                : (float) ($payment['payment_type'] === 'rto' ? $payment['rto_fee'] : $payment['order_price']);
            $payment['courier_amount'] = $payment['courier_amount'] === null ? null : (float) $payment['courier_amount'];
            $payment['comission_amount'] = $payment['comission_amount'] === null ? null : (float) $payment['comission_amount'];
        }
        unset($payment);
        return ['payments' => $rows] + $this->monthlyPayouts();
    }

    private function monthlyPayouts(?array $eligible = null): array
    {
        $groups = [];
        foreach ($eligible ?? $this->orders->findCompletedPayoutOrders() as $order) {
            $key = $order['period'] . '-' . $order['courier_id'];
            if (!isset($groups[$key])) $groups[$key] = ['key' => $key, 'period' => $order['period'],
                'courier_id' => (int) $order['courier_id'], 'courier_name' => $order['courier_name'],
                'company_name' => $order['company_name'], 'gross_cents' => 0, 'fee_cents' => 0, 'net_cents' => 0,
                'commission_percent' => null, 'orders' => [], 'status' => 'Pending'];
            $gross = $order['courier_amount'] !== null && $order['comission_amount'] !== null
                ? (int) round((float) $order['courier_amount'] * 100) + (int) round((float) $order['comission_amount'] * 100)
                : (int) round((float) $order['price'] * 100);
            // The platform fee is the split saved when the payment was approved; older rows
            // without a split use the commission percentage stored on the order itself.
            $percent = (float) ($order['platform_commission_percent'] ?? 20);
            $fee = $order['comission_amount'] !== null
                ? (int) round((float) $order['comission_amount'] * 100)
                : (int) round($gross * $percent / 100);
            $groups[$key]['commission_percent'] = $groups[$key]['commission_percent'] === null || $groups[$key]['commission_percent'] === $percent
                ? $percent : 'mixed';
            // WP4: an approved RTO fee is paid with the order, split the same way.
            $rtoGross = (int) round((float) ($order['rto_courier_amount'] ?? 0) * 100) + (int) round((float) ($order['rto_comission_amount'] ?? 0) * 100);
            $rtoFee = (int) round((float) ($order['rto_comission_amount'] ?? 0) * 100);
            $gross += $rtoGross;
            $fee += $rtoFee;
            $groups[$key]['gross_cents'] += $gross;
            $groups[$key]['fee_cents'] += $fee;
            $groups[$key]['net_cents'] += $gross - $fee;
            $groups[$key]['orders'][] = ['order_id' => (int) $order['order_id'], 'submitted_at' => $order['submitted_at'],
                'service_type' => $order['service_type'], 'gross_cents' => $gross, 'fee_cents' => $fee, 'net_cents' => $gross - $fee, 'commission_percent' => $percent, 'rto_cents' => $rtoGross];
        }
        $ledgers = [];
        foreach ($groups as $group) {
            $period = $group['period'];
            if (!isset($ledgers[$period])) $ledgers[$period] = ['period' => $period, 'fee_cents' => 0, 'order_count' => 0, 'couriers' => []];
            $ledgers[$period]['fee_cents'] += $group['fee_cents'];
            $ledgers[$period]['order_count'] += count($group['orders']);
            $ledgers[$period]['couriers'][] = ['courier_id' => $group['courier_id'], 'courier_name' => $group['courier_name'], 'fee_cents' => $group['fee_cents']];
        }
        // Settling a courier's net balance does not erase the platform's earned fee.
        foreach ((new ArchiveDAL())->payouts() as $paid) {
            $period=$paid['period'];
            if (!isset($ledgers[$period])) $ledgers[$period]=['period'=>$period,'fee_cents'=>0,'order_count'=>0,'couriers'=>[]];
            $ledgers[$period]['fee_cents']+=(int)$paid['fee_cents'];
            $ledgers[$period]['order_count']+=count($paid['orders']);
            $found=false;
            foreach($ledgers[$period]['couriers'] as &$courier) if((int)$courier['courier_id']===(int)$paid['courier_id']){$courier['fee_cents']+=(int)$paid['fee_cents'];$found=true;break;}
            unset($courier);
            if(!$found)$ledgers[$period]['couriers'][]=['courier_id'=>(int)$paid['courier_id'],'courier_name'=>$paid['courier_name'],'fee_cents'=>(int)$paid['fee_cents']];
        }
        return ['payouts' => array_values($groups), 'ledgers' => array_values($ledgers)];
    }

    public function processPayout(array $data): array
    {
        $staff=AuthService::requireRole('staff');
        $courierId=filter_var($data['courier_id']??null,FILTER_VALIDATE_INT);
        $period=$data['period']??'';$expected=$data['expected_net_cents']??null;$ids=$data['order_ids']??null;
        if(!$courierId||!is_string($period)||!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period)||!is_int($expected)||$expected<0||!is_array($ids)||!$ids)throw new InvalidArgumentException('Invalid payout selection.');
        foreach($ids as $id)if(!is_int($id)||$id<1)throw new InvalidArgumentException('Invalid order selection.');
        sort($ids);$db=Database::getConnection();$db->beginTransaction();
        try{
            $lock=$db->prepare('SELECT courier_id FROM courier_profile WHERE courier_id=? FOR UPDATE');$lock->execute([$courierId]);
            if(!$lock->fetch())throw new DomainException('Courier not found.');
            $eligible=$this->orders->findCompletedPayoutOrders($courierId,$period,true);
            $groups=$this->monthlyPayouts($eligible)['payouts'];$group=$groups[0]??null;
            $current=$group?array_column($group['orders'],'order_id'):[];sort($current);
            if(!$group||$group['net_cents']!==$expected||$current!==$ids)throw new DomainException('This payout changed or was already processed. Refresh the list and try again.');
            $id=(new ArchiveDAL())->recordPayout($group,(int)$staff['staff_id'],$this->courierNow());
            $db->commit();return ['payout_id'=>$id,'net_cents'=>$group['net_cents']];
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    public function staffArchive(): array
    {
        AuthService::requireRole('staff');$archive=new ArchiveDAL();
        return ['completed'=>$archive->completed(),'profiles'=>$archive->profiles(),'vehicles'=>$archive->vehicles(),
            'inbound'=>$archive->inbound(),'outbound'=>$archive->payouts()];
    }

    public function submitPod(int $orderId, array $files, array $data): void
    {
        AuthService::requireRole('courier');
        $photo = $this->podImage($files['photo'] ?? null);
        $signature = $this->podImage($files['signature'] ?? null);
        if (!$photo && !$signature) throw new InvalidArgumentException('Add a delivery photo or signature.');
        $pickup = null;
        if (!empty($data['pickup_point_name']) || !empty($data['pickup_point_reason'])) {
            $pickup = ['name' => trim((string) ($data['pickup_point_name'] ?? '')), 'reason' => trim((string) ($data['pickup_point_reason'] ?? ''))];
            if (!$pickup['name'] || mb_strlen($pickup['name']) > 160 || !$pickup['reason'] || mb_strlen($pickup['reason']) > 1000) throw new InvalidArgumentException('Enter a valid pickup point name and reason.');
        }
        $code = trim((string) ($data['delivery_code'] ?? ''));   // WP5: código dado pelo destinatário
        $this->updateStatus($orderId, 'completed', compact('photo', 'signature', 'pickup', 'code'));
    }

    private function podImage(?array $file): ?array
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Could not upload the POD image.');
        $size = filesize($file['tmp_name']);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!$size || $size > 5 * 1024 * 1024 || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !getimagesize($file['tmp_name'])) throw new InvalidArgumentException('Use a valid JPG, PNG or WebP image up to 5 MB.');
        $content = file_get_contents($file['tmp_name']);
        if ($content === false) throw new RuntimeException('Could not read the POD image.', 500);
        return compact('content', 'mime');
    }

    public function pod(int $orderId): array
    {
        AuthService::startSession();
        $role = $_SESSION['role'] ?? '';
        if (!$role) throw new RuntimeException('Not authenticated.', 401);
        AuthService::requireRole($role);
        $order = $this->orders->lockOrder($orderId);
        $owner = $this->orders->findMetadata($orderId);
        if (!$order || !($role === 'staff' || $role === 'admin'
            || ($role === 'courier' && (int) ($owner['courier_id'] ?? 0) === (int) $_SESSION['courier_id'])
            || ($role === 'client' && (int) $order['client_id'] === (int) $_SESSION['client_id']))) throw new RuntimeException('Access denied.', 403);
        return $this->orders->findPod($orderId) ?? [];
    }

    public function statusOptions(): array
    {
        AuthService::requireRole('courier');
        return $this->orders->statusOptions();
    }

    /** Persist an SOS or return its assignment to the paid dispatch queue. */
    public function incidentAction(array $data, bool $requeue = false, bool $continue = false): void
    {
        $staffDecision = $requeue || $continue;
        $session = AuthService::requireRole($staffDecision ? 'staff' : 'courier');
        $id = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$id) throw new InvalidArgumentException('Choose a valid order.');
        $category = $data['category'] ?? '';
        $types = ['Vehicle issue'=>'breakdown','Delivery delay'=>'other','Damaged parcel'=>'other','Other'=>'other'];
        if (!$staffDecision && (!is_string($category) || !isset($types[$category]) || !is_string($data['address'] ?? null) || trim($data['address']) === '' || mb_strlen($data['address']) > 500 || !is_string($data['description'] ?? null) || trim($data['description']) === '' || mb_strlen($data['description']) > 3000)) throw new InvalidArgumentException('Enter the incident type, location and description.');
        $outlook = $data['delivery_outlook'] ?? null;
        if (!$staffDecision && (!is_string($outlook) || !in_array($outlook,['can_complete','can_complete_delayed','cannot_complete'],true))) throw new InvalidArgumentException('Choose whether you can complete this order.');
        $db = Database::getConnection(); $db->beginTransaction();
        try {
            $order = $this->orders->lockOrder($id);
            if (!$order || !in_array($order['order_status'], ['assigned','in_transit','failed','rto'], true) || $this->orders->findPod($id)) throw new DomainException('This order is no longer an active delivery.');
            $stmt = $db->prepare("SELECT r.* FROM route r JOIN route_order ro ON ro.route_id=r.route_id WHERE ro.order_id=? AND r.route_status IN ('initiated','in_progress') ORDER BY r.route_id DESC LIMIT 1 FOR UPDATE");
            $stmt->execute([$id]); $route=$stmt->fetch();
            if (!$route || (!$staffDecision && (int)$route['courier_id'] !== (int)$session['courier_id'])) throw new DomainException('This order is not assigned to you or has already been reallocated.');
            $stmt=$db->prepare("SELECT incident_id FROM sos_incident WHERE route_id=? AND status IN ('open','in_progress') FOR UPDATE");$stmt->execute([$route['route_id']]);$incident=$stmt->fetch();
            if (!$staffDecision) {
                if ($incident) throw new DomainException('An SOS is already open for this delivery.');
                $stmt=$db->prepare('INSERT INTO sos_incident(route_id,incident_type,incident_description,incident_address,delivery_outlook) VALUES (?,?,?,?,?)');
                $stmt->execute([$route['route_id'],$types[$category],$category . "\n" . $data['description'],$data['address'],$outlook]);
                if ($outlook === 'can_complete_delayed') $this->notifyIncidentClient((int)$order['client_id'], 'delivery_delay', "Order ORD-$id is expected to be delayed. The courier has reported that they can complete the delivery with a delay. The TrustPort team is monitoring the situation.");
            } else {
                if (!$incident) throw new DomainException('This delivery has no open SOS.');
                if (isset($data['incident_id']) && (int)$data['incident_id'] !== (int)$incident['incident_id']) throw new DomainException('The SOS changed. Refresh the list before choosing an action.');
                $stmt=$db->prepare('SELECT COUNT(*) FROM route_order WHERE route_id=?');$stmt->execute([$route['route_id']]);
                if ((int)$stmt->fetchColumn() !== 1) throw new DomainException('This route contains multiple orders and requires individual dispatch review.');
                $at=$this->courierNow();
                $stmt=$db->prepare("UPDATE sos_incident SET status='resolved',resolved_at=?,staff_id=?,resolution_action=? WHERE incident_id=? AND status IN ('open','in_progress')");$stmt->execute([$at,$session['staff_id'],$requeue?'return_to_pending':'continue_delivery',$incident['incident_id']]);
                if ($requeue) {
                $stmt=$db->prepare("UPDATE route SET route_status='cancelled',completed_at=? WHERE route_id=?");$stmt->execute([$at,$route['route_id']]);
                $stmt=$db->prepare('UPDATE route_vehicle SET end_time=? WHERE route_id=? AND end_time IS NULL');$stmt->execute([$at,$route['route_id']]);
                $stmt=$db->prepare("UPDATE orders SET order_status='paid',courier_phase=NULL,status_updated_at=? WHERE order_id=?");$stmt->execute([$at,$id]);
                $this->notifyIncidentClient((int)$order['client_id'], 'delivery_reallocation', "Order ORD-$id encountered an unexpected issue and will be assigned to a new courier. TrustPort is arranging the reassignment.");
                // The paid state makes this order available again without charging the client again.
                }
            }
            $db->commit();
        } catch (Throwable $e) { if($db->inTransaction())$db->rollBack(); throw $e; }
    }

    private function notifyIncidentClient(int $clientId, string $type, string $message): void
    {
        $stmt=Database::getConnection()->prepare('SELECT user_id FROM client_profile WHERE client_id=?');$stmt->execute([$clientId]);
        $userId=$stmt->fetchColumn();
        if (!$userId) throw new DomainException('Client account not found.');
        (new UserDAL())->createNotification((int)$userId,null,$type,$message);
    }

    public function clientNotifications(?array $change = null): array
    {
        $session=AuthService::requireRole('client');$db=Database::getConnection();
        if ($change !== null) {
            $action=$change['operation']??'';$ids=$change['ids']??null;
            if (!in_array($action,['read','dismiss'],true)||!is_array($ids)||count($ids)>1000) throw new InvalidArgumentException('Invalid notification update.');
            foreach($ids as $id)if(!is_int($id)||$id<1)throw new InvalidArgumentException('Invalid notification ID.');
            if ($ids) {
                $column=$action==='read'?'read_at':'dismissed_at';
                $stmt=$db->prepare("UPDATE notification_center SET $column=COALESCE($column,NOW()) WHERE user_id=? AND notification_id IN (".implode(',',array_fill(0,count($ids),'?')).')');
                $stmt->execute(array_merge([(int)$session['user_id']],$ids));
            }
        }
        $stmt=$db->prepare('SELECT notification_id,type,message,created_at,read_at FROM notification_center WHERE user_id=? AND dismissed_at IS NULL ORDER BY notification_id DESC');$stmt->execute([(int)$session['user_id']]);
        return $stmt->fetchAll();
    }

    public function courierIncidents(): array
    {
        $session=AuthService::requireRole('courier');
        return $this->orders->incidentHistory((int)$session['courier_id']);
    }

    public function staffOperations(): array
    {
        AuthService::requireRole('staff');
        $products = [];
        foreach ($this->orders->findStaffOperationProducts() as $product) $products[$product['order_id']][] = $product;
        $incidents=[];
        foreach ($this->orders->incidentHistory() as $incident) $incidents[$incident['order_id']][]=$incident;
        $awaiting = $ongoing = [];
        foreach ($this->orders->findStaffOperations() as $order) {
            $assigned = $order['courier_id'] !== null && $order['vehicle_id'] !== null;
            // Unpaid bookings and unassigned RTOs are not ready for dispatch.
            if (!$assigned && !in_array($order['order_status'], ['paid', 'assigned'], true)) continue;
            $order['products'] = $products[$order['order_id']] ?? [];
            $order['sos_history'] = $incidents[$order['order_id']] ?? [];
            if ($assigned) $ongoing[] = $order;
            else $awaiting[] = $order;
        }
        return ['awaiting' => $awaiting, 'ongoing' => $ongoing, 'status_options' => $this->orders->statusOptions()];
    }

    public function accept(int $orderId, int $vehicleId): void
    {
        $session = AuthService::requireRole('courier');
        $courierId = (int) $session['courier_id'];
        $account = (new UserDAL())->findCourierAccount((int) $session['user_id']);
        if (!$account || $account['approval_status'] !== 'approved') {
            throw new DomainException('Only approved couriers can accept orders.');
        }
        Database::beginTransaction();
        try {
            $db=Database::getConnection();
            if($account['company_id']!==null){
                $guard=$db->prepare('SELECT account_status,blocked_at,closed_at FROM company WHERE company_id=? FOR UPDATE');$guard->execute([$account['company_id']]);$parent=$guard->fetch();
                if(!$parent||$parent['account_status']!=='active'||$parent['blocked_at']!==null||$parent['closed_at']!==null)throw new DomainException('Your company is blocked or inactive.');
            }
            $guard=$db->prepare('SELECT courier_id,company_id,blocked_at FROM courier_profile WHERE courier_id=? FOR UPDATE');$guard->execute([$courierId]);$profile=$guard->fetch();
            $guard=$db->prepare('SELECT closed_at,account_status,blocked_at FROM user WHERE user_id=? FOR UPDATE');$guard->execute([(int)$session['user_id']]);$user=$guard->fetch();
            if(!$profile||$profile['company_id']!==$account['company_id']||$profile['blocked_at']!==null||!$user||$user['closed_at']!==null||$user['account_status']!=='active'||$user['blocked_at']!==null)throw new DomainException('This courier account is blocked or inactive.');

            $order = $this->orders->lockOrder($orderId);
            if (!$order || $order['order_status'] !== 'paid') {
                throw new DomainException('This order is no longer available.');
            }
            $metadata = $this->orders->findMetadata($orderId);
            if (($metadata['payment_status'] ?? '') !== 'approved') {
                throw new DomainException('This order has not been paid.');
            }
            // Only the courier holding the current, unexpired priority offer can accept.
            require_once __DIR__ . '/DispatchService.php';
            (new DispatchService())->acceptOffer($orderId, $courierId, $order['service_type']);
            $vehicle = $this->orders->lockVehicle($vehicleId);
            $allowed = array_column($this->orders->findFleet($courierId), 'vehicle_id');
            if (!$vehicle || !in_array($vehicleId, array_map('intval', $allowed), true)
                || $vehicle['approval_status'] !== 'approved'
                || !in_array($vehicle['operational_status'], ['available', 'in_use'], true)) {
                throw new DomainException('Choose an approved vehicle assigned to you or your company.');
            }
            $load = $this->orders->findVehicleLoad($vehicleId);
            foreach ($this->orders->findProducts($orderId) as $p) {
                $load['weight'] += (float) $p['weight_kg'] * (int) $p['quantity'];
                $load['volume'] += (float) $p['volume_m3'] * (int) $p['quantity'];
            }
            if ($load['weight'] > (float) $vehicle['max_weight_kg'] + 0.000001
                || $load['volume'] > (float) $vehicle['max_vol_m3'] + 0.000001) {
                throw new DomainException('This vehicle has insufficient remaining capacity.');
            }
            $this->orders->assign($orderId, $courierId, $vehicleId, $this->courierNow());
            // WP5: código aleatório para o destinatário (notificação + ficheiro .txt)
            require_once __DIR__ . '/DeliveryCodeService.php';
            (new DeliveryCodeService())->generate($orderId);
            Database::commit();
        } catch (Throwable $e) { Database::rollBack(); throw $e; }
    }

    private function courierNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
    }

    public function updateStatus(int $orderId, string $phase, ?array $proof = null): void
    {
        $session = AuthService::requireRole('courier');
        $options = $this->orders->statusOptions();
        $statuses = array_column($options, 'lifecycle_status', 'code');
        if (!isset($statuses[$phase])) throw new InvalidArgumentException('Choose a valid order status.');
        Database::beginTransaction();
        try {
            $order = $this->orders->lockOrder($orderId);
            $metadata = $this->orders->findMetadata($orderId);
            if (!$order || (int) ($metadata['courier_id'] ?? 0) !== (int) $session['courier_id']) {
                throw new DomainException('This order is not assigned to you.');
            }
            if ($order['courier_phase'] === $phase) { Database::commit(); return; }
            if (!in_array($order['order_status'], ['assigned', 'in_transit'], true)) {
                throw new DomainException('This order can no longer be updated.');
            }
            $ranks = array_column($options, 'sort_order', 'code');
            if ($phase !== 'cancelled' && $ranks[$phase] < ($ranks[$order['courier_phase'] ?? 'initiated'] ?? 0)) {
                throw new DomainException('The order cannot return to an earlier status.');
            }
            // Both recipient and pickup-point PODs use this single completion gate.
            if ($phase === 'completed' && $order['service_type'] === 'standard') {
                if (empty($order['expected_delivery_time'])) throw new DomainException('A valid expected delivery time is required.');
                if ($order['expected_delivery_time'] > $this->courierNow()) throw new DomainException('Standard delivery cannot be completed before the earliest delivery time.');
            }
            $at = $this->courierNow();
            if ($phase === 'completed') {
                if (!$proof) throw new DomainException('Submit the proof of delivery to complete this order.');
                // WP5: sem o código certo do destinatário, a encomenda não fica entregue
                require_once __DIR__ . '/DeliveryCodeService.php';
                (new DeliveryCodeService())->verify($order, (string) ($proof['code'] ?? ''), $proof['pickup'] !== null, $at);
                $this->orders->storePod($orderId, $proof['photo'], $proof['signature'], $at, $proof['pickup']);
            }
            $this->orders->updateCourierStatus($orderId, (int) $session['courier_id'], $phase, $statuses[$phase], $at);
            if(!empty($metadata['route_id'])){
                require_once __DIR__.'/RouteOptimizationService.php';
                (new RouteOptimizationService())->optimizeRoute((int)$metadata['route_id'],true);
            }
            Database::commit();
        } catch (Throwable $e) { Database::rollBack(); throw $e; }
    }

    /** Cancela uma encomenda que ainda não foi paga. */
    public function cancel(int $orderId): void
    {
        $session = AuthService::requireRole('client');
        if (!$this->orders->cancelPending($orderId, (int) $session['client_id'])) {
            throw new DomainException('Only your own orders that are still awaiting payment can be cancelled.');
        }
    }

    // ------------------------------------------------------------------
    // REGRAS INTERNAS
    // ------------------------------------------------------------------

    /**
     * Valida os dados recebidos (o browser também valida, mas o servidor nunca confia no browser).
     * $full = true no "criar" (exige moradas e data); false na pré-visualização do preço.
     */
    private function validate(array $data, bool $full): array
    {
        $origin = $this->coordinates($data['origin_lat'] ?? null, $data['origin_lng'] ?? null, 'pickup');
        $dest   = $this->coordinates($data['dest_lat'] ?? null, $data['dest_lng'] ?? null, 'destination');
        if (abs($origin[0] - $dest[0]) < 0.00001 && abs($origin[1] - $dest[1]) < 0.00001) {
            throw new InvalidArgumentException('Pickup and destination must be different places.');
        }

        // Produtos: quantidade inteira, peso e volume positivos
        $products = $data['products'] ?? null;
        if (!is_array($products) || count($products) === 0) {
            throw new InvalidArgumentException('Add at least one product.');
        }
        if (count($products) > 20) {
            throw new InvalidArgumentException('An order can have at most 20 products.');
        }
        $clean = [];
        $weight = $volume = 0.0;
        foreach (array_values($products) as $i => $p) {
            $n = $i + 1;
            $description = trim((string) ($p['description'] ?? ''));
            $categoryId  = filter_var($p['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $quantity    = filter_var($p['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
            $w           = filter_var($p['weight'] ?? null, FILTER_VALIDATE_FLOAT);
            $v           = filter_var($p['volume'] ?? null, FILTER_VALIDATE_FLOAT);

            if ($full && (mb_strlen($description) < 2 || mb_strlen($description) > 255)) {
                throw new InvalidArgumentException("Product $n: the description must have 2 to 255 characters.");
            }
            // A categoria tem de existir na tabela category (nada de texto livre)
            if ($categoryId === false || !$this->categories->isActive($categoryId)) {
                throw new InvalidArgumentException("Product $n: choose a valid category.");
            }
            if ($quantity === false) {
                throw new InvalidArgumentException("Product $n: the quantity must be a whole number from 1 to 999.");
            }
            if ($w === false || $w <= 0 || $v === false || $v <= 0) {
                throw new InvalidArgumentException("Product $n: weight (kg) and volume (m3) must be greater than zero.");
            }
            $clean[] = [
                'description' => $description,
                'category_id' => $categoryId,
                'quantity'    => $quantity,
                'weight'      => round($w, 2),
                'volume'      => round($v, 3),
            ];
            $weight += $w * $quantity;
            $volume += $v * $quantity;
        }

        // A single real available vehicle must support both dimensions of the load.
        $capacities = $this->orders->findAvailableVehicleCapacities();
        if (!$capacities) throw new InvalidArgumentException('No approved vehicles are currently available. Please try again later.');
        $fits = false;
        foreach ($capacities as $capacity) {
            if ($weight <= (float)$capacity['max_weight_kg'] + 0.000000001
                && $volume <= (float)$capacity['max_vol_m3'] + 0.000000001) {
                $fits = true; break;
            }
        }
        if (!$fits) {
            $limits = array_map(static fn($v)=>sprintf('%.2f kg / %.3f m3', $v['max_weight_kg'], $v['max_vol_m3']), array_slice($capacities,0,3));
            throw new InvalidArgumentException(sprintf(
                'No single available vehicle can carry this order (%.2f kg, %.3f m3). Available vehicle capacities: %s%s. Reduce the load or split it into smaller orders.',
                $weight,$volume,implode('; ',$limits),count($capacities)>3?' (largest 3 shown)':''
            ));
        }

        $service = self::SERVICE_MAP[strtolower(trim((string) ($data['service_type'] ?? 'standard')))] ?? null;
        if ($service === null) {
            throw new InvalidArgumentException('Choose a valid service type.');
        }
        $order = [
            'service_type' => $service,
            'origin'       => $origin,
            'dest'         => $dest,
            'products'     => $clean,
            'total_weight' => $weight,
            'total_volume' => $volume,
        ];
        if (!$full) {
            return $order;
        }

        // Dados que só são precisos para gravar
        $pickup  = trim((string) ($data['pickup_address'] ?? ''));
        $dropoff = trim((string) ($data['dropoff_address'] ?? ''));
        if ($pickup === '' || $dropoff === '' || mb_strlen($pickup) > 255 || mb_strlen($dropoff) > 255) {
            throw new InvalidArgumentException('Pickup and delivery addresses are required (up to 255 characters).');
        }
        $pickupValue = (string) ($data['pickup_at'] ?? '');
        $timezone = new DateTimeZone('Europe/Lisbon');
        $now = new DateTime('now', $timezone);
        $pickupTime = $pickupValue !== '' ? DateTime::createFromFormat('!Y-m-d\TH:i', $pickupValue, $timezone) : null;
        if (!$pickupTime || $pickupTime->format('Y-m-d\TH:i') !== $pickupValue) {
            throw new InvalidArgumentException('Choose a valid pickup date and time.');
        }
        if ($pickupTime && $pickupTime <= $now) {
            throw new InvalidArgumentException('Pickup must be in the future.');
        }
        $requestedValue = trim((string) ($data['requested_delivery_at'] ?? ''));
        $requested = $requestedValue !== '' ? DateTime::createFromFormat('!Y-m-d\TH:i', $requestedValue, $timezone) : null;
        if ($service === 'express' && $requestedValue !== '') {
            throw new InvalidArgumentException('A separate later delivery date is only available for Standard. Express can be scheduled by choosing a future pickup.');
        }
        if ($requestedValue !== '' && (!$requested || $requested->format('Y-m-d\TH:i') !== $requestedValue
            || $requested->getTimestamp() < $now->getTimestamp() + 48 * 3600)) {
            throw new InvalidArgumentException('Standard delivery must be at least 48 hours after payment. Choose a later date.');
        }
        if ($requested && $pickupTime && $requested <= $pickupTime) {
            throw new InvalidArgumentException('The requested delivery must be after the preferred pickup.');
        }
        $notes = trim((string) ($data['notes'] ?? ''));
        if (mb_strlen($notes) > 500) {
            throw new InvalidArgumentException('Notes can have at most 500 characters.');
        }

        return $order + [
            'pickup_address'  => $pickup,
            'dropoff_address' => $dropoff,
            'pickup_at'       => $pickupTime->format('Y-m-d H:i:s'),
            'requested_delivery_at' => $requested ? $requested->format('Y-m-d H:i:s') : null,
            'expected_delivery_time' => null, // The clock starts only when payment is approved.
            'service_type'    => $service,
            'notes'           => $notes === '' ? null : $notes,
        ];
    }

    /** Converte e valida um par latitude/longitude. */
    private function coordinates($lat, $lng, string $label): array
    {
        $lat = filter_var($lat, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($lng, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false || abs($lat) > 90 || abs($lng) > 180) {
            throw new InvalidArgumentException("Select a valid $label location (latitude and longitude).");
        }
        return [round($lat, 6), round($lng, 6)];
    }

    /** Aplica a fórmula do enunciado e devolve o preço e cada parcela. */
    private function price(array $order): array
    {
        $pricing = $this->orders->findCurrentPricing();
        if ($pricing === null) {
            throw new RuntimeException('Prices are not configured yet. Please contact the administrator.', 500);
        }
        $route = $this->roadDistance($order['origin'], $order['dest']);
        return $this->calculatePrice($order, $pricing, round($route['km'], 2))
            + ['distance_source' => $route['source']];
    }

    /** Exact linear equation. Round only the final service total to cents. */
    private function calculatePrice(array $order, array $pricing, float $km): array
    {
        $feeBase = (float) $pricing['fee_base'];
        $volumetric = $order['total_volume'] * self::VOLUMETRIC_FACTOR;
        $chargeable = max($order['total_weight'], $volumetric);
        $distanceCharge = $km * (float) $pricing['rate_km'];
        $weightCharge = $chargeable * (float) $pricing['rate_kg'];
        $base = $feeBase + $distanceCharge + $weightCharge;
        $multiplier = $order['service_type'] === 'express' ? (float) $pricing['express_multiplier'] : 1.0;
        $total = round($base * $multiplier, 2);

        return [
            'distance_km'           => $km,
            'total_weight_kg'       => round($order['total_weight'], 3),
            'total_volume_m3'       => round($order['total_volume'], 4),
            'volumetric_weight_kg'  => round($volumetric, 2),
            'chargeable_weight_kg'  => round($chargeable, 2),
            'fee_base'              => $feeBase,
            'rate_km'               => (float) $pricing['rate_km'],
            'rate_kg'               => (float) $pricing['rate_kg'],
            'pricing_setting_id'   => (int) $pricing['setting_id'],
            'platform_commission_percent' => (float) $pricing['platform_commission_percent'],
            'service_type'          => $order['service_type'],
            'service_multiplier'    => $multiplier,
            'standard_price'        => round($base, 2),
            'service_surcharge'     => round($total - round($base, 2), 2),
            'distance_charge'       => round($distanceCharge, 2),
            'weight_charge'         => round($weightCharge, 2),
            'price'                 => $total,
        ];
    }

    /**
     * Distância por estrada (km) pedida à API OSRM.
     * Sem uma rota OSRM valida, nao calcula nem cobra com distancia em linha reta.
     */
    private function roadDistance(array $origin, array $dest): array
    {
        $url = self::OSRM_URL . "{$origin[1]},{$origin[0]};{$dest[1]},{$dest[0]}?overview=false";
        $body = null;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_USERAGENT      => 'TrustportCMS/1.0 (FEUP EIS project)',
            ]);
            $response = curl_exec($ch);
            if ($response !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200) {
                $body = $response;
            }
            curl_close($ch);
        } else {
            $context = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: TrustportCMS/1.0\r\n"]]);
            $response = @file_get_contents($url, false, $context);
            $body = $response === false ? null : $response;
        }

        $data = $body !== null ? json_decode($body, true) : null;
        if (($data['code'] ?? '') === 'Ok' && isset($data['routes'][0]['distance'])) {
            return ['km' => $data['routes'][0]['distance'] / 1000, 'source' => 'osrm'];
        }
        throw new RuntimeException('Could not calculate the road distance using OSRM. Please try again.', 502);
    }

    // ------------------------------------------------------------------
    // WP1: PAGAMENTO COM O MOCKGATEWAY
    // 1. pay():            o servidor cria o pagamento no MockGateway e devolve o URL da página de pagamento
    // 2. o cliente escolhe o resultado nessa página e volta ao site (return_url)
    // 3. confirmPayment(): o servidor PERGUNTA ao MockGateway o estado (não confia no browser)
    //    'succeeded' -> pagamento aprovado e encomenda 'paid' (só então visível para os estafetas)
    // ------------------------------------------------------------------

    private const PAYMENT_METHODS = ['card', 'mbway', 'paypal', 'multibanco'];

    /** Inicia o pagamento de uma encomenda por pagar. Devolve o URL da página do MockGateway. */
    public function pay(int $orderId, string $method, string $returnUrl, array $details = []): array
    {
        $session  = AuthService::requireRole('client');
        $clientId = (int) $session['client_id'];

        $order = $this->orders->findOrderOfClient($orderId, $clientId);
        if ($order === null) {
            throw new DomainException('Order not found.');
        }
        if ($order['order_status'] !== 'pending') {
            throw new DomainException('This order is not awaiting payment.');
        }
        $method = strtolower(trim($method));
        if ($method === '') {
            $method = $this->orders->findLastPaymentMethod($orderId) ?? 'card';
        }
        if (!in_array($method, self::PAYMENT_METHODS, true)) {
            throw new InvalidArgumentException('Choose a valid payment method.');
        }
        $maskedDetails = $this->maskedPaymentDetails($method, $details);

        // O MockGateway mostra o valor tal como o recebe, por isso vai em euros com 2 casas decimais: 6,31 EUR -> 6.31
        $intent = $this->gateway('POST', '/v1/payment_intents', [
            'amount'        => round((float) $order['price'], 2),
            'currency'      => MOCKGATEWAY_CURRENCY,
            'description'   => "Trustport order ORD-$orderId",
            'customer'      => "client_$clientId",
            'receipt_email' => $session['email'],
            'metadata'      => ['order_id' => (string) $orderId, 'payment_method' => $method],
            'return_url'    => $returnUrl,
        ]);
        $paymentUrl = $intent['next_action']['redirect_to_url']['url'] ?? null;
        if (empty($intent['id']) || !$paymentUrl) {
            throw new RuntimeException('The payment gateway did not return a payment page.', 502);
        }

        $this->orders->createPayment($orderId, $method, $intent['id'], $maskedDetails);
        return ['payment_url' => $paymentUrl, 'payment_id' => $intent['id']];
    }

    /** Only the last four digits cross the application boundary; never accept raw card/CVV data. */
    private function maskedPaymentDetails(string $method, array $details): string
    {
        // Card and MB WAY: only the last four digits arrive (never the card number or CVV)
        if (in_array($method, ['mbway', 'card'], true)) {
            if (array_diff(array_keys($details), ['last_four']) || !is_string($details['last_four'] ?? null)
                || !preg_match('/^[0-9]{4}$/D', $details['last_four'])) {
                throw new InvalidArgumentException('Provide a valid masked payment reference.');
            }
            return ($method === 'card' ? 'Card **** ' : 'MB WAY ***** ') . $details['last_four'];
        }
        // PayPal: the account email is validated and stored masked (e.g. "PayPal s***@mail.pt")
        if ($method === 'paypal') {
            $email = is_string($details['email'] ?? null) ? strtolower(trim($details['email'])) : '';
            if (array_diff(array_keys($details), ['email']) || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter the email address of your PayPal account.');
            }
            [$local, $domain] = explode('@', $email, 2);
            return mb_substr('PayPal ' . mb_substr($local, 0, 1) . '***@' . $domain, 0, 40);
        }
        throw new InvalidArgumentException('Choose MB WAY, Card or PayPal.');
    }

    /** Express is a deadline; Standard is the earliest permitted delivery. */
    private function paymentSchedule(array $order, DateTimeImmutable $paidAt): array
    {
        $express = $order['service_type'] === 'express';
        $deliveryTimestamp = $paidAt->getTimestamp() + ($express ? 24 : 48) * 3600;
        if ($express && !empty($order['pickup_at'])) {
            // A scheduled Express pickup must not expire before its booked date.
            $pickupTimestamp = (new DateTimeImmutable($order['pickup_at'], $paidAt->getTimezone()))->getTimestamp();
            $deliveryTimestamp = max($paidAt->getTimestamp(), $pickupTimestamp) + 24 * 3600;
        }
        if (!$express) {
            foreach (['requested_delivery_at', 'pickup_at'] as $field) {
                if (!empty($order[$field])) {
                    $deliveryTimestamp = max($deliveryTimestamp,
                        (new DateTimeImmutable($order[$field], $paidAt->getTimezone()))->getTimestamp());
                }
            }
        }
        return [
            'pickup_at' => $order['pickup_at'],
            'expected_delivery_time' => $paidAt->setTimestamp($deliveryTimestamp)->format('Y-m-d H:i:s'),
        ];
    }

    /** Confirma no MockGateway o resultado de um pagamento e atualiza a encomenda. */
    public function confirmPayment(string $reference): array
    {
        $session = AuthService::requireRole('client');

        $payment = $this->orders->findPaymentByReference($reference);
        if ($payment === null || (int) $payment['client_id'] !== (int) $session['client_id']) {
            throw new DomainException('Payment not found.');
        }
                // WP4: o pagamento da diferença (RTO) volta pela mesma página; quem o trata é o ReweighService
        if (($payment['payment_type'] ?? 'order') === 'rto') {
            require_once __DIR__ . '/ReweighService.php';
            return (new ReweighService())->confirmRtoPayment($reference);
        }
        $orderId = (int) $payment['order_id'];

        // Já tratado antes (ex.: a página foi recarregada): não repete nada
        if ($payment['payment_status'] !== 'pending') {
            return ['order_id' => $orderId, 'result' => $payment['payment_status']];
        }

        $intent = $this->gateway('GET', '/v1/payment_intents/' . rawurlencode($reference));
        $status = $intent['status'] ?? '';

        if ($status === 'succeeded') {
            $price      = (float) $payment['price'];

            Database::beginTransaction();
            try {
                $payment = $this->orders->findPaymentByReference($reference, true);
                if ($payment['payment_status'] !== 'pending') {
                    Database::commit();
                    return ['order_id' => $orderId, 'result' => $payment['payment_status']];
                }
                $split = $this->splitPayment($price, (float) $payment['platform_commission_percent']);
                $courier = $split['courier'];
                $commission = $split['commission'];
                $paidAt = new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon'));
                $schedule = $this->paymentSchedule($payment, $paidAt);
                $this->orders->approvePayment((int) $payment['payment_id'], $courier, $commission, $paidAt->format('Y-m-d H:i:s'));
                // A second payment attempt must not restart an already running delivery clock.
                if ($payment['order_status'] === 'pending') {
                    $this->orders->setPaidSchedule($orderId, $schedule['pickup_at'], $schedule['expected_delivery_time']);
                    $this->orders->markOrderPaid($orderId);
                }
                (new UserDAL())->createNotification((int) $session['user_id'], null, 'payment',
                    sprintf('Payment of %.2f EUR for order ORD-%d was approved. Your order is now visible to couriers.', $price, $orderId));
                Database::commit();
            } catch (Throwable $e) {
                Database::rollBack();
                throw $e;
            }
            // Start the same priority queue for both regimes after payment commits.
            require_once __DIR__.'/DispatchService.php';
            try{(new DispatchService())->run();}catch(Throwable $e){error_log('Dispatch after payment: '.$e->getMessage());}
            return ['order_id' => $orderId, 'result' => 'approved'];
        }

        if ($status === 'canceled') {
            $this->orders->declinePayment((int) $payment['payment_id']);
            return ['order_id' => $orderId, 'result' => 'declined'];
        }

        // 'processing' ou 'requires_action': ainda sem resultado final
        return ['order_id' => $orderId, 'result' => 'pending', 'gateway_status' => $status];
    }

    private function splitPayment(float $price, float $platformPercent): array
    {
        $commission = round($price * $platformPercent / 100, 2);
        return ['commission' => $commission, 'courier' => round($price - $commission, 2)];
    }

    /** Pedido HTTP à API do MockGateway, com a chave secreta (Bearer). */
    public function gateway(string $method, string $path, ?array $body = null): array
    {
        if (trim(MOCKGATEWAY_KEY) === '') {
            throw new RuntimeException('The payment gateway is not configured. Set MOCKGATEWAY_KEY on the server or mockgateway_key in backend/config/config.local.php.', 500);
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP curl extension is required for payments.', 500);
        }
        $ch = curl_init(MOCKGATEWAY_URL . $path);
        $headers = ['Authorization: Bearer ' . MOCKGATEWAY_KEY, 'Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_CUSTOMREQUEST  => $method,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $code     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException('Could not reach the payment gateway: ' . $error, 502);
        }
        $data = json_decode($response, true);
        if ($code === 401) {
            throw new RuntimeException('The payment gateway rejected the API key. Check the server environment or backend/config/config.local.php.', 502);
        }
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = $data['error']['message'] ?? $data['message'] ?? "HTTP $code";
            throw new RuntimeException('Payment gateway error: ' . $message, 502);
        }
        return $data;
    }

    // ------------------------------------------------------------------
    // WP1: ENCOMENDAS PARA OS ESTAFETAS
    // Só um estafeta autenticado chega aqui, e só recebe encomendas pagas
    // (a consulta exige order_status = 'paid' e um pagamento 'approved').
    // ------------------------------------------------------------------

    /** Encomendas pagas, prontas para um estafeta aceitar. */
    public function courierPriorityMinutes(): int
    {
        AuthService::requireRole('courier');
        require_once __DIR__ . '/../dal/PricingDAL.php';
        $minutes = (int) ((new PricingDAL())->current()['priority_offer_timeout_minutes'] ?? 0);
        if ($minutes < 1) throw new RuntimeException('Priority acceptance time is not configured.');
        return $minutes;
    }

    public function listAvailableForCourier(): array
    {
        $session = AuthService::requireRole('courier');

        // WP3: avança a fila e devolve as propostas prioritárias deste estafeta e as encomendas abertas a todos
        require_once __DIR__ . '/DispatchService.php';
        $offers = (new DispatchService())->offersForCourier((int) $session['courier_id']);

        $orders = [];
        foreach ($this->orders->findPaidForCouriers() as $row) {
            $offer = $offers[(int) $row['order_id']] ?? null;
            if ($offer === null) {
                continue;
            }
            $orders[] = [
                'offer_id'               => $offer['offer_id'],
                'seconds_left'           => $offer['seconds_left'],
                'offer_expires_at' => $offer['expires_at'] ?? null,
                'offer_distance_km'      => $offer['distance_km'] !== null ? (float) $offer['distance_km'] : null,
                'open_to_all'            => $offer['open_to_all'],
                'order_id'               => (int) $row['order_id'],
                'client_name'            => $row['client_name'],
                'pickup_address'         => $row['pickup_address'],
                'dropoff_address'        => $row['dropoff_address'],
                'origin_lat'             => (float) $row['origin_lat'],
                'origin_lng'             => (float) $row['origin_long'],
                'dest_lat'               => (float) $row['dest_lat'],
                'dest_lng'               => (float) $row['dest_long'],
                'expected_delivery_time' => $row['expected_delivery_time'],
                'pickup_at'              => $row['pickup_at'],
                'requested_delivery_at'  => $row['requested_delivery_at'],
                'paid_at'                => $row['paid_at'],
                'created_at'             => $row['created_at'],
                'distance_km'            => $row['distance_km'] !== null ? (float) $row['distance_km'] : null,
                'service_type'           => $row['service_type'],
                'price'                  => (float) $row['price'],
                'courier_amount'         => (float) $row['courier_amount'],
                'total_weight_kg'        => round((float) $row['total_weight_kg'], 3),
                'total_volume_m3'        => round((float) $row['total_volume_m3'], 4),
                'cargo'                  => $row['cargo'] ?? '',
                'notes'                  => $row['notes'] ?? '',
                'payment_status'         => 'approved',
            ];
        }
        return $orders;
    }
}
