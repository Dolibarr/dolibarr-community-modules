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
 * \file		test/phpunit/ReceivedInvoiceVendorTest.php
 * \ingroup		einvoicing
 * \brief		The vendor of a received invoice no thirdparty carries the identifiers of: the
 *				thirdparties that look like it, and attaching it to one of them.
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
dol_include_once('einvoicing/class/document.class.php');
dol_include_once('einvoicing/class/utils/ReceivedInvoiceVendor.class.php');
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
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
 * Tests of ReceivedInvoiceVendor
 */
class ReceivedInvoiceVendorTest extends CommonClassTest
{
	/** @var int[]	Thirdparties created by a test */
	private $thirdparties = array();

	/**
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $db, $user;

		foreach ($this->thirdparties as $id) {
			$thirdparty = new Societe($db);
			if ($thirdparty->fetch($id) > 0) {
				$thirdparty->delete($id, $user);
			}
		}
		$this->thirdparties = array();
		parent::tearDown();
	}

	/**
	 * @param	string	$name		Name
	 * @param	string	$siren		SIREN, empty for none
	 * @param	int		$supplier	Whether it is a supplier
	 * @return	Societe
	 */
	private function thirdparty($name, $siren = '', $supplier = 0)
	{
		global $db, $user;

		$thirdparty = new Societe($db);
		$thirdparty->name = $name;
		$thirdparty->idprof1 = $siren;
		$thirdparty->client = ($supplier ? 0 : 1);
		$thirdparty->code_client = ($supplier ? '' : 'auto');
		$thirdparty->fournisseur = $supplier;
		$thirdparty->code_fournisseur = ($supplier ? 'auto' : '');
		$thirdparty->country_id = 1;
		$this->assertGreaterThan(0, $thirdparty->create($user), $thirdparty->error . ' ' . implode(', ', $thirdparty->errors));
		$this->thirdparties[] = (int) $thirdparty->id;
		$thirdparty->fetch($thirdparty->id);

		return $thirdparty;
	}

	/**
	 * @param	string	$name	Seller name
	 * @param	string	$siren	Seller SIREN, empty for none
	 * @param	string	$vat	Seller VAT number, empty for none
	 * @return	array<string,mixed>
	 */
	private static function header($name, $siren = '', $vat = '')
	{
		return array(
			'sellername' => $name,
			'sellerLegalOrgId' => $siren,
			'sellerLegalOrgScheme' => ($siren === '' ? '' : '0002'),
			'sellerTaxRegistations' => ($vat === '' ? array() : array('VA' => $vat)),
			'sellercountry' => 'FR',
		);
	}

	/**
	 * A name is compared on its significant words: no legal form, no accent, no punctuation.
	 *
	 * @return	void
	 */
	public function testANameIsComparedOnItsSignificantWords()
	{
		$this->assertSame(array('boulangerie', 'leger'), ReceivedInvoiceVendor::nameWords('S.A.S. Boulangerie Léger & Cie'));
	}

	/**
	 * The SIREN comes from the legal identifier, else from the SIRET, else from a French VAT number.
	 *
	 * @return	void
	 */
	public function testTheSirenIsReadFromTheDocument()
	{
		$this->assertSame('123456789', ReceivedInvoiceVendor::documentSiren(self::header('X', '123 456 789')));
		$this->assertSame('123456789', ReceivedInvoiceVendor::documentSiren(array('sellerGlobalIds' => array('0009' => '12345678900012'))));
		$this->assertSame('123456789', ReceivedInvoiceVendor::documentSiren(self::header('X', '', 'FR 12 123456789')));
		$this->assertSame('', ReceivedInvoiceVendor::documentSiren(self::header('X', '', 'DE123456789')));
	}

	/**
	 * A thirdparty looking like the vendor is offered, one carrying another SIREN too, but greyed:
	 * it is another company.
	 *
	 * @return	void
	 */
	public function testALookalikeWithAnotherSirenCannotBeChosen()
	{
		global $db;

		$suffix = 'Rvt' . getmypid();
		$withoutSiren = $this->thirdparty('Brasserie ' . $suffix . ' SARL');
		$otherSiren = $this->thirdparty('Brasserie ' . $suffix . ' Distribution', '999999999');

		$helper = new ReceivedInvoiceVendor($db);
		$candidates = array();
		foreach ($helper->findCandidates(self::header('BRASSERIE ' . strtoupper($suffix) . ' SAS', '123456789')) as $candidate) {
			$candidates[$candidate['id']] = $candidate['blocked'];
		}

		$this->assertArrayHasKey($withoutSiren->id, $candidates);
		$this->assertSame('', $candidates[$withoutSiren->id]);
		$this->assertArrayHasKey($otherSiren->id, $candidates);
		$this->assertSame('EInvoiceVendorOtherSiren', $candidates[$otherSiren->id]);
	}

