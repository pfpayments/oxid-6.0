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
namespace Pfc\PostFinanceCheckout\Core\Service;

use Monolog\Logger;
use PostFinanceCheckout\Sdk\Model\EntityQuery;
use PostFinanceCheckout\Sdk\Model\TransactionCreate;
use PostFinanceCheckout\Sdk\Model\TransactionLineItemVersionCreate;
use PostFinanceCheckout\Sdk\Model\TransactionPending;
use Pfc\PostFinanceCheckout\Core\PostFinanceCheckoutModule;
use \PostFinanceCheckout\Sdk\Service\TransactionService as SdkTransactionService;
use \PostFinanceCheckout\Sdk\Service\TransactionIframeService;
use PostFinanceCheckout\Sdk\Service\TransactionInvoiceService;
use PostFinanceCheckout\Sdk\Service\TransactionLineItemVersionService;
use \PostFinanceCheckout\Sdk\Service\TransactionPaymentPageService;
use Pfc\PostFinanceCheckout\Core\Settings\IntegrationMode;

/**
 * Class TransactionService
 * Handles api interactions regarding transaction.
 *
 * @codeCoverageIgnore
 */
class TransactionService extends AbstractService {
	private $service;
	private $invoiceService;
	private $paymentPageService;
	private $iframeService;
	private $transactionLineItemVersionService;

	protected function getService(){
		if (!$this->service) {
			$this->service = new SdkTransactionService(PostFinanceCheckoutModule::instance()->getApiClient());
		}
		return $this->service;
	}

	protected function getTransactionLineItemVersionService(){
	    if (!$this->transactionLineItemVersionService) {
		$this->transactionLineItemVersionService = new TransactionLineItemVersionService(PostFinanceCheckoutModule::instance()->getApiClient());
	    }
	    return $this->transactionLineItemVersionService;
	}

	/**
	 *
	 * @return TransactionInvoiceService
	 */
	protected function getInvoiceService(){
		if (!$this->invoiceService) {
			$this->invoiceService = new TransactionInvoiceService(PostFinanceCheckoutModule::instance()->getApiClient());
		}
		return $this->invoiceService;
	}
	
	/**
	 *
	 * @return TransactionPaymentPageService
	 */
	protected function getPaymentPageService(){
		if (!$this->paymentPageService) {
			$this->paymentPageService = new TransactionPaymentPageService(PostFinanceCheckoutModule::instance()->getApiClient());
		}
		return $this->paymentPageService;
	}
	
	/**
	 *
	 * @return TransactionIframeService
	 */
	protected function getIframeService(){
		if (!$this->iframeService) {
			$this->iframeService = new TransactionIframeService(PostFinanceCheckoutModule::instance()->getApiClient());
		}
		return $this->iframeService;
	}

	/**
	 * Reads a transaction entity from PostFinanceCheckout
	 *
	 * @param $transactionId
	 * @param $spaceId
	 * @return \PostFinanceCheckout\Sdk\Model\Transaction
	 * @throws \PostFinanceCheckout\Sdk\ApiException
	 */
	public function read($transactionId, $spaceId){
		$service = $this->getService();
		return ApiCallTracker::track('transaction.read', function () use ($service, $spaceId, $transactionId){
			return $service->read($spaceId, $transactionId);
		});
	}

	/**
	 *
	 * @param TransactionCreate $transaction
	 * @return \PostFinanceCheckout\Sdk\Model\Transaction
	 * @throws \PostFinanceCheckout\Sdk\ApiException
	 */
	public function create(TransactionCreate $transaction){
		$service = $this->getService();
		$spaceId = PostFinanceCheckoutModule::settings()->getSpaceId();
		return ApiCallTracker::track('transaction.create', function () use ($service, $spaceId, $transaction){
			return $service->create($spaceId, $transaction);
		});
	}

	/**
	 *
	 * @param $transactionId
	 * @param $spaceId
	 * @return \PostFinanceCheckout\Sdk\Model\TransactionInvoice
	 * @throws \Exception
	 * @throws \PostFinanceCheckout\Sdk\ApiException
	 */
	public function getInvoice($transactionId, $spaceId){
		$query = new EntityQuery();
		$query->setFilter($this->createEntityFilter('completion.lineItemVersion.transaction.id', $transactionId));
		$query->setNumberOfEntities(1);
		$service = $this->getInvoiceService();
		$invoices = ApiCallTracker::track('transactionInvoice.search', function () use ($service, $spaceId, $query){
			return $service->search($spaceId, $query);
		});
		if (empty($invoices)) {
			throw new \Exception("No transaction invoice found for transaction $transactionId / $spaceId.");
		}
		return $invoices[0];
	}

	/**
	 *
	 * @param string $transactionId
	 * @param string $spaceId
	 * @return string
	 * @throws \PostFinanceCheckout\Sdk\ApiException
	 */
	public function getPaymentPageUrl($transactionId, $spaceId){
		$service = $this->getPaymentPageService();
		return ApiCallTracker::track('transaction.paymentPageUrl', function () use ($service, $spaceId, $transactionId){
			return $service->paymentPageUrl($spaceId, $transactionId);
		});
	}

	/**
	 *
	 * @param TransactionPending $transaction
	 * @param bool $confirm
	 * @return \PostFinanceCheckout\Sdk\Model\Transaction
	 * @throws \PostFinanceCheckout\Sdk\ApiException
	 */
	public function update(TransactionPending $transaction, $confirm = false){
		$service = $this->getService();
		$spaceId = PostFinanceCheckoutModule::settings()->getSpaceId();
		if ($confirm) {
			return ApiCallTracker::track('transaction.confirm', function () use ($service, $spaceId, $transaction){
				return $service->confirm($spaceId, $transaction);
			});
		}
		else {
			return ApiCallTracker::track('transaction.update', function () use ($service, $spaceId, $transaction){
				return $service->update($spaceId, $transaction);
			});
		}
	}
	/**
	* Create a version of line items
	*
	* @param string $spaceId
	* @param \PostFinanceCheckout\Sdk\Model\TransactionLineItemVersionCreate $lineItemVersion
	* @return \PostFinanceCheckout\Sdk\Model\TransactionLineItemVersion
	* @throws \PostFinanceCheckout\Sdk\ApiException
	* @throws \PostFinanceCheckout\Sdk\Http\ConnectionException
	* @throws \PostFinanceCheckout\Sdk\VersioningException 
	*/
	public function updateLineItems($spaceId, TransactionLineItemVersionCreate $lineItemVersion){
		$service = $this->getTransactionLineItemVersionService();
		return ApiCallTracker::track('transaction.updateLineItems', function () use ($service, $spaceId, $lineItemVersion){
			return $service->create($spaceId, $lineItemVersion);
		});
	}

	/**
	 *
	 * @param $transactionId
	 * @param $spaceId
	 * @return string
	 * @throws \PostFinanceCheckout\Sdk\ApiException
	 */
	public function getJavascriptUrl($transactionId, $spaceId){
		$jsUrl = '';
		switch (PostFinanceCheckoutModule::settings()->getIntegrationMode()) {
			case IntegrationMode::IFRAME:
				$service = $this->getIframeService();
				$jsUrl = ApiCallTracker::track('transaction.javascriptUrl', function () use ($service, $spaceId, $transactionId){
					return $service->javascriptUrl($spaceId, $transactionId);
				});
				break;
		}
		return $jsUrl;
	}
}