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
 * \file		test/phpunit/ReceivedInvoiceFlowTest.php
 * \ingroup		einvoicing
 * \brief		A received invoice waiting in the reception journal, as its screen sees it: its vendor,
 *				the product of its lines, the choices of the user, and what the import would stop on.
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
dol_include_once('einvoicing/class/providers/SuperPDPProvider.class.php');
dol_include_once('einvoicing/class/utils/ReceivedInvoiceFlow.class.php');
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
$langs->load('einvoicing@einvoicing');


/**
 * An access point that never answers: everything is read from the stored documents.
 */
class ReceivedInvoiceFlowTestProvider extends SuperPDPProvider
{
	/**
	 * @param	string	$flowId		Flow
	 * @param	string	$docType	Document
	 * @param	string	$callType	Unused
	 * @return	array{status_code:int,response:?string}
	 */
	protected function fetchFlowDataFromApi($flowId, $docType, $callType = '')
	{
		return array('status_code' => 404, 'response' => null);
	}
}


/**
 * Tests of ReceivedInvoiceFlow
 */
class ReceivedInvoiceFlowTest extends CommonClassTest
{
	/** @var Document	Row of the journal of the test */
	private $document;
	/** @var string		SIREN of the vendor of the test invoice, unknown to the database */
	private $siren;
	/** @var Societe[]	Thirdparties created by a test */
	private $thirdparties = array();
	/** @var Product[]	Products created by a test */
	private $products = array();
	/** @var array<string,?string>	Options changed by a test, put back after it */
	private $options = array();

	/**
	 * A received invoice of the sample, from a vendor no thirdparty knows, waiting for validation.
	 *
	 * @return	void
	 */
	protected function setUp(): void
	{
		global $conf, $db, $user;

		parent::setUp();
		foreach (array('EINVOICING_THIRDPARTIES_AUTO_GENERATION', 'EINVOICING_PRODUCTS_AUTO_GENERATION', 'EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_DEFAULT_PRODUCT_CATCHALL') as $option) {
			$this->options[$option] = $conf->global->$option ?? null;
			unset($conf->global->$option);
		}

		$this->siren = '9' . str_pad((string) (getmypid() % 100000000), 8, '0', STR_PAD_LEFT);
		$xml = str_replace('000000002', $this->siren, (string) file_get_contents(__DIR__ . '/../samples/SPECIMEN-doli_ok.cii.xml'));

		$this->document = new Document($db);
		$this->document->date_creation = dol_now();
		$this->document->fk_user_creat = $user->id;
		$this->document->flow_id = 'rif_' . getmypid();
		$this->document->flow_type = 'SupplierInvoice';
		$this->document->flow_direction = 'In';
		$this->document->submittedat = dol_now();
		$this->document->provider = 'TESTFLOW';
		$this->document->entity = 1;
		$this->document->processing_status = Document::PROCESSING_TO_VALIDATE;
		$this->assertGreaterThan(0, $this->document->create($user, 1));
		$this->document->fetch($this->document->id);

		$dir = Document::flowStorageDir('TESTFLOW', $this->document->flow_id);
		dol_mkdir($dir);
		file_put_contents($dir . '/Converted.xml', $xml);
		file_put_contents($dir . '/manifest.json', json_encode(array('Converted' => array('status_code' => 200, 'file' => 'Converted.xml'))));
	}

	/**
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $conf, $user;

		Document::deleteStoredFlowFiles('TESTFLOW', $this->document->flow_id);
		$this->document->delete($user, 1);
		foreach ($this->products as $product) {
			$product->delete($user);
		}
		foreach ($this->thirdparties as $thirdparty) {
			$thirdparty->delete($thirdparty->id, $user);
		}
		$this->products = array();
		$this->thirdparties = array();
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
	 * @return	ReceivedInvoiceFlow		The flow of the test, read
	 */
	private function flow()
	{
		global $db;

		$provider = new ReceivedInvoiceFlowTestProvider($db);
		$provider->providerName = 'TESTFLOW';
		$flow = new ReceivedInvoiceFlow($db, $this->document);
		$this->assertTrue($flow->load($provider), $flow->loadError);

		return $flow;
	}

