<?php
/* Copyright (C) 2026		John BOTELLA
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file		test/phpunit/BuyPriceRulesTest.php
 * \ingroup		einvoicing
 * \brief		What the import of a received invoice writes in the buying prices of its vendor: decided
 *				by the setup, the rule of the vendor and the choice on the line, and the invoiced
 *				references linked to the buying price they stand for.
 */

global $conf, $user, $langs, $db;

// See RecipientDirectoryTest for why DOLIBARR_HTDOCS is honoured here.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.product.class.php';
dol_include_once('einvoicing/class/utils/BuyPriceRules.class.php');
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

if (empty($user->id)) {
	print "Load permissions for admin user nb 1\n";
	$user->fetch(1);
	// User::loadRights() only exists from Dolibarr 19 on, older versions name it getrights()
	if (method_exists($user, 'loadRights')) {
		$user->loadRights();
	} else {
		$user->getrights();
	}
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;


/**
 * Class for PHPUnit tests
 */
class BuyPriceRulesTest extends CommonClassTest
{
	/** @var Societe	Vendor of the test */
	private $vendor;
	/** @var Product[]	Products created by a test */
	private $products = array();
	/** @var array<string,?string>	Options changed by a test, put back after it */
	private $options = array();

	/**
	 * A vendor, the two options of the setup off.
	 *
	 * @return	void
	 */
	protected function setUp(): void
	{
		global $conf, $db, $user;

		parent::setUp();
		foreach (array_merge(array_values(BuyPriceRules::SETUP_CONSTANTS), array(BuyPriceRules::SETUP_DONE_CONSTANT)) as $option) {
			$this->options[$option] = $conf->global->$option ?? null;
		}
		$conf->global->{BuyPriceRules::SETUP_DONE_CONSTANT} = '1';
		foreach (BuyPriceRules::SETUP_CONSTANTS as $constant) {
			$conf->global->$constant = '0';
		}

		$this->vendor = new Societe($db);
		$this->vendor->name = 'Buy price rules ' . getmypid();
		$this->vendor->fournisseur = 1;
		$this->vendor->code_fournisseur = 'auto';
		$this->vendor->country_id = 1;
		$this->assertGreaterThan(0, $this->vendor->create($user), (string) $this->vendor->error);
		$this->vendor->fetch($this->vendor->id);
	}

	/**
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $conf, $db, $user;

		$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_match WHERE fk_soc = " . ((int) $this->vendor->id));
		BuyPriceRules::setVendorRule($db, $this->vendor->id, null, null, $user);
		$db->query("DELETE FROM " . MAIN_DB_PREFIX . "product_fournisseur_price WHERE fk_soc = " . ((int) $this->vendor->id));
		foreach ($this->products as $product) {
			$product->delete($user);
		}
		$this->products = array();
		$this->vendor->delete($this->vendor->id, $user);
		foreach ($this->options as $option => $value) {
			if ($value === null) {
				unset($conf->global->$option);
			} else {
				$conf->global->$option = $value;
			}
		}
		parent::tearDown();
	}

	/**
	 * @param	string	$ref	Reference
	 * @return	Product
	 */
	private function product($ref)
	{
		global $db, $user;

		$product = new Product($db);
		$product->ref = $ref . '-' . getmypid();
		$product->label = $ref;
		$product->status_buy = 1;
		$this->assertGreaterThan(0, $product->create($user));
		$this->products[] = $product;

		return $product;
	}

	/**
	 * A buying price of the vendor of the test.
	 *
	 * @param	Product	$product	Product
	 * @param	string	$ref		Reference of the vendor
	 * @param	float	$price		Unit price
	 * @param	float	$discount	Discount in percent
	 * @return	int					Row
	 */
	private function buyPrice($product, $ref, $price, $discount = 0)
	{
		global $db, $user;

		$productfourn = new ProductFournisseur($db);
		$productfourn->id = $product->id;
		$rowid = $productfourn->update_buyprice(1, $price, $user, 'HT', $this->vendor, 0, $ref, 20, 0, $discount);
		$this->assertGreaterThan(0, $rowid, (string) $productfourn->error);

		return (int) $rowid;
	}

	/**
	 * @param	Product	$product	Product
	 * @param	string	$ref		Reference
	 * @param	float	$price		Unit price billed
	 * @param	string	$key		Key of the line
	 * @return	array{productId:int,unitPrice:float,refFourn:string,tvaTx:float,lineKey:string}
	 */
	private function entry($product, $ref, $price, $key = 'line1')
	{
		return array('productId' => (int) $product->id, 'unitPrice' => $price, 'refFourn' => $ref, 'tvaTx' => 20.0, 'lineKey' => $key);
	}

	/**
	 * The setup off, nothing is written: no new reference, no price.
	 *
	 * @return	void
	 */
	public function testTheSetupOffWritesNothing()
	{
		global $db, $user;

		$product = $this->product('BPR1');
		$this->buyPrice($product, 'KNOWN', 10);

		$learn = BuyPriceRules::applyToImportedLine($db, $user, $this->vendor, $this->entry($product, 'NEWREF', 9), array());
		$price = BuyPriceRules::applyToImportedLine($db, $user, $this->vendor, $this->entry($product, 'KNOWN', 9), array());

		$this->assertSame('notlearned', $learn['status']);
		$this->assertNull(BuyPriceRules::buyPrice($db, $this->vendor->id, $product->id, 'NEWREF'));
		$this->assertSame('notupdated', $price['status']);
		$this->assertEqualsWithDelta(10, BuyPriceRules::buyPrice($db, $this->vendor->id, $product->id, 'KNOWN')['unitprice'], 0.0001);
	}

	/**
	 * The rule of a vendor wins over the setup, the choice on a line wins over the rule.
	 *
	 * @return	void
	 */
	public function testTheVendorRuleThenTheLineDecide()
	{
		global $db, $user;

		$this->assertFalse(BuyPriceRules::vendorDecision($db, $this->vendor->id, BuyPriceRules::LEARN));
		$this->assertSame(1, BuyPriceRules::setVendorRule($db, $this->vendor->id, 1, null, $user));
		$this->assertTrue(BuyPriceRules::vendorDecision($db, $this->vendor->id, BuyPriceRules::LEARN));
		$this->assertFalse(BuyPriceRules::vendorDecision($db, $this->vendor->id, BuyPriceRules::PRICE), 'Left to the setup');

		$choices = array(BuyPriceRules::LEARN => array('line1' => 0), BuyPriceRules::PRICE => array('line2' => 1));
		$this->assertFalse(BuyPriceRules::lineDecision($db, $this->vendor->id, $choices, 'line1', BuyPriceRules::LEARN));
		$this->assertTrue(BuyPriceRules::lineDecision($db, $this->vendor->id, $choices, 'line2', BuyPriceRules::LEARN), 'Not decided on the line: the rule of the vendor');
		$this->assertTrue(BuyPriceRules::lineDecision($db, $this->vendor->id, $choices, 'line2', BuyPriceRules::PRICE));

		// Both left to the setup: the vendor has no rule any more
		$this->assertSame(1, BuyPriceRules::setVendorRule($db, $this->vendor->id, null, null, $user));
		$this->assertSame(array(BuyPriceRules::LEARN => null, BuyPriceRules::PRICE => null), BuyPriceRules::vendorRule($db, $this->vendor->id));
	}

	/**
	 * Decided, the reference is added, and the price is written keeping the discount of the buying price.
	 *
	 * @return	void
	 */
	public function testDecidedTheReferenceIsAddedAndThePriceWritten()
	{
		global $db, $user;

		$product = $this->product('BPR2');
		$this->buyPrice($product, 'DISC', 100, 10);
		$choices = array(BuyPriceRules::LEARN => array('l1' => 1), BuyPriceRules::PRICE => array('l2' => 1));

		$learn = BuyPriceRules::applyToImportedLine($db, $user, $this->vendor, $this->entry($product, 'NEWREF', 12.5, 'l1'), $choices);
		$this->assertSame('learned', $learn['status']);
		$this->assertEqualsWithDelta(12.5, BuyPriceRules::buyPrice($db, $this->vendor->id, $product->id, 'NEWREF')['unitprice'], 0.0001);

		// 100 less 10 % is 90: the invoice says 81, so the price becomes 90 and the discount stays
		$price = BuyPriceRules::applyToImportedLine($db, $user, $this->vendor, $this->entry($product, 'DISC', 81, 'l2'), $choices);
		$this->assertSame('updated', $price['status'], $price['message']);
		$row = BuyPriceRules::buyPrice($db, $this->vendor->id, $product->id, 'DISC');
		$this->assertEqualsWithDelta(90, $row['unitprice'], 0.0001);
		$this->assertEqualsWithDelta(10, $row['discount'], 0.0001);

		// The same price again: nothing to write
		$same = BuyPriceRules::applyToImportedLine($db, $user, $this->vendor, $this->entry($product, 'DISC', 81, 'l2'), $choices);
		$this->assertSame('unchanged', $same['status']);
	}

	/**
	 * An invoiced reference linked to the buying price it is ordered by finds its product, its price
	 * goes to that buying price, and it never becomes a buying price itself.
	 *
	 * @return	void
	 */
	public function testAnInvoicedReferenceStandsForTheBuyingPriceItIsLinkedTo()
	{
		global $db, $user;

		$product = $this->product('BPR3');
		$rowid = $this->buyPrice($product, 'ORDERREF', 20);

		$this->assertSame(-1, BuyPriceRules::setAlias($db, $this->vendor->id, 'ORDERREF', $rowid, $user), 'A buying price is not linked to itself');
		$this->assertSame(1, BuyPriceRules::setAlias($db, $this->vendor->id, 'BILLREF', $rowid, $user));
		$this->assertSame('ORDERREF', BuyPriceRules::aliasOf($db, $this->vendor->id, 'BILLREF')['ref']);

		$protocol = new CIIProtocol($db);
		$found = $protocol->findProductFromEinvoiceLine(array('prodsellerid' => 'BILLREF', 'prodname' => 'Something else', 'supplierId' => $this->vendor->id));
		$this->assertSame((int) $product->id, (int) $found['res']);
		$this->assertSame('alias', $found['matchtype']);
		$this->assertSame('ORDERREF', $found['buyref']);

		// The import writes on the reference it stands for
		$choices = array(BuyPriceRules::PRICE => array('l1' => 1));
		$result = BuyPriceRules::applyToImportedLine($db, $user, $this->vendor, $this->entry($product, $found['buyref'], 22, 'l1'), $choices);
		$this->assertSame('updated', $result['status']);
		$this->assertEqualsWithDelta(22, BuyPriceRules::buyPrice($db, $this->vendor->id, $product->id, 'ORDERREF')['unitprice'], 0.0001);
		$this->assertNull(BuyPriceRules::buyPrice($db, $this->vendor->id, 0, 'BILLREF'));

		$this->assertSame(1, BuyPriceRules::removeAlias($db, $this->vendor->id, 'BILLREF'));
		$this->assertNull(BuyPriceRules::aliasOf($db, $this->vendor->id, 'BILLREF'));
	}

	/**
	 * Before the options are written, an installation set up with an access point keeps what the
	 * import did, a new one writes nothing.
	 *
	 * @return	void
	 */
	public function testBeforeTheSetupIsWrittenAnInstalledModuleKeepsWritingPrices()
	{
		global $conf;

		unset($conf->global->{BuyPriceRules::SETUP_DONE_CONSTANT});
		$pdp = $conf->global->EINVOICING_PDP ?? null;

		$conf->global->EINVOICING_PDP = 'SUPERPDP';
		$this->assertTrue(BuyPriceRules::setupDecision(BuyPriceRules::PRICE));
		unset($conf->global->EINVOICING_PDP);
		$this->assertFalse(BuyPriceRules::setupDecision(BuyPriceRules::PRICE));

		if ($pdp !== null) {
			$conf->global->EINVOICING_PDP = $pdp;
		}
	}
}
