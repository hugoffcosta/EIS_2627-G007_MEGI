<?php
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../dal/OrderDAL.php';

class OrderService
{
    private OrderDAL $orders;

    public function __construct()
    {
        $this->orders = new OrderDAL();
    }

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
    }
}
