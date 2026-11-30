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
namespace Pfc\PostFinanceCheckout\Application\Model;

use Monolog\Logger;
use PostFinanceCheckout\Sdk\Model\CriteriaOperator;
use PostFinanceCheckout\Sdk\Model\EntityQuery;
use PostFinanceCheckout\Sdk\Model\EntityQueryFilter;
use PostFinanceCheckout\Sdk\Model\EntityQueryFilterType;
use PostFinanceCheckout\Sdk\Model\Label;
use PostFinanceCheckout\Sdk\Model\Refund;
use PostFinanceCheckout\Sdk\Model\TransactionCompletion;
use PostFinanceCheckout\Sdk\Model\TransactionLineItemVersionCreate;
use PostFinanceCheckout\Sdk\Model\TransactionState;
use PostFinanceCheckout\Sdk\Model\TransactionVoid;
use PostFinanceCheckout\Sdk\Service\RefundService;
use PostFinanceCheckout\Sdk\Service\TransactionCompletionService;
use PostFinanceCheckout\Sdk\Service\TransactionVoidService;
use Pfc\PostFinanceCheckout\Core\Adapter\BasketAdapter;
use Pfc\PostFinanceCheckout\Core\Adapter\SessionAdapter;
use Pfc\PostFinanceCheckout\Core\Service\TransactionService;
use Pfc\PostFinanceCheckout\Core\PostFinanceCheckoutModule;
use PostFinanceCheckout\Sdk\Model\Transaction as sdkTransaction;
use PostFinanceCheckout\Sdk\ApiException;
use PostFinanceCheckout\Sdk\VersioningException;
use Pfc\PostFinanceCheckout\Core\Exception\OptimisticLockingException;

/**
 * Class Transaction.
 * Transaction model.
 */
class Transaction extends \OxidEsales\Eshop\Core\Model\BaseModel {
	private $_sTableName = 'pfcPostFinanceCheckout_transaction';
	private $version = false;
	protected $dbVersion = null;
	/**
	 *
	 * @var sdkTransaction
	 */
	private $sdkTransaction;
	/**
	 * Whether the sdk transaction above was read from PostFinanceCheckout during this request,
	 * so it does not have to be pulled again before an update.
	 *
	 * @var bool
	 */
	private $sdkTransactionFresh = false;
	/**
	 * Fingerprint of the session data last pushed to PostFinanceCheckout during this request.
	 *
	 * @var string|null
	 */
	private $pushedFingerprint = null;
	/**
	 * Fingerprint of the row as it is currently stored in the database, null while it was never written.
	 *
	 * @var string|null
	 */
	private $persistedFingerprint = null;
	/**
	 * Pending transaction of the current request, so it is only fetched from PostFinanceCheckout once.
	 *
	 * @var Transaction|null
	 */
	private static $sessionTransaction = null;
	/**
	 * Session state the cached transaction above belongs to.
	 *
	 * @var string|null
	 */
	private static $sessionTransactionKey = null;
	protected $_aSkipSaveFields = [
		'oxtimestamp',
		'pfcversion',
		'pfcupdated' 
	];

	/**
	 * Class constructor.
	 */
	public function __construct(){
		parent::__construct();
		
		$this->init($this->_sTableName);
	}

	public function getTransactionId(){
		return $this->getFieldData('pfctransactionid');
	}

	public function getOrderId(){
		return $this->getFieldData('oxorderid');
	}

	public function getSdkTransaction(){
		return $this->sdkTransaction;
	}

	public function getState(){
		return $this->getFieldData('pfcstate');
	}

	public function getSpaceId(){
		return $this->getFieldData('pfcspaceid');
	}

	/**
	 *
	 * @return \OxidEsales\Eshop\Application\Model\Basket
	 */
	public function getTempBasket(){
		return unserialize(base64_decode($this->getFieldData('pfctempbasket')));
	}

	public function setTempBasket($basket){
		$this->_setFieldData('pfctempbasket', base64_encode(serialize($basket)));
	}

	public function getSpaceViewId(){
		return $this->getFieldData('pfcspaceviewid');
	}

	public function setFailureReason($value){
		$this->_setFieldData('pfcfailurereason', base64_encode(serialize($value)));
	}

