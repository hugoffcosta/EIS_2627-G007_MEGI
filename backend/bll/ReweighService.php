<?php
/**
 * Camada de Lógica de Negócio (BLL) - WP4: re-pesagem e RTO (Return to Origin).
 *
 * 1. measure():           o estafeta regista o peso real na recolha (rota 'initiated' ou 'in_progress').
 *                         Se exceder a margem percentual atual sobre o declarado: recalcula o preço com a fórmula do enunciado,
 *                         calcula o valor em falta e a encomenda passa a 'rto' (o estafeta tem de parar).
 *    Valor RTO = (preço recalculado - preço pago) + distância origem-destino x Rate_km
 * 2. payRto():            o cliente paga a diferença no MockGateway (mesma integração do WP1).
 * 3. confirmRtoPayment(): chamado por OrderService::confirmPayment() quando o pagamento é do tipo 'rto'.
 *                         'succeeded' -> pagamento aprovado e a encomenda volta a assigned / in_transit.
 */

require_once __DIR__ . '/../dal/ReweighDAL.php';
require_once __DIR__ . '/../dal/OrderDAL.php';
require_once __DIR__ . '/../dal/UserDAL.php';
require_once __DIR__ . '/../dal/PricingDAL.php';
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/OrderService.php';

class ReweighService
{
    private const VOLUMETRIC_FACTOR = 200;   // 1 m3 = 200 kg (enunciado, secção 5.1)

    private ReweighDAL $dal;

    public function __construct()
    {
        $this->dal = new ReweighDAL();
    }

    // ------------------------------------------------------------------
    // 1. ESTAFETA: REGISTAR O PESO REAL
    // ------------------------------------------------------------------