	/**
	 * @param	string	$name	Name
	 * @return	Societe
	 */
	private function thirdparty($name)
	{
		global $db, $user;

		$thirdparty = new Societe($db);
		$thirdparty->name = $name;
		$thirdparty->fournisseur = 1;
		$thirdparty->code_fournisseur = 'auto';
		$thirdparty->country_id = 1;
		$this->assertGreaterThan(0, $thirdparty->create($user), (string) $thirdparty->error);
		$thirdparty->fetch($thirdparty->id);
		$this->thirdparties[] = $thirdparty;

		return $thirdparty;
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
	 * Without its vendor, the import would stop: said before it is tried.
	 *
	 * @return	void
	 */
	public function testAnInvoiceWithoutItsVendorSaysTheImportWouldStop()
	{
		global $langs;

		$flow = $this->flow();

		$this->assertSame(0, $flow->vendorId());
		$this->assertCount(1, $flow->lines);
		$this->assertContains($langs->transnoentitiesnoconv('EInvoiceBlockedNoVendor'), $flow->importBlockers());
	}

	/**
	 * The vendor chosen when no thirdparty carries the identifiers of the invoice gets them; a product
	 * chosen for a line holds for this invoice, and remembered for the vendor it is found alone.
	 *
	 * @return	void
	 */
	public function testAVendorAttachedAndAProductRememberedAreFoundAlone()
	{
		global $user;

		$vendor = $this->thirdparty('MyBigCompany RIF' . getmypid());
		$flow = $this->flow();
		$this->assertSame(1, $flow->setVendor($vendor, $user)['res']);

		$flow = $this->flow();
		$this->assertSame((int) $vendor->id, $flow->vendorFoundId, 'the next invoices find it on their identifiers');
		$this->assertFalse($flow->vendorChosen);

		$keys = array_keys($flow->lines);
		$product = $this->product('RIF-PRODUCT');
		$this->assertTrue($flow->setLineProduct($keys[0], (int) $product->id));
		$this->assertSame('chosen', $flow->lineMatch($keys[0])['matchtype'] ?? '');
		$this->assertStringContainsString('<div class="flowproductlabel small">RIF-PRODUCT</div>', $flow->renderProductCell($keys[0], true, true), 'its label, not only its reference');

		$remember = $flow->rememberKey($keys[0]);
		$this->assertNotSame('', $remember['type']);
		$this->assertSame(1, $flow->rememberLine($keys[0], $user)['res']);
		$match = $flow->lineMatch($keys[0]);
		$this->assertSame((int) $product->id, (int) $match['res']);
		$this->assertNotSame('chosen', $match['matchtype'] ?? '', 'found by what was remembered, no more by the choice');

		// Forgotten, the buying price is removed and the line keeps its product for this invoice only
		$this->assertSame(1, $flow->forgetLine($keys[0], $user)['res']);
		$this->assertSame(0, $flow->rememberedProduct($remember['value']));
		$match = $flow->lineMatch($keys[0]);
		$this->assertSame((int) $product->id, (int) $match['res']);
		$this->assertSame('chosen', $match['matchtype'] ?? '');
		$this->assertSame(0, $flow->forgetLine($keys[0], $user)['res'], 'nothing left to forget');
	}

	/**
	 * When a thirdparty already carries the identifiers of the invoice, another one chosen is the vendor
	 * of this invoice only, and gets nothing: two thirdparties carrying one SIREN would be worse.
	 *
	 * @return	void
	 */
	public function testAnotherVendorThanTheOneFoundHoldsForThisInvoiceOnly()
	{
		global $user;

		$found = $this->thirdparty('MyBigCompany RIF' . getmypid());
		$this->flow()->setVendor($found, $user);
		$other = $this->thirdparty('Another RIF' . getmypid());

		$flow = $this->flow();
		$this->assertSame(1, $flow->setVendor($other, $user)['res']);

		$flow = $this->flow();
		$this->assertSame((int) $other->id, $flow->vendorId());
		$this->assertTrue($flow->vendorChosen);
		$reread = new Societe($other->db);
		$reread->fetch($other->id);
		$this->assertSame('', (string) $reread->idprof1);
	}
}
