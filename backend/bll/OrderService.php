<?php
<<<<<<< HEAD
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
require_once __DIR__ . '/AuthService.php';

class OrderService
{
    private const VOLUMETRIC_FACTOR = 200;   // 1 m3 = 200 kg (enunciado, secção 5.1)
    private const OSRM_URL = 'https://router.project-osrm.org/route/v1/driving/';
    private const SERVICE_MAP = ['standard' => 'standard', 'express' => 'express', 'priority' => 'express'];

=======
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../dal/OrderDAL.php';

class OrderService
{
>>>>>>> ce6de3a8d7fed0142d9431cf822e0f7ec15eb901
    private OrderDAL $orders;

    public function __construct()
    {
        $this->orders = new OrderDAL();
    }

<<<<<<< HEAD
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
                'expected_delivery_time' => $order['delivery_date'] . ' 18:00:00',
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

        return ['order_id' => $orderId, 'status' => 'pending'] + $quote;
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
            $category    = trim((string) ($p['category'] ?? ''));
            $quantity    = filter_var($p['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
            $w           = filter_var($p['weight'] ?? null, FILTER_VALIDATE_FLOAT);
            $v           = filter_var($p['volume'] ?? null, FILTER_VALIDATE_FLOAT);

            if ($full && (mb_strlen($description) < 2 || mb_strlen($description) > 255)) {
                throw new InvalidArgumentException("Product $n: the description must have 2 to 255 characters.");
            }
            if ($quantity === false) {
                throw new InvalidArgumentException("Product $n: the quantity must be a whole number from 1 to 999.");
            }
            if ($w === false || $w <= 0 || $v === false || $v <= 0) {
                throw new InvalidArgumentException("Product $n: weight (kg) and volume (m3) must be greater than zero.");
            }
            $clean[] = [
                'description' => $description,
                'category'    => mb_substr($category !== '' ? $category : 'Other', 0, 50),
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
        $date = (string) ($data['delivery_date'] ?? '');
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Choose a valid delivery date.');
        }
        if ($date < date('Y-m-d')) {
            throw new InvalidArgumentException('The delivery date must not be in the past.');
        }
        $service = self::SERVICE_MAP[strtolower(trim((string) ($data['service_type'] ?? 'standard')))] ?? null;
        if ($service === null) {
            throw new InvalidArgumentException('Choose a valid service type.');
        }
        $notes = trim((string) ($data['notes'] ?? ''));
        if (mb_strlen($notes) > 500) {
            throw new InvalidArgumentException('Notes can have at most 500 characters.');
        }

        return $order + [
            'pickup_address'  => $pickup,
            'dropoff_address' => $dropoff,
            'delivery_date'   => $date,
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
                $this->orders->approvePayment((int) $payment['payment_id'], $courier, $commission);
                $this->orders->markOrderPaid($orderId);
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
=======
    private function clientId(): int
    {
        $session = AuthService::requireRole('client');
        if (empty($session['client_id'])) throw new RuntimeException('Client profile not found.', 403);
        return (int) $session['client_id'];
    }

    public function list(): array
    {
        return $this->records($this->clientId());
    }

    private function records(int $clientId): array
    {
        $statuses = ['pending' => 'Initiated', 'paid' => 'Paid', 'assigned' => 'Accepted',
            'in_transit' => 'In transit', 'delivered' => 'Completed', 'failed' => 'Delivery attempt unsuccessful',
            'cancelled' => 'Cancelled', 'rto' => 'Returning to origin', 'returned' => 'Returned'];
        return array_map(static function (array $row) use ($statuses): array {
            $details = json_decode($row['booking_details'] ?? '{}', true) ?: [];
            $products = array_map(static fn(array $p): array => [
                'description' => $p['description'], 'category' => $p['category'],
                'quantity' => (int) $p['quantity'], 'weight' => (float) $p['weight_kg'], 'volume' => (float) $p['volume_m3']
            ], $row['products']);
            $status = $statuses[$row['order_status']] ?? $row['order_status'];
            $created = (new DateTimeImmutable($row['created_at'], new DateTimeZone('Europe/Lisbon')))->format(DATE_ATOM);
            $pickup = $details['pickup'] ?? ($row['origin_lat'] . ', ' . $row['origin_long']);
            $dropoff = $details['dropoff'] ?? ($row['dest_lat'] . ', ' . $row['dest_long']);
            return [
                'id' => sprintf('ORD-%06d', $row['order_id']), 'databaseId' => (int) $row['order_id'],
                'requestKey' => $row['client_request_key'], 'client' => $row['client_name'], 'ownerEmail' => $row['client_email'],
                'pickup' => $pickup, 'dropoff' => $dropoff,
                'origin' => $details['origin'] ?? $pickup, 'destination' => $details['destination'] ?? $dropoff,
                'originLat' => (float) $row['origin_lat'], 'originLng' => (float) $row['origin_long'],
                'destLat' => (float) $row['dest_lat'], 'destLng' => (float) $row['dest_long'],
                'products' => $products, 'weight' => array_sum(array_map(static fn(array $p): float => $p['weight'] * $p['quantity'], $products)),
                'volume' => array_sum(array_map(static fn(array $p): float => $p['volume'] * $p['quantity'], $products)),
                'cargo' => implode(', ', array_map(static fn(array $p): string => $p['quantity'] . ' × ' . $p['description'], $products)),
                'price' => (float) $row['price'], 'paymentMethod' => $row['payment_method'],
                'vehicle' => 'Not assigned', 'date' => substr($row['expected_delivery_time'] ?? '', 0, 10),
                'service' => $row['service_type'] === 'express' ? 'Priority' : 'Standard',
                'notes' => $details['notes'] ?? '', 'pickupPoint' => $details['pickupPoint'] ?? '',
                'status' => $status, 'createdAt' => $created, 'timeline' => [['status' => $status, 'date' => $created]]
            ];
        }, $this->orders->listForClient($clientId));
    }

    private static function text(array $data, string $key, int $max, bool $required = true): string
    {
        if (!is_string($data[$key] ?? '')) throw new InvalidArgumentException("Invalid $key.");
        $value = trim($data[$key] ?? '');
        if (($required && $value === '') || mb_strlen($value) > $max) throw new InvalidArgumentException("Invalid $key.");
        return $value;
    }

    private static function number(array $data, string $key, float $min, float $max): float
    {
        $value = $data[$key] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("Invalid $key.");
        }
        return (float) $value;
    }

    public function create(array $data): array
    {
        $clientId = $this->clientId();
        $key = self::text($data, 'requestKey', 64);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $key)) throw new InvalidArgumentException('Invalid request key.');
        $coords = [];
        foreach (['originLat' => 90, 'originLng' => 180, 'destLat' => 90, 'destLng' => 180] as $name => $max) {
            $coords[$name] = self::number($data, $name, -$max, $max);
        }
        $date = self::text($data, 'date', 10);
        $zone = new DateTimeZone('Europe/Lisbon');
        $delivery = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if (!$delivery || $delivery->format('Y-m-d') !== $date || $delivery < new DateTimeImmutable('today', $zone)) {
            throw new InvalidArgumentException('Choose a valid delivery date that is not in the past.');
        }
        $service = $data['service'] ?? '';
        if (!in_array($service, ['Standard', 'Priority'], true)) throw new InvalidArgumentException('Invalid service.');
        $payment = $data['paymentMethod'] ?? '';
        if (!in_array($payment, ['card', 'mbway'], true)) throw new InvalidArgumentException('Select MB WAY or Card.');
        $items = $data['products'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100) throw new InvalidArgumentException('Provide between 1 and 100 products.');
        $products = []; $weight = 0; $volume = 0;
        foreach ($items as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Invalid product.');
            $quantity = self::number($item, 'quantity', 1, 1000000);
            if (floor($quantity) !== $quantity) throw new InvalidArgumentException('Product quantity must be an integer.');
            $product = ['description' => self::text($item, 'description', 255), 'category' => self::text($item, 'category', 50),
                'quantity' => (int) $quantity, 'weight' => round(self::number($item, 'weight', 0.001, 999999.999), 3),
                'volume' => round(self::number($item, 'volume', 0.000001, 999.999999), 6)];
            $weight += $product['weight'] * $quantity; $volume += $product['volume'] * $quantity;
            $products[] = $product;
        }
        $details = [];
        foreach (['pickup' => 500, 'dropoff' => 500, 'origin' => 500, 'destination' => 500, 'notes' => 2000, 'pickupPoint' => 500] as $name => $max) {
            $details[$name] = self::text($data, $name, $max, in_array($name, ['pickup', 'dropoff'], true));
        }
        $a = sin(deg2rad($coords['destLat'] - $coords['originLat']) / 2) ** 2
            + cos(deg2rad($coords['originLat'])) * cos(deg2rad($coords['destLat'])) * sin(deg2rad($coords['destLng'] - $coords['originLng']) / 2) ** 2;
        $a = min(1, max(0, $a));
        $distance = 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
        // Same estimate shown in the current frontend, recalculated on the server.
        $price = round((5 + $distance * 0.65 + $weight * 0.20 + $volume * 8) * ($service === 'Priority' ? 1.30 : 1), 2);
        if (!is_finite($price) || $price > 99999999.99) throw new InvalidArgumentException('Order exceeds the supported total.');
        $id = $this->orders->create($clientId, $coords + ['requestKey' => $key, 'date' => $date, 'distance' => $distance,
            'serviceType' => $service === 'Priority' ? 'express' : 'standard', 'price' => $price,
            'paymentMethod' => $payment, 'products' => $products, 'details' => $details]);
        foreach ($this->records($clientId) as $order) if ($order['databaseId'] === $id) return $order;
        throw new RuntimeException('Could not reload the saved order.');
    }

    public function cancel(int $orderId): void
    {
        $this->orders->cancel($this->clientId(), $orderId);
>>>>>>> ce6de3a8d7fed0142d9431cf822e0f7ec15eb901
    }
}
