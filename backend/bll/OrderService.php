<?php
/**
 * Camada de Lógica de Negócio (BLL) - encomendas do cliente.
 *
 * Regras do enunciado (secção 5, "Courier Order Pricing Model"):
 *   Peso volumétrico (kg) = Volume (m3) x 200
 *   Peso faturável (kg)   = MAX(peso real total, peso volumétrico total)
 *   Preço = Fee_base + Distância_km x Rate_km + Peso faturável x Rate_kg
 *
 * A distância é a distância por ESTRADA entre origem e destino, pedida pelo servidor
 * à API OSRM (OpenStreetMap). O preço é sempre calculado aqui, no servidor:
 * o valor mostrado no browser é só uma pré-visualização e nunca é aceite do cliente.
 * A encomenda fica gravada como 'pending' (por pagar) até o pagamento (WP1).
 */

require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/../dal/CategoryDAL.php';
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

        // Nenhum veículo leva mais do que o maior tipo de veículo (vehicle_type)
        $max = $this->orders->findMaxVehicleCapacity();
        if ($weight > $max['weight'] || $volume > $max['volume']) {
            throw new InvalidArgumentException(sprintf(
                'This order (%.2f kg, %.3f m3) exceeds the largest vehicle available (%.0f kg, %.2f m3). Split it into smaller orders.',
                $weight, $volume, $max['weight'], $max['volume']
            ));
        }

        $order = [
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
        $service = self::SERVICE_MAP[strtolower(trim((string) ($data['service_type'] ?? 'standard')))] ?? null;
        if ($service === null) {
            throw new InvalidArgumentException('Choose a valid service type.');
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
        $feeBase = (float) $pricing['fee_base'];
        $rateKm  = (float) $pricing['rate_km'];
        $rateKg  = (float) $pricing['rate_kg'];

        $route = $this->roadDistance($order['origin'], $order['dest']);
        $km    = round($route['km'], 2);

        $volumetric = $order['total_volume'] * self::VOLUMETRIC_FACTOR;
        $chargeable = max($order['total_weight'], $volumetric);

        $distanceCharge = round($km * $rateKm, 2);
        $weightCharge   = round($chargeable * $rateKg, 2);
        $total          = round($feeBase + $distanceCharge + $weightCharge, 2);

        return [
            'distance_km'           => $km,
            'distance_source'       => $route['source'],     // 'osrm' ou 'straight_line'
            'total_weight_kg'       => round($order['total_weight'], 3),
            'total_volume_m3'       => round($order['total_volume'], 4),
            'volumetric_weight_kg'  => round($volumetric, 2),
            'chargeable_weight_kg'  => round($chargeable, 2),
            'fee_base'              => $feeBase,
            'rate_km'               => $rateKm,
            'rate_kg'               => $rateKg,
            'distance_charge'       => $distanceCharge,
            'weight_charge'         => $weightCharge,
            'price'                 => $total,
        ];
    }

    /**
     * Distância por estrada (km) pedida à API OSRM.
     * Se o OSRM não responder (sem internet ou serviço em baixo), usa a distância em linha reta
     * e avisa ('straight_line'), para a demonstração não ficar bloqueada.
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
        return ['km' => $this->haversineKm($origin, $dest), 'source' => 'straight_line'];
    }

    /** Distância em linha reta entre dois pontos GPS (fórmula de Haversine). */
    private function haversineKm(array $a, array $b): float
    {
        $rad  = M_PI / 180;
        $dLat = ($b[0] - $a[0]) * $rad;
        $dLng = ($b[1] - $a[1]) * $rad;
        $h = sin($dLat / 2) ** 2 + cos($a[0] * $rad) * cos($b[0] * $rad) * sin($dLng / 2) ** 2;
        return 6371 * 2 * atan2(sqrt($h), sqrt(1 - $h));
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
    public function pay(int $orderId, string $method, string $returnUrl): array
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

        // O MockGateway mostra o valor tal como o recebe, por isso vai em euros com 2 casas decimais: 6,31 EUR -> 6.31
        $intent = $this->gateway('POST', '/v1/payment_intents', [
            'amount'        => round((float) $order['price'], 2),
            'currency'      => MOCKGATEWAY_CURRENCY,
            'description'   => "Trustport order ORD-$orderId",
            'customer'      => "client_$clientId",
            'receipt_email' => $session['email'],
            'metadata'      => ['order_id' => (string) $orderId],
            'return_url'    => $returnUrl,
        ]);
        $paymentUrl = $intent['next_action']['redirect_to_url']['url'] ?? null;
        if (empty($intent['id']) || !$paymentUrl) {
            throw new RuntimeException('The payment gateway did not return a payment page.', 502);
        }

        $this->orders->createPayment($orderId, $method, $intent['id']);
        return ['payment_url' => $paymentUrl, 'payment_id' => $intent['id']];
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
        $orderId = (int) $payment['order_id'];

        // Já tratado antes (ex.: a página foi recarregada): não repete nada
        if ($payment['payment_status'] !== 'pending') {
            return ['order_id' => $orderId, 'result' => $payment['payment_status']];
        }

        $intent = $this->gateway('GET', '/v1/payment_intents/' . rawurlencode($reference));
        $status = $intent['status'] ?? '';

        if ($status === 'succeeded') {
            $price      = (float) $payment['price'];
            $courier    = round($price / 2, 2);          // 50% para o estafeta
            $commission = round($price - $courier, 2);   // 50% para a Trustport

            Database::beginTransaction();
            try {
                $payment = $this->orders->findPaymentByReference($reference, true);
                if ($payment['payment_status'] !== 'pending') {
                    Database::commit();
                    return ['order_id' => $orderId, 'result' => $payment['payment_status']];
                }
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
            return ['order_id' => $orderId, 'result' => 'approved'];
        }

        if ($status === 'canceled') {
            $this->orders->declinePayment((int) $payment['payment_id']);
            return ['order_id' => $orderId, 'result' => 'declined'];
        }

        // 'processing' ou 'requires_action': ainda sem resultado final
        return ['order_id' => $orderId, 'result' => 'pending', 'gateway_status' => $status];
    }

    /** Pedido HTTP à API do MockGateway, com a chave secreta (Bearer). */
    private function gateway(string $method, string $path, ?array $body = null): array
    {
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
            throw new RuntimeException('The payment gateway rejected the API key. Check MOCKGATEWAY_KEY in config.php.', 502);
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
    public function listAvailableForCourier(): array
    {
        AuthService::requireRole('courier');

        $orders = [];
        foreach ($this->orders->findPaidForCouriers() as $row) {
            $orders[] = [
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
