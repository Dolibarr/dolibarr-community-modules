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
 * \file		test/phpunit/BuyPriceCurrencyTest.php
 * \ingroup		einvoicing
 * \brief		The buying prices the module writes keep their price when the module Multicurrency is
 *				enabled: update_buyprice() then takes the price from its arguments in currency.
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
dol_include_once('einvoicing/lib/einvoicing_vendorref.lib.php');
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
class BuyPriceCurrencyTest extends CommonClassTest
{
	/** @var Societe	Vendor of the test */
	private $vendor;
	/** @var Product	Product of the test */
	private $product;
	/** @var mixed		Module Multicurrency as it was before the test */
	private $multicurrency;

	/**
	 * A vendor and a product, the module Multicurrency enabled.
	 *
	 * @return	void
	 */
	protected function setUp(): void
	{
		global $conf, $db, $user;

		parent::setUp();
		$this->multicurrency = $conf->modules['multicurrency'] ?? null;
		$conf->modules['multicurrency'] = 'multicurrency';

		$this->vendor = new Societe($db);
		$this->vendor->name = 'Buy price currency ' . getmypid();
		$this->vendor->fournisseur = 1;
		$this->vendor->code_fournisseur = 'auto';
		$this->vendor->country_id = 1;
		$this->assertGreaterThan(0, $this->vendor->create($user), (string) $this->vendor->error);
		$this->vendor->fetch($this->vendor->id);

		$this->product = new Product($db);
		$this->product->ref = 'BPC-' . getmypid();
		$this->product->label = 'Buy price currency';
		$this->product->status_buy = 1;
		$this->assertGreaterThan(0, $this->product->create($user));
	}

	/**
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $conf, $db, $user;

		$db->query("DELETE FROM " . MAIN_DB_PREFIX . "product_fournisseur_price WHERE fk_soc = " . ((int) $this->vendor->id));
		$this->product->delete($user);
		$this->vendor->delete($this->vendor->id, $user);
		if ($this->multicurrency === null) {
			unset($conf->modules['multicurrency']);
		} else {
			$conf->modules['multicurrency'] = $this->multicurrency;
		}
		parent::tearDown();
	}

	/**
	 * A buying price of the vendor, written as the module writes one.
	 *
	 * @param	string				$ref		Reference of the vendor
	 * @param	float				$price		Unit price in the main currency
	 * @param	?ProductFournisseur	$current	Buying price rewritten
	 * @return	int								Row
	 */
	private function write($ref, $price, $current = null)
	{
		global $db, $user;

		$args = einvoicingBuyPriceCurrencyArgs($price, $current);
		$productfourn = new ProductFournisseur($db);
		$productfourn->id = (int) $this->product->id;
		$rowid = $productfourn->update_buyprice(1, $price, $user, 'HT', $this->vendor, 0, $ref, 20, 0, 0, 0, 0, 0, '', array(), '', $args[0], $args[1], $args[2], $args[3]);
		$this->assertGreaterThan(0, $rowid, (string) $productfourn->error);

		return (int) $rowid;
	}

	/**
	 * @param	int		$rowid	Row
	 * @return	ProductFournisseur
	 */
	private function read($rowid)
	{
		global $db;

		$pfp = new ProductFournisseur($db);
		$this->assertGreaterThan(0, $pfp->fetch_product_fournisseur_price($rowid));

		return $pfp;
	}

	/**
	 * Without the module, the arguments are the defaults of update_buyprice().
	 *
	 * @return	void
	 */
	public function testWithoutMulticurrencyTheArgumentsAreTheDefaults()
	{
		global $conf;

		unset($conf->modules['multicurrency']);
		$this->assertSame(array(0.0, 'HT', 1.0, ''), einvoicingBuyPriceCurrencyArgs(12.5));
	}

	/**
	 * A new buying price is in the main currency and keeps its price.
	 *
	 * @return	void
	 */
	public function testANewBuyingPriceKeepsItsPrice()
	{
		global $conf;

		$pfp = $this->read($this->write('NEWREF', 12.5));

		$this->assertEqualsWithDelta(12.5, (float) $pfp->fourn_unitprice, 0.0001);
		$this->assertSame((string) $conf->currency, (string) $pfp->fourn_multicurrency_code);
	}

	/**
	 * A buying price in another currency keeps it, with its rate, when it is rewritten.
	 *
	 * @return	void
	 */
	public function testARewrittenBuyingPriceKeepsItsCurrency()
	{
		global $db;

		$rowid = $this->write('USDREF', 20);
		$db->query("UPDATE " . MAIN_DB_PREFIX . "product_fournisseur_price SET multicurrency_code = 'USD', multicurrency_tx = 2, multicurrency_price = 40, multicurrency_unitprice = 40 WHERE rowid = " . ((int) $rowid));

		$current = $this->read($rowid);
		$this->assertSame(array(50.0, 'HT', 2.0, 'USD'), einvoicingBuyPriceCurrencyArgs(25, $current));
	}

	/**
	 * A vendor reference moved to another reference keeps its price.
	 *
	 * @return	void
	 */
	public function testARemappedReferenceKeepsItsPrice()
	{
		global $db, $user;

		$rowid = $this->write('OLDREF', 20);
		$error = '';
		$this->assertGreaterThan(0, einvoicingRemapVendorRef($db, $user, $rowid, (int) $this->product->id, 'NEWREF', $error), $error);

		$pfp = $this->read($rowid);
		$this->assertSame('NEWREF', (string) $pfp->ref_supplier);
		$this->assertEqualsWithDelta(20, (float) $pfp->fourn_unitprice, 0.0001);
	}
}
