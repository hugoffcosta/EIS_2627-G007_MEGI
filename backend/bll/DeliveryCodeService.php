<?php
/**
 * Camada de Lógica de Negócio (BLL) - WP5: código de verificação na entrega.
 *
 * 1. generate(): quando um estafeta aceita a encomenda, o sistema gera um código aleatório de 6 dígitos.
 *    O cliente recebe-o numa notificação e pode descarregar um ficheiro .txt (simula o SMS/email).
 * 2. verify():   ao terminar a entrega, o estafeta introduz o código do destinatário junto com o e-POD.
 *    Sem o código certo, a encomenda não passa a entregue.
 * O estafeta nunca recebe o código do servidor: só o destinatário o conhece.
 */

require_once __DIR__ . '/../dal/DeliveryCodeDAL.php';
require_once __DIR__ . '/../dal/UserDAL.php';
require_once __DIR__ . '/AuthService.php';

class DeliveryCodeService
{
    private DeliveryCodeDAL $dal;

    public function __construct()
    {
        $this->dal = new DeliveryCodeDAL();
    }

    /** Chamado dentro da transação de OrderService::accept(). */
    public function generate(int $orderId): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->dal->saveCode($orderId, $code);

        $clientUserId = $this->dal->findClientUserId($orderId);
        if ($clientUserId !== null) {
            (new UserDAL())->createNotification($clientUserId, null, 'delivery_code', sprintf(
                'A courier accepted order ORD-%d. Your delivery code is %s. Give it to the courier only when you receive the parcel.',
                $orderId, $code
            ));
        }
    }

    /**
     * Chamado dentro da transação de OrderService::updateStatus() ao completar a entrega.
     * $order é a linha de orders bloqueada. Entregas num ponto de recolha não têm o destinatário presente,
     * por isso aí o código não é pedido (fica a assinatura do responsável do ponto).
     */
    public function verify(array $order, string $code, bool $pickupPoint, string $at): void
    {
        $expected = $order['delivery_code'] ?? null;
        if ($expected === null || $expected === '' || $pickupPoint) {
            return;   // encomendas aceites antes do WP5 não têm código
        }
        $code = preg_replace('/\D/', '', $code);
        if ($code === '') {
            throw new InvalidArgumentException('Enter the 6-digit delivery code given by the recipient.');
        }
        if (!hash_equals((string) $expected, $code)) {
            throw new DomainException('The delivery code is not correct. Ask the recipient to check the code and try again.');
        }
        $this->dal->markValidated((int) $order['order_id'], $at);
    }

    /** Ficheiro .txt com o código, para o cliente descarregar. */
    public function textFile(int $orderId): array
    {
        $session = AuthService::requireRole('client');
        $order = $this->dal->findForClient($orderId, (int) $session['client_id']);
        if ($order === null) {
            throw new DomainException('Order not found.');
        }
        if (empty($order['delivery_code'])) {
            throw new DomainException('This order does not have a delivery code yet. It is created when a courier accepts the order.');
        }

        $lines = [
            'TrustPort - Delivery code',
            '=========================',
            '',
            'Order:          ORD-' . $order['order_id'],
            'Recipient:      ' . $order['client_name'],
            'Delivery to:    ' . ($order['dropoff_address'] ?? ''),
            '',
            'DELIVERY CODE:  ' . $order['delivery_code'],
            '',
            'Give this code to the courier only when you receive the parcel.',
            'The courier enters it with the electronic proof of delivery (e-POD).',
            $order['code_validated_at'] ? 'Validated on:   ' . $order['code_validated_at'] : '',
        ];

        return [
            'filename' => 'trustport_ORD-' . $order['order_id'] . '_delivery_code.txt',
            'content'  => implode("\r\n", $lines) . "\r\n",
        ];
    }
}