	public function getFailureReason(){
		$value = unserialize(base64_decode($this->getFieldData('pfcfailurereason')));
		if (is_array($value)) {
			$value = PostFinanceCheckoutModule::instance()->PostFinanceCheckoutTranslate($value);
		}
		return $value;
	}

	public function getVersion(){
		return $this->version;
	}

	public function getEmailSent(){
		return $this->getFieldData('pfcemailsent');
	}

	public function setOrderId($value){
		$this->_setFieldData('oxorderid', $value);
	}

	protected function setState($value){
		$this->_setFieldData('pfcstate', $value);
	}

	protected function setSpaceId($value){
		$this->_setFieldData('pfcspaceid', $value);
	}

	protected function setSpaceViewId($value){
		$this->_setFieldData('pfcspaceviewid', $value);
	}

	protected function setTransactionId($value){
		$this->_setFieldData('pfctransactionid', $value);
	}

	protected function setVersion($value){
		$this->version = $value;
	}

	protected function setSdkTransaction($value){
		$this->sdkTransaction = $value;
	}

	public function setEmailSent($value){
		$this->_setFieldData('pfcemailsent', $value);
	}

	public function markEmailAsSent(){
		$this->setEmailSent(true);
	}

	public function loadByOrder($orderId){
		$select = $this->buildSelectString(array(
			'oxorderid' => $orderId
		));
		$this->_isLoaded = $this->assignRecord($select);
		$this->dbVersion = $this->getFieldData('pfcversion');
		if ($this->_isLoaded) {
			$this->persistedFingerprint = $this->getPersistedFingerprint();
		}
		return $this->_isLoaded;
	}

	/**
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @return bool|object|Transaction
	 * @throws ApiException
	 * @throws \Exception
	 */
	public static function loadPendingFromSession(\OxidEsales\Eshop\Core\Session $session){
		$cached = self::getCachedSessionTransaction($session);
		if ($cached !== null) {
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Reusing pending transaction {$cached->getTransactionId()} of this request.");
			return $cached;
		}

		$transaction = self::loadFromSession($session, TransactionState::PENDING);
		if (!$transaction) {
			$transaction = oxNew(\Pfc\PostFinanceCheckout\Application\Model\Transaction::class);
			/* @var $transaction \Pfc\PostFinanceCheckout\Application\Model\Transaction */
			$transaction->create();
		} else {
			$transaction->updateFromSession();
		}
		self::cacheSessionTransaction($session, $transaction);
		return $transaction;
	}

	/**
	 * Drops the cached pending transaction of the current request.
	 */
	private static function clearSessionTransactionCache(){
		self::$sessionTransaction = null;
		self::$sessionTransactionKey = null;
	}

	/**
	 * Returns the cached transaction if it still matches the session and is still pending.
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @return Transaction|null
	 */
	private static function getCachedSessionTransaction(\OxidEsales\Eshop\Core\Session $session){
		if (self::$sessionTransaction === null) {
			return null;
		}
		$key = self::getSessionCacheKey($session);
		// The transaction leaves the PENDING state once it is confirmed, from then on a new one has to be created.
		if ($key === null || $key !== self::$sessionTransactionKey ||
				self::$sessionTransaction->getState() !== TransactionState::PENDING) {
			self::clearSessionTransactionCache();
			return null;
		}
		return self::$sessionTransaction;
	}

	private static function cacheSessionTransaction(\OxidEsales\Eshop\Core\Session $session, Transaction $transaction){
		self::$sessionTransactionKey = self::getSessionCacheKey($session);
		self::$sessionTransaction = self::$sessionTransactionKey === null ? null : $transaction;
	}

	/**
	 * Identifies the transaction the session currently points to.
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @return string|null
	 */
	private static function getSessionCacheKey(\OxidEsales\Eshop\Core\Session $session){
		$transactionId = $session->getVariable('PostFinanceCheckout_transaction_id');
		$spaceId = $session->getVariable('PostFinanceCheckout_space_id');
		$userId = $session->getVariable('PostFinanceCheckout_user_id');
		if (!$transactionId || !$spaceId || !$userId) {
			return null;
		}
		return implode('|', array(
			$transactionId,
			$spaceId,
			$userId
		));
	}

