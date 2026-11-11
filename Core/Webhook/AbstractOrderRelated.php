<?php
/**
 * PostFinanceCheckout OXID
 *
 * This OXID module enables to process payments with PostFinanceCheckout (https://postfinance.ch/en/business/products/e-commerce/postfinance-checkout-all-in-one.html/).
 *
 * @package Whitelabelshortcut\PostFinanceCheckout
 * @author customweb GmbH (http://www.customweb.com/)
 * @license http://www.apache.org/licenses/LICENSE-2.0  Apache Software License (ASL 2.0)
 */
namespace Pfc\PostFinanceCheckout\Core\Webhook;

use Monolog\Logger;
use Pfc\PostFinanceCheckout\Core\PostFinanceCheckoutModule;
use Pfc\PostFinanceCheckout\Core\Exception\OptimisticLockingException;
use Pfc\PostFinanceCheckout\Core\Exception\OrderNotFoundException;

/**
 * Abstract webhook processor for order related entities.
 */
abstract class AbstractOrderRelated extends AbstractWebhook
{
	const NO_ORDER = 1;
	const OPTIMISTIC_RETRIES = 6;
	const SECONDS_TO_WAIT = 1;

    /**
     * Processes the received order related webhook request.
     * @param Request $request
     * @throws \Exception
     */
    public function process(Request $request)
    {
        if ($request->getSpaceId() != PostFinanceCheckoutModule::settings()->getSpaceId()) {
            throw new \Exception("Received webhook with space id {$request->getSpaceId()} in store which is configured for space id " . PostFinanceCheckoutModule::settings()->getSpaceId());
        }

        for($i = 0; $i <= self::OPTIMISTIC_RETRIES; $i++) {
            try {
                PostFinanceCheckoutModule::getUtilsObject()->resetInstanceCache(\OxidEsales\Eshop\Application\Model\Order::class);
                PostFinanceCheckoutModule::getUtilsObject()->resetInstanceCache(\Pfc\PostFinanceCheckout\Application\Model\Transaction::class);

                $entity = $this->loadEntity($request);
                $orderId = $this->getOrderId($entity);

                $previousShopId = $this->switchToOrderShop($orderId, $request);
                try {
                    try {
                        $order = $this->loadOrder($orderId);
                    } catch (OrderNotFoundException $e) {
                        if ($entity->getModelName() == 'Transaction' && ($entity->getState() == 'FAILED' || $entity->getState() == 'PENDING')) {
                            // For FAILED state, most likely the order was never created. So we just log and ignore.
                            PostFinanceCheckoutModule::log(Logger::ERROR, "Ignoring failed webhook for non existing order with id $orderId.");
                            return;
                        }
                        PostFinanceCheckoutModule::log(Logger::ERROR, "Could not load order with id $orderId for webhook processing: " . $e->getMessage());
                        throw $e;
                    }
                
                    \OxidEsales\Eshop\Core\Registry::getLang()->setBaseLanguage($order->getOrderLanguage());

                    if(!$order->getPostFinanceCheckoutTransaction() || !$order->getPostFinanceCheckoutTransaction()->getId()){
                        throw new \Exception("Transaction could not be loaded on order.");
                    }

                    if($this->processOrderRelatedInner($order, $entity)) {
                        if(!$order->getPostFinanceCheckoutTransaction()->save() || !$order->save()) {
                            throw new \Exception('Unable to save order');
                        }
                    }
                    return;
                } finally {
                    $this->restoreShop($previousShopId);
                }
            } catch (OptimisticLockingException $e) {
	        	if ($i < self::OPTIMISTIC_RETRIES) {
                    PostFinanceCheckoutModule::log(Logger::DEBUG, "Optimistic locking collision (Attempt $i/" . self::OPTIMISTIC_RETRIES . "). Retrying...");
                } else {
                    PostFinanceCheckoutModule::log(Logger::ERROR, "Optimistic locking failed after " . self::OPTIMISTIC_RETRIES . " retries. Giving up.");
                    throw $e;
                }
                try {
                    PostFinanceCheckoutModule::rollback();
                } catch (\Exception $rollbackE) { }
	        	sleep(self::SECONDS_TO_WAIT);
            } catch (\Exception $e) {
                PostFinanceCheckoutModule::log(Logger::ERROR, $e->getMessage() . ' - ' . $e->getTraceAsString());
                try {
                    PostFinanceCheckoutModule::rollback();
                } catch (\Exception $rollbackE) { }
                if($e->getCode() !== self::NO_ORDER) {
	            	throw $e;
	            }
                return;
            }
        }
    }


