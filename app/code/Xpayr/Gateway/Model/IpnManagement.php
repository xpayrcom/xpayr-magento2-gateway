<?php
namespace Xpayr\Gateway\Model;

use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Sales\Model\Order;
use Xpayr\Gateway\Api\IpnManagementInterface;
use Xpayr\Gateway\Helper\Data as XpayrHelper;

class IpnManagement implements IpnManagementInterface
{
    private OrderRepositoryInterface $orderRepository;
    private SearchCriteriaBuilder $searchCriteriaBuilder;
    private XpayrHelper $helper;

    public function __construct(
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        XpayrHelper $helper
    ) {
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->helper = $helper;
    }

    public function post($param = null)
    {
        $raw = (string) file_get_contents('php://input');

        $secret = trim((string) $this->helper->getConfig('webhook_secret'));
        // Encrypted values start with 0:X: prefix — decrypt them
        if (str_starts_with($secret, '0:')) {
            $encryptor = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Framework\Encryption\EncryptorInterface::class);
            $secret = trim((string) $encryptor->decrypt($secret));
        }
        if ($secret === '') {
            // Fail closed: never accept an unsigned webhook.
            return json_encode(['error' => true, 'message' => 'Webhook secret not configured']);
        }
        if (!XpayrWebhookGuard::verifySignature($raw, $_SERVER['HTTP_X_XPAYR_SIGNATURE'] ?? '', $secret)) {
            return json_encode(['error' => true, 'message' => 'Invalid signature']);
        }

        $event = XpayrWebhookGuard::parseEvent($raw);
        if ($event === null) {
            return json_encode(['error' => true, 'message' => 'Invalid JSON']);
        }

        $eventType = $event['type'];
        $incrementId = (string) ($event['metadata']['magento_order_id'] ?? '');
        if ($incrementId === '' || $event['session_id'] === '') {
            return json_encode(['error' => true, 'message' => 'Order reference missing']);
        }
        if (!in_array($eventType, ['payment.completed', 'payment.failed', 'payment.expired'], true)) {
            return json_encode(['error' => false, 'message' => 'ignored']);
        }

        $criteria = $this->searchCriteriaBuilder
            ->addFilter('increment_id', $incrementId, 'eq')
            ->setPageSize(1)
            ->create();

        $orders = $this->orderRepository->getList($criteria)->getItems();
        $order = reset($orders);
        if (!$order) {
            return json_encode(['error' => true, 'message' => 'Order not found']);
        }

        // A valid signature is not enough: ask the XPayr API about this session and make sure
        // it belongs to this order, is live, and covers the order total.
        $storeId = $order->getStoreId();
        $secretKey = $this->helper->getSecretKey($storeId);
        $payment = $order->getPayment();
        $storedSession = $payment ? (string) $payment->getAdditionalInformation('xpayr_session_id') : '';

        $api = XpayrWebhookGuard::fetchSession($this->helper->getApiBaseUrl($storeId), $secretKey, $event['session_id']);
        if (empty($api['ok'])) {
            // Let XPayr retry later instead of trusting the payload.
            throw new \Magento\Framework\Webapi\Exception(__('XPayr API could not confirm this payment.'), 0, 503);
        }

        $verdict = XpayrWebhookGuard::evaluate($event, $api, [
            'order_ref' => $incrementId,
            'ref_keys' => ['magento_order_id'],
            'order_total' => (float) $order->getBaseGrandTotal(),
            'currency' => (string) $this->helper->getConfig('currency', $storeId),
            'secret_key' => $secretKey,
            'stored_session' => $storedSession,
            'require_paid' => $eventType === 'payment.completed',
        ]);
        if (empty($verdict['ok'])) {
            $order->addCommentToStatusHistory(__('XPayr webhook rejected (%1).', $verdict['reason']));
            $this->orderRepository->save($order);
            return json_encode(['error' => true, 'message' => 'rejected', 'reason' => $verdict['reason']]);
        }

        $awaitingPayment = in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true);
        if (!$awaitingPayment) {
            // Paid, cancelled, shipped or closed orders are never changed by a webhook.
            return json_encode(['error' => false, 'message' => 'order is not awaiting payment']);
        }

        if ($eventType === 'payment.completed') {
            $paidStatus = (string) $this->helper->getConfig('status_order_paid', $storeId);
            if ($paidStatus === '') {
                $paidStatus = 'processing';
            }
            $order->setState(Order::STATE_PROCESSING)->setStatus($paidStatus);
            $order->addCommentToStatusHistory(__('XPayr payment completed and confirmed by the XPayr API (session %1).', $event['session_id']));
        } elseif ($eventType === 'payment.failed') {
            $order->setState(Order::STATE_CANCELED)->setStatus(Order::STATE_CANCELED);
            $order->addCommentToStatusHistory(__('XPayr payment failed (webhook).'));
        } else {
            $order->setState(Order::STATE_CANCELED)->setStatus(Order::STATE_CANCELED);
            $order->addCommentToStatusHistory(__('XPayr payment expired (webhook).'));
        }

        $this->orderRepository->save($order);

        return json_encode(['error' => false, 'message' => 'ok']);
    }
}