	/**
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @return bool|object|Transaction
	 * @throws ApiException
	 * @throws \Exception
	 */
	public static function loadConfirmedFromSession(\OxidEsales\Eshop\Core\Session $session){
		return self::loadFromSession($session, TransactionState::CONFIRMED);
	}

	/**
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @return bool|object|Transaction
	 * @throws ApiException
	 * @throws \Exception
	 */
	public static function loadFailedFromSession(\OxidEsales\Eshop\Core\Session $session){
		return self::loadFromSession($session, TransactionState::FAILED);
	}

	/**
	 * Loads a transaction from the variables stored in the session, with the given state (In PostFinanceCheckout, not in DB).
	 *
	 * @param \OxidEsales\Eshop\Core\Session $session
	 * @param $expectedState
	 * @return bool|object|Transaction
	 * @throws ApiException
	 * @throws \Exception
	 */
	protected static function loadFromSession(\OxidEsales\Eshop\Core\Session $session, $expectedState){
		$transaction = oxNew(\Pfc\PostFinanceCheckout\Application\Model\Transaction::class);
		/* @var $transaction Transaction */
		$transactionId = $session->getVariable('PostFinanceCheckout_transaction_id');
		$spaceId = $session->getVariable('PostFinanceCheckout_space_id');
		$userId = $session->getVariable('PostFinanceCheckout_user_id');
		// The session may still carry the transaction while the user is already gone, for example
		// when the customer logs out on the checkout page.
		$user = $session->getUser();

		if ($user && $transactionId && $spaceId && $userId == $user->getId() && $spaceId == PostFinanceCheckoutModule::settings()->getSpaceId()) {
			if (!$transaction->loadByTransactionAndSpace($transactionId, $spaceId)) {
				$transaction->setSpaceId($spaceId);
				$transaction->setTransactionId($transactionId);
			}
			$transaction->pull();
			if ($transaction->getState() === $expectedState) {
				$transaction->dbVersion = $transaction->getFieldData('pfcversion');
				return $transaction;
			}
		}
		return false;
	}

	public function loadByTransactionAndSpace($transactionId, $spaceId){
		$select = $this->buildSelectString(
				array(
					'pfctransactionid' => $transactionId,
					'pfcspaceid' => $spaceId 
				));
		$this->_isLoaded = $this->assignRecord($select);
		$this->dbVersion = $this->getFieldData('pfcversion');
		if ($this->_isLoaded) {
			$this->persistedFingerprint = $this->getPersistedFingerprint();
		}
		return $this->_isLoaded;
	}

	public function getLabels(){
		return array(
			'transaction' => $this->getTransactionLabels(),
			'completions' => array(
				'title' => PostFinanceCheckoutModule::instance()->translate('Completions'),
				'labelGroup' => $this->getCompletionLabels() 
			),
			'voids' => array(
				'title' => PostFinanceCheckoutModule::instance()->translate('Voids'),
				'labelGroup' => $this->getVoidLabels() 
			),
			'refunds' => array(
				'title' => PostFinanceCheckoutModule::instance()->translate('Refunds'),
				'labelGroup' => $this->getRefundLabels() 
			) 
		);
	}

	/**
	 * Creates a query containing a filter for the transaction id.
	 * The field name can be overwritten using the parameter, standard is transaction.id
	 *
	 * @param string $fieldName
	 * @return EntityQuery
	 */
	private function getTransactionQuery($fieldName = 'transaction.id'){
		$query = new EntityQuery();
		$filter = new EntityQueryFilter();
		/**
		 * @noinspection PhpParamsInspection
		 */
		$filter->setType(EntityQueryFilterType::LEAF);
		/**
		 * @noinspection PhpParamsInspection
		 */
		$filter->setOperator(CriteriaOperator::EQUALS);
		$filter->setFieldName($fieldName);
		/**
		 * @noinspection PhpParamsInspection
		 */
		$filter->setValue($this->getTransactionId());
		$query->setFilter($filter);
		return $query;
	}