    /**
     * Makes the shop the order belongs to the active one and returns the shop which was active before,
     * or null when no switch was needed.
     *
     * The webhook is delivered to whichever shop url is registered in the space, which in a multishop
     * installation is not necessarily the shop the order was placed in. OXID refuses to write a row of
     * another shop - BaseModel::save() skips the update of a derived object and returns false without
     * touching the database - and the processors below read the active shop as well, for the
     * confirmation email with its sender and its templates. So the shop of the order is made the active
     * one for as long as the webhook is processed.
     *
     * @param string $orderId
     * @param Request $request
     * @return int|string|null
     */
    protected function switchToOrderShop($orderId, Request $request)
    {
        $orderShopId = $this->getOrderShopId($orderId);
        $activeShopId = \OxidEsales\Eshop\Core\Registry::getConfig()->getShopId();
        if ($orderShopId === null || (string) $orderShopId === (string) $activeShopId) {
            return null;
        }

        PostFinanceCheckoutModule::log(Logger::INFO, "Order $orderId belongs to shop $orderShopId, while " .
            "the webhook was received by shop $activeShopId. Switching to shop $orderShopId.");
        $this->activateShop($orderShopId);

        $shopSpaceId = PostFinanceCheckoutModule::settings()->getSpaceId();
        if ($shopSpaceId != $request->getSpaceId()) {
            PostFinanceCheckoutModule::log(Logger::WARNING, "Shop $orderShopId is configured for space " .
                "$shopSpaceId, while the webhook was sent by space {$request->getSpaceId()}.");
        }
        return $activeShopId;
    }

    /**
     * Makes the given shop the active one again, if the webhook switched away from it.
     *
     * @param int|string|null $shopId
     */
    protected function restoreShop($shopId)
    {
        if ($shopId === null) {
            return;
        }
        $this->activateShop($shopId);
    }

    /**
     * Activates the given shop. Next to the shop id itself, the configuration of the shop and of its
     * modules has to be reloaded and the models cached by oxNew have to go, because all of them still
     * belong to the shop which received the webhook.
     *
     * @param int|string $shopId
     */
    protected function activateShop($shopId)
    {
        $config = \OxidEsales\Eshop\Core\Registry::getConfig();
        $config->setShopId($shopId);
        $config->initVars($shopId);
        PostFinanceCheckoutModule::getUtilsObject()->resetInstanceCache();
    }

    /**
     * Returns the shop the order belongs to, read straight from the database because the order model
     * can only be loaded reliably once the shop of the order is active.
     *
     * @param string $orderId
     * @return string|null
     */
    protected function getOrderShopId($orderId)
    {
        if (empty($orderId)) {
            return null;
        }
        $shopId = \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne(
            'select oxshopid from oxorder where oxid = ?', array($orderId));
        if ($shopId === false || $shopId === null || $shopId === '') {
            return null;
        }
        return $shopId;
    }

    /**
     * @param $orderId
     * @return \OxidEsales\Eshop\Application\Model\Order
     * @throws \Exception
     */
    protected function loadOrder($orderId)
    {
        PostFinanceCheckoutModule::getUtilsObject()->resetInstanceCache(\OxidEsales\Eshop\Application\Model\Order::class);
        $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
        /* @var $order \Pfc\PostFinanceCheckout\Extend\Application\Model\Order */
        if ($order->load($orderId) && $order->isPfcOrder()) {
            return $order;
        }
        throw new OrderNotFoundException("Could not load order by id $orderId.", self::NO_ORDER);
    }

    /**
     * Loads and returns the entity for the webhook request.
     *
     * @param Request $request
     * @return object
     */
    abstract protected function loadEntity(Request $request);

    /**
     * Returns the order id linked to the entity.
     *
     * @param object $entity
     * @return string
     */
    abstract protected function getOrderId($entity);

    /**
     * Returns the transaction id linked to the entity
     *
     *
     * @param object $entity
     * @return int
     */
    abstract protected function getTransactionId($entity);

    /**
     * Actually processes the order related webhook request.
     *
     * This must be implemented
     *
     * @param \OxidEsales\Eshop\Application\Model\Order $order
     * @param object $entity
     * @return bool If a change was applied to the database, e.g. if the order should be saved.
     */
    abstract protected function processOrderRelatedInner(\OxidEsales\Eshop\Application\Model\Order $order, $entity);
}
