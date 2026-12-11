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
use Magento\Sales\Model\Order;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\App\ObjectManager;
use Ekomi\EkomiIntegration\Helper\Data as DataHelper;
use Psr\Log\LoggerInterface;

/**
 * Class OrderData
 *
 * @package Ekomi\EkomiIntegration\Helper
 */
class OrderData extends AbstractHelper
{
    const PD_ORDERS_API_URL = 'https://plugins-dashboard.ekomiapps.de/api/v1/order';

    /**
     * Total request timeout in seconds. Kept short because the export can run
     * synchronously inside the order save (sales_order_save_after).
     */
    const PD_REQUEST_TIMEOUT = 10;

    /**
     * Connection timeout in seconds.
     */
    const PD_CONNECT_TIMEOUT = 3;

    /**
     * @var Curl
     * @deprecated A fresh client is created per request via $curlFactory.
     */
    private $curl;

    /**
     * @var CurlFactory
     */
    private $curlFactory;

    /**
     * @var DataHelper
     */
    protected $dataHelper;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * OrderData constructor.
     * @param Curl $curl Kept for backward compatibility, no longer used for requests.
     * @param Data $dataHelper
     * @param LoggerInterface $logger
     * @param CurlFactory|null $curlFactory Optional; a Curl client is created lazily per request.
     */
    public function __construct(
        Curl $curl,
        DataHelper $dataHelper,
        LoggerInterface $logger,
        $curlFactory = null
    )
    {
        $this->curl = $curl;
        $this->dataHelper = $dataHelper;
        $this->logger = $logger;
        // Optional and untyped for backward compatibility. Only stored here:
        // nothing is resolved in the constructor, because CurlFactory is
        // generated code and resolving it could fail while the observer is
        // being built (outside its try/catch). See createCurlClient().
        $this->curlFactory = $curlFactory;
    }

    /**
     * Creates a fresh Curl client for one request. Called inside the
     * try/catch of sendOrderData(), so any failure here is caught and logged.
     *
     * @return Curl
     */
    private function createCurlClient()
    {
        if (is_object($this->curlFactory) && method_exists($this->curlFactory, 'create')) {
            return $this->curlFactory->create();
        }

        return ObjectManager::getInstance()->create(Curl::class);
    }

    /**
     * Whether the payload built by getRequiredFields() is worth sending.
     *
     * @param mixed $orderData
     * @return bool
     */
    public function isExportable($orderData)
    {
        $reason = null;
        if (!is_array($orderData)) {
            $reason = 'no payload';
        } elseif (empty($orderData['shop_id'])) {
            $reason = 'no shop id configured';
        } elseif (empty($orderData['order_data'])) {
            $reason = 'no order data';
        }

        if ($reason === null) {
            return true;
        }

        $transactionId = is_array($orderData) && isset($orderData['order_data']['transaction_id'])
            ? $orderData['order_data']['transaction_id']
            : 'unknown';
        $this->logger->info('eKomi order export skipped for order ' . $transactionId . ': ' . $reason);

        return false;
    }

    /**
     * Extract and format configuration fields and required order data
     *
     * @param Order $order
     * @param int $storeId
     * @return array
     */
    public function getRequiredFields($order, $storeId)
    {
        return [
            'shop_id' => $this->dataHelper->getShopId($storeId),
            'interface_password' => $this->dataHelper->getShopPw($storeId),
            'order_data' => $this->getOrderData($order, $storeId),
            'mode' => $this->dataHelper->getReviewMod($storeId),
            'product_identifier' => $this->dataHelper->getProductIdentifier($storeId),
            'exclude_products' => $this->dataHelper->getExcludeProducts($storeId),
            'product_reviews' => (int) $this->dataHelper->getProductReview($storeId),
            'plugin_name' => 'magento'
        ];
    }