	private function getTransactionLabels(){
		$paymentMethod = $paymentDescription = '';
		if ($this->getSdkTransaction()->getPaymentConnectorConfiguration()) {
			if ($this->getSdkTransaction()->getPaymentConnectorConfiguration()->getPaymentMethodConfiguration()) {
				$paymentDescription = PostFinanceCheckoutModule::instance()->PostFinanceCheckoutTranslate(
						$this->getSdkTransaction()->getPaymentConnectorConfiguration()->getPaymentMethodConfiguration()->getResolvedDescription());
				$paymentMethod = PostFinanceCheckoutModule::instance()->PostFinanceCheckoutTranslate(
						$this->getSdkTransaction()->getPaymentConnectorConfiguration()->getPaymentMethodConfiguration()->getResolvedTitle());
			}
			else {
				$paymentMethod = $this->getSdkTransaction()->getPaymentConnectorConfiguration()->getName();
				$paymentDescription = $this->getSdkTransaction()->getPaymentConnectorConfiguration()->getId();
			}
		}
		
		$openText = PostFinanceCheckoutModule::instance()->translate('Open');
		$labels = array(
			'title' => PostFinanceCheckoutModule::instance()->translate('Transaction information'),
			'labelGroup' => array(
				array(
					'title' => PostFinanceCheckoutModule::instance()->translate("Transaction #!id", true, array(
						'!id' => $this->getTransactionId() 
					)),
					'labels' => array(
						array(
							'title' => PostFinanceCheckoutModule::instance()->translate('Status'),
							'description' => PostFinanceCheckoutModule::instance()->translate('Status in the PostFinance Checkout system'),
							'value' => $this->getState() 
						),
						array(
							'title' => PostFinanceCheckoutModule::instance()->translate('PostFinance Checkout Link'),
							'description' => PostFinanceCheckoutModule::instance()->translate('Open in your PostFinance Checkout backend'),
							'value' => $this->getPostFinanceCheckoutLink('transaction', $this->getSpaceId(), $this->getTransactionId(), $openText) 
						),
						array(
							'title' => PostFinanceCheckoutModule::instance()->translate('Authorization amount'),
							'description' => PostFinanceCheckoutModule::instance()->translate(
									'The amount which was authorized with the PostFinance Checkout transaction.'),
							'value' => $this->getSdkTransaction()->getAuthorizationAmount() 
						),
						array(
							'title' => PostFinanceCheckoutModule::instance()->translate('Payment method'),
							'description' => $paymentDescription,
							'value' => $paymentMethod 
						) 
					) 
				) 
			) 
		);
		
		$order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
		if (!$order->load($this->getOrderId())) {
			throw new \Exception("Unable to load order {$this->getOrderId()} for transaction {$this->getTransactionId()}.");
		}
		
		foreach ($order->getPostFinanceCheckoutDownloads() as $download) {
			$labels['labelGroup'][0]['labels'][] = array(
				'title' => $download['text'],
				'description' => $download['text'],
				'value' => "<a href='{$download['link']}' target='_blank' style='text-decoration: underline;'>$openText</a>" 
			);
		}
		
		return $labels;
	}

	private function getPostFinanceCheckoutLink($type, $space, $id, $link_text){
		$base_url = PostFinanceCheckoutModule::settings()->getBaseUrl();
		$url = "$base_url/s/$space/payment/$type/view/$id";
		return "<a href='$url' target='_blank' style='text-decoration: underline;'>$link_text</a>";
	}

	/**
	 *
	 * @return array
	 * @throws ApiException
	 */
	private function getCompletionLabels(){
		$service = new TransactionCompletionService(PostFinanceCheckoutModule::instance()->getApiClient());
		$completions = $service->search($this->getSpaceId(), $this->getTransactionQuery('lineItemVersion.transaction.id'));
		return $this->convertJobLabels($completions);
	}

