<?php
/* Copyright (C) 2026       Pierre Grasswill
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    test/phpunit/SelfBilledImportTest.php
 * \ingroup einvoicing
 * \brief   A received self-billed document becomes a customer invoice, or is recorded without one (issue #1080).
 */

global $conf, $user, $langs, $db, $mysoc;

$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
dol_include_once('einvoicing/class/einvoicing.class.php');
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

if (empty($user->id)) {
	$user->fetch(1);
	if (method_exists($user, 'loadRights')) {
		$user->loadRights();
	} else {
		$user->getrights();
	}
}

/**
 * The buyer writes a self-billed document on behalf of the seller: the Dolibarr that receives it is the
 * seller, and books it as a sale of its own, never as a supplier invoice (issue #1080).
 */
class SelfBilledImportTest extends CommonClassTest
{
	/** @var string	SIREN of the buyer who issues the documents */
	const BUYER_SIREN = '999777663';

	/**
	 * A self-billed invoice (BT-3 389): the milk buyer bills, under a billing mandate, the milk a dairy farm
	 * delivered in a month. The SELLER is the farm, the company of the Dolibarr that receives it; the BUYER
	 * wrote the document. SELLER_SIREN, SELLER_VAT, BUYER_SIREN, DOCNO, TYPECODE and REFDOCS are set by document().
	 * 10 000 L at 0.45 (5.5 %) less an interprofession fee of 30.00 (5.5 %): 4 470.00 + 245.85 = 4 715.85.
	 */
	const FIXTURE = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100" xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100" xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100" xmlns:qdt="urn:un:unece:uncefact:data:standard:QualifiedDataType:100">
	<rsm:ExchangedDocumentContext>
		<ram:BusinessProcessSpecifiedDocumentContextParameter><ram:ID>B1</ram:ID></ram:BusinessProcessSpecifiedDocumentContextParameter>
		<ram:GuidelineSpecifiedDocumentContextParameter><ram:ID>urn:cen.eu:en16931:2017</ram:ID></ram:GuidelineSpecifiedDocumentContextParameter>
	</rsm:ExchangedDocumentContext>
	<rsm:ExchangedDocument>
		<ram:ID>DOCNO</ram:ID>
		<ram:TypeCode>TYPECODE</ram:TypeCode>
		<ram:IssueDateTime><udt:DateTimeString format="102">20261130</udt:DateTimeString></ram:IssueDateTime>
	</rsm:ExchangedDocument>
	<rsm:SupplyChainTradeTransaction>
		<ram:IncludedSupplyChainTradeLineItem>
			<ram:AssociatedDocumentLineDocument><ram:LineID>1</ram:LineID></ram:AssociatedDocumentLineDocument>
			<ram:SpecifiedTradeProduct>
				<ram:SellerAssignedID>EINV1080-MILK</ram:SellerAssignedID>
				<ram:Name>Lait cru collecté - novembre 2026</ram:Name>
			</ram:SpecifiedTradeProduct>
			<ram:SpecifiedLineTradeAgreement>
				<ram:NetPriceProductTradePrice><ram:ChargeAmount>0.45</ram:ChargeAmount></ram:NetPriceProductTradePrice>
			</ram:SpecifiedLineTradeAgreement>
			<ram:SpecifiedLineTradeDelivery><ram:BilledQuantity unitCode="LTR">10000</ram:BilledQuantity></ram:SpecifiedLineTradeDelivery>
			<ram:SpecifiedLineTradeSettlement>
				<ram:ApplicableTradeTax><ram:TypeCode>VAT</ram:TypeCode><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>5.5</ram:RateApplicablePercent></ram:ApplicableTradeTax>
				<ram:BillingSpecifiedPeriod>
					<ram:StartDateTime><udt:DateTimeString format="102">20261101</udt:DateTimeString></ram:StartDateTime>
					<ram:EndDateTime><udt:DateTimeString format="102">20261130</udt:DateTimeString></ram:EndDateTime>
				</ram:BillingSpecifiedPeriod>
				<ram:SpecifiedTradeSettlementLineMonetarySummation><ram:LineTotalAmount>4500.00</ram:LineTotalAmount></ram:SpecifiedTradeSettlementLineMonetarySummation>
			</ram:SpecifiedLineTradeSettlement>
		</ram:IncludedSupplyChainTradeLineItem>
		<ram:ApplicableHeaderTradeAgreement>
			<ram:SellerTradeParty>
				<ram:Name>GAEC DU TEST</ram:Name>
				<ram:SpecifiedLegalOrganization><ram:ID schemeID="0002">SELLER_SIREN</ram:ID></ram:SpecifiedLegalOrganization>
				<ram:PostalTradeAddress><ram:PostcodeCode>79000</ram:PostcodeCode><ram:CityName>Niort</ram:CityName><ram:CountryID>FR</ram:CountryID></ram:PostalTradeAddress>
				<ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">SELLER_VAT</ram:ID></ram:SpecifiedTaxRegistration>
			</ram:SellerTradeParty>
			<ram:BuyerTradeParty>
				<ram:Name>LAITERIE EINV1080</ram:Name>
				<ram:SpecifiedLegalOrganization><ram:ID schemeID="0002">BUYER_SIREN</ram:ID></ram:SpecifiedLegalOrganization>
				<ram:PostalTradeAddress><ram:PostcodeCode>86000</ram:PostcodeCode><ram:CityName>Poitiers</ram:CityName><ram:CountryID>FR</ram:CountryID></ram:PostalTradeAddress>
			</ram:BuyerTradeParty>
		</ram:ApplicableHeaderTradeAgreement>
		<ram:ApplicableHeaderTradeDelivery/>
		<ram:ApplicableHeaderTradeSettlement>
			<ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>
			<ram:ApplicableTradeTax>
				<ram:CalculatedAmount>245.85</ram:CalculatedAmount><ram:TypeCode>VAT</ram:TypeCode><ram:BasisAmount>4470.00</ram:BasisAmount><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>5.5</ram:RateApplicablePercent>
			</ram:ApplicableTradeTax>
			<ram:SpecifiedTradeAllowanceCharge>
				<ram:ChargeIndicator><udt:Indicator>false</udt:Indicator></ram:ChargeIndicator>
				<ram:ActualAmount>30.00</ram:ActualAmount>
				<ram:Reason>Cotisation interprofessionnelle</ram:Reason>
				<ram:CategoryTradeTax><ram:TypeCode>VAT</ram:TypeCode><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>5.5</ram:RateApplicablePercent></ram:CategoryTradeTax>
			</ram:SpecifiedTradeAllowanceCharge>
			<ram:SpecifiedTradePaymentTerms><ram:DueDateDateTime><udt:DateTimeString format="102">20261215</udt:DateTimeString></ram:DueDateDateTime></ram:SpecifiedTradePaymentTerms>
			<ram:SpecifiedTradeSettlementHeaderMonetarySummation>
				<ram:LineTotalAmount>4500.00</ram:LineTotalAmount>
				<ram:AllowanceTotalAmount>30.00</ram:AllowanceTotalAmount>
				<ram:TaxBasisTotalAmount>4470.00</ram:TaxBasisTotalAmount>
				<ram:TaxTotalAmount currencyID="EUR">245.85</ram:TaxTotalAmount>
				<ram:GrandTotalAmount>4715.85</ram:GrandTotalAmount>
				<ram:DuePayableAmount>4715.85</ram:DuePayableAmount>
			</ram:SpecifiedTradeSettlementHeaderMonetarySummation>
			<!--REFDOCS-->
		</ram:ApplicableHeaderTradeSettlement>
	</rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;

