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
     */
    private $curl;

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
     * @param Curl $curl
     * @param Data $dataHelper
     * @param LoggerInterface $logger
     */
    public function __construct(
        Curl $curl,
        DataHelper $dataHelper,
        LoggerInterface $logger
    )
    {
        $this->curl = $curl;
        $this->dataHelper = $dataHelper;
        $this->logger = $logger;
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
            // Magento's Curl client expects headers as name => value pairs.
            // The Plugins Dashboard reads the raw JSON request body.
            $this->curl->setHeaders(['Content-Type' => 'application/json']);
            $this->curl->setTimeout(self::PD_REQUEST_TIMEOUT);
            $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, self::PD_CONNECT_TIMEOUT);
            $this->curl->setOption(CURLOPT_RETURNTRANSFER, true);
            $this->curl->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
            $this->curl->setOption(CURLOPT_POSTFIELDS, json_encode($orderData));
            $this->curl->post(self::PD_ORDERS_API_URL, $orderData);
            $response = $this->curl->getBody();

            $status = (int)$this->curl->getStatus();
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