	/**
	 *
	 * @param TransactionCompletion[]|TransactionVoid[]|Refund[] $jobs
	 * @return array
	 */
	private function convertJobLabels($jobs){
		$labelGroup = array();
		foreach ($jobs as $job) {
			$jobLabels = array(
				array(
					'title' => PostFinanceCheckoutModule::instance()->translate('Status'),
					'description' => PostFinanceCheckoutModule::instance()->translate('Status in the PostFinance Checkout system.'),
					'value' => $job->getState() 
				),
				array(
					'title' => PostFinanceCheckoutModule::instance()->translate('PostFinance Checkout Link'),
					'description' => PostFinanceCheckoutModule::instance()->translate('Open in your PostFinance Checkout backend.'),
					'value' => $this->getPostFinanceCheckoutLink($this->getJobLinkType($job), $job->getLinkedSpaceId(), $job->getId(),
							PostFinanceCheckoutModule::instance()->translate('Open')) 
				) 
			);
			foreach ($job->getLabels() as $label) {
				$jobLabels[] = $this->convertLabel($label);
			}
			if ($job instanceof Refund) {
				$message = 'Refund #!id';
			}
			else if ($job instanceof TransactionCompletion) {
				$message = 'Completion #!id';
			}
			else if ($job instanceof TransactionVoid) {
				$message = 'Void #!id';
			}
			else {
				$message = get_class($job) . ' !id';
			}
			
			$labelGroup[$job->getId()] = array(
				'title' => PostFinanceCheckoutModule::instance()->translate($message, true, array(
					'!id' => $job->getId() 
				)),
				'labels' => $jobLabels 
			);
		}
		return $labelGroup;
	}

	private function getJobLinkType($job){
		if ($job instanceof TransactionVoid) {
			return 'void';
		}
		else if ($job instanceof TransactionCompletion) {
			return 'completion';
		}
		else if ($job instanceof Refund) {
			return 'refund';
		}
		$type = get_class($job);
		PostFinanceCheckoutModule::log(Logger::ERROR, "Unable to match job link type for $type.");
		return $type;
	}

	private function convertLabel(Label $label){
		/**
		 * @noinspection PhpParamsInspection
		 */
		return array(
			'title' => PostFinanceCheckoutModule::instance()->PostFinanceCheckoutTranslate($label->getDescriptor()->getName()),
			'description' => PostFinanceCheckoutModule::instance()->PostFinanceCheckoutTranslate($label->getDescriptor()->getDescription()),
			'value' => $label->getContentAsString() 
		);
	}

	/**
	 *
	 * @return array
	 * @throws ApiException
	 */
	private function getVoidLabels(){
		$service = new TransactionVoidService(PostFinanceCheckoutModule::instance()->getApiClient());
		$voids = $service->search($this->getSpaceId(), $this->getTransactionQuery());
		return $this->convertJobLabels($voids);
	}

	/**
	 *
	 * @return array
	 * @throws ApiException
	 */
	private function getRefundLabels(){
		$service = new RefundService(PostFinanceCheckoutModule::instance()->getApiClient());
		$refunds = $service->search($this->getSpaceId(), $this->getTransactionQuery());
		return $this->convertJobLabels($refunds);
	}

	/**
	 *
	 * @throws ApiException
	 * @throws \Exception
	 */
	public function pull(){
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Start transaction pull.");
		if (!$this->getTransactionId()) {
			throw new \Exception('Transaction id must be set to pull.');
		}
		$this->apply(TransactionService::instance()->read($this->getTransactionId(), $this->getSpaceId()));
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Transaction pull complete.");
	}

	/**
	 *
	 * @param bool $confirm
	 * @return sdkTransaction
	 * @throws ApiException
	 * @throws \Exception
	 */
	public function updateFromSession($confirm = false){
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Start update from session.");
		// A confirm always pulls: it is the last call of the checkout and must run on the version the
		// portal currently holds, the iframe validation may have moved it on since the page was built.
		if ($confirm || !$this->sdkTransactionFresh) {
			$this->pull(); // ensure updateable
		}
		$this->assertPending();

		// In GDPR mode the personal customer data is only sent with the confirmation.
		$adapter = new SessionAdapter($this->getSession(), $confirm || !PostFinanceCheckoutModule::settings()->isGdprEnabled());
		$updateData = $adapter->getUpdateData($this);
		$fingerprint = $adapter->getUpdateFingerprint($updateData);
		// A confirm must always be sent, it is not a plain data push.
		if (!$confirm && $fingerprint === $this->pushedFingerprint) {
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Session data unchanged since the last push, skipping transaction update.");
			return $this->getSdkTransaction();
		}

		try {
			$transaction = TransactionService::instance()->update($updateData, $confirm);
		}
		catch (\Exception $e) {
			// An outdated local version is the only failure we may safely repeat. The call was rejected
			// with a conflict, so nothing was applied yet, and the pull below makes sure the transaction
			// is still pending before it is sent again.
			if (!($e instanceof VersioningException)) {
				throw $e;
			}
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Outdated transaction version, refreshing and retrying update once.");
			$this->pull();
			$this->assertPending();
			// rebuild, the pull assigned a new version
			$transaction = TransactionService::instance()->update($adapter->getUpdateData($this), $confirm);
		}
		$this->apply($transaction);
		$this->pushedFingerprint = $fingerprint;
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Complete update from session.");
		return $transaction;
	}

