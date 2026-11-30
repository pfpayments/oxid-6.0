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

use PostFinanceCheckout\Sdk\Model\AddressCreate;
use PostFinanceCheckout\Sdk\Model\Gender;
use Pfc\PostFinanceCheckout\Core\PostFinanceCheckoutModule;

/**
 * Class AddressAdapter
 * Converts Oxid Address Data into data which can be fed into the PostFinanceCheckout SDK.
 *
 * @codeCoverageIgnore
 */
class AddressAdapter implements IAddressAdapter
{
    private $shipping = null;
    private $billing = null;
    private $countryOnly = false;

    /**
     *
     * @param \OxidEsales\Eshop\Application\Model\Address $shipping
     * @param \OxidEsales\Eshop\Application\Model\User $billing
     * @param bool $countryOnly Only transfer the country, no personal data (GDPR mode while pending).
     */
    public function __construct(\OxidEsales\Eshop\Core\Base $shipping = null, \OxidEsales\Eshop\Application\Model\User $billing = null, $countryOnly = false)
    {
        $this->shipping = $shipping;
        $this->billing = $billing;
        $this->countryOnly = (bool) $countryOnly;
    }

    public function getShippingAddressData()
    {
        if ($this->shipping) {
            return $this->convertAddress($this->shipping);
        }
        return null;
    }

    public function getBillingAddressData()
    {
        if ($this->billing) {
            return $this->convertAddress($this->billing);
        }
        return null;
    }
    
    /**
     * 
     * @param \OxidEsales\Eshop\Application\Model\Address|\OxidEsales\Eshop\Application\Model\User $address
     * @return \PostFinanceCheckout\Sdk\Model\AddressCreate
     */
    private function convertAddress(\OxidEsales\Eshop\Core\Base $address)
    {
    	$addressCreate = new AddressCreate();
        $country = oxNew(\OxidEsales\Eshop\Application\Model\Country::class);
        /* @var $country \OxidEsales\Eshop\Application\Model\Country */
        if ($country->load($address->getFieldData('oxcountryid'))) {
            $addressCreate->setCountry($country->getFieldData('oxisoalpha2'));
        }
        if ($this->countryOnly) {
            return $addressCreate;
        }
        $addressCreate->setGivenName($address->getFieldData('oxfname'));
        $addressCreate->setFamilyName($address->getFieldData('oxlname'));
        $addressCreate->setCity($address->getFieldData('oxcity'));
        $addressCreate->setStreet(trim($address->getFieldData('oxstreet') . ' ' . $address->getFieldData('oxstreetnr')));
        $addressCreate->setPhoneNumber($address->getFieldData('oxfon'));
        $addressCreate->setPostalState($address->getFieldData('oxstate'));
        $addressCreate->setPostCode($address->getFieldData('oxzip'));
        $addressCreate->setOrganizationName($address->getFieldData('oxcompany'));
        $addressCreate->setMobilePhoneNumber($address->getFieldData('oxmobfon'));
        
        $birthdate = $address->getFieldData('oxbirthdate');
        if(!empty($birthdate) && $birthdate != '0000-00-00'){
        	$date = new \DateTime($birthdate);
        	if(checkdate(intval($date->format('m')), intval($date->format('d')), intval($date->format('Y')))) {
        		$addressCreate->setDateOfBirth($date);
        	}
        }        
        $salutation = $address->getFieldData('oxsal');
        if (strtolower($salutation) === 'mr') {
            /** @noinspection PhpParamsInspection */
            $addressCreate->setGender(Gender::MALE);
        } else if (strtolower($salutation) === 'Mrs') {
            /** @noinspection PhpParamsInspection */
            $addressCreate->setGender(Gender::FEMALE);
        }
        $addressCreate->setSalutation($salutation);
        return $addressCreate;
    }

}