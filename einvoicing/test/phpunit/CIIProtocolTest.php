<?php
/* Copyright (C) 2026 ATM Consulting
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
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/CIIProtocolTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the line billing period (EN 16931 BG-26 / BT-134 / BT-135), in
 *                  both directions, and for the timezone the dates of a received document are read in.
 *                  Export (issue #435): buildLineItem() must place BillingSpecifiedPeriod where the
 *                  CII D22B schema sequence requires it. Import (issue #576): resolveLinePeriod()
 *                  must keep one side alone and refuse a period that ends before it starts.
 *                  Import (issue #853): a date of the document must be stored as the day it states,
 *                  whatever the timezone of the server that reads it.
 *                  Product reference: an absent one must not be used as a search key, and "0" is a
 *                  reference like any other, in both directions.
 *                  Import (issue #1050): a line with no product falls back on the default product or the
 *                  default service of the vendor, as the billing framework of the document (BT-23) says.
 *                  Import (issue #1031): the payment method of the document (BT-81) must reach the
 *                  supplier invoice for every code the dictionary of Dolibarr can answer.
 *                  Import made again (issue #1022): the draft is rebuilt in place, what the user added
 *                  to it stays, and the discounts of the previous import do not stay behind as credit.
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db;

// This module is deployed by symlinking this repository into htdocs/custom/einvoicing of one or several
// Dolibarr instances. Some test runners resolve the real (non-symlinked) path of this file before including
// it, which breaks a fixed "../../htdocs/master.inc.php" relative path. DOLIBARR_HTDOCS let's the developer/CI
// point explicitly at the Dolibarr instance to test against; otherwise we fall back to the relative path.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT . '/ecm/class/ecmfiles.class.php';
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

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class CIIProtocolTest extends CommonClassTest
{
	/** @var string	PHP default timezone saved at setUp() */
	private $savtz;

	/** @var int[] Supplier invoices created by a test, deleted at tearDown() */
	private $createdInvoiceIds = array();

	/** @var int[] Third parties created by a test, deleted at tearDown() */
	private $createdThirdpartyIds = array();

	/** @var array<string,mixed> Constants a test changed, put back at tearDown() (null: was not set) */
	private $savedConstants = array();

	/**
	 * Call the private CIIProtocol::buildLineItem() through reflection: pure line-level XML
	 * generation logic (no DB access, no side effect), the kind of private method the project
	 * convention allows testing this way instead of via a full document generation round-trip.
	 *
	 * @param	CIIProtocol		$protocol	Protocol instance
	 * @param	DOMDocument		$doc		Document used to create nodes
	 * @param	array			$line		Line data (see baseLineData())
	 * @return	DOMElement					The generated IncludedSupplyChainTradeLineItem node
	 */
	private function callBuildLineItem(CIIProtocol $protocol, DOMDocument $doc, array $line): DOMElement
	{
		$method = new ReflectionMethod(CIIProtocol::class, 'buildLineItem');
		$method->setAccessible(true);

		return $method->invoke($protocol, $doc, $line, 'EN16931');
	}

	/**
	 * Minimal line data covering every key read by buildLineItem(), with a neutral (no period,
	 * no discount, not a deposit) baseline that each test overrides as needed.
	 *
	 * @return array
	 */
	private function baseLineData(): array
	{
		return [
			'lineid' => 1,
			'prodsellerid' => '',
			'prodname' => 'Test product',
			'proddesc' => '',
			'netpriceamount' => 100.0,
			'billedquantity' => 1.0,
			'billedquantityunitcode' => 'C62',
			'tva_tx' => 20.0,
			'vat_src_code' => '',
			'categoryCode' => 'S',
			'rateApplicablePercent' => '20.00',
			'discountPercent' => 0,
			'lineTotalAmount' => 100.0,
			'linePeriodStart' => null,
			'linePeriodEnd' => null,
			'isDepositLine' => false,
		];
	}

	/**
	 * Return the direct DOMElement children (skipping comment nodes) of a node, as a plain
	 * array of tag names in document order - used to assert the CII schema element sequence.
	 *
	 * @param	DOMElement	$node	Parent node
	 * @return	array<int,string>	Tag names of DOMElement children, in order
	 */
	private function childElementNames(DOMElement $node): array
	{
		$names = [];
		foreach ($node->childNodes as $child) {
			if ($child instanceof DOMElement) {
				$names[] = $child->tagName;
			}
		}
		return $names;
	}

	/**
	 * With both bounds set, BillingSpecifiedPeriod must contain a StartDateTime and an
	 * EndDateTime, each formatted "Ymd" with the format="102" attribute (CII date format),
	 * and be positioned right after ApplicableTradeTax.
	 *
	 * @return void
	 */
	public function testBothDatesSetProducesFullPeriod()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument();

		$line = $this->baseLineData();
		$line['linePeriodStart'] = new DateTime('2026-07-01');
		$line['linePeriodEnd'] = new DateTime('2026-07-31');

		$el = $this->callBuildLineItem($protocol, $doc, $line);
		$sett = $el->getElementsByTagName('ram:SpecifiedLineTradeSettlement')->item(0);
		$this->assertNotNull($sett);

		$this->assertEquals(
			['ram:ApplicableTradeTax', 'ram:BillingSpecifiedPeriod', 'ram:SpecifiedTradeSettlementLineMonetarySummation'],
			$this->childElementNames($sett)
		);

		$period = $sett->getElementsByTagName('ram:BillingSpecifiedPeriod')->item(0);
		$this->assertNotNull($period);

		$start = $period->getElementsByTagName('ram:StartDateTime')->item(0);
		$this->assertNotNull($start);
		$startStr = $start->getElementsByTagName('udt:DateTimeString')->item(0);
		$this->assertEquals('20260701', $startStr->nodeValue);
		$this->assertEquals('102', $startStr->getAttribute('format'));

		$end = $period->getElementsByTagName('ram:EndDateTime')->item(0);
		$this->assertNotNull($end);
		$endStr = $end->getElementsByTagName('udt:DateTimeString')->item(0);
		$this->assertEquals('20260731', $endStr->nodeValue);
		$this->assertEquals('102', $endStr->getAttribute('format'));
	}

	/**
	 * With only the start date set, BillingSpecifiedPeriod must contain StartDateTime but no
	 * EndDateTime (BR-CO-20 allows a single-bound period).
	 *
	 * @return void
	 */
	public function testOnlyStartDateProducesStartOnly()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument();

		$line = $this->baseLineData();
		$line['linePeriodStart'] = new DateTime('2026-07-01');

		$el = $this->callBuildLineItem($protocol, $doc, $line);
		$sett = $el->getElementsByTagName('ram:SpecifiedLineTradeSettlement')->item(0);

		$period = $sett->getElementsByTagName('ram:BillingSpecifiedPeriod')->item(0);
		$this->assertNotNull($period);
		$this->assertEquals(1, $period->getElementsByTagName('ram:StartDateTime')->length);
		$this->assertEquals(0, $period->getElementsByTagName('ram:EndDateTime')->length);
	}

	/**
	 * With only the end date set, BillingSpecifiedPeriod must contain EndDateTime but no
	 * StartDateTime.
	 *
	 * @return void
	 */
	public function testOnlyEndDateProducesEndOnly()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument();

		$line = $this->baseLineData();
		$line['linePeriodEnd'] = new DateTime('2026-07-31');

		$el = $this->callBuildLineItem($protocol, $doc, $line);
		$sett = $el->getElementsByTagName('ram:SpecifiedLineTradeSettlement')->item(0);

		$period = $sett->getElementsByTagName('ram:BillingSpecifiedPeriod')->item(0);
		$this->assertNotNull($period);
		$this->assertEquals(0, $period->getElementsByTagName('ram:StartDateTime')->length);
		$this->assertEquals(1, $period->getElementsByTagName('ram:EndDateTime')->length);
	}

	/**
	 * With neither bound set (the vast majority of lines), no BillingSpecifiedPeriod node must
	 * be emitted at all (EN 16931 BR-CO-20: never an empty period block).
	 *
	 * @return void
	 */
	public function testNoDateProducesNoPeriodBlock()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument();

		$line = $this->baseLineData();

		$el = $this->callBuildLineItem($protocol, $doc, $line);
		$sett = $el->getElementsByTagName('ram:SpecifiedLineTradeSettlement')->item(0);

		$this->assertEquals(0, $sett->getElementsByTagName('ram:BillingSpecifiedPeriod')->length);
	}

	/**
	 * When a line has both a period and a discount, BillingSpecifiedPeriod must still be
	 * inserted before SpecifiedTradeAllowanceCharge (the discount block), since the CII D22B
	 * schema requires ApplicableTradeTax, then BillingSpecifiedPeriod, then
	 * SpecifiedTradeAllowanceCharge, then SpecifiedTradeSettlementLineMonetarySummation, in
	 * that exact order.
	 *
	 * @return void
	 */
	public function testPeriodAndDiscountKeepSchemaOrder()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument();

		$line = $this->baseLineData();
		$line['linePeriodStart'] = new DateTime('2026-07-01');
		$line['linePeriodEnd'] = new DateTime('2026-07-31');
		$line['discountPercent'] = 10;

		$el = $this->callBuildLineItem($protocol, $doc, $line);
		$sett = $el->getElementsByTagName('ram:SpecifiedLineTradeSettlement')->item(0);

		$this->assertEquals(
			['ram:ApplicableTradeTax', 'ram:BillingSpecifiedPeriod', 'ram:SpecifiedTradeAllowanceCharge', 'ram:SpecifiedTradeSettlementLineMonetarySummation'],
			$this->childElementNames($sett)
		);
	}

	/**
	 * Call the private CIIProtocol::resolveLinePeriod() through reflection, the same convention as
	 * callBuildLineItem() above: it reads nothing but its argument and touches no database.
	 *
	 * @param	CIIProtocol		$protocol	Protocol instance
	 * @param	array			$parsedLine	One line, as parseInvoiceLines() returns it
	 * @return	array{start: ?int, end: ?int}
	 */
	private function callResolveLinePeriod(CIIProtocol $protocol, array $parsedLine): array
	{
		$method = new ReflectionMethod(CIIProtocol::class, 'resolveLinePeriod');
		$method->setAccessible(true);

		return $method->invoke($protocol, $parsedLine);
	}

	/**
	 * A received line with both dates gives the two timestamps the supplier invoice line stores. The
	 * assertion is on the date, not on the exact second: what matters is the day the document declared.
	 *
	 * @return void
	 */
	public function testAReceivedPeriodBecomesTheLineDates()
	{
		global $db;

		$period = $this->callResolveLinePeriod(new CIIProtocol($db), [
			'lineid' => '1',
			'linePeriodStart' => '2026-06-01',
			'linePeriodEnd' => '2026-06-30',
		]);

		$this->assertIsInt($period['start']);
		$this->assertIsInt($period['end']);
		$this->assertSame('2026-06-01', dol_print_date($period['start'], '%Y-%m-%d', 'tzserver'));
		$this->assertSame('2026-06-30', dol_print_date($period['end'], '%Y-%m-%d', 'tzserver'));
	}

	/**
	 * One side alone is a period BR-CO-20 accepts, and facture_fourn_det holds one date without the
	 * other, so the side that is there is kept rather than the whole period dropped.
	 *
	 * @return void
	 */
	public function testOneSideAloneIsImported()
	{
		global $db;

		$protocol = new CIIProtocol($db);

		$startOnly = $this->callResolveLinePeriod($protocol, ['linePeriodStart' => '2026-06-01', 'linePeriodEnd' => null]);
		$this->assertSame('2026-06-01', dol_print_date($startOnly['start'], '%Y-%m-%d', 'tzserver'));
		$this->assertNull($startOnly['end']);

		$endOnly = $this->callResolveLinePeriod($protocol, ['linePeriodStart' => null, 'linePeriodEnd' => '2026-06-30']);
		$this->assertNull($endOnly['start']);
		$this->assertSame('2026-06-30', dol_print_date($endOnly['end'], '%Y-%m-%d', 'tzserver'));
	}

	/**
	 * A line with no period declares none: no date is invented from the invoice date, and the keys may
	 * be absent altogether since the parser only sets what the document carried.
	 *
	 * @return void
	 */
	public function testALineWithoutAPeriodGetsNoDates()
	{
		global $db;

		$protocol = new CIIProtocol($db);

		$this->assertSame(['start' => null, 'end' => null], $this->callResolveLinePeriod($protocol, []));
		$this->assertSame(['start' => null, 'end' => null], $this->callResolveLinePeriod($protocol, ['linePeriodStart' => null, 'linePeriodEnd' => null]));
		$this->assertSame(['start' => null, 'end' => null], $this->callResolveLinePeriod($protocol, ['linePeriodStart' => '', 'linePeriodEnd' => '']));
	}

	/**
	 * A period that ends before it starts breaks BR-30 and must not reach updateline(), which answers
	 * -1 on that pair (ErrorStartDateGreaterEnd) and would fail the import of the whole invoice. The
	 * line is imported without its period instead.
	 *
	 * @return void
	 */
	public function testAnInvertedPeriodIsDroppedRatherThanFailingTheImport()
	{
		global $db;

		$period = $this->callResolveLinePeriod(new CIIProtocol($db), [
			'lineid' => '2',
			'linePeriodStart' => '2026-03-01',
			'linePeriodEnd' => '2026-01-31',
		]);

		$this->assertSame(['start' => null, 'end' => null], $period);
	}

	/**
	 * Something unreadable where a date was expected must not reach idate() either: dol_stringtotime()
	 * answers a value that is not a usable timestamp, and the line is imported without the period.
	 *
	 * @return void
	 */
	public function testAnUnreadableDateIsIgnored()
	{
		global $db;

		$period = $this->callResolveLinePeriod(new CIIProtocol($db), [
			'linePeriodStart' => 'not a date',
			'linePeriodEnd' => 'NA',
		]);

		$this->assertSame(['start' => null, 'end' => null], $period);
	}

	/**
	 * The shape resolveLinePeriod() expects is not an assumption: this reads a document back through
	 * parseInvoiceLines() and checks the parser hands the two dates as 'Y-m-d' strings, then that the pair
	 * resolves to the days the document declared.
	 *
	 * @return void
	 */
	public function testWhatTheParserHandsOverIsWhatTheImportReads()
	{
		global $db;

		$protocol = new CIIProtocol($db);

		$xml = '<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100" xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100" xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
  <rsm:SupplyChainTradeTransaction>
    <ram:IncludedSupplyChainTradeLineItem>
      <ram:AssociatedDocumentLineDocument><ram:LineID>1</ram:LineID></ram:AssociatedDocumentLineDocument>
      <ram:SpecifiedTradeProduct><ram:Name>Prestation</ram:Name></ram:SpecifiedTradeProduct>
      <ram:SpecifiedLineTradeAgreement>
        <ram:NetPriceProductTradePrice><ram:ChargeAmount>100.00</ram:ChargeAmount></ram:NetPriceProductTradePrice>
      </ram:SpecifiedLineTradeAgreement>
      <ram:SpecifiedLineTradeDelivery><ram:BilledQuantity unitCode="C62">1</ram:BilledQuantity></ram:SpecifiedLineTradeDelivery>
      <ram:SpecifiedLineTradeSettlement>
        <ram:ApplicableTradeTax>
          <ram:TypeCode>VAT</ram:TypeCode>
          <ram:CategoryCode>S</ram:CategoryCode>
          <ram:RateApplicablePercent>20.00</ram:RateApplicablePercent>
        </ram:ApplicableTradeTax>
        <ram:BillingSpecifiedPeriod>
          <ram:StartDateTime><udt:DateTimeString format="102">20260601</udt:DateTimeString></ram:StartDateTime>
          <ram:EndDateTime><udt:DateTimeString format="102">20260630</udt:DateTimeString></ram:EndDateTime>
        </ram:BillingSpecifiedPeriod>
        <ram:SpecifiedTradeSettlementLineMonetarySummation><ram:LineTotalAmount>100.00</ram:LineTotalAmount></ram:SpecifiedTradeSettlementLineMonetarySummation>
      </ram:SpecifiedLineTradeSettlement>
    </ram:IncludedSupplyChainTradeLineItem>
  </rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>';

		$lines = $protocol->parseInvoiceLines($xml);
		$this->assertCount(1, $lines);
		$this->assertSame('2026-06-01', $lines[0]['linePeriodStart'], 'the parser normalises BT-134 to Y-m-d');
		$this->assertSame('2026-06-30', $lines[0]['linePeriodEnd'], 'the parser normalises BT-135 to Y-m-d');

		$period = $this->callResolveLinePeriod($protocol, $lines[0]);
		$this->assertSame('2026-06-01', dol_print_date($period['start'], '%Y-%m-%d', 'tzserver'));
		$this->assertSame('2026-06-30', dol_print_date($period['end'], '%Y-%m-%d', 'tzserver'));
	}

	/**
	 * A consolidated credit note (BT-3 = 262, issue #1058) is imported as a credit note. It was refused,
	 * and from the scheduler that refusal stopped every flow behind it.
	 *
	 * @return void
	 */
	public function testAConsolidatedCreditNoteIsACreditNote()
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'getDolibarrInvoiceType');
		$method->setAccessible(true);
		$protocol = new CIIProtocol($db);

		$this->assertSame(CommonInvoice::TYPE_CREDIT_NOTE, $method->invoke($protocol, '262'));
		$this->assertSame(CommonInvoice::TYPE_CREDIT_NOTE, $method->invoke($protocol, '381'));
		$this->assertSame('-1', $method->invoke($protocol, '385'), 'a code the French list does not allow stays refused');
	}

	/**
	 * A factored invoice, credit note or corrective invoice (393, 396, 472) is imported as its unfactored
	 * counterpart (380, 381, 384): factoring changes who is paid, not what the document is.
	 *
	 * @return void
	 */
	public function testAFactoredDocumentIsImportedAsItsUnfactoredType()
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'getDolibarrInvoiceType');
		$method->setAccessible(true);
		$protocol = new CIIProtocol($db);

		foreach (array('393' => '380', '396' => '381', '472' => '384') as $factored => $plain) {
			$this->assertSame($method->invoke($protocol, $plain), $method->invoke($protocol, $factored), $factored);
		}
	}

	/**
	 * A received line shows its name once, followed by a description that differs from it.
	 *
	 * @return void
	 */
	public function testALineDescriptionNeverRepeatsItsName()
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'resolveLineDescription');
		$method->setAccessible(true);
		$protocol = new CIIProtocol($db);

		$this->assertSame('FRAIS DE DOSSIER', $method->invoke($protocol, array('prodname' => 'FRAIS DE DOSSIER', 'proddesc' => 'FRAIS DE DOSSIER')));
		$this->assertSame("Fees\nFile 42", $method->invoke($protocol, array('prodname' => 'Fees', 'proddesc' => 'File 42')));
		$this->assertSame('Fees', $method->invoke($protocol, array('prodname' => 'Fees', 'proddesc' => '')));
		$this->assertSame('File 42', $method->invoke($protocol, array('prodname' => '', 'proddesc' => 'File 42')));
	}

	/**
	 * Save the timezone the tests below move.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		$this->savtz = date_default_timezone_get();
	}

	/**
	 * Put it back.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf, $db, $user;

		date_default_timezone_set($this->savtz);
		AbstractProtocol::$rebuildSupplierInvoiceId = 0;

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
		foreach ($this->createdThirdpartyIds as $id) {
			$thirdparty = new Societe($db);
			if ($thirdparty->fetch($id) > 0) {
				$thirdparty->delete($id, $user);
			}
		}
		$this->createdThirdpartyIds = array();

		parent::tearDown();
	}

	/**
	 * Timezones the dates are read in: UTC, one west of it (where issue #853 was reported), two east
	 * of it, one of them with a fractional offset, and the one furthest ahead.
	 *
	 * @return string[]	Timezone identifiers
	 */
	private function timezones(): array
	{
		return array('UTC', 'America/New_York', 'Europe/Paris', 'Asia/Kolkata', 'Pacific/Kiritimati');
	}

	/**
	 * The day DoliDB::idate() writes into the column for a timestamp, which is where issue #853
	 * happened: it formats with 'tzserver' on the seven supported cores.
	 *
	 * @param	int|string	$timestamp	Timestamp the import would store
	 * @return	string					The day the row carries
	 */
	private function storedDay($timestamp): string
	{
		return dol_print_date($timestamp, '%Y-%m-%d', 'tzserver');
	}

	/**
	 * The dates of a received document reach the row as the days the document states, on a server in
	 * any timezone: the period of a line (BT-134 / BT-135) and the due date (BT-9), read back the way
	 * DoliDB::idate() writes them. The dates of the invoice of issue #853.
	 *
	 * @return void
	 */
	public function testTheDayWrittenIsTheDayOfTheDocument()
	{
		global $db;

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

		$protocol = new CIIProtocol($db);
		$payment = new ReflectionMethod(CIIProtocol::class, '_applyPaymentInfoToSupplierInvoice');
		$payment->setAccessible(true);

		foreach ($this->timezones() as $tz) {
			date_default_timezone_set($tz);

			$period = $this->callResolveLinePeriod($protocol, array('linePeriodStart' => '2026-09-01', 'linePeriodEnd' => '2027-08-31'));
			$this->assertSame('2026-09-01', $this->storedDay($period['start']), 'wrong start on a server in ' . $tz);
			$this->assertSame('2027-08-31', $this->storedDay($period['end']), 'wrong end on a server in ' . $tz);

			$supplierInvoice = new FactureFournisseur($db);
			$payment->invoke($protocol, $supplierInvoice, array('paymentDueDate' => '2026-09-02'));
			$this->assertSame('2026-09-02', $this->storedDay($supplierInvoice->date_echeance), 'wrong due date on a server in ' . $tz);
		}
	}

	/**
	 * The payment method of a received document (BT-81, UNTDID 4461) reaches fk_mode_reglement of the
	 * supplier invoice, for every code of the table that the dictionary of Dolibarr can answer. The
	 * SEPA credit transfer (58) is the code issue #1031 was opened on: EN 16931 puts it on a par with
	 * the plain credit transfer (30) in BR-49/BR-50, and senders use one or the other.
	 *
	 * @return void
	 */
	public function testThePaymentMeansCodeReachesTheInvoice()
	{
		global $db;

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

		$protocol = new CIIProtocol($db);
		$payment = new ReflectionMethod(CIIProtocol::class, '_applyPaymentInfoToSupplierInvoice');
		$payment->setAccessible(true);

		$expected = array(
			'10' => 'LIQ',
			'20' => 'CHQ',
			'21' => 'CHQ',
			'22' => 'CHQ',
			'25' => 'CHQ',
			'26' => 'CHQ',
			'30' => 'VIR',
			'31' => 'VIR',
			'42' => 'VIR',
			'48' => 'CB',
			'49' => 'PRE',
			'54' => 'CB',
			'55' => 'CB',
			'58' => 'VIR',
			'59' => 'PRE',
		);

		foreach ($expected as $untdidCode => $dolibarrCode) {
			// Only the entries the dictionary of this instance serves: the module reads it with the
			// filter of the core on active entries, and a deactivated one is left empty by design.
			$paymentModeId = (int) dol_getIdFromCode($db, $dolibarrCode, 'c_paiement', 'code', 'id', 1, " AND active = 1");
			if ($paymentModeId <= 0) {
				continue;
			}

			$supplierInvoice = new FactureFournisseur($db);
			$payment->invoke($protocol, $supplierInvoice, array('paymentMeansCode' => $untdidCode));

			$this->assertSame($paymentModeId, (int) $supplierInvoice->mode_reglement_id, 'UNTDID 4461 code ' . $untdidCode . ' must be imported as ' . $dolibarrCode);
		}
	}

	/**
	 * A code of the list with no counterpart in the dictionary of Dolibarr (97, clearing between
	 * partners) leaves the payment method empty instead of picking a wrong one, and says so.
	 *
	 * @return void
	 */
	public function testAnUnmappedPaymentMeansCodeLeavesTheMethodEmpty()
	{
		global $db;

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

		$protocol = new CIIProtocol($db);
		$payment = new ReflectionMethod(CIIProtocol::class, '_applyPaymentInfoToSupplierInvoice');
		$payment->setAccessible(true);

		$supplierInvoice = new FactureFournisseur($db);
		$res = $payment->invoke($protocol, $supplierInvoice, array('paymentMeansCode' => '97'));

		$this->assertEmpty($supplierInvoice->mode_reglement_id, 'an unmapped code must not set a payment method');
		$this->assertStringContainsString('97', $res['message'], 'the code left out must be named in the message');
	}

	/**
	 * Two distinct active entries of each dictionary the payment settings point to, and a bank account
	 * id, so the sources of a setting can be told apart. Ids only: nothing is written.
	 *
	 * @return	array{terms:int[],modes:int[]}|null		Null when the dictionaries of this instance do not have two of each
	 */
	private function twoPaymentTermsAndModes()
	{
		global $db;

		$terms = array();
		$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "c_payment_term WHERE active = 1 AND type_cdr = 0 AND nbjour > 0 AND entity IN (" . getEntity('c_payment_term') . ") ORDER BY rowid LIMIT 2");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$terms[] = (int) $obj->rowid;
		}
		$modes = array();
		$resql = $db->query("SELECT id FROM " . MAIN_DB_PREFIX . "c_paiement WHERE active = 1 AND entity IN (" . getEntity('c_paiement') . ") ORDER BY id LIMIT 2");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$modes[] = (int) $obj->id;
		}

		return (count($terms) == 2 && count($modes) == 2) ? array('terms' => $terms, 'modes' => $modes) : null;
	}

	/**
	 * Rank the payment settings of a supplier invoice being imported with the given setup.
	 *
	 * @param	string				$from			Value of EINVOICING_IMPORT_PAYMENT_SETTINGS_FROM, '' for unset
	 * @param	array<string,int>	$fromDocument	What the received document gave
	 * @param	object				$vendor			Vendor, with its supplier defaults
	 * @param	?object				$template		Recurring template the invoice is attached to
	 * @param	array<string,mixed>	$invoiceFields	Fields of the invoice before ranking (date, due date...)
	 * @return	FactureFournisseur					The invoice, with its settings ranked
	 */
	private function rankPaymentSettings($from, array $fromDocument, $vendor, $template = null, array $invoiceFields = array())
	{
		global $conf, $db;

		$name = 'EINVOICING_IMPORT_PAYMENT_SETTINGS_FROM';
		if (!array_key_exists($name, $this->savedConstants)) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		}
		if ($from === '') {
			unset($conf->global->$name);
		} else {
			$conf->global->$name = $from;
		}

		$supplierInvoice = new FactureFournisseur($db);
		foreach ($fromDocument + $invoiceFields as $field => $value) {
			$supplierInvoice->$field = $value;
		}

		$rank = new ReflectionMethod(CIIProtocol::class, '_applyVendorDefaultsToSupplierInvoice');
		$rank->setAccessible(true);
		$rank->invoke(new CIIProtocol($db), $supplierInvoice, $vendor, $fromDocument, $template);

		return $supplierInvoice;
	}

	/**
	 * By default the payment terms, payment method and bank account set on the vendor card win over
	 * what the received document says, the way the creation form of the core preloads them on a typed
	 * supplier invoice. FactureFournisseur::create() reads none of them, so they were left out.
	 *
	 * @return void
	 */
	public function testTheVendorCardComesFirstByDefault()
	{
		global $db;

		$ids = $this->twoPaymentTermsAndModes();
		if ($ids === null) {
			$this->markTestSkipped('This instance has not two active payment terms and payment methods');
		}

		$vendor = new Societe($db);
		$vendor->cond_reglement_supplier_id = $ids['terms'][0];
		$vendor->mode_reglement_supplier_id = $ids['modes'][0];
		$vendor->fk_account = 7;
		$fromDocument = array('cond_reglement_id' => $ids['terms'][1], 'mode_reglement_id' => $ids['modes'][1], 'fk_account' => 0);

		foreach (array('', 'thirdparty') as $from) {
			$invoice = $this->rankPaymentSettings($from, $fromDocument, $vendor);

			$this->assertSame($ids['terms'][0], (int) $invoice->cond_reglement_id, 'the payment terms of the vendor must win (setup "' . $from . '")');
			$this->assertSame($ids['modes'][0], (int) $invoice->mode_reglement_id, 'the payment method of the vendor must win (setup "' . $from . '")');
			$this->assertSame(7, (int) $invoice->fk_account, 'the bank account of the vendor must be taken (setup "' . $from . '")');
		}
	}

	/**
	 * A vendor card left empty does not empty what the received document gave.
	 *
	 * @return void
	 */
	public function testAnEmptyVendorCardKeepsTheDocumentSettings()
	{
		global $db;

		$ids = $this->twoPaymentTermsAndModes();
		if ($ids === null) {
			$this->markTestSkipped('This instance has not two active payment terms and payment methods');
		}

		$vendor = new Societe($db);
		$fromDocument = array('cond_reglement_id' => $ids['terms'][1], 'mode_reglement_id' => $ids['modes'][1], 'fk_account' => 0);

		$invoice = $this->rankPaymentSettings('thirdparty', $fromDocument, $vendor);

		$this->assertSame($ids['terms'][1], (int) $invoice->cond_reglement_id, 'the payment terms of the document must stay');
		$this->assertSame($ids['modes'][1], (int) $invoice->mode_reglement_id, 'the payment method of the document must stay');
		$this->assertEmpty($invoice->fk_account, 'no bank account must come out of nowhere');
	}

	/**
	 * With "received document first", the document keeps the place it always had, and the vendor card
	 * only fills what it leaves empty: here the bank account, which a received document never gives.
	 *
	 * @return void
	 */
	public function testTheDocumentComesFirstWhenSetSo()
	{
		global $db;

		$ids = $this->twoPaymentTermsAndModes();
		if ($ids === null) {
			$this->markTestSkipped('This instance has not two active payment terms and payment methods');
		}

		$vendor = new Societe($db);
		$vendor->cond_reglement_supplier_id = $ids['terms'][0];
		$vendor->mode_reglement_supplier_id = $ids['modes'][0];
		$vendor->fk_account = 7;
		$fromDocument = array('cond_reglement_id' => $ids['terms'][1], 'mode_reglement_id' => $ids['modes'][1], 'fk_account' => 0);

		$invoice = $this->rankPaymentSettings('document', $fromDocument, $vendor);

		$this->assertSame($ids['terms'][1], (int) $invoice->cond_reglement_id, 'the payment terms of the document must win');
		$this->assertSame($ids['modes'][1], (int) $invoice->mode_reglement_id, 'the payment method of the document must win');
		$this->assertSame(7, (int) $invoice->fk_account, 'the vendor must still fill the bank account the document leaves empty');
	}

	/**
	 * A recurring template the invoice is attached to holds what the operator chose for that very
	 * subscription: it comes before the vendor card, which is a default for every invoice of the vendor.
	 *
	 * @return void
	 */
	public function testTheRecurringTemplateComesBeforeTheVendorCard()
	{
		global $db;

		$ids = $this->twoPaymentTermsAndModes();
		if ($ids === null) {
			$this->markTestSkipped('This instance has not two active payment terms and payment methods');
		}

		$vendor = new Societe($db);
		$vendor->cond_reglement_supplier_id = $ids['terms'][0];
		$vendor->mode_reglement_supplier_id = $ids['modes'][0];
		$vendor->fk_account = 7;
		$template = new stdClass();
		$template->cond_reglement_id = $ids['terms'][1];
		$template->mode_reglement_id = 0;
		$template->fk_account = 9;

		$invoice = $this->rankPaymentSettings('thirdparty', array('cond_reglement_id' => 0, 'mode_reglement_id' => 0, 'fk_account' => 0), $vendor, $template);

		$this->assertSame($ids['terms'][1], (int) $invoice->cond_reglement_id, 'the payment terms of the template must win over the vendor');
		$this->assertSame($ids['modes'][0], (int) $invoice->mode_reglement_id, 'the vendor must fill what the template leaves empty');
		$this->assertSame(9, (int) $invoice->fk_account, 'the bank account of the template must win over the vendor');
	}

	/**
	 * The due date the document states (BT-9) is what the vendor claims and is kept whatever the terms
	 * retained. Without one, it is computed from those terms, as the core does on a typed invoice.
	 *
	 * @return void
	 */
	public function testTheDueDateIsKeptOrComputedFromTheTerms()
	{
		global $db;

		$ids = $this->twoPaymentTermsAndModes();
		if ($ids === null) {
			$this->markTestSkipped('This instance has not two active payment terms and payment methods');
		}

		$vendor = new Societe($db);
		$vendor->cond_reglement_supplier_id = $ids['terms'][0];
		$invoiceDate = dol_mktime(12, 0, 0, 3, 2, 2026);
		$statedDueDate = dol_mktime(12, 0, 0, 4, 30, 2026);
		$noDocument = array('cond_reglement_id' => 0, 'mode_reglement_id' => 0, 'fk_account' => 0);

		$invoice = $this->rankPaymentSettings('thirdparty', $noDocument, $vendor, null, array('date' => $invoiceDate, 'date_echeance' => $statedDueDate));
		$this->assertSame($statedDueDate, (int) $invoice->date_echeance, 'the due date the document states must be kept');

		$invoice = $this->rankPaymentSettings('thirdparty', $noDocument, $vendor, null, array('date' => $invoiceDate));
		$expected = new FactureFournisseur($db);
		$expected->date = $invoiceDate;
		$expected->cond_reglement_id = $ids['terms'][0];
		$this->assertNotEmpty($invoice->date_echeance, 'without a due date in the document, one must be computed from the terms');
		$this->assertSame((int) $expected->calculate_date_lim_reglement(), (int) $invoice->date_echeance, 'the due date must be the one the terms give');
	}

	/**
	 * A received document carrying several payment means: the accounts it announces (BT-84, BT-85,
	 * BT-86) are all read, in document order, the same account written twice is kept once, and a
	 * payment means without an IBAN - a cash payment - announces no account at all. Issue #1031.
	 *
	 * @return void
	 */
	public function testThePayeeBankAccountsAreReadFromTheDocument()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$accounts = $protocol->parsePayeeBankAccounts($this->documentWithPayeeBankAccounts());

		$this->assertCount(2, $accounts, 'the cash payment means and the repeated account must not add an entry');

		$this->assertSame('FR76 3000 6000 0112 3456 7890 189', $accounts[0]['iban'], 'the IBAN is kept as the document writes it');
		$this->assertSame('AGRIFRPPXXX', $accounts[0]['bic'], 'BT-86 comes from the financial institution of the same payment means');
		$this->assertSame('ACME SAS', $accounts[0]['accountName'], 'BT-85');

		$this->assertSame('DE89370400440532013000', $accounts[1]['iban'], 'the second account of the document');
		$this->assertSame('', $accounts[1]['bic'], 'that payment means carries no BIC');

		// parseInvoiceHeader() keeps the first account only, which is what the rest of the import reads
		$header = $protocol->parseInvoiceHeader($this->documentWithPayeeBankAccounts());
		$this->assertSame('FR76 3000 6000 0112 3456 7890 189', $header['iban']);
	}

	/**
	 * A document with four payment means: one full account, the same IBAN again written without
	 * spaces, a second account, and a cash payment.
	 *
	 * @return string	CII document
	 */
	private function documentWithPayeeBankAccounts(): string
	{
		return '<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100" xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100" xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
	<rsm:SupplyChainTradeTransaction>
		<ram:ApplicableHeaderTradeSettlement>
			<ram:SpecifiedTradeSettlementPaymentMeans>
				<ram:TypeCode>58</ram:TypeCode>
				<ram:PayeePartyCreditorFinancialAccount>
					<ram:IBANID>FR76 3000 6000 0112 3456 7890 189</ram:IBANID>
					<ram:AccountName>ACME SAS</ram:AccountName>
				</ram:PayeePartyCreditorFinancialAccount>
				<ram:PayeeSpecifiedCreditorFinancialInstitution>
					<ram:BICID>AGRIFRPPXXX</ram:BICID>
				</ram:PayeeSpecifiedCreditorFinancialInstitution>
			</ram:SpecifiedTradeSettlementPaymentMeans>
			<ram:SpecifiedTradeSettlementPaymentMeans>
				<ram:TypeCode>30</ram:TypeCode>
				<ram:PayeePartyCreditorFinancialAccount>
					<ram:IBANID>FR7630006000011234567890189</ram:IBANID>
				</ram:PayeePartyCreditorFinancialAccount>
			</ram:SpecifiedTradeSettlementPaymentMeans>
			<ram:SpecifiedTradeSettlementPaymentMeans>
				<ram:TypeCode>31</ram:TypeCode>
				<ram:PayeePartyCreditorFinancialAccount>
					<ram:IBANID>DE89370400440532013000</ram:IBANID>
				</ram:PayeePartyCreditorFinancialAccount>
			</ram:SpecifiedTradeSettlementPaymentMeans>
			<ram:SpecifiedTradeSettlementPaymentMeans>
				<ram:TypeCode>10</ram:TypeCode>
			</ram:SpecifiedTradeSettlementPaymentMeans>
		</ram:ApplicableHeaderTradeSettlement>
	</rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>';
	}

	/**
	 * What the second argument buys, on the timezone the defect was reported from: left out,
	 * dol_stringtotime() answers midnight UTC, which idate() writes as the day before.
	 *
	 * @return void
	 */
	public function testTheDefaultOfTheCoreLosesADayWestOfUtc()
	{
		global $db;

		date_default_timezone_set('America/New_York');

		$this->assertSame('2026-09-01', $this->storedDay(dol_stringtotime('2026-09-02')), 'the state of issue #853');
		$this->assertSame('2026-09-02', $this->storedDay(dol_stringtotime('2026-09-02', 'tzserver')));

		$period = $this->callResolveLinePeriod(new CIIProtocol($db), array('linePeriodStart' => '2026-09-02'));
		$this->assertSame('2026-09-02', $this->storedDay($period['start']), 'the import must read the day in the timezone of the server');
	}

	/**
	 * The instant stored for a day, whatever the timezone: midnight of the server day, which is what
	 * the line form of the core writes for the same field.
	 *
	 * @return void
	 */
	public function testALinePeriodIsMidnightOfTheServerDay()
	{
		global $db;

		$protocol = new CIIProtocol($db);

		foreach ($this->timezones() as $tz) {
			date_default_timezone_set($tz);

			$period = $this->callResolveLinePeriod($protocol, array('linePeriodStart' => '2026-09-01', 'linePeriodEnd' => '2026-09-30'));

			$this->assertSame('2026-09-01 00:00:00', dol_print_date($period['start'], '%Y-%m-%d %H:%M:%S', 'tzserver'), 'wrong start in ' . $tz);
			$this->assertSame('2026-09-30 00:00:00', dol_print_date($period['end'], '%Y-%m-%d %H:%M:%S', 'tzserver'), 'wrong end in ' . $tz);
		}
	}

	/**
	 * A vendor identified by its SIREN, as the automatic creation of the import leaves it.
	 *
	 * @param	string	$siren	SIREN identifying the vendor
	 * @return	int				Id of the created thirdparty
	 */
	private function createSellerVendor($siren)
	{
		global $db, $user;

		require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';	// Societe::create() of Dolibarr 21 calls getCountry() without loading it

		$thirdparty = new Societe($db);
		$thirdparty->name = 'Vendor of the seller lookup test';
		$thirdparty->country_code = 'FR';
		$thirdparty->idprof1 = $siren;
		$thirdparty->fournisseur = 1;
		$thirdparty->code_fournisseur = 'auto';

		$id = $thirdparty->create($user);
		$this->assertGreaterThan(0, $id, 'Could not create the vendor of the test: ' . $thirdparty->error . ' ' . implode(', ', $thirdparty->errors));

		return $id;
	}

	/**
	 * Seller block of a received document, reduced to what the vendor lookup reads.
	 *
	 * @param	string	$siren	SIREN carried by the document
	 * @return	array			Seller information, as the protocols parse it
	 */
	private function sellerInfo($siren)
	{
		return array(
			'sellername' => 'Vendor of the seller lookup test',
			'sellerlineone' => '1 rue du Test',
			'sellerpostcode' => '86000',
			'sellercity' => 'Poitiers',
			'sellercountry' => 'FR',
			'sellerGlobalIds' => array('0002' => $siren),
		);
	}

	/**
	 * The vendor lookup the import runs before anything else, called on its own. product_mapping.php
	 * names the vendor of a flow with it, so its answer has to stay the answer of the import.
	 *
	 * @param	array	$sellerInfo	Seller information
	 * @return	array				Answer of findThirdpartyFromEInvoiceSeller()
	 */
	private function lookupSeller($sellerInfo)
	{
		global $db;

		$protocol = new CIIProtocol($db);

		return $protocol->findThirdpartyFromEInvoiceSeller($sellerInfo);
	}

	/**
	 * Number of thirdparties carrying a SIREN, to tell a lookup that found nothing from one that
	 * created what it was looking for. The column of idprof1 is named after what it holds in France.
	 *
	 * @param	string	$siren	SIREN to count
	 * @return	int				Number of rows
	 */
	private function nbThirdpartiesWithSiren($siren)
	{
		global $db;

		$sql = "SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "societe WHERE siren = '" . $db->escape($siren) . "'";
		$resql = $db->query($sql);
		$this->assertNotFalse($resql, 'Could not count the thirdparties: ' . $db->lasterror());
		$obj = $db->fetch_object($resql);

		return (int) $obj->nb;
	}

	/**
	 * The lookup answers the vendor the SIREN of the document identifies.
	 *
	 * @return void
	 */
	public function testSellerLookupFindsTheVendorByItsLegalIdentifier()
	{
		$siren = '000000015';
		$socid = $this->createSellerVendor($siren);

		$res = $this->lookupSeller($this->sellerInfo($siren));

		$this->assertEquals($socid, $res['res'], 'The lookup did not find the vendor by its SIREN: ' . $res['message']);
	}

	/**
	 * An unknown seller is answered with 0, and nothing is created: the lookup is read only, where the
	 * synchronization around it creates the vendor when the option says so.
	 *
	 * @return void
	 */
	public function testSellerLookupCreatesNothingWhenTheSellerIsUnknown()
	{
		global $conf;

		// On, so a lookup that would go on creating like the synchronization does would be caught here.
		$saved = $conf->global->EINVOICING_THIRDPARTIES_AUTO_GENERATION ?? null;
		$conf->global->EINVOICING_THIRDPARTIES_AUTO_GENERATION = 1;

		try {
			$siren = '000000016';
			$this->assertEquals(0, $this->nbThirdpartiesWithSiren($siren), 'The SIREN of the test is already used');

			$res = $this->lookupSeller($this->sellerInfo($siren));

			$this->assertEquals(0, $res['res'], 'The lookup answered a thirdparty for a SIREN nobody carries');
			$this->assertEquals(0, $this->nbThirdpartiesWithSiren($siren), 'The lookup created the vendor it was only asked about');
		} finally {
			if ($saved === null) {
				unset($conf->global->EINVOICING_THIRDPARTIES_AUTO_GENERATION);
			} else {
				$conf->global->EINVOICING_THIRDPARTIES_AUTO_GENERATION = $saved;
			}
		}
	}

	/**
	 * A name is not an identity (BT-27 and BT-28 are descriptive): a document carrying no structured
	 * identifier is not attached to the vendor that merely bears the same name (issue #739).
	 *
	 * @return void
	 */
	public function testSellerLookupDoesNotMatchOnTheNameAlone()
	{
		$siren = '000000017';
		$this->createSellerVendor($siren);

		$sellerInfo = $this->sellerInfo($siren);
		unset($sellerInfo['sellerGlobalIds']);

		$res = $this->lookupSeller($sellerInfo);

		$this->assertEquals(0, $res['res'], 'The lookup attached the document to a vendor on its name alone');
	}

	/**
	 * Real aggregated invoice line, as a payroll provider sends it: one line standing for the whole
	 * invoice, with no vendor reference, no buyer reference and no GTIN, and a label far longer than
	 * the 128 characters of product_fournisseur_price.ref_fourn. Anonymized sample of a document
	 * received in production. It lives outside test/samples, which holds the documents the module emits
	 * and the CI validates: this one is a received document, and it breaks BR-53 as its sender sent it.
	 *
	 * @return void
	 */
	public function testAnAggregatedLineCarriesNoProductIdentifierAtAll()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$xml = file_get_contents(__DIR__ . '/fixtures/received/aggregated_line_without_product_ref.xml');
		$this->assertNotFalse($xml, 'sample file not readable');

		$lines = $protocol->parseInvoiceLines($xml);

		$this->assertCount(1, $lines, 'the sample is a single aggregated line');
		$this->assertSame('', trim((string) ($lines[0]['prodsellerid'] ?? '')), 'no BT-155 expected');
		$this->assertSame('', trim((string) ($lines[0]['prodbuyerid'] ?? '')), 'no BT-156 expected');
		$this->assertSame('', trim((string) ($lines[0]['prodglobalid'] ?? '')), 'no BT-157 expected');
		$this->assertGreaterThan(128, strlen((string) $lines[0]['prodname']), 'the label cannot be used as a ref_fourn');
	}

	/**
	 * A line carrying no vendor reference must not be bound to a product. Looked up as it stands, an
	 * absent reference matches any vendor price row whose ref_fourn is empty, and the line silently
	 * takes a product it has nothing to do with.
	 *
	 * @return void
	 */
	public function testAnAbsentVendorReferenceDoesNotMatchAnEmptyVendorPrice()
	{
		global $conf, $db;

		$socid = $this->vendorWithoutAnyPrice();

		// Written in SQL on purpose: Product::create() refuses for reasons that depend on the setup of
		// the instance (reference module, accountancy defaults), and the fixture only needs a row to
		// join on. The class-wide transaction of CommonClassTest rolls both inserts back.
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "product (entity, datec, ref, label, fk_product_type, tosell, tobuy, tva_tx)";
		$sql .= " VALUES (" . ((int) $conf->entity) . ", '" . $db->idate(dol_now()) . "'";
		$sql .= ", 'EITEST-" . $db->escape(uniqid()) . "', 'Bench product reachable only through an empty vendor reference', 1, 0, 1, 20)";
		$this->assertNotFalse($db->query($sql), 'could not create the bench product: ' . $db->lasterror());
		$productid = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'product');
		$this->assertGreaterThan(0, $productid, 'the bench product got no id');

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "product_fournisseur_price";
		$sql .= " (entity, datec, fk_product, fk_soc, ref_fourn, price, quantity, unitprice, tva_tx)";
		$sql .= " VALUES (" . ((int) $conf->entity) . ", '" . $db->idate(dol_now()) . "'";
		$sql .= ", " . ((int) $productid) . ", " . ((int) $socid) . ", '', 10, 1, 10, 20)";
		$this->assertNotFalse($db->query($sql), 'could not create the vendor price with an empty reference: ' . $db->lasterror());

		$protocol = new CIIProtocol($db);
		$found = $protocol->findProductFromEinvoiceLine(array(
			'prodsellerid' => '',
			'prodname' => 'A label that matches no product at all ' . uniqid(),
			'supplierId' => $socid,
		));

		$this->assertSame(0, (int) $found['res'], 'an absent vendor reference must not resolve to a product');
	}

	/**
	 * EN 16931 bounds none of the texts of a document, the columns they are written to are bounded: a
	 * longer seller name, town, phone, item name (BT-153, 272 characters on a real aggregated line) or
	 * vendor reference (BT-155) was refused by the database and stopped the whole synchronization. The
	 * document imports, and imported again it finds the same third party and product.
	 *
	 * @return void
	 */
	public function testADocumentWithTextsLongerThanTheColumnsIsImported()
	{
		global $conf, $db, $user;

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
		// The invoice is written with the user as its author: this file loads none at the top.
		if (empty($user->id)) {
			$user->fetch(1);
		}

		$R = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
		$doc = new DOMDocument();
		$doc->load(__DIR__ . '/fixtures/received_documents/cii_rounding_amount.xml');
		$xp = new DOMXPath($doc);
		$xp->registerNamespace('ram', $R);
		$siren = (string) random_int(100000000, 999999999);
		$seller = $xp->query('//ram:SellerTradeParty')->item(0);
		$xp->query('ram:GlobalID', $seller)->item(0)->nodeValue = $siren . '00017';
		$xp->query('ram:SpecifiedLegalOrganization/ram:ID', $seller)->item(0)->nodeValue = $siren;
		$xp->query('ram:SpecifiedTaxRegistration/ram:ID', $seller)->item(0)->nodeValue = 'FR00' . $siren;
		$xp->query('ram:Name', $seller)->item(0)->nodeValue = 'LONG ' . $siren . ' ' . str_repeat('Société à responsabilité limitée ', 5);
		$xp->query('ram:PostalTradeAddress/ram:CityName', $seller)->item(0)->nodeValue = str_repeat('Saint-Rémy-', 6);
		$contact = $doc->createElementNS($R, 'DefinedTradeContact');
		$phone = $doc->createElementNS($R, 'TelephoneUniversalCommunication');
		$phone->appendChild($doc->createElementNS($R, 'CompleteNumber', '+33 1 23 45 67 89 / +33 6 12 34 56 78'));
		$contact->appendChild($phone);
		$seller->insertBefore($contact, $xp->query('ram:PostalTradeAddress', $seller)->item(0));
		$product = $xp->query('//ram:SpecifiedTradeProduct')->item(0);
		$product->insertBefore($doc->createElementNS($R, 'SellerAssignedID', 'REF-' . $siren . '-' . str_repeat('0123456789', 15)), $product->firstChild);
		$xp->query('ram:Name', $product)->item(0)->nodeValue = 'ITEM ' . $siren . ' ' . str_repeat('désignation longue ', 16);
		$docid = $xp->query('//*[local-name()="ExchangedDocument"]/*[local-name()="ID"]')->item(0);

		$saved = array();
		foreach (array('EINVOICING_THIRDPARTIES_AUTO_GENERATION' => 1, 'EINVOICING_PRODUCTS_AUTO_GENERATION' => 1, 'EINVOICING_IMPORT_AS_FREE_LINES' => 0) as $name => $value) {
			$saved[$name] = getDolGlobalString($name);
			$conf->global->$name = $value;
		}
		$found = array();
		foreach (array(1, 2) as $run) {
			$docid->nodeValue = 'LONG-' . $siren . '-' . $run;
			$res = (new CIIProtocol($db))->createSupplierInvoiceFromSource($doc->saveXML(), null, 'test-long-' . $siren . '-' . $run);
			$invoice = new FactureFournisseur($db);
			if (($res['res'] ?? 0) > 0 && $invoice->fetch((int) $res['res']) > 0) {
				$found[$run] = $invoice->socid . '/' . $invoice->lines[0]->fk_product;
			}
			$this->assertArrayHasKey($run, $found, 'import ' . $run . ': ' . strip_tags((string) ($res['message'] ?? '')));
		}
		foreach ($saved as $name => $value) {
			$conf->global->$name = $value;
		}

		$this->assertSame($found[1], $found[2], 'imported again, the document finds the same third party and product');
		$line = $invoice->lines[0];
		$this->assertSame(128, dol_strlen((string) $line->ref_supplier), 'BT-155 is cut to the 128 characters of its columns');
		$item = new Product($db);
		$item->fetch((int) $line->fk_product);
		$this->assertSame(trim(dol_substr($xp->query('ram:Name', $product)->item(0)->nodeValue, 0, 255)), $item->label, 'BT-153 is cut to the 255 characters of the product label');
		$this->assertStringContainsString(trim($xp->query('ram:Name', $product)->item(0)->nodeValue), (string) $line->description, 'the line keeps the whole item name');
	}

	/**
	 * eiProductRef() must build the exact string Product::create() stores for the same input: the
	 * lookup and the two creation call sites of _findOrCreateProductFromEinvoiceLine() all build the
	 * 'EI-' reference through this one helper, and the two drifted apart once already (PR #867 fixed
	 * dol_sanitizeFileName() alone, leaving dol_string_nospecial() - a space among the characters it
	 * touches - still able to make the lookup miss a product the creation had itself just stored under
	 * a different string).
	 *
	 * @return void
	 */
	public function testEiProductRefIsWhatProductCreateStores()
	{
		global $db, $user;

		if (empty($user->id)) {
			$user->fetch(1);
		}

		foreach (array('A1234|10|42', 'Réf [A] = 1,5m', "L'étagère, modèle 'A'") as $vendorRef) {
			$ref = CIIProtocol::eiProductRef($vendorRef);

			$product = new Product($db);
			$product->ref = $ref;
			$product->label = 'Bench product for eiProductRef - ' . uniqid();
			$product->type = Product::TYPE_PRODUCT;
			$product->status = 0;
			$product->status_buy = 1;

			$resCreate = $product->create($user);
			$this->assertGreaterThan(0, $resCreate, 'could not create the bench product for "' . $vendorRef . '": ' . $product->error);
			$this->assertSame($ref, $product->ref, 'Product::create() stored a different reference than eiProductRef() computed for "' . $vendorRef . '": the lookup built from the same helper would miss it');
		}
	}

	/**
	 * A product created at import gets no barcode by default: the codes of our numbering are not to be
	 * spent on vendor products (#1159).
	 *
	 * @return void
	 */
	public function testAProductCreatedAtImportGetsNoBarcodeByDefault()
	{
		list($res, $item) = $this->importWithBarcodeSetup(0, null);
		$this->assertGreaterThan(0, (int) $res['res'], 'import: ' . strip_tags((string) ($res['message'] ?? '')));
		$this->assertSame('', (string) $item->barcode, 'no barcode is taken from the numbering');
	}

	/**
	 * A numbering module with a mask requires a barcode on every product: the product gets the next
	 * code even without the option, or the import could never create it (#1159).
	 *
	 * @return void
	 */
	public function testABarcodeRequiredByTheSetupIsAlwaysGiven()
	{
		list($res, $item) = $this->importWithBarcodeSetup(0, '1159{000000}');
		$this->assertGreaterThan(0, (int) $res['res'], 'import: ' . strip_tags((string) ($res['message'] ?? '')));
		$this->assertSame(1, preg_match('/^1159[0-9]{6}$/', (string) $item->barcode), 'the product gets the next code of the numbering module, not ' . $item->barcode);
	}

	/**
	 * The standard numbering without mask requires a barcode it cannot give: the creation is refused
	 * and the message says what to do, where it was empty before (#1159).
	 *
	 * @return void
	 */
	public function testABarcodeTheNumberingCannotGiveExplainsTheRefusal()
	{
		global $langs;

		list($res) = $this->importWithBarcodeSetup(0, '');
		$this->assertLessThan(0, (int) $res['res']);
		$this->assertStringContainsString($langs->trans('ErrorEInvoicingBarcodeRequiredOnImport'), (string) $res['message']);
	}

	/**
	 * With the option, the product gets the next code of the numbering module. The word 'auto' was sent,
	 * unknown before Dolibarr 20: the core checked it against the mask and refused the product (#1159).
	 *
	 * @return void
	 */
	public function testWithTheOptionAProductCreatedAtImportGetsTheNextBarcode()
	{
		list($res, $item) = $this->importWithBarcodeSetup(1, '1159{000000}');
		$this->assertGreaterThan(0, (int) $res['res'], 'import: ' . strip_tags((string) ($res['message'] ?? '')));
		$this->assertSame(1, preg_match('/^1159[0-9]{6}$/', (string) $item->barcode), 'the product gets the next code of the numbering module, not ' . $item->barcode);
	}

	/**
	 * Import a document billing a product unknown here, with the barcode module on.
	 *
	 * @param	int		$option		Value of EINVOICING_PRODUCTS_AUTO_BARCODE
	 * @param	?string	$mask		Mask of the standard numbering module, null for no numbering
	 * @return	array{0:array<string,mixed>,1:Product}	Result of the import, product of its first line
	 */
	private function importWithBarcodeSetup($option, $mask)
	{
		global $conf, $db, $user;

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
		if (empty($user->id)) {
			$user->fetch(1);
		}

		$R = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
		$doc = new DOMDocument();
		$doc->load(__DIR__ . '/fixtures/received_documents/cii_rounding_amount.xml');
		$xp = new DOMXPath($doc);
		$xp->registerNamespace('ram', $R);
		$siren = (string) random_int(100000000, 999999999);
		$seller = $xp->query('//ram:SellerTradeParty')->item(0);
		$xp->query('ram:GlobalID', $seller)->item(0)->nodeValue = $siren . '00017';
		$xp->query('ram:SpecifiedLegalOrganization/ram:ID', $seller)->item(0)->nodeValue = $siren;
		$xp->query('ram:SpecifiedTaxRegistration/ram:ID', $seller)->item(0)->nodeValue = 'FR00' . $siren;
		$product = $xp->query('//ram:SpecifiedTradeProduct')->item(0);
		$product->insertBefore($doc->createElementNS($R, 'SellerAssignedID', 'BC-' . $siren), $product->firstChild);
		$xp->query('ram:Name', $product)->item(0)->nodeValue = 'BARCODE ' . $siren;
		$xp->query('//*[local-name()="ExchangedDocument"]/*[local-name()="ID"]')->item(0)->nodeValue = 'BC-' . $siren;

		$saved = array();
		$settings = array('EINVOICING_THIRDPARTIES_AUTO_GENERATION' => 1, 'EINVOICING_PRODUCTS_AUTO_GENERATION' => 1, 'EINVOICING_IMPORT_AS_FREE_LINES' => 0,
			'EINVOICING_PRODUCTS_AUTO_BARCODE' => $option, 'BARCODE_PRODUCT_ADDON_NUM' => ($mask !== null ? 'mod_barcode_product_standard' : ''),
			'BARCODE_STANDARD_PRODUCT_MASK' => (string) $mask, 'PRODUIT_DEFAULT_BARCODE_TYPE' => 2);
		foreach ($settings as $name => $value) {
			$saved[$name] = getDolGlobalString($name);
			$conf->global->$name = $value;
		}
		$savedModule = $conf->modules['barcode'] ?? null;
		$conf->modules['barcode'] = 'barcode';
		$savedEnabled = isset($conf->barcode) ? $conf->barcode : null;
		$conf->barcode = (object) array('enabled' => 1);

		$res = (new CIIProtocol($db))->createSupplierInvoiceFromSource($doc->saveXML(), null, 'test-barcode-' . $siren);

		foreach ($saved as $name => $value) {
			$conf->global->$name = $value;
		}
		if ($savedModule === null) {
			unset($conf->modules['barcode']);
		} else {
			$conf->modules['barcode'] = $savedModule;
		}
		$conf->barcode = $savedEnabled;

		$item = new Product($db);
		if ((int) ($res['res'] ?? 0) > 0) {
			$invoice = new FactureFournisseur($db);
			$invoice->fetch((int) $res['res']);
			$item->fetch((int) $invoice->lines[0]->fk_product);
		}
		return array($res, $item);
	}

	/**
	 * "0" is a valid vendor reference: emptiness has to be tested on the string, because empty()
	 * answers true on it and drops BT-155 from the generated line.
	 *
	 * @return void
	 */
	public function testAVendorReferenceEqualToZeroIsStillWritten()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument('1.0', 'UTF-8');

		$line = $this->baseLineData();
		$line['prodsellerid'] = '0';
		$node = $this->callBuildLineItem($protocol, $doc, $line);
		$ids = $node->getElementsByTagName('ram:SellerAssignedID');
		$this->assertSame(1, $ids->length, 'a vendor reference of "0" must be written');
		$this->assertSame('0', $ids->item(0)->nodeValue);

		$line['prodsellerid'] = '';
		$node = $this->callBuildLineItem($protocol, $doc, $this->baseLineData());
		$this->assertSame(0, $node->getElementsByTagName('ram:SellerAssignedID')->length, 'no reference, no BT-155');
	}

	/**
	 * The buyer's order line (BT-132) is the first child of the line trade agreement, before the prices
	 * the schema puts after it, and carries its LineID only. BASIC has no such element (issue #1192).
	 *
	 * @return void
	 */
	public function testTheBuyerOrderLineIsWrittenBeforeThePrices()
	{
		global $db;

		$protocol = new CIIProtocol($db);
		$doc = new DOMDocument('1.0', 'UTF-8');
		$method = new ReflectionMethod(CIIProtocol::class, 'buildLineItem');
		$method->setAccessible(true);

		$line = $this->baseLineData();
		$line['buyerorderlineid'] = '0020';
		foreach (array('EN16931', 'EXTENDED') as $profile) {
			$node = $method->invoke($protocol, $doc, $line, $profile);
			$agreement = $node->getElementsByTagName('ram:SpecifiedLineTradeAgreement')->item(0);
			$this->assertSame(array('ram:BuyerOrderReferencedDocument', 'ram:NetPriceProductTradePrice'), $this->childElementNames($agreement), $profile);
			$order = $agreement->getElementsByTagName('ram:BuyerOrderReferencedDocument')->item(0);
			$this->assertSame(array('ram:LineID'), $this->childElementNames($order), $profile . ': the LineID only');
			$this->assertSame('0020', $order->getElementsByTagName('ram:LineID')->item(0)->nodeValue, $profile);
		}

		$node = $method->invoke($protocol, $doc, $line, 'BASIC');
		$this->assertSame(0, $node->getElementsByTagName('ram:BuyerOrderReferencedDocument')->length, 'no BT-132 in BASIC');

		$node = $method->invoke($protocol, $doc, $this->baseLineData(), 'EN16931');
		$this->assertSame(0, $node->getElementsByTagName('ram:BuyerOrderReferencedDocument')->length, 'no order line, no BT-132');
	}

	/**
	 * A vendor id carrying no vendor price at all, so the fixture is the only row the lookup can see.
	 * A unique key allows a single price with an empty ref_fourn per vendor, so an existing vendor
	 * cannot be reused; product_fournisseur_price.fk_soc has no foreign key, so no third party is
	 * needed to hold the row either. No routing either: a default product left on that id by a test
	 * that did not roll back would be found by the lookup.
	 *
	 * @return int	Vendor id free of any vendor price and of any routing
	 */
	private function vendorWithoutAnyPrice()
	{
		global $db;

		$sql = "SELECT GREATEST((SELECT COALESCE(MAX(fk_soc), 0) FROM " . MAIN_DB_PREFIX . "product_fournisseur_price),";
		$sql .= " (SELECT COALESCE(MAX(fk_soc), 0) FROM " . MAIN_DB_PREFIX . "einvoicing_routing)) + 1 as freesoc";
		$resql = $db->query($sql);
		$this->assertNotFalse($resql, 'could not find a free vendor id: ' . $db->lasterror());

		return (int) $db->fetch_object($resql)->freesoc;
	}

	/**
	 * A vendor with a default product and, when asked, a default service, each pointing at a product
	 * created for the test. Returns the ids so a test can tell which default a line fell back on.
	 *
	 * @param	bool	$withProduct	Give the vendor a default product
	 * @param	bool	$withService	Give the vendor a default service
	 * @return	array{socid:int, product:int, service:int}
	 */
	private function vendorWithDefaults($withProduct, $withService)
	{
		global $conf, $db;

		// Free of any price and of any routing, so two vendors of the same test never share one
		$socid = $this->vendorWithoutAnyPrice();
		$ids = array('socid' => $socid, 'product' => 0, 'service' => 0);
		$einvoicing = new EInvoicing($db);
		foreach (array('product' => $withProduct, 'service' => $withService) as $type => $wanted) {
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "product (entity, datec, ref, label, fk_product_type, tosell, tobuy, tva_tx)";
			$sql .= " VALUES (" . ((int) $conf->entity) . ", '" . $db->idate(dol_now()) . "'";
			$sql .= ", 'EI1050-" . $db->escape(uniqid()) . "', 'Default " . $type . " of the bench vendor', " . ($type == 'service' ? 1 : 0) . ", 0, 1, 20)";
			$this->assertNotFalse($db->query($sql), 'could not create the bench ' . $type . ': ' . $db->lasterror());
			$ids[$type] = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'product');
			if ($wanted) {
				$this->assertGreaterThan(0, $einvoicing->addRouting($socid, 'idprod_' . $ids[$type], '', $type), 'could not set the default ' . $type . ': ' . $einvoicing->error);
			}
		}

		return $ids;
	}

	/**
	 * Match a line that no product answers, on a document carrying the given billing framework.
	 *
	 * @param	int		$socid		Vendor id
	 * @param	string	$framework	BT-23 of the document
	 * @param	string	$mixed		EINVOICING_DEFAULT_ROUTING_MIXED for the call
	 * @return	array<string,mixed>	Answer of findProductFromEinvoiceLine()
	 */
	private function matchUnknownLine($socid, $framework, $mixed = '')
	{
		global $conf, $db;

		$saved = $conf->global->EINVOICING_DEFAULT_ROUTING_MIXED ?? null;
		$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = $mixed;
		try {
			$protocol = new CIIProtocol($db);
			return $protocol->findProductFromEinvoiceLine(array(
				'prodsellerid' => 'NO-SUCH-REF-' . uniqid(),
				'prodname' => 'A label that matches no product at all ' . uniqid(),
				'supplierId' => $socid,
				'businessProcessId' => $framework,
			));
		} finally {
			if ($saved === null) {
				unset($conf->global->EINVOICING_DEFAULT_ROUTING_MIXED);
			} else {
				$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = $saved;
			}
		}
	}

	/**
	 * The first letter of BT-23 picks the default: B and an absent framework the product, S the service,
	 * M whatever the setup says, and nothing while it says nothing.
	 *
	 * @return void
	 */
	public function testBillingFrameworkPicksTheDefaultOfTheVendor()
	{
		global $conf;

		$saved = $conf->global->EINVOICING_DEFAULT_ROUTING_MIXED ?? null;
		try {
			$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = '';
			$this->assertSame('product', CIIProtocol::defaultRoutingTypeForFramework('B1'));
			$this->assertSame('product', CIIProtocol::defaultRoutingTypeForFramework(''));
			$this->assertSame('service', CIIProtocol::defaultRoutingTypeForFramework('S4'));
			$this->assertSame('service', CIIProtocol::defaultRoutingTypeForFramework(' s1'));
			$this->assertSame('', CIIProtocol::defaultRoutingTypeForFramework('M1'));
			$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = 'service';
			$this->assertSame('service', CIIProtocol::defaultRoutingTypeForFramework('M2'));
			$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = 'product';
			$this->assertSame('product', CIIProtocol::defaultRoutingTypeForFramework('M1'));
			$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = 'garbage';
			$this->assertSame('', CIIProtocol::defaultRoutingTypeForFramework('M1'));
		} finally {
			if ($saved === null) {
				unset($conf->global->EINVOICING_DEFAULT_ROUTING_MIXED);
			} else {
				$conf->global->EINVOICING_DEFAULT_ROUTING_MIXED = $saved;
			}
		}
	}

	/**
	 * A goods invoice (B) and one with no framework fall back on the default product, a services
	 * invoice (S) on the default service.
	 *
	 * @return void
	 */
	public function testALineFallsBackOnTheDefaultTheFrameworkNames()
	{
		$ids = $this->vendorWithDefaults(true, true);

		$found = $this->matchUnknownLine($ids['socid'], 'B1');
		$this->assertSame($ids['product'], (int) $found['res'], 'B1 must use the default product');
		$this->assertSame('defaultrouting', $found['matchtype'] ?? '');
		$this->assertSame('product', $found['routingtype'] ?? '');

		$this->assertSame($ids['product'], (int) $this->matchUnknownLine($ids['socid'], '')['res'], 'no BT-23 must use the default product');

		$found = $this->matchUnknownLine($ids['socid'], 'S1');
		$this->assertSame($ids['service'], (int) $found['res'], 'S1 must use the default service');
		$this->assertSame('service', $found['routingtype'] ?? '');
	}

	/**
	 * A vendor with a single default keeps using it whatever the framework says, as before the default
	 * service existed.
	 *
	 * @return void
	 */
	public function testAVendorWithOneDefaultKeepsUsingIt()
	{
		$onlyproduct = $this->vendorWithDefaults(true, false);
		$this->assertSame($onlyproduct['product'], (int) $this->matchUnknownLine($onlyproduct['socid'], 'S1')['res'], 'S1 must fall back on the default product when there is no default service');

		$onlyservice = $this->vendorWithDefaults(false, true);
		$this->assertSame($onlyservice['service'], (int) $this->matchUnknownLine($onlyservice['socid'], 'B1')['res'], 'B1 must fall back on the default service when there is no default product');
	}

	/**
	 * A mixed invoice (M) uses the default the setup chooses, and stops with an error the user can act
	 * on while the setup chooses none.
	 *
	 * @return void
	 */
	public function testAMixedInvoiceNeedsTheSetupToChoose()
	{
		$ids = $this->vendorWithDefaults(true, true);

		$found = $this->matchUnknownLine($ids['socid'], 'M1', '');
		$this->assertSame(-1, (int) $found['res'], 'M1 with no choice in the setup must stop');
		$this->assertSame('DEFAULT_ROUTING_MIXED_UNSET', $found['actioncode'] ?? '');
		$this->assertStringContainsString('setup_receive.php', (string) ($found['actionurl'] ?? ''));

		$this->assertSame($ids['service'], (int) $this->matchUnknownLine($ids['socid'], 'M1', 'service')['res'], 'M1 must use the default service when the setup says so');
		$this->assertSame($ids['product'], (int) $this->matchUnknownLine($ids['socid'], 'M2', 'product')['res'], 'M2 must use the default product when the setup says so');
	}

	/**
	 * A mixed invoice from a vendor with no default at all has nothing to choose between: the line is
	 * simply not found, as any other line, and no setup error is raised.
	 *
	 * @return void
	 */
	public function testAMixedInvoiceFromAVendorWithoutDefaultIsNotASetupError()
	{
		$ids = $this->vendorWithDefaults(false, false);

		$found = $this->matchUnknownLine($ids['socid'], 'M1', '');
		$this->assertSame(0, (int) $found['res']);
		$this->assertArrayNotHasKey('actioncode', $found);
	}

	/**
	 * The catch-all product of the setup (issue #1146) answers a line only once everything else failed,
	 * including the defaults of the vendor, and only while its option is on and products are not created.
	 *
	 * @return void
	 */
	public function testTheCatchallProductIsTheLastResort()
	{
		global $conf;

		// The vendor with defaults first: one without any routing leaves its id free for the next call
		$withdefault = $this->vendorWithDefaults(true, true);
		$none = $this->vendorWithDefaults(false, false);
		$catchall = $none['product'];	// a product of the fixture no routing points at

		$names = array('EINVOICING_DEFAULT_PRODUCT_CATCHALL', 'EINVOICING_DEFAULT_PRODUCT_CATCHALL_ID', 'EINVOICING_PRODUCTS_AUTO_GENERATION');
		$saved = array();
		foreach ($names as $name) {
			$saved[$name] = $conf->global->$name ?? null;
		}
		try {
			$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;
			$conf->global->EINVOICING_DEFAULT_PRODUCT_CATCHALL_ID = $catchall;
			$conf->global->EINVOICING_DEFAULT_PRODUCT_CATCHALL = 0;
			$this->assertSame(0, (int) $this->matchUnknownLine($none['socid'], 'B1')['res'], 'the product alone must not apply while the option is off');

			$conf->global->EINVOICING_DEFAULT_PRODUCT_CATCHALL = 1;
			$found = $this->matchUnknownLine($none['socid'], 'B1');
			$this->assertSame($catchall, (int) $found['res'], 'a line of a vendor without default must use the catch-all');
			$this->assertSame('defaultrouting', $found['matchtype'] ?? '');
			$this->assertSame('catchall', $found['routingtype'] ?? '');
			$this->assertSame($catchall, (int) $this->matchUnknownLine($none['socid'], 'M1', '')['res'], 'a mixed invoice of a vendor without default must use the catch-all');

			$this->assertSame($withdefault['service'], (int) $this->matchUnknownLine($withdefault['socid'], 'S1')['res'], 'the default of the vendor must keep priority');
			$this->assertSame(-1, (int) $this->matchUnknownLine($withdefault['socid'], 'M1', '')['res'], 'the catch-all must not hide the choice a mixed invoice asks for');

			$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 1;
			$this->assertSame(0, (int) $this->matchUnknownLine($none['socid'], 'B1')['res'], 'the catch-all must leave the line to the product creation');

			$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;
			$conf->global->EINVOICING_DEFAULT_PRODUCT_CATCHALL_ID = $catchall + 1000000;
			$this->assertSame(0, (int) $this->matchUnknownLine($none['socid'], 'B1')['res'], 'a deleted catch-all product must not be linked');
		} finally {
			foreach ($saved as $name => $value) {
				if ($value === null) {
					unset($conf->global->$name);
				} else {
					$conf->global->$name = $value;
				}
			}
		}
	}

	/**
	 * The bill of exchange awaiting acceptance, and the generic bank card and direct debit codes, reach a
	 * Dolibarr payment mode on import. 48 and 49 are what many senders write, rather than the credit card (54)
	 * and SEPA direct debit (59) variants the table already knew.
	 *
	 * @return void
	 */
	public function testGenericPaymentMeansCodesAreMapped()
	{
		$map = new ReflectionProperty(CIIProtocol::class, 'UNTDID4461_TO_DOLIBARR_PAIEMENT_CODE');
		$map->setAccessible(true);
		$codes = $map->getValue();

		$this->assertSame('TRA', $codes['24'] ?? null, 'bill of exchange awaiting acceptance');
		$this->assertSame('CB', $codes['48'] ?? null, 'bank card');
		$this->assertSame('PRE', $codes['49'] ?? null, 'direct debit');
	}

	/**
	 * The seller of the received fixture, as an instance receiving that document already holds it.
	 * Another test importing the same fixture may have left it: it is then reused, since a second
	 * third party with the same VAT number would make the import refuse the document.
	 *
	 * @return	int		Id of the third party
	 */
	private function createFixtureSeller()
	{
		global $db, $user;

		$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "societe WHERE tva_intra = 'FR34999888779' AND entity IN (" . getEntity('societe') . ")");
		if ($resql && $db->num_rows($resql) == 1) {
			return (int) $db->fetch_object($resql)->rowid;
		}

		$supplier = new Societe($db);
		$supplier->name = 'EINVOICING REBUILD SELLER';
		$supplier->fournisseur = 1;
		$supplier->code_fournisseur = 'auto';
		$supplier->address = '1 rue du Test';
		$supplier->zip = '75001';
		$supplier->town = 'Paris';
		$supplier->country_id = 1;
		$supplier->country_code = 'FR';
		$supplier->accountancy_code_buy = '401EINV1022';
		$supplier->idprof1 = '999888779';
		$supplier->idprof2 = '99988877900017';
		$supplier->tva_intra = 'FR34999888779';
		$id = $supplier->create($user);
		$this->assertGreaterThan(0, $id, 'the seller third party is created: ' . $supplier->error . ' ' . implode(', ', (array) $supplier->errors));
		$this->createdThirdpartyIds[] = (int) $id;

		return (int) $id;
	}

	/**
	 * A discount of the vendor, consumed by a line of the invoice the way the import consumes one.
	 *
	 * @param	FactureFournisseur	$invoice	Draft consuming it
	 * @return	int							Id of the discount
	 */
	private function consumeADiscount(FactureFournisseur $invoice)
	{
		global $db, $user;

		$discount = new DiscountAbsolute($db);
		// fk_soc up to Dolibarr 19, socid from 20 on (see CIIProtocol::createHeaderDiscounts())
		$discount->fk_soc = $invoice->socid;
		$discount->socid = $invoice->socid;
		$discount->amount_ht = 1;
		$discount->amount_tva = 0.2;
		$discount->amount_ttc = 1.2;
		$discount->total_ht = 1;
		$discount->total_tva = 0.2;
		$discount->total_ttc = 1.2;
		$discount->tva_tx = 20;
		$discount->fk_user = $user->id;
		$discount->description = 'PHPUNIT 1022';
		$discount->discount_type = 1;
		$id = $discount->create($user);
		$this->assertGreaterThan(0, $id, (string) $discount->error);
		$this->assertGreaterThan(0, $invoice->insert_discount($id), (string) $invoice->error);

		return (int) $id;
	}

	/**
	 * An EXTENDED document may announce its VAT rounded per rate while BT-109 and BT-112 add up the VAT rounded
	 * per line (BR-FREXT-CO-15): the invoice keeps the VAT per line, totals BT-109 and BT-112, and notes the two
	 * VAT totals (issue #1166). The tolerance is a cent per line, 1.01 on 101 lines: one cent more and the
	 * invoice is marked, like an EN 16931 document, which tolerates nothing.
	 *
	 * @return void
	 */
	public function testAnExtendedDocumentKeepsItsVatRoundedPerLine()
	{
		global $conf, $db;

		foreach (array('EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_PRODUCTS_AUTO_GENERATION') as $name) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		}
		$conf->global->EINVOICING_IMPORT_AS_FREE_LINES = 1;
		$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;
		$this->createFixtureSeller();

		$extended = 'urn:cen.eu:en16931:2017#conformant#urn.cpro.gouv.fr:1p0:extended-ctc-fr';
		// The document of #1166: six lines of 93.24, 18.66 of VAT per line, 18.65 per rate on a base of 93.25
		$bred = array('8.70', '0.28', '0.28', '8.70', '0.28', '75.00');
		$hundredOne = array_fill(0, 101, '10.00');
		// label => guideline, lines, BT-116, BT-110, BT-112, VAT of the invoice when it is kept (null: marked)
		$cases = array(
			'extended' => array($extended, $bred, '93.25', '18.65', '111.90', 18.66),
			'en16931' => array('urn:cen.eu:en16931:2017', $bred, '93.25', '18.65', '111.90', null),
			'extended, BT-112 beyond its VAT per line' => array($extended, $bred, '93.25', '18.65', '111.97', null),
			'extended, 101 lines, 1.01 off' => array($extended, $hundredOne, '1010.00', '200.99', '1212.00', 202.00),
			'extended, 101 lines, 1.02 off' => array($extended, $hundredOne, '1010.00', '200.98', '1212.00', null),
		);
		foreach ($cases as $label => $case) {
			list($guideline, $lines, $basis, $tax, $grandTotal, $keptVat) = $case;
			$id = $this->importBuiltDocument($guideline, $lines, $basis, $tax, $grandTotal);
			$this->assertGreaterThan(0, $id, $label);
			$invoice = new FactureFournisseur($db);
			$invoice->fetch($id);

			if ($keptVat !== null) {
				$lineTotal = array_sum(array_map('floatval', $lines));
				$this->assertNull(SupplierInvoiceHelper::totalsMismatch($id), $label . ': the invoice is not marked');
				$this->assertEqualsWithDelta($lineTotal, (float) $invoice->total_ht, 0.001, $label . ': the invoice totals BT-109');
				$this->assertEqualsWithDelta($keptVat, (float) $invoice->total_tva, 0.001, $label . ': with the VAT rounded per line');
				$this->assertEqualsWithDelta((float) $grandTotal, (float) $invoice->total_ttc, 0.001, $label . ': and BT-112');
				$this->assertCount(count($lines), $invoice->lines, $label . ': no line is added');
				$this->assertSame(array('announced' => (float) $tax, 'invoice' => $keptVat), SupplierInvoiceHelper::vatRoundedPerLine($id), $label . ': both VAT totals are noted');
			} else {
				$this->assertNotNull(SupplierInvoiceHelper::totalsMismatch($id), $label . ': the invoice is marked');
				$this->assertNull(SupplierInvoiceHelper::vatRoundedPerLine($id), $label . ': no note');
			}
		}
	}

	/**
	 * A credit note its vendor signed like an invoice (issue #1077) is recorded as sent: the fee it charges
	 * stays positive, the deposit it refunds negative, and the credit note totals BT-115, -72.80. The two
	 * core options that keep the sign of a credit note line change nothing to it.
	 *
	 * @return void
	 */
	public function testACreditNoteSignedLikeAnInvoiceIsRecordedAsSent()
	{
		global $conf, $db, $langs;

		foreach (array('EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_PRODUCTS_AUTO_GENERATION', 'FACTURE_ENABLE_NEGATIVE_LINES', 'INVOICE_KEEP_DISCOUNT_LINES_AS_IN_ORIGIN') as $name) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		}
		$conf->global->EINVOICING_IMPORT_AS_FREE_LINES = 1;
		$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;
		$this->createFixtureSeller();
		$fixture = (string) file_get_contents(__DIR__ . '/fixtures/received_documents/cii_credit_note_signed_as_invoice.xml');

		foreach (array(0, 1) as $keepSign) {
			$conf->global->FACTURE_ENABLE_NEGATIVE_LINES = $keepSign;	// deprecated
			$conf->global->INVOICE_ENABLE_NEGATIVE_LINES = $keepSign;
			$conf->global->INVOICE_KEEP_DISCOUNT_LINES_AS_IN_ORIGIN = $keepSign;
			$documentno = 'EINV1077-' . strtoupper(bin2hex(random_bytes(4)));
			$xml = str_replace('EINV1077-0001', $documentno, $fixture);

			$res = (new CIIProtocol($db))->createSupplierInvoiceFromSource($xml, null, 'test1077');
			$id = (int) ($res['res'] ?? 0);
			$this->assertGreaterThan(0, $id, 'options ' . $keepSign . ': ' . strip_tags((string) ($res['message'] ?? '')));
			$this->createdInvoiceIds[] = $id;
			$this->assertStringContainsString($langs->trans('EInvoiceImportCreditNoteKeptAsReceived', $documentno), (string) $res['message']);

			$invoice = new FactureFournisseur($db);
			$invoice->fetch($id);
			$invoice->fetch_lines();
			$this->assertSame(FactureFournisseur::TYPE_CREDIT_NOTE, (int) $invoice->type);
			$this->assertEquals(-76.00, (float) $invoice->total_ht, 'options ' . $keepSign);
			$this->assertEquals(3.20, (float) $invoice->total_tva, 'the VAT of the fee it charges');
			$this->assertEquals(-72.80, (float) $invoice->total_ttc);
			$this->assertFalse(SupplierInvoiceHelper::totalsMismatchBlocks($id), 'nothing holds its validation back');

			$byRate = array();
			foreach ($invoice->lines as $line) {
				if ((float) $line->total_ht != 0) {
					$this->assertSame($line->total_ht > 0, $line->subprice > 0, 'a line and its unit price carry the same sign');
				}
				$byRate[(string) price2num($line->tva_tx)] = ($byRate[(string) price2num($line->tva_tx)] ?? 0) + (float) $line->total_ht;
			}
			$this->assertEquals(array('20' => 16.00, '0' => -92.00), $byRate);
		}
	}

	/**
	 * A received credit note keeps the sign its vendor gave each line, and its header totals them (issue #1077):
	 * a 381 of 100 with a restocking fee of 20 is a credit of 80, signed like a credit note or like an invoice.
	 * An EXTENDED one signed like an invoice keeps its VAT rounded per line like an invoice does (#1166).
	 *
	 * @return void
	 */
	public function testAReceivedCreditNoteKeepsTheSignOfEachLine()
	{
		global $conf, $db;

		foreach (array('EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_PRODUCTS_AUTO_GENERATION') as $name) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		}
		$conf->global->EINVOICING_IMPORT_AS_FREE_LINES = 1;
		$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;
		$this->createFixtureSeller();

		$en16931 = 'urn:cen.eu:en16931:2017';
		// label => lines, BT-116, BT-110, BT-112
		$cases = array(
			'signed like a credit note' => array(array('100.00', '-20.00'), '80.00', '16.00', '96.00'),
			'signed like an invoice' => array(array('-100.00', '20.00'), '-80.00', '-16.00', '-96.00'),
		);
		foreach ($cases as $label => $case) {
			list($lines, $basis, $tax, $grandTotal) = $case;
			$id = $this->importBuiltDocument($en16931, $lines, $basis, $tax, $grandTotal, '381');
			$invoice = new FactureFournisseur($db);
			$invoice->fetch($id);

			$this->assertSame(FactureFournisseur::TYPE_CREDIT_NOTE, (int) $invoice->type, $label);
			$this->assertEqualsWithDelta(array(-100.0, 20.0), array_map(function ($line) {
				return (float) $line->total_ht;
			}, $invoice->lines), 0.001, $label . ': each line keeps its sign');
			$this->assertEqualsWithDelta(-80.0, (float) $invoice->total_ht, 0.001, $label . ': the header totals its lines');
			$this->assertEqualsWithDelta(-16.0, (float) $invoice->total_tva, 0.001, $label);
			$this->assertEqualsWithDelta(-96.0, (float) $invoice->total_ttc, 0.001, $label);
			$this->assertNull(SupplierInvoiceHelper::totalsMismatch($id), $label . ': the credit note is not marked');
		}

		$extended = 'urn:cen.eu:en16931:2017#conformant#urn.cpro.gouv.fr:1p0:extended-ctc-fr';
		$bred = array('-8.70', '-0.28', '-0.28', '-8.70', '-0.28', '-75.00');
		$id = $this->importBuiltDocument($extended, $bred, '-93.25', '-18.65', '-111.90', '381');
		$invoice = new FactureFournisseur($db);
		$invoice->fetch($id);
		$this->assertNull(SupplierInvoiceHelper::totalsMismatch($id), 'extended, signed like an invoice: not marked');
		$this->assertEqualsWithDelta(-18.66, (float) $invoice->total_tva, 0.001, 'extended: the VAT rounded per line');
		$this->assertEqualsWithDelta(-111.90, (float) $invoice->total_ttc, 0.001, 'extended: BT-112');
	}

	/**
	 * Import a document built on the rounding fixture: its line repeated at the given amounts, 20 % each.
	 *
	 * @param	string				$guideline	BT-24
	 * @param	array<int,string>	$lines		BT-131 of each line
	 * @param	string				$basis		BT-116
	 * @param	string				$tax		BT-117 and BT-110
	 * @param	string				$grandTotal	BT-112 and BT-115
	 * @param	string				$typeCode	BT-3
	 * @return	int								Id of the invoice the import built
	 */
	private function importBuiltDocument($guideline, array $lines, $basis, $tax, $grandTotal, $typeCode = '380')
	{
		global $db;

		$doc = new DOMDocument();
		$doc->load(__DIR__ . '/fixtures/received_documents/cii_rounding_amount.xml');
		$xp = new DOMXPath($doc);
		$xp->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
		$model = $xp->query('//ram:IncludedSupplyChainTradeLineItem')->item(0);
		foreach ($lines as $n => $amount) {
			$copy = $model->parentNode->insertBefore($model->cloneNode(true), $model);
			$xp->query('.//ram:LineID', $copy)->item(0)->nodeValue = (string) ($n + 1);
			// A negative line is a negative quantity: BR-27 forbids a negative net price
			$xp->query('.//ram:ChargeAmount', $copy)->item(0)->nodeValue = ltrim($amount, '-');
			$xp->query('.//ram:BilledQuantity', $copy)->item(0)->nodeValue = ((float) $amount < 0) ? '-1.0000' : '1.0000';
			$xp->query('.//ram:LineTotalAmount', $copy)->item(0)->nodeValue = $amount;
		}
		$model->parentNode->removeChild($model);
		$rounding = $xp->query('//ram:RoundingAmount')->item(0);
		$rounding->parentNode->removeChild($rounding);
		$lineTotal = number_format(array_sum(array_map('floatval', $lines)), 2, '.', '');
		$values = array(
			'//ram:GuidelineSpecifiedDocumentContextParameter/ram:ID' => $guideline,
			'//*[local-name()="ExchangedDocument"]/ram:ID' => 'EINV1166-' . strtoupper(bin2hex(random_bytes(4))),
			'//*[local-name()="ExchangedDocument"]/ram:TypeCode' => $typeCode,
			'//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:BasisAmount' => $basis,
			'//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CalculatedAmount' => $tax,
			'//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:LineTotalAmount' => $lineTotal,
			'//ram:TaxBasisTotalAmount' => $lineTotal,
			'//ram:TaxTotalAmount' => $tax,
			'//ram:GrandTotalAmount' => $grandTotal,
			'//ram:DuePayableAmount' => $grandTotal,
		);
		foreach ($values as $path => $value) {
			$xp->query($path)->item(0)->nodeValue = $value;
		}

		$res = (new CIIProtocol($db))->createSupplierInvoiceFromSource($doc->saveXML(), null, 'test1166');
		$id = (int) ($res['res'] ?? 0);
		$this->assertGreaterThan(0, $id, strip_tags((string) ($res['message'] ?? '')));
		$this->createdInvoiceIds[] = $id;

		return $id;
	}

	/**
	 * An import made again into its draft rebuilds it in place: same invoice, same reference, lines and
	 * imported files replaced rather than added. What the user added - a file, a note - stays; the
	 * discount of the previous import is deleted, any other consumed discount is freed.
	 *
	 * @return void
	 */
	public function testAnImportMadeAgainRebuildsTheDraftInPlace()
	{
		global $conf, $db, $user;

		// Whether the import creates a product for a line is another subject: the lines of the fixture
		// are imported as free ones, which every instance can do.
		foreach (array('EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_PRODUCTS_AUTO_GENERATION') as $name) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		}
		$conf->global->EINVOICING_IMPORT_AS_FREE_LINES = 1;
		$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;

		$socid = $this->createFixtureSeller();
		$xml = str_replace('EINV994-0001', 'EINV1022-' . strtoupper(bin2hex(random_bytes(4))), (string) file_get_contents(__DIR__ . '/fixtures/received_documents/cii_rounding_amount.xml'));

		$protocol = new CIIProtocol($db);
		$first = $protocol->createSupplierInvoiceFromSource($xml, null, 'test1022');
		$id = (int) ($first['res'] ?? 0);
		$this->assertGreaterThan(0, $id, 'first import: ' . strip_tags((string) ($first['message'] ?? '')));
		$this->createdInvoiceIds[] = $id;

		$invoice = new FactureFournisseur($db);
		$invoice->fetch($id);
		$this->assertSame($socid, (int) $invoice->socid);
		$ref = $invoice->ref;
		$dir = $conf->fournisseur->facture->dir_output . '/' . get_exdir($invoice->id, 2, 0, 0, $invoice, 'invoice_supplier') . dol_sanitizeFileName($ref);
		$relativedir = preg_replace('/^' . preg_quote(DOL_DATA_ROOT . '/', '/') . '/', '', $dir);
		$importedFiles = array_column(dol_dir_list($dir, 'files'), 'name');
		$this->assertNotEmpty($importedFiles, 'the import attached the document');

		// What the user adds to the draft
		dol_mkdir($dir);
		file_put_contents($dir . '/delivery_note.pdf', 'by hand');
		$this->assertGreaterThan(0, addFileIntoDatabaseIndex($dir, 'delivery_note.pdf', 'delivery_note.pdf', 'uploaded', 0, $invoice));
		$invoice->update_note('written by the user', '_private');
		$importDiscount = $this->consumeADiscount($invoice);
		$otherDiscount = $this->consumeADiscount($invoice);
		$einvoicing = new EInvoicing($db);
		$einvoicing->insertOrUpdateExtraField($id, $invoice->element, EInvoicing::EXTRAFIELD_IMPORTED_DISCOUNTS, (string) $importDiscount);

		AbstractProtocol::$rebuildSupplierInvoiceId = $id;
		$again = $protocol->createSupplierInvoiceFromSource($xml, null, 'test1022');
		AbstractProtocol::$rebuildSupplierInvoiceId = 0;

		$this->assertSame($id, (int) ($again['res'] ?? 0), 'the same invoice: ' . strip_tags((string) ($again['message'] ?? '')));
		$rebuilt = new FactureFournisseur($db);
		$rebuilt->fetch($id);
		$rebuilt->fetch_lines();
		$this->assertSame($ref, $rebuilt->ref, 'the reference is kept');
		$this->assertCount(2, $rebuilt->lines, 'the billed line and the rounding, not added to the previous ones');
		$this->assertEquals(25.47, (float) $rebuilt->total_ttc);
		$this->assertSame('written by the user', (string) $rebuilt->note_private);

		$files = array_column(dol_dir_list($dir, 'files'), 'name');
		sort($files);
		$expected = array_merge($importedFiles, array('delivery_note.pdf'));
		sort($expected);
		$this->assertSame($expected, $files, 'the file attached by hand stays, the imported ones are written again');
		$ecmfile = new EcmFiles($db);
		$this->assertGreaterThan(0, $ecmfile->fetch(0, '', $relativedir . '/delivery_note.pdf'), 'with its entry of the index');

		$discount = new DiscountAbsolute($db);
		$this->assertLessThanOrEqual(0, $discount->fetch($importDiscount), 'the discount of the previous import is gone');
		$discount = new DiscountAbsolute($db);
		$this->assertGreaterThan(0, $discount->fetch($otherDiscount), 'any other discount is kept');
		$this->assertEmpty($discount->fk_invoice_supplier_line, 'and freed');

		$this->assertSame($id, SupplierInvoiceHelper::findIdByRef($rebuilt->ref_supplier, $socid), 'and no second invoice carries the document');
	}

	/**
	 * The files saved by the reception start with the reference of the draft, as the upload form names
	 * them by default, so the validation renames them with the final reference (#1174), and the received
	 * XML is still found under its new name.
	 *
	 * @return void
	 */
	public function testReceivedFilesTakeTheReferenceOfTheInvoiceAtValidation()
	{
		global $db, $user;

		$this->importLinesAsFreeLinesWithTheDefaultUploadNaming();
		$this->createFixtureSeller();
		$xml = str_replace('EINV994-0001', 'EINV1174-' . strtoupper(bin2hex(random_bytes(4))), (string) file_get_contents(__DIR__ . '/fixtures/received_documents/cii_rounding_amount.xml'));

		$result = (new CIIProtocol($db))->createSupplierInvoiceFromSource($xml, null, 'test1174');
		$id = (int) ($result['res'] ?? 0);
		$this->assertGreaterThan(0, $id, 'import: ' . strip_tags((string) ($result['message'] ?? '')));
		$this->createdInvoiceIds[] = $id;

		$invoice = new FactureFournisseur($db);
		$invoice->fetch($id);
		$draftRef = dol_sanitizeFileName($invoice->ref);
		$draftFiles = $this->namesOfTheFilesOf($invoice);
		$this->assertNotEmpty($draftFiles, 'the import attached the document');
		foreach ($draftFiles as $name) {
			$this->assertSame(0, strpos($name, $draftRef . '-'), $name . ' starts with the reference of the draft');
		}

		$this->assertGreaterThan(0, $invoice->validate($user), (string) $invoice->error);
		$validated = new FactureFournisseur($db);
		$validated->fetch($id);
		$this->assertStringNotContainsString('PROV', $validated->ref);
		$expected = array();
		foreach ($draftFiles as $name) {
			$expected[] = $validated->ref . substr($name, strlen($draftRef));
		}
		$this->assertSame($expected, $this->namesOfTheFilesOf($validated), 'the validation renamed them with the final reference');

		$xmlFile = (new EInvoicing($db))->getSupplierEInvoiceXmlFilePath($validated);
		$this->assertSame($validated->ref . '-' . dol_sanitizeFileName($validated->ref_supplier . '_einvoice.xml'), basename($xmlFile), 'the received XML is found under its new name');
	}

	/**
	 * A document received before #1174 keeps the name it was saved under: received again, it is written
	 * over that file rather than beside it, and the received XML is still found.
	 *
	 * @return void
	 */
	public function testAFileSavedBeforeThePrefixKeepsItsName()
	{
		global $conf, $db;

		$this->importLinesAsFreeLinesWithTheDefaultUploadNaming();
		$this->createFixtureSeller();
		$xml = str_replace('EINV994-0001', 'EINV1174-' . strtoupper(bin2hex(random_bytes(4))), (string) file_get_contents(__DIR__ . '/fixtures/received_documents/cii_rounding_amount.xml'));

		$protocol = new CIIProtocol($db);
		$first = $protocol->createSupplierInvoiceFromSource($xml, null, 'test1174');
		$id = (int) ($first['res'] ?? 0);
		$this->assertGreaterThan(0, $id, 'first import: ' . strip_tags((string) ($first['message'] ?? '')));
		$this->createdInvoiceIds[] = $id;

		// The name the reception gave before #1174
		$invoice = new FactureFournisseur($db);
		$invoice->fetch($id);
		$dir = $conf->fournisseur->facture->dir_output . '/' . get_exdir($invoice->id, 2, 0, 0, $invoice, 'invoice_supplier') . dol_sanitizeFileName($invoice->ref);
		$legacyName = dol_sanitizeFileName($invoice->ref_supplier . '_einvoice.xml');
		$this->assertTrue(dol_move($dir . '/' . dol_sanitizeFileName($invoice->ref) . '-' . $legacyName, $dir . '/' . $legacyName, '0', 1), 'the XML is given its former name');

		$again = $protocol->createSupplierInvoiceFromSource($xml, null, 'test1174');
		$this->assertSame($id, (int) ($again['res'] ?? 0), 'the same invoice: ' . strip_tags((string) ($again['message'] ?? '')));
		$this->assertSame(array($legacyName), $this->namesOfTheFilesOf($invoice), 'written over the former file, not beside it');
		$this->assertSame($dir . '/' . $legacyName, (new EInvoicing($db))->getSupplierEInvoiceXmlFilePath($invoice));
	}

	/**
	 * Lines imported as free lines, which every instance can do, and the upload naming of the core left
	 * to its default.
	 *
	 * @return void
	 */
	private function importLinesAsFreeLinesWithTheDefaultUploadNaming()
	{
		global $conf;

		foreach (array('EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_PRODUCTS_AUTO_GENERATION', 'MAIN_DISABLE_SUGGEST_REF_AS_PREFIX', 'MAIN_DOC_UPLOAD_NOT_RENAME_BY_DEFAULT') as $name) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
		}
		$conf->global->EINVOICING_IMPORT_AS_FREE_LINES = 1;
		$conf->global->EINVOICING_PRODUCTS_AUTO_GENERATION = 0;
		unset($conf->global->MAIN_DISABLE_SUGGEST_REF_AS_PREFIX);
		unset($conf->global->MAIN_DOC_UPLOAD_NOT_RENAME_BY_DEFAULT);
	}

	/**
	 * Names of the files in the directory of a supplier invoice, sorted.
	 *
	 * @param	FactureFournisseur	$invoice	Supplier invoice
	 * @return	string[]						File names
	 */
	private function namesOfTheFilesOf(FactureFournisseur $invoice)
	{
		global $conf;

		$dir = $conf->fournisseur->facture->dir_output . '/' . get_exdir($invoice->id, 2, 0, 0, $invoice, 'invoice_supplier') . dol_sanitizeFileName($invoice->ref);
		$names = array_column(dol_dir_list($dir, 'files'), 'name');
		sort($names);

		return $names;
	}

	/**
	 * Import the BASIC WL fixture, which has no line, for the fixture seller.
	 *
	 * @param	int		$autoGeneration		Value of EINVOICING_PRODUCTS_AUTO_GENERATION and EINVOICING_IMPORT_AS_FREE_LINES
	 * @return	array<string,mixed>			What createSupplierInvoiceFromSource() answers
	 */
	private function importDocumentWithoutLines($autoGeneration)
	{
		global $conf, $db;

		foreach (array('EINVOICING_IMPORT_AS_FREE_LINES', 'EINVOICING_PRODUCTS_AUTO_GENERATION') as $name) {
			$this->savedConstants[$name] = isset($conf->global->$name) ? $conf->global->$name : null;
			$conf->global->$name = $autoGeneration;
		}

		$xml = str_replace('EINVWL-0001', 'EINVWL-' . strtoupper(bin2hex(random_bytes(4))), (string) file_get_contents(__DIR__ . '/fixtures/received_documents/cii_basicwl_without_lines.xml'));
		$protocol = new CIIProtocol($db);
		$result = $protocol->createSupplierInvoiceFromSource($xml, null, 'testbasicwl');
		if ((int) ($result['res'] ?? 0) > 0) {
			$this->createdInvoiceIds[] = (int) $result['res'];
		}

		return $result;
	}

	/**
	 * A document without line becomes one line per VAT rate on the default product of the vendor, the
	 * document level charge and allowance staying lines of their own, so the invoice totals what the document announces.
	 *
	 * @return void
	 */
	public function testADocumentWithoutLinesIsImportedOnTheDefaultProduct()
	{
		global $db, $user;

		$socid = $this->createFixtureSeller();
		$product = new Product($db);
		$product->ref = 'PHPUNIT-WL-' . strtoupper(bin2hex(random_bytes(4)));
		$product->label = 'Default product of the vendor';
		$product->type = Product::TYPE_SERVICE;
		$productId = $product->create($user);
		$this->assertGreaterThan(0, $productId, (string) $product->error);
		$einvoicing = new EInvoicing($db);
		$this->assertGreaterThan(0, $einvoicing->setDefaultRouting($socid, 'idprod_' . $productId, '', '', '', 'product'));

		$result = $this->importDocumentWithoutLines(0);

		$id = (int) ($result['res'] ?? 0);
		$this->assertGreaterThan(0, $id, strip_tags((string) ($result['message'] ?? '')));
		$invoice = new FactureFournisseur($db);
		$invoice->fetch($id);
		$invoice->fetch_lines();
		$byRate = array();
		foreach ($invoice->lines as $line) {
			$byRate[(string) price2num($line->tva_tx)][] = array((int) $line->fk_product, (float) $line->total_ht);
		}
		ksort($byRate);
		$this->assertEquals(array('20' => array(array($productId, 800.00), array(0, 27.23)), '5.5' => array(array(0, -10.00), array($productId, 110.00))), $byRate);
		$this->assertEquals(170.95, (float) $invoice->total_tva);
		$this->assertEquals(1098.18, (float) $invoice->total_ttc);
	}

	/**
	 * Without a default product the import stops on the actions to take, even when it may create products
	 * or free lines: a line built from the VAT breakdown names nothing a product could be made of.
	 *
	 * @return void
	 */
	public function testADocumentWithoutLinesAsksForADefaultProduct()
	{
		global $db, $langs;

		$socid = $this->createFixtureSeller();
		$einvoicing = new EInvoicing($db);
		foreach (array('product', 'service') as $type) {
			foreach ((array) $einvoicing->fetchAllRoutings($socid, $type, 0) as $routing) {
				$einvoicing->deleteRouting((int) $routing['rowid'], $socid);
			}
			$this->assertSame('0', (string) $einvoicing->fetchDefaultRouting($socid, $type));
		}

		$result = $this->importDocumentWithoutLines(1);

		$this->assertSame(-1, (int) $result['res'], strip_tags((string) ($result['message'] ?? '')));
		$this->assertSame('PRODUCT_NOT_FOUND', $result['actioncode'] ?? '');
		$this->assertArrayHasKey('setdefaultproduct', $result['allactiondata'] ?? array());
		$this->assertStringContainsString($langs->trans('EInvoiceNoLineNeedsDefaultProduct'), (string) ($result['action'] ?? ''));
	}

	/**
	 * Prepaid amounts (BT-113), billing frames (BT-23), and the deposit still to attach.
	 *
	 * @return	array<string,array{0:?float,1:string,2:float}>
	 */
	public static function prepaidAmounts(): array
	{
		return array(
			'a deposit'                     => array(120.0, 'B1', 120.0),
			'half a cent under float noise' => array(0.004999999999999, 'B1', 0.004999999999999),
			'below half a cent'             => array(0.004, 'B1', 0.0),
			'absent'                        => array(null, 'B1', 0.0),
			'negative'                      => array(-5.0, 'B1', 0.0),
			'already paid frame'            => array(120.0, 'B2', 0.0),
		);
	}

	/**
	 * Only a prepaid amount writing a positive cent, outside an already paid frame, is a deposit to attach.
	 *
	 * @dataProvider prepaidAmounts
	 *
	 * @param	?float	$prepaid	BT-113, null when absent
	 * @param	string	$frame		BT-23
	 * @param	float	$expected	Amount still to attach
	 * @return	void
	 */
	public function testOnlyAPositiveCentIsADepositToAttach($prepaid, $frame, $expected)
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'depositAnnouncedByDocument');
		$method->setAccessible(true);

		$header = array('businessProcessId' => $frame);
		if ($prepaid !== null) {
			$header['totalPrepaidAmount'] = $prepaid;
		}

		$this->assertSame($expected, $method->invokeArgs(new CIIProtocol($db), array($header)));
	}

	/**
	 * A payable that answers BR-CO-16 to the cent does not mark the invoice.
	 *
	 * @return	void
	 */
	public function testAPayableAnsweringToTheCentIsNoContradiction()
	{
		global $db;

		$method = new ReflectionMethod(CIIProtocol::class, 'flagPayableMismatch');
		$method->setAccessible(true);
		$protocol = new CIIProtocol($db);

		foreach (array(array(1.02, 0.0, 1.015), array(1.1, 2.2, 3.3)) as list($due, $prepaid, $announcedTtc)) {
			$messages = array();
			$header = array('duePayableAmount' => $due, 'totalPrepaidAmount' => $prepaid, 'documentno' => 'TEST');
			$this->assertFalse($method->invokeArgs($protocol, array(0, $header, 0.0, $announcedTtc, &$messages)), 'BT-115 ' . $due . ' + BT-113 ' . $prepaid . ' against ' . $announcedTtc);
			$this->assertCount(0, $messages);
		}
	}
}
