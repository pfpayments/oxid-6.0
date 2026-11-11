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


namespace Pfc\PostFinanceCheckout\Extend\Application\Controller\Admin;

use Monolog\Logger;
use Pfc\PostFinanceCheckout\Core\PostFinanceCheckoutModule;
use Pfc\PostFinanceCheckout\Core\Service\PaymentService;
use Pfc\PostFinanceCheckout\Core\Webhook\Service as WebhookService;

/**
 * Class BasketItem.
 * Extends \OxidEsales\Eshop\Application\Controller\Admin\ModuleConfiguration.
 *
 * @mixin \OxidEsales\Eshop\Application\Controller\Admin\ModuleConfiguration
 */
class ModuleConfiguration extends ModuleConfiguration_parent
{

    public function init()
    {
        if ($this->getEditObjectId() == PostFinanceCheckoutModule::instance()->getId() && $this->getFncName() !== 'saveConfVars') {
            // if plugin was inactive before and has settings changed (which we cannot interfere with as extensions are inactive) - force global parameters over current local settings.
            PostFinanceCheckoutModule::settings()->setGlobalParameters($this->getConfig()->getBaseShopId());
        }
        $this->_ModuleConfiguration_init_parent();
    }

    protected function _ModuleConfiguration_init_parent()
    {
        parent::init();
    }

    public function saveConfVars()
    {
        $this->_ModuleConfiguration_saveConfVars_parent();
        if ($this->getEditObjectId() == PostFinanceCheckoutModule::instance()->getId()) {
            try {
            	PostFinanceCheckoutModule::settings()->setGlobalParameters();
            	PostFinanceCheckoutModule::addMessage(PostFinanceCheckoutModule::instance()->translate("Settings saved successfully."));
                // force api client refresh
                PostFinanceCheckoutModule::instance()->getApiClient(true);

                $paymentService = new PaymentService();
                $paymentService->synchronize();
                PostFinanceCheckoutModule::addMessage(PostFinanceCheckoutModule::instance()->translate("Payment methods successfully synchronized."));

                $oldUrl = PostFinanceCheckoutModule::settings()->getWebhookUrl();
                $newUrl = PostFinanceCheckoutModule::instance()->createWebhookUrl();
                $webhookService = new WebhookService();
                if ($oldUrl !== $newUrl && !empty($oldUrl)) {
                    $webhookService->uninstall(PostFinanceCheckoutModule::settings()->getSpaceId(), $oldUrl);
                }
                // install() is idempotent, so it is always called to ensure the webhook url
                // and listeners exist in the currently configured space (e.g. after a space change).
                $webhookService->install(PostFinanceCheckoutModule::settings()->getSpaceId(), $newUrl);
                if ($oldUrl !== $newUrl) {
                    PostFinanceCheckoutModule::settings()->setWebhookUrl($newUrl);
                }
                // Shown on every save, so the registered url can be compared with the listeners in the
                // portal without looking them up there.
                PostFinanceCheckoutModule::addMessage(PostFinanceCheckoutModule::instance()->translate(
                    "Webhook URL registered in the space: !url", true, array('!url' => $newUrl)));
            } catch (\Throwable $e) {
                PostFinanceCheckoutModule::log(Logger::ERROR, "Unable to synchronize settings: {$e->getMessage()}.");
                PostFinanceCheckoutModule::getUtilsView()->addErrorToDisplay($e->getMessage());
            }
        }
    }

    protected function _ModuleConfiguration_saveConfVars_parent()
    {
        parent::saveConfVars();
    }
}