	/** @var int[] Customer invoices created by a test */
	private $createdInvoiceIds = array();

	/** @var int[] Third parties and products created by a test */
	private $createdThirdpartyIds = array();

	/** @var int[] Products created by a test */
	private $createdProductIds = array();

	/** @var array<string,mixed> Constants a test changed (null: was not set) */
	private $savedConstants = array();

	/** @var array<string,string> Identifiers of this company a test changed */
	private $savedMysoc = array();

	/**
	 * This company carries a SIREN and a VAT number, and the access point is set, as on a real instance.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		global $conf, $mysoc;

		parent::setUp();

		$this->savedConstants['EINVOICING_PDP'] = isset($conf->global->EINVOICING_PDP) ? $conf->global->EINVOICING_PDP : null;
		$conf->global->EINVOICING_PDP = 'SUPERPDP';

		$this->savedMysoc = array('idprof1' => (string) $mysoc->idprof1, 'tva_intra' => (string) $mysoc->tva_intra);
		if (empty($mysoc->idprof1)) {
			$mysoc->idprof1 = '999666554';
		}
		if (empty($mysoc->tva_intra)) {
			$mysoc->tva_intra = 'FR00' . substr((string) $mysoc->idprof1, 0, 9);
		}
	}

	/**
	 * Put it back.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf, $db, $user, $mysoc;

		foreach ($this->savedConstants as $name => $value) {
			if ($value === null) {
				unset($conf->global->$name);
			} else {
				$conf->global->$name = $value;
			}
		}
		$this->savedConstants = array();
		foreach ($this->savedMysoc as $field => $value) {
			$mysoc->$field = $value;
		}

		foreach (array_reverse($this->createdInvoiceIds) as $id) {
			$invoice = new Facture($db);
			if ($invoice->fetch($id) > 0) {
				$invoice->delete($user);
			}
		}
		$this->createdInvoiceIds = array();
		foreach ($this->createdProductIds as $id) {
			$product = new Product($db);
			if ($product->fetch($id) > 0) {
				$product->delete($user);
			}
		}
		$this->createdProductIds = array();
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
	 * The buyer, known as a customer by its SIREN.
	 *
	 * @return int
	 */
	private function createBuyer()
	{
		global $db, $user;

		$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "societe WHERE siren = '" . self::BUYER_SIREN . "' AND entity IN (" . getEntity('societe') . ")");
		if ($resql && ($obj = $db->fetch_object($resql))) {
			return (int) $obj->rowid;
		}