	/**
	 *
	 * @throws \Exception
	 */
	private function assertPending(){
		if ($this->getState() !== TransactionState::PENDING) {
			throw new \Exception('Transaction not in state PENDING may no longer be updated:' . $this->getTransactionId());
		}
	}
	
	public function getPaymentPageUrl() {
		return TransactionService::instance()->getPaymentPageUrl($this->getTransactionId(), $this->getSpaceId());
	}

	public function updateLineItems(){
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Start update line items.");
		$order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
		/* @var $order\OxidEsales\Eshop\Application\Model\Order */
		if (!$order->load($this->getOrderId())) {
			throw new \Exception("Unable to load order {$this->getOrderId()} for transaction {$this->getTransactionId()}.");
		}
		$adapter = new BasketAdapter($order->getPostFinanceCheckoutBasket());
		$adapter->getLineItemData();
		$update = new TransactionLineItemVersionCreate();
		$update->setLineItems($adapter->getLineItemData());
		$update->setTransaction($this->getTransactionId());
	    	$update->setExternalId(uniqid($this->getTransactionId()));
		TransactionService::instance()->updateLineItems($this->getSpaceId(), $update);
		$this->pull();
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Complete update line items.");
		return $this->getSdkTransaction();
	}

	/**
	 *
	 * @return sdkTransaction
	 * @throws ApiException
	 * @throws \Exception
	 */
	public function create(){
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Start transaction create.");
		// A new transaction is always pending, so in GDPR mode it carries no personal customer data.
		$adapter = new SessionAdapter($this->getSession(), !PostFinanceCheckoutModule::settings()->isGdprEnabled());
		$transaction = TransactionService::instance()->create($adapter->getCreateData());
		$this->dbVersion = 0;
		$this->apply($transaction);
		
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Complete transaction create.");
		return $transaction;
	}

	/**
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function save(){
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Start transaction save.");
		// only save to db with order, otherwise save relevant ids to session.
		if ($this->getOrderId()) {
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Saving to database.");
			$result = parent::save();
			$this->persistedFingerprint = $this->getPersistedFingerprint();
			return $result;
		}
		else if ($this->getSession()->getUser()) {
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Saving to session.");
			$this->getSession()->setVariable('PostFinanceCheckout_transaction_id', $this->getTransactionId());
			$this->getSession()->setVariable('PostFinanceCheckout_space_id', $this->getSpaceId());
			$this->getSession()->setVariable('PostFinanceCheckout_user_id', $this->getSession()->getUser()->getId());
		}
		return false;
	}

	/**
	 *
	 * @param sdkTransaction $transaction
	 * @throws \Exception
	 */
	protected function apply(sdkTransaction $transaction){
		$this->sdkTransactionFresh = true;
		$this->setSdkTransaction($transaction);
		$this->applySdkFields($transaction);

		// A read which brought back the same data must not write the row again, every write increments
		// the optimistic locking version and makes concurrent webhooks fail.
		if ($this->persistedFingerprint !== null && $this->persistedFingerprint === $this->getPersistedFingerprint()) {
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Transaction row is unchanged, skipping save.");
			return;
		}
		try {
			$this->save();
		}
		catch (OptimisticLockingException $e) {
			// Another process, usually a webhook for the very state we just read, wrote the row while this
			// request was working with it. Reloading keeps what it wrote and lets this request finish
			// instead of aborting the whole checkout step with a locking error.
			PostFinanceCheckoutModule::log(Logger::DEBUG,
					"Transaction row was changed concurrently, reloading and saving once more.");
			$this->reapplyAfterConflict($transaction);
		}
	}

