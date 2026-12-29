<?php
/**
 *      \file       test/phpunit/ImportVatSrcCodeTest.php
 *      \ingroup    test
 *      \brief      PHPUnit tests for VAT rate and VATEX to Dolibarr VAT dictionary code mapping.
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db, $mysoc;

$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__).'/../../htdocs';
}
if (!file_exists($dolibarrHtdocs.'/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "'.$dolibarrHtdocs.'/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
require_once __DIR__.'/CommonClassTestCompat.inc.php';

if (empty($user->id)) {
	$user->fetch(1);
	if (method_exists($user, 'loadRights')) {
		$user->loadRights();
	} else {
		$user->getrights();
	}
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;

/**
 * Test the restoration of vat_src_code on imported supplier invoice lines.
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 */
class ImportVatSrcCodeTest extends CommonClassTest
{
	/** @var int[] Supplier invoices created by the tests */
	private $createdInvoiceIds = array();

	/** @var int[] VAT dictionary rows created by the tests */
	private $createdVatRowIds = array();

	/** @var array<string,string|null> Constants changed by the tests */
	private $savedConstants = array();

	/** @var int Country id of France */
	private $franceId = 0;

	/**
	 * Remove every object created by the tests and restore constants.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf, $db, $user;

		foreach ($this->savedConstants as $name => $value) {
			if ($value === null) {
				unset($conf->global->$name);
			} else {
				$conf->global->$name = $value;
			}
		}
		$this->savedConstants = array();

		foreach ($this->createdInvoiceIds as $id) {
			$invoice = new FactureFournisseur($db);
			if ($invoice->fetch($id) > 0) {
				$invoice->delete($user);
			}
		}
		$this->createdInvoiceIds = array();

		foreach ($this->createdVatRowIds as $id) {
			$db->query('DELETE FROM '.$db->prefix().'c_tva WHERE rowid = '.((int) $id));
		}
		$this->createdVatRowIds = array();

		parent::tearDown();
	}

	/**
	 * Build a normalized dictionary row for the resolver.
	 *
	 * @param string            $code    Dictionary code
	 * @param float|string      $rate    VAT rate
	 * @param string            $vatex   E-invoice exemption code
	 * @param int               $typeVat 0=all, 1=sell, 2=purchase
	 * @return array{rowid:int,code:string,txtva:float|string,type_vat:int,use_default:int,nprtva:int,einvoice_vatex:string}
	 */
	private function vatRow($code, $rate, $vatex = '', $typeVat = 0): array
	{
		return array(
			'rowid' => 0,
			'code' => $code,
			'txtva' => $rate,
			'type_vat' => $typeVat,
			'use_default' => 0,
			'nprtva' => 0,
			'einvoice_vatex' => $vatex,
		);
	}