	/**
	 * Attached, a customer gets the identifiers of the document and becomes a supplier; one carrying
	 * another SIREN is refused.
	 *
	 * @return	void
	 */
	public function testAttachingCompletesTheThirdparty()
	{
		global $db, $user;

		$suffix = 'Rva' . getmypid();
		$customer = $this->thirdparty('Fromagerie ' . $suffix);
		$helper = new ReceivedInvoiceVendor($db);

		$this->assertSame(1, $helper->attach($customer, self::header('Fromagerie ' . $suffix, '123456789', 'FR32123456789'), $user), (string) $customer->error . implode(", ", (array) $customer->errors));
		$attached = new Societe($db);
		$attached->fetch($customer->id);
		$this->assertSame('123456789', $attached->idprof1);
		$this->assertSame('FR32123456789', $attached->tva_intra);
		$this->assertEquals(1, $attached->fournisseur);

		$other = $this->thirdparty('Fromagerie ' . $suffix . ' Bis', '999999999', 1);
		$this->assertSame(-1, $helper->attach($other, self::header('Fromagerie ' . $suffix, '123456789'), $user));
	}

	/**
	 * A document giving no identifier cannot complete the thirdparty: the choice is kept for that
	 * invoice, with its stored documents, where the import reads it.
	 *
	 * @return	void
	 */
	public function testAChoiceForOneInvoiceIsKeptWithTheFlow()
	{
		global $db, $user;

		$supplier = $this->thirdparty('Charcuterie Rvc' . getmypid(), '', 1);
		$helper = new ReceivedInvoiceVendor($db);
		$this->assertSame(0, $helper->attach($supplier, self::header('Charcuterie'), $user));

		$flowId = 'rv_choice_' . getmypid();
		$document = new Document($db);
		$document->date_creation = dol_now();
		$document->fk_user_creat = $user->id;
		$document->flow_id = $flowId;
		$document->submittedat = dol_now();
		$document->provider = 'TESTVENDOR';
		$document->entity = 1;
		$this->assertGreaterThan(0, $document->create($user, 1));

		try {
			$this->assertTrue(Document::writeFlowChoices('TESTVENDOR', $flowId, array('socid' => (int) $supplier->id)));
			$this->assertSame((int) $supplier->id, Document::readFlowChoicesOfFlow($db, $flowId)['socid'] ?? 0);
		} finally {
			Document::deleteStoredFlowFiles('TESTVENDOR', $flowId);
			$document->delete($user, 1);
		}
	}

	/**
	 * The product a user chose for a line of one invoice is the one its import takes, whatever the
	 * matching would find, and it is reported as chosen so the import does not remember it for the vendor.
	 *
	 * @return	void
	 */
	public function testAProductChosenForALineIsTheOneTheImportTakes()
	{
		global $db, $user;

		$product = new Product($db);
		$product->ref = 'RVT-CHOSEN-' . getmypid();
		$product->label = 'Chosen product';
		$product->status_buy = 1;
		$this->assertGreaterThan(0, $product->create($user));

		$flowId = 'rv_line_' . getmypid();
		$document = new Document($db);
		$document->date_creation = dol_now();
		$document->fk_user_creat = $user->id;
		$document->flow_id = $flowId;
		$document->submittedat = dol_now();
		$document->provider = 'TESTVENDOR';
		$document->entity = 1;
		$this->assertGreaterThan(0, $document->create($user, 1));

		$line = array('lineid' => '001', 'prodsellerid' => 'RVT-REF', 'prodname' => 'Something the matching does not know', 'supplierId' => 0);
		try {
			$this->assertSame(Document::flowLineKey($line), Document::flowLineKey($line + array('rateApplicablePercent' => 20)), 'the key only depends on what identifies the line');
			Document::writeFlowChoices('TESTVENDOR', $flowId, array('lines' => array(Document::flowLineKey($line) => (int) $product->id)));

			$protocol = new CIIProtocol($db);
			$method = new ReflectionMethod($protocol, '_findOrCreateProductFromEinvoiceLine');
			$method->setAccessible(true);
			$res = $method->invoke($protocol, $line, $flowId);

			$this->assertSame((int) $product->id, (int) $res['res']);
			$this->assertSame('chosen', $res['matchtype'] ?? '');
		} finally {
			Document::deleteStoredFlowFiles('TESTVENDOR', $flowId);
			$document->delete($user, 1);
			$product->delete($user);
		}
	}
}