		$buyer = new Societe($db);
		$buyer->name = 'LAITERIE EINV1080';
		$buyer->client = 1;
		$buyer->code_client = 'auto';
		$buyer->country_id = 1;
		$buyer->country_code = 'FR';
		$buyer->idprof1 = self::BUYER_SIREN;
		$id = $buyer->create($user);
		$this->assertGreaterThan(0, $id, 'the buyer is created: ' . $buyer->error . ' ' . implode(', ', (array) $buyer->errors));
		$this->createdThirdpartyIds[] = (int) $id;

		return (int) $id;
	}

	/**
	 * The fixture, for this company, as the given document.
	 *
	 * @param	string		$docno		BT-1
	 * @param	string		$type		BT-3
	 * @param	string		$refDoc		BT-25, '' for none
	 * @param	string		$sellerSiren	SIREN of the seller, '' for the one of this company
	 * @return	string
	 */
	private function document($docno, $type, $refDoc = '', $sellerSiren = '')
	{
		global $mysoc;

		$xml = self::FIXTURE;
		$refDocs = $refDoc === '' ? '' : '<ram:InvoiceReferencedDocument><ram:IssuerAssignedID>' . $refDoc . '</ram:IssuerAssignedID></ram:InvoiceReferencedDocument>';

		return strtr($xml, array(
			'SELLER_SIREN' => $sellerSiren !== '' ? $sellerSiren : substr((string) $mysoc->idprof1, 0, 9),
			'SELLER_VAT' => $sellerSiren !== '' ? 'FR00' . $sellerSiren : (string) $mysoc->tva_intra,
			'BUYER_SIREN' => self::BUYER_SIREN,
			'DOCNO' => $docno,
			'TYPECODE' => $type,
			'<!--REFDOCS-->' => $refDocs,
		));
	}

	/**
	 * Import a document the way the synchronization does.
	 *
	 * @param	string		$xml		Document
	 * @return	array<string,mixed>
	 */
	private function import($xml)
	{
		global $db;

		$res = (new CIIProtocol($db))->createSupplierInvoiceFromSource($xml, null, 'test1080-' . bin2hex(random_bytes(4)));
		if (($res['element'] ?? '') === 'facture' && (int) $res['res'] > 0 && !in_array((int) $res['res'], $this->createdInvoiceIds, true)) {
			$this->createdInvoiceIds[] = (int) $res['res'];
		}

		return $res;
	}

	/**
	 * A self-billed invoice (389) is a draft customer invoice of the buyer, carrying the buyer's number,
	 * the document's totals, a line on our product, and an e-invoice that is never to be sent. Read
	 * again, it is found, not imported twice. No supplier invoice is created.
	 *
	 * @return void
	 */
	public function testASelfBilledInvoiceBecomesACustomerInvoiceNotToSend()
	{
		global $db, $user;

		$socId = $this->createBuyer();
		$product = new Product($db);
		$product->ref = 'EINV1080-MILK';
		$product->label = 'Lait cru';
		$product->type = Product::TYPE_PRODUCT;
		$productId = $product->create($user);
		$this->assertGreaterThan(0, $productId, (string) $product->error);
		$this->createdProductIds[] = (int) $productId;

		$suppliersBefore = (int) $db->fetch_object($db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "facture_fourn"))->nb;
		$docno = 'AF1080-' . strtoupper(bin2hex(random_bytes(4)));
		$res = $this->import($this->document($docno, '389'));

		$this->assertSame('facture', $res['element'] ?? '', strip_tags((string) ($res['message'] ?? '')));
		$this->assertGreaterThan(0, (int) $res['res']);
		$this->assertSame(1, (int) $res['created']);

		$invoice = new Facture($db);
		$invoice->fetch((int) $res['res']);
		$invoice->fetch_lines();
		$this->assertSame($socId, (int) $invoice->socid, 'the customer is the buyer who issued it');
		$this->assertSame(Facture::TYPE_STANDARD, (int) $invoice->type);
		$this->assertSame(Facture::STATUS_DRAFT, (int) $invoice->status, 'left to the user to accept');
		$this->assertSame($docno, $invoice->ref_customer, 'BT-1 is the customer reference');
		$this->assertEqualsWithDelta(4470.00, (float) $invoice->total_ht, 0.001);
		$this->assertEqualsWithDelta(245.85, (float) $invoice->total_tva, 0.001);
		$this->assertEqualsWithDelta(4715.85, (float) $invoice->total_ttc, 0.001, 'BT-112');
		$this->assertCount(2, $invoice->lines, 'the milk and the fee');
		$this->assertSame((int) $productId, (int) $invoice->lines[0]->fk_product, 'BT-155 is our product');
		$this->assertSame('2026-12-15', dol_print_date($invoice->date_lim_reglement, '%Y-%m-%d'));

		$einvoicing = new EInvoicing($db);
		$status = $einvoicing->fetchLastknownInvoiceStatus((int) $invoice->id, (string) $invoice->ref);
		$this->assertSame(EInvoicing::STATUS_SELF_BILLED, (int) ($status['storedcode'] ?? $status['code']), 'never sent: the buyer already issued it');

		$again = $this->import($this->document($docno, '389'));
		$this->assertSame((int) $invoice->id, (int) $again['res'], 'read again, it is found');
		$this->assertSame(0, (int) $again['created']);

		$suppliersAfter = (int) $db->fetch_object($db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "facture_fourn"))->nb;
		$this->assertSame($suppliersBefore, $suppliersAfter, 'no supplier invoice');
	}

	/**
	 * A self-billed credit note (261) is a customer credit note of the invoice it names in BT-25, at the
	 * amount of the document; a self-billed prepayment invoice (500) is a deposit.
	 *
	 * @return void
	 */
	public function testASelfBilledCreditNoteCreditsTheInvoiceItNames()
	{
		global $db;

		$this->createBuyer();
		$docno = 'AF1080-' . strtoupper(bin2hex(random_bytes(4)));
		$invoiceRes = $this->import($this->document($docno, '389'));
		$this->assertGreaterThan(0, (int) $invoiceRes['res']);

		$res = $this->import($this->document($docno . '-AV', '261', $docno));
		$this->assertSame('facture', $res['element'] ?? '', strip_tags((string) ($res['message'] ?? '')));
		$creditNote = new Facture($db);
		$creditNote->fetch((int) $res['res']);
		$this->assertSame(Facture::TYPE_CREDIT_NOTE, (int) $creditNote->type);
		$this->assertSame((int) $invoiceRes['res'], (int) $creditNote->fk_facture_source, 'BT-25 is the invoice it credits');
		$this->assertEqualsWithDelta(-4715.85, (float) $creditNote->total_ttc, 0.001);

		$deposit = $this->import($this->document($docno . '-AC', '500'));
		$depositInvoice = new Facture($db);
		$depositInvoice->fetch((int) $deposit['res']);
		$this->assertSame(Facture::TYPE_DEPOSIT, (int) $depositInvoice->type);
	}

	/**
	 * What cannot be imported is recorded without an invoice, with the reason, and without stopping the
	 * synchronization: a buyer that is no customer, a seller that is not this company, a corrective
	 * document whose invoice is not here, a buyer two thirdparties claim.
	 *
	 * @return void
	 */
	public function testWhatCannotBeImportedIsRecordedWithItsReason()
	{
		global $db, $user;

		$docno = 'AF1080-' . strtoupper(bin2hex(random_bytes(4)));
		$unknown = '8' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);	// a SIREN no thirdparty carries
		$noBuyer = $this->import(str_replace(self::BUYER_SIREN, $unknown, $this->document($docno, '389')));
		$this->assertSame(0, (int) $noBuyer['res']);
		$this->assertSame(1, (int) $noBuyer['notimported']);
		$this->assertStringContainsString($unknown, (string) $noBuyer['message'], 'the buyer to create is named');

		$this->createBuyer();
		$notUs = $this->import($this->document($docno, '389', '', '999555440'));
		$this->assertSame(1, (int) ($notUs['notimported'] ?? 0), 'the seller of the document is another company');
		$this->assertStringContainsString('999555440', (string) $notUs['message']);

		$corrective = $this->import($this->document($docno . '-R', '471', 'AF1080-UNKNOWN'));
		$this->assertSame(1, (int) ($corrective['notimported'] ?? 0));
		$this->assertStringContainsString('AF1080-UNKNOWN', (string) $corrective['message']);

		// Two thirdparties carry the SIREN of the buyer: which one is the customer is not guessed
		$twin = new Societe($db);
		$twin->name = 'LAITERIE EINV1080 BIS';
		$twin->client = 1;
		$twin->code_client = 'auto';
		$twin->country_id = 1;
		$twin->idprof1 = self::BUYER_SIREN;
		$twinId = $twin->create($user);
		$this->assertGreaterThan(0, $twinId, (string) $twin->error);
		$this->createdThirdpartyIds[] = (int) $twinId;
		$twice = $this->import($this->document($docno . '-T', '389'));
		$this->assertSame(1, (int) ($twice['notimported'] ?? 0), 'two customers carry the SIREN');
		$this->assertStringContainsString(self::BUYER_SIREN, (string) $twice['message']);

		$found = $db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "facture WHERE ref_client LIKE '" . $db->escape($docno) . "%'");
		$this->assertSame(0, (int) $db->fetch_object($found)->nb, 'no invoice for any of them');
	}
}
