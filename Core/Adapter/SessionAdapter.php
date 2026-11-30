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
namespace Pfc\PostFinanceCheckout\Core\Adapter;

use PostFinanceCheckout\Sdk\Model\AbstractTransactionPending;
use PostFinanceCheckout\Sdk\Model\TransactionCreate;
use PostFinanceCheckout\Sdk\Model\TransactionPending;
use Pfc\PostFinanceCheckout\Core\PostFinanceCheckoutModule;
use Pfc\PostFinanceCheckout\Application\Model\Transaction;
use PostFinanceCheckout\Sdk\Model\LineItemCreate;
use PostFinanceCheckout\Sdk\Model\LineItemType;

/**
 * Class SessionAdapter
 * Converts Oxid Session Data into data which can be fed into the PostFinanceCheckout SDK.
 *
 * @codeCoverageIgnore
 */
class SessionAdapter implements ITransactionServiceAdapter {
	private $session = null;
	private $basketAdapter = null;
	private $addressAdapter = null;
	private $includePersonalData = true;

	/**
	 * SessionAdapter constructor.
	 *
	 * Checks if user is logged in and basket is present as well, and throws an exception if either is not present.
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @param bool $includePersonalData False in GDPR mode while the transaction is pending: no customer id,
	 *        email, name, address, phone, gender or birthdate is sent, only the billing and shipping country.
	 * @throws \Exception
	 */
	public function __construct(\OxidEsales\Eshop\Core\Session $session, $includePersonalData = true){
		if (!$session->getUser() || !$session->getBasket()) {
			throw new \Exception("User must be logged in and basket must be present.");
		}
		// The basket must never be calculated from here. A calculation asks the delivery set list for
		// the shipping set, which asks for the payment list, which loads the pending transaction and
		// lands back in this constructor. The checkout entry points calculate the basket before they
		// push, see OrderController::init().
		$this->session = $session;
		$this->includePersonalData = (bool) $includePersonalData;
		$this->basketAdapter = new BasketAdapter($session->getBasket());
		$this->addressAdapter = new AddressAdapter($session->getUser()->getSelectedAddress(), $session->getUser(), !$this->includePersonalData);
	}

	public function getCreateData(){
		$transactionCreate = new TransactionCreate();
		if (isset($_COOKIE['PostFinanceCheckout_device_id'])) {
			$transactionCreate->setDeviceSessionIdentifier($_COOKIE['PostFinanceCheckout_device_id']);
		}
		$transactionCreate->setAutoConfirmationEnabled(false);
		$transactionCreate->setChargeRetryEnabled(false);
		$this->applyAbstractTransactionData($transactionCreate);
		return $transactionCreate;
	}

	public function getUpdateData(Transaction $transaction){
		$transactionPending = new TransactionPending();
		$transactionPending->setId($transaction->getTransactionId());
		$transactionPending->setVersion($transaction->getVersion());
		$this->applyAbstractTransactionData($transactionPending);
		
		if ($transaction->getOrderId()) {
			$transactionPending->setFailedUrl(
					PostFinanceCheckoutModule::getControllerUrl('order', 'pfcError', $transaction->getOrderId(), true));
			$order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
			/* @var $order \OxidEsales\Eshop\Application\Model\Order */
			if ($order->load($transaction->getOrderId())) {
				$transactionPending->setMerchantReference($order->oxorder__oxordernr->value);
				$transactionPending->setAllowedPaymentMethodConfigurations(
						array(
							PostFinanceCheckoutModule::extractPostFinanceCheckoutId($order->oxorder__oxpaymenttype->value) 
						));
				$totalDifference = $this->getTotalsDifference($transactionPending->getLineItems(), $order);
				if($totalDifference) {
					if(PostFinanceCheckoutModule::settings()->enforceLineItemConsistency()) {
						throw new \Exception(PostFinanceCheckoutModule::instance()->translate('Totals mismatch, please contact merchant or use another payment method.'));
					}
					else {
						$lineItems = $transactionPending->getLineItems();
						$lineItems[] = $this->createRoundingAdjustment($totalDifference);
						$transactionPending->setLineItems($lineItems);
					}
				}
			}
		}
		
		return $transactionPending;
	}

	/**
	 * Fingerprint of the data which would be pushed to PostFinanceCheckout, so an unchanged basket,
	 * address or order does not have to be pushed again. The version is left out on purpose, it is
	 * incremented by every update and would make the fingerprint differ each time.
	 *
	 * @param TransactionPending $transactionPending
	 * @return string
	 */
	public function getUpdateFingerprint(TransactionPending $transactionPending){
		$fingerprint = clone $transactionPending;
		$fingerprint->setVersion(null);
		return md5(serialize($fingerprint));
	}

	private function applyAbstractTransactionData(AbstractTransactionPending $transaction){
		if ($this->includePersonalData) {
			$transaction->setCustomerId($this->session->getUser()->getId());
			$transaction->setCustomerEmailAddress($this->session->getUser()->getFieldData('oxusername'));
		}
		/**
		 * @noinspection PhpUndefinedFieldInspection
		 */
		$transaction->setCurrency($this->session->getBasket()->getBasketCurrency()->name);
		$transaction->setLineItems($this->basketAdapter->getLineItemData());
		$transaction->setBillingAddress($this->addressAdapter->getBillingAddressData());
		$transaction->setShippingAddress($this->addressAdapter->getShippingAddressData());
		$transaction->setLanguage(\OxidEsales\Eshop\Core\Registry::getLang()->getLanguageAbbr());
		$transaction->setSuccessUrl(PostFinanceCheckoutModule::getControllerUrl('thankyou', null, null, true));
		$transaction->setFailedUrl(PostFinanceCheckoutModule::getControllerUrl('order', 'pfcError', null, true));
	}
	
	private function getTotalsDifference(array $lineItems, \OxidEsales\Eshop\Application\Model\Order $order) {
		$total = 0;
		foreach($lineItems as $lineItem) {

			if ($lineItem->getType() === \PostFinanceCheckout\Sdk\Model\LineItemType::DISCOUNT) {
				// convert negative values to positive in order to be able to subtract it.
				$total -= abs( $lineItem->getAmountIncludingTax() );
			} else {
				$total += $lineItem->getAmountIncludingTax();
			}
		}
		return \OxidEsales\Eshop\Core\Registry::getUtils()->fRound($total - $order->getTotalOrderSum(), $order->getOrderCurrency());
	}
	
	private function createRoundingAdjustment($amount)
	{
		$lineItem = new LineItemCreate();
		/** @noinspection PhpParamsInspection */
		$lineItem->setType(LineItemType::FEE);
		$lineItem->setAmountIncludingTax($amount);
		$lineItem->setName(PostFinanceCheckoutModule::instance()->translate('Rounding Adjustment'));
		$lineItem->setQuantity(1);
		$lineItem->setUniqueId('rounding_adjustment');
		$lineItem->setSku('rounding_adjustment');
		return $lineItem;
	}
	
}