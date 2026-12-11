<?php
/**
 * EkomiIntegration observer for sending orders to eKomi on status change event
 *
 * @category    Ekomi
 * @copyright   Copyright (c) 2019 Ekomi ltd (http://www.ekomi.de)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace Ekomi\EkomiIntegration\Observer;

use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Event\Observer;
use Ekomi\EkomiIntegration\Helper\Data as DataHelper;
use Ekomi\EkomiIntegration\Helper\OrderData;
use Psr\Log\LoggerInterface;
use Magento\Framework\App\ObjectManager;

/**
 * Class SendOrderToEkomi
 *
 * @package Ekomi\EkomiIntegration\Observer
 */
class SendOrderToEkomi implements ObserverInterface
{
    const EXPORT_METHOD_STATUS = 'status';

    /**
     * @var DataHelper
     */
    private $dataHelper;

    /**
     * @var OrderData
     */
    private $orderDataHelper;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * SendOrderToEkomi constructor.
     * @param DataHelper $dataHelper
     * @param OrderData $orderDataHelper
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        DataHelper $dataHelper,
        OrderData $orderDataHelper,
        $logger = null
    ) {
        $this->dataHelper = $dataHelper;
        $this->orderDataHelper = $orderDataHelper;
        // Optional and untyped for backward compatibility (stale generated DI
        // code) and PHP 5.5-8.5 support; resolved via ObjectManager if absent.
        $this->logger = $logger instanceof LoggerInterface
            ? $logger
            : ObjectManager::getInstance()->get(LoggerInterface::class);
    }

    /**
     * @param Observer $observer
     * @return string|bool
     */
    public function execute(Observer $observer)
    {
        // The export runs inside the order save transaction. It must never
        // throw, otherwise an eKomi outage would break order saving/checkout.
        try {
            return $this->exportOrder($observer);
        } catch (\Exception $e) {
            $this->logFailure($e);
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }

        return false;
    }

    /**
     * @param Observer $observer
     * @return string|bool|null
     */
    private function exportOrder(Observer $observer)
    {
        $response = false;
        $order = $observer->getEvent()->getOrder();
        $storeId = $order->getStoreId();
        $statuses = explode(',', (string)$this->dataHelper->getOrderStatus($storeId));

        if (!$this->dataHelper->getIsActive($storeId) ||
            $this->dataHelper->getExportMethod($storeId) !== self::EXPORT_METHOD_STATUS ||
            (is_array($statuses) && !empty($statuses) && !in_array($order->getStatus(), $statuses))
        ) {
            return $response;
        }

        $orderData = $this->orderDataHelper->getRequiredFields($order, $storeId);
        if ($this->orderDataHelper->isExportable($orderData)) {
            $response = $this->orderDataHelper->sendOrderData($orderData);
        }

        return $response;
    }

    /**
     * @param \Exception|\Throwable $e
     * @return void
     */
    private function logFailure($e)
    {
        try {
            $this->logger->error('eKomi order export failed: ' . $e->getMessage());
        } catch (\Exception $logException) {
            // Never let logging break the order save.
        } catch (\Throwable $logException) {
            // Never let logging break the order save.
        }
    }
}