    /**
     * Extracts required data from Order object
     *
     * @param Order $order
     * @param int $storeId
     * @return array
     */
    protected function getOrderData($order, $storeId)
    {
        $addressData  = $this->getAddressData($order);
        $productsData = $this->getProductsData($order);

        return [
            'transaction_id' => $order->getIncrementId(),
            'transaction_time' => $order->getCreatedAt(),
            'status' => $order->getStatus(),
            'email' => $order->getCustomerEmail(),
            'customer_id' => $order->getCustomerId() ? $order->getCustomerId() : 'guest_' . $order->getIncrementId(),
            'address' => $addressData,
            'products' => $productsData,
            'sender_name'  => $this->dataHelper->getStoreName($storeId),
            'sender_email' => $this->dataHelper->getStoreEmail($storeId)
        ];
    }

    /**
     * Extracts Required address fields from Order object
     *
     * @param Order $order
     * @return array
     */
    protected function getAddressData($order)
    {
        $address = $order->getShippingAddress();
        if (!$address) {
            $address = $order->getBillingAddress();
        }

        return [
            'first_name' => $address->getFirstname(),
            'last_name' => $address->getLastname(),
            "telephone" => $address->getTelephone(),
            "country" => $address->getCountryId(),
        ];
    }

    /**
     * Extracts Required product fields from order object
     *
     * @param Order $order
     * @return array
     */
    protected function getProductsData($order)
    {
        $products = [];
        $items = $order->getAllVisibleItems();
        foreach ($items as $item) {
            $product = $item->getProduct();

            if (empty($product)) {
                continue;
            }

            $image_url = '';
            if ($product->getThumbnail() != 'no_selection') {
                $store = $order->getStore();
                $baseUrl = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA);
                $imageUrl = $baseUrl . 'catalog/product' . $product->getImage();
                $image_url = mb_convert_encoding($imageUrl, 'UTF-8', 'ISO-8859-1');
            }
            $canonicalUrl = $product->getUrlModel()->getUrl($product, ['_ignore_category' => true]);

            $products[] = [
                'id' => $product->getId(),
                'sku' => $product->getSku(),
                'type' => $product->getTypeId(),
                'name' => $product->getName(),
                'description' => htmlspecialchars((string)$product->getDescription()),
                'url' => $product->getUrl(),
                'image_url' => $image_url,
                'canonicalUrl' => $canonicalUrl,
            ];
        }

        return $products;
    }


    /**
     * Exports formatted Json to Plugins Dashboard
     *
     * @param array $orderData
     * @return null|string
     */
    public function sendOrderData($orderData)
    {
        if (!$this->dataHelper->isTermsAndConditionsAccepted()) {
            return null;
        }

        $response = null;
        try {
            $payload = json_encode($orderData);
            if ($payload === false) {
                $transactionId = isset($orderData['order_data']['transaction_id'])
                    ? $orderData['order_data']['transaction_id']
                    : 'unknown';
                $this->logger->error(
                    'eKomi order export skipped for order ' . $transactionId
                    . ': payload could not be JSON-encoded (' . json_last_error_msg() . ')'
                );
                return null;
            }

            // Fresh client per request (created lazily, inside this try), so
            // method, payload and timeouts never leak into other users of a
            // shared Curl instance.
            $curl = $this->createCurlClient();
            // Magento's Curl client expects headers as name => value pairs.
            // The Plugins Dashboard reads the raw JSON request body.
            $curl->setHeaders(['Content-Type' => 'application/json']);
            $curl->setTimeout(self::PD_REQUEST_TIMEOUT);
            $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::PD_CONNECT_TIMEOUT);
            $curl->setOption(CURLOPT_RETURNTRANSFER, true);
            $curl->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
            // The JSON body is set as a user option, which overrides the
            // POSTFIELDS that post() builds from its (empty) params.
            $curl->setOption(CURLOPT_POSTFIELDS, $payload);
            $curl->post(self::PD_ORDERS_API_URL, []);
            $response = $curl->getBody();

            $status = (int)$curl->getStatus();
            if ($status >= 400) {
                $this->logger->warning(
                    'eKomi order export: Plugins Dashboard responded with HTTP ' . $status
                );
            }
        } catch (\Exception $e) {
            $this->logger->error('eKomi order export failed: ' . $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('eKomi order export failed: ' . $e->getMessage());
        }

        return $response;
    }
}
