<?php

/**
 * Copyright © Chris Mallory All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace ChrisMallory\FreeShippingProgressBar\ViewModel\Cart;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\ScopeInterface;

class ProgressBar implements ArgumentInterface
{
    /**
     * System XML config path for ChrisMallory_FreeShippingBanner - Uses
     * default checkout cart section
     */
    protected const CHECKOUT_CART_XML_CONFIG_PATH = 'checkout/cart/';
    /**
     * System XML config path for core Free Shipping method
     */
    protected const CARRIERS_FREE_SHIPPING_XML_CONFIG_PATH = 'carriers/freeshipping/';
    /**
     * @var ScopeConfigInterface $scopeConfig
     */
    protected $scopeConfig;
    /**
     * @var Session $session
     */
    protected $session;
    /**
     * @var PriceCurrencyInterface $priceCurrency
     */
    protected $priceCurrency;

    /**
     * Countdown constructor.
     *
     * @param  ScopeConfigInterface   $scopeConfig
     * @param  Session                $session
     * @param  PriceCurrencyInterface $priceCurrency
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        Session $session,
        PriceCurrencyInterface $priceCurrency,
        private \Magento\Customer\Model\Session $customerSession,
        private \Amasty\ShippingTableRates\Model\ResourceModel\Rate\CollectionFactory $collectionFactory,
        private Registry $registry,
        private ProductREpositoryInterface $productRepository,
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->session = $session;
        $this->priceCurrency = $priceCurrency;
    }

    private function getQuote()
    {
        return $this->session->getQuote();
    }

    private function getCurrentProduct()
    {
        return $this->registry->registry('current_product');
    }

    private function getProductFromItem($item)
    {
        return $this->productRepository->getById($item->getProductId());
    }

    public function getShippingTypes()
    {
        $quote = $this->getQuote();
        $items = $quote->getAllVisibleItems();
        $shippingTypes = [];
        foreach ($items as $item) {
            $product = $this->getProductFromItem($item);
            $shippingTypes[] = (int)$product->getAmShippingType();
        }
        $shippingTypes[] = (int)$this->getCurrentProduct()->getAmShippingType();
        return array_unique($shippingTypes);
    }

    /**
     * Get minimum order total required to be eligible for free shipping
     *
     * @return float
     */
    public function getFreeShippingMinValue(int $shippingType): float
    {
        if ($this->scopeConfig->getValue(
            self::CHECKOUT_CART_XML_CONFIG_PATH . 'use_freeshipping_method_config',
            ScopeInterface::SCOPE_STORE
        ) && $this->scopeConfig->getValue(
            self::CARRIERS_FREE_SHIPPING_XML_CONFIG_PATH . 'active',
            ScopeInterface::SCOPE_STORE
        )) {
            $minValue = $this->getFreeShippingMethodMinValue();
        } elseif ((float)$this->scopeConfig->getValue(
            self::CHECKOUT_CART_XML_CONFIG_PATH . 'freeshipping_progress_min_total',
            ScopeInterface::SCOPE_STORE
        )) {
            $minValue = (float)$this->scopeConfig->getValue(
                self::CHECKOUT_CART_XML_CONFIG_PATH . 'freeshipping_progress_min_total',
                ScopeInterface::SCOPE_STORE
            );
        } else {
            $minValue = $this->getMinRateFromActiveMethods($shippingType);
        }
        return $minValue;
    }

    public function getFreeShippingMethodMinValue(): float
    {
        return (float)$this->scopeConfig->getValue(
            self::CARRIERS_FREE_SHIPPING_XML_CONFIG_PATH . 'free_shipping_subtotal',
            ScopeInterface::SCOPE_STORE
        );
    }

    /**
     * Get current quote/cart total
     *
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getCurrentTotal(int $shippingType): float
    {
        $quote = $this->getQuote();
        if (!$this->scopeConfig->getValue(
            self::CHECKOUT_CART_XML_CONFIG_PATH . 'freeshipping_progress_use_subtotal',
            ScopeInterface::SCOPE_STORE
        )) {

            return $this->getTotalByShippingType($shippingType);
        }
        if ($this->scopeConfig->getValue(
            self::CHECKOUT_CART_XML_CONFIG_PATH . 'freeshipping_progress_subtotal_includes_discount',
            ScopeInterface::SCOPE_STORE
        )) {

            return $this->getTotalByShippingType($shippingType, true);
        }

        return $quote->getSubtotal();
    }

    /**
     * Validate if current order total is free shipping eligible
     *
     * @return bool
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function isFreeShippingEligible(int $shippingType): bool
    {
        if ($this->scopeConfig->getValue(self::CHECKOUT_CART_XML_CONFIG_PATH
            . 'freeshipping_progress_enable', ScopeInterface::SCOPE_STORE)) {
            $currentTotal = $this->getCurrentTotal($shippingType);
            if ($this->scopeConfig->getValue(
                self::CHECKOUT_CART_XML_CONFIG_PATH . 'use_freeshipping_method_config',
                ScopeInterface::SCOPE_STORE
            )) {
                if ($this->scopeConfig->getValue(
                    self::CARRIERS_FREE_SHIPPING_XML_CONFIG_PATH . 'active',
                    ScopeInterface::SCOPE_STORE
                )) {
                    return ($currentTotal >= $this->getFreeShippingMethodMinValue());
                }

                return false;
            }

            return ($currentTotal >= $this->getFreeShippingMinValue($shippingType));
        }

        return false;
    }

    /**
     * Get difference between minimum order total for free shipping current
     * order total
     *
     * @return float
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getFreeShippingDifference(int $shippingType): float
    {
        return $this->getFreeShippingMinValue($shippingType) - $this->getCurrentTotal($shippingType);
    }

    /**
     * Get percentage completed towards free shipping
     *
     * @return float
     * @throws LocalizedException
     * @throws NoSuchEntityException
     */
    public function getFreeShippingCompletionPercent(int $shippingType): float
    {
        return ($this->getCurrentTotal($shippingType) / $this->getFreeShippingMinValue($shippingType)) * 100;
    }

    /**
     * @param  float $price
     * @param  int   $precision
     * @return string
     */
    public function getFormattedPrice(float $price, int $precision = 2): string
    {
        return $this->priceCurrency->format($price, false, $precision);
    }

    private function getMinRateFromActiveMethods(int $shippingType): float
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('cost_base', 0)
            ->addFieldToFilter('shipping_type', $shippingType);
        return (float)$collection->getFirstItem()->getData('price_from');
    }

    private function getTotalByShippingType(int $shippingType, bool $subtotalIncludesDiscount = false): float
    {
        $quote = $this->getQuote();
        $items = $quote->getAllVisibleItems();
        $total = 0;
        foreach ($items as $item) {
            $product = $this->getProductFromItem($item);
            if ((int)$product->getAmShippingType() === $shippingType) {
                switch ($subtotalIncludesDiscount) {
                    case false:
                        $total += $item->getPriceInclTax();
                        break;
                    case true:
                        $total += $item->getPriceInclTax() - $item->getDiscountAmountInclTax();
                        break;
                    default:
                        $total += $item->getPriceInclTax();
                }
            }
        }
        return $total;
    }
}