	/**
	 * Call the resolver through reflection.
	 *
	 * @param array<string,mixed> $parsedLine    Parsed CII line
	 * @param array<int,array{rowid:int,code:string,txtva:float|string,type_vat:int,use_default:int,nprtva:int,einvoice_vatex:string}> $rows Dictionary rows
	 * @return string Resolved dictionary code
	 */
	private function resolve(array $parsedLine, array $rows): string
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'resolveImportedVatSrcCode');
		$method->setAccessible(true);

		return $method->invoke(new CIIProtocol($db), $parsedLine, $rows);
	}

	/**
	 * Call the dictionary loader through reflection.
	 *
	 * @param FactureFournisseur $invoice Supplier invoice
	 * @return array<int,array{rowid:int,code:string,txtva:float|string,type_vat:int,use_default:int,nprtva:int,einvoice_vatex:string}>
	 */
	private function loadDictionary(FactureFournisseur $invoice): array
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'loadImportVatDictionary');
		$method->setAccessible(true);

		return $method->invoke(new CIIProtocol($db), $invoice);
	}

	/**
	 * Return the country id of France.
	 *
	 * @return int Country id
	 */
	private function franceId(): int
	{
		global $db;

		if ($this->franceId > 0) {
			return $this->franceId;
		}

		$resql = $db->query("SELECT rowid FROM ".$db->prefix()."c_country WHERE code = 'FR'");
		$obj = $resql ? $db->fetch_object($resql) : null;
		$this->franceId = $obj ? (int) $obj->rowid : 0;
		$this->assertGreaterThan(0, $this->franceId, 'France must exist in the country dictionary');

		return $this->franceId;
	}

	/**
	 * Insert a VAT dictionary row and register it for cleanup.
	 *
	 * @param string $code    Dictionary code
	 * @param float  $rate    VAT rate
	 * @param int    $active  1=active, 0=inactive
	 * @param int    $typeVat 0=all, 1=sell, 2=purchase
	 * @param string $vatex   E-invoice exemption code
	 * @return int Row id
	 */
	private function insertVatRow($code, $rate, $active = 1, $typeVat = 2, $vatex = ''): int
	{
		global $conf, $db;

		$columns = array('fk_pays', 'code', 'taux', 'recuperableonly', 'use_default', 'note', 'accountancy_code_buy', 'active');
		$values = array(
			$this->franceId(),
			"'".$db->escape($code)."'",
			(float) $rate,
			0,
			0,
			"'VAT mapping test'",
			"'444MAPPING'",
			(int) $active,
		);
		if ((float) DOL_VERSION >= 19) {
			$columns[] = 'entity';
			$values[] = (int) $conf->entity;
		}
		if ((float) DOL_VERSION >= 20) {
			$columns[] = 'type_vat';
			$values[] = (int) $typeVat;
		}
		if ((float) DOL_VERSION >= 24) {
			$columns[] = 'einvoice_vatex';
			$values[] = "'".$db->escape($vatex)."'";
		}

		$sql = 'INSERT INTO '.$db->prefix().'c_tva ('.implode(', ', $columns).') VALUES ('.implode(', ', $values).')';
		$result = $db->query($sql);
		$this->assertTrue((bool) $result, (string) $db->lasterror());
		$rowid = (int) $db->last_insert_id($db->prefix().'c_tva');
		$this->assertGreaterThan(0, $rowid);
		$this->createdVatRowIds[] = $rowid;

		return $rowid;
	}

	/**
	 * Build an invoice with a French seller without writing it to the database.
	 *
	 * @return FactureFournisseur Invoice with its seller loaded
	 */
	private function invoiceWithFrenchSeller(): FactureFournisseur
	{
		global $db;

		$invoice = new FactureFournisseur($db);
		$seller = new Societe($db);
		$seller->country_id = $this->franceId();
		$seller->country_code = 'FR';
		$invoice->thirdparty = $seller;

		return $invoice;
	}

	/**
	 * Create a draft supplier invoice and register it for cleanup.
	 *
	 * @return FactureFournisseur Created invoice with a French seller
	 */
	private function createInvoice(): FactureFournisseur
	{
		global $db, $user;

		$invoice = new FactureFournisseur($db);
		$invoice->initAsSpecimen();
		$invoice->lines = array();
		$invoice->ref_supplier = 'VATCODE'.dol_strtoupper(bin2hex(random_bytes(5)));
		$invoice->special_code = 0;
		$id = $invoice->create($user);
		$this->assertGreaterThan(0, $id, $invoice->errorsToString());
		$this->createdInvoiceIds[] = $id;
		$invoice->fetch($id);

		$seller = new Societe($db);
		$seller->country_id = $this->franceId();
		$seller->country_code = 'FR';
		$invoice->thirdparty = $seller;

		return $invoice;
	}

	/**
	 * A unique rate and type match is used even when the CII category is unrelated.
	 *
	 * @return void
	 */
	public function testUniqueRateMatchIgnoresCiiCategory()
	{
		$rows = array($this->vatRow('AE-IC', 0));
		$parsedLine = array('categoryCode' => 'S', 'rateApplicablePercent' => 0, 'ExemptionReasonCode' => '');

		$this->assertSame('AE-IC', $this->resolve($parsedLine, $rows));
	}

	/**
	 * VATEX selects the row with the right rate, whatever the CII category is.
	 *
	 * @return void
	 */
	public function testVatexSelectsTheRowWithoutUsingCiiCategory()
	{
		$rows = array(
			$this->vatRow('AE', 0, 'VATEX-FR-AE'),
			$this->vatRow('AE-IC', 0, 'VATEX-EU-IC'),
			$this->vatRow('AE-IC-5', 5, 'VATEX-EU-IC'),
		);

		$this->assertSame('AE-IC', $this->resolve(array('categoryCode' => 'E', 'rateApplicablePercent' => 0, 'ExemptionReasonCode' => 'VATEX-EU-IC'), $rows));
		$this->assertSame('AE', $this->resolve(array('categoryCode' => 'E', 'rateApplicablePercent' => 0, 'ExemptionReasonCode' => 'VATEX-FR-AE'), $rows));
	}

	/**
	 * The hidden constant remains a fallback when the dictionary has no e-invoice VATEX value.
	 *
	 * @return void
	 */
	public function testHiddenConstantSelectsTheSubcode()
	{
		global $conf;

		$name = 'MAIN_VAT_EXEMPTION_CODE_FOR_'.price2num(0, 2).'_AE-IC';
		$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		$conf->global->$name = 'VATEX-EU-IC';
		$rows = array($this->vatRow('AE-IC', 0));
		$parsedLine = array('categoryCode' => 'S', 'rateApplicablePercent' => 0, 'ExemptionReasonCode' => 'VATEX-EU-IC');

		$this->assertSame('AE-IC', $this->resolve($parsedLine, $rows));
	}

	/**
	 * Missing, wrong-rate, sale-only or ambiguous mappings must not put an unbacked code on the line.
	 *
	 * @return void
	 */
	public function testUnknownOrAmbiguousMappingStaysEmpty()
	{
		$parsedLine = array('categoryCode' => 'S', 'rateApplicablePercent' => 20, 'ExemptionReasonCode' => '');
		$this->assertSame('', $this->resolve($parsedLine, array()));
		$this->assertSame('', $this->resolve($parsedLine, array($this->vatRow('S', 20, '', 1))));
		$this->assertSame('', $this->resolve($parsedLine, array($this->vatRow('S', 20), $this->vatRow('OTHER', 20))));

		$rows = array(
			$this->vatRow('AE', 0, 'VATEX-EU-AE'),
			$this->vatRow('AE-IC', 0, 'VATEX-EU-AE'),
		);
		$parsedLine = array('categoryCode' => 'S', 'rateApplicablePercent' => 0, 'ExemptionReasonCode' => 'VATEX-EU-AE');
		$this->assertSame('', $this->resolve($parsedLine, $rows));
		$this->assertSame('', $this->resolve($parsedLine, array($this->vatRow('AE', 0, 'VATEX-EU-AE', 1))));
		$this->assertSame('', $this->resolve(array('categoryCode' => 'S', 'rateApplicablePercent' => 5, 'ExemptionReasonCode' => 'VATEX-EU-AE'), array($this->vatRow('AE', 0, 'VATEX-EU-AE'))));
	}

	/**
	 * An inactive dictionary row is not used by the loader.
	 *
	 * @return void
	 */
	public function testInactiveDictionaryRowIsNotMapped()
	{
		$this->insertVatRow('S', 17.32, 0, 2, 'VATEX-TEST-INACTIVE');
		$invoice = $this->invoiceWithFrenchSeller();
		$rows = $this->loadDictionary($invoice);
		$parsedLine = array('categoryCode' => 'S', 'rateApplicablePercent' => 17.32, 'ExemptionReasonCode' => 'VATEX-TEST-INACTIVE');

		$this->assertSame('', $this->resolve($parsedLine, $rows));
	}

	/**
	 * A matching row is loaded, persisted by updateline() and found again by the core.
	 *
	 * @return void
	 */
	public function testDictionaryCodeIsPersistedAndResolvedByCore()
	{
		global $conf, $db, $mysoc;

		$name = 'MAIN_VAT_EXEMPTION_CODE_FOR_'.price2num(17.31, 2).'_S';
		$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		$conf->global->$name = 'VATEX-TEST-PERSISTENCE';
		$vatRowId = $this->insertVatRow('S', 17.31, 1, 2, 'VATEX-TEST-PERSISTENCE');
		$invoice = $this->createInvoice();
		$rows = $this->loadDictionary($invoice);
		$parsedLine = array('categoryCode' => 'UNRELATED', 'rateApplicablePercent' => 17.31, 'ExemptionReasonCode' => 'VATEX-TEST-PERSISTENCE');
		$code = $this->resolve($parsedLine, $rows);
		$this->assertSame('S', $code);

		$line = new SupplierInvoiceLine($db);
		$line->desc = 'VAT code mapping';
		$line->description = $line->desc;
		$line->subprice = 100.0;
		$line->tva_tx = 17.31;
		$line->vat_src_code = $code;
		$line->localtax1_tx = 0;
		$line->localtax2_tx = 0;
		$line->qty = 1;
		$line->fk_product = 0;
		$line->info_bits = 0;
		$line->product_type = 1;
		$line->remise_percent = 0;
		$line->date_start = '';
		$line->date_end = '';
		$line->array_options = array();
		$line->fk_unit = null;
		$line->multicurrency_subprice = 100.0;
		$line->ref_supplier = '';
		$line->special_code = 0;
		$line->fk_remise_except = 0;
		$invoice->lines = array($line);

		$protocol = new CIIProtocol($db);
		$this->assertTrue($protocol->createSupplierInvoiceLinesIntoDatabase($invoice), $invoice->errorsToString());

		$invoice->fetch($invoice->id);
		$invoice->fetch_lines();
		$storedLine = null;
		foreach ($invoice->lines as $line) {
			$storedLine = $line;
			break;
		}
		$this->assertTrue(is_object($storedLine));
		$this->assertSame('S', $storedLine->vat_src_code);
		$this->assertEquals(17.31, (float) $storedLine->tva_tx);

		$invoice->fetch_thirdparty();
		$seller = clone $invoice->thirdparty;
		$seller->country_code = 'FR';
		if ((float) DOL_VERSION >= 20) {
			$tax = getTaxesFromId('17.31 (S)', $mysoc, $seller, 0, 2);
		} else {
			$tax = getTaxesFromId('17.31 (S)', $mysoc, $seller, 0);
		}
		$this->assertSame($vatRowId, (int) $tax['rowid']);
		$this->assertSame('S', $tax['code']);
		$this->assertSame('444MAPPING', $tax['accountancy_code_buy']);
	}
}
