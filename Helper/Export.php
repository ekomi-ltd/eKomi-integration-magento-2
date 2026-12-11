<?php
/**
 * EkomiIntegration Helper
 *
 * @category    Ekomi
 * @copyright   Copyright (c) 2019 Ekomi ltd (http://www.ekomi.de)
 * @license     http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 */

namespace Ekomi\EkomiIntegration\Helper;

use Magento\Framework\App\Helper\AbstractHelper;
use Ekomi\EkomiIntegration\Helper\Data as DataHelper;
use Ekomi\EkomiIntegration\Helper\OrderData;
use Magento\Store\Model\StoreRepository;
use Magento\Sales\Model\OrderRepository;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\App\ObjectManager;
use Psr\Log\LoggerInterface;

    /**
 * Class Data
 *
 * @package Ekomi\EkomiIntegration\Helper
 */
class Export extends AbstractHelper
{
    const EXPORT_METHOD_CRON = 'cron';
    /**
     * @var DataHelper
     */
    protected $dataHelper;

    /**
     * @var OrderData
     */
    private $orderDatahelper;

    /**
     * @var StoreRepository
     */
    protected $storeRepository;

    /**
     * @var OrderRepository
     */
    protected $orderRepository;

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteriaBuilder;

    /**
     * @var DateTime
     */
    protected $date;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Export constructor.
     * @param Data $dataHelper
     * @param OrderData $orderDatahelper
     * @param StoreRepository $storeRepository
     * @param OrderRepository $orderRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param DateTime $date
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        DataHelper $dataHelper,
        OrderData $orderDatahelper,
        StoreRepository $storeRepository,
        OrderRepository $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        DateTime $date,
        $logger = null
    )
    {
        $this->dataHelper = $dataHelper;
        $this->orderDatahelper = $orderDatahelper;
        $this->storeRepository = $storeRepository;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->date = $date;
        // Optional and untyped for backward compatibility (stale generated DI
        // code) and PHP 5.5-8.5 support; resolved via ObjectManager if absent.
        $this->logger = $logger instanceof LoggerInterface
            ? $logger
            : ObjectManager::getInstance()->get(LoggerInterface::class);
    }

    /**
     * Export Orders to eKomi
     * @return array
     */
    public function exportOrders()
    {
        $response = [];
        $stores = $this->getStores();
        foreach ($stores as $storeId => $storeName) {
            // One failing store must not stop the export of the others.
            try {
                if (!$this->dataHelper->getIsActive($storeId) ||
                    $this->dataHelper->getExportMethod($storeId) !== self::EXPORT_METHOD_CRON
                ) {
                    continue;
                }

                $orders = $this->getOrders($storeId);
                $response[$storeId] = $this->processOrders($orders, $storeId);
            } catch (\Exception $e) {
                $this->logStoreFailure($storeId, $e);
            } catch (\Throwable $e) {
                $this->logStoreFailure($storeId, $e);
            }
        }

        return $response;
    }

    /**
     * @return array
     */
    public function getStores()
    {
        $stores = $this->storeRepository->getList();
        $storeList = array();
        foreach ($stores as $store) {
            $storeId = $store["store_id"];
            $storeName = $store["name"];
            $storeList[$storeId] = $storeName;
        }

        return $storeList;
    }

    /**
     * @param integer $storeId
     * @return array
     */
    public function getOrders($storeId)
    {
        $turnaroundTime = $this->dataHelper->getTurnaroundTime($storeId);
        $fromDate = $this->date->gmtDate(
            'Y-m-d H:i:s',
            strtotime('-' . $turnaroundTime . ' days')
        );
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter('store_id', $storeId, 'eq')
            ->addFilter('created_at', $fromDate, 'gteq')
            ->create();
        $orderList = $this->orderRepository->getList($searchCriteria)->getItems();

        return $orderList;
    }

    /**
     * @param array $orders
     * @param integer $storeId
     * @return array
     */
    public function processOrders($orders, $storeId)
    {
        $response = [];
        $statuses = explode(',', (string)$this->dataHelper->getOrderStatus($storeId));
        foreach ($orders as $order) {
            // One failing order must not stop the export of the others.
            try {
                if ((is_array($statuses) && !empty($statuses) && !in_array($order->getStatus(), $statuses))) {
                    continue;
                }

                $orderData = $this->orderDatahelper->getRequiredFields($order, $storeId);
                if ($this->orderDatahelper->isExportable($orderData)) {
                    $response[$order->getIncrementId()] = $this->orderDatahelper->sendOrderData($orderData);
                }
            } catch (\Exception $e) {
                $this->logOrderFailure($order, $e);
            } catch (\Throwable $e) {
                $this->logOrderFailure($order, $e);
            }
        }

        return $response;
    }

    /**
     * @param int|string $storeId
     * @param \Exception|\Throwable $e
     * @return void
     */
    private function logStoreFailure($storeId, $e)
    {
        try {
            $this->logger->error(
                'eKomi cron order export failed for store ' . $storeId . ': ' . $e->getMessage()
            );
        } catch (\Exception $logException) {
            // Never let logging stop the export loop.
        } catch (\Throwable $logException) {
            // Never let logging stop the export loop.
        }
    }

    /**
     * @param mixed $order
     * @param \Exception|\Throwable $e
     * @return void
     */
    private function logOrderFailure($order, $e)
    {
        try {
            $incrementId = is_object($order) ? $order->getIncrementId() : 'unknown';
            $this->logger->error(
                'eKomi cron order export failed for order ' . $incrementId . ': ' . $e->getMessage()
            );
        } catch (\Exception $logException) {
            // Never let logging stop the export loop.
        } catch (\Throwable $logException) {
            // Never let logging stop the export loop.
        }
    }
}