    public function measure(int $orderId, $actualWeight): array
    {
        $session   = AuthService::requireRole('courier');
        $courierId = (int) $session['courier_id'];

        $weight = filter_var($actualWeight, FILTER_VALIDATE_FLOAT);
        if ($orderId < 1) {
            throw new InvalidArgumentException('Choose a valid order.');
        }
        if ($weight === false || $weight <= 0 || $weight > 5000) {
            throw new InvalidArgumentException('Enter the measured weight in kg (greater than 0).');
        }
        $weight = round($weight, 2);

        Database::beginTransaction();
        try {
            // Só encomendas do estafeta, com a rota 'initiated' ou 'in_progress' (bloqueada com FOR UPDATE)
            $order = $this->dal->findAssignedOrder($orderId, $courierId);
            if ($order === null) {
                throw new RuntimeException('Weighing is only allowed at the Picked up stage for an order assigned to you.', 403);
            }
            if (($order['courier_phase'] ?? '') !== 'picked_up') {
                throw new RuntimeException('Weighing is only allowed at the Picked up stage.', 403);
            }
            // Uma única medição por encomenda: evita cobrar o RTO duas vezes
            if ($order['actual_weight_kg'] !== null) {
                throw new DomainException('The real weight of this order was already recorded.');
            }

            $totals = $this->dal->findDeclaredTotals($orderId);
            $declared   = (float) $totals['declared_weight_kg'];
            $volumetric = (float) $totals['total_volume_m3'] * self::VOLUMETRIC_FACTOR;

            // Tarifas usadas quando a encomenda foi criada (não as de hoje)
            $settingId = $order['pricing_setting_id'] !== null ? (int) $order['pricing_setting_id'] : null;
            $pricing = $this->dal->findPricing($settingId);
            if ($pricing === null) {
                throw new RuntimeException('Prices are not configured yet. Please contact the administrator.', 500);
            }

            // Fórmula do enunciado, agora com o peso real
            $km         = (float) $order['distance_km'];
            $rateKm     = (float) $pricing['rate_km'];
            $multiplier = $order['service_type'] === 'express' ? (float) $pricing['express_multiplier'] : 1.0;
            $chargeable = max($weight, $volumetric);
            $oldPrice   = (float) $order['price'];
            $newPrice   = round(((float) $pricing['fee_base'] + $km * $rateKm
                                 + $chargeable * (float) $pricing['rate_kg']) * $multiplier, 2);

            // Use today's saved tolerance, independently of the order's historical tariffs.
            $currentSettings = (new PricingDAL())->current();
            $marginPercent = $currentSettings['weight_margin_percent'] ?? null;
            if (!is_numeric($marginPercent) || !is_finite((float)$marginPercent) || (float)$marginPercent < 0 || (float)$marginPercent > 999.99) {
                throw new RuntimeException('Weight tolerance is not configured. Please contact the administrator.', 500);
            }
            $marginPercent = (float)$marginPercent;
            $maximumWeight = $declared * (1 + $marginPercent / 100);
            // Numerical epsilon only: the inclusive percentage boundary has no extra kg allowance.
            $isRto       = $weight - $maximumWeight > 0.000000001;
            $difference  = $isRto ? max(0.0, round($newPrice - $oldPrice, 2)) : 0.0;
            $distanceFee = $isRto ? round($km * $rateKm, 2) : 0.0;
            $rtoFee      = round($difference + $distanceFee, 2);

            $reason = $isRto ? sprintf(
                'Real weight (%.2f kg) is higher than declared (%.2f kg). New price %.2f EUR (was %.2f EUR): '
                . 'difference %.2f EUR + origin-destination distance %.2f km x %.2f EUR = %.2f EUR. '
                . 'Allowed weight margin: %.2f%% (maximum %.4f kg).',
                $weight, $declared, $newPrice, $oldPrice, $difference, $km, $rateKm, $rtoFee, $marginPercent, $maximumWeight
            ) : null;

            $now = $this->now();
            if (!$this->dal->saveMeasurement($orderId, $courierId, $weight, $rtoFee, $reason, $now)) {
                throw new DomainException('This order changed in the meantime. Refresh and try again.');
            }

            if ($rtoFee > 0) {
                (new UserDAL())->createNotification((int) $order['client_user_id'], null, 'rto',
                    sprintf('Order ORD-%d is on hold (RTO). %s Pay %.2f EUR to release it.', $orderId, $reason, $rtoFee));
            }

            Database::commit();
        } catch (Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        return [
            'order_id'           => $orderId,
            'actual_weight_kg'   => $weight,
            'weight_margin_percent' => $marginPercent,
            'maximum_weight_kg' => $maximumWeight,
            'declared_weight_kg' => round($declared, 2),
            'rto'                => $rtoFee > 0,
            'old_price'          => $oldPrice,
            'new_price'          => $newPrice,
            'rto_fee'            => $rtoFee,
            'reason'             => $reason,
        ];
    }

    // ------------------------------------------------------------------
    // 2. CLIENTE: PAGAR A DIFERENÇA NO MOCKGATEWAY
    // ------------------------------------------------------------------

    public function payRto(int $orderId, string $returnUrl): array
    {
        $session  = AuthService::requireRole('client');
        $clientId = (int) $session['client_id'];

        $order = $this->dal->findRtoOrderForClient($orderId, $clientId);
        if ($order === null) {
            throw new DomainException('This order has no outstanding RTO fee.');
        }
        if ($this->dal->hasApprovedRtoPayment($orderId)) {
            throw new DomainException('The RTO fee for this order is already paid.');
        }

        $method = (new OrderDAL())->findLastPaymentMethod($orderId) ?? 'card';

        // Mesmo pedido do WP1 (OrderService::gateway), com o valor em falta
        $intent = (new OrderService())->gateway('POST', '/v1/payment_intents', [
            'amount'        => round((float) $order['rto_fee'], 2),
            'currency'      => MOCKGATEWAY_CURRENCY,
            'description'   => "Trustport RTO fee ORD-$orderId",
            'customer'      => "client_$clientId",
            'receipt_email' => $session['email'],
            'metadata'      => ['order_id' => (string) $orderId, 'payment_type' => 'rto'],
            'return_url'    => $returnUrl,
        ]);
        $paymentUrl = $intent['next_action']['redirect_to_url']['url'] ?? null;
        if (empty($intent['id']) || !$paymentUrl) {
            throw new RuntimeException('The payment gateway did not return a payment page.', 502);
        }

        $this->dal->createRtoPayment($orderId, $method, $intent['id'], null);

        return ['payment_url' => $paymentUrl, 'payment_id' => $intent['id'], 'amount' => (float) $order['rto_fee']];
    }

    // ------------------------------------------------------------------
    // 3. CONFIRMAR O PAGAMENTO RTO (o servidor pergunta ao MockGateway)
    // ------------------------------------------------------------------

    public function confirmRtoPayment(string $reference): array
    {
        $session = AuthService::requireRole('client');

        $payment = $this->dal->findRtoPaymentByReference($reference);
        if ($payment === null || (int) $payment['client_id'] !== (int) $session['client_id']) {
            throw new DomainException('Payment not found.');
        }
        $orderId = (int) $payment['order_id'];

        if ($payment['payment_status'] !== 'pending') {
            return ['order_id' => $orderId, 'type' => 'rto', 'result' => $payment['payment_status']];
        }

        $intent = (new OrderService())->gateway('GET', '/v1/payment_intents/' . rawurlencode($reference));
        $status = $intent['status'] ?? '';

        if ($status === 'succeeded') {
            Database::beginTransaction();
            try {
                $payment = $this->dal->findRtoPaymentByReference($reference, true);
                if ($payment['payment_status'] !== 'pending') {
                    Database::commit();
                    return ['order_id' => $orderId, 'type' => 'rto', 'result' => $payment['payment_status']];
                }
                $fee        = (float) $payment['rto_fee'];
                $commission = round($fee * (float) $payment['platform_commission_percent'] / 100, 2);
                $now        = $this->now();

                $this->dal->approveRtoPayment((int) $payment['payment_id'], round($fee - $commission, 2), $commission, $now);
                $this->dal->releaseRtoOrder($orderId, $now);

                (new UserDAL())->createNotification((int) $session['user_id'], null, 'payment',
                    sprintf('Payment of %.2f EUR for the RTO fee of order ORD-%d was approved. The delivery can continue.', $fee, $orderId));
                Database::commit();
            } catch (Throwable $e) {
                Database::rollBack();
                throw $e;
            }
            return ['order_id' => $orderId, 'type' => 'rto', 'result' => 'approved'];
        }

        if ($status === 'canceled') {
            $this->dal->declineRtoPayment((int) $payment['payment_id']);
            return ['order_id' => $orderId, 'type' => 'rto', 'result' => 'declined'];
        }

        return ['order_id' => $orderId, 'type' => 'rto', 'result' => 'pending', 'gateway_status' => $status];
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon')))->format('Y-m-d H:i:s');
    }
}