	/**
	 * Copies the state of the PostFinanceCheckout transaction onto this model.
	 *
	 * @param sdkTransaction $transaction
	 */
	private function applySdkFields(sdkTransaction $transaction){
		$this->setTransactionId($transaction->getId());
		$this->setVersion($transaction->getVersion());
		$this->setState($transaction->getState());
		$this->setSpaceId($transaction->getLinkedSpaceId());
		$this->setSpaceViewId($transaction->getSpaceViewId());
	}

	/**
	 * Re-reads the row after a locking conflict and writes it again, with the fields this request
	 * changed on top of the ones the concurrent writer left behind.
	 *
	 * @param sdkTransaction $transaction
	 * @throws \Exception
	 */
	private function reapplyAfterConflict(sdkTransaction $transaction){
		$ownFields = array(
			'oxorderid' => $this->getOrderId(),
			'pfctempbasket' => $this->getFieldData('pfctempbasket'),
			'pfcfailurereason' => $this->getFieldData('pfcfailurereason')
		);
		if (!$this->loadByTransactionAndSpace($transaction->getId(), $transaction->getLinkedSpaceId())) {
			throw new \Exception("Unable to reload transaction {$transaction->getId()} after a locking conflict.");
		}
		foreach ($ownFields as $field => $value) {
			if ($value) {
				$this->_setFieldData($field, $value);
			}
		}
		$this->applySdkFields($transaction);
		if ($this->persistedFingerprint === $this->getPersistedFingerprint()) {
			PostFinanceCheckoutModule::log(Logger::DEBUG, "Transaction row already holds this state, skipping save.");
			return;
		}
		$this->save();
	}

	/**
	 * Fingerprint over every field this model writes to the database.
	 *
	 * @return string
	 */
	private function getPersistedFingerprint(){
		return md5(implode('|', array(
			(string) $this->getTransactionId(),
			(string) $this->getState(),
			(string) $this->getSpaceId(),
			(string) $this->getSpaceViewId(),
			(string) $this->getOrderId(),
			(string) $this->getFieldData('pfctempbasket'),
			(string) $this->getFieldData('pfcfailurereason'),
			(string) $this->getEmailSent()
		)));
	}

	/**
	 * Overwrite _update method to introduce optimistic locking.
	 *
	 * {@inheritdoc}
	 * @see \OxidEsales\EshopCommunity\Core\Model\BaseModel::_update()
	 */
	protected function _update(){
		//do not allow derived item update
		if (!$this->allowDerivedUpdate()) {
			return false;
		}
		
		if (!$this->getId()) {
			$exception = oxNew(\OxidEsales\Eshop\Core\Exception\ObjectException::class);
			$exception->setMessage('EXCEPTION_OBJECT_OXIDNOTSET');
			$exception->setObject($this);
			throw $exception;
		}
		$coreTableName = $this->getCoreTableName();
		
		$idKey = \OxidEsales\Eshop\Core\Registry::getUtils()->getArrFldName($coreTableName . '.oxid');
		$this->$idKey = new \OxidEsales\Eshop\Core\Field($this->getId(), \OxidEsales\Eshop\Core\Field::T_RAW);
		$database = \OxidEsales\Eshop\Core\DatabaseProvider::getDb();
		
		$dbVersion = $this->dbVersion;
		if (!$dbVersion) {
			$dbVersion = 0;
		}
		$updateQuery = "update {$coreTableName} set " . $this->_getUpdateFields() . " , pfcversion=pfcversion + 1 " .
				 " where {$coreTableName}.oxid = " . $database->quote($this->getId()) .
				 " and {$coreTableName}.pfcversion = {$dbVersion}";
		PostFinanceCheckoutModule::log(Logger::DEBUG, "Updating  transaction with query [$updateQuery]");

		$this->beforeUpdate();
		$affected = \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute($updateQuery);

		if ($affected === 0) {
			throw new OptimisticLockingException($this->getId(), $this->_sTableName, $updateQuery);
		}
		$this->dbVersion = $dbVersion + 1;
		
		return true;
	}
}