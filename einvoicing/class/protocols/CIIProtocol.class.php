<?php
/* Copyright (C) 2026       Laurent Destailleur         <eldy@users.sourceforge.net>
 * Copyright (C) 2026       Mohamed DAOUD               <mdaoud@dolicloud.com>
 * Copyright (C) 2026		MDW							<mdeweerd@users.noreply.github.com>
 * Copyright (C) 2026		Jose Martinez				<jose.martinez@pichinov.com>
 *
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
 * \file    einvoicing/class/protocols/CIIProtocol.class.php
 * \ingroup einvoicing
 * \brief   CII Protocol integration class
 */

require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT . '/expedition/class/expedition.class.php';
require_once DOL_DOCUMENT_ROOT . '/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/translate.class.php';
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';

// dolChmod() only exists from Dolibarr 18, and both writers call it on the XML they just produced.
if ((float) DOL_VERSION < 18) {
	dol_include_once('/einvoicing/compat/files.lib.php');
}

dol_include_once('einvoicing/class/protocols/AbstractProtocol.class.php');
dol_include_once('einvoicing/class/protocols/CommonProtocol.class.php');
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/utils/EmbeddedXmlReader.class.php');
dol_include_once('einvoicing/class/utils/ReceivedXmlLoader.class.php');
dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
dol_include_once('einvoicing/lib/einvoicing.lib.php');


/**
 * CII Protocol Class
 *
 * This class handles the CII protocol implementation for generating
 * and managing electronic invoices according to the CII standard.
 */
class CIIProtocol extends AbstractProtocol
{
	use CommonProtocol;

	/** @const string Invoice file extension (without the dot, example 'xml') */
	const INVOICE_FILE_EXTENSION = 'xml';

	/** @const string Description of the files an import attaches: the ECM index tells them apart by it below Dolibarr 21 */
	const IMPORTED_FILE_DESCRIPTION = 'File imported by the einvoicing module';

	/** @const string Generated invoice file name */
	const GENERATED_INVOICE_XML_FILE_NAME = 'einvoice.xml';

	/** @const string Default profile used to generate XML, overridable with EINVOICING_XML_PROFILE */
	const BUILD_XML_PROFILE = 'EN16931';

	/**
	 * Mime codes an attached document (BT-125-1) may declare, and the extension each one is stored under.
	 * This list is the one EN 16931 allows, and it is also the allowlist: a mime code absent here is not
	 * extracted, so a received document cannot have this module write an executable extension on disk.
	 *
	 * @const array<string,string>
	 */
	const ATTACHMENT_MIME_EXTENSIONS = array(
		'application/pdf' => 'pdf',
		'image/png' => 'png',
		'image/jpeg' => 'jpg',
		'text/csv' => 'csv',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
		'application/vnd.oasis.opendocument.spreadsheet' => 'ods'
	);

	/** @var string[] Profiles buildXML() knows how to emit, and accepted values of EINVOICING_XML_PROFILE */
	const SUPPORTED_XML_PROFILES = ['MINIMUM', 'BASICWL', 'BASIC', 'EN16931', 'EXTENDED', 'EXTENDEDFR'];

	/**
	 * Maximum number of decimals allowed for the unit prices: Item net price (BT-146),
	 * Item price discount (BT-147) and Item gross price (BT-148).
	 *
	 * EN 16931 sets no limit, but rule BR-FR-DEC-03 of the CTC-FR Schematron rejects, as fatal, more than 6
	 * decimals. This is not the 2 decimals limit of the amounts (BR-DEC-* / BR-FR-DEC-01): a price is not an amount.
	 *
	 * @const int
	 */
	const MAX_DECIMALS_UNIT_PRICE = 6;

	/**
	 * Maximum number of decimals allowed for the quantities: Invoiced quantity (BT-129) and
	 * Item price base quantity (BT-149), per rule BR-FR-DEC-02 of the CTC-FR Schematron ("fatal").
	 *
	 * @const int
	 */
	const MAX_DECIMALS_QUANTITY = 4;

	/**
	 * What a preceding invoice (BG-3) missing from Dolibarr is known to be: see classifyReferencedInvoice().
	 */
	const REFERENCE_DOWN_PAYMENT = 'downpayment';
	const REFERENCE_UNKNOWN = 'unknown';

	/**
	 * Invoice type codes (BT-3) of the French list (BR-FR-04) that are a down payment.
	 */
	const DOWN_PAYMENT_TYPE_CODES = array('386', '500');

	/**
	 * @var array<string,string>
	 */
	protected $invoiceTemplate;
	/**
	 * @var array<string,null|false|int|string|array>
	 */
	protected $lineTemplate;
	/**
	 * Number of transactions opened by doCreateSupplierInvoiceFromSource() and not closed by it yet.
	 * Drained (committed or rolled back) by createSupplierInvoiceFromSource(), the public wrapper.
	 *
	 * We count what we open instead of reading $db->transaction_opened: that property belongs to the
	 * database handler and is not readable when $db is a wrapper around it (it then stays null, and
	 * the transaction was silently left open - see issue #524).
	 *
	 * @var int
	 */
	protected $openedTransactions = 0;
	/**
	 * Return the number of decimals to use for a unit price (BT-146, BT-147, BT-148).
	 *
	 * Follows the Dolibarr unit price accuracy, so a price is transmitted as accurately as it is
	 * stored, but never above what the norm accepts (see self::MAX_DECIMALS_UNIT_PRICE): an
	 * instance configured with a higher accuracy would otherwise produce invoices rejected by the
	 * Access Point. Never goes below 2, which is the accuracy of an amount.
	 *
	 * @return	int							Number of decimals
	 */
	protected static function getUnitPriceDecimals()
	{
		$decimals = getDolGlobalInt('MAIN_MAX_DECIMALS_UNIT', 5);

		return max(2, min($decimals, self::MAX_DECIMALS_UNIT_PRICE));
	}

	/**
	 * Initialize available protocols.
	 *
	 * @param	DoliDB		$db		DB handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->invoiceTemplate = [

			// ── Document ────────────────────────────────────────────────────────
			'documentno' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID',
			'documenttypecode' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:TypeCode',
			'documentdate' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString',
			'invoiceCurrency' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:InvoiceCurrencyCode',
			'taxCurrency' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:TaxCurrencyCode',
			'documentname' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:Name',
			'documentlanguage' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:LanguageID',
			'effectiveSpecifiedPeriod' => 'NA',

			'documentDeliveryDate' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString',

			'invoicingPeriodStart' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:BillingSpecifiedPeriod/ram:StartDateTime/udt:DateTimeString',
			'invoicingPeriodEnd' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:BillingSpecifiedPeriod/ram:EndDateTime/udt:DateTimeString',

			'businessProcessId' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocumentContext/ram:BusinessProcessSpecifiedDocumentContextParameter/ram:ID',
			'guidelineId' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocumentContext/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID',
			'isTestDocument' => 'NA',

			// ── Notes ────────────────────────────────────────────────────────────
			'documentNotePublic' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IncludedNote[1]/ram:Content',
			// Notes by SubjectCode
			'documentNotePMT' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IncludedNote[ram:SubjectCode="PMT"]/ram:Content',
			'documentNotePMD' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IncludedNote[ram:SubjectCode="PMD"]/ram:Content',
			'documentNoteAAB' => '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IncludedNote[ram:SubjectCode="AAB"]/ram:Content',
			// All notes (multi-value: returns array of ['content'=>…,'subjectCode'=>…])
			'documentNotes' => '__MULTI__/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IncludedNote',

			// ── Seller ───────────────────────────────────────────────────────────
			'sellername' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:Name',
			'sellerids' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:ID',

			'sellerlineone' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:LineOne',
			'sellerlinetwo' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:LineTwo',
			'sellerlinethree' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:LineThree',
			'sellerpostcode' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:PostcodeCode',
			'sellercity' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:CityName',
			'sellercountry' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:CountryID',
			'sellersubdivision' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:PostalTradeAddress/ram:CountrySubDivisionName',

			'sellercontactpersonname' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:DefinedTradeContact/ram:PersonName',
			'sellercontactdepartmentname' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:DefinedTradeContact/ram:DepartmentName',
			'sellercontactphoneno' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber',
			'sellercontactemailaddr' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID',

			'sellerCommunicationUriScheme' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:URIUniversalCommunication/ram:URIID/@schemeID',
			'sellerCommunicationUri' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:URIUniversalCommunication/ram:URIID',
			// ─────────────────────────────────────────────────────────────────────

			// Returns array ['schemeID' => id, 'value' => globalId]
			'sellerGlobalIds' => '__ATTRPAIRS__/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:GlobalID',
			// Returns array ['type' => VA/FC/..., 'value' => id]
			'sellerTaxRegistations' => '__ATTRPAIRS__/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID',
			'sellervatnumber' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:SpecifiedTaxRegistration[ram:ID/@schemeID="VA"]/ram:ID',

			'sellerLegalOrgId' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:SpecifiedLegalOrganization/ram:ID',
			'sellerLegalOrgScheme' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:SpecifiedLegalOrganization/ram:ID/@schemeID',
			'sellerTradingName' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:SpecifiedLegalOrganization/ram:TradingBusinessName',

			// ── Buyer ────────────────────────────────────────────────────────────
			'buyername' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:Name',
			'buyerids' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:ID',

			'buyerlineone' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:LineOne',
			'buyerlinetwo' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:LineTwo',
			'buyerlinethree' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:LineThree',
			'buyerpostcode' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:PostcodeCode',
			'buyercity' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:CityName',
			'buyercountry' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:CountryID',
			'buyersubdivision' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:PostalTradeAddress/ram:CountrySubDivisionName',

			'buyervatnumber' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:SpecifiedTaxRegistration[ram:ID/@schemeID="VA"]/ram:ID',
			'buyerGlobalIds' => '__ATTRPAIRS__/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:GlobalID',

			'buyerLegalOrgId' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:SpecifiedLegalOrganization/ram:ID',
			'buyerLegalOrgScheme' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:SpecifiedLegalOrganization/ram:ID/@schemeID',
			'buyerTradingName' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:SpecifiedLegalOrganization/ram:TradingBusinessName',

			'buyerReference' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerReference',

			'buyercontactpersonname' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:DefinedTradeContact/ram:PersonName',
			'buyercontactemailaddr' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID',
			'buyercontactphoneno' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber',

			// ── Totals ───────────────────────────────────────────────────────────
			'grandTotalAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount',
			'duePayableAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:DuePayableAmount',
			'lineTotalAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:LineTotalAmount',
			'chargeTotalAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:ChargeTotalAmount',
			'allowanceTotalAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:AllowanceTotalAmount',
			'taxBasisTotalAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxBasisTotalAmount',
			'taxTotalAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TaxTotalAmount',
			'roundingAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:RoundingAmount',
			'totalPrepaidAmount' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:TotalPrepaidAmount',

			// ── Payment ──────────────────────────────────────────────────────────
			'paymentMeansCode' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode',
			'paymentMeansText' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans/ram:Information',
			'iban' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:IBANID',
			'bic' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID',
			'accountName' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:AccountName',

			'paymentDueDate' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString',
			'paymentTermsText' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradePaymentTerms/ram:Description',

			// ── Header-level allowances & charges ────────────────────────────────
			'headerAllowancesCharges' => '__MULTI__/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge',

			// ── Referenced documents ──────────────────────────────────────────────
			'invoiceRefDocs' => '__MULTI__/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:InvoiceReferencedDocument',
			'orderReference' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerOrderReferencedDocument/ram:IssuerAssignedID',
			'contractReference' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:ContractReferencedDocument/ram:IssuerAssignedID',
			'despatchAdviceRef' => '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeDelivery/ram:DespatchAdviceReferencedDocument/ram:IssuerAssignedID',

			// ── Tax breakdown (multi-value) ────────────────────────────────────────
			'taxBreakdown' => '__MULTI__/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax',
		];

		$this->lineTemplate = [

			'lineid' => './ram:AssociatedDocumentLineDocument/ram:LineID',
			// BT-X-7 / BT-X-8, the EXTENDED status of the line. Absent from the EN 16931 profile, where
			// every line is a regular one; on EXTENDED CTC-FR the reason code tells a real invoice line
			// (DETAIL) from a line that only carries text or a subtotal, and the French rules treat the
			// two differently - see isDetailLine().
			'linestatuscode' => './ram:AssociatedDocumentLineDocument/ram:LineStatusCode',
			'linestatusreasoncode' => './ram:AssociatedDocumentLineDocument/ram:LineStatusReasonCode',
			'lineNote' => './ram:AssociatedDocumentLineDocument/ram:IncludedNote/ram:Content',

			'prodname' => './ram:SpecifiedTradeProduct/ram:Name',
			'proddesc' => './ram:SpecifiedTradeProduct/ram:Description',
			'prodsellerid' => './ram:SpecifiedTradeProduct/ram:SellerAssignedID',
			'prodbuyerid' => './ram:SpecifiedTradeProduct/ram:BuyerAssignedID',
			'prodglobalidtype' => './ram:SpecifiedTradeProduct/ram:GlobalID/@schemeID',
			'prodglobalid' => './ram:SpecifiedTradeProduct/ram:GlobalID',
			'prodmultilangs' => [],
			'prodClassificationCode' => './ram:SpecifiedTradeProduct/ram:DesignatedProductClassification/ram:ClassCode',
			'prodClassificationScheme' => './ram:SpecifiedTradeProduct/ram:DesignatedProductClassification/ram:ClassCode/@listID',
			'prodOriginCountry' => './ram:SpecifiedTradeProduct/ram:OriginTradeCountry/ram:ID',

			'grosspriceamount' => './ram:SpecifiedLineTradeAgreement/ram:GrossPriceProductTradePrice/ram:ChargeAmount',
			'grosspricebasisquantity' => './ram:SpecifiedLineTradeAgreement/ram:GrossPriceProductTradePrice/ram:BasisQuantity',
			'grosspricebasisquantityunitcode' => './ram:SpecifiedLineTradeAgreement/ram:GrossPriceProductTradePrice/ram:BasisQuantity/@unitCode',

			'netpriceamount' => './ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:ChargeAmount',
			'netpricebasisquantity' => './ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:BasisQuantity',
			'netpricebasisquantityunitcode' => './ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:BasisQuantity/@unitCode',

			'billedquantity' => './ram:SpecifiedLineTradeDelivery/ram:BilledQuantity',
			'billedquantityunitcode' => './ram:SpecifiedLineTradeDelivery/ram:BilledQuantity/@unitCode',
			'chargeFreeQuantity' => './ram:SpecifiedLineTradeDelivery/ram:ChargeFreeQuantity',
			'chargeFreeQuantityunitcode' => './ram:SpecifiedLineTradeDelivery/ram:ChargeFreeQuantity/@unitCode',
			'packageQuantity' => './ram:SpecifiedLineTradeDelivery/ram:PackageQuantity',
			'packageQuantityunitcode' => './ram:SpecifiedLineTradeDelivery/ram:PackageQuantity/@unitCode',

			'lineTotalAmount' => './ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount',
			'totalAllowanceChargeAmount' => './ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:TotalAllowanceChargeAmount',

			'categoryCode' => './ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode',
			'typeCode' => './ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:TypeCode',
			'rateApplicablePercent' => './ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent',
			'calculatedAmount' => './ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:CalculatedAmount',

			'ExemptionReason' => './ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:ExemptionReason',
			'ExemptionReasonCode' => './ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:ExemptionReasonCode',

			// ── line-level allowances & charges ────────────────────────────────
			'lineAllowances' => '__MULTI__./ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeAllowanceCharge',
			'lineGrossPriceAllowances' => '__MULTI__./ram:SpecifiedLineTradeAgreement/ram:GrossPriceProductTradePrice/ram:AppliedTradeAllowanceCharge',
			'lineremisepercent' => 'NA',

			'linePeriodStart' => './ram:SpecifiedLineTradeSettlement/ram:BillingSpecifiedPeriod/ram:StartDateTime/udt:DateTimeString',
			'linePeriodEnd' => './ram:SpecifiedLineTradeSettlement/ram:BillingSpecifiedPeriod/ram:EndDateTime/udt:DateTimeString',

			'additionalRefDocs' => '__MULTI__./ram:SpecifiedLineTradeSettlement/ram:AdditionalReferencedDocument|./ram:SpecifiedLineTradeSettlement/ram:InvoiceReferencedDocument',

			'isDepositLine' => false,
			'depositInvoiceRef' => 'NA',
			'depositInvoiceDate' => 'NA',

			'parentDocumentNo' => null,
			'is_deposit' => 0,
			'fk_remise' => null,
		];
	}


	/**
	 * Generate the XML content for a given invoice according to the CII standard.
	 * This also make a lot of check
	 *
	 * This method converts the provided invoice data into a structured XML file
	 * compliant with the CII specification.
	 *
	 * @param 	CommonInvoice	$invoice 		Invoice object containing all necessary data.
	 * @param	?Translate		$outputlangs	Output language
	 * @return 	string 							XML representation of the invoice.
	 * @throws	Exception						If a beforeEinvoiceXmlBuild hook fails
	 */
	public function generateXML($invoice, $outputlangs = null)
	{
		global $conf, $user, $langs, $mysoc, $db;	// Used by the include


		// Call page to generate the invoice variables ($invoiceData, ...)
		require dol_buildpath('einvoicing/lib/buildinvoicelines.inc.php');
		/**
		 * From include:
		 * @var Facture 			$object			The `$invoice` object used in entry on inc file, but completed.
		 * @var array{
		 *   documentno: string,
		 *   documenttypecode: null|string,
		 *   documentdate: DateTimeInterface,
		 *   invoiceCurrency: string|list<string>,
		 *   taxCurrency: null,
		 *   documentname: null,
		 *   documentlanguage: string,
		 *   effectiveSpecifiedPeriod: 'NA',
		 *   documentDeliveryDate: DateTimeInterface,
		 *   invoicingPeriodStart: ?DateTimeInterface,
		 *   invoicingPeriodEnd: ?DateTimeInterface,
		 *   businessProcessId: string,
		 *   isTestDocument: bool,
		 *   documentNotePublic: string,
		 *   documentNotePMT: string,
		 *   documentNotePMD: string,
		 *   documentNoteAAB: string,
		 *   documentNoteTXD: string,
		 *   documentNoteADN: string,
		 *   vatDueDateTypeCode: string,
		 *   documentNotes: array,
		 *   sellername: string,
		 *   sellerids: string,
		 *   sellerlineone: string,
		 *   sellerlinetwo: string,
		 *   sellerlinethree: string,
		 *   sellerpostcode: string,
		 *   sellercity: string,
		 *   sellercountry: string,
		 *   sellersubdivision: null,
		 *   sellercontactpersonname: string,
		 *   sellercontactdepartmentname: null,
		 *   sellercontactphoneno: string,
		 *   sellercontactfaxno: string,
		 *   sellercontactemailaddr: string,
		 *   sellerCommunicationUriScheme: string,
		 *   sellerCommunicationUri: string,
		 *   sellerGlobalIds: list<array{schemeID: string, value: string}>,
		 *   sellerChorusSiret: string,
		 *   sellerTaxRegistrations: list<array{type: string, value: string}>,
		 *   sellervatnumber: string,
		 *   sellerLegalOrgId: string,
		 *   sellerLegalOrgScheme: string,
		 *   sellerTradingName: string,
		 *   buyername: string,
		 *   buyerids: string,
		 *   buyerlineone: string,
		 *   buyerlinetwo: string,
		 *   buyerlinethree: string,
		 *   buyerpostcode: string,
		 *   buyercity: string,
		 *   buyercountry: string,
		 *   buyersubdivision: null,
		 *   buyervatnumber: string,
		 *   buyerGlobalIds: list<array{schemeID: string, value: string}>,
		 *   buyerRoutingCode: null|string,
		 *   buyerChorusSiret: string,
		 *   buyerLegalOrgId: string,
		 *   buyerLegalOrgScheme: string,
		 *   buyerTradingName: string,
		 *   buyerReference: null|string,
		 *   buyerCommunicationUriScheme: string,
		 *   buyerCommunicationUri: string,
		 *   buyercontactpersonname: null,
		 *   buyercontactemailaddr: null,
		 *   buyercontactphoneno: null,
		 *   grandTotalAmount: float|int,
		 *   duePayableAmount: float|int,
		 *   lineTotalAmount: float|int,
		 *   chargeTotalAmount: float,
		 *   allowanceTotalAmount: float|int,
		 *   taxBasisTotalAmount: float|int,
		 *   taxTotalAmount: float|int,
		 *   roundingAmount: null,
		 *   totalPrepaidAmount: float|int,
		 *   iban_id: int,
		 *   iban: string,
		 *   bic: string,
		 *   accountName: string,
		 *   accountRef: string,
		 *   accountLabel: string,
		 *   paymentDueDate: DateTimeInterface,
		 *   paymentTermsText: string,
		 *   headerAllowancesCharges: array,
		 *   invoiceRefDocs: array|list<array{ref: string|int, date: \DateTimeInterface, type: string}>,
		 *   orderReference: string,
		 *   contractReference: null|string,
		 *   contractReferenceTypeCode: string,
		 *   despatchAdviceRef: string,
		 *   taxBreakdown: array|list<array<string, array>>,
		 *   _chorus: bool,
		 *   _depositlines: array|list<array{lineId: int, invoiceRef: string, invoiceDate: DateTimeInterface}>,
		 *   _globalDiscounts: array|list<array{value: float, reason: string, taxRate: float, categoryVAT: string}>,
		 *   _customerOrderReferenceList: string[],
		 *   _project: \Project|null,
		 *   paymentMeansCode?: int,
		 *   paymentMeansText?: string,
		 *   _shipFromContactBill?: array{address: null|string, zip: null|string, town: null|string, country: string},
		 *   _shipFromContactShip?: array{name: string, address: null|string, zip: null|string, town: null|string, country: string}
		 * }	$invoiceData
		 * @var array<int, array{
		 *   lineid: int,
		 *   linestatuscode: null|string,
		 *   linestatusreasoncode: null|string,
		 *   lineNote: null,
		 *   prodname: string,
		 *   proddesc: string,
		 *   prodsellerid: string,
		 *   prodbuyerid: null|string,
		 *   prodglobalidtype: null|string,
		 *   prodglobalid: null|string,
		 *   prodmultilangs: array,
		 *   prodClassificationCode: null|string,
		 *   prodClassificationScheme: null|string,
		 *   prodOriginCountry: null|string,
		 *   netpriceamount: float,
		 *   netpricebasisquantity: null|float,
		 *   netpricebasisquantityunitcode: null|string,
		 *   billedquantity: float,
		 *   billedquantityunitcode: string,
		 *   chargeFreeQuantity: null|float,
		 *   chargeFreeQuantityunitcode: null|string,
		 *   packageQuantity: null|float,
		 *   packageQuantityunitcode: null|string,
		 *   lineTotalAmount: float|string,
		 *   totalAllowanceChargeAmount: null|float,
		 *   categoryCode: string,
		 *   typeCode: 'VAT',
		 *   rateApplicablePercent: string,
		 *   tva_tx: float|string,
		 *   vat_src_code: string,
		 *   ExemptionReason: string,
		 *   ExemptionReasonCode: string,
		 *   calculatedAmount: null|float,
		 *   lineAllowances: array,
		 *   lineGrossPriceAllowances: array,
		 *   lineremisepercent: 'NA'|float,
		 *   linePeriodStart: ?\DateTimeInterface,
		 *   linePeriodEnd: ?\DateTimeInterface,
		 *   additionalRefDocs: array,
		 *   isDepositLine: bool,
		 *   depositInvoiceRef: null|string,
		 *   depositInvoiceDate: ?DateTimeInterface,
		 *   parentDocumentNo: null|string,
		 *   is_deposit: int<0,1>,
		 *   fk_remise: null|int,
		 *   discountPercent: float,
		 *   grosspriceamount: null|float,
		 *   grosspricebasisquantity: null|float,
		 *   grosspricebasisquantityunitcode: null|string
		 * }> $linesData
		 * @var string 				$outputlang		Value of $outputlangs->defaultlang
		 * @var Account				$account
		 * @var EInvoicing			$einvoicing
		 * @var string 				$schemeUri		Buyer scheme uri
		 * @var string 				$uri			Buyer uri
		 */
		'
		@phan-var-force Facture 			$object			The $invoice object used in entry on inc file, but completed.
		@phan-var-force array{documentno:string,documenttypecode:null|string,documentdate:DateTimeInterface,invoiceCurrency:string|array<string>,taxCurrency:null,documentname:null,documentlanguage:string,effectiveSpecifiedPeriod:\'NA\',documentDeliveryDate:DateTimeInterface,invoicingPeriodStart:?DateTimeInterface,invoicingPeriodEnd:?DateTimeInterface,businessProcessId:string,isTestDocument:bool,documentNotePublic:string,documentNotePMT:string,documentNotePMD:string,documentNoteAAB:string,documentNoteTXD:string,documentNoteADN:string,documentNotes:array,vatDueDateTypeCode:string,sellername:string,sellerids:string,sellerlineone:string,sellerlinetwo:string,sellerlinethree:string,sellerpostcode:string,sellercity:string,sellercountry:string,sellersubdivision:null,sellercontactpersonname:string,sellercontactdepartmentname:null,sellercontactphoneno:string,sellercontactfaxno:string,sellercontactemailaddr:string,sellerCommunicationUriScheme:string,sellerCommunicationUri:string,sellerGlobalIds:array<array{schemeID:string,value:string}>,sellerChorusSiret:string,sellerTaxRegistrations:array<array{type:string,value:string}>,sellervatnumber:string,sellerLegalOrgId:string,sellerLegalOrgScheme:string,sellerTradingName:string,buyername:string,buyerids:string,buyerlineone:string,buyerlinetwo:string,buyerlinethree:string,buyerpostcode:string,buyercity:string,buyercountry:string,buyersubdivision:null,buyervatnumber:string,buyerGlobalIds:array<array{schemeID:string,value:string}>,buyerRoutingCode:null|string,buyerChorusSiret:string,buyerLegalOrgId:string,buyerLegalOrgScheme:string,buyerTradingName:string,buyerReference:null|string,buyerCommunicationUriScheme:string,buyerCommunicationUri:string,buyercontactpersonname:null,buyercontactemailaddr:null,buyercontactphoneno:null,grandTotalAmount:float|int,duePayableAmount:float|int,lineTotalAmount:float|int,chargeTotalAmount:float,allowanceTotalAmount:float|int,taxBasisTotalAmount:float|int,taxTotalAmount:float|int,roundingAmount:null,totalPrepaidAmount:float|int,iban_id:int,iban:string,bic:string,accountName:string,accountRef:string,accountLabel:string,paymentDueDate:DateTimeInterface,paymentTermsText:string,headerAllowancesCharges:array,invoiceRefDocs:array|array<array{ref:string|int,date:DateTimeInterface,type:string}>,orderReference:string,contractReference:null|string,contractReferenceTypeCode:string,despatchAdviceRef:string,taxBreakdown:array|array<array<string,array>>,_chorus:bool,_depositlines:array|array<array{lineId:int,invoiceRef:string,invoiceDate:DateTimeInterface}>,_globalDiscounts:array|array<array{value:float,reason:string,taxRate:float,categoryVAT:string}>,_customerOrderReferenceList:string[],_project:Project|null,paymentMeansCode?:int,paymentMeansText?:string,_shipFromContactBill?:array{address:null|string,zip:null|string,town:null|string,country:string},_shipFromContactShip?:array{name:string,address:null|string,zip:null|string,town:null|string,country:string}} $invoiceData
		@phan-var-force array<int,array{lineid:int,linestatuscode:null|string,linestatusreasoncode:null|string,lineNote:null,prodname:string,proddesc:string,prodsellerid:string,prodbuyerid:null|string,prodglobalidtype:null|string,prodglobalid:null|string,prodmultilangs:array,prodClassificationCode:null|string,prodClassificationScheme:null|string,prodOriginCountry:null|string,netpriceamount:float,netpricebasisquantity:null|float,netpricebasisquantityunitcode:null|string,billedquantity:float,billedquantityunitcode:string,chargeFreeQuantity:null|float,chargeFreeQuantityunitcode:null|string,packageQuantity:null|float,packageQuantityunitcode:null|string,lineTotalAmount:float|string,totalAllowanceChargeAmount:null|float,categoryCode:string,typeCode:\'VAT\',rateApplicablePercent:string,tva_tx:float|string,vat_src_code:string,ExemptionReason:string,ExemptionReasonCode:string,calculatedAmount:null|float,lineAllowances:array,lineGrossPriceAllowances:array,lineremisepercent:\'NA\'|float,linePeriodStart:?DateTimeInterface,linePeriodEnd:?DateTimeInterface,additionalRefDocs:array,isDepositLine:bool,depositInvoiceRef:null|string,depositInvoiceDate:?DateTimeInterface,parentDocumentNo:null|string,is_deposit:int<0,1>,fk_remise:null|int,discountPercent:float,grosspriceamount:null|float,grosspricebasisquantity:null|float,grosspricebasisquantityunitcode:null|string}> $linesData
		@phan-var-force string 				$outputlang		Value of $outputlangs->defaultlang
		@phan-var-force Account				$account
		@phan-var-force EInvoicing			$einvoicing
		@phan-var-force string 				$schemeUri		Buyer scheme uri
		@phan-var-force string 				$uri			Buyer uri
		';

		// Generate the XML file
		$filename = dol_sanitizeFileName($invoice->ref);
		$filedir = getMultidirOutputCompat($invoice, '', 1, 'temp');    // Example '/mydolibarr/documents/facture/temp/FAYYMM-XXXX'
		$xmlfile = $filedir . '/' . $filename . '/' .  static::GENERATED_INVOICE_XML_FILE_NAME;

		dol_mkdir(dirname($xmlfile), einvoicingDataRoot(dirname($xmlfile)));
		dol_delete_file($xmlfile);

		global $action, $hookmanager;
		$hookmanager->initHooks(array('einvoicegeneration'));
		$parameters = array('protocol' => 'cii', 'invoiceData' => &$invoiceData, 'linesData' => &$linesData, 'object' => $invoice, 'outputlangs' => $outputlangs);
		$reshook = $hookmanager->executeHooks('beforeEinvoiceXmlBuild', $parameters, $this, $action);
		if ($reshook < 0) {
			throw new Exception(implode(', ', array_filter(array_merge(array($hookmanager->error), $hookmanager->errors))));
		}

		$xmlcontent = $this->buildXML($invoiceData, $linesData, $this->getBuildXmlProfile($object), $outputlangs);

		// Local EN 16931 business rules safety net, and check that the document claims the amount the
		// invoice claims (warnings, or abort in strict mode)
		$this->checkBusinessRules($xmlcontent, $invoice);

		file_put_contents($xmlfile, $xmlcontent);

		dolChmod($xmlfile);

		return $xmlfile;
	}


	/**
	 * Generate a complete CII invoice file.
	 * This function generates the einvoice file.
	 *
	 * @param 	int|Object 	$invoice_id    	Invoice ID or Invoice Object to be processed.
	 * @param	?Translate	$outputlangs	Output language
	 * @param	string		$sourceFilePath	Source document path (unused: CII output is a standalone XML, independent of the visual PDF). Kept for a uniform protocol signature.
	 * @return 	-1|string       			-1 if ko, path if ok.
	 */
	public function generateInvoice($invoice_id, $outputlangs = null, $sourceFilePath = '')
	{
		// Global variables declaration (typical for Dolibarr environment)
		global $langs, $db;

		dol_syslog(get_class($this) . '::generateInvoice');

		if (empty($outputlangs) || ! ($outputlangs instanceof Translate)) {
			$outputlangs = $langs;
		}

		require_once DOL_DOCUMENT_ROOT . "/compta/facture/class/facture.class.php";
		require_once DOL_DOCUMENT_ROOT . '/core/lib/pdf.lib.php';
		require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';

		if ($invoice_id instanceof Facture) {
			$invoice = $invoice_id;
			$invoice_id = $invoice->id;
		} else {
			$invoice = new Facture($db);
			$invoiceResult = $invoice->fetch((int) $invoice_id);

			if ($invoiceResult < 0) {
				dol_syslog(get_class($this) . "::generateInvoice failed to load invoice id=" . $invoice_id, LOG_ERR);
				$this->error = $langs->trans("ErrorLoadingInvoice");
				$this->errors[] = $this->error;
				return -1;
			}
		}

		// Generate XML
		try {
			$xmlfile = $this->generateXML($invoice, $outputlangs);
		} catch (Exception $e) {
			dol_syslog(get_class($this) . "::generateInvoice failed to generate XML for invoice id=" . $invoice_id . ". Error " . $e->getMessage(), LOG_ERR);
			$this->error = $langs->trans("ErrorGeneratingXML") . '.<br>' . $e->getMessage();
			$this->errors[] = $this->error;
			return -1;
		}

		if (empty($xmlfile) || !file_exists($xmlfile)) {
			dol_syslog(get_class($this) . "::generateInvoice failed to generate XML for invoice id=" . $invoice_id, LOG_ERR);
			$this->error = $langs->trans("ErrorGeneratingXML");
			$this->errors[] = $this->error;
			return -1;
		}


		// Load EInvoicing specific translations
		$langs->loadLangs(array("admin", "einvoicing@einvoicing"));
		// Make a copy of the XML file into the final destination
		$filename = dol_sanitizeFileName($invoice->ref);
		$filedir = getMultidirOutputCompat($invoice, '', 1);      // Example '/mydolibarr/documents/facture/FAYYMM-XXXX'
		$einvoice_path = $filedir . '/' . $filename . '_cii.' . self::INVOICE_FILE_EXTENSION;

		// The directory of the invoice only exists once a document was generated into it: an invoice
		// without PDF has none, and the copy below fails (issue #1097). An 'error-...' value is not a path.
		if (!dol_is_dir($filedir) && strpos($filedir, 'error-') !== 0) {
			dol_mkdir($filedir, einvoicingDataRoot($filedir));
		}

		if (dol_copy($xmlfile, $einvoice_path) > 0) {
			dol_syslog(get_class($this) . "::generateInvoice copied XML file to " . $einvoice_path);
		} else {
			dol_syslog(get_class($this) . "::generateInvoice failed to copy XML file to " . $einvoice_path, LOG_ERR);
			$langs->load("errors");
			$this->error = $langs->trans("ErrorFailToCopyFile", $xmlfile, $einvoice_path);
			$this->errors[] = $this->error;
			return -1;
		}


		// Clean up the temporary XML file
		if (file_exists($xmlfile) && !getDolGlobalString('EINVOICING_DEBUG_MODE')) {
			dol_delete_file($xmlfile);
			dol_syslog(get_class($this) . '::generateInvoice cleaned up temporary XML file: ' . $xmlfile);
		}

		// Add afterEinvoiceCreation hook
		global $action, $hookmanager;
		$hookmanager->initHooks(array('einvoicegeneration'));
		$parameters = array('protocol' => 'cii', 'file' => $einvoice_path, 'object' => $invoice, 'outputlangs' => $langs);
		$reshook = $hookmanager->executeHooks('afterEinvoiceCreation', $parameters, $this, $action); // Note that $action and $object may have been modified by some hooks
		if ($reshook < 0) {
			$this->error = $hookmanager->error;
			$this->errors = $hookmanager->errors;
			return -1;
		}

		// Set status of einvoice, decided on 'storedcode' and not on 'code': the file was written a few
		// lines above and 'code' is corrected from disk, so it already read GENERATED here whatever the
		// table held. The condition was therefore never true, and the row stayed at "to generate" for
		// good - hidden on the invoice card, which reads that same corrected code, but shown by the
		// invoice list, which displays the column of the table (issue #998).
		$einvoicing = new EInvoicing($db);
		$result = $einvoicing->fetchLastknownInvoiceStatus($invoice->id, $invoice->ref);

		if (
			isset($result['storedcode']) &&
			(in_array($result['storedcode'], array($einvoicing::STATUS_UNKNOWN, $einvoicing::STATUS_NOT_GENERATED))
				|| !array_key_exists($result['storedcode'], $einvoicing::STATUS_LABEL_KEYS))
		) {
			// Set status to e-einvoice generated
			$einvoicing->setEInvoiceStatus($invoice, $einvoicing::STATUS_GENERATED, 'Invoice status set to Generated by generateInvoice()');
		}

		// Warn if the generated file exceeds the configured size limit
		$this->checkFileSizeLimit($einvoice_path);

		return $einvoice_path;		// Name of generated Einvoice
	}



	/**
	 * Generate a sample CII invoice for demonstration or testing purposes (for Dolibarr version < 24.0)
	 *
	 * This method creates a dummy invoice with representative data
	 * to illustrate the CII structure without using real business information.
	 *
	 * @param	EInvoicing			$einvoicing			EInvoicing
	 * @param   Societe|null			$thirdpartySeller		Optional third party object to use for generating the sample invoice. If null, a dummy third party will be created.
	 * @param   Societe|null			$thirdpartyBuyer		Optional third party object to use for generating the sample invoice. If null, a dummy third party will be created.
	 * @param   array<string,mixed>		$options				More options
	 * @return 	array<string,string> 							Path or content of the generated sample invoice.
	 * @throws  Exception
	 */
	public function generateSampleInvoiceOld($einvoicing, $thirdpartySeller = null, $thirdpartyBuyer = null, $options = array())
	{
		// For CII protocol, the old sample method now use the new one.
		return $this->generateSampleInvoice($einvoicing, $thirdpartySeller, $thirdpartyBuyer, $options);
	}


	/**
	 * Create a supplier invoice from the e-invoice file and attach the file (and readable file if exists) to the document.
	 * This may create the Supplier and the Product depending on setup.
	 *
	 * @param  string 			$file                       		Source string file (XML or PDF string). We use this file to get data of supplier invoice.
	 * @param  string|null 		$readableViewFile        			Readable view file (PDP Generated readable PDF). We only store it if available.
	 * @param  string 			$flowId                       		Flow identifier source of the invoice.
	 * @param  array<string,string>	$otherFormats					Other documents of the flow to keep as attached files, by docType
	 * @return array{res:int<-1,1>, message:string, actioncode?: string|null, actionurl?: string|null, action?:string|null, created?:int, element?:string, notimported?:int}   Returns array with 'res' (1 on success, 0 already exists, -1 on failure) with a 'message', an optional 'actioncode' and 'action', and 'created' set to 1 only when this call is what imported the invoice. A self-billed document (issue #1080) also gives 'element': 'facture' when 'res' is the id of a customer invoice; 'notimported' with 'res' 0 when it was recorded without being imported.
	 */
	public function createSupplierInvoiceFromSource($file, $readableViewFile = null, $flowId = '', $otherFormats = array())
	{
		global $conf, $db;

		// Only the transactions opened by doCreateSupplierInvoiceFromSource() are ours to close,
		// never one owned by a caller: it counts them in $this->openedTransactions.
		$this->openedTransactions = 0;

		$tempDir = $conf->einvoicing->dir_temp;
		if (!dol_is_dir($tempDir)) {
			dol_mkdir($tempDir, einvoicingDataRoot($tempDir));
		}

		// Use a unique per-call working file so two concurrent syncs cannot overwrite each other and
		// parse the wrong invoice (#226). The fixed einvoice.[pdf|xml] file slot is only the downloadable
		// "last invoice that could not be processed" diagnostic, managed in cleanupIncomingTempFiles().
		$uid = bin2hex(random_bytes(8));
		$tempFile = $tempDir . '/in_' . $uid . '.' . static::INVOICE_FILE_EXTENSION;
		$tempFileReadableView = $tempDir . '/in_' . $uid . '_readable.pdf';

		$result = ['res' => -1, 'message' => 'Unexpected error while creating supplier invoice'];
		try {
			$result = $this->doCreateSupplierInvoiceFromSource($file, $readableViewFile, $flowId, $tempFile, $tempFileReadableView, (array) $otherFormats);
		} finally {
			$failed = !is_array($result) || !isset($result['res']) || $result['res'] < 0;
			$this->cleanupIncomingTempFiles($tempDir, $tempFile, $tempFileReadableView, $failed);

			// The invoice import transaction is opened by doCreateSupplierInvoiceFromSource(). Close it here so
			// every early return - and any exception - leaves a clean transaction state, otherwise Dolibarr rolls
			// it back at the end of the request and takes the synchronization history with it (issue #524).
			// One commit/rollback per opened level: only the last one issues the real COMMIT/ROLLBACK.
			while ($this->openedTransactions > 0) {
				$this->openedTransactions--;
				if ($failed) {
					$db->rollback();
				} else {
					$db->commit();
				}
			}
		}

		return $result;
	}

	/**
	 * Create/insert supplier invoice lines in DB using $lines property of the supplier invoice object
	 * @param FactureFournisseur $supplierInvoice The supplier invoice to add lines
	 * @param ?float $announcedTtc Total the received document announces, signed, null when not known
	 * @return bool  True if success
	 */
	public function createSupplierInvoiceLinesIntoDatabase(FactureFournisseur $supplierInvoice, $announcedTtc = null): bool
	{
		$isCreditNote = ((int) $supplierInvoice->type === FactureFournisseur::TYPE_CREDIT_NOTE);
		$documentSign = SupplierInvoiceHelper::documentSign($supplierInvoice, $announcedTtc);
		$lineIdsBySign = array(1 => array(), -1 => array());

		// updateline() below totals each line through calcul_price_total() and looks its VAT rate up with
		// getLocalTaxesFromRate(), handing both $this->thirdparty - the vendor, seller of this invoice.
		// Neither create() nor fetch() loads it (fetch() even clears it), so the seller arrived empty and
		// the core fell back on $mysoc: the rate and its local taxes were read in the country of our own
		// company instead of the vendor's. Load it once for the whole loop.
		if (empty($supplierInvoice->thirdparty) && $supplierInvoice->socid > 0) {	// @phpstan-ignore empty.property, booleanAnd.alwaysFalse (Dolibarr 18 documents $thirdparty as always set, it stays empty until fetch_thirdparty())
			$supplierInvoice->fetch_thirdparty();
		}

		// Start after the lines already written: this runs a second time for the document level charges
		// (BG-21). line_max() is what addline() itself calls to resolve its $rang = -1.
		$rang = (int) $supplierInvoice->line_max();

		foreach ($supplierInvoice->lines as $i => $val) {
			// A deposit deduction line carries fk_remise_except: delegate to insert_discount() so Dolibarr
			// inserts the negative (DEPOSIT) line AND calls DiscountAbsolute::link_to_invoice() to mark the credit consumed.
			if (!empty($supplierInvoice->lines[$i]->fk_remise_except) && $supplierInvoice->lines[$i]->fk_remise_except > 0) {
				$currentSupplierInvoice = new FactureFournisseur($this->db);
				if ($currentSupplierInvoice->fetch((int) $supplierInvoice->id) <= 0) {
					return false;
				}
				$res = $currentSupplierInvoice->insert_discount((int) $supplierInvoice->lines[$i]->fk_remise_except);
				if ($res < 0) {
					dol_syslog(__METHOD__ . ' Failed to insert deposit discount ' . ((int) $supplierInvoice->lines[$i]->fk_remise_except) . ' into supplier invoice ' . ((int) $supplierInvoice->id) . ': ' . $currentSupplierInvoice->error, LOG_ERR);
					return false;
				}
				$rang = (int) $supplierInvoice->line_max();
				continue;
			}

			$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'facture_fourn_det (fk_facture_fourn, special_code, fk_remise_except)';
			/** @phan-suppress-next-line PhanUndeclaredProperty */
			$sql .= " VALUES (".((int) $supplierInvoice->id).", ".((int) $supplierInvoice->lines[$i]->special_code).", ".($supplierInvoice->lines[$i]->fk_remise_except > 0 ? ((int) $supplierInvoice->lines[$i]->fk_remise_except) : 'NULL').')';

			$resql_insert = $this->db->query($sql);
			if ($resql_insert) {
				$idligne = $this->db->last_insert_id(MAIN_DB_PREFIX.'facture_fourn_det');
				$rang++;

				// updateline() extracts vat_src_code from the "rate (CODE)" string, as the core does.
				$vatrate = (float) $supplierInvoice->lines[$i]->tva_tx;
				if (!empty($supplierInvoice->lines[$i]->vat_src_code)) {
					$vatrate = (string) $supplierInvoice->lines[$i]->tva_tx.' ('.$supplierInvoice->lines[$i]->vat_src_code.')';
				}

				$res = $supplierInvoice->updateline(
					$idligne,
					/** @phan-suppress-next-line PhanDeprecatedProperty */
					$supplierInvoice->lines[$i]->desc ? $supplierInvoice->lines[$i]->desc : $supplierInvoice->lines[$i]->description,
					$supplierInvoice->lines[$i]->subprice,
					$vatrate,
					$supplierInvoice->lines[$i]->localtax1_tx,
					$supplierInvoice->lines[$i]->localtax2_tx,
					$supplierInvoice->lines[$i]->qty,
					$supplierInvoice->lines[$i]->fk_product,
					'HT',
					(!empty($supplierInvoice->lines[$i]->info_bits) ? $supplierInvoice->lines[$i]->info_bits : ''),
					$supplierInvoice->lines[$i]->product_type,
					$supplierInvoice->lines[$i]->remise_percent,
					0,
					/** @phan-suppress-next-line PhanUndeclaredProperty */
					$supplierInvoice->lines[$i]->date_start,
					/** @phan-suppress-next-line PhanUndeclaredProperty */
					$supplierInvoice->lines[$i]->date_end,
					$supplierInvoice->lines[$i]->array_options,
					$supplierInvoice->lines[$i]->fk_unit,
					$supplierInvoice->lines[$i]->multicurrency_subprice,
					/** @phan-suppress-next-line PhanUndeclaredProperty */
					$supplierInvoice->lines[$i]->ref_supplier,
					$rang
				);

				if ($res < 0) {
					return false;
				}

				// The core forces every line of a credit note negative (issue #1077). Each line gets back
				// the sign the document gives it, relative to the sign of the credit note itself.
				$lineSign = SupplierInvoiceHelper::creditNoteLineSign($supplierInvoice->lines[$i], $documentSign);
				if ($isCreditNote && empty($supplierInvoice->lines[$i]->fk_remise_except) && $lineSign !== 0) {
					$lineIdsBySign[$lineSign][] = (int) $idligne;
				}
			} else {
				return false;
			}
		}

		// updateline() totalled the header before the signs were restored: total it again when one moved
		$moved = 0;
		foreach ($lineIdsBySign as $sign => $lineIds) {
			$res = $this->setCreditNoteLinesSign($lineIds, $sign);
			if ($res < 0) {
				return false;
			}
			$moved += $res;
		}
		if ($moved > 0 && $supplierInvoice->update_price(1, 'auto', 0, $supplierInvoice->thirdparty) < 0) {
			return false;
		}

		return true;
	}

	/**
	 * Give the amounts of credit note lines the sign the received document gives them.
	 *
	 * FactureFournisseur::updateline() stores a credit note line negative whatever it is handed, unless both
	 * FACTURE_ENABLE_NEGATIVE_LINES and INVOICE_KEEP_DISCOUNT_LINES_AS_IN_ORIGIN are on, and then keeps
	 * the sign of the quantity instead. A vendor document is recorded as sent: the line is written with the
	 * sign it carries in the document, whichever options the instance holds (issue #1077). Only the lines
	 * the core stored with the other sign are written.
	 *
	 * @param	int[]	$lineIds	Ids of the lines in facture_fourn_det
	 * @param	int		$sign		1 for lines the buyer owes, -1 for lines credited to the buyer
	 * @return	int					Number of lines whose sign changed, -1 on error
	 */
	protected function setCreditNoteLinesSign(array $lineIds, $sign)
	{
		if (empty($lineIds)) {
			return 0;
		}
		$sign = ($sign > 0) ? 1 : -1;
		$sql = "UPDATE " . MAIN_DB_PREFIX . "facture_fourn_det SET";
		$sql .= " pu_ht = " . ((int) $sign) . " * ABS(pu_ht), pu_ttc = " . ((int) $sign) . " * ABS(pu_ttc)";
		$sql .= ", total_ht = " . ((int) $sign) . " * ABS(total_ht), tva = " . ((int) $sign) . " * ABS(tva), total_ttc = " . ((int) $sign) . " * ABS(total_ttc)";
		$sql .= ", total_localtax1 = " . ((int) $sign) . " * ABS(total_localtax1), total_localtax2 = " . ((int) $sign) . " * ABS(total_localtax2)";
		$sql .= ", multicurrency_subprice = " . ((int) $sign) . " * ABS(multicurrency_subprice), multicurrency_total_ht = " . ((int) $sign) . " * ABS(multicurrency_total_ht)";
		$sql .= ", multicurrency_total_tva = " . ((int) $sign) . " * ABS(multicurrency_total_tva), multicurrency_total_ttc = " . ((int) $sign) . " * ABS(multicurrency_total_ttc)";
		// Added by Dolibarr 21
		if (version_compare(DOL_VERSION, '21.0.0', '>=')) {
			$sql .= ", multicurrency_subprice_ttc = " . ((int) $sign) . " * ABS(multicurrency_subprice_ttc)";
		}
		$sql .= " WHERE rowid IN (" . $this->db->sanitize(implode(',', array_map('intval', $lineIds))) . ")";
		$sql .= " AND (pu_ht * " . ((int) $sign) . " < 0 OR total_ht * " . ((int) $sign) . " < 0 OR total_ttc * " . ((int) $sign) . " < 0)";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
			return -1;
		}

		return (int) $this->db->affected_rows($resql);
	}

	/**
	 * Ref of the deposit a received document deducts through BT-113.
	 *
	 * @param  array<string,mixed>	$parsedHeader	Parsed header of the received document
	 * @return string|null						Ref of the deposit, null while it is not read from the document
	 * @phan-suppress PhanPluginMoreSpecificActualReturnType
	 */
	protected function depositRefAnnouncedByDocument(array $parsedHeader)
	{
		// TODO Read it at line level (see "isDepositLine" in buildLineItem()) or at document level.
		return null;
	}

	/**
	 * Amount the document declares already paid that the import still has to attach (BT-113).
	 *
	 * BR-FR-CO-09 reads BT-23 in B2, S2 or M2 as "invoice already paid": BT-113 then equals BT-112 and
	 * BT-115 is zero, the vendor having cashed the invoice in as he issued it. Nothing is missing from
	 * such an invoice, so nothing is waited for and nothing is deducted (PR #904, PR #911).
	 *
	 * @param  array<string,mixed>	$parsedHeader	Parsed header of the received document
	 * @return float								The amount still to attach, 0 when there is none to look for
	 */
	protected function depositAnnouncedByDocument(array $parsedHeader)
	{
		$announced = (float) ($parsedHeader['totalPrepaidAmount'] ?? 0);
		if (!einvoicingAmountIsPositive($announced) || in_array((string) ($parsedHeader['businessProcessId'] ?? ''), array('B2', 'S2', 'M2'), true)) {
			return 0.0;
		}

		return $announced;
	}

	/**
	 * Decide what to do with a BG-3 reference (BT-25) the buyer does not hold.
	 * depositAnnouncedByDocument() tells the two cases apart: an amount already paid points at a deposit the import
	 * has to deduct, so the flow waits for it rather than importing an invoice short of its deduction;
	 * nothing paid means the reference is documentary - a contract number, or the placeholder some
	 * vendors always emit - and stepping over it costs nothing, as long as it is reported (#880).
	 * ram:TypeCode cannot arbitrate this: CII-DT-018 forbids it below EXTENDED, so it is always absent.
	 * A reference repeating the document's own number (BT-1) is settled before that amount is read:
	 * it can never resolve, so waiting for it is waiting for ever (#927).
	 * A credit note is settled before BT-113 is read too: its BG-3 is the invoice it cancels or corrects, never a deposit.
	 *
	 * @param  string					$refDoc           BT-25, the identifier of the referenced document
	 * @param  array<string,mixed>		$parsedHeader     Parsed document header
	 * @param  int						$socId            Supplier third party the document is attached to
	 * @param  string					$relation         How the reference is named in messages
	 * @param  string[]					$return_messages  Import messages, appended to when stepping over
	 * @param  bool						$reportSkip       False past the pre-check, which reported already
	 * @return array{res:int,postponeflow:int,message:string,actioncode:string,actionurl:string,actiondata:array<string,mixed>,action:string,businessmessage:string}|null	Postpone result, or null to step over
	 */
	protected function resolveMissingReferencedDocument($refDoc, $parsedHeader, $socId, $relation, &$return_messages, $reportSkip = true)
	{
		$documentno = (string) ($parsedHeader['documentno'] ?? '');

		// A document naming itself as the invoice it follows has nothing to wait for: the reference
		// resolves through the very lookup already run on the document above, which came back empty -
		// reaching this point proves it. Postponing would postpone for ever, so it is stepped over
		// whatever BT-113 says, and reported because an accounting document cannot precede itself.
		if (trim((string) $refDoc) !== '' && trim((string) $refDoc) === trim($documentno)) {
			if ($reportSkip) {
				$return_messages[] = 'Document ' . dol_escape_htmltag($documentno) . ' names itself as the invoice it follows; the reference was ignored.';
			}
			dol_syslog(get_class($this) . '::resolveMissingReferencedDocument Stepping over self-referencing InvoiceReferencedDocument ref="' . $refDoc . '" for ' . $documentno, LOG_WARNING);
			return null;
		}

		if ($this->getDolibarrInvoiceType($parsedHeader['documenttypecode'] ?? null) === CommonInvoice::TYPE_CREDIT_NOTE) {
			if ($reportSkip) {
				$return_messages[] = 'Document ' . dol_escape_htmltag((string) $refDoc) . ', ' . $relation . ' ' . dol_escape_htmltag($documentno) . ', was not found in Dolibarr: the credit note is recorded without a link to it, since a credit note references the invoice it cancels or corrects, not a deposit to deduct.';
			}
			dol_syslog(get_class($this) . '::resolveMissingReferencedDocument Stepping over unresolved InvoiceReferencedDocument ref="' . $refDoc . '" (credit note) for ' . $documentno, LOG_DEBUG);
			return null;
		}

		if ($this->depositAnnouncedByDocument($parsedHeader) <= 0) {
			if ($reportSkip) {
				$return_messages[] = 'Document ' . dol_escape_htmltag((string) $refDoc) . ', ' . $relation . ' ' . dol_escape_htmltag($documentno) . ', was not found in Dolibarr and was ignored: the received document announces no deposit to attach.';
			}
			dol_syslog(get_class($this) . '::resolveMissingReferencedDocument Stepping over unresolved InvoiceReferencedDocument ref="' . $refDoc . '" (no deposit announced) for ' . $documentno, LOG_DEBUG);
			return null;
		}

		// Nothing is stored while the reference is missing: syncFlow() rolls the import back and the
		// next synchronization takes the flow again, by then with the deposit in place.
		$isReplacement = $this->getDolibarrInvoiceType($parsedHeader['documenttypecode'] ?? null) === CommonInvoice::TYPE_REPLACEMENT;
		$downPayment = !$isReplacement && $this->classifyReferencedInvoice((string) $refDoc, $parsedHeader) === self::REFERENCE_DOWN_PAYMENT;
		$notice = $this->missingReferencedInvoiceNotice((string) $refDoc, (int) $socId, $parsedHeader, $downPayment);

		return [
			'res' => -1,
			'postponeflow' => 1,
			'message' => 'Document ' . dol_escape_htmltag((string) $refDoc) . ', ' . $relation . ' ' . dol_escape_htmltag($documentno) . ', was not found in Dolibarr',
			'actioncode' => 'LINKED_INVOICE_NOT_FOUND',
			'actionurl' => 'none',
			'actiondata' => array('supplierref' => $refDoc, 'linkedref' => $documentno, 'socid' => (int) $socId),
			'action' => $notice['action'],
			'businessmessage' => $notice['businessmessage']
		];
	}

	/**
	 * What a preceding invoice (BG-3) missing from Dolibarr is known to be: its TypeCode (EXTENDED) settles it,
	 * else only the lone reference of a final invoice after a down payment (BR-FR-CO-08: B4, S4, M4) is one.
	 *
	 * @param	string				$refDoc			Reference of the missing invoice (BT-25)
	 * @param	array<string,mixed>	$parsedHeader	Parsed header of the received document
	 * @return	string								One of the REFERENCE_* constants
	 */
	protected function classifyReferencedInvoice(string $refDoc, array $parsedHeader): string
	{
		$refDocs = is_array($parsedHeader['invoiceRefDocs'] ?? null) ? $parsedHeader['invoiceRefDocs'] : array();
		foreach ($refDocs as $refDocEntry) {
			$typeCode = (string) ($refDocEntry['TypeCode'] ?? '');
			if ($typeCode !== '' && (string) ($refDocEntry['IssuerAssignedID'] ?? '') === $refDoc) {
				return in_array($typeCode, self::DOWN_PAYMENT_TYPE_CODES, true) ? self::REFERENCE_DOWN_PAYMENT : self::REFERENCE_UNKNOWN;
			}
		}

		$finalInvoiceAfterDownPayment = $this->getDolibarrInvoiceType($parsedHeader['documenttypecode'] ?? null) === CommonInvoice::TYPE_STANDARD
			&& in_array((string) ($parsedHeader['businessProcessId'] ?? ''), array('B4', 'S4', 'M4'), true);

		return ($finalInvoiceAfterDownPayment && count($refDocs) === 1) ? self::REFERENCE_DOWN_PAYMENT : self::REFERENCE_UNKNOWN;
	}

	/**
	 * Recommended action and message of a flow waiting for an invoice it references.
	 *
	 * @param	string				$refDoc			Supplier reference of the missing invoice
	 * @param	int					$socId			Supplier third party
	 * @param	array<string,mixed>	$parsedHeader	Parsed header of the received document
	 * @param	bool				$downPayment	True when the missing invoice is known to be a down payment
	 * @return	array{action:string,businessmessage:string}	Action, with a button opening the supplier invoice form, and message
	 */
	protected function missingReferencedInvoiceNotice(string $refDoc, int $socId, array $parsedHeader, bool $downPayment): array
	{
		global $langs;

		$langs->loadLangs(array('bills', 'einvoicing@einvoicing'));
		$documentno = (string) ($parsedHeader['documentno'] ?? '');

		if ($downPayment) {
			$alreadyPaid = price($this->depositAnnouncedByDocument($parsedHeader), 0, $langs, 1, -1, -1, (string) ($parsedHeader['invoiceCurrency'] ?? ''));
			$todo = $langs->transnoentities('CreateTheMissingDownPaymentInvoiceToImport', $refDoc);
			$message = $langs->transnoentities('CantFindDownPaymentInvoiceOfTheImportedInvoice', $documentno, $refDoc, $alreadyPaid);
			$typeParam = '&type=' . CommonInvoice::TYPE_DEPOSIT;
		} else {
			$todo = $langs->transnoentities('CreateTheMissingSupplierInvoiceToImport', $refDoc);
			$message = $langs->transnoentities('CantFindLinkedInvoiceOfTheImportedInvoice', $documentno, $refDoc);
			$typeParam = '';
		}

		$action = dol_escape_htmltag($todo);
		$action .= ' <a class="butAction small smallpaddingimp nomarginleft" href="' . DOL_URL_ROOT . '/fourn/facture/card.php?action=create' . $typeParam . '&socid=' . ((int) $socId) . '&ref_supplier=' . urlencode($refDoc) . '" target="_blank">';
		$action .= '<i class="fas fa-plus-circle"></i> ' . $langs->trans('NewBill') . '</a>';

		return array('action' => $action, 'businessmessage' => dol_escape_htmltag($message));
	}

	/**
	 * Read a received document into the header and lines the import works on.
	 * A CII document is that XML already; a Factur-X one carries it as a PDF/A-3 attachment, which is
	 * the only reason FacturXProtocol has anything of its own to do here. Everything downstream -
	 * vendor synchronization, duplicate check, lines, discounts, charges, totals - is the same import
	 * for both, so it lives once, in doCreateSupplierInvoiceFromSource().
	 *
	 * @param  string	$file      Raw received content
	 * @param  string	$tempFile  That same content, already written to the per-call working file
	 * @return array{header:array<string,mixed>,lines:array<int,array<string,mixed>>,xml:string}	Parsed header, parsed lines, and the CII XML they were read from
	 */
	protected function parseReceivedDocument($file, $tempFile)
	{
		return array(
			'header' => $this->parseInvoiceHeader($file),
			'lines' => $this->parseInvoiceLines($file),
			'xml' => $file,
		);
	}

	/**
	 * The supplier invoice a credit note or a replacement invoice corrects, read from its BT-25.
	 *
	 * @param	int|string				$type			Dolibarr type of the received document
	 * @param	array<string,mixed>		$parsedHeader	Header of the received document
	 * @param	int						$socId			Vendor of the document
	 * @return	array{ref:string,id:int}				ref: the BT-25, '' when there is none to follow; id: > 0 found, 0 not found, < 0 lookup failure
	 */
	protected function findCorrectedSupplierInvoice($type, $parsedHeader, $socId)
	{
		$result = array('ref' => '', 'id' => 0);

		if (!in_array((int) $type, array(FactureFournisseur::TYPE_CREDIT_NOTE, FactureFournisseur::TYPE_REPLACEMENT), true) || empty($parsedHeader['invoiceRefDocs']) || !is_array($parsedHeader['invoiceRefDocs'])) {
			return $result;
		}

		$firstRefDoc = reset($parsedHeader['invoiceRefDocs']);
		$result['ref'] = !empty($firstRefDoc['IssuerAssignedID']) ? trim((string) $firstRefDoc['IssuerAssignedID']) : '';
		if ($result['ref'] !== '') {
			$result['id'] = SupplierInvoiceHelper::findIdByRef($result['ref'], (int) $socId);
		}

		return $result;
	}

	/**
	 * Give a recorded correction with no source the invoice its BT-25 names, or remember that BT-25 so
	 * the invoice gives it when it is imported (#1234). Never blocking: the link is a convenience.
	 *
	 * @param	FactureFournisseur			$invoice			Credit note or replacement invoice, already recorded
	 * @param	array{ref:string,id:int}	$correctedInvoice	What findCorrectedSupplierInvoice() returned
	 * @param	string[]					$return_messages	Messages of the import, completed here
	 * @return	void
	 */
	protected function linkOrAwaitCorrectedInvoice($invoice, $correctedInvoice, &$return_messages)
	{
		global $db, $user;

		if ($correctedInvoice['ref'] === '' || $correctedInvoice['id'] < 0) {
			return;
		}

		$einvoicing = new EInvoicing($db);
		if ($correctedInvoice['id'] > 0) {
			if ($invoice->setValueFrom('fk_facture_source', $correctedInvoice['id'], '', null, 'int', '', $user) > 0) {
				$invoice->fk_facture_source = $correctedInvoice['id'];
				$einvoicing->insertOrUpdateExtraField($invoice->id, $invoice->element, EInvoicing::EXTRAFIELD_AWAITED_SOURCE_REF, '');
				$return_messages[] = 'Linked to its source invoice ' . dol_escape_htmltag($correctedInvoice['ref']);
			}
		} elseif ($einvoicing->insertOrUpdateExtraField($invoice->id, $invoice->element, EInvoicing::EXTRAFIELD_AWAITED_SOURCE_REF, $correctedInvoice['ref']) < 0) {
			dol_syslog(__METHOD__ . ' Failed to record the awaited source of supplier invoice id=' . $invoice->id . ': ' . implode(', ', $einvoicing->errors), LOG_WARNING);
		}
	}

	/**
	 * Give its source to every correction of the same vendor that waited for this invoice (#1234).
	 *
	 * Only when the reference names this invoice and no other one: findIdByRef() is the same lookup
	 * the import of the correction would have made.
	 *
	 * @param	FactureFournisseur	$invoice			Supplier invoice just created
	 * @param	string[]			$return_messages	Messages of the import, completed here
	 * @return	int									-1 on a database error, else the number of corrections linked
	 */
	protected function linkWaitingCorrections($invoice, &$return_messages)
	{
		global $db, $user;

		$ref = trim((string) $invoice->ref_supplier);
		if ($ref === '' || empty($invoice->socid) || SupplierInvoiceHelper::findIdByRef($ref, (int) $invoice->socid) != $invoice->id) {
			return 0;
		}

		$sql = "SELECT f.rowid FROM " . $db->prefix() . "einvoicing_extrafields AS e";
		$sql .= " INNER JOIN " . $db->prefix() . "facture_fourn AS f ON f.rowid = e.element_id";
		$sql .= " WHERE e.element_type = '" . $db->escape($invoice->element) . "'";
		$sql .= " AND e.name = '" . $db->escape(EInvoicing::EXTRAFIELD_AWAITED_SOURCE_REF) . "'";
		$sql .= " AND e.value = '" . $db->escape($ref) . "'";
		$sql .= " AND f.fk_soc = " . ((int) $invoice->socid);
		$sql .= " AND f.entity IN (" . $db->sanitize(getEntity('facture_fourn')) . ")";
		$sql .= " AND f.rowid <> " . ((int) $invoice->id);
		$sql .= " AND f.type IN (" . ((int) FactureFournisseur::TYPE_CREDIT_NOTE) . ", " . ((int) FactureFournisseur::TYPE_REPLACEMENT) . ")";
		$sql .= " AND (f.fk_facture_source IS NULL OR f.fk_facture_source = 0)";
		$resql = $db->query($sql);
		if (!$resql) {
			$return_messages[] = 'Failed to look for the credit notes waiting for this invoice: ' . $db->lasterror();
			return -1;
		}
		$ids = array();
		while ($obj = $db->fetch_object($resql)) {
			$ids[] = (int) $obj->rowid;
		}
		$db->free($resql);

		$einvoicing = new EInvoicing($db);
		foreach ($ids as $id) {
			$correction = new FactureFournisseur($db);
			if ($correction->fetch($id) > 0 && $correction->setValueFrom('fk_facture_source', $invoice->id, '', null, 'int', '', $user) > 0) {
				$einvoicing->insertOrUpdateExtraField($id, $correction->element, EInvoicing::EXTRAFIELD_AWAITED_SOURCE_REF, '');
				$return_messages[] = 'Supplier invoice ' . dol_escape_htmltag((string) $correction->ref) . ' (' . dol_escape_htmltag((string) $correction->ref_supplier) . ') now corrects this invoice';
			}
		}

		return count($ids);
	}

	/**
	 * Build the supplier invoice from a received CII document written to a per-call working file.
	 * The temp-file lifecycle is owned by createSupplierInvoiceFromSource() (the public wrapper).
	 * The vendor synchronization runs in its own transaction, opened and closed here. The invoice
	 * import transaction is opened here too, right after, but closed by that same wrapper.
	 *
	 * IMPORTANT
	 * A valid einvoice document can have 2 total amount of vat different in the same document :
	 * the Amount calculated from sum of (ttc - ht) of each declared line = rounding of lines as expected by accountancy
	 * the rounding on group of vat found in BT112 field as expected by einvoicing rules).
	 * Dolibarr will import the document matching the first one.
	 * Rules applied:
	 * DOL RULE 1 : The final imported invoice must have amount to pay with tax that is same than einvoice (only 1 value can exists in einvoice = BT110, so we can and must match).
	 * DOL RULE 2: The total without vat should also be the same (only 1 value in einvoice =BT112, so we can and must match too)
	 * DOL RULE 3: The total vat can differ (because there is 2 different values in einvoice and one amount can t be both equal to 2 different amounts at once, so we must choose one and it should be the sum of ttc - vat of each line. But in this case, we must have a permanent warning.
	 *
	 * @param  string			$file                 Raw CII XML content
	 * @param  string|null		$readableViewFile     Optional readable view (PDP-generated readable PDF)
	 * @param  string			$flowId               Source flow identifier
	 * @param  string			$tempFile             Unique working file for the received XML
	 * @param  string			$tempFileReadableView Unique working file for the readable view
	 * @param  array<string,string>	$otherFormats     Other documents of the flow to keep as attached files, by docType
	 * @return array{res:int<-1,1>, message:string, action?:string|null, created?:int, element?:string, notimported?:int}	'created' tells the caller whether this call is what brought the invoice in, or found it already imported
	 */
	protected function doCreateSupplierInvoiceFromSource($file, $readableViewFile, $flowId, $tempFile, $tempFileReadableView, $otherFormats = array())
	{
		global $db, $user, $langs;

		$einvoicing = new EInvoicing($db);
		$return_messages = array();

		if (file_put_contents($tempFile, $file) === false) {
			return ['res' => -1, 'message' => 'Failed to save EInvoice file to temporary location'];
		}

		if ($readableViewFile) {
			if (file_put_contents($tempFileReadableView, $readableViewFile) === false) {
				return ['res' => -1, 'message' => 'Failed to save readable view file to temporary location'];
			}
		}

		// --- Create Supplier Invoice object
		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
		$supplierInvoice = new FactureFournisseur($db);


		// Read using native parser. The extraction step is what the Factur-X protocol overrides.
		$parsedDocument = $this->parseReceivedDocument($file, $tempFile);
		$parsedHeader = $parsedDocument['header'];
		$parsedLines = $parsedDocument['lines'];
		// Read on the lines of the document only: the ones rebuilt from BG-23 below sum the taxable bases,
		// which a document level allowance or charge legitimately sets apart from BT-106 (issue #1198).
		$lineTotalContradiction = SupplierInvoiceHelper::lineTotalContradiction($parsedHeader, (array) $parsedLines);
		if (empty($parsedLines)) {
			$parsedLines = $this->buildLinesFromVatBreakdown($parsedHeader);
		}
		$sourceXml = $parsedDocument['xml'];

		dol_syslog(get_class($this) . '::doCreateSupplierInvoiceFromSource parsedHeader: ' . json_encode($parsedHeader), LOG_DEBUG);
		dol_syslog(get_class($this) . '::doCreateSupplierInvoiceFromSource parsedHeader: ' . json_encode($parsedHeader), LOG_DEBUG, 0, '_einvoicing');

		// A self-billed document is a sale of this company, written by the buyer: it becomes a customer
		// invoice, and its seller is this company, so nothing below applies to it (issue #1080).
		if (self::selfBilledDolibarrType($parsedHeader['documenttypecode'] ?? null) !== null) {
			return $this->importSelfBilledDocument($parsedHeader, (array) $parsedLines, $tempFile, $readableViewFile, $tempFileReadableView, (array) $otherFormats);
		}

		// Sync or create supplier based on seller info.
		// Done before the duplicate/ref-docs checks below so those checks can be scoped to this supplier
		// (ref_supplier is only unique per supplier, not globally - see issue about cross-supplier collisions).
		//
		// The vendor is reference data: it gets its own transaction, committed before the import starts, so a
		// business error further down does not roll back the thirdparty the operator is asked to complete.
		$db->begin();
		$this->openedTransactions++;

		$syncSocRes = $this->_syncOrCreateThirdpartyFromEInvoiceSeller($parsedHeader, 'dolibarr', $flowId);

		$socId = $syncSocRes['res'];
		if (preg_match('/^[a-zA-Z0-9]+$/', $syncSocRes['message'])) {
			$langs->loadLangs(array("compta", "companies"));
			$return_messages[] = $langs->trans($syncSocRes['message']);
		} else {
			$return_messages[] = $syncSocRes['message'];
		}

		if ($socId < 0) {
			$db->rollback();
			$this->openedTransactions--;
			return [
				'res' => -1,
				'message' => "Thirdparty sync or creation error:<br>\n" . implode("<br>\n", $return_messages),
				'actioncode' => $syncSocRes['actioncode'] ?? '',
				'actionurl' => $syncSocRes['actionurl'] ?? '',
				'action' => $syncSocRes['action'] ?? null,
				'actiondata' => $syncSocRes['actiondata'] ?? null
			];
		}

		$db->commit();
		$this->openedTransactions--;

		// From this point on, everything belongs to the invoice import (products, invoice, lines) and
		// stays atomic. This second transaction is closed (commit or rollback) by
		// createSupplierInvoiceFromSource(), the public wrapper.
		$db->begin();
		$this->openedTransactions++;

		// Load supplier (thirdparty)
		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.class.php';
		$supplier = new Fournisseur($db);
		if ($supplier->fetch($socId) < 0) {
			return ['res' => -1, 'message' => 'Failed to load supplier id ' . $socId];
		}

		// Check if this invoice has already been imported for this supplier. The draft a reimport rebuilds
		// is left out: it is the invoice being imported, not one imported before.
		$rebuildId = (int) AbstractProtocol::$rebuildSupplierInvoiceId;
		$announcedTotalTtc = SupplierInvoiceHelper::announcedTotalTtc($parsedHeader) ?? 0.0;
		// announcedTotalTtc() is the total of the document, signed. Match on what Dolibarr stores for it:
		// a credit note (381/503) negative, unless signed like an invoice (issue #1077), any other type with
		// the sign of its document. Otherwise a credit note looks like a "different amount" against its own
		// already-imported avoir - a false SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT conflict.
		$dolibarrType = (int) $this->getDolibarrInvoiceType($parsedHeader['documenttypecode'] ?? null);
		$signedAnnouncedTtc = SupplierInvoiceHelper::documentSignOfType($dolibarrType, $announcedTotalTtc) * $announcedTotalTtc;
		// The tolerance is BT-114: the same document imported before the rounding line existed totals a
		// rounding amount more, and it is the invoice this is looking for (issue #994).
		$supplierInvoiceId = SupplierInvoiceHelper::findIdByRef(
			$parsedHeader['documentno'] ?? null,
			(int) $socId,
			$signedAnnouncedTtc,
			abs(SupplierInvoiceHelper::documentRoundingAmount($parsedHeader)),
			$rebuildId
		);

		if ($supplierInvoiceId == -3) {
			$langs->load("bills");
			// One existing invoice carries this supplier ref but a different amount. Link straight to its
			// card so the operator can open it and reconcile, and surface both amounts (the existing one
			// and the one the received e-invoice announces) so the discrepancy is visible at a glance.
			$conflicting = SupplierInvoiceHelper::conflictingInvoiceByRef($parsedHeader['documentno'] ?? '', (int) $socId);
			$conflictingId = $conflicting ? (int) $conflicting['id'] : 0;
			$conflictingTotal = $conflicting ? (float) $conflicting['total_ttc'] : 0;
			$modifyurl = $conflictingId > 0
				? DOL_URL_ROOT.'/fourn/facture/card.php?id='.$conflictingId
				: DOL_URL_ROOT.'/fourn/facture/list.php?search_refsupplier='.urlencode($parsedHeader['documentno'] ?? '').'&socid='.(int) $socId;

			$action = $langs->transnoentitiesnoconv('FixTheAmountOrModifySupplierRef', $langs->transnoentitiesnoconv("EInvRefSupplierBill"), dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')), $langs->trans("Duplicate"));
			$action .= ' <a class="butAction small smallpaddingimp nomarginleft" href="' . $modifyurl . '" target="_blank">';
			$action .= '<i class="fas fa-pen"></i> ';
			$action .= $langs->trans('ModifySupplierInvoice');
			$action .= '</a>';

			$message = $conflictingId > 0
				? $langs->transnoentitiesnoconv('SupplierInvoiceBadAmountDetail', dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')), price($conflictingTotal), price($announcedTotalTtc))
				: SupplierInvoiceHelper::refLookupErrorMessage($supplierInvoiceId, $parsedHeader['documentno'] ?? '', 'while checking whether it was already imported');

			// Nothing is stored while the reference stays ambiguous, so the flow is postponed rather
			// than failed: the amount has to be settled by hand either way, and stopping the batch on it
			// leaves every document behind this one unimported for as long as nobody does.
			return [
				'res' => -1,
				'postponeflow' => 1,
				'message' => $message,
				'businessmessage' => $langs->transnoentitiesnoconv('SupplierInvoiceFoundButWithdifferentAmount', dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')), $parsedHeader['grandTotalAmount'] ?? 0),
				'actioncode' => 'SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT',
				'actionurl' => 'none',
				'actiondata' => array('supplierref' => $parsedHeader['documentno'], 'socid' => (int) $socId, 'expectedamount' => $announcedTotalTtc, 'existinginvoiceid' => $conflictingId, 'existingamount' => $conflictingTotal),
				'action' => $action
			];
		}

		if ($supplierInvoiceId < 0) {
			return SupplierInvoiceHelper::refLookupPostponedResult($supplierInvoiceId, $parsedHeader['documentno'] ?? '', 'while checking whether it was already imported', (int) $socId, (string) ($parsedHeader['documentno'] ?? ''));
		}

		if ($supplierInvoiceId > 0) {
			$return_messages[] = 'Supplier Invoice with reference ' . dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')) . ' already exists';

			$supplierInvoice = new FactureFournisseur($db);
			$supplierInvoice->fetch($supplierInvoiceId);

			// An invoice keyed in by hand has no link yet, and its card offers the lifecycle statuses only with one.
			$linkId = $einvoicing->fetchExtLinkId($supplierInvoiceId, $supplierInvoice->element);
			if ($linkId === 0) {
				$linkId = $einvoicing->insertOrUpdateExtLink($supplierInvoiceId, $supplierInvoice->element, $flowId);
			}
			if ($linkId < 0) {
				dol_syslog(__METHOD__ . ' Failed to link supplier invoice id=' . $supplierInvoiceId . ' to flow ' . $flowId . ': ' . implode(', ', $einvoicing->errors), LOG_ERR);
				$return_messages[] = 'Failed to link the existing supplier invoice to the flow: ' . implode(', ', $einvoicing->errors);
			}

			// A correction recorded with no source (imported before its invoice, or keyed in by hand) gets
			// it now if its BT-25 resolves, or keeps waiting for it (#1234).
			if (empty($supplierInvoice->fk_facture_source)) {
				$correctedInvoice = $this->findCorrectedSupplierInvoice($supplierInvoice->type, $parsedHeader, (int) $socId);
				$this->linkOrAwaitCorrectedInvoice($supplierInvoice, $correctedInvoice, $return_messages);
			}

			// Supplier invoice already found but may be that documents are downloaded or were removed
			// Save documents in supplier invoice attachments if they do not exists yet.
			$this->storeEmbeddedAttachments($supplierInvoice, $sourceXml, $file, $tempFile, $return_messages);

			if ($tempFile && file_exists($tempFile)) {
				$res = $this->saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $tempFile);

				if ($res['res'] < 0) {
					$return_messages[] = 'Failed to save Einvoice file as attachment: ' . $res['message'];
				} else {
					$return_messages[] = 'Einvoice file saved as attachment';
				}
			} else {
				dol_syslog("Temporary 'converted pdf file' not found for attachment", LOG_ERR);
			}

			// Save readable view file in supplier invoice attachments
			if ($readableViewFile && $tempFileReadableView && file_exists($tempFileReadableView)) {
				$readablefileext = 'pdf';	// Usually the extension of file for the readable version is PDF
				$res = $this->saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $tempFileReadableView, getDolGlobalString('EINVOICING_PDP', 'PDP'), $readablefileext);

				if ($res['res'] < 0) {
					$return_messages[] = 'Failed to save readable view file as attachment: ' . $res['message'];
				} else {
					$return_messages[] = 'Readable view file saved as attachment';
				}
			} else {
				dol_syslog("Temporary 'readable pdf file' not found for attachment", LOG_ERR);
			}

			$this->saveOtherReceivedFormats($supplierInvoice, $otherFormats, $return_messages);

			return ['res' => $supplierInvoiceId, 'message' => implode("\n", $return_messages), 'created' => 0];
		}

		// Check if all referenced documents in the invoice exist in Dolibarr for the same supplier, if not return with error since we need them for correct linking in the invoice
		if (!empty($parsedHeader['invoiceRefDocs']) && is_array($parsedHeader['invoiceRefDocs'])) {
			foreach ($parsedHeader['invoiceRefDocs'] as $invoiceRefDoc) {
				$refDoc = $invoiceRefDoc['IssuerAssignedID'] ?? null;
				$dateDoc = $invoiceRefDoc['FormattedIssueDateTime'] ?? null;

				$refDocInvoiceId = SupplierInvoiceHelper::findIdByRef($refDoc, (int) $socId);
				if ($refDocInvoiceId < 0) {
					return SupplierInvoiceHelper::refLookupPostponedResult($refDocInvoiceId, $refDoc, 'required by received document ' . ($parsedHeader['documentno'] ?? ''), (int) $socId, (string) ($parsedHeader['documentno'] ?? ''));
				}
				if ($refDocInvoiceId == 0) {
					$postpone = $this->resolveMissingReferencedDocument($refDoc, $parsedHeader, (int) $socId, 'required by received document', $return_messages);
					if ($postpone !== null) {
						return $postpone;
					}
					continue;
				}
			}
		}

		// Every check has passed: the draft being rebuilt loses what the previous import wrote into it.
		// The transaction closed by createSupplierInvoiceFromSource() gives it back on a failure below.
		if ($rebuildId > 0) {
			$clearRes = $this->clearSupplierInvoiceForRebuild($rebuildId);
			if ($clearRes['res'] < 0) {
				return $clearRes;
			}
			$supplierInvoice = $clearRes['invoice'];
		}

		// Set supplier reference
		$supplierInvoice->socid = $socId;
		$supplierInvoice->ref_supplier = $parsedHeader['documentno'] ?? '';

		// Set basic invoice information (type, date)
		$supplierInvoice->type = $this->getDolibarrInvoiceType($parsedHeader['documenttypecode'] ?? null);
		if ($supplierInvoice->type === '-1') {
			return ['res' => -1, 'message' => 'Unfounded dolibarr corresponding Invoice code for document type code: ' . dol_escape_htmltag((string) ($parsedHeader['documenttypecode'] ?? 'NA'))];
		}
		// documentdate is already formatted into 'Y-m-d' by the parser ZugFerd and CII
		$supplierInvoice->date = !empty($parsedHeader['documentdate']) ? dol_stringtotime($parsedHeader['documentdate'], 'tzserver') : null;

		// For credit notes and replacement invoices, link to the source invoice via fk_facture_source
		// (BT-25). A replacement invoice (BT-3 = 384) corrects the invoice it references just as a credit
		// note cancels it, and Dolibarr stores that source in the same field for both.
		$correctedInvoice = $this->findCorrectedSupplierInvoice($supplierInvoice->type, $parsedHeader, (int) $socId);
		if ($correctedInvoice['id'] > 0) {
			$supplierInvoice->fk_facture_source = $correctedInvoice['id'];
			dol_syslog(get_class($this) . '::doCreateSupplierInvoiceFromSource Linked to source invoice id=' . $supplierInvoice->fk_facture_source, LOG_DEBUG);
		} elseif ($correctedInvoice['ref'] !== '') {
			// Not found, ambiguous or database error: leave fk_facture_source empty rather than link the wrong invoice
			dol_syslog(get_class($this) . '::doCreateSupplierInvoiceFromSource Source invoice ref_supplier="' . $correctedInvoice['ref'] . '" not resolved (code ' . $correctedInvoice['id'] . ') for ' . ($parsedHeader['documentno'] ?? ''), LOG_WARNING);
		}


		// Set currency
		$supplierInvoice->multicurrency_code = (string) $parsedHeader['invoiceCurrency'];

		// Set import_key
		$supplierInvoice->import_key = AbstractPDPProvider::$EINVOICING_LAST_IMPORT_KEY;

		// Set payment due date, payment terms and payment method
		$paymentInfoRes = $this->_applyPaymentInfoToSupplierInvoice($supplierInvoice, $parsedHeader);
		if (!empty($paymentInfoRes['message'])) {
			dol_syslog(get_class($this) . '::doCreateSupplierInvoiceFromSource ' . $paymentInfoRes['message'], LOG_DEBUG, 0, '_einvoicing');
		}

		// A vendor billed on a subscription already has a recurring template holding the settings the
		// operator chose once. Taken before create() so the invoice is written with them (issue #997).
		$recurringTemplate = $this->_attachSupplierInvoiceToRecurringTemplate($supplierInvoice, (int) $socId, $return_messages);

		$remise_already_used_line_level_ids = array();
		$supplierPriceEntries = array(); // Collect product/price data to create supplier prices after invoice creation

		// Create document level discounts (allowances) as discounts in Dolibarr
		$globalDiscountIds = array();
		if (!empty($parsedHeader['headerAllowancesCharges'])) {
			$headerDiscountIds = $this->createHeaderDiscounts($parsedHeader['headerAllowancesCharges'], $socId, (string) $parsedHeader['documentno']);
			if (!empty($headerDiscountIds[-1])) {
				return ['res' => -1, 'message' => $headerDiscountIds[-1]];
			} else {
				$globalDiscountIds = $headerDiscountIds;
			}
		}

		//return ['res' => 1, 'message' => 'Not implemented yet' ];

		// Set invoice totals
		$supplierInvoice->total_ht = $parsedHeader['taxBasisTotalAmount'] ?? 0;
		$supplierInvoice->total_tva = $parsedHeader['taxTotalAmount'] ?? 0;
		$supplierInvoice->total_ttc = $parsedHeader['grandTotalAmount'] ?? 0;

		// Add a note about PDP import. A rebuilt draft keeps its note, the user may have written in it.
		if ($rebuildId <= 0) {
			$supplierInvoice->note_private = "Imported from PDP";
		}

		// TODO : save AAB, PMD, PMT notes (all notes are grouped into documentNotes)

		// Create the invoice, or write the new header onto the draft being rebuilt
		if ($rebuildId > 0) {
			$supplierInvoiceId = $this->updateRebuiltSupplierInvoice($supplierInvoice);
		} else {
			$supplierInvoiceId = $supplierInvoice->create($user);
		}

		if ($supplierInvoiceId < 0) {
			return ['res' => -1, 'message' => 'Invoice creation error: ' . $supplierInvoice->error];
		} else {
			// What the next import of this document deletes before creating it again.
			if (!empty($globalDiscountIds) || $rebuildId > 0) {
				if ($einvoicing->insertOrUpdateExtraField($supplierInvoiceId, $supplierInvoice->element, EInvoicing::EXTRAFIELD_IMPORTED_DISCOUNTS, implode(',', $globalDiscountIds)) < 0) {
					return ['res' => -1, 'message' => 'Failed to record the discounts of supplier invoice ' . $supplierInvoiceId . ': ' . implode(', ', $einvoicing->errors)];
				}
			}

			// A correction whose invoice is not there yet waits for it; an invoice gives its source to the
			// corrections that waited for it (#1234).
			if (empty($supplierInvoice->fk_facture_source)) {
				$this->linkOrAwaitCorrectedInvoice($supplierInvoice, $correctedInvoice, $return_messages);
			}
			$linkRes = $this->linkWaitingCorrections($supplierInvoice, $return_messages);
			if ($linkRes < 0) {
				return ['res' => -1, 'message' => implode("\n", $return_messages)];
			}

			// Keep the order reference the supplier declared (BT-13) whether or not it matches an
			// order of Dolibarr, so the invoice can be reconciled by hand when it does not. See issue #603.
			$this->_saveImportedBuyerOrderReference($supplierInvoice, $parsedHeader['orderReference'] ?? '');

			// Link the invoice to its purchase order (commande fournisseur) when the order reference
			// (BT-13) matches a single order for the same supplier. Non-blocking. See issue #303.
			$orderLinkMessage = $this->_linkSupplierInvoiceToPurchaseOrder($supplierInvoice, $socId, $parsedHeader['orderReference'] ?? '');
			if ($orderLinkMessage !== '') {
				$return_messages[] = $orderLinkMessage;
			}

			// Now that the invoice exists: its extrafields, and the schedule of the template it stands for.
			if ($recurringTemplate !== null) {
				$this->_completeRecurringTemplateAttachment($supplierInvoice, $recurringTemplate, $return_messages);
			}

			// --------------------------------------------------
			// Create supplier invoice lines
			// --------------------------------------------------

			$res = $this->createSupplierInvoiceLinesFromSource($supplierInvoice, $parsedLines, $remise_already_used_line_level_ids, $supplierPriceEntries, $return_messages, $flowId, $parsedHeader);
			if ($res['res'] < 0) {
				return $res;  // Return the full result array because it may contain additional information like actioncode, actionurl...
			}

			$create_deposit_line = 0;
			$fk_remise_for_deposit = 0;
			// --------------------------------------------------
			// Loop on linked documents at document level
			// --------------------------------------------------
			if (!empty($parsedHeader['invoiceRefDocs']) && is_array($parsedHeader['invoiceRefDocs'])) {
				foreach ($parsedHeader['invoiceRefDocs'] as $doc) {
					$refDoc = $doc['IssuerAssignedID'] ?? null;
					$dateDoc = $doc['FormattedIssueDateTime'] ?? null;

					$linkedObjectId = SupplierInvoiceHelper::findIdByRef($refDoc, (int) $socId);
					if ($linkedObjectId < 0) {
						return SupplierInvoiceHelper::refLookupPostponedResult($linkedObjectId, $refDoc, 'required by received document ' . ($parsedHeader['documentno'] ?? ''), (int) $socId, (string) ($parsedHeader['documentno'] ?? ''));
					}
					if ($linkedObjectId == 0) {
						// The pre-check above already adjudicated every reference, so this is only reached if
						// one disappeared in between. Answering the same way keeps a bare failure - which
						// syncFlows() turns into "Aborting synchronization" - out of the post-creation path.
						$postpone = $this->resolveMissingReferencedDocument($refDoc, $parsedHeader, (int) $socId, 'required by received document', $return_messages, false);
						if ($postpone !== null) {
							return $postpone;
						}
						continue;
					}

					// Fetch Object
					$linkedObject = new FactureFournisseur($db);
					$resFetchLinkedObject = $linkedObject->fetch($linkedObjectId);
					if ($resFetchLinkedObject > 0) {
						// --------------------------------------------------
						// Deposit handling
						// --------------------------------------------------
						// The source of a credit note or of a replacement is the invoice it corrects: a deposit
						// named there is credited, not deducted, and a deposit line would count it twice.
						$isCorrectedSource = in_array((int) $supplierInvoice->type, array(FactureFournisseur::TYPE_CREDIT_NOTE, FactureFournisseur::TYPE_REPLACEMENT))
							&& (int) $supplierInvoice->fk_facture_source == (int) $linkedObjectId;
						if ($linkedObject->type == FactureFournisseur::TYPE_DEPOSIT && !$isCorrectedSource) {
							$create_deposit_line = 1;

							$depositDiscountRes = $this->getOrCreateDepositDiscount($linkedObject);
							if ($depositDiscountRes['res'] < 0) {
								return $depositDiscountRes;
							}
							$fk_remise_for_deposit = $depositDiscountRes['fkRemise'];

							// After creating the discount for the deposit, we create a line in the invoice to link it to the deposit
							if ($create_deposit_line && !empty($fk_remise_for_deposit)) {
								if (!in_array($fk_remise_for_deposit, $remise_already_used_line_level_ids)) { // If the discount for deposit is not already used at line level we link it to the invoice, otherwise it is already linked at line level so we skip to avoid duplicates
									$currentSupplierInvoice = new FactureFournisseur($db);
									$currentSupplierInvoice->fetch($supplierInvoiceId);
									$result = $currentSupplierInvoice->insert_discount($fk_remise_for_deposit);
									if ($result < 0) {
										return ['res' => -1, 'message' => 'Failed to link discount for deposit to supplier invoice: ' . $currentSupplierInvoice->error];
									} else {
										dol_syslog('Deposit line linked to supplier invoice with line id: ' . $result);
									}
								}
							}
						}

						// Other linked document handling can be implemented here based on the type of the linked document for example credit note etc...
					} else {
						// Reached only when fetch() failed on an id findIdByRef() did return, so the reference
						// was matched and it is the loading that went wrong: saying "not found" here sent the
						// reader looking for a missing invoice that is in fact there.
						return SupplierInvoiceHelper::refLookupPostponedResult(-1, $refDoc, 'required by received document ' . ($parsedHeader['documentno'] ?? '') . ', matches supplier invoice id ' . ((int) $linkedObjectId) . ' but that invoice could not be loaded', (int) $socId, (string) ($parsedHeader['documentno'] ?? ''));
					}
				}
			}

			// Update thirdparty as a supplier if not already the case
			if ($supplier->fournisseur != 1) {
				$supplier->fournisseur = 1;
				$supplier->code_fournisseur = 'auto';
				// Flagging a vendor must not rewrite its extrafields, or a mandatory one left empty
				// makes update() refuse the whole record. See _syncOrCreateThirdpartyFromEInvoiceSeller().
				$supplier->array_options = array();
				$supplier->update($supplier->id, $user);
			}

			// Insert global discounts (allowances) as lines in this supplier invoice
			if (!empty($globalDiscountIds)) {
				foreach ($globalDiscountIds as $fk_remise_except) {
					$currentSupplierInvoice = new FactureFournisseur($db);
					$currentSupplierInvoice->fetch($supplierInvoiceId);
					$result = $currentSupplierInvoice->insert_discount($fk_remise_except);
					if ($result < 0) {
						return ['res' => -1, 'message' => 'Failed to insert global discount into supplier invoice: ' . $currentSupplierInvoice->error];
					} else {
						dol_syslog('Global discount inserted into supplier invoice with line id: ' . $result);
					}
				}
			}

			// Insert document level charges (BG-21) as lines of this supplier invoice
			if (!empty($parsedHeader['headerAllowancesCharges'])) {
				$chargeRes = $this->createHeaderChargeLines($supplierInvoiceId, $parsedHeader['headerAllowancesCharges'], $return_messages, SupplierInvoiceHelper::announcedTotalTtc($parsedHeader));
				if ($chargeRes['res'] < 0) {
					return $chargeRes;
				}
			}

			// Carry BT-114 as a line of the invoice, so that it totals what is due (issue #994)
			$roundingRes = $this->createRoundingLine($supplierInvoiceId, $parsedHeader, $return_messages);
			if ($roundingRes['res'] < 0) {
				return $roundingRes;
			}

			// Every line of the invoice exists now, so its totals can be confronted with the ones the
			// document announces (issue #781).
			$this->alignInvoiceTotalsWithDocument($supplierInvoiceId, $parsedHeader, $return_messages, $lineTotalContradiction);

			// Create or update supplier prices for imported products
			if (!empty($supplierPriceEntries)) {
				require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.product.class.php';
				foreach ($supplierPriceEntries as $entry) {
					$productFourn = new ProductFournisseur($db);
					$productFourn->id = $entry['productId'];
					$result = $productFourn->update_buyprice(
						1,                    // qty min
						$entry['unitPrice'],  // prix unitaire HT
						$user,
						'HT',
						$supplier,
						0,                    // availability
						$entry['refFourn'],   // ref fournisseur
						$entry['tvaTx']
					);
					if ($result < 0) {
						dol_syslog(__METHOD__ . ' Failed to create supplier price for product id=' . $entry['productId'] . ': ' . $productFourn->error, LOG_WARNING);
					} else {
						dol_syslog(__METHOD__ . ' Supplier price created/updated for product id=' . $entry['productId'], LOG_DEBUG);
					}
				}
			}

			// Set import_key
			$sql = 'UPDATE ' . MAIN_DB_PREFIX . "facture_fourn SET import_key = '" . $db->escape($supplierInvoice->import_key) . "'";
			$sql .= " WHERE rowid = " . ((int) $supplierInvoiceId);
			$db->query($sql);

			// Add entry in einvoicing_extlinks table to mark that this supplier invoice is imported from PDP
			$einvoicing->insertOrUpdateExtLink($supplierInvoiceId, $supplierInvoice->element, $flowId);

			dol_syslog(__METHOD__ . ' New supplier invoice created or updated (ID: ' . $supplierInvoiceId . ')');

			$return_messages[] = 'Supplier Invoice created or updated with ID: ' . $supplierInvoiceId;


			// The files of the previous import go, whatever they were named after: the files attached by
			// hand stay. What this import writes comes right after.
			if ($rebuildId > 0) {
				$this->deleteImportedFilesOfSupplierInvoice($supplierInvoice);
			}

			// The files the issuer embedded become attached files of the invoice: nothing here ever read
			// a binary back out of a received document, so they arrived and were lost (issue #980).
			$this->storeEmbeddedAttachments($supplierInvoice, $sourceXml, $file, $tempFile, $return_messages);

			// Save original invoice in supplier invoice attachments
			if ($tempFile && file_exists($tempFile)) {
				$res = $this->saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $tempFile);

				if ($res['res'] < 0) {
					$return_messages[] = 'Failed to save Einvoice file as attachment: ' . $res['message'];
				} else {
					$return_messages[] = 'Einvoice file saved as attachment';
				}
			} else {
				dol_syslog("Temporary 'converted pdf file' not found for attachment", LOG_ERR);
			}


			// Save readable view file in supplier invoice attachments
			if ($readableViewFile && $tempFileReadableView && file_exists($tempFileReadableView)) {
				$readablefileext = 'pdf';	// Usually the extension of file for the readable version is PDF
				$res = $this->saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $tempFileReadableView, getDolGlobalString('EINVOICING_PDP', 'PDP'), $readablefileext);

				if ($res['res'] < 0) {
					$return_messages[] = 'Failed to save readable view file as attachment: ' . $res['message'];
				} else {
					$return_messages[] = 'Readable view file saved as attachment';
				}
			} else {
				dol_syslog("Temporary 'readable pdf file' not found for attachment", LOG_ERR);
			}

			$this->saveOtherReceivedFormats($supplierInvoice, $otherFormats, $return_messages);

			return ['res' => $supplierInvoiceId, 'message' => implode("\n", $return_messages), 'xml_data' => $sourceXml, 'created' => 1];
		}
	}


	/**
	 * Load the VAT dictionary of the seller once for all lines of an imported invoice.
	 *
	 * @param	FactureFournisseur	$supplierInvoice	Supplier invoice being imported
	 * @return	array<int,array{rowid:int,code:string,txtva:float|string,type_vat:int,use_default:int,nprtva:int,einvoice_vatex:string}>	Active VAT rows of the seller country
	 */
	protected function loadImportVatDictionary(FactureFournisseur $supplierInvoice): array
	{
		if (empty($supplierInvoice->thirdparty) && $supplierInvoice->socid > 0) {	// @phpstan-ignore empty.property, booleanAnd.alwaysFalse (Dolibarr 18 documents $thirdparty as always set, it stays empty until fetch_thirdparty())
			$supplierInvoice->fetch_thirdparty();
		}
		if (empty($supplierInvoice->thirdparty)) {
			return array();
		}

		$countryCode = trim((string) $supplierInvoice->thirdparty->country_code);
		if (dol_strlen($countryCode) != 2 && !empty($supplierInvoice->thirdparty->country_id)) {
			$countryCode = trim((string) dol_getIdFromCode($this->db, (string) ((int) $supplierInvoice->thirdparty->country_id), 'c_country', 'rowid', 'code'));
		}
		if (dol_strlen($countryCode) != 2) {
			return array();
		}

		require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php'; // @phpstan-ignore requireOnce.fileNotFound
		$form = new Form($this->db);
		$result = $form->load_cache_vatrates("'".$this->db->escape($countryCode)."'");
		if ($result < 0) {
			dol_syslog(__METHOD__.' Failed to load VAT dictionary for country '.$countryCode.': '.$form->error, LOG_WARNING);
			return array();
		}

		$rows = array();
		foreach ($form->cache_vatrates as $row) {
			$rows[] = array(
				'rowid' => (int) ($row['rowid'] ?? 0),
				'code' => trim((string) ($row['code'] ?? '')),
				'txtva' => $row['txtva'] ?? 0,
				'type_vat' => (int) ($row['type_vat'] ?? 0),
				'use_default' => (int) ($row['use_default'] ?? 0),
				'nprtva' => (int) ($row['nprtva'] ?? 0),
				'einvoice_vatex' => trim((string) ($row['einvoice_vatex'] ?? '')),
			);
		}

		return $rows;
	}

	/**
	 * Resolve the dictionary code by rate, VAT type and optional VATEX, without using the CII category.
	 *
	 * @param	array<string,mixed>	$parsedLine		Parsed CII line
	 * @param	array<int,array{rowid:int,code:string,txtva:float|string,type_vat:int,use_default:int,nprtva:int,einvoice_vatex:string}>	$vatDictionary	Active VAT rows of the seller country
	 * @return	string							Dictionary code, or '' when no unambiguous row matches
	 */
	protected function resolveImportedVatSrcCode(array $parsedLine, array $vatDictionary): string
	{
		$rate = (float) ($parsedLine['rateApplicablePercent'] ?? 0);
		$vatex = dol_strtoupper(trim((string) ($parsedLine['ExemptionReasonCode'] ?? '')));
		$candidates = array();

		foreach ($vatDictionary as $row) {
			if (abs((float) $row['txtva'] - $rate) > 0.00001 || !in_array($row['type_vat'], array(0, 2), true)) {
				continue;
			}
			$candidates[] = $row;
		}

		if ($vatex !== '') {
			$matchingVatex = array();
			foreach ($candidates as $row) {
				$rowVatex = dol_strtoupper($row['einvoice_vatex']);
				if ($rowVatex === '') {
					$constant = 'MAIN_VAT_EXEMPTION_CODE_FOR_'.price2num($rate, 2).'_'.dol_strtoupper($row['code']);
					$rowVatex = dol_strtoupper(getDolGlobalString($constant));
				}
				if ($rowVatex === $vatex) {
					$matchingVatex[] = $row;
				}
			}
			$candidates = $matchingVatex;
			if (count($candidates) === 1) {
				return $candidates[0]['code'];
			}

			return '';
		}

		if (count($candidates) === 1) {
			return $candidates[0]['code'];
		}

		return '';
	}


	/**
	 * Add lines to a supplier invoice from e-invoice parsed lines
	 *
	 * @param 	FactureFournisseur 	$supplierInvoice						The supplier invoice to add lines on
	 * @param 	array 				$parsedLines							The parsed lines data (previously extracted from e-invoice)
	 * @param 	array 				$remise_already_used_line_level_ids		The list of ids for remise already used
	 * @param 	array 				$supplierPriceEntries					The list of entries for supplier prices
	 * @param 	array 				$return_messages						The list of return messages to complete if necessary
	 * @param 	string 				$flowId									The concerned flowId
	 * @param 	array<string,mixed>	$parsedHeader							The parsed header, for the amount the document declares already paid
	 * @return 	array{res:int,message?:string,postponeflow?:int,actioncode?:string|null,actionurl?:string|null,action?:string|null,actiondata?:array<string,mixed>|string|null,businessmessage?:string}	Returns array with 'res' (1 on success, 0 already exists, -1 on failure) with a 'message' and additional data about the action. 'postponeflow' marks a failure that stored nothing, so the batch may go on and the flow be retried later.
	 */
	public function createSupplierInvoiceLinesFromSource(&$supplierInvoice, $parsedLines, &$remise_already_used_line_level_ids, &$supplierPriceEntries, &$return_messages, $flowId = '', array $parsedHeader = array()): array
	{
		global $db, $langs;

		// Whether this supplier's line charges (BG-28) are folded into the product line's description
		// instead of imported as a Dolibarr line of their own (community decision, issue #969). Resolved
		// once: every line of the invoice follows the same choice.
		$einvoicing = new EInvoicing($db);
		$mergeLineCharges = $einvoicing->shouldMergeLineChargesIntoDescription((int) $supplierInvoice->socid);
		$vatDictionary = $this->loadImportVatDictionary($supplierInvoice);

		// Add invoice lines
		foreach ($parsedLines as $parsedLine) {
			// Add supplier ID to line for later use in product sync
			$parsedLine['supplierId'] = $supplierInvoice->socid;
			// Billing framework (BT-23): tells which default of the vendor a line with no product falls back on
			$parsedLine['businessProcessId'] = (string) ($parsedHeader['businessProcessId'] ?? '');

			$is_deposit_line = 0;
			$fk_remise = 0;
			// --------------------------------------------------
			// Loop on linked documents at line level
			// --------------------------------------------------
			if (!empty($parsedLine['additionalRefDocs']) && is_array($parsedLine['additionalRefDocs'])) {
				foreach ($parsedLine['additionalRefDocs'] as $refDoc) {
					$lineRefDocId = $refDoc['IssuerAssignedID'] ?? null;
					$lineRefDocType = $refDoc['typeCode'] ?? null;
					$lineRefDocDate = $refDoc['issueDate'] ?? null;

					// An entry carrying no identifier references nothing, and findIdByRef() answers 0 for it
					// like it does for an identifier it cannot find - which would report it, or postpone the
					// flow for good when the document declares an amount already paid. Taken from PR #897.
					if (trim((string) $lineRefDocId) === '') {
						continue;
					}

					$linkedObjectId = SupplierInvoiceHelper::findIdByRef($lineRefDocId, (int) $parsedLine['supplierId']);
					if ($linkedObjectId < 0) {
						return ['res' => -1, 'message' => SupplierInvoiceHelper::refLookupErrorMessage($linkedObjectId, $lineRefDocId, 'linked to line ' . $parsedLine['lineid'])];
					}
					if ($linkedObjectId == 0) {
						// BT-128-1 is the issuer saying, about this very reference, that it is written in an
						// identification scheme of its own: what the line bills - a phone number, a meter, a
						// subscription - and not a document. There is then nothing to look for, and nothing
						// to report: telecom and utility issuers put one on every line. The lookup ran first
						// either way, because UNTDID 1153 also holds documentary codes (IV, ON, CT, AFL) and
						// a qualified reference that does match an invoice is linked like any other.
						if (!empty($refDoc['referenceTypeCode'])) {
							continue;
						}

						// Unqualified, and the document declares a deposit still to attach (either via BT-113 or via
						// an explicit EXT-FR-FE-BG-06 deposit reference TypeCode 386 on a non-already-paid framework):
						// stepping over it would import an invoice short of its deduction. The flow is postponed.
						$framework = strtoupper(trim((string) ($parsedHeader['businessProcessId'] ?? '')));
						$isAlreadyPaidFramework = in_array($framework, array('B2', 'S2', 'M2'), true);
						if ($this->depositAnnouncedByDocument($parsedHeader) > 0 || ((string) $lineRefDocType === '386' && !$isAlreadyPaidFramework)) {
							return $this->postponeForMissingLineDocument((string) $lineRefDocId, (string) $parsedLine['lineid'], (int) $parsedLine['supplierId'], $parsedHeader);
						}

						// Unqualified and nothing declared paid: a contract number, an order number. Stepped
						// over, and reported so the operator knows the document carried it.
						$return_messages[] = 'Document "' . dol_escape_htmltag((string) $lineRefDocId) . '" referenced by line ' . dol_escape_htmltag((string) $parsedLine['lineid']) . ' matches no supplier invoice in Dolibarr and was stepped over: the invoice is imported without it.';
						continue;
						// TODO: Add a check before sending a final invoice after deposit to ensure that the deposit invoice has been properly sent to the PDP and successfully received.
					}

					// Load linked supplier invoice
					$linkedObject = new FactureFournisseur($db);
					$resFetchLinkedObject = $linkedObject->fetch($linkedObjectId);
					if ($resFetchLinkedObject > 0) {
						/*
						 * Deposit handling: deposits may be referenced at document level or at line level.
						 * At line level, we create the discount before creating the invoice line, so it can be linked later.
						 * If the same deposit appears both at line and document level, line-level handling takes priority to
						 * avoid duplicates. If it exists only at document level, the discount line is created after all lines.
						 */
						if ($linkedObject->type == FactureFournisseur::TYPE_DEPOSIT) {
							$is_deposit_line = 1;

							$expectedTvaTx = isset($parsedLine['rateApplicablePercent']) ? (float) $parsedLine['rateApplicablePercent'] : null;
							$depositDiscountRes = $this->getOrCreateDepositDiscount($linkedObject, $expectedTvaTx, $remise_already_used_line_level_ids);
							if ($depositDiscountRes['res'] < 0) {
								return $depositDiscountRes;
							}
							$fk_remise = $depositDiscountRes['fkRemise'];
						}

						/*
						 * --------------------------------------------------
						 * Other linked document types
						 * --------------------------------------------------
						 * Additional logic may be added here for other
						 * document types such as credit notes, etc.
						 */
					} else {
						return ['res' => -1, 'message' => 'Document : ' . dol_escape_htmltag((string) $lineRefDocId) . ' linked to line ' . dol_escape_htmltag((string) $parsedLine['lineid']) . ' not found in Dolibarr'];
					}
				}
			}

			$productId = 0;
			$productMatchType = '';
			if (!$is_deposit_line) {
				// Sync or create product
				$res = $this->_findOrCreateProductFromEinvoiceLine($parsedLine, $flowId);

				$return_messages[] = $res['message'];
				if ($res['res'] < 0) {
					return [
						'res' => -1,
						'message' => 'Product sync or creation error: ' . implode("<br>\n", $return_messages),
						'actioncode' => $res['actioncode'] ?? '',
						'actionurl' => $res['actionurl'] ?? '',
						'action' => $res['action'] ?? null,
						'actiondata' => $res['actiondata'] ?? '',
						'allactiondata' => $res['allactiondata'] ?? array(),
						'businessmessage' => $res['businessmessage'] ?? ''
					];
				}
				$productId = $res['res'];
				$productMatchType = (string) ($res['matchtype'] ?? '');

				// Collect supplier price data to be created after invoice is saved.
				// Not for a default routing product: it is a catch-all, so gluing the vendor reference of
				// the line onto it would make every next invoice match it instead of the real product.
				if ($productId > 0 && $productMatchType != 'defaultrouting' && trim((string) ($parsedLine['prodsellerid'] ?? '')) !== '') {
					$supplierPriceEntries[] = [
						'productId' => $productId,
						'unitPrice' => $this->resolveLineUnitPrice($parsedLine),
						'refFourn'  => (string) $parsedLine['prodsellerid'],
						'tvaTx'     => (float) ($parsedLine['rateApplicablePercent'] ?? 0),
					];
				}
			}


			// Add line to invoice
			$line = new SupplierInvoiceLine($db);
			// Supplier's product reference (BT-155 SellerAssignedID) -> shown as "Ref. fournisseur" on the line.
			if (trim((string) ($parsedLine['prodsellerid'] ?? '')) !== '') {
				$line->ref_supplier = trim((string) $parsedLine['prodsellerid']);
			}
			if (!empty($productId)) {
				$line->fk_product = $productId;
				$line->desc = $this->resolveLineDescription($parsedLine);
			} elseif (!$is_deposit_line) {
				$line->desc = $this->resolveLineDescription($parsedLine);
			}
			if ($is_deposit_line && !empty($fk_remise)) {
				$line->fk_remise_except = $fk_remise;
				$line->info_bits = 2;
				$line->desc = '(DEPOSIT)';
				$line->rang = -1;

				$remise_already_used_line_level_ids[] = $fk_remise;
			}
			// handle line-level discount if exists and update amounts
			if (!empty($parsedLine['lineAllowances'])) {
				$discount = $this->resolveLineDiscountPercent($parsedLine['lineAllowances'], $parsedLine['lineTotalAmount']);
				if ($discount !== false) {
					$line->remise_percent = $discount['percent'];
					if (!empty($parsedLine['billedquantity'])) {
						$line->subprice = round($discount['priceWithoutDiscount'] / $parsedLine['billedquantity'], 8);
					} else {
						// Avoid a fatal DivisionByZeroError on a zero/empty billed quantity (e.g. a free
						// sample line): keep the discount percent, let subprice fall back to the line unit price below.
						dol_syslog(get_class($this) . '::doCreateSupplierInvoiceFromSource line ' . ($parsedLine['lineid'] ?? '?') . ' has a discount but billedquantity is zero/empty, skipping subprice adjustment', LOG_WARNING);
					}
				}
			}
			$line->qty = (float) $parsedLine['billedquantity'];
			$line->subprice = $line->subprice ?? $this->resolveLineUnitPrice($parsedLine);
			$line->tva_tx = (float) $parsedLine['rateApplicablePercent'];
			$line->vat_src_code = $this->resolveImportedVatSrcCode($parsedLine, $vatDictionary);
			$line->total_ht = (float) $parsedLine['lineTotalAmount'];
			$line->total_tva = $parsedLine['calculatedAmount'] ?? 0;
			$line->total_ttc = $parsedLine['lineTotalAmount'] + ($parsedLine['calculatedAmount'] ?? 0);

			// The three properties just set are not what reaches the database: updateline() recomputes the totals
			// from quantity, unit price and discount, so BT-131 is read and then dropped. A deposit line is left
			// alone: its amount comes from the discount created out of the deposit invoice.
			if (!$is_deposit_line) {
				$amounts = $this->resolveLineAmounts($parsedLine, (float) $line->qty, (float) $line->subprice, (float) $line->remise_percent, $mergeLineCharges);
				$line->qty = $amounts['qty'];
				$line->subprice = $amounts['subprice'];
				$line->remise_percent = $amounts['remise_percent'];
				if ($amounts['warning'] !== '') {
					$return_messages[] = $amounts['warning'];
					dol_syslog(get_class($this) . '::createSupplierInvoiceLinesFromSource ' . $amounts['warning'], LOG_WARNING);
				}
			}

			// Billing period of the line (BT-134 / BT-135). The two dates were read from the document and
			// then went nowhere: createSupplierInvoiceLinesIntoDatabase() has always handed
			// $line->date_start / ->date_end to updateline(), but nothing ever set them, so a service line
			// billed over a period arrived without one (issue #576). See resolveLinePeriod().
			$linePeriod = $this->resolveLinePeriod($parsedLine);
			if ($linePeriod['start'] !== null) {
				$line->date_start = $linePeriod['start'];
			}
			if ($linePeriod['end'] !== null) {
				$line->date_end = $linePeriod['end'];
			}

			// An invoice line charge (BG-28) is part of BT-131 but has no room in a Dolibarr line, which
			// holds a quantity, a unit price and a discount and nothing else. By default it follows its
			// line, the way it would be keyed in by hand, so the unit price stored stays the one the
			// document gives (BT-146) and the two together are worth what BT-131 announces (issue #735).
			// EINVOICING_MERGE_LINE_CHARGES_INTO_DESCRIPTION folds it into the line's own description
			// instead (community decision, issue #969): resolveLineAmounts() was told above to total the
			// line at the full BT-131, charges included, so there is nothing left to carry on a line of
			// its own.
			if ($mergeLineCharges && !$is_deposit_line) {
				$chargesDescription = $this->buildLineChargesDescription($parsedLine);
				if ($chargesDescription !== '') {
					$line->desc = trim(dol_concatdesc($line->desc, $chargesDescription));
				}
			}

			$supplierInvoice->lines[] = $line;

			if (!$mergeLineCharges) {
				foreach ($this->buildLineChargeLines($parsedLine) as $chargeLine) {
					$chargeLine->vat_src_code = $line->vat_src_code;
					$supplierInvoice->lines[] = $chargeLine;
				}
			}
		}

		$announcedTtc = SupplierInvoiceHelper::announcedTotalTtc($parsedHeader);
		if (!$this->createSupplierInvoiceLinesIntoDatabase($supplierInvoice, $announcedTtc)) {
			return [
				'res' => -1,
				'message' => 'Supplier invoice line creation error',
				'actioncode' => $res['actioncode'] ?? '',
				'actionurl' => $res['actionurl'] ?? '',
				'action' => $res['action'] ?? null,
				'actiondata' => $res['actiondata'] ?? ''
			];
		}

		// A credit note carrying an amount the buyer owes is one Dolibarr would not build: say it was kept as sent.
		if ((int) $supplierInvoice->type === FactureFournisseur::TYPE_CREDIT_NOTE) {
			$documentSign = SupplierInvoiceHelper::documentSign($supplierInvoice, $announcedTtc);
			foreach ($supplierInvoice->lines as $line) {
				if (empty($line->fk_remise_except) && SupplierInvoiceHelper::creditNoteLineSign($line, $documentSign) > 0) {
					$langs->load('einvoicing@einvoicing');
					$return_messages[] = $langs->trans('EInvoiceImportCreditNoteKeptAsReceived', dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')));
					break;
				}
			}
		}

		return ['res' => 1];
	}
	/**
	 * Postpone the flow because a line points at an invoice this Dolibarr does not hold while the document
	 * declares an amount already paid.
	 *
	 * Nothing has been committed - syncFlow() rolls its transaction back - so the flow stays pending and the
	 * next synchronization takes it again, which is how the same case is already handled at document level
	 * (BG-3, LINKED_INVOICE_NOT_FOUND). The batch carries on: the flows behind this one are not stalled.
	 *
	 * @param	string					$lineRefDocId	The reference the line carries (BT-128)
	 * @param	string					$lineId			The line it was read on
	 * @param	int						$socId			The supplier of the invoice being imported
	 * @param	array<string,mixed>		$parsedHeader	The parsed header of the received document
	 * @return	array{res:int,message:string,postponeflow:int,actioncode:string,actionurl:string,action:string,actiondata:array<string,mixed>,businessmessage:string}	The postponed result
	 */
	protected function postponeForMissingLineDocument($lineRefDocId, $lineId, $socId, array $parsedHeader): array
	{
		$documentno = (string) ($parsedHeader['documentno'] ?? '');
		$notice = $this->missingReferencedInvoiceNotice((string) $lineRefDocId, (int) $socId, $parsedHeader, false);

		return array(
			'res' => -1,
			'postponeflow' => 1,
			'message' => 'Document ' . dol_escape_htmltag($lineRefDocId) . ', referenced by line ' . dol_escape_htmltag($lineId) . ' of received document ' . dol_escape_htmltag($documentno) . ', was not found in Dolibarr while the document declares an amount already paid',
			'actioncode' => 'LINKED_INVOICE_NOT_FOUND',
			'actionurl' => 'none',
			'actiondata' => array('supplierref' => $lineRefDocId, 'linkedref' => $documentno, 'socid' => $socId),
			'action' => $notice['action'],
			'businessmessage' => $notice['businessmessage'],
		);
	}



	/* =====================================================================================
	 XML parsing methods
	======================================================================================== */
	/**
	 * Make a received XML parsable when an emitter or an access point stacked several XML declarations.
	 *
	 * Some documents arrive as "<?xml ...?>\n" + BOM + "<?xml ...?><rsm:CrossIndustryInvoice>": a declaration
	 * is only legal at the very start, so libxml refuses the whole document and every field reads as empty.
	 * Only the leading declarations and BOMs are dropped, the last declaration is kept.
	 *
	 * @param  string $xml Received XML
	 * @return string      XML with at most one declaration, at the start
	 */
	protected static function stripStrayXmlDeclarations($xml)
	{
		$bom = "\xEF\xBB\xBF";
		$xml = ltrim($xml, $bom . " \t\r\n");
		if (!preg_match('/^(<\?xml\b[^>]*\?>)((?:\s|\xEF\xBB\xBF)*<\?xml\b[^>]*\?>)+/', $xml)) {
			return $xml;
		}
		// Keep the last declaration: it is the emitter's own, so its encoding is the one that is true.
		return preg_replace('/^(?:<\?xml\b[^>]*\?>(?:\s|\xEF\xBB\xBF)*)+(?=<\?xml\b)/', '', $xml) ?? $xml;
	}

	/**
	 * Initialise DOMDocument + DOMXPath with the three CII namespaces.
	 *
	 * @param string $xml XML string to parse
	 * @return array{0:\DOMDocument, 1:\DOMXPath}
	 */
	private function initXPath($xml)
	{
		// Every received document goes through the loader: a DOCTYPE is refused (entity expansion
		// can exhaust the synchronization) and the parse never opens a network connection.
		$doc = ReceivedXmlLoader::loadString(self::stripStrayXmlDeclarations($xml), __METHOD__);

		$xpath = new \DOMXPath($doc);
		$xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
		$xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
		$xpath->registerNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');
		// qdt is used by some date paths (e.g. ram:FormattedIssueDateTime/qdt:DateTimeString); without it those xpath queries return empty.
		$xpath->registerNamespace('qdt', 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100');

		return [$doc, $xpath];
	}

	/**
	 * Extract a single scalar value from an XPath expression.
	 *
	 * Supports attribute extraction: expressions ending with /@attrName.
	 *
	 * @param \DOMXPath    $xpath 			XPath
	 * @param string       $expr         	XPath expression or 'NA'
	 * @param \DOMNode|null $contextNode	Optional context node for relative XPath queries
	 * @return string|null
	 */
	private function getXPathValue($xpath, $expr, $contextNode = null)
	{
		if ($expr === 'NA' || empty($expr))
			return null;

		$nodes = $xpath->query($expr, $contextNode);
		if (!$nodes || $nodes->length === 0)
			return null;

		$node = $nodes->item(0);
		$value = trim($node->nodeValue);
		return $value !== '' ? $value : null;
	}

	/**
	 * Extract attribute-keyed pairs from repeating elements.
	 *
	 * Example: ram:GlobalID[@schemeID="0225"] → ['0225' => '000000002']
	 * Example: ram:SpecifiedTaxRegistration/ram:ID → ['VA' => 'FR12345']
	 *
	 * @param \DOMXPath    $xpath 			XPath
	 * @param string       $expr         	XPath pointing to the element (not the attribute)
	 * @param string       $attrName     	Name of the attribute used as key (default: 'schemeID')
	 * @param \DOMNode|null $contextNode	Optional context node for relative XPath queries
	 * @return array<string,string>
	 */
	private function getXPathAttrPairs($xpath, $expr, $attrName = 'schemeID', $contextNode = null)
	{
		if ($expr === 'NA' || empty($expr))
			return [];

		$nodes = $xpath->query($expr, $contextNode);
		$result = [];
		if ($nodes) {
			foreach ($nodes as $node) {
				$key = $node->getAttribute($attrName);
				$value = trim($node->nodeValue);
				if ($value !== '') {
					$result[$key !== '' ? $key : count($result)] = $value;
				}
			}
		}
		return $result;
	}

	/**
	 * Normalise any CII date string to YYYY-MM-DD.
	 *
	 * Accepts:
	 *   - YYYYMMDD  	=> 2025-06-30
	 *   - YYYY-MM-DD 	=> 2025-06-30
	 *   - YYYYMMDDHHmm => 2025-06-30  (date part only)
	 *
	 * @param  string|null 	$raw	Raw date string
	 * @return string|null  YYYY-MM-DD or null if input is null/empty/unparsable
	 */
	private function normDate($raw)
	{
		if ($raw === null || trim($raw) === '')
			return null;
		$raw = trim($raw);

		// YYYY-MM-DD — already the target format
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}

		// YYYYMMDD or YYYYMMDDHHmm — extract date part then format
		if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $raw, $m)) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}

		return $raw; // unknown format — pass through unchanged
	}

	/**
	 * Cast a string amount to float, or null if empty / not numeric.
	 *
	 *  @param string|null $v Input string, e.g. "1234.56" or "1 234,56"
	 *  @return float|null Parsed float or null
	 */
	private function toFloat($v)
	{
		if ($v === null || $v === '')
			return null;
		$v = str_replace(',', '.', trim($v));
		return is_numeric($v) ? (float) $v : null;
	}

	/**
	 * Unit price a received line must carry in Dolibarr: BT-146 brought back to a single unit.
	 *
	 * BT-146 is the price of BT-149 units (the item price base quantity) while a Dolibarr line holds the price of
	 * one unit, so BT-149 has to be folded into the price at import (issues #777 and #778). BT-149 is optional and
	 * means one when absent. The division is left unrounded: calcul_price_total() rounds only the pu_ht copy it
	 * stores, so a price below the display precision still totals what the document announces.
	 *
	 * @param	array<string,mixed>		$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	float									Price of a single unit, to hand to updateline()
	 */
	public function resolveLineUnitPrice(array $parsedLine)
	{
		$netPrice = (float) ($parsedLine['netpriceamount'] ?? 0);
		$baseQuantity = (float) ($parsedLine['netpricebasisquantity'] ?? 0);

		if ($baseQuantity <= 0 || $baseQuantity == 1.0) {
			return $netPrice;
		}

		return $netPrice / $baseQuantity;
	}

	/**
	 * Decide the quantity, unit price and discount a received line must carry in Dolibarr.
	 *
	 * updateline() recomputes the totals from those three, so BT-131 is never stored as such. A line that is not a
	 * DETAIL item (BT-X-8) carries no amount and becomes a text line. A regular item whose quantity times price
	 * cannot express BT-131 - zero quantity, zero price, opposite sign - carries BT-131 as a single unit instead
	 * (issues #726 and #772). Any other line whose quantity times price is not BT-131 is imported at BT-131, at
	 * the unit price that totals it (issues #844 and #850), and what was rewritten is reported. The charges of
	 * the line (BG-28) are out of all this by default: they leave on lines of their own. $mergeLineCharges
	 * (issue #969) folds them into this line's own description instead, so this line must total the full
	 * BT-131, charges included, there being no charge line left to carry them.
	 *
	 * @param	array<string,mixed>		$parsedLine			One line as parseInvoiceLines() returns it
	 * @param	float					$qty				Quantity read from the document (BT-129)
	 * @param	float					$subprice			Unit price the caller resolved (BT-146, discount applied)
	 * @param	float					$remisePercent		Discount percent the caller resolved
	 * @param	bool					$mergeLineCharges	True when the line's charges are folded into its description (issue #969), so BT-131 is kept whole here
	 * @return	array{qty:float,subprice:float,remise_percent:float,warning:string}	What to store, and what to report about it
	 */
	protected function resolveLineAmounts(array $parsedLine, $qty, $subprice, $remisePercent, $mergeLineCharges = false)
	{
		$lineid = (string) ($parsedLine['lineid'] ?? '?');

		// A line charge (BG-28) is part of BT-131 but rejoins the invoice as a line of its own (issue #735),
		// so what this line has to total is BT-131 less those charges - unless $mergeLineCharges keeps it
		// on this very line, in which case BT-131 stays whole.
		$charges = $mergeLineCharges ? 0.0 : $this->lineChargeTotal($parsedLine);
		$announced = round((float) ($parsedLine['lineTotalAmount'] ?? 0) - $charges, 2);
		$announcedText = $announced . ($charges == 0.0 ? '' : ' (BT-131 less the charges that leave on their own line)');

		// Whether the document says anything about this line's amount at all, as opposed to $announced
		// being 0.0 either way: BT-131 absent (a free sample or a heading, nothing to reconcile), or BT-131
		// present and entirely absorbed by the line's own charges (a line whose net price is 0.00 once its
		// BG-28 charge is set aside, e.g. a flat fee billed only as a line charge - still an amount to honour).
		// getXPathValue() answers null for an absent element, and the cast loop of parseInvoiceLines() only
		// runs on isset(), so lineTotalAmount stays null when the document never wrote it and turns into a
		// real 0.0 when it did.
		$lineAnnouncesAnAmount = isset($parsedLine['lineTotalAmount']);

		if (!$this->isDetailLine($parsedLine)) {
			return array('qty' => 0.0, 'subprice' => 0.0, 'remise_percent' => 0.0, 'warning' => '');
		}

		$rebuilt = round($qty * $subprice * (1 - ($remisePercent / 100)), 2);

		// The couple (quantity, unit price) cannot carry the announced amount: it rebuilds nothing while an
		// amount is announced, or it rebuilds it upside down. Both sides at 0.0 - a zero quantity whose
		// price is only informative (issue #726) - already agree, and must not be rewritten to that same
		// zero through a warning that has nothing to report. round() always hands back a float here, so the
		// strict comparison reads the same as the loose one it replaces - without it, PHPStan's
		// constant-condition check does not follow two separate round() results past the same 0.0 literal
		// and reports the second comparison as unreachable.
		if ($lineAnnouncesAnAmount && (($rebuilt == 0.0 && $announced !== 0.0) || (($rebuilt > 0) !== ($announced > 0)))) {
			if (empty($qty)) {
				$reason = 'its invoiced quantity (BT-129) is zero or absent, so quantity times unit price rebuilds 0.00';
			} elseif (empty($subprice)) {
				$reason = 'its unit price (BT-146) is zero or absent, so quantity times unit price rebuilds 0.00';
			} elseif ($rebuilt == 0.0) {
				$reason = 'its quantity (BT-129), unit price (BT-146) and discount rebuild 0.00';
			} else {
				$reason = 'its quantity (BT-129) and unit price (BT-146) rebuild ' . $rebuilt . ', of the opposite sign';
			}

			$warning = 'Line ' . $lineid . ' of the received document carries a net amount (BT-131) of ' . $announcedText
				. ' while ' . $reason . '. It was imported as a single unit at that amount, so the total of the invoice matches the document.';

			return array('qty' => 1.0, 'subprice' => $announced, 'remise_percent' => 0.0, 'warning' => $warning);
		}

		// BT-131 is what the line is worth: the totals of the document are summed from it (BR-CO-10, BR-CO-13)
		// and no rule ties it to quantity times price. So a line whose couple rebuilds another amount is imported
		// at the one announced, with the unit price that totals it: the six decimals of a price cannot state it
		// over a large quantity (issue #844), or the issuer simply prices the line elsewhere than it bills it
		// (issue #850). Only a line announcing nothing keeps what its price rebuilds.
		$divisor = $qty * (1 - ($remisePercent / 100));
		// What the price precision explains: the unrounded couple against BT-131, half a unit of the last price
		// decimal per unit plus the half cent BT-131 is rounded to. A wider margin calls a mispriced line consistent.
		$explainedByPriceDecimals = abs($qty * $subprice * (1 - ($remisePercent / 100)) - $announced)
			<= abs($divisor) * 0.5 / pow(10, self::MAX_DECIMALS_UNIT_PRICE) + 0.005;

		$warning = '';
		$refined = false;
		$amountsDiffer = !einvoicingAmountsEqual($rebuilt, $announced);
		if ($lineAnnouncesAnAmount && $amountsDiffer && $divisor != 0.0) {
			$subprice = $announced / $divisor;
			$refined = true;

			$warning = 'Line ' . $lineid . ' of the received document announces a net amount (BT-131) of ' . $announcedText
				. ', while its quantity (BT-129) and unit price (BT-146) rebuild ' . $rebuilt . '. ';

			if ($explainedByPriceDecimals) {
				$warning .= 'That difference is within the ' . self::MAX_DECIMALS_UNIT_PRICE
					. ' decimals a unit price is written with (BR-FR-DEC-03), so the price was refined to '
					. $this->spellOutUnitPrice($subprice) . ' and the line totals the amount announced.';
			} else {
				$warning .= 'The document prices that line elsewhere than it bills it: the line was imported at the amount announced, at a unit price of '
					. $this->spellOutUnitPrice($subprice) . ', so the invoice totals what the document bills.';
			}
		} elseif ($amountsDiffer) {
			$warning = 'Line ' . $lineid . ' of the received document announces a net amount (BT-131) of ' . $announcedText
				. ', but its quantity and unit price rebuild ' . $rebuilt . '. The invoice carries the rebuilt amount.';
		}

		// calcul_price_total() totals the line from the price it is handed, but stores a copy of that price rounded
		// to MAIN_MAX_DECIMALS_UNIT: a price stated per 100 000 (issue #777) or refined above reaches the line as
		// 0.00000. The amount imported is the one announced, but reopening and saving the line would recompute it
		// from the stored price, so say so now rather than let it be found out.
		$stored = (float) price2num($subprice, 'MU');
		$reopened = round($qty * $stored * (1 - ($remisePercent / 100)), 2);
		if (($warning === '' || $refined) && abs($reopened - $announced) > 0.001) {
			$warning = trim($warning . ' Line ' . $lineid . ' of the received document prices a single unit at '
				. $this->spellOutUnitPrice($subprice)
				. ', below the unit price precision of this Dolibarr (MAIN_MAX_DECIMALS_UNIT = '
				. getDolGlobalInt('MAIN_MAX_DECIMALS_UNIT') . '). Its net amount (BT-131) of ' . $announcedText
				. ' is imported as announced, but the unit price is stored as '
				. number_format($stored, getDolGlobalInt('MAIN_MAX_DECIMALS_UNIT'), '.', '')
				. ': editing that line would recompute it to ' . number_format($reopened, 2, '.', '') . '.');
		}

		return array('qty' => $qty, 'subprice' => $subprice, 'remise_percent' => $remisePercent, 'warning' => $warning);
	}


	/**
	 * Total of the charges of a line (BG-28), the part of BT-131 that leaves on a line of its own.
	 *
	 * buildLineChargeLines() gives every charge of the line a Dolibarr line, so the line itself is worth
	 * BT-131 less that total: comparing the whole of BT-131 to what quantity times price rebuilds would
	 * count the charge twice (issue #735).
	 *
	 * @param	array<string,mixed>		$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	float									Sum of the charges of the line, zero when it has none
	 */
	protected function lineChargeTotal(array $parsedLine)
	{
		if (empty($parsedLine['lineAllowances']) || !is_array($parsedLine['lineAllowances'])) {
			return 0.0;
		}

		$total = 0.0;
		foreach ($parsedLine['lineAllowances'] as $allowanceCharge) {
			if (($allowanceCharge['indicator'] ?? '') === 'true') {
				$total += (float) ($allowanceCharge['actualAmount'] ?? 0);
			}
		}

		return $total;
	}


	/**
	 * Write a unit price out in full, for a message a human reads.
	 *
	 * PHP writes a price of that size as 1.34195E-6, which reads as a typo, and price() would round it away.
	 *
	 * @param	float	$subprice	Unit price to spell out
	 * @return	string				The same price, in plain digits
	 */
	private function spellOutUnitPrice($subprice)
	{
		return rtrim(rtrim(number_format($subprice, 12, '.', ''), '0'), '.');
	}


	/**
	 * Tell whether a parsed line is a regular invoice item, the only kind that carries an amount.
	 *
	 * The EXTENDED profile adds the BT-X-8 subtype on ram:LineStatusReasonCode. BR-FREXT-BR-22 requires the
	 * invoiced quantity (BT-129) only when it is DETAIL or absent, and BR-FREXT-CO-10 sums BT-131 into BT-106 over
	 * those same lines only. The predicate below is that XPath; an absent code means a regular item.
	 *
	 * @param	array<string,mixed>		$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	bool									True for a regular item, false for a line that carries no amount
	 */
	protected function isDetailLine(array $parsedLine)
	{
		$reason = trim((string) ($parsedLine['linestatusreasoncode'] ?? ''));

		return $reason === '' || strtoupper($reason) === 'DETAIL';
	}


	/**
	 * Description of a received line: the item name (BT-153), then its description (BT-154) unless it repeats the name.
	 *
	 * @param	array<string,mixed>		$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	string
	 */
	private function resolveLineDescription(array $parsedLine)
	{
		$name = trim((string) ($parsedLine['prodname'] ?? ''));
		$description = trim((string) ($parsedLine['proddesc'] ?? ''));

		if ($description === $name) {
			return $name;
		}

		return dol_concatdesc($name, $description);
	}

	/**
	 * Lines of a received document that has none (MINIMUM and BASIC WL profiles): one per VAT rate of its breakdown (BG-23).
	 * BT-116 includes the document level allowances and charges, already imported as lines of their own: they are taken out.
	 *
	 * @param	array<string,mixed>				$parsedHeader	The parsed header of the received document
	 * @return	array<int,array<string,mixed>>					Lines shaped like the ones parseInvoiceLines() returns
	 */
	protected function buildLinesFromVatBreakdown(array $parsedHeader)
	{
		global $langs;

		if (empty($parsedHeader['taxBreakdown']) || !is_array($parsedHeader['taxBreakdown'])) {
			return array();
		}
		$langs->load('einvoicing@einvoicing');

		$lines = array();
		foreach ($parsedHeader['taxBreakdown'] as $tax) {
			if (($tax['typeCode'] ?? '') !== 'VAT') {
				continue;
			}
			$rate = (float) ($tax['rateApplicablePercent'] ?? 0);
			$category = (string) ($tax['categoryCode'] ?? '');
			$base = (float) ($tax['basisAmount'] ?? 0);
			foreach ((array) ($parsedHeader['headerAllowancesCharges'] ?? array()) as $allowanceCharge) {
				$chargeCategory = (string) ($allowanceCharge['categoryCode'] ?? '');
				if (abs((float) ($allowanceCharge['rateApplicablePercent'] ?? 0) - $rate) >= 0.001
					|| ($category !== '' && $chargeCategory !== '' && $chargeCategory !== $category)) {
					continue;
				}
				$amount = (float) ($allowanceCharge['actualAmount'] ?? 0);
				$base += (($allowanceCharge['indicator'] ?? '') === 'true') ? -$amount : $amount;
			}
			$base = (float) price2num($base, 'MT');
			if ($base == 0.0) {
				continue;
			}

			$lines[] = array(
				'lineid' => (string) (count($lines) + 1),
				'vatBreakdownLine' => 1,
				'linestatusreasoncode' => '',
				'prodname' => '',
				'proddesc' => dol_concatdesc($langs->transnoentitiesnoconv('EInvoiceLineFromVatBreakdown', price2num($rate)), trim((string) ($tax['ExemptionReason'] ?? ''))),
				'prodsellerid' => '',
				'prodbuyerid' => '',
				'netpriceamount' => $base,
				'netpricebasisquantity' => 1.0,
				'billedquantity' => 1.0,
				'lineTotalAmount' => $base,
				'typeCode' => 'VAT',
				'categoryCode' => $category,
				'rateApplicablePercent' => $rate,
				'calculatedAmount' => (float) ($tax['calculatedAmount'] ?? 0),
				'ExemptionReason' => (string) ($tax['ExemptionReason'] ?? ''),
				'ExemptionReasonCode' => (string) ($tax['ExemptionReasonCode'] ?? ''),
				'lineAllowances' => array(),
				'lineGrossPriceAllowances' => array(),
				'additionalRefDocs' => array(),
				'parentDocumentNo' => (string) ($parsedHeader['documentno'] ?? ''),
			);
		}

		return $lines;
	}


	/**
	 * Billing period of a received line (BG-26 / BT-134 / BT-135), as the timestamps a Dolibarr line holds.
	 *
	 * The dates arrive as 'Y-m-d' strings and a line stores a timestamp, read in the timezone of the server the
	 * way every other date of the document is (issue #576, then #853). One side alone is kept, BR-CO-20 accepting a
	 * start or an end. A period that ends before it starts is dropped, keeping the line: updateline() answers -1 on
	 * that pair (ErrorStartDateGreaterEnd), which would fail the whole import over a period.
	 *
	 * @param	array<string,mixed>				$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	array{start: ?int, end: ?int}					Timestamps to store, null for a side with nothing
	 */
	private function resolveLinePeriod(array $parsedLine)
	{
		$start = !empty($parsedLine['linePeriodStart']) ? dol_stringtotime((string) $parsedLine['linePeriodStart'], 'tzserver') : null;
		$end = !empty($parsedLine['linePeriodEnd']) ? dol_stringtotime((string) $parsedLine['linePeriodEnd'], 'tzserver') : null;

		// dol_stringtotime() answers false or '' on something it cannot read, and that must not reach idate().
		$start = is_int($start) && $start > 0 ? $start : null;
		$end = is_int($end) && $end > 0 ? $end : null;

		if ($start !== null && $end !== null && $start > $end) {
			dol_syslog(get_class($this) . '::resolveLinePeriod line ' . ($parsedLine['lineid'] ?? '?')
				. ' declares a period from ' . dol_print_date($start, 'day') . ' to ' . dol_print_date($end, 'day')
				. ', which BR-30 refuses; the line is imported without its period', LOG_WARNING);

			return array('start' => null, 'end' => null);
		}

		return array('start' => $start, 'end' => $end);
	}


	/**
	 * Count the items BR-FREXT-CO-15 and BR-FXEXT-S-08 grant a cent of tolerance each, in total and by VAT rate.
	 *
	 * Those are the lines that are not a GROUP or INFORMATION subline (BT-X-8), the document level
	 * allowances and charges, and the logistics service fees.
	 *
	 * @param	DOMXPath	$xpath	XPath on the received document
	 * @return	array{0:int,1:array<string,int>}	Count of the items, then count by VAT rate
	 */
	private function countToleranceItems($xpath)
	{
		$total = 0;
		$byRate = array();
		$queries = array(
			'//ram:IncludedSupplyChainTradeLineItem[not(ram:AssociatedDocumentLineDocument/ram:LineStatusReasonCode) or ram:AssociatedDocumentLineDocument/ram:LineStatusReasonCode = "DETAIL"]' => 'ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent',
			'//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeAllowanceCharge' => 'ram:CategoryTradeTax/ram:RateApplicablePercent',
			'//ram:ApplicableHeaderTradeSettlement/ram:SpecifiedLogisticsServiceCharge' => 'ram:AppliedTradeTax/ram:RateApplicablePercent',
		);
		foreach ($queries as $itemExpr => $rateExpr) {
			$nodes = $xpath->query($itemExpr);
			if ($nodes === false) {
				continue;
			}
			foreach ($nodes as $node) {
				$total++;
				$rate = (string) price2num((float) $this->getXPathValue($xpath, $rateExpr, $node));
				$byRate[$rate] = ($byRate[$rate] ?? 0) + 1;
			}
		}

		return array($total, $byRate);
	}

	/**
	 * Parse the invoice header from CII XML.
	 *
	 * Special prefixes in $invoiceTemplate:
	 *   '__MULTI__<xpath>'     → returns array of child node data
	 *   '__ATTRPAIRS__<xpath>' → returns ['schemeID' => 'value', …]
	 *
	 * @param  string $rawContent Raw XML content
	 * @return array<string,float|string|array>
	 */
	public function parseInvoiceHeader(string $rawContent)
	{
		list(, $xpath) = $this->initXPath($rawContent);

		$data = [];

		foreach ($this->invoiceTemplate as $key => $expr) {
			// Skip PHP-native placeholders
			if (is_array($expr) || $expr === false || $expr === null) {
				$data[$key] = is_array($expr) ? [] : $expr;
				continue;
			}

			// Multi-value nodes
			if (strpos($expr, '__MULTI__') === 0) {
				$realExpr = substr($expr, strlen('__MULTI__'));
				$data[$key] = $this->parseMultiNodes($xpath, $realExpr, $key);
				continue;
			}

			// Attribute-keyed pairs
			if (strpos($expr, '__ATTRPAIRS__') === 0) {
				$realExpr = substr($expr, strlen('__ATTRPAIRS__'));
				$data[$key] = $this->getXPathAttrPairs($xpath, $realExpr);
				continue;
			}

			// Scalar values (including /@attr)
			$data[$key] = $this->getXPathValue($xpath, $expr);
		}

		// Type normalisation
		foreach (['documentdate', 'documentDeliveryDate', 'invoicingPeriodStart', 'invoicingPeriodEnd', 'paymentDueDate'] as $f) {
			if (isset($data[$f]))
				$data[$f] = $this->normDate($data[$f]);
		}
		foreach (['grandTotalAmount', 'duePayableAmount', 'lineTotalAmount', 'chargeTotalAmount', 'allowanceTotalAmount', 'taxBasisTotalAmount', 'taxTotalAmount', 'roundingAmount', 'totalPrepaidAmount'] as $f) {
			if (isset($data[$f]))
				$data[$f] = $this->toFloat($data[$f]);
		}

		// What an EXTENDED profile counts a cent of tolerance for (issue #1166)
		list($data['toleranceItemCount'], $data['toleranceItemCountByRate']) = $this->countToleranceItems($xpath);

		return $data;
	}

	/**
	 * Read the payment accounts the document says the invoice must be paid to (BG-17: BT-84 IBAN,
	 * BT-85 account name, BT-86 BIC).
	 *
	 * parseInvoiceHeader() keeps the first one only, where a document may carry one
	 * ram:SpecifiedTradeSettlementPaymentMeans per account. Accounts without an IBAN are skipped:
	 * nothing else in there identifies an account well enough to be compared or recorded.
	 *
	 * @param  string $rawContent										Raw XML content of the document
	 * @return array<int,array{iban:string,bic:string,accountName:string}>	One entry per account, in document order
	 */
	public function parsePayeeBankAccounts(string $rawContent)
	{
		list(, $xpath) = $this->initXPath($rawContent);

		$accounts = array();
		$seen = array();

		$nodes = $xpath->query('/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementPaymentMeans');
		if (!$nodes) {
			return $accounts;
		}

		foreach ($nodes as $node) {
			$iban = (string) $this->getXPathValue($xpath, 'ram:PayeePartyCreditorFinancialAccount/ram:IBANID', $node);
			if ($iban === '') {
				continue;
			}

			// The same account is often repeated once per payment means
			$key = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $iban));
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = 1;

			$accounts[] = array(
				'iban' => $iban,
				'bic' => (string) $this->getXPathValue($xpath, 'ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID', $node),
				'accountName' => (string) $this->getXPathValue($xpath, 'ram:PayeePartyCreditorFinancialAccount/ram:AccountName', $node),
			);
		}

		return $accounts;
	}

	/**
	 * Parse all invoice line items from CII XML.
	 *
	 * @param  string $rawContent Raw file content
	 * @return array<int,array<string,null|bool|float|string|array<mixed>>>
	 */
	public function parseInvoiceLines(string $rawContent)
	{
		// $rawContent is XML content
		list(, $xpath) = $this->initXPath($rawContent);

		// Grab header documentno once so we can fill parentDocumentNo on each line
		$parentDocNo = $this->getXPathValue(
			$xpath,
			'/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID'
		);

		$lines = [];
		$nodes = $xpath->query('//ram:IncludedSupplyChainTradeLineItem');

		foreach ($nodes as $node) {
			$line = [];

			foreach ($this->lineTemplate as $key => $expr) {
				// PHP-native placeholders
				if (is_array($expr) || $expr === false) {
					$line[$key] = is_array($expr) ? [] : $expr;
					continue;
				}
				if ($key === 'parentDocumentNo') {
					$line[$key] = $parentDocNo;
					continue;
				}
				if ($key === 'is_deposit') {
					$line[$key] = 0;
					continue;
				}
				if ($key === 'fk_remise') {
					$line[$key] = null;
					continue;
				}

				// Multi-value at line level
				if (is_string($expr) && strpos($expr, '__MULTI__') === 0) {
					$realExpr = substr($expr, strlen('__MULTI__'));
					$line[$key] = $this->parseMultiNodes($xpath, $realExpr, $key, $node);
					continue;
				}

				$line[$key] = $this->getXPathValue($xpath, (string) $expr, $node);
			}

			// Type normalisation
			foreach (['linePeriodStart', 'linePeriodEnd'] as $f) {
				if (isset($line[$f]))
					$line[$f] = $this->normDate($line[$f]);
			}
			foreach (['grosspriceamount', 'grosspricebasisquantity', 'netpriceamount', 'netpricebasisquantity', 'billedquantity', 'chargeFreeQuantity', 'packageQuantity', 'lineTotalAmount', 'totalAllowanceChargeAmount', 'rateApplicablePercent', 'calculatedAmount'] as $f) {
				if (isset($line[$f]))
					$line[$f] = $this->toFloat($line[$f]);
			}
			$line['isDepositLine'] = (bool) ($line['isDepositLine'] ?? false);
			// BT-155 has no maximum length, the columns it is written to and looked up in hold 128 characters.
			if (isset($line['prodsellerid'])) {
				$line['prodsellerid'] = dol_substr(trim((string) $line['prodsellerid']), 0, 128);
			}

			$lines[] = $line;
		}

		return $lines;
	}

	/**
	 * Generic parser for repeated container nodes (notes, tax breakdown,
	 * allowances/charges, referenced documents, line additionalRefDocs).
	 *
	 * @param \DOMXPath     $xpath			XPath
	 * @param string        $expr       	XPath pointing to the repeated element
	 * @param string        $fieldKey   	Original template key — used to pick child fields
	 * @param \DOMNode|null $contextNode	Optional context node for relative XPath queries
	 * @return array<int,array<string,mixed>>
	 */
	private function parseMultiNodes($xpath, $expr, $fieldKey, $contextNode = null)
	{
		$nodes = $xpath->query($expr, $contextNode);
		if (!$nodes || $nodes->length === 0)
			return [];

		$result = [];

		foreach ($nodes as $n) {
			switch ($fieldKey) {
				case 'documentNotes':
					$result[] = [
						'content' => trim($this->getXPathValue($xpath, 'ram:Content', $n) ?? ''),
						'subjectCode' => trim($this->getXPathValue($xpath, 'ram:SubjectCode', $n) ?? ''),
					];
					break;

				case 'taxBreakdown':
					$result[] = [
						'typeCode' => $this->getXPathValue($xpath, 'ram:TypeCode', $n),
						'categoryCode' => $this->getXPathValue($xpath, 'ram:CategoryCode', $n),
						'rateApplicablePercent' => $this->toFloat($this->getXPathValue($xpath, 'ram:RateApplicablePercent', $n)),
						'calculatedAmount' => $this->toFloat($this->getXPathValue($xpath, 'ram:CalculatedAmount', $n)),
						'basisAmount' => $this->toFloat($this->getXPathValue($xpath, 'ram:BasisAmount', $n)),
						'ExemptionReason' => $this->getXPathValue($xpath, 'ram:ExemptionReason', $n),
						'ExemptionReasonCode' => $this->getXPathValue($xpath, 'ram:ExemptionReasonCode', $n),
					];
					break;

				case 'headerAllowancesCharges':
					$result[] = [
						'indicator' => $this->getXPathValue($xpath, 'ram:ChargeIndicator/udt:Indicator', $n),
						'reasonCode' => $this->getXPathValue($xpath, 'ram:ReasonCode', $n),
						'reason' => $this->getXPathValue($xpath, 'ram:Reason', $n),
						'calculationPercent' => $this->toFloat($this->getXPathValue($xpath, 'ram:CalculationPercent', $n)),
						'basisAmount' => $this->toFloat($this->getXPathValue($xpath, 'ram:BasisAmount', $n)),
						'actualAmount' => $this->toFloat($this->getXPathValue($xpath, 'ram:ActualAmount', $n)),
						'categoryCode' => $this->getXPathValue($xpath, 'ram:CategoryTradeTax/ram:CategoryCode', $n),
						'rateApplicablePercent' => $this->toFloat($this->getXPathValue($xpath, 'ram:CategoryTradeTax/ram:RateApplicablePercent', $n)),
					];
					break;

				case 'lineAllowances':
					$result[] = [
						'indicator'          => $this->getXPathValue($xpath, 'ram:ChargeIndicator/udt:Indicator', $n),
						'reasonCode'         => $this->getXPathValue($xpath, 'ram:ReasonCode', $n),
						'reason'             => $this->getXPathValue($xpath, 'ram:Reason', $n),
						'calculationPercent' => $this->toFloat($this->getXPathValue($xpath, 'ram:CalculationPercent', $n)),
						'basisAmount'        => $this->toFloat($this->getXPathValue($xpath, 'ram:BasisAmount', $n)),
						'actualAmount'       => $this->toFloat($this->getXPathValue($xpath, 'ram:ActualAmount', $n)),
					];
					break;

				case 'lineGrossPriceAllowances':
					$result[] = [
						'indicator'          => $this->getXPathValue($xpath, 'ram:ChargeIndicator/udt:Indicator', $n),
						'reasonCode'         => $this->getXPathValue($xpath, 'ram:ReasonCode', $n),
						'reason'             => $this->getXPathValue($xpath, 'ram:Reason', $n),
						'calculationPercent' => $this->toFloat($this->getXPathValue($xpath, 'ram:CalculationPercent', $n)),
						'basisAmount'        => $this->toFloat($this->getXPathValue($xpath, 'ram:BasisAmount', $n)),
						'actualAmount'       => $this->toFloat($this->getXPathValue($xpath, 'ram:ActualAmount', $n)),
					];
					break;

				case 'invoiceRefDocs':
					$result[] = [
						'IssuerAssignedID' => $this->getXPathValue($xpath, 'ram:IssuerAssignedID', $n),
						'issueDate' => $this->normDate($this->getXPathValue($xpath, 'ram:FormattedIssueDateTime/qdt:DateTimeString', $n)
							?? $this->getXPathValue($xpath, 'ram:IssueDateTime/udt:DateTimeString', $n)),
						'TypeCode' => $this->getXPathValue($xpath, 'ram:TypeCode', $n),
					];
					break;

				case 'additionalRefDocs':
					$result[] = [
						'IssuerAssignedID' => $this->getXPathValue($xpath, 'ram:IssuerAssignedID', $n),
						'typeCode' => $this->getXPathValue($xpath, 'ram:TypeCode', $n),
						'name' => $this->getXPathValue($xpath, 'ram:Name', $n),
						'referenceTypeCode' => $this->getXPathValue($xpath, 'ram:ReferenceTypeCode', $n),
						'uriid' => $this->getXPathValue($xpath, 'ram:URIID', $n),
						'issueDate' => $this->normDate(
							$this->getXPathValue($xpath, 'ram:FormattedIssueDateTime/qdt:DateTimeString', $n)
								?? $this->getXPathValue($xpath, 'ram:IssueDateTime/udt:DateTimeString', $n)
						),
					];
					break;

				default:
					// Generic: grab all child element text nodes
					$entry = [];
					foreach ($n->childNodes as $child) {
						if ($child->nodeType === XML_ELEMENT_NODE) {
							$localName = $child->localName;
							$entry[$localName] = trim($child->nodeValue);
						}
					}
					$result[] = $entry;
			}
		}

		return $result;
	}



	// =====================================================================
	// XML GENERATION
	// =====================================================================

	/**
	 * Profile actually used to build the XML.
	 *
	 * Defaults to the protocol's own BUILD_XML_PROFILE (EN16931 for CII, EXTENDED for Factur-X) and
	 * can be overridden with EINVOICING_XML_PROFILE, so the module can be switched to the
	 * EXTENDED-CTC-FR profile of the French mandate without editing the code. An unknown value is
	 * logged and ignored rather than aborting the generation.
	 *
	 * On top of that, the profile is raised to EXTENDED-CTC-FR on its own when this invoice matches a
	 * known, precise case that needs it - see needsExtendedFrProfile().
	 *
	 * @param 	CommonInvoice 	$object 	Invoice being generated, read by needsExtendedFrProfile()
	 * @return 	string 						Profile name, uppercased
	 */
	protected function getBuildXmlProfile($object)
	{
		$profile = static::BUILD_XML_PROFILE;

		$configured = getDolGlobalString('EINVOICING_XML_PROFILE');
		if ($configured !== '') {
			$configured = strtoupper(trim($configured));
			if (in_array($configured, self::SUPPORTED_XML_PROFILES, true)) {
				$profile = $configured;
			} else {
				dol_syslog(get_class($this).'::getBuildXmlProfile unknown EINVOICING_XML_PROFILE "'.$configured.'", falling back to '.static::BUILD_XML_PROFILE, LOG_WARNING);
			}
		}

		if ($this->needsExtendedFrProfile($object) && !$this->isExtendedProfile($profile)) {
			dol_syslog(get_class($this).'::getBuildXmlProfile profile raised from '.$profile.' to EXTENDEDFR, see needsExtendedFrProfile()', LOG_NOTICE);
			return 'EXTENDEDFR';
		}

		return $profile;
	}

	/**
	 * Tell whether this invoice looks like a B2G (Chorus Pro) invoice.
	 *
	 * @param 	CommonInvoice 	$object 	Invoice being generated
	 * @return 	bool 						True if the invoice carries a Chorus Pro extrafield
	 */
	protected function looksLikeB2GInvoice($object)
	{
		$chorusExtrafields = ['d4d_service_code', 'd4d_contract_number', 'd4d_promise_code'];
		foreach ($chorusExtrafields as $extrafield) {
			if (trim((string) ($object->array_options['options_'.$extrafield] ?? '')) !== '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tell whether this invoice needs the EXTENDED-CTC-FR profile.
	 *
	 * The switch to EXTENDED-CTC-FR must stay confined to known precise cases.
	 * Known cases are checked individually in this method.
	 *
	 * @param 	CommonInvoice 	$object 	Invoice being generated
	 * @return 	bool 						True if the document needs the EXTENDED-CTC-FR profile
	 */
	protected function needsExtendedFrProfile($object)
	{
		// The invoice looks like a B2G one.
		if (getDolGlobalInt('EINVOICING_USE_CHORUS') && $this->looksLikeB2GInvoice($object)) {
			return true;
		}

		return false;
	}

	/**
	 * Tell whether a profile allows the EXTENDED-level fields (BT-X-* extensions).
	 *
	 * EXTENDED-CTC-FR is a conformant extension of EN16931 built on top of the Factur-X EXTENDED
	 * profile, so everything EXTENDED allows is allowed there too.
	 *
	 * @param 	string 	$profile 	Profile name, uppercased
	 * @return 	bool 				True if EXTENDED-level fields may be emitted
	 */
	protected function isExtendedProfile(string $profile)
	{
		return in_array($profile, ['EXTENDED', 'EXTENDEDFR'], true);
	}

	/**
	 * Tell whether a profile is one of the header-only Factur-X profiles.
	 *
	 * MINIMUM and BASIC WL do not merely make some groups optional: the elements are absent from their XSD, so
	 * emitting one makes the whole document fail schema validation. Concerned here, of what this module builds:
	 * BG-25, BG-6 / BG-9, BT-82, BT-85 and BT-86. ram:IBANID and ram:ProprietaryID (BT-84) do exist there and stay.
	 *
	 * @param 	string 	$profile 	Profile name, uppercased
	 * @return 	bool 				True if only the header-level subset may be emitted
	 */
	protected function isHeaderOnlyProfile(string $profile)
	{
		return in_array($profile, ['MINIMUM', 'BASICWL'], true);
	}

	/**
	 * Tell whether a profile carries the whole EN 16931 core.
	 *
	 * MINIMUM, BASIC WL and BASIC are subsets: a term of the core may simply not exist in their XSD, and emitting
	 * it makes the document fail schema validation. EN16931 declares the core in full, and EXTENDED /
	 * EXTENDED-CTC-FR are conformant extensions of it.
	 *
	 * @param 	string 	$profile 	Profile name, uppercased
	 * @return 	bool 				True if the full EN 16931 core may be emitted
	 */
	protected function isEn16931Profile(string $profile)
	{
		return in_array($profile, ['EN16931', 'EXTENDED', 'EXTENDEDFR'], true);
	}

	/**
	 * Tell whether a profile is MINIMUM, whose schema declares almost nothing.
	 *
	 * MINIMUM is not a reduced EN 16931: it is a far smaller document and every type it declares is cut down - no
	 * note, no party identifier or URI, an empty HeaderTradeDelivery, no payment means, no ApplicableTradeTax, no
	 * payment terms, and a monetary summation limited to BT-109, BT-110, BT-112 and BT-115. Emitting anything else
	 * fails schema validation.
	 *
	 * @param 	string 	$profile 	Profile name, uppercased
	 * @return 	bool 				True if only the MINIMUM subset may be emitted
	 */
	protected function isMinimumProfile(string $profile)
	{
		return $profile === 'MINIMUM';
	}

	/**
	 * Build CII XML from invoice data.
	 *
	 * Every value taken from the invoice or the company data is passed through einvoicingXmlText() before it is
	 * handed to DOMDocument::createElement(): that method parses its second argument, so a value holding an
	 * ampersand produces an EMPTY element and silently loses the business term - issue #695.
	 *
	 * @param array 		$invoiceData 	Header-level invoice data (generated by the buildinvoicelines.inc.php)
	 * @param array 		$linesData 		Array of line-level data arrays (generated by the buildinvoicelines.inc.php)
	 * @param ''|'MINIMUM'|'BASICWL'|'BASIC'|'EN16931'|'EXTENDED' 	$profile	Profile ('MINIMUM', 'BASICWL', 'BASIC', 'EN16931', 'EXTENDED')
	 * @param ?Translate		$outputlangs	Language of the recipient, for the content of the document that has to be in it
	 *
	 * @return string Generated XML content
	 */
	public function buildXML(array $invoiceData, array $linesData, $profile = '', $outputlangs = null)
	{
		global $langs;

		// The document is written for its recipient, the messages below are for the user working: keep
		// the two apart, and fall back on the language in use when the caller passes nothing.
		if (empty($outputlangs) || !($outputlangs instanceof Translate)) {
			$outputlangs = $langs;
		}

		$doc = new \DOMDocument('1.0', 'UTF-8');
		$doc->preserveWhiteSpace = true; // Keep spaces and line feed
		$doc->formatOutput = true;

		// Root
		$root = $doc->createElementNS(
			'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100',
			'rsm:CrossIndustryInvoice'
		);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:qdt', 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xs', 'http://www.w3.org/2001/XMLSchema');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
		$doc->appendChild($root);

		// Add comment
		// getHashUniqueIdOfRegistration() lives in the blockedlog library, included only by the paths going
		// through the PDF builder. Load it here too, otherwise the same invoice is stamped with the instance
		// hash or not depending on the button used. The function itself exists only from Dolibarr 23, so the
		// function_exists() below still decides.
		if (!function_exists('getHashUniqueIdOfRegistration')) {
			include_once DOL_DOCUMENT_ROOT.'/blockedlog/lib/blockedlog.lib.php';
		}
		$hash_unique_id = '';
		if (function_exists('getHashUniqueIdOfRegistration')) {
			$algo = 'sha256';
			$hash_unique_id = getHashUniqueIdOfRegistration($algo);
		}

		$textforcomment = 'Einvoice XML generated by';
		$textforcomment .= ' Dolibarr ' . DOL_VERSION;
		$textforcomment .= ' Einvoicing ' . einvoicingModuleStamp();
		$textforcomment .= ' - ' . dol_print_date(dol_now('gmt'), 'dayhourrfc', 'gmt');
		$textforcomment .= ($hash_unique_id ? ' - Instance public hash '.$hash_unique_id : '');
		$comment = $doc->createComment($textforcomment);
		$root->appendChild($comment);

		// Context
		$ctx = $doc->createElement('rsm:ExchangedDocumentContext');
		$root->appendChild($ctx);

		// BusinessProcessId
		if (!empty($invoiceData['businessProcessId'])) {
			$bp = $doc->createElement('ram:BusinessProcessSpecifiedDocumentContextParameter');
			$ctx->appendChild($bp);
			$bp->appendChild($doc->createElement('ram:ID', einvoicingXmlText((string) $invoiceData['businessProcessId'])));
		}

		$profile = !empty($profile) ? strtoupper($profile) : 'EXTENDED';

		$guideline = $doc->createElement('ram:GuidelineSpecifiedDocumentContextParameter');
		$ctx->appendChild($guideline);

		// XML Format = Profile
		$profileGuidelines = [
			'MINIMUM'  => 'urn:factur-x.eu:1p0:minimum', 	// Factur-X profile
			'BASICWL'  => 'urn:factur-x.eu:1p0:basicwl', 	// Factur-X profile
			// BASIC is a CIUS of EN 16931, where MINIMUM and BASIC WL are below it: its identifier carries
			// the compliance prefix, and the bare form is registered nowhere. A document declaring the bare
			// one is refused by a platform that reads BT-24 against the code list.
			'BASIC'    => 'urn:cen.eu:en16931:2017#compliant#urn:factur-x.eu:1p0:basic', 		// Factur-X profile (flowProfile = BASIC)
			'EN16931'=> 'urn:cen.eu:en16931:2017', 		// CII Profile (PDP flowProfile => CIUS)
			'EXTENDED' => 'urn:cen.eu:en16931:2017#conformant#urn:factur-x.eu:1p0:extended', // Factur-X profile (flowProfile = Extended-CTC-FR)
			'EXTENDEDFR' => 'urn:cen.eu:en16931:2017#conformant#urn.cpro.gouv.fr:1p0:extended-ctc-fr', 			// Factur-X and CII profile (Only France) (flowProfile = Extended-CTC-FR)
		];

		if (!isset($profileGuidelines[$profile])) {
			throw new \InvalidArgumentException("Profil inconnu : $profile");
		}

		$guideline->appendChild(
			$doc->createElement('ram:ID', $profileGuidelines[$profile])
		);

		// Document
		$exDoc = $doc->createElement('rsm:ExchangedDocument');
		$root->appendChild($exDoc);

		$exDoc->appendChild($doc->createElement('ram:ID', einvoicingXmlText((string) $invoiceData['documentno'])));
		$exDoc->appendChild($doc->createElement('ram:TypeCode', einvoicingXmlText((string) $invoiceData['documenttypecode'])));

		// Date
		$issueDT = $doc->createElement('ram:IssueDateTime');
		$exDoc->appendChild($issueDT);

		$dt = $doc->createElement(
			'udt:DateTimeString',
			$invoiceData['documentdate']->format('Ymd')
		);
		$dt->setAttribute('format', '102');
		$issueDT->appendChild($dt);

		// ram:IncludedNote is not declared by the MINIMUM schema: its ExchangedDocumentType allows
		// only ram:ID, ram:TypeCode and ram:IssueDateTime.
		if (!$this->isMinimumProfile($profile)) {
			// Notes
			if (!empty($invoiceData['documentNotePublic'])) {
				$note = $doc->createElement('ram:IncludedNote');
				$exDoc->appendChild($note);
				$note->appendChild($doc->createElement('ram:Content', einvoicingXmlText($invoiceData['documentNotePublic'])));
			}
			if (!empty($invoiceData['documentNotePMT'])) {
				$note = $doc->createElement('ram:IncludedNote');
				$exDoc->appendChild($note);
				$note->appendChild($doc->createElement('ram:Content', einvoicingXmlText($invoiceData['documentNotePMT'])));
				$note->appendChild($doc->createElement('ram:SubjectCode', 'PMT'));
			}
			if (!empty($invoiceData['documentNotePMD'])) {
				$note = $doc->createElement('ram:IncludedNote');
				$exDoc->appendChild($note);
				$note->appendChild($doc->createElement('ram:Content', einvoicingXmlText($invoiceData['documentNotePMD'])));
				$note->appendChild($doc->createElement('ram:SubjectCode', 'PMD'));
			}
			if (!empty($invoiceData['documentNoteAAB'])) {
				$note = $doc->createElement('ram:IncludedNote');
				$exDoc->appendChild($note);
				$note->appendChild($doc->createElement('ram:Content', einvoicingXmlText($invoiceData['documentNoteAAB'])));
				$note->appendChild($doc->createElement('ram:SubjectCode', 'AAB'));
			}
			if (!empty($invoiceData['documentNoteTXD'])) {
				$note = $doc->createElement('ram:IncludedNote');
				$exDoc->appendChild($note);
				$note->appendChild($doc->createElement('ram:Content', einvoicingXmlText($invoiceData['documentNoteTXD'])));
				$note->appendChild($doc->createElement('ram:SubjectCode', 'TXD'));
			}
			if (!empty($invoiceData['documentNoteADN'])) {
				$note = $doc->createElement('ram:IncludedNote');
				$exDoc->appendChild($note);
				$note->appendChild($doc->createElement('ram:Content', einvoicingXmlText($invoiceData['documentNoteADN'])));
				$note->appendChild($doc->createElement('ram:SubjectCode', 'ADN'));
			}
		}

		//$root->appendChild($doc->createTextNode("\n "));


		// Transaction
		$sctt = $doc->createElement('rsm:SupplyChainTradeTransaction');
		$root->appendChild($sctt);


		// LINES
		// Skipped entirely on the header-only profiles, see isHeaderOnlyProfile(). The header totals
		// (BT-106 and the BG-23 breakdown) are built from $invoiceData, not from the line nodes, so
		// dropping the nodes changes nothing else in the document.
		if (!$this->isHeaderOnlyProfile($profile)) {
			foreach ($linesData as $line) {
				// Add a XML comment to help debug
				$comment = $doc->createComment('Line '.$line['lineid']);
				$sctt->appendChild($comment);

				$sctt->appendChild($this->buildLineItem($doc, $line, $profile));
			}
			// Add a XML comment to help debug
			$comment = $doc->createComment('End of lines');
			$sctt->appendChild($comment);
		} else {
			$comment = $doc->createComment('No line: profile '.$profile.' is header-only');
			$sctt->appendChild($comment);
		}


		// SELLER / BUYER
		$agreement = $doc->createElement('ram:ApplicableHeaderTradeAgreement');
		$sctt->appendChild($agreement);

		// Buyer reference (BT-10): what the buyer needs to route the invoice inside its own organisation.
		// Every profile declares it, MINIMUM included, and it opens the HeaderTradeAgreement sequence, so it
		// is appended before the parties. BR-FR-CPRO-11 and BR-FR-CPRO-13 read BT-46 under scheme 0224
		// instead, emitted by buildParty() (issue #678).
		if (!empty($invoiceData['buyerReference'])) {
			$comment = $doc->createComment('Buyer reference (BT-10)');
			$agreement->appendChild($comment);

			$agreement->appendChild($doc->createElement('ram:BuyerReference', einvoicingXmlText($invoiceData['buyerReference'])));
		}

		// Seller
		$comment = $doc->createComment('Seller');
		$agreement->appendChild($comment);

		$this->buildParty($doc, $agreement, $invoiceData, 'seller', true, false, $profile);

		// Add comment
		$comment = $doc->createComment('Buyer');
		$agreement->appendChild($comment);

		$this->buildParty($doc, $agreement, $invoiceData, 'buyer', true, false, $profile);

		// Buyer order reference (BT-13): customer purchase order number (Dolibarr "Réf. client").
		// Emitted only when non-empty to avoid empty tags / cardinality issues. See issue #302.
		// Position follows the CII schema sequence (after BuyerTradeParty).
		if (!empty($invoiceData['orderReference'])) {
			$comment = $doc->createComment('Buyer order reference (BT-13)');
			$agreement->appendChild($comment);

			$buyerOrderRef = $doc->createElement('ram:BuyerOrderReferencedDocument');
			$agreement->appendChild($buyerOrderRef);
			$buyerOrderRef->appendChild($doc->createElement('ram:IssuerAssignedID', einvoicingXmlText($invoiceData['orderReference'])));
		}

		// Contract reference (BT-12): the contract the invoice is issued under. ram:ContractReferencedDocument
		// is absent from the MINIMUM schema, so emitting it there would fail validation; every other
		// profile declares it. Sequence position: right after BuyerOrderReferencedDocument.
		if (!empty($invoiceData['contractReference']) && $profile !== 'MINIMUM') {
			$comment = $doc->createComment('Contract reference (BT-12)');
			$agreement->appendChild($comment);

			$contractRef = $doc->createElement('ram:ContractReferencedDocument');
			$agreement->appendChild($contractRef);
			$contractRef->appendChild($doc->createElement('ram:IssuerAssignedID', einvoicingXmlText($invoiceData['contractReference'])));

			// Contract type (EXT-FR-FE-01): BR-FR-CPRO-01 tells a public market ("GC") from an ordinary
			// contract ("CT"), and accepts nothing else. ram:ReferenceTypeCode is forbidden on this element
			// below EXTENDED - CII-DT-024, which the CTC-FR Schematron relaxes into CII-FREXT-DT-024 to
			// "permettre EXT-FR-FE-01" - so it only goes out on an EXTENDED level profile.
			if (!empty($invoiceData['contractReferenceTypeCode']) && $this->isExtendedProfile($profile)) {
				$contractRef->appendChild($doc->createElement('ram:ReferenceTypeCode', einvoicingXmlText((string) $invoiceData['contractReferenceTypeCode'])));
			}
		}

		// Additional order references: when an invoice covers several purchase orders, the first is emitted as BT-13
		// (BuyerOrderReferencedDocument above) and the others are listed here as AdditionalReferencedDocument/TypeCode=130.
		// ram:AdditionalReferencedDocument is only declared in the agreement section from EN16931 up - MINIMUM, BASIC WL
		// and BASIC do not have it - and Chorus does not accept these extra nodes. Sequence position: after
		// ContractReferencedDocument, before SpecifiedProcuringProject (CII schema order).
		if (!$invoiceData['_chorus'] && $this->isEn16931Profile($profile) && !empty($invoiceData['_customerOrderReferenceList'])) {
			foreach ($invoiceData['_customerOrderReferenceList'] as $additionalOrderRef) {
				// A blank reference would become an empty BT-18, which BR-52 rejects as fatal
				if ($additionalOrderRef === $invoiceData['orderReference'] || trim((string) $additionalOrderRef) === '') {
					continue;
				}
				$addRef = $doc->createElement('ram:AdditionalReferencedDocument');
				$addRef->appendChild($doc->createElement('ram:IssuerAssignedID', einvoicingXmlText($additionalOrderRef)));
				$addRef->appendChild($doc->createElement('ram:TypeCode', '130'));
				$agreement->appendChild($addRef);
			}
		}

		// Project reference (BT-11): the project the invoice belongs to. ram:SpecifiedProcuringProject
		// only exists from EN16931 up, and ProcuringProjectType makes BOTH ram:ID and ram:Name
		// mandatory, so a project with no title falls back on its reference rather than emit an empty
		// element. Sequence position: last element of the HeaderTradeAgreement.
		$project = isset($invoiceData['_project']) ? $invoiceData['_project'] : null;
		if ($this->isEn16931Profile($profile) && $project instanceof Project && !empty($project->ref)) {
			$comment = $doc->createComment('Project reference (BT-11)');
			$agreement->appendChild($comment);

			$procuringProject = $doc->createElement('ram:SpecifiedProcuringProject');
			$agreement->appendChild($procuringProject);
			$procuringProject->appendChild($doc->createElement('ram:ID', einvoicingXmlText((string) $project->ref)));
			$projectName = trim((string) $project->title);
			$procuringProject->appendChild($doc->createElement('ram:Name', einvoicingXmlText($projectName !== '' ? $projectName : (string) $project->ref)));
		}


		// DELIVERY

		// Add comment
		$comment = $doc->createComment('Delivery');
		$sctt->appendChild($comment);

		$delivery = $doc->createElement('ram:ApplicableHeaderTradeDelivery');
		$sctt->appendChild($delivery);

		// HeaderTradeDeliveryType is declared EMPTY by the MINIMUM schema, so the element must stay
		// childless there - even a comment or a line feed inside it fails validation.
		if (!$this->isMinimumProfile($profile)) {
			// Add the ship to trade party (mandatory when using intracommunity delivery)
			// ShipToTradeParty is itself a TradePartyType - do not wrap it in another BuyerTradeParty, that
			// would break XSD validation. With an external SHIPPING contact carrying a distinct address, emit a
			// dedicated deliver-to party (BG-15); otherwise fall back to the buyer party so the node stays.
			$shiptotrade = null;
			if (!empty($invoiceData['_shipFromContactShip'])) {
				$shiptotrade = $this->buildShipToTradeParty(
					$doc,
					$invoiceData['_shipFromContactBill'] ?? array(),
					$invoiceData['_shipFromContactShip']
				);
			}
			if ($shiptotrade !== null) {
				$delivery->appendChild($shiptotrade);
			} else {
				$shiptotrade = $doc->createElement('ram:ShipToTradeParty');
				$delivery->appendChild($shiptotrade);
				$this->buildParty($doc, $shiptotrade, $invoiceData, 'buyer', false, true, $profile);
			}


			if (!empty($invoiceData['documentDeliveryDate'])) {
				$event = $doc->createElement('ram:ActualDeliverySupplyChainEvent');
				$delivery->appendChild($event);

				$dtNode = $doc->createElement('ram:OccurrenceDateTime');
				$event->appendChild($dtNode);

				$str = $doc->createElement(
					'udt:DateTimeString',
					$invoiceData['documentDeliveryDate']->format('Ymd')
				);
				$str->setAttribute('format', '102');
				$dtNode->appendChild($str);
			}

			// BT-16, the despatch advice (delivery note) the invoice bills (issue #1151)
			if (trim((string) ($invoiceData['despatchAdviceRef'] ?? '')) !== '') {
				$despatch = $doc->createElement('ram:DespatchAdviceReferencedDocument');
				$despatch->appendChild($doc->createElement('ram:IssuerAssignedID', einvoicingXmlText((string) $invoiceData['despatchAdviceRef'])));
				$delivery->appendChild($despatch);
			}
		}

		// Add a XML comment to help debug
		$comment = $doc->createComment('Footer');
		$sctt->appendChild($comment);

		// SETTLEMENT
		$settlement = $doc->createElement('ram:ApplicableHeaderTradeSettlement');
		$sctt->appendChild($settlement);

		// Currency
		$settlement->appendChild($doc->createElement(
			'ram:InvoiceCurrencyCode',
			$invoiceData['invoiceCurrency']
		));

		// None of these is declared by the MINIMUM schema, whose HeaderTradeSettlementType allows only
		// ram:InvoiceCurrencyCode and ram:SpecifiedTradeSettlementHeaderMonetarySummation.
		if (!$this->isMinimumProfile($profile)) {
			// Payment mode
			if (!empty($invoiceData['paymentMeansCode'])) {
				$comment = $doc->createComment('Payment mode');
				$settlement->appendChild($comment);

				// Payment means
				$pm = $doc->createElement('ram:SpecifiedTradeSettlementPaymentMeans');
				$settlement->appendChild($pm);

				$pm->appendChild($doc->createElement('ram:TypeCode', einvoicingXmlText((string) $invoiceData['paymentMeansCode'])));		// A code for payment type BT-81 (BG-16)
				// BT-82 and BT-85 below are optional: emit them only when they carry something,
				// an empty element being refused by PEPPOL-EN16931-R008 (issue #695).
				if ($this->isEn16931Profile($profile) && !empty($invoiceData['paymentMeansText'])) {
					$pm->appendChild($doc->createElement('ram:Information', einvoicingXmlText((string) $invoiceData['paymentMeansText'])));	// A label for payment type BT-82
				}

				$acc = $doc->createElement('ram:PayeePartyCreditorFinancialAccount');
				$pm->appendChild($acc);

				// CII XSD order for CreditorFinancialAccountType: IBANID, AccountName, ProprietaryID
				if (!empty($invoiceData['iban'])) {
					$acc->appendChild($doc->createElement('ram:IBANID', einvoicingXmlText((string) $invoiceData['iban'])));					// BT-84
				} else {
					// If no IBAN provided
					if ($invoiceData['paymentMeansCode'] == 30) {	// If payment by credit transfer
						if (empty($invoiceData['iban_id'])) {
							throw new Exception($langs->trans("IBANForSellerMandatoryOnCreditTransferButNotBankAcount").'<br>'.$langs->trans("IBANForSellerMandatoryOnCreditTransferButNotBankAcount2"), 1);
						} else {
							throw new Exception($langs->trans("IBANForSellerMandatoryOnCreditTransferButNotBAN").'<br>'.$langs->trans("IBANForSellerMandatoryOnCreditTransferButNotBAN2"), 1);
						}
					}
				}
				if ($this->isEn16931Profile($profile) && !empty($invoiceData['accountName'])) {
					$acc->appendChild($doc->createElement('ram:AccountName', einvoicingXmlText((string) $invoiceData['accountName'])));		// BT-85
				}
				if (empty($invoiceData['iban']) && !empty($invoiceData['accountRef'])) {	// If IBAN unknown we can fallback on the private ref.
					$acc->appendChild($doc->createElement('ram:ProprietaryID', einvoicingXmlText((string) $invoiceData['accountRef'])));	// BT-84-0
				}
				if (!empty($invoiceData['bic']) && $this->isEn16931Profile($profile)) {
					$inst = $doc->createElement('ram:PayeeSpecifiedCreditorFinancialInstitution');
					$pm->appendChild($inst);
					$inst->appendChild($doc->createElement('ram:BICID', einvoicingXmlText((string) $invoiceData['bic'])));					// BT-86
				}
			}

			// VAT array by rate (tax breakdown)
			foreach ($invoiceData['taxBreakdown'] as $vals) {		// $vals is one VAT breakdown group (BG-23)
				// Add comment
				$comment = $doc->createComment('VAT rate: '.$vals['tva_tx'].', VAT src code: '.$vals['vat_src_code'].', ExemptionReasonCode: '.$vals['ExemptionReasonCode']);
				$settlement->appendChild($comment);

				$settlement->appendChild(
					$this->buildTaxNode($doc, $vals, $invoiceData['invoiceCurrency'], $invoiceData['vatDueDateTypeCode'] ?? '') 	// ApplicableTradeTax
				);
			}

			// Invoicing period of the document (BG-14 / BT-73 / BT-74), derived from the line periods. Placed
			// after the ApplicableTradeTax nodes and before SpecifiedTradeAllowanceCharge, where
			// HeaderTradeSettlementType declares it from BASIC WL upwards; MINIMUM does not declare it at all
			// and is already excluded by the enclosing condition (issue #572).
			if ($invoiceData['invoicingPeriodStart'] !== null || $invoiceData['invoicingPeriodEnd'] !== null) {
				$comment = $doc->createComment('Invoicing period');
				$settlement->appendChild($comment);

				$settlement->appendChild(
					$this->buildBillingPeriodNode($doc, $invoiceData['invoicingPeriodStart'], $invoiceData['invoicingPeriodEnd'])
				);
			}

			// Discounts
			if (!empty($invoiceData['_globalDiscounts'])) {
				$comment = $doc->createComment('Global discounts');
				$settlement->appendChild($comment);
				foreach ($invoiceData['_globalDiscounts'] as $globaldiscount) {
					$discount = [
						'amount' => number_format($globaldiscount['value'], 2, '.', ''),
						'reason' => $globaldiscount['reason'],
						'code' => '95',
						'taxCategory' => $globaldiscount['categoryVAT'],
						'taxRate' => $globaldiscount['taxRate'], // The tax rate for the discount is the same as the line tax rate. This is a common practice but not mandatory.
					];
					$this->addHeaderDiscount($doc, $settlement, $discount);
				}
			}


			// Payment terms

			// Add comment
			$comment = $doc->createComment('Payment terms');
			$settlement->appendChild($comment);

			$terms = $doc->createElement('ram:SpecifiedTradePaymentTerms');
			$settlement->appendChild($terms);

			$terms->appendChild($doc->createElement('ram:Description', einvoicingXmlText((string) $invoiceData['paymentTermsText'])));

			// Due date is optional (e.g. immediate payment); guard against a null date to avoid a fatal on ->format().
			if (!empty($invoiceData['paymentDueDate'])) {
				$dtNode = $doc->createElement('ram:DueDateDateTime');
				$str = $doc->createElement('udt:DateTimeString', $invoiceData['paymentDueDate']->format('Ymd'));
				$str->setAttribute('format', '102');
				$dtNode->appendChild($str);

				$terms->appendChild($dtNode);
			}
		}

		// Totals

		// Add comment
		$comment = $doc->createComment('Totals');
		$settlement->appendChild($comment);

		$sum = $doc->createElement('ram:SpecifiedTradeSettlementHeaderMonetarySummation');
		$settlement->appendChild($sum);

		// The MINIMUM schema declares only four amounts in TradeSettlementHeaderMonetarySummationType:
		// the tax basis, the tax total, the grand total and the amount due.
		if (!$this->isMinimumProfile($profile)) {
			$sum->appendChild($doc->createElement('ram:LineTotalAmount', number_format($invoiceData['lineTotalAmount'], 2, '.', '')));
			$sum->appendChild($doc->createElement('ram:ChargeTotalAmount', number_format($invoiceData['chargeTotalAmount'], 2, '.', '')));
			$sum->appendChild($doc->createElement('ram:AllowanceTotalAmount', number_format($invoiceData['allowanceTotalAmount'], 2, '.', '')));
		}
		$sum->appendChild($doc->createElement('ram:TaxBasisTotalAmount', number_format($invoiceData['taxBasisTotalAmount'], 2, '.', '')));

		$taxTotal = $doc->createElement('ram:TaxTotalAmount', number_format($invoiceData['taxTotalAmount'], 2, '.', ''));
		$taxTotal->setAttribute('currencyID', $invoiceData['invoiceCurrency']);
		$sum->appendChild($taxTotal);

		$sum->appendChild($doc->createElement('ram:GrandTotalAmount', number_format($invoiceData['grandTotalAmount'], 2, '.', '')));
		if (!$this->isMinimumProfile($profile)) {
			$sum->appendChild($doc->createElement('ram:TotalPrepaidAmount', number_format($invoiceData['totalPrepaidAmount'], 2, '.', '')));
		}
		$sum->appendChild($doc->createElement('ram:DuePayableAmount', number_format($invoiceData['duePayableAmount'], 2, '.', '')));

		// BG-3 is not declared by the MINIMUM schema: its HeaderTradeSettlementType allows only the
		// currency and the monetary summation.
		if (!$this->isMinimumProfile($profile)) {
			// Referenced documents BG-3
			if (!empty($invoiceData['invoiceRefDocs'])) {
				foreach ($invoiceData['invoiceRefDocs'] as $refDoc) {
					$refNode = $doc->createElement('ram:InvoiceReferencedDocument');

					$refNode->appendChild($doc->createElement('ram:IssuerAssignedID', einvoicingXmlText((string) $refDoc['ref'])));

					// The document type (BT-X-...) is a fatal error under EN 16931, where CII-DT-018 only
					// tolerates a TypeCode on an AdditionalReferencedDocument. The EXTENDED and
					// EXTENDED-CTC-FR profiles reinstate it (CII-EXT-DT-018).
					if ($this->isExtendedProfile($profile)) {
						$refNode->appendChild($doc->createElement('ram:TypeCode', einvoicingXmlText((string) $refDoc['type'])));
					}

					// The issue date of the preceding invoice (BT-26) is part of BG-3 in EN 16931, where
					// CII-DT-027 exempts InvoiceReferencedDocument from the ban on FormattedIssueDateTime.
					// The French CTC-FR rule BR-FR-CO-05 makes it mandatory, with a "fatal" flag: a credit
					// note (BT-3 = 381) whose reference carries no date is rejected. So it belongs to every
					// profile, not only to EXTENDED.
					if (!empty($refDoc['date'])) {
						$dateNode = $doc->createElement('ram:FormattedIssueDateTime');
						$str = $doc->createElement('qdt:DateTimeString', $refDoc['date']->format('Ymd'));
						$str->setAttribute('format', '102');
						$dateNode->appendChild($str);
						$refNode->appendChild($dateNode);
					}

					$settlement->appendChild($refNode);
				}
			}
		}

		$xml = $doc->saveXML();

		// XML 1.0 admits no C0 control character other than tab, line feed and carriage return, neither as a
		// character nor as a numeric reference. A description pasted from a PDF brings them in (0x0B is the
		// usual one) and the platform then answers HTTP 400. A byte below 0x80 never appears inside a UTF-8
		// sequence, so this cannot cut a character in half.
		$xml = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml);

		return $xml;
	}

	/**
	 * Build a single line item node.
	 *
	 * @param DOMDocument 		$doc		Document to create nodes in
	 * @param array 			$line 		Line data
	 * @param string 			$profile 	Profile (used to conditionally include certain nodes)
	 *
	 * @return DOMElement
	 */
	private function buildLineItem(DOMDocument $doc, array $line, string $profile)
	{
		$el = $doc->createElement('ram:IncludedSupplyChainTradeLineItem');

		// ID
		$docLine = $doc->createElement('ram:AssociatedDocumentLineDocument');
		$el->appendChild($docLine);
		$docLine->appendChild($doc->createElement('ram:LineID', einvoicingXmlText((string) $line['lineid'])));

		// Product
		$prod = $doc->createElement('ram:SpecifiedTradeProduct');
		$el->appendChild($prod);
		if (trim((string) ($line['prodsellerid'] ?? '')) !== '') {
			$prod->appendChild(
				$doc->createElement('ram:SellerAssignedID', einvoicingXmlText((string) $line['prodsellerid']))
			);
		}
		// BT-156, the buyer's own code for the item. Absent from the BASIC schema of the product.
		if ($this->isEn16931Profile($profile) && trim((string) ($line['prodbuyerid'] ?? '')) !== '') {
			$prod->appendChild(
				$doc->createElement('ram:BuyerAssignedID', einvoicingXmlText((string) $line['prodbuyerid']))
			);
		}
		$prod->appendChild($doc->createElement('ram:Name', einvoicingXmlText($line['prodname'])));
		if (!empty($line['proddesc'])) {
			$prod->appendChild($doc->createElement('ram:Description', einvoicingXmlText($line['proddesc'])));
		}

		// Price
		$price = $doc->createElement('ram:SpecifiedLineTradeAgreement');
		$el->appendChild($price);

		// BT-132, the line of the buyer's order (BT-13) this line bills. Absent from the BASIC schema, and
		// EN 16931 allows its LineID only: the order itself is the one of the header.
		if ($this->isEn16931Profile($profile) && trim((string) ($line['buyerorderlineid'] ?? '')) !== '') {
			$orderLine = $doc->createElement('ram:BuyerOrderReferencedDocument');
			$orderLine->appendChild($doc->createElement('ram:LineID', einvoicingXmlText(trim((string) $line['buyerorderlineid']))));
			$price->appendChild($orderLine);
		}

		// This section seems not required.
		// It can be used if the price base is including tax (TTC) and without discount (= Catalog public unit price for individual customers)
		if (isset($line['grosspriceamount'])) {
			$gross = $doc->createElement('ram:GrossPriceProductTradePrice');
			$price->appendChild($gross);
			$gross->appendChild($doc->createElement('ram:ChargeAmount', number_format($line['grosspriceamount'], self::getUnitPriceDecimals(), '.', '')));
		}

		// Mandatory by Factur-X, EN 16931
		// This is the unit price excluding tax. If it does not contains the discount, the discount must be declared into AllowanceCharge.
		$net = $doc->createElement('ram:NetPriceProductTradePrice');
		$price->appendChild($net);
		$net->appendChild($doc->createElement('ram:ChargeAmount', number_format($line['netpriceamount'], self::getUnitPriceDecimals(), '.', '')));


		// Quantity
		$deliv = $doc->createElement('ram:SpecifiedLineTradeDelivery');
		$el->appendChild($deliv);

		$qty = $doc->createElement('ram:BilledQuantity', number_format($line['billedquantity'], self::MAX_DECIMALS_QUANTITY, '.', ''));
		$qty->setAttribute('unitCode', $line['billedquantityunitcode']);
		$deliv->appendChild($qty);

		// VAT
		$sett = $doc->createElement('ram:SpecifiedLineTradeSettlement');
		$el->appendChild($sett);


		// Add the VAT block for the line
		$tax = $doc->createElement('ram:ApplicableTradeTax');
		$sett->appendChild($tax);

		// Add a XML comment to help debug
		$comment = $doc->createComment('VAT rate: '.$line['tva_tx'].', VAT src code: '.$line['vat_src_code']);
		$tax->appendChild($comment);


		$tax->appendChild($doc->createElement('ram:TypeCode', 'VAT'));

		// The exemption reason belongs to the line on EXTENDED only: BR-FXEXT-E-08 counts a line towards
		// its exempt breakdown (BT-116) solely when the line repeats the same reason code and text. Every
		// profile below states the opposite - the EN 16931 schematron reports ram:ExemptionReason here as
		// "not used in the given context", which the platform returns as REJ_COH (issue #974). The VAT
		// breakdown carries it whatever the profile. Order follows the CII D22B sequence of TradeTaxType.
		$lineExemptionReason = '';
		$lineExemptionReasonCode = '';
		if ($this->isExtendedProfile($profile)) {
			$lineExemptionReason = (string) ($line['ExemptionReason'] ?? '');
			$lineExemptionReasonCode = (string) ($line['ExemptionReasonCode'] ?? '');
		}
		if ($lineExemptionReason !== '') {
			$tax->appendChild($doc->createElement('ram:ExemptionReason', einvoicingXmlText($lineExemptionReason)));
		}
		$tax->appendChild($doc->createElement('ram:CategoryCode', einvoicingXmlText((string) $line['categoryCode'])));
		if ($lineExemptionReasonCode !== '') {
			$tax->appendChild($doc->createElement('ram:ExemptionReasonCode', einvoicingXmlText((string) $lineExemptionReasonCode)));
		}
		// BR-O-05: a line declaring an operation outside the scope of VAT carries no rate (BT-152). Writing
		// "0.00" there is not the same statement as writing nothing: it would claim a zero rated operation.
		if ((string) $line['categoryCode'] !== 'O') {
			$tax->appendChild($doc->createElement('ram:RateApplicablePercent', einvoicingXmlText((string) $line['rateApplicablePercent'])));
		}

		// Billing period for the line (BG-26 / BT-134 / BT-135). Must be placed after ApplicableTradeTax
		// and before SpecifiedTradeAllowanceCharge (discount below) per the CII D22B schema sequence.
		if ($line['linePeriodStart'] !== null || $line['linePeriodEnd'] !== null) {
			$sett->appendChild($this->buildBillingPeriodNode($doc, $line['linePeriodStart'], $line['linePeriodEnd']));
		}

		if ($line['discountPercent']) {
			$discount = [
				'basis' => $line['netpriceamount'] * $line['billedquantity'],	// The base amount for the discount is the line net price * quantity.
				'amount' => $line['netpriceamount'] * $line['billedquantity'] * $line['discountPercent'] / 100,
				'percent' => $line['discountPercent'],
				'taxCategory' => $line['categoryCode'],
				'taxRate' => $line['rateApplicablePercent'], // The tax rate for the discount is the same as the line tax rate.
				'code' => '95', // '95' is the code for "Promotion discount" can be replaced by a reason.
			];
			$this->addLineDiscount($doc, $sett, $discount);
		}


		// Total line
		$sum = $doc->createElement('ram:SpecifiedTradeSettlementLineMonetarySummation');
		$sett->appendChild($sum);
		$sum->appendChild($doc->createElement('ram:LineTotalAmount', number_format($line['lineTotalAmount'], 2, '.', '')));

		// The deposit this line deducts is referenced here as well as at document level in BG-3:
		// XP Z12-014 3.2.19, first option - the one this module follows - marks the reprise line with
		// EXT-FR-FE-BG-06, a ram:InvoiceReferencedDocument whose TypeCode (EXT-FR-FE-137) is 386. Not
		// the TypeCode 130 AdditionalReferencedDocument this used to write: that slot is BT-128, what
		// the line bills (issue #912). LineTradeSettlementType declares it from EXTENDED up only.
		if (!empty($line['isDepositLine']) && $this->isExtendedProfile($profile)) {
			$depositRef = trim((string) ($line['depositInvoiceRef'] ?? ''));

			// 'NA' is the placeholder the line defaults carry, and an empty IssuerAssignedID would be
			// refused by BR-FR-01/EXT-FR-FE-136 the way an empty BT-25 is at document level.
			if ($depositRef !== '' && $depositRef !== 'NA') {
				$refNode = $doc->createElement('ram:InvoiceReferencedDocument');
				$refNode->appendChild($doc->createElement('ram:IssuerAssignedID', einvoicingXmlText($depositRef)));
				$refNode->appendChild($doc->createElement('ram:TypeCode', '386'));

				if (!empty($line['depositInvoiceDate'])) {
					$dateNode = $doc->createElement('ram:FormattedIssueDateTime');
					$str = $doc->createElement('qdt:DateTimeString', $line['depositInvoiceDate']->format('Ymd'));
					$str->setAttribute('format', '102');
					$dateNode->appendChild($str);
					$refNode->appendChild($dateNode);
				}

				$sett->appendChild($refNode);
			}
		}

		return $el;
	}

	/**
	 * Build the seller or buyer party node.
	 *
	 * @param \DOMDocument 		$doc			Document to create nodes in
	 * @param \DOMElement  		$agreement 		Parent agreement node to append to
	 * @param array       		$data      		Invoice data array
	 * @param string      		$type      		'seller' or 'buyer'
	 * @param bool        		$wrap			Whether to wrap in SellerTradeParty/BuyerTradeParty (true for main parties, false for ship to party)
	 * @param bool        		$minimal		Whether to emit only mandatory fields (used for building the ShipToTradeParty)
	 * @param string      		$profile   		Profile being built, to skip the groups it does not define
	 *
	 * @return void
	 */
	private function buildParty($doc, $agreement, $data, $type, $wrap = true, $minimal = false, $profile = '')
	{
		if ($wrap) {
			$tag = $type === 'seller' ? 'ram:SellerTradeParty' : 'ram:BuyerTradeParty';
			$node = $doc->createElement($tag);
			$agreement->appendChild($node);
		} else {
			$node = $agreement;
		}

		$prefix = $type;

		// ID / GlobalID — only one of the two may be present. If GlobalID is present, omit the ID to avoid XSD validation errors
		// The MINIMUM schema declares neither: its TradePartyType starts at ram:Name, and the party is
		// identified there by its ram:SpecifiedLegalOrganization/ram:ID instead. Left out in minimal mode
		// too: on the deliver-to party the term is BT-71, which identifies the place goods are delivered to
		// and not the buyer company (issue #920).
		if (!$minimal && !$this->isMinimumProfile($profile)) {
			// BT-29 without scheme: the identifier the buyer gave to the seller (its vendor code, issue #1151).
			// TradePartyType declares ram:ID before ram:GlobalID, both repeatable, so the two coexist.
			if ($type === 'seller' && trim((string) ($data['sellerids'] ?? '')) !== '') {
				$node->appendChild($doc->createElement('ram:ID', einvoicingXmlText((string) $data['sellerids'])));
			}
			if (!empty($data[$prefix . 'GlobalIds'])) {
				foreach ($data[$prefix . 'GlobalIds'] as $globalId) {
					$g = $doc->createElement('ram:GlobalID', einvoicingXmlText((string) $globalId['value']));
					$g->setAttribute('schemeID', $globalId['schemeID']);
					$node->appendChild($g);
				}
			} elseif ($type !== 'seller' && !empty($data[$prefix . 'ids'])) {
				// The ram:ID variant of the same term. Nothing to write when the party identifier is
				// deliberately not declared: BT-29 and BT-46 are optional, and an empty element would
				// be refused by PEPPOL-EN16931-R008.
				$node->appendChild($doc->createElement('ram:ID', einvoicingXmlText((string) $data[$prefix . 'ids'])));
			}

			// SIRET of the seller (BT-29 under scheme 0009) on a B2G invoice, which BR-FR-CPRO-03 and
			// BR-FR-CPRO-09 require. Kept to the EXTENDED profiles like its buyer twin below.
			if ($type === 'seller' && $this->isExtendedProfile($profile) && !empty($data['sellerChorusSiret'])) {
				$siret = $doc->createElement('ram:GlobalID', einvoicingXmlText($data['sellerChorusSiret']));
				$siret->setAttribute('schemeID', EInvoicing::SCHEME_FR_SIRET);
				$node->appendChild($siret);
			}

			// SIRET of the buyer (BT-46 under scheme 0009), which BR-FR-CPRO-10 makes mandatory on a B2G
			// invoice: Chorus Pro routes on the establishment, where BT-47 carries the legal entity (SIREN
			// under 0002). It comes on top of the identifier the setup already declares - the reference
			// document of Annexe B carries 0088, 0009 and 0224 side by side - so it needs the same EXTENDED
			// profile as the routing code below, and the same restriction to the buyer party.
			if ($type === 'buyer' && $this->isExtendedProfile($profile) && !empty($data['buyerChorusSiret'])) {
				$siret = $doc->createElement('ram:GlobalID', einvoicingXmlText($data['buyerChorusSiret']));
				$siret->setAttribute('schemeID', EInvoicing::SCHEME_FR_SIRET);
				$node->appendChild($siret);
			}

			// Routing code of the buyer (BT-46 under scheme 0224), where BR-FR-CPRO-11 and BR-FR-CPRO-13 read
			// the Chorus Pro "code service exécutant". It is a second ram:GlobalID, which only the EXTENDED
			// profiles accept (FX-SCH-A-000164 caps that element at one occurrence below them), and it belongs
			// to the buyer alone, which the guard above already restricts it to (issue #678).
			if ($type === 'buyer' && $this->isExtendedProfile($profile) && !empty($data['buyerRoutingCode'])) {
				$routing = $doc->createElement('ram:GlobalID', einvoicingXmlText($data['buyerRoutingCode']));
				$routing->setAttribute('schemeID', EInvoicing::SCHEME_FR_ROUTING_CODE);
				$node->appendChild($routing);
			}
		}

		$node->appendChild($doc->createElement('ram:Name', einvoicingXmlText($data[$prefix . 'name'])));

		// Legal org
		if (!$minimal) {
			$legal = $doc->createElement('ram:SpecifiedLegalOrganization');
			$node->appendChild($legal);
			$id = $doc->createElement('ram:ID', einvoicingXmlText((string) $data[$prefix . 'LegalOrgId']));
			$id->setAttribute('schemeID', $data[$prefix . 'LegalOrgScheme']);
			$legal->appendChild($id);
			// LegalOrganizationType is reduced to ram:ID by the MINIMUM schema.
			// The trading name (BT-28 for the seller, BT-45 for the buyer) is optional and the norm
			// only asks for it when it differs from the party name, so an absent one is written as
			// nothing at all: an empty element would be refused by PEPPOL-EN16931-R008 (issue #695).
			if (!$this->isMinimumProfile($profile) && !empty($data[$prefix . 'TradingName'])) {
				$legal->appendChild(
					$doc->createElement('ram:TradingBusinessName', einvoicingXmlText((string) $data[$prefix . 'TradingName']))
				);
			}
		}

		// Contact
		// ram:DefinedTradeContact is created only when a sub-field is present, otherwise $contact stays null
		// and appendChild() fatals. Skipped in minimal mode: the CII syntax binding forbids a contact on the
		// deliver-to party (CII-SR-312). The fax is deliberately absent: EN16931 has no business term for it
		// and CII-SR-236 / CII-SR-265 forbid ram:FaxUniversalCommunication.
		if (!$minimal
			&& $this->isEn16931Profile($profile)
			&& (!empty($data[$prefix . 'contactpersonname'])
			|| !empty($data[$prefix . 'contactdepartmentname'])
			|| !empty($data[$prefix . 'contactphoneno'])
			|| !empty($data[$prefix . 'contactemailaddr']))) {
			$contact = $doc->createElement('ram:DefinedTradeContact');
			$node->appendChild($contact);

			if (!empty($data[$prefix . 'contactpersonname'])) {
				$contact->appendChild($doc->createElement('ram:PersonName', einvoicingXmlText($data[$prefix . 'contactpersonname'])));
			}

			if (!empty($data[$prefix . 'contactdepartmentname'])) {
				$contact->appendChild($doc->createElement('ram:DepartmentName', einvoicingXmlText($data[$prefix . 'contactdepartmentname'])));
			}

			if (!empty($data[$prefix . 'contactphoneno'])) {
				$phone = $doc->createElement('ram:TelephoneUniversalCommunication');
				$contact->appendChild($phone);
				$phone->appendChild($doc->createElement('ram:CompleteNumber', einvoicingXmlText((string) $data[$prefix . 'contactphoneno'])));
			}

			// No ram:FaxUniversalCommunication here on purpose, see the comment above. The
			// 'contactfaxno' key is still filled and still read back from incoming invoices
			// (CommonProtocol::...), it is only never written out.

			if (!empty($data[$prefix . 'contactemailaddr'])) {
				$email = $doc->createElement('ram:EmailURIUniversalCommunication');
				$contact->appendChild($email);
				$email->appendChild($doc->createElement('ram:URIID', einvoicingXmlText((string) $data[$prefix . 'contactemailaddr'])));
			}
		}


		// Address
		$addr = $doc->createElement('ram:PostalTradeAddress');
		$node->appendChild($addr);

		// TradeAddressType is reduced to the country code by the MINIMUM schema
		if (!$this->isMinimumProfile($profile)) {
			// The post code (BT-38, BT-53) and the city (BT-37, BT-52) are optional terms: an absent one
			// is written as nothing at all, an empty element being refused by PEPPOL-EN16931-R008. Only
			// the country below is mandatory, and the caller has already refused a party without one.
			if (!empty($data[$prefix . 'postcode'])) {
				$addr->appendChild($doc->createElement('ram:PostcodeCode', einvoicingXmlText((string) $data[$prefix . 'postcode'])));
			}
			// The three address lines the norm has: BT-35/36/162 for the seller, BT-50/51/163 for the
			// buyer. XSD order inside TradeAddressType is PostcodeCode, LineOne, LineTwo, LineThree,
			// CityName, CountryID - the elements are written in that order and nowhere else.
			if (!empty($data[$prefix . 'lineone'])) {
				$addr->appendChild($doc->createElement('ram:LineOne', einvoicingXmlText($data[$prefix . 'lineone'])));
			}
			if (!empty($data[$prefix . 'linetwo'])) {
				$addr->appendChild($doc->createElement('ram:LineTwo', einvoicingXmlText($data[$prefix . 'linetwo'])));
			}
			if (!empty($data[$prefix . 'linethree'])) {
				$addr->appendChild($doc->createElement('ram:LineThree', einvoicingXmlText($data[$prefix . 'linethree'])));
			}
			if (!empty($data[$prefix . 'city'])) {
				$addr->appendChild($doc->createElement('ram:CityName', einvoicingXmlText($data[$prefix . 'city'])));
			}
		}
		$addr->appendChild($doc->createElement('ram:CountryID', einvoicingXmlText((string) $data[$prefix . 'country'])));

		// URIUniversalCommunication. Not declared by the MINIMUM schema.
		if (!$minimal && !$this->isMinimumProfile($profile) && !empty($data[$prefix . 'CommunicationUriScheme']) && !empty($data[$prefix . 'CommunicationUri'])) {
			$uri = $doc->createElement('ram:URIUniversalCommunication');
			$node->appendChild($uri);
			$uriid = $doc->createElement('ram:URIID', einvoicingXmlText((string) $data[$prefix . 'CommunicationUri']));			// Example 315143296_1939
			$uriid->setAttribute('schemeID', $data[$prefix . 'CommunicationUriScheme']);			// Example 0225
			$uri->appendChild($uriid);
		}

		// VAT
		// The party declares the tax registrations built for it: a seller that charges no VAT declares its
		// SIREN as BT-32 (schemeID FC) where a seller that does declares its VAT number as BT-31 (schemeID
		// VA). Writing only the latter left an exempt seller with no registration at all and every exempt
		// line then tripped BR-E-02 (issue #560).
		if (!$minimal) {
			$registrations = array();
			if (!empty($data[$prefix . 'TaxRegistations']) && is_array($data[$prefix . 'TaxRegistations'])) {
				foreach ($data[$prefix . 'TaxRegistations'] as $registration) {
					if (is_array($registration) && !empty($registration['type']) && !empty($registration['value'])) {
						$registrations[] = $registration;
					}
				}
			}
			if (empty($registrations) && !empty($data[$prefix . 'vatnumber'])) {
				$registrations[] = array('type' => 'VA', 'value' => $data[$prefix . 'vatnumber']);
			}

			foreach ($registrations as $registration) {
				$tax = $doc->createElement('ram:SpecifiedTaxRegistration');
				$id = $doc->createElement('ram:ID', einvoicingXmlText((string) $registration['value']));
				$id->setAttribute('schemeID', $registration['type']);
				$tax->appendChild($id);
				$node->appendChild($tax);
			}
		}
	}

	/**
	 * Build a <ram:ShipToTradeParty> element when the shipping address actually differs from the
	 * billing (buyer) address and carries a resolvable country code.
	 *
	 * Returns null when no distinct ship-to party must be emitted, in which case the caller is
	 * expected to fall back to the upstream behaviour (ship-to = buyer), keeping the
	 * ApplicableHeaderTradeDelivery/ShipToTradeParty node always present (intracommunity requirement).
	 *
	 * @param DOMDocument $doc   Document to create nodes in
	 * @param array       $bill  Billing address: keys address, zip, town, country (alpha-2)
	 * @param array       $ship  Shipping address: keys name, address, zip, town, country (alpha-2)
	 * @return DOMElement|null   The ShipToTradeParty node, or null to fall back to the buyer party
	 */
	private function buildShipToTradeParty(DOMDocument $doc, array $bill, array $ship)
	{
		// BR-57: a postal address present in the XML must carry a non-empty CountryID. Without a
		// resolvable country we cannot emit a valid BG-15, so we skip the contact ship-to entirely.
		if (empty($ship['country'])) {
			return null;
		}

		// Normalized comparison (case / whitespace) to avoid false positives that would emit a
		// redundant BG-15 identical to the buyer address.
		$norm = function ($s) {
			$s = preg_replace('/\s+/', ' ', trim((string) ($s ?? '')));
			return function_exists('mb_strtoupper') ? mb_strtoupper($s, 'UTF-8') : strtoupper($s);
		};
		$billKey = array($norm($bill['address'] ?? ''), $norm($bill['zip'] ?? ''), $norm($bill['town'] ?? ''), $norm($bill['country'] ?? ''));
		$shipKey = array($norm($ship['address'] ?? ''), $norm($ship['zip'] ?? ''), $norm($ship['town'] ?? ''), $norm($ship['country'] ?? ''));
		if ($billKey === $shipKey) {
			return null;
		}

		$node = $doc->createElement('ram:ShipToTradeParty');

		// BT-70 Deliver-to party name (optional).
		if (!empty($ship['name'])) {
			$node->appendChild($doc->createElement('ram:Name', einvoicingXmlText($ship['name'])));
		}

		// BG-15 Deliver-to address.
		$addr = $doc->createElement('ram:PostalTradeAddress');
		$node->appendChild($addr);

		// CII XSD order for PostalTradeAddress: PostcodeCode BEFORE LineOne (counter-intuitive).
		if (!empty($ship['zip'])) {
			$addr->appendChild($doc->createElement('ram:PostcodeCode', einvoicingXmlText((string) $ship['zip'])));
		}
		// BT-75/76/165: the deliver-to address has three lines too. The caller splits the free text
		// field Dolibarr stores; a single-line address keeps landing on LineOne alone.
		$shiplines = array(
			$ship['lineone'] ?? $ship['address'] ?? '',
			$ship['linetwo'] ?? '',
			$ship['linethree'] ?? '',
		);
		foreach (array('ram:LineOne', 'ram:LineTwo', 'ram:LineThree') as $rank => $element) {
			if (!empty($shiplines[$rank])) {
				$addr->appendChild($doc->createElement($element, einvoicingXmlText($shiplines[$rank])));
			}
		}
		if (!empty($ship['town'])) {
			$addr->appendChild($doc->createElement('ram:CityName', einvoicingXmlText($ship['town'])));
		}
		// CountryID is mandatory whenever the address block exists (BR-57). Guaranteed non-empty here.
		$addr->appendChild($doc->createElement('ram:CountryID', einvoicingXmlText((string) $ship['country'])));

		return $node;
	}

	/**
	 * Build a ram:BillingSpecifiedPeriod node.
	 *
	 * The same type serves BT-73 / BT-74 (BG-14, the period the invoice covers) and BT-134 / BT-135 (BG-26, the
	 * period a line covers). One side alone is a period the norm accepts - BR-CO-19 asks for the start date or the
	 * end date - so each date is written only if it is there.
	 *
	 * @param \DOMDocument 			$doc 	Document to create nodes in
	 * @param ?\DateTimeInterface	$start 	Start of the period, null to leave BT-73 / BT-134 out
	 * @param ?\DateTimeInterface	$end 	End of the period, null to leave BT-74 / BT-135 out
	 * @return \DOMElement
	 */
	private function buildBillingPeriodNode($doc, $start, $end)
	{
		$period = $doc->createElement('ram:BillingSpecifiedPeriod');

		if ($start !== null) {
			$startNode = $doc->createElement('ram:StartDateTime');
			$startStr = $doc->createElement('udt:DateTimeString', $start->format('Ymd'));
			$startStr->setAttribute('format', '102');
			$startNode->appendChild($startStr);
			$period->appendChild($startNode);
		}

		if ($end !== null) {
			$endNode = $doc->createElement('ram:EndDateTime');
			$endStr = $doc->createElement('udt:DateTimeString', $end->format('Ymd'));
			$endStr->setAttribute('format', '102');
			$endNode->appendChild($endStr);
			$period->appendChild($endNode);
		}

		return $period;
	}

	/**
	 * Build a tax node.
	 *
	 * @param \DOMDocument 		$doc 		Document to create nodes in
	 * @param array       		$vals 		One VAT breakdown group (BG-23): rate, category, exemption and totals
	 * @param string       		$currency 	Currency code
	 * @param string       		$dueDateTypeCode 	BT-8, VAT point date code ('5', '29' or '72'), empty to omit it
	 * @return \DOMElement
	 */
	private function buildTaxNode($doc, $vals, $currency, $dueDateTypeCode = '')
	{
		$tax = $doc->createElement('ram:ApplicableTradeTax');

		$tax->appendChild($doc->createElement('ram:CalculatedAmount', number_format($vals['totalTVA'], 2, '.', '')));

		$tax->appendChild($doc->createElement('ram:TypeCode', 'VAT'));

		if ($vals['ExemptionReason']) {
			$tax->appendChild($doc->createElement('ram:ExemptionReason', einvoicingXmlText((string) $vals['ExemptionReason'])));
		}

		$tax->appendChild($doc->createElement('ram:BasisAmount', number_format($vals['totalHT'], 2, '.', '')));

		$tax->appendChild($doc->createElement('ram:CategoryCode', einvoicingXmlText((string) $vals['categoryVAT'])));

		if ($vals['ExemptionReasonCode']) {
			$tax->appendChild($doc->createElement('ram:ExemptionReasonCode', einvoicingXmlText((string) $vals['ExemptionReasonCode'])));
		}

		if (!empty($dueDateTypeCode)) {		// BT-8, placed before the rate per the CII D22B sequence
			$tax->appendChild($doc->createElement('ram:DueDateTypeCode', einvoicingXmlText((string) $dueDateTypeCode)));
		}

		// BT-119 comes from the group itself, never from the key it is filed under: that key identifies
		// the group (category, rate and exemption reason together) and is not a number.
		$tax->appendChild($doc->createElement('ram:RateApplicablePercent', number_format((float) $vals['tva_tx'], 2, '.', '')));

		return $tax;
	}

	/**
	 * Build an allowance charge node (discount or charge).
	 *
	 * @param \DOMDocument 		$doc			Document to create nodes in
	 * @param float|null        $amount 		Amount of the discount/charge (final amount after calculation)
	 * @param float|null        $percent 		Percentage of the discount/charge
	 * @param float|null        $basisAmount 	Base amount for percentage calculation
	 * @param bool        		$isCharge 		Whether this is a charge (true) or a discount (false)
	 * @param string|null       $reason 		Reason for the discount/charge (optional)
	 * @param string|null       $reasonCode 	Code for the reason (optional, can be used instead of reason or together with reason)
	 * @param string            $taxCategory 	Tax category code
	 * @param float             $taxRate 		Tax rate applicable to this discount/charge
	 * @param bool              $withCategoryTradeTax	Whether to emit ram:CategoryTradeTax. Mandatory on a document-level
	 *                                                  allowance/charge (BT-95/BT-96, BT-102/BT-103), forbidden on a
	 *                                                  line-level one (CII-SR-191)
	 *
	 * @return \DOMElement
	 */
	private function buildAllowanceChargeNode(
		DOMDocument $doc,
		$amount = null,
		$percent = null,
		$basisAmount = null,
		$isCharge = false,
		$reason = null,
		$reasonCode = null,
		$taxCategory = 'S',
		$taxRate = 20.0,
		$withCategoryTradeTax = true
	) {
		$node = $doc->createElement('ram:SpecifiedTradeAllowanceCharge');

		// Indicator (remise ou charge)
		$indicator = $doc->createElement('ram:ChargeIndicator');
		$indicatorValue = $doc->createElement('udt:Indicator', $isCharge ? 'true' : 'false');
		$indicator->appendChild($indicatorValue);
		$node->appendChild($indicator);

		// Percent (optionnel)
		if ($percent !== null) {
			$node->appendChild($doc->createElement('ram:CalculationPercent', number_format($percent, 2, '.', '')));
		}

		// Basis amount (optionnel)
		if ($basisAmount !== null) {
			$node->appendChild($doc->createElement('ram:BasisAmount', number_format($basisAmount, 2, '.', '')));
		}

		// Amount (final discount/charge)
		if ($amount !== null) {
			$node->appendChild($doc->createElement('ram:ActualAmount', number_format($amount, 2, '.', '')));
		}

		// reasonCode
		if ($reasonCode !== null) {
			$node->appendChild($doc->createElement('ram:ReasonCode', einvoicingXmlText((string) $reasonCode)));
		}

		// Reason
		if ($reason !== null) {
			$node->appendChild($doc->createElement('ram:Reason', einvoicingXmlText((string) $reason)));
		}

		// Tax (important Factur-X). Document level only: on a line the VAT of the discount is already
		// carried by the line's own ram:ApplicableTradeTax, and CII-SR-191 forbids it here.
		if ($withCategoryTradeTax) {
			$taxNode = $doc->createElement('ram:CategoryTradeTax');

			$taxNode->appendChild($doc->createElement('ram:TypeCode', 'VAT'));
			$taxNode->appendChild($doc->createElement('ram:CategoryCode', einvoicingXmlText((string) $taxCategory)));
			$taxNode->appendChild($doc->createElement('ram:RateApplicablePercent', number_format($taxRate, 2, '.', '')));

			$node->appendChild($taxNode);
		}

		return $node;
	}

	/**
	 * Add a discount line to a line trade agreement node.
	 *
	 * @param \DOMDocument 		$doc					Document to create nodes in
	 * @param \DOMElement  		$lineTradeAgreement 	Node representing the line trade agreement to append the discount to
	 * @param array 			$discount 				Array containing discount data (amount, percent, basis, reason, code, taxCategory, taxRate)
	 *
	 * @return void
	 */
	private function addLineDiscount(DOMDocument $doc, DOMElement $lineTradeAgreement, array $discount)
	{

		$node = $this->buildAllowanceChargeNode(
			$doc,
			$discount['amount'] ?? null,
			$discount['percent'] ?? null,
			$discount['basis'] ?? null,
			false,
			$discount['reason'] ?? null,
			$discount['code'] ?? null,
			$discount['taxCategory'] ?? 'S',
			$discount['taxRate'] ?? 20.0,
			false			// No ram:CategoryTradeTax on a line-level allowance (CII-SR-191)
		);

		$lineTradeAgreement->appendChild($node);
	}

	/**
	 * Add a discount or charge to the header settlement node.
	 *
	 * @param \DOMDocument 		$doc				Document to create nodes in
	 * @param \DOMElement  		$headerSettlement 	Node representing the header settlement to append the discount/charge to
	 * @param array 			$discount 			Array containing discount/charge data (amount, percent, basis, reason, code, taxCategory, taxRate)
	 *
	 * @return void
	 */
	private function addHeaderDiscount(DOMDocument $doc, DOMElement $headerSettlement, array $discount)
	{
		$node = $this->buildAllowanceChargeNode(
			$doc,
			$discount['amount'] ?? null,
			$discount['percent'] ?? null,
			$discount['basis'] ?? null,
			false,
			$discount['reason'] ?? null,
			$discount['code'] ?? null,
			$discount['taxCategory'] ?? 'S',
			$discount['taxRate'] ?? 20.0
		);

		$headerSettlement->appendChild($node);
	}


	// Received self-billed documents (issue #1080): written by the BUYER on behalf of the seller, so this
	// Dolibarr is the seller and books a sale, a draft customer invoice of the buyer, never a supplier
	// invoice. Already issued by the buyer, its e-invoice gets STATUS_SELF_BILLED and is never sent.
	// A document that cannot be imported is recorded with the reason, and the run goes on.

	/**
	 * Dolibarr type of a self-billed document, null when the code is not a self-billed one.
	 *
	 * The factored ones (501, 473, 502) are the same documents, only paid to the factor (BT-59).
	 *
	 * @param	?string		$documenttypecode	BT-3
	 * @return	?int							Facture::TYPE_*, null if not self-billed
	 */
	public static function selfBilledDolibarrType($documenttypecode)
	{
		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)

		$map = array(
			'389' => Facture::TYPE_STANDARD,
			'501' => Facture::TYPE_STANDARD,
			'500' => Facture::TYPE_DEPOSIT,
			'471' => Facture::TYPE_REPLACEMENT,
			'473' => Facture::TYPE_REPLACEMENT,
			'261' => Facture::TYPE_CREDIT_NOTE,
			'502' => Facture::TYPE_CREDIT_NOTE,
		);

		$code = (int) trim((string) $documenttypecode);	// The keys of $map are read as integers

		return array_key_exists($code, $map) ? $map[$code] : null;
	}

	/**
	 * Import a received self-billed document as a draft customer invoice of the buyer who issued it.
	 *
	 * Opens its own transaction, counted in $this->openedTransactions and closed by
	 * createSupplierInvoiceFromSource() like the supplier import's.
	 *
	 * @param	array<string,mixed>				$parsedHeader			Header of the received document
	 * @param	array<int,array<string,mixed>>	$parsedLines			Its lines
	 * @param	string							$tempFile				Working copy of the received document
	 * @param	?string							$readableViewFile		Readable view sent by the access point
	 * @param	string							$tempFileReadableView	Working copy of the readable view
	 * @param	array<string,string>			$otherFormats			Other documents of the flow, by docType
	 * @return	array{res:int, message:string, element:string, created?:int, notimported?:int}	res > 0 id of the customer invoice; 0 not imported, with 'notimported' and the reason in 'message'; < 0 error
	 */
	protected function importSelfBilledDocument(array $parsedHeader, array $parsedLines, $tempFile, $readableViewFile, $tempFileReadableView, array $otherFormats)
	{
		global $db, $user, $langs, $mysoc;

		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)
		require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)

		$langs->loadLangs(array('bills', 'einvoicing@einvoicing'));

		$code = (string) ($parsedHeader['documenttypecode'] ?? '');
		$ref = trim((string) ($parsedHeader['documentno'] ?? ''));
		$type = self::selfBilledDolibarrType($code);

		// The seller of a self-billed document received here must be this company
		$sellerCheck = $this->selfBilledSellerIsMyCompany($parsedHeader, $mysoc);
		if ($sellerCheck !== '') {
			return $this->selfBilledNotImported($langs->transnoentitiesnoconv('SelfBilledSellerIsNotMyCompany', $ref, $sellerCheck));
		}

		// The buyer is the one who wrote the document: our customer. Matched on its identifiers only.
		$buyerInfo = array(
			'sellercountry' => $parsedHeader['buyercountry'] ?? '',
			'sellerGlobalIds' => $parsedHeader['buyerGlobalIds'] ?? array(),
			'sellerLegalOrgId' => $parsedHeader['buyerLegalOrgId'] ?? '',
			'sellerLegalOrgScheme' => $parsedHeader['buyerLegalOrgScheme'] ?? '',
			'sellerTaxRegistations' => empty($parsedHeader['buyervatnumber']) ? array() : array('VA' => $parsedHeader['buyervatnumber']),
		);
		$found = $this->findThirdpartyFromEInvoiceSeller($buyerInfo);
		$socId = (int) $found['res'];
		if ($socId == 0 && $this->countThirdpartiesWithSiren((string) ($parsedHeader['buyerLegalOrgId'] ?? '')) > 1) {
			$socId = -2;	// fetch() by SIREN finds nothing when several carry it: ambiguous, not missing
		}
		if ($socId <= 0) {
			$who = trim((string) ($parsedHeader['buyername'] ?? '') . ' ' . (string) ($parsedHeader['buyerLegalOrgId'] ?? '') . ' ' . (string) ($parsedHeader['buyervatnumber'] ?? ''));
			$key = ($socId == -2 ? 'SelfBilledBuyerAmbiguous' : 'SelfBilledBuyerNotFound');
			return $this->selfBilledNotImported($langs->transnoentitiesnoconv($key, $ref, $who));
		}

		$db->begin();
		$this->openedTransactions++;

		// Imported before: the same document of the same customer
		$existingId = $this->findSelfBilledInvoice($ref, $socId);
		if ($existingId < 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to look for an earlier import of self-billed document ' . $ref . ': ' . $db->lasterror());
		}
		if ($existingId > 0) {
			return array('res' => $existingId, 'element' => 'facture', 'created' => 0, 'message' => 'Self-billed document ' . $ref . ' already imported as customer invoice id ' . $existingId);
		}

		$invoice = new Facture($db);
		$invoice->socid = $socId;
		$invoice->type = (int) $type;
		$invoice->ref_customer = $ref;
		$invoice->ref_client = $ref;		// Still trimmed and read by create() on Dolibarr 18
		$invoice->date = !empty($parsedHeader['documentdate']) ? dol_stringtotime((string) $parsedHeader['documentdate'], 'tzserver') : dol_now();
		if (!empty($parsedHeader['paymentDueDate'])) {
			$invoice->date_lim_reglement = dol_stringtotime((string) $parsedHeader['paymentDueDate'], 'tzserver');
		}
		$currency = is_array($parsedHeader['invoiceCurrency'] ?? null) ? reset($parsedHeader['invoiceCurrency']) : (string) ($parsedHeader['invoiceCurrency'] ?? '');
		if ($currency !== '') {
			$invoice->multicurrency_code = $currency;
		}
		$invoice->note_private = $langs->transnoentitiesnoconv('SelfBilledInvoiceNote', $ref, $code);

		// A correction must say what it corrects: its BT-25, among the invoices of this customer
		$sourceRef = '';
		if ($type == Facture::TYPE_CREDIT_NOTE || $type == Facture::TYPE_REPLACEMENT) {
			foreach ((array) ($parsedHeader['invoiceRefDocs'] ?? array()) as $refDoc) {
				$sourceRef = trim((string) ($refDoc['IssuerAssignedID'] ?? ''));
				if ($sourceRef !== '') {
					break;
				}
			}
			$sourceId = $this->findSelfBilledInvoice($sourceRef, $socId, true);
			if ($sourceId > 0) {
				$invoice->fk_facture_source = $sourceId;
			} elseif ($type == Facture::TYPE_REPLACEMENT) {
				// Dolibarr replaces only an invoice it holds: say which one is missing, import nothing
				$db->rollback();
				$this->openedTransactions--;
				return $this->selfBilledNotImported($langs->transnoentitiesnoconv('SelfBilledCorrectedInvoiceNotFound', $ref, $sourceRef));
			}
		}

		// Created without lines, so that the lines below are written by addline() and its rules (credit note sign).
		// The due date is BT-9: create() would compute another one from the payment terms otherwise.
		$invoiceId = $invoice->create($user, 0, empty($invoice->date_lim_reglement) ? 0 : $invoice->date_lim_reglement);
		if ($invoiceId <= 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to create the customer invoice of self-billed document ' . $ref . ': ' . $invoice->error . ' ' . implode(', ', (array) $invoice->errors));
		}

		$messages = array();
		if ($this->addSelfBilledLines($invoice, $parsedHeader, $parsedLines, $messages) < 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to add the lines of self-billed document ' . $ref . ': ' . implode(', ', $messages));
		}
		if ($sourceRef !== '' && empty($invoice->fk_facture_source)) {
			$messages[] = $langs->transnoentitiesnoconv('SelfBilledCreditNoteSourceNotFound', $sourceRef);
		}

		// Never sent: the buyer already issued it through its own access point
		$einvoicing = new EInvoicing($db);
		if ($einvoicing->setEInvoiceStatus($invoice, EInvoicing::STATUS_SELF_BILLED, $langs->transnoentitiesnoconv('SelfBilledNotToSend')) < 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to mark the e-invoice of self-billed document ' . $ref . ' as not to send: ' . implode(', ', $einvoicing->errors));
		}

		// The totals of the document are what the customer will pay: a difference must be seen before validating
		$invoice->fetch($invoiceId);
		$announced = (float) ($parsedHeader['grandTotalAmount'] ?? 0);
		if (abs(abs((float) $invoice->total_ttc) - abs($announced)) > 0.01) {
			$gap = $langs->transnoentitiesnoconv('SelfBilledTotalDiffers', price($invoice->total_ttc), price($announced));
			$messages[] = $gap;
			$invoice->update_note(dol_concatdesc($invoice->note_private, $gap), '_private');
		}

		$this->saveSelfBilledFiles($invoice, $tempFile, $readableViewFile ? $tempFileReadableView : '', $otherFormats, $messages);

		return array('res' => $invoiceId, 'element' => 'facture', 'created' => 1, 'message' => 'Self-billed document ' . $ref . ' imported as draft customer invoice ' . $invoice->ref . (empty($messages) ? '' : '. ' . implode(' ', $messages)));
	}

	/**
	 * Result for a self-billed document that is recorded without being imported.
	 *
	 * @param	string		$reason		Why, in words the user can act on
	 * @return	array{res:int, message:string, element:string, notimported:int}
	 */
	protected function selfBilledNotImported($reason)
	{
		dol_syslog(get_class($this) . '::importSelfBilledDocument not imported: ' . $reason, LOG_WARNING, 0, '_einvoicing');

		return array('res' => 0, 'element' => 'invoice_supplier', 'notimported' => 1, 'message' => $reason);
	}

	/**
	 * Whether the seller of a received self-billed document (BG-4) is this company.
	 *
	 * Compared on the SIREN (BT-30, or the first 9 digits of a SIRET) and the VAT number (BT-31). A document
	 * that carries none of them, or a company that has none, cannot be compared and passes.
	 *
	 * @param	array<string,mixed>		$parsedHeader	Header of the received document
	 * @param	?Societe				$mysoc			This company
	 * @return	string									'' when it is, the identifiers of the seller of the document otherwise
	 */
	protected function selfBilledSellerIsMyCompany(array $parsedHeader, $mysoc)
	{
		$docSirens = array();
		$ids = (array) ($parsedHeader['sellerGlobalIds'] ?? array());
		if (!empty($parsedHeader['sellerLegalOrgId'])) {
			$ids[] = $parsedHeader['sellerLegalOrgId'];
		}
		foreach ($ids as $id) {
			$id = removeAllSpaces((string) (is_array($id) ? ($id['value'] ?? '') : $id));
			if (preg_match('/^\d{9}(\d{5})?$/', $id)) {
				$docSirens[] = substr($id, 0, 9);
			}
		}
		$docVat = dol_strtoupper(removeAllSpaces((string) ($parsedHeader['sellervatnumber'] ?? ($parsedHeader['sellerTaxRegistations']['VA'] ?? ''))));

		$mySiren = is_object($mysoc) ? substr(removeAllSpaces((string) $mysoc->idprof1), 0, 9) : '';
		$myVat = is_object($mysoc) ? dol_strtoupper(removeAllSpaces((string) $mysoc->tva_intra)) : '';

		$compared = false;
		if ($mySiren !== '' && !empty($docSirens)) {
			if (in_array($mySiren, $docSirens, true)) {
				return '';
			}
			$compared = true;
		}
		if ($myVat !== '' && $docVat !== '') {
			if ($myVat === $docVat) {
				return '';
			}
			$compared = true;
		}

		return $compared ? trim(implode(' ', array_unique($docSirens)) . ' ' . $docVat) : '';
	}

	/**
	 * Number of thirdparties carrying a SIREN.
	 *
	 * @param	string		$siren		SIREN, or SIRET (its first 9 digits are used)
	 * @return	int						Count, 0 when the identifier is not a SIREN
	 */
	protected function countThirdpartiesWithSiren($siren)
	{
		global $db;

		$siren = substr(removeAllSpaces($siren), 0, 9);
		if (!preg_match('/^\d{9}$/', $siren)) {
			return 0;
		}
		$resql = $db->query("SELECT COUNT(rowid) as nb FROM " . $db->prefix() . "societe WHERE siren = '" . $db->escape($siren) . "' AND entity IN (" . getEntity('societe') . ")");
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? (int) $obj->nb : 0;
	}

	/**
	 * Customer invoice of a customer known by the reference the buyer gave it.
	 *
	 * @param	string		$ref			BT-1 of the self-billed document (stored as ref_client), or a BT-25
	 * @param	int			$socId			Customer
	 * @param	bool		$orOwnRef		Also match on our own reference (a BT-25 may point to an invoice we issued)
	 * @return	int							Id, 0 not found or ambiguous, -1 database error
	 */
	protected function findSelfBilledInvoice($ref, $socId, $orOwnRef = false)
	{
		global $db;

		$ref = trim((string) $ref);
		if ($ref === '' || $socId <= 0) {
			return 0;
		}

		$sql = "SELECT rowid FROM " . $db->prefix() . "facture";
		$sql .= " WHERE fk_soc = " . ((int) $socId);
		$sql .= " AND entity IN (" . getEntity('invoice') . ")";
		$sql .= " AND (ref_client = '" . $db->escape($ref) . "'" . ($orOwnRef ? " OR ref = '" . $db->escape($ref) . "'" : "") . ")";
		$resql = $db->query($sql);
		if (!$resql) {
			return -1;
		}
		$ids = array();
		while ($obj = $db->fetch_object($resql)) {
			$ids[] = (int) $obj->rowid;
		}
		$db->free($resql);

		return count($ids) === 1 ? $ids[0] : 0;
	}

	/**
	 * Write the lines of a self-billed document, and its document level allowances and charges, on the customer invoice.
	 *
	 * Each line totals its BT-131 (resolveLineAmounts()), with its charges in its description. A line whose
	 * BT-155 is the reference of one of our products is linked to it: the buyer copies our item identifier.
	 *
	 * @param	Facture							$invoice		Customer invoice, created
	 * @param	array<string,mixed>				$parsedHeader	Header of the received document
	 * @param	array<int,array<string,mixed>>	$parsedLines	Lines of the received document
	 * @param	string[]						$messages		What to report, completed here
	 * @return	int										1 OK, -1 error
	 */
	protected function addSelfBilledLines(Facture $invoice, array $parsedHeader, array $parsedLines, array &$messages)
	{
		global $db;

		if (empty($parsedLines)) {
			$parsedLines = $this->buildLinesFromVatBreakdown($parsedHeader);
		}

		foreach ($parsedLines as $parsedLine) {
			$desc = $this->resolveLineDescription($parsedLine);
			$qty = (float) ($parsedLine['billedquantity'] ?? 0);
			$amounts = $this->resolveLineAmounts($parsedLine, $qty, (float) $this->resolveLineUnitPrice($parsedLine), 0.0, true);
			if ($amounts['warning'] !== '') {
				$messages[] = $amounts['warning'];
			}
			$charges = $this->buildLineChargesDescription($parsedLine);
			if ($charges !== '') {
				$desc = trim(dol_concatdesc($desc, $charges));
			}
			$period = $this->resolveLinePeriod($parsedLine);

			$productId = 0;
			$productType = ($period['start'] !== null || $period['end'] !== null) ? 1 : 0;
			$sellerItemId = trim((string) ($parsedLine['prodsellerid'] ?? ''));
			if ($sellerItemId !== '') {
				$product = new Product($db);
				if ($product->fetch(0, $sellerItemId) > 0) {
					$productId = (int) $product->id;
					$productType = (int) $product->type;
				}
			}

			$res = $invoice->addline($desc, $amounts['subprice'], $amounts['qty'], (float) ($parsedLine['rateApplicablePercent'] ?? 0), 0, 0, $productId, $amounts['remise_percent'], $period['start'] ?? '', $period['end'] ?? '', 0, 0, 0, 'HT', 0, $productType);
			if ($res <= 0) {
				$messages[] = $invoice->error;
				return -1;
			}
		}

		// BG-20 / BG-21: a line each, an allowance lowers the total, a charge raises it
		foreach ((array) ($parsedHeader['headerAllowancesCharges'] ?? array()) as $allowanceCharge) {
			$amount = (float) ($allowanceCharge['actualAmount'] ?? 0);
			if ($amount == 0.0) {
				continue;
			}
			$isCharge = in_array(dol_strtolower(trim((string) ($allowanceCharge['indicator'] ?? ''))), array('true', '1'), true);
			$label = trim((string) ($allowanceCharge['reason'] ?? ''));
			if ($label === '') {
				$label = trim((string) ($allowanceCharge['reasonCode'] ?? ''));
			}
			$signed = $isCharge ? $amount : -$amount;
			if ((int) $invoice->type === Facture::TYPE_CREDIT_NOTE) {
				// addline() writes every line of a credit note negative: an allowance must come back positive
				$res = $this->insertSelfBilledLine($invoice, $label, -$signed, (float) ($allowanceCharge['rateApplicablePercent'] ?? 0));
			} else {
				$res = $invoice->addline($label, $signed, 1, (float) ($allowanceCharge['rateApplicablePercent'] ?? 0));
			}
			if ($res <= 0) {
				$messages[] = $invoice->error;
				return -1;
			}
		}

		return 1;
	}

	/**
	 * Write one line of a single unit at the amount given, sign included, then total the invoice again.
	 *
	 * For the line addline() cannot write: one whose sign is the opposite of the one it forces on a credit note.
	 *
	 * @param	Facture		$invoice	Customer invoice
	 * @param	string		$desc		Description
	 * @param	float		$pu			Unit price excluding tax, signed as it must be stored
	 * @param	float		$vatRate	VAT rate
	 * @return	int						> 0 OK, < 0 error
	 */
	protected function insertSelfBilledLine(Facture $invoice, $desc, $pu, $vatRate)
	{
		global $db, $mysoc;

		require_once DOL_DOCUMENT_ROOT . '/core/lib/price.lib.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)

		$totals = calcul_price_total(1, $pu, 0, $vatRate, 0, 0, 0, 'HT', 0, 1, $mysoc, array(), 100, (float) $invoice->multicurrency_tx);

		$line = new FactureLigne($db);
		$line->fk_facture = (int) $invoice->id;
		$line->desc = $desc;
		$line->qty = 1;
		$line->subprice = $pu;
		$line->tva_tx = $vatRate;
		$line->product_type = 1;
		$line->total_ht = (float) $totals[0];
		$line->total_tva = (float) $totals[1];
		$line->total_ttc = (float) $totals[2];
		$line->multicurrency_subprice = $pu * (float) $invoice->multicurrency_tx;
		$line->multicurrency_total_ht = (float) $totals[16];
		$line->multicurrency_total_tva = (float) $totals[17];
		$line->multicurrency_total_ttc = (float) $totals[18];
		$line->rang = $invoice->line_max() + 1;
		if ($line->insert() <= 0) {
			$invoice->error = $line->error;
			return -1;
		}

		return $invoice->update_price(1);
	}

	/**
	 * Keep the received document, its readable view and its Original as attached files of the customer invoice.
	 *
	 * @param	Facture					$invoice			Customer invoice
	 * @param	string					$tempFile			Working copy of the received document
	 * @param	string					$tempReadable		Working copy of the readable view, '' when there is none
	 * @param	array<string,string>	$otherFormats		Other documents of the flow, by docType
	 * @param	string[]				$messages			What to report, completed here
	 * @return	void
	 */
	protected function saveSelfBilledFiles(Facture $invoice, $tempFile, $tempReadable, array $otherFormats, array &$messages)
	{
		global $conf;

		$entity = (int) ($invoice->entity ?: $conf->entity);
		$uploadDir = ($conf->facture->multidir_output[$entity] ?? $conf->facture->dir_output) . '/' . dol_sanitizeFileName($invoice->ref);
		if (!dol_is_dir($uploadDir) && dol_mkdir($uploadDir, einvoicingDataRoot($uploadDir)) < 0) {
			$messages[] = 'Failed to create the directory of the attached files';
			return;
		}

		$prefix = dol_sanitizeFileName($invoice->ref) . '-' . dol_sanitizeFileName((string) $invoice->ref_customer);
		$files = array();
		if ($tempFile !== '' && file_exists($tempFile)) {
			$files[$tempFile] = $prefix . '_einvoice.' . static::INVOICE_FILE_EXTENSION;
		}
		if ($tempReadable !== '' && file_exists($tempReadable)) {
			$files[$tempReadable] = $prefix . '_' . dol_sanitizeFileName(getDolGlobalString('EINVOICING_PDP', 'PDP')) . '.pdf';
		}
		foreach ($otherFormats as $docType => $content) {
			if ($docType !== 'Original' || (string) $content === '') {
				continue;
			}
			$ext = (substr((string) $content, 0, 5) === '%PDF-') ? 'pdf' : 'xml';
			$path = $conf->einvoicing->dir_temp . '/in_' . bin2hex(random_bytes(8)) . '_format.' . $ext;
			if (file_put_contents($path, (string) $content) !== false) {
				$files[$path] = $prefix . '_original.' . $ext;
			}
		}

		$moreinfo = array('gen_or_uploaded' => 'imported', 'src_object_type' => $invoice->table_element, 'src_object_id' => $invoice->id, 'description' => static::IMPORTED_FILE_DESCRIPTION);
		foreach ($files as $from => $name) {
			if (!dol_move($from, $uploadDir . '/' . $name, '0', 1, 0, 1, $moreinfo)) {	// @phpstan-ignore argument.type, argument.type (the PHPDoc of dol_move() on the older cores types $newmask and $moreinfo as int)
				$messages[] = 'Failed to attach ' . $name;
			}
		}
	}

	/**
	 * Map document type code to Dolibarr invoice type
	 *
	 * @param ?string $documenttypecode Document type code
	 * @return int|'-1' Dolibarr invoice type or '-1' if unknown
	 */
	protected function getDolibarrInvoiceType($documenttypecode)
	{
		if ($documenttypecode === null) {
			return '-1';
		}

		/**
		 * @var array<string,int>
		 * Codes UNTDID 1001 utilisés par EN16931 pour le type de facture (InvoiceTypeCode BT-3).
		 * 325 – Facture pro-forma (a ignorer, n'est pas une facture mais une commande)
		 * 211 – Demande de paiement intermédiaire (une facture de situation?)
		 * 386 – Facture d’acompte
		 * 381 – Avoir / Note de crédit sur facture standard
		 * 384 – Facture corrective / replacement
		 * 380 – Facture standard
		 * 503 - Avoir / Note de crédit sur une facture d'acompte
		 * 262 - Avoir remise globale (consolidated credit note, BR-FR-CO-03: a contract and a period, no invoice)
		 * 393 - Facture affacturée, 396 - Avoir affacturé, 472 - Facture rectificative affacturée: the same
		 *       documents as 380, 381 and 384, only paid to the factor (BT-59, BT-84)
		 *
		 * 80  – Note de débit (biens ou services) --- Not used in Dolibarr
		 * 82  – Facture de services mesurés (ex : gaz, électricité) --- Not used in Dolibarr
		 * 84  – Note de débit (ajustements financiers) --- Not used in Dolibarr
		 * 130 – Feuille de données de facturation --- Not used in Dolibarr
		 * 202 – Valorisation de paiement direct --- Not used in Dolibarr
		 * 203 – Valorisation de paiement provisoire --- Not used in Dolibarr
		 * 204 – Valorisation de paiement --- Not used in Dolibarr
		 * 218 – Demande de paiement finale après achèvement des travaux --- Not used in Dolibarr
		 * 219 – Demande de paiement pour unités terminées --- Not used in Dolibarr
		 * 295 – Facture de variation de prix --- Not used in Dolibarr
		 *
		 * 326 – Facture partielle --- Not used in Dolibarr
		 */

		/** @var array<string,int> $map */
		$map = [
			'325' => CommonInvoice::TYPE_PROFORMA,  // @phan-suppress-current-line PhanDeprecatedClassConstant
			'211' => CommonInvoice::TYPE_SITUATION,

			'380' => CommonInvoice::TYPE_STANDARD,
			'384' => CommonInvoice::TYPE_REPLACEMENT,
			'381' => CommonInvoice::TYPE_CREDIT_NOTE,
			'386' => CommonInvoice::TYPE_DEPOSIT,
			'503' => CommonInvoice::TYPE_CREDIT_NOTE,
			'262' => CommonInvoice::TYPE_CREDIT_NOTE,
			'393' => CommonInvoice::TYPE_STANDARD,
			'396' => CommonInvoice::TYPE_CREDIT_NOTE,
			'472' => CommonInvoice::TYPE_REPLACEMENT,
		];


		if (!isset($map[$documenttypecode])) {
			dol_syslog(get_class($this) . '::getDolibarrInvoiceType Unknown document type code: ' . $documenttypecode, LOG_WARNING);
			return '-1';
		}

		return $map[$documenttypecode];  // @phan-suppress-current-line PhanTypeMismatchDimFetch
	}


	/**
	 * Keep the Original of the received flow as an attached file of the supplier invoice.
	 *
	 * The imported document stays <ref_supplier>_einvoice.<ext>, the format agreed with the access point.
	 * The Original is added beside it as <ref_supplier>_original.<ext> (EINVOICING_SAVE_ALWAYS_ALSO).
	 *
	 * @param	FactureFournisseur		$supplierInvoice	The imported supplier invoice
	 * @param	array<string,string>	$otherFormats		Raw documents by docType, see AbstractPDPProvider::fetchOtherReceivedFormats()
	 * @param	string[]				$return_messages	Messages of the import, completed here
	 * @return	void
	 */
	protected function saveOtherReceivedFormats($supplierInvoice, $otherFormats, array &$return_messages)
	{
		global $conf;

		foreach ($otherFormats as $docType => $content) {
			$content = (string) $content;
			if ($content === '' || $docType !== 'Original') {
				continue;
			}

			// The extension follows the content, not the syntax: an Original may be UBL, CII or Factur-X
			$fileext = (substr($content, 0, 5) === '%PDF-') ? 'pdf' : 'xml';
			$tempPath = $conf->einvoicing->dir_temp . '/in_' . bin2hex(random_bytes(8)) . '_format.' . $fileext;
			if (file_put_contents($tempPath, $content) === false) {
				$return_messages[] = 'Failed to write the ' . $docType . ' document to temporary location';
				continue;
			}

			$res = $this->saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $tempPath, dol_strtolower($docType), $fileext);
			if ($res['res'] < 0) {
				dol_delete_file($tempPath, 0, 1);
				$return_messages[] = 'Failed to save the ' . $docType . ' document as attachment: ' . $res['message'];
				continue;
			}

			$return_messages[] = $docType . ' document saved as attachment';
		}
	}

	/**
	 * Save E-invoice file to dolibarr supplier invoice attachment.
	 *
	 * @param FactureFournisseur    $supplierInvoice 	Supplier invoice object
	 * @param string                $filePath        	Path to the E-invoice file to save
	 * @param string                $suffix          	Optional suffix for the saved file name
	 * @param string				$fileext			Force file extension
	 * @return array{res:int, message:string}   		Returns array with 'res' (1 on success, -1 on error) and info 'message'
	 */
	protected function saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $filePath, $suffix = 'einvoice', $fileext = '')
	{
		global $conf;

		// Ensure upload directory exists
		// The arguments are the ones the card of the core passes (fourn/facture/card.php) and are passed in
		// full on purpose: get_exdir(0, 0, ...) defaults an empty level to 2 only since Dolibarr 20. On 18
		// and 19 the path falls back to the reference of the invoice, into a directory the card never reads.
		$folder_part = get_exdir($supplierInvoice->id, 2, 0, 0, $supplierInvoice, 'invoice_supplier');

		if ($supplierInvoice->entity > 1) {
			$relative_path = $supplierInvoice->entity.'/fournisseur/facture/' . $folder_part . dol_sanitizeFileName($supplierInvoice->ref);
			$upload_dir = DOL_DATA_ROOT.'/'.$relative_path;
		} else {
			$relative_path = 'fournisseur/facture/' . $folder_part . dol_sanitizeFileName($supplierInvoice->ref);
			$upload_dir = $conf->fournisseur->dir_output . '/facture/' . $folder_part . dol_sanitizeFileName($supplierInvoice->ref);
		}

		if (!file_exists($upload_dir)) {
			if (!dol_mkdir($upload_dir, einvoicingDataRoot($upload_dir))) {
				dol_syslog(__METHOD__ . " Failed to create upload directory: $upload_dir", LOG_ERR);
				return array('res' => -1, 'message' => 'Failed to create upload directory');
			}
		}

		// Prepare destination filename with optional prefix
		if (empty($fileext)) {
			$fileext = static::INVOICE_FILE_EXTENSION;
		}
		$filename = dol_sanitizeFileName($supplierInvoice->ref_supplier . (empty($suffix) ? '' : '_' . $suffix) . '.' . $fileext);
		// Prefixed with the reference of the invoice as the upload form does by default, so the validation
		// renames it with the final reference. A file saved without the prefix before #1174 keeps its name.
		if (!getDolGlobalString('MAIN_DISABLE_SUGGEST_REF_AS_PREFIX') && !getDolGlobalString('MAIN_DOC_UPLOAD_NOT_RENAME_BY_DEFAULT') && !file_exists($upload_dir . '/' . $filename)) {
			$filename = dol_sanitizeFileName($supplierInvoice->ref) . '-' . $filename;
		}

		$dest_path = $upload_dir . '/' . $filename;

		$moreinfo = array(
			'gen_or_uploaded' => 'imported',
			'src_object_type' => $supplierInvoice->table_element,
			'src_object_id' => $supplierInvoice->id,
			'description' => static::IMPORTED_FILE_DESCRIPTION
		);
		$result = dol_move($filePath, $dest_path, '0', 1, 0, 1, $moreinfo);
		if (!$result) {
			return array('res' => -1, 'message' => 'Error failed to move file from '.$filePath.' to '.$dest_path);
		}

		return array('res' => 1, 'message' => 'Attachment saved successfully ' . $dest_path);
	}

	/**
	 * Determines the delivery dates and the corresponding order numbers within two arrays
	 *
	 * @param 	string[]   	$customerOrderReferenceList  	array to store the corresponding order ids as strings
	 * @param 	string[]   	$deliveryDateList            	array to store the corresponding delivery dates as string in format YYYY-MM-DD
	 * @param 	Facture 	$object 						invoice object
	 * @return	void
	 *
	 * @phan-suppress PhanDeprecatedProperty  Expedition->origin has no replacement on the versions the
	 *               module supports: origin_type appears on CommonObject in Dolibarr 24, the floor is 18.
	 */
	protected function determineDeliveryDatesAndCustomerOrderNumbers(&$customerOrderReferenceList, &$deliveryDateList, $object)
	{
		// TODO: move this function to class utils
		$object->fetchObjectLinked();
		// check for delivery notes and corresponding real delivery dates
		if (isset($object->linkedObjectsIds['shipping']) && is_array($object->linkedObjectsIds['shipping'])) {
			foreach ($object->linkedObjectsIds['shipping'] as $expeditionId) {
				$expedition = new Expedition($this->db);
				$expeditionFetchResult = $expedition->fetch($expeditionId);
				if ($expeditionFetchResult > 0) {
					if (!empty($expedition->origin) && $expedition->origin == "commande" && !empty($expedition->origin_id)) {
						$commande = new Commande($this->db);
						$commandeFetchResult = $commande->fetch($expedition->origin_id);
						// empty() would let a reference made of spaces through - it becomes an empty BT-13 or
						// BT-18, which BR-52 rejects - and would drop one that reads "0", which is a reference.
						if ($commandeFetchResult > 0 && trim((string) $commande->ref_client) !== '') {
							$customerOrderReferenceList[] = trim((string) $commande->ref_client);
						}
					}
					if (!empty($expedition->date_delivery)) {
						$deliveryDateList[] = dol_print_date($expedition->date_delivery, 'dayrfc', 'tzserver');
					}
				}
			}
		}
		// if delivery notes are linked and take the real delivery date from there. if no delivery notes are available,
		// take delivery date from order.
		if (isset($object->linkedObjectsIds['commande']) && is_array($object->linkedObjectsIds['commande'])) {
			foreach ($object->linkedObjectsIds['commande'] as $commandeId) {
				$commande = new Commande($this->db);
				$commandeFetchResult = $commande->fetch($commandeId);
				if ($commandeFetchResult > 0) {
					if (trim((string) $commande->ref_client) !== '') {
						$customerOrderReferenceList[] = trim((string) $commande->ref_client);
					}
					$commande->fetchObjectLinked();
					$found = 0;
					if (!empty($commande->linkedObjectsIds) && !empty($commande->linkedObjectsIds['shipping']) && \count($commande->linkedObjectsIds['shipping']) > 0) {
						foreach ($commande->linkedObjectsIds['shipping'] as $expeditionId) {
							$expedition = new Expedition($this->db);
							$expeditionFetchResult = $expedition->fetch($expeditionId);
							if ($expeditionFetchResult > 0) {
								if (!empty($expedition->date_delivery)) {
									$found++;
									$deliveryDateList[] = dol_print_date($expedition->date_delivery, 'dayrfc', 'tzserver');
								}
							}
						}
					}
					if ($found == 0) {
						if (!empty($commande->delivery_date)) {
							$deliveryDateList[] = dol_print_date($commande->delivery_date, 'dayrfc', 'tzserver');
						}
					}
				}
			}
		}
		$customerOrderReferenceList = array_unique($customerOrderReferenceList);
		sort($customerOrderReferenceList);
		$deliveryDateList = array_unique($deliveryDateList);
		rsort($deliveryDateList);
	}

	/**
	 * Turn the charges of one received line (BG-28) into the invoice lines that carry them.
	 *
	 * A Dolibarr line can express an allowance (BG-27) but has nowhere to put a charge, so the charge follows its
	 * line as a line of its own: the unit price stored stays BT-146 and the two lines together are worth the BT-131
	 * the document announces. The VAT rate is the one of the line, CII-SR-191 forbidding ram:CategoryTradeTax on a
	 * line level allowance or charge.
	 *
	 * @param	array<string,mixed>		$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	SupplierInvoiceLine[]					One line per charge, in the order of the document
	 */
	protected function buildLineChargeLines(array $parsedLine)
	{
		global $db, $langs;

		if (empty($parsedLine['lineAllowances']) || !is_array($parsedLine['lineAllowances'])) {
			return array();
		}

		// The import runs from a cron job as well as from a page, so the language file of the module is
		// not necessarily loaded: without this the label of a charge would be its own translation key.
		$langs->load('einvoicing@einvoicing');

		$chargeLines = array();

		foreach ($parsedLine['lineAllowances'] as $allowanceCharge) {
			// Charges only. The allowances become the discount percentage of the line itself.
			if (($allowanceCharge['indicator'] ?? '') !== 'true') {
				continue;
			}

			$actualAmount = (float) ($allowanceCharge['actualAmount'] ?? 0);
			if ($actualAmount == 0.0) {
				continue;
			}

			$reason = trim((string) ($allowanceCharge['reason'] ?? ''));
			$reasonCode = trim((string) ($allowanceCharge['reasonCode'] ?? ''));
			if ($reason === '') {
				// BR-44 accepts a reason code alone, and a bare code says nothing to whoever reads the
				// invoice, so it is labelled.
				$reason = $langs->transnoentitiesnoconv('EInvoicingLineCharge');
				if ($reasonCode !== '') {
					$reason .= ' (' . $reasonCode . ')';
				}
			}
			$reason .= ' - ' . $langs->transnoentitiesnoconv('EInvoicingLineChargeOfLine', (string) ($parsedLine['lineid'] ?? '?'));

			$line = new SupplierInvoiceLine($db);
			$line->desc = $reason;
			$line->qty = 1;
			$line->subprice = $actualAmount;
			$line->tva_tx = (float) ($parsedLine['rateApplicablePercent'] ?? 0);
			$line->product_type = 1;	// A charge is a service, never a stocked good
			$line->remise_percent = 0;

			$chargeLines[] = $line;
		}

		return $chargeLines;
	}


	/**
	 * Describe the charges of a received line (BG-28) inside the description of the product line itself,
	 * instead of a Dolibarr line of their own (EINVOICING_MERGE_LINE_CHARGES_INTO_DESCRIPTION, issue
	 * #969): one entry per charge, its label in bold when the WYSIWYG line editor is active
	 * (FCKEDITOR_ENABLE_DETAILS), its amount signed - matching how the issuer's own reconstructed
	 * document already shows them (e.g. "Charge: Fuel surcharge : +35.69").
	 *
	 * @param	array<string,mixed>		$parsedLine		One line as parseInvoiceLines() returns it
	 * @return	string									Text to append to the line description, empty when the line has no charge
	 */
	protected function buildLineChargesDescription(array $parsedLine)
	{
		global $langs;

		if (empty($parsedLine['lineAllowances']) || !is_array($parsedLine['lineAllowances'])) {
			return '';
		}

		// The import runs from a cron job as well as from a page, so the language file of the module is
		// not necessarily loaded: without this the label of a charge would be its own translation key.
		$langs->load('einvoicing@einvoicing');
		$htmlEnabled = (bool) getDolGlobalInt('FCKEDITOR_ENABLE_DETAILS');
		$label = $langs->transnoentitiesnoconv('EInvoicingLineChargeLabel');

		$entries = array();
		foreach ($parsedLine['lineAllowances'] as $allowanceCharge) {
			// Charges only (indicator "true"). The allowances (indicator "false") stay the discount
			// percentage of the line itself, as resolveLineDiscountPercent() already folds them: they
			// never left on a line of their own, so there is nothing new to describe here.
			if (($allowanceCharge['indicator'] ?? '') !== 'true') {
				continue;
			}

			$actualAmount = (float) ($allowanceCharge['actualAmount'] ?? 0);
			if ($actualAmount == 0.0) {
				continue;
			}

			$reason = trim((string) ($allowanceCharge['reason'] ?? ''));
			$reasonCode = trim((string) ($allowanceCharge['reasonCode'] ?? ''));
			if ($reason === '') {
				// BR-44 accepts a reason code alone, and a bare code says nothing to whoever reads the
				// invoice, so it is labelled.
				$reason = $langs->transnoentitiesnoconv('EInvoicingLineCharge');
				if ($reasonCode !== '') {
					$reason .= ' (' . $reasonCode . ')';
				}
			}

			$amountText = '+' . number_format(abs($actualAmount), 2, '.', '');

			if ($htmlEnabled) {
				$entries[] = '<b>' . dol_escape_htmltag($label) . ':</b> ' . dol_escape_htmltag($reason) . ' : ' . $amountText;
			} else {
				$entries[] = $label . ': ' . $reason . ' : ' . $amountText;
			}
		}

		if (empty($entries)) {
			return '';
		}

		return implode($htmlEnabled ? '<br>' : "\n", $entries);
	}


	/**
	 * Resolve multiple line allowances into a single percentage for Dolibarr.
	 *
	 * Dolibarr only supports percentage discounts on lines, so BT-136 has to be turned into one. Its base is the
	 * amount of the line before its allowances, rebuilt from BT-131 with the allowances added back and the charges
	 * taken out (issues #735 and #783). BT-136 is read as a magnitude, ram:ChargeIndicator saying which way it goes.
	 *
	 * Multiple allowances are summed into one final percentage.
	 *
	 * @param array      $lineAllowances  parsed lineAllowances array
	 * @param float|null $lineTotalAmount BT-131 net line amount (base ht)
	 * @return false|array{percent: float, base: float, discountAmount: float, priceWithoutDiscount: float}
	 */
	protected function resolveLineDiscountPercent(array $lineAllowances, $lineTotalAmount)
	{
		// Allowances (indicator "false") drive the discount percentage; the charges (indicator "true") are
		// carried by their own line, but their amount has to be taken out of BT-131 here: the line total
		// the document gives already contains them, and using it as the after-discount amount would fold
		// a charge into the base the percentage is applied to (issue #735).
		$allowances = array();
		$totalChargeAmount = 0.0;
		foreach ($lineAllowances as $allowance) {
			if (($allowance['indicator'] ?? '') === 'false') {
				$allowances[] = $allowance;
			} elseif (($allowance['indicator'] ?? '') === 'true') {
				$totalChargeAmount += (float) ($allowance['actualAmount'] ?? 0);
			}
		}

		if (empty($allowances)) {
			return false;
		}

		// Sum all actualAmounts - always populated whether the source was % or fixed.
		// Read as a magnitude: ram:ChargeIndicator already says which way the amount goes, so a BT-136 written
		// negative under an indicator of false (issue #783) still means that much off the line.
		$totalDiscountAmount = 0.0;
		foreach ($allowances as $allowance) {
			$totalDiscountAmount += abs((float) ($allowance['actualAmount'] ?? 0));
		}

		if ($totalDiscountAmount === 0.0) {
			return false;
		}

		// Amount of the line before its allowances, which is also what the caller turns into the unit
		// price of the Dolibarr line.
		$priceWithoutDiscount = (float) $lineTotalAmount - $totalChargeAmount + $totalDiscountAmount;

		// Base for the percent — the amount of the line before its allowances, never BT-137. Dolibarr applies
		// remise_percent to quantity times unit price, which is that amount: a BT-137 stating anything else (a
		// per-unit base, a base covering part of the line, the base of the first of several allowances) yields a
		// percentage of something the line does not hold. BT-137 is the base of BT-138, and no rule of EN 16931
		// ties it to BT-131 or to BT-129 x BT-146.
		$base = $priceWithoutDiscount;

		if (!$base) {
			return false;
		}

		return [
			'percent'              => round(($totalDiscountAmount / $base) * 100, 4),
			'base'                 => (float) $base,
			'discountAmount'       => $totalDiscountAmount,
			'priceWithoutDiscount' => $priceWithoutDiscount,
		];
	}


	/**
	 * Record an imported invoice at the totals its document announces (issue #781).
	 *
	 * Dolibarr rounds the VAT of an invoice per line then sums, or sums then rounds once, chosen for the whole
	 * instance by MAIN_ROUNDOFTOTAL_NOT_TOTALOFROUND_SUPPLIER (the generic constant before Dolibarr 20). A received
	 * document leaves nothing to choose - BT-110 and BT-112 come from the issuer - so the convention that
	 * reproduces them is applied to that one invoice; when neither does, the invoice is left exactly as imported.
	 *
	 * @param	int					$supplierInvoiceId	Id of the invoice the import has just built
	 * @param	array<string,mixed>	$parsedHeader		Header data of the received document
	 * @param	array<int,string>	$return_messages	Messages of the import, completed here
	 * @param	?array{lines:float,announced:float}	$lineTotalContradiction	What lineTotalContradiction() found on the document, null when its lines add up
	 * @return	void
	 */
	protected function alignInvoiceTotalsWithDocument($supplierInvoiceId, array $parsedHeader, array &$return_messages, $lineTotalContradiction = null)
	{
		global $db, $langs;

		if (!isset($parsedHeader['taxTotalAmount']) || !isset($parsedHeader['grandTotalAmount'])) {
			return;
		}
		$announcedTva = (float) $parsedHeader['taxTotalAmount'];
		// BT-112 plus BT-114, which the invoice carries as a line of its own: what is confronted is what
		// the buyer owes, BT-115 when the document answers BR-CO-16 (issue #994).
		$announcedTtc = (float) (SupplierInvoiceHelper::announcedTotalTtc($parsedHeader) ?? (float) $parsedHeader['grandTotalAmount']);
		// A reimport decides again whether the invoice keeps its VAT rounded per line (issue #1166)
		SupplierInvoiceHelper::noteVatRoundedPerLine($supplierInvoiceId, null);

		// BT-113 is what the document says was already paid. It moves neither BT-110 nor BT-112, so the
		// two totals below agree whether or not it was deducted, and an invoice short of its deduction
		// used to pass this guard and be paid in full (issue #726).
		$announcedPrepaid = isset($parsedHeader['totalPrepaidAmount']) ? (float) $parsedHeader['totalPrepaidAmount'] : null;
		// TODO Replace with following line ?
		/*$announcedPrepaid = $this->depositAnnouncedByDocument($parsedHeader);
		if ($announcedPrepaid == 0) {
			$announcedPrepaid = null;
		}*/
		// TODO Retrieve the ref of the deposit if prepaid amount is due to a deposit by adding a function depositRefAnnouncedByDocument() like depositAnnouncedByDocument()
		// Reference of deposit can be on line level (like Dolibarr do when generating einvoice, see "if (!empty($line['isDepositLine'])..." in buildLineItem(), or
		// can be defined globally.
		// Another solution is to set the $announcedDepositRef to 'UNKNOWN_FORWARNINGONLY' and into the trigger to 'BILL_SUPPLIER_VALIDATE', if $announced['totalprepaidref' has this code,
		// we accept the approval, instead we show a warning on the card.
		$announcedDepositRef = $this->depositRefAnnouncedByDocument($parsedHeader);
		//$announcedDepositRef = $parsedHeader['invoiceRefDocs'];

		// A document whose BT-115 does not answer BR-CO-16 says two different things about what has to
		// be paid, and nothing here can pick one: it is marked like any other document the import
		// cannot reproduce (issue #861), which holds validation and approval back (issue #994).
		if ($this->flagPayableMismatch($supplierInvoiceId, $parsedHeader, $announcedTva, $announcedTtc, $return_messages)) {
			return;
		}

		// Two things say that amount is not a deposit to deduct: BT-23 saying the invoice was already
		// paid, and a document referencing no preceding invoice (BG-3), which points at nothing - BG-3
		// being the only thing the import ever attaches a deposit from. Reported by the maintainer on #904.
		if ($announcedPrepaid !== null
			&& ($this->depositAnnouncedByDocument($parsedHeader) <= 0 || empty($parsedHeader['invoiceRefDocs']))) {
			// What the import did attach is named, and says nothing when it covers the announced amount:
			// the deduction is there, and inviting a payment on top of it would settle it twice.
			$deducted = SupplierInvoiceHelper::linkedDepositAmount($supplierInvoiceId);
			if (einvoicingAmountIsPositive($announcedPrepaid) && !einvoicingAmountsEqual($deducted, $announcedPrepaid)) {
				$langs->load('einvoicing@einvoicing');
				$return_messages[] = $langs->trans(
					'EInvoiceImportPrepaidAlreadySettled',
					dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')),
					price2num($announcedPrepaid, 'MT'),
					price2num($deducted, 'MT')
				);
			}
			$announcedPrepaid = null;
		}

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

		$invoice = new FactureFournisseur($db);
		if ($invoice->fetch($supplierInvoiceId) <= 0) {
			return;
		}
		// The deduction is answered before the totals, and once: no rounding convention explains a deposit
		// that is not attached, so there is nothing for the conventions below to say about it.
		if ($announcedPrepaid !== null && $announcedDepositRef !== null
			&& !einvoicingAmountsEqual(SupplierInvoiceHelper::linkedDepositAmount($supplierInvoiceId), $announcedPrepaid)) {
			$this->flagPrepaidMismatch($supplierInvoiceId, $parsedHeader, $announcedTva, $announcedTtc, $announcedPrepaid, $announcedDepositRef, $return_messages);
			return;
		}

		if (SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, $announcedTva, $announcedTtc)) {
			SupplierInvoiceHelper::clearTotalsMismatch($supplierInvoiceId);
			return;
		}

		$importedTtc = (float) $invoice->total_ttc;
		$invoice->fetch_thirdparty();


		// The invoice does not total what the document announces. Rather than replaying the rounding
		// conventions one after the other to find the vendor's, the amounts he announces are written in:
		// they are what he bills, and no convention has to be guessed. update_price() is deliberately not
		// called afterwards - 'auto' falls back to the mode that rebuilds every line from its unit price
		// when the instance carries no rounding preference, and it would undo what was just carried.
		if ($this->carryAnnouncedVatOntoLines($supplierInvoiceId, $parsedHeader)) {
			if ($invoice->fetch($supplierInvoiceId) <= 0) {
				return;
			}
			if (SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, $announcedTva, $announcedTtc)) {
				$langs->load('einvoicing@einvoicing');
				$return_messages[] = $langs->trans(
					'EInvoiceImportVatCarriedFromDocument',
					price2num($announcedTva, 'MT'),
					price2num($announcedTtc, 'MT')
				);
				dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' carries the VAT the received document announces (' . $announcedTva . '), which no calculation mode rebuilds', LOG_DEBUG);
				SupplierInvoiceHelper::clearTotalsMismatch($supplierInvoiceId);
				return;
			}
		}

		// An EXTENDED document may announce a net amount its lines miss by a cent per line (BR-FREXT-CO-10):
		// the gap goes onto a line, then the VAT is answered as for any other document (issue #1198).
		$saved = $this->moveExtendedBaseGapOntoLines($supplierInvoiceId, $parsedHeader);
		if ($saved !== null) {
			$this->carryAnnouncedVatOntoLines($supplierInvoiceId, $parsedHeader);
			$aligned = new FactureFournisseur($db);
			$kept = $aligned->fetch($supplierInvoiceId) > 0 && SupplierInvoiceHelper::totalsAgreeWithDocument($aligned, $announcedTva, $announcedTtc);
			if ($kept) {
				SupplierInvoiceHelper::clearTotalsMismatch($supplierInvoiceId);
			} else {
				$kept = $this->keepVatRoundedPerLine($supplierInvoiceId, $parsedHeader, $announcedTva, $announcedTtc, $return_messages);
			}
			if ($kept) {
				$langs->load('einvoicing@einvoicing');
				foreach ($saved['moves'] as $move) {
					$return_messages[] = $langs->trans('EInvoiceImportLineAmountsAligned', price2num($move['lines'], 'MT'), price2num($move['announced'], 'MT'), price2num($move['gap'], 'MT'), $move['rang']);
				}
				dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' records the net amount of its EXTENDED document, its lines being off by a tolerated gap', LOG_DEBUG);
				return;
			}
			$this->restoreLineAmounts($saved['rows']);
		}

		if ($this->keepVatRoundedPerLine($supplierInvoiceId, $parsedHeader, $announcedTva, $announcedTtc, $return_messages)) {
			return;
		}

		// Neither convention rebuilds the announced totals by calculation. That does not make the document
		// wrong: a vendor invoice can carry a VAT its own tool rounded differently, and it is what he bills.
		// The amounts it announces are therefore written onto the lines that carry each rate, so the invoice
		// totals what was sent and keeps totalling it - update_price() sums what the lines hold. What is not
		// carried is a taxable base that differs: that is a line read wrong, and it stays reported.
		$invoice->update_price(1, 'auto', 0, $invoice->thirdparty);
		if ($invoice->fetch($supplierInvoiceId) <= 0) {
			return;
		}

		if ($this->carryExtendedGrandTotalGap($invoice, $parsedHeader, $announcedTva, $announcedTtc, $return_messages)) {
			return;
		}

		SupplierInvoiceHelper::flagTotalsMismatch($supplierInvoiceId, $announcedTva, $announcedTtc, null, null, $lineTotalContradiction);

		$langs->load('einvoicing@einvoicing');
		// A document whose lines do not add up to BT-106 (BR-CO-10) computes its VAT and its totals on a
		// base its own lines contradict: the invoice, built from the lines, cannot total both. That is
		// the vendor's document to correct, not a figure the import misread, and saying "the import could
		// not reproduce it" sent the operator hunting for an error on their side (issue #1198).
		if ($lineTotalContradiction !== null) {
			$return_messages[] = $langs->trans(
				'EInvoiceImportLineTotalMismatch',
				dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')),
				price2num($lineTotalContradiction['lines'], 'MT'),
				price2num($lineTotalContradiction['announced'], 'MT')
			);
			dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' comes from a document whose lines add up to ' . $lineTotalContradiction['lines'] . ' while it announces ' . $lineTotalContradiction['announced'] . ' (BR-CO-10): validation and approval blocked', LOG_WARNING);
			return;
		}
		$return_messages[] = $langs->trans(
			'EInvoiceImportTotalsMismatch',
			dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')),
			price2num($announcedTtc, 'MT'),
			price2num($announcedTva, 'MT'),
			price2num(abs((float) $invoice->total_ttc), 'MT')
		);
		$return_messages[] = $langs->trans('EInvoiceImportTotalsMismatchAction');

		dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' does not total the received document (announced ' . $announcedTtc . ' incl. VAT, imported ' . $invoice->total_ttc . '): validation and approval blocked', LOG_WARNING);
	}

	/**
	 * Keep an invoice of an EXTENDED document with its VAT rounded per line, when that is what its totals add up.
	 *
	 * Such a document may announce its VAT rounded per rate (BT-110, BG-23) while BT-109 and BT-112 add up the
	 * VAT rounded per line, the two differing within a cent per item (BR-FREXT-CO-15, issue #1166). Both are
	 * right: the invoice is recalculated per line (mode 1), kept when it then totals BT-109 and BT-112, and
	 * noted with the two VAT totals so the card can tell why it differs from BT-110.
	 *
	 * @param	int					$supplierInvoiceId	Id of the invoice the import has just built
	 * @param	array<string,mixed>	$parsedHeader		Header data of the received document
	 * @param	float				$announcedTva		BT-110 of the document
	 * @param	float				$announcedTtc		What the invoice is expected to total
	 * @param	array<int,string>	$return_messages	Messages of the import, completed here
	 * @return	bool									True when the invoice was kept that way
	 */
	protected function keepVatRoundedPerLine($supplierInvoiceId, array $parsedHeader, $announcedTva, $announcedTtc, array &$return_messages): bool
	{
		global $db, $langs;

		$tolerance = SupplierInvoiceHelper::extendedTolerance($parsedHeader);
		$announcedHt = SupplierInvoiceHelper::announcedTotalHt($parsedHeader);
		$invoice = new FactureFournisseur($db);
		if ($tolerance <= 0 || $announcedHt === null || $invoice->fetch((int) $supplierInvoiceId) <= 0) {
			return false;
		}
		$invoice->fetch_thirdparty();
		// '0' is the total of rounds: the VAT of each line rounded, then summed
		if ($invoice->update_price(1, '0', 0, $invoice->thirdparty) <= 0 || $invoice->fetch((int) $supplierInvoiceId) <= 0) {
			return false;
		}

		$sign = SupplierInvoiceHelper::documentSign($invoice, (float) $announcedTtc);
		$deposits = SupplierInvoiceHelper::linkedDepositTotals((int) $supplierInvoiceId);
		$tva = $sign * ((float) $invoice->total_tva + $deposits['tva']);
		$ttc = $sign * ((float) $invoice->total_ttc + $deposits['ttc']);
		$ht = $ttc - $tva - $sign * ((float) $invoice->total_localtax1 + (float) $invoice->total_localtax2);
		if (!einvoicingAmountsEqual($ht, (float) $announcedHt) || !einvoicingAmountsEqual($ttc, (float) $announcedTtc) || abs($tva - (float) $announcedTva) > $tolerance + 0.0001) {
			return false;
		}

		SupplierInvoiceHelper::clearTotalsMismatch($supplierInvoiceId);
		$langs->load('einvoicing@einvoicing');
		SupplierInvoiceHelper::noteVatRoundedPerLine($supplierInvoiceId, (float) $announcedTva, $tva);
		$return_messages[] = $langs->trans('EInvoiceImportVatRoundedPerLine', price2num($tva, 'MT'), price2num($announcedTva, 'MT'));
		dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' keeps the VAT rounded per line (' . $tva . '), its EXTENDED document announcing ' . $announcedTva . ' rounded per rate', LOG_DEBUG);

		return true;
	}

	/**
	 * Carry on a rounding line the gap an EXTENDED document tolerates between BT-112 and BT-109 plus BT-110.
	 *
	 * Only an invoice that already totals BT-110 and BT-112 less that gap gets the line: any other
	 * difference is a line read wrong, and it stays reported.
	 *
	 * @param	FactureFournisseur	$invoice			The invoice the import has just built
	 * @param	array<string,mixed>	$parsedHeader		Header data of the received document
	 * @param	float				$announcedTva		BT-110 of the document
	 * @param	float				$announcedTtc		What the invoice is expected to total
	 * @param	array<int,string>	$return_messages	Messages of the import, completed here
	 * @return	bool									True when the invoice now totals what the document announces
	 */
	protected function carryExtendedGrandTotalGap(FactureFournisseur $invoice, array $parsedHeader, $announcedTva, $announcedTtc, array &$return_messages): bool
	{
		global $langs;

		$gap = SupplierInvoiceHelper::extendedGrandTotalGap($parsedHeader);
		if ($gap == 0.0 || !SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, $announcedTva, (float) $announcedTtc - $gap)) {
			return false;
		}

		if (!$this->writeRoundingLine((int) $invoice->id, $this->newRoundingLine($gap), $parsedHeader)) {
			return false;
		}
		if ($invoice->fetch((int) $invoice->id) <= 0) {
			dol_syslog(__METHOD__ . ' Cannot reload invoice id=' . $invoice->id . ' after carrying its grand total gap', LOG_ERR);
			return false;
		}
		if (!SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, $announcedTva, $announcedTtc)) {
			return false;
		}

		SupplierInvoiceHelper::clearTotalsMismatch((int) $invoice->id);

		$langs->load('einvoicing@einvoicing');
		$return_messages[] = $langs->trans('EInvoiceImportGrandTotalGapCarried', price2num($announcedTtc, 'MT'), price2num($gap, 'MT'));
		dol_syslog(__METHOD__ . ' Invoice ' . $invoice->id . ' carries the gap of ' . $gap . ' its EXTENDED document announces between BT-112 and BT-109 + BT-110', LOG_DEBUG);

		return true;
	}

	/**
	 * Mark an invoice whose document contradicts itself on the amount due for payment.
	 *
	 * BR-CO-16 fixes BT-115 as BT-112 - BT-113 + BT-114. When the document announces a payable that its
	 * own totals do not add up to, the two amounts cannot both be right, and an accounting package
	 * cannot pick one: the invoice is marked and the operator is told both figures (issue #994).
	 *
	 * @param	int						$supplierInvoiceId	Id of the invoice the import created
	 * @param	array<string,mixed>		$parsedHeader		The parsed header of the received document
	 * @param	float					$announcedTva		BT-110 of the document, absolute value
	 * @param	float					$announcedTtc		What the invoice is expected to total, absolute value
	 * @param	array<int,string>		$return_messages	Messages of the import, completed here
	 * @return	bool										True when the document contradicts itself and was marked
	 */
	protected function flagPayableMismatch($supplierInvoiceId, array $parsedHeader, $announcedTva, $announcedTtc, array &$return_messages): bool
	{
		global $langs;

		if (!isset($parsedHeader['duePayableAmount'])) {
			return false;
		}

		// BT-113 is deducted beside the invoice and not from its total, so it is added back on both sides
		$prepaid = isset($parsedHeader['totalPrepaidAmount']) ? (float) $parsedHeader['totalPrepaidAmount'] : 0.0;
		$announcedDue = (float) $parsedHeader['duePayableAmount'] + $prepaid;
		if (einvoicingAmountsEqual($announcedDue, (float) $announcedTtc)) {
			return false;
		}

		// The mark carries BT-115, the amount the document says has to be paid: it is the one the invoice
		// does not total, so validation stays blocked until someone decides which of the two figures the
		// vendor really bills. A mark carrying the total the invoice already reaches would lift itself.
		SupplierInvoiceHelper::flagTotalsMismatch($supplierInvoiceId, $announcedTva, $announcedDue);

		$langs->load('einvoicing@einvoicing');
		$return_messages[] = $langs->trans(
			'EInvoiceImportPayableMismatch',
			dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')),
			price2num((float) $parsedHeader['duePayableAmount'], 'MT'),
			price2num((float) $announcedTtc - $prepaid, 'MT')
		);
		$return_messages[] = $langs->trans('EInvoiceImportTotalsMismatchAction');

		dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' comes from a document announcing ' . $announcedDue . ' due while its own totals add up to ' . $announcedTtc . ' (BR-CO-16): validation and approval blocked', LOG_WARNING);

		return true;
	}


	/**
	 * Mark an invoice whose totals are right but which does not carry the deduction its document announces.
	 *
	 * BT-113 has no counterpart in the totals of a supplier invoice - a deposit is a discount attached to it -
	 * so this is the only place that sees the difference between an invoice of 540.28 with its deposit deducted
	 * and the same invoice without it. The mark keeps it out of validation and approval, like any other document
	 * the import could not reproduce (issue #861), and it carries BT-113 so that attaching the deposit lifts it.
	 *
	 * @param	int						$supplierInvoiceId		Id of the invoice the import created
	 * @param	array<string,mixed>		$parsedHeader			The parsed header of the received document
	 * @param	float					$announcedTva			BT-110 of the document, absolute value
	 * @param	float					$announcedTtc			BT-112 of the document, absolute value
	 * @param	float					$announcedPrepaid		BT-113 of the document, absolute value
	 * @param	string					$announcedDepositRef	Ref of deposit when prepaid amount is done with such a deposit
	 * @param	array<int,string>		$return_messages		Messages of the import, completed here
	 * @return	void
	 */
	protected function flagPrepaidMismatch($supplierInvoiceId, array $parsedHeader, $announcedTva, $announcedTtc, $announcedPrepaid, $announcedDepositRef, array &$return_messages)
	{
		global $langs;

		SupplierInvoiceHelper::flagTotalsMismatch($supplierInvoiceId, $announcedTva, $announcedTtc, $announcedPrepaid, $announcedDepositRef);

		$langs->load('einvoicing@einvoicing');
		$return_messages[] = $langs->trans(
			'EInvoiceImportPrepaidMismatch',
			dol_escape_htmltag((string) ($parsedHeader['documentno'] ?? '')),
			price2num($announcedPrepaid, 'MT'),
			price2num(SupplierInvoiceHelper::linkedDepositAmount((int) $supplierInvoiceId), 'MT')
		);
		$return_messages[] = $langs->trans('EInvoiceImportTotalsMismatchAction');

		dol_syslog(__METHOD__ . ' Invoice ' . $supplierInvoiceId . ' does not carry the ' . $announcedPrepaid . ' incl. VAT the received document announces as already paid: validation and approval blocked', LOG_WARNING);
	}



	/**
	 * Carry the document level charges of a received document (BG-21) as lines of the supplier invoice.
	 *
	 * A supplier invoice holds no positive amount at document level: the allowances (BG-20) became a
	 * DiscountAbsolute while the charges were dropped, silently shrinking the invoice (issue #726), though BR-CO-13
	 * counts BT-108 into the total. They are written as one line per charge, a single unit at BT-99, with the VAT
	 * rate BT-103 and the reason BT-104 (or BT-105 when only that is present, BR-38 requiring one of the two).
	 *
	 * @param	int						$supplierInvoiceId			Id of the invoice being imported
	 * @param	array<int,array<string,mixed>>	$headerAllowancesCharges	Parsed ram:SpecifiedTradeAllowanceCharge of the header
	 * @param	array<int,string>		$return_messages			Messages of the import, completed here
	 * @param	?float					$announcedTtc				Total the received document announces, signed, null when not known
	 * @return	array{res:int,message?:string}						res 1 on success, -1 on failure
	 */
	protected function createHeaderChargeLines($supplierInvoiceId, array $headerAllowancesCharges, &$return_messages, $announcedTtc = null): array
	{
		global $db;

		$chargeLines = $this->buildHeaderChargeLines($headerAllowancesCharges);

		if (empty($chargeLines)) {
			return ['res' => 1];
		}

		// Reuse the writer of the import rather than FactureFournisseur::addline(), whose signature moved
		// between the supported cores: the invoice is reloaded and handed only the lines to add, so the
		// ones already written are left alone.
		$carrier = new FactureFournisseur($db);
		if ($carrier->fetch((int) $supplierInvoiceId) <= 0) {
			return ['res' => -1, 'message' => 'Failed to reload the supplier invoice to add its document level charges'];
		}
		$carrier->lines = $chargeLines;

		if (!$this->createSupplierInvoiceLinesIntoDatabase($carrier, $announcedTtc)) {
			return ['res' => -1, 'message' => 'Failed to add the document level charges of the received document as invoice lines'];
		}

		$return_messages[] = count($chargeLines) . ' document level charge(s) of the received document were added as invoice lines.';

		return ['res' => 1];
	}


	/**
	 * Turn the document level charges of a received document into the invoice lines that carry them.
	 *
	 * Split out of createHeaderChargeLines() because it is the whole decision - which entries are charges,
	 * what each line is worth and how it is labelled - and it touches neither the database nor the core.
	 *
	 * @param	array<int,array<string,mixed>>	$headerAllowancesCharges	Parsed ram:SpecifiedTradeAllowanceCharge of the header
	 * @return	SupplierInvoiceLine[]										One line per charge, in the order of the document
	 */
	protected function buildHeaderChargeLines(array $headerAllowancesCharges)
	{
		global $db, $langs;

		if (empty($headerAllowancesCharges)) {
			return array();
		}

		$chargeLines = array();

		foreach ($headerAllowancesCharges as $allowanceCharge) {
			// Charges only (BG-21). The allowances are handled by createHeaderDiscounts().
			if (($allowanceCharge['indicator'] ?? '') !== 'true') {
				continue;
			}

			$actualAmount = (float) ($allowanceCharge['actualAmount'] ?? 0);
			if ($actualAmount == 0.0) {
				continue;
			}

			$reason = trim((string) ($allowanceCharge['reason'] ?? ''));
			$reasonCode = trim((string) ($allowanceCharge['reasonCode'] ?? ''));
			if ($reason === '') {
				// BR-38 accepts a reason code alone, and a bare code says nothing to whoever reads the
				// invoice, so it is labelled.
				$reason = $langs->transnoentitiesnoconv('EInvoicingDocumentLevelCharge');
				if ($reasonCode !== '') {
					$reason .= ' (' . $reasonCode . ')';
				}
			}

			$line = new SupplierInvoiceLine($db);
			$line->desc = $reason;
			$line->qty = 1;
			$line->subprice = $actualAmount;
			$line->tva_tx = (float) ($allowanceCharge['rateApplicablePercent'] ?? 0);
			$line->product_type = 1;	// A charge is a service, never a stocked good
			$line->remise_percent = 0;

			$chargeLines[] = $line;
		}

		return $chargeLines;
	}


	/**
	 * Carry BT-114, the rounding amount of a received document, as a line of the supplier invoice.
	 *
	 * BR-CO-16 makes BT-115 the invoice total plus that amount, and it is BT-115 the buyer actually pays.
	 * Left out, the invoice totals a cent more than what is debited and can never be settled by the
	 * payment - an accounting package has to be right to the cent, so the amount is carried where a book
	 * carries it, on a line of its own, out of every taxable base (issue #994).
	 *
	 * @param	int						$supplierInvoiceId	Id of the invoice being imported
	 * @param	array<string,mixed>		$parsedHeader		Header data of the received document
	 * @param	array<int,string>		$return_messages	Messages of the import, completed here
	 * @return	array{res:int,message?:string}				res 1 on success, -1 on failure
	 */
	protected function createRoundingLine($supplierInvoiceId, array $parsedHeader, array &$return_messages): array
	{
		global $langs;

		$roundingLine = $this->buildRoundingLine($parsedHeader);
		if ($roundingLine === null) {
			return ['res' => 1];
		}

		if (!$this->writeRoundingLine((int) $supplierInvoiceId, $roundingLine, $parsedHeader)) {
			return ['res' => -1, 'message' => 'Failed to add the rounding amount of the received document as an invoice line'];
		}

		$langs->load('einvoicing@einvoicing');
		$return_messages[] = $langs->trans('EInvoiceImportRoundingLineAdded', price2num($roundingLine->subprice, 'MT'));

		return ['res' => 1];
	}

	/**
	 * Add a rounding line to a supplier invoice being imported.
	 *
	 * @param	int						$supplierInvoiceId	Id of the invoice being imported
	 * @param	SupplierInvoiceLine		$roundingLine		The line to add
	 * @param	array<string,mixed>		$parsedHeader		Header data of the received document
	 * @return	bool										True on success
	 */
	protected function writeRoundingLine(int $supplierInvoiceId, SupplierInvoiceLine $roundingLine, array $parsedHeader): bool
	{
		global $db;

		// Same writer as the document level charges: FactureFournisseur::addline() moved between the
		// supported cores, and the invoice is handed only the line to add.
		$carrier = new FactureFournisseur($db);
		if ($carrier->fetch($supplierInvoiceId) <= 0) {
			dol_syslog(__METHOD__ . ' Cannot reload invoice id=' . $supplierInvoiceId . ' to add a rounding line', LOG_ERR);
			return false;
		}
		// The core documents that property as CommonInvoiceLine[] while its own writer fills it with
		// SupplierInvoiceLine, which extends CommonObjectLine. Same assignment as the charge lines above.
		$carrier->lines = array($roundingLine);	// @phpstan-ignore assign.propertyType

		return $this->createSupplierInvoiceLinesIntoDatabase($carrier, SupplierInvoiceHelper::announcedTotalTtc($parsedHeader));
	}

	/**
	 * Build the line that carries BT-114, or nothing when the document rounds no amount.
	 *
	 * Split out of createRoundingLine() because it is the whole decision and it touches neither the
	 * database nor the core. The line bears no VAT of its own: BT-116 and BT-117 are announced without it,
	 * and it is marked so that every per-rate comparison leaves it out.
	 *
	 * @param	array<string,mixed>		$parsedHeader	Header data of the received document
	 * @return	?SupplierInvoiceLine					The rounding line, or null when there is nothing to carry
	 */
	protected function buildRoundingLine(array $parsedHeader)
	{
		$rounding = SupplierInvoiceHelper::documentRoundingAmount($parsedHeader);
		if (einvoicingAmountsEqual($rounding, 0.0)) {
			return null;
		}

		return $this->newRoundingLine($rounding);
	}

	/**
	 * A line out of every taxable base, marked so that every per-rate comparison leaves it out.
	 *
	 * @param	float	$amount		Amount of the line, with the sign of the document
	 * @return	SupplierInvoiceLine
	 */
	protected function newRoundingLine(float $amount)
	{
		global $db, $langs;

		$langs->load('einvoicing@einvoicing');

		$line = new SupplierInvoiceLine($db);
		$line->desc = $langs->transnoentitiesnoconv('EInvoicingRoundingAmount');
		$line->qty = 1;
		$line->subprice = $amount;
		$line->tva_tx = 0;
		$line->product_type = 1;	// A rounding is no stocked good
		$line->remise_percent = 0;
		$line->special_code = SupplierInvoiceHelper::EINVOICING_SPECIAL_CODE_ROUNDING_LINE;

		return $line;
	}


	/**
	 * Create Dolibarr global discount exceptions from CII header allowances.
	 *
	 * Only processes allowances (indicator = "false"), ignores charges (indicator = "true").
	 * Returns array of created fk_remise_except IDs.
	 *
	 * @param array<int,array{indicator?:?string,rateApplicablePercent?:?float,reason?:?string}>  $headerAllowancesCharges  	parsed headerAllowancesCharges array
	 * @param int    $fk_soc                  	supplier ID
	 * @param string $description             	invoice number or any reference
	 * @return array{-1:string}|array<int,int>	[ originalIndex => fk_remise_except_id ] or '-1' on error
	 *
	 * @phan-suppress PhanDeprecatedProperty  DiscountAbsolute::create() reads amount_* and fk_soc, and
	 *               nothing else, from Dolibarr 18 to the development branch: the core deprecated those
	 *               properties but its own writer still needs them. See the comment on fk_soc below.
	 */
	protected function createHeaderDiscounts(array $headerAllowancesCharges, int $fk_soc, string $description): array
	{
		global $db, $user;

		$result = [];

		foreach ($headerAllowancesCharges as $index => $allowanceCharge) {
			// Allowances only (BG-20, ChargeIndicator false). A document level charge (BG-21) adds to the
			// total instead of subtracting from it, and a discount of Dolibarr can only subtract, so it is
			// carried as a line of the invoice by createHeaderChargeLines().
			if (($allowanceCharge['indicator'] ?? '') !== 'false') {
				continue;
			}

			$actualAmount = (float) ($allowanceCharge['actualAmount'] ?? 0);
			if ($actualAmount === 0.0) {
				continue;
			}

			$remise = new DiscountAbsolute($db);
			// Both properties carry the thirdparty, because the core does not read the same one everywhere:
			// DiscountAbsolute::create() inserts fk_soc up to Dolibarr 19 and socid from Dolibarr 20 on. Filling
			// only one of them writes fk_soc = 0 on the older cores, which the foreign key of
			// llx_societe_remise_except refuses - and the whole synchronization stops on that flow.
			$remise->fk_soc         = $fk_soc;
			$remise->socid          = $fk_soc;
			$remise->amount_ht       = $actualAmount;
			$remise->amount_tva      = round($actualAmount * (($allowanceCharge['rateApplicablePercent'] ?? 0) / 100), 2);
			$remise->amount_ttc      = round($remise->amount_ht + $remise->amount_tva, 2);
			$remise->total_ht 		= $remise->amount_ht;
			$remise->total_tva 		= $remise->amount_tva;
			$remise->total_ttc 		= $remise->amount_ttc;
			$remise->tva_tx          = (float) ($allowanceCharge['rateApplicablePercent'] ?? 0);
			$remise->fk_user         = $user->id;
			$remise->description     = $allowanceCharge['reason'] ?? $description;
			$remise->discount_type   = 1;

			$id = $remise->create($user);

			if ($id > 0) {
				$result[$index] = $id;
			} else {
				dol_syslog(__METHOD__ . ' Failed to create discount exception: ' . $remise->error, LOG_WARNING);
				return array(-1 => 'Failed to create discount exception: ' . $remise->error);
			}
		}

		return $result;
	}

	/**
	 * Get an existing available Dolibarr discount exception linked to a deposit (acompte) supplier invoice,
	 * or create it by grouping the deposit invoice's lines by VAT rate.
	 *
	 * Shared by both the line-level and document-level deposit handling blocks of
	 * doCreateSupplierInvoiceFromSource(), in both CIIProtocol and FacturXProtocol (which inherits
	 * this method): the exact same logic was duplicated 4 times before being extracted here.
	 *
	 * @param FactureFournisseur $linkedObject       The deposit (TYPE_DEPOSIT) supplier invoice referenced by the final invoice
	 * @param ?float             $expectedTvaTx      Optional VAT rate expected by the referencing line, to pick the matching discount
	 * @param int[]              $excludeDiscountIds Discount row IDs already queued at line level in the current import
	 * @return array{res:int<-1,1>, message?:string, fkRemise?:int} 'res' 1 on success with 'fkRemise', -1 on error with 'message'
	 *
	 * @phan-suppress PhanDeprecatedProperty  Same as createHeaderDiscounts(): DiscountAbsolute::create()
	 *               reads amount_*, multicurrency_amount_* and fk_soc only, from Dolibarr 18 to the
	 *               development branch.
	 */
	protected function getOrCreateDepositDiscount(FactureFournisseur $linkedObject, $expectedTvaTx = null, array $excludeDiscountIds = array())
	{
		global $db, $user;

		// Check if deposit invoice already has converted discounts: reuse only an unconsumed row matching VAT rate.
		$sql = 'SELECT rowid, tva_tx, fk_invoice_supplier, fk_invoice_supplier_line';
		$sql .= ' FROM ' . MAIN_DB_PREFIX . 'societe_remise_except';
		$sql .= ' WHERE entity IN (' . getEntity('invoice') . ')';
		$sql .= ' AND fk_invoice_supplier_source = ' . ((int) $linkedObject->id);
		$sql .= ' ORDER BY rowid ASC';

		$resql = $db->query($sql);
		if (!$resql) {
			return ['res' => -1, 'message' => 'Database error looking up deposit discount for supplier invoice ' . $linkedObject->ref . ': ' . $db->lasterror()];
		}

		$existingRows = array();
		while ($obj = $db->fetch_object($resql)) {
			$existingRows[] = $obj;
		}

		if (!empty($existingRows)) {
			$availableRows = array();
			foreach ($existingRows as $row) {
				$rowId = (int) $row->rowid;
				$isConsumed = ((int) ($row->fk_invoice_supplier_line ?? 0) > 0) || ((int) ($row->fk_invoice_supplier ?? 0) > 0);
				if (!$isConsumed && !in_array($rowId, $excludeDiscountIds, true)) {
					$availableRows[] = $row;
				}
			}

			if ($expectedTvaTx !== null) {
				foreach ($availableRows as $row) {
					if (abs((float) $row->tva_tx - (float) $expectedTvaTx) < 0.001) {
						return ['res' => 1, 'fkRemise' => (int) $row->rowid];
					}
				}
			} elseif (!empty($availableRows)) {
				return ['res' => 1, 'fkRemise' => (int) $availableRows[0]->rowid];
			}

			return ['res' => -1, 'message' => 'No available deposit discount for supplier invoice ' . $linkedObject->ref . ' (deposit already consumed or no matching VAT rate)'];
		}

		// Loop on each vat rate
		'
		@phan-var-force array<string,float> $amount_ht
		@phan-var-force array<string,float> $amount_tva
		@phan-var-force array<string,float> $amount_ttc
		@phan-var-force array<string,float> $multicurrency_amount_ht
		@phan-var-force array<string,float> $multicurrency_amount_tva
		@phan-var-force array<string,float> $multicurrency_amount_ttc
		';
		$amount_ht = $amount_tva = $amount_ttc = array();
		$multicurrency_amount_ht = $multicurrency_amount_tva = $multicurrency_amount_ttc = array();
		foreach ($linkedObject->lines as $line) {
			if ($line->product_type < 9 && $line->total_ht != 0) { // Remove lines with product_type greater than or equal to 9 and no need to create discount if amount is null
				$keyforvatrate = $line->tva_tx . ($line->vat_src_code ? ' (' . $line->vat_src_code . ')' : '');

				// Open the accumulators for a rate met for the first time. Adding to a key that does not
				// exist yet is what the core does here, and it costs six "Undefined array key" warnings
				// per deposit converted - silent on a web page, but they are real and they pile up in the
				// PHP log of every synchronization that imports an invoice linked to a deposit.
				if (!isset($amount_ht[$keyforvatrate])) {
					$amount_ht[$keyforvatrate] = 0;
					$amount_tva[$keyforvatrate] = 0;
					$amount_ttc[$keyforvatrate] = 0;
					$multicurrency_amount_ht[$keyforvatrate] = 0;
					$multicurrency_amount_tva[$keyforvatrate] = 0;
					$multicurrency_amount_ttc[$keyforvatrate] = 0;
				}

				$amount_ht[$keyforvatrate] += $line->total_ht;
				$amount_tva[$keyforvatrate] += $line->total_tva;
				$amount_ttc[$keyforvatrate] += $line->total_ttc;
				$multicurrency_amount_ht[$keyforvatrate] += $line->multicurrency_total_ht;
				$multicurrency_amount_tva[$keyforvatrate] += $line->multicurrency_total_tva;
				$multicurrency_amount_ttc[$keyforvatrate] += $line->multicurrency_total_ttc;
			}
		}

		$fkRemise = 0;
		$matchedFkRemise = 0;
		$discount = new DiscountAbsolute($db);
		$discount->description = '(DEPOSIT)';
		$discount->discount_type = 1; // Supplier discount
		$discount->fk_soc = $linkedObject->socid;
		$discount->socid = $linkedObject->socid;
		$discount->fk_invoice_supplier_source = $linkedObject->id;
		if (!empty($linkedObject->multicurrency_code)) {
			$discount->multicurrency_code = $linkedObject->multicurrency_code;
			$discount->multicurrency_tx = $linkedObject->multicurrency_tx;
		}
		foreach ($amount_ht as $tva_tx => $xxx) {  // @phan-suppress-current-line PhanEmptyForeach
			$discount->amount_ht = abs((float) $amount_ht[$tva_tx]);  // @phan-suppress-current-line PhanTypeInvalidDimOffset
			$discount->amount_tva = abs((float) $amount_tva[$tva_tx]);  // @phan-suppress-current-line PhanTypeInvalidDimOffset
			$discount->amount_ttc = abs((float) $amount_ttc[$tva_tx]);  // @phan-suppress-current-line PhanTypeInvalidDimOffset
			$discount->multicurrency_amount_ht = abs((float) $multicurrency_amount_ht[$tva_tx]);  // @phan-suppress-current-line PhanTypeInvalidDimOffset
			$discount->multicurrency_amount_tva = abs((float) $multicurrency_amount_tva[$tva_tx]);  // @phan-suppress-current-line PhanTypeInvalidDimOffset
			$discount->multicurrency_amount_ttc = abs((float) $multicurrency_amount_ttc[$tva_tx]);  // @phan-suppress-current-line PhanTypeInvalidDimOffset

			// Clean vat code
			$reg = array();
			$vat_src_code = '';
			if (preg_match('/\((.*)\)/', $tva_tx, $reg)) {
				$vat_src_code = $reg[1];
				$tva_tx = preg_replace('/\s*\(.*\)/', '', $tva_tx); // Remove code into vatrate.
			}

			$discount->tva_tx = abs((float) $tva_tx);
			$discount->vat_src_code = $vat_src_code;

			$result = $discount->create($user);
			if ($result < 0) {
				return ['res' => -1, 'message' => 'Failed to create discount for deposit line: ' . $discount->error];
			}
			$fkRemise = $result;
			if ($expectedTvaTx !== null && abs((float) $discount->tva_tx - (float) $expectedTvaTx) < 0.001) {
				$matchedFkRemise = $result;
			}
		}

		if ($expectedTvaTx !== null) {
			if ($matchedFkRemise <= 0) {
				return ['res' => -1, 'message' => 'No deposit discount matching VAT rate ' . $expectedTvaTx . '% was found on supplier invoice ' . $linkedObject->ref];
			}
			return ['res' => 1, 'fkRemise' => $matchedFkRemise];
		}

		return ['res' => 1, 'fkRemise' => $fkRemise];
	}


	/**
	 * Write the VAT the document announces onto the lines that carry each rate.
	 *
	 * update_price() sums the VAT stored on the lines instead of recomputing it, so an amount written here
	 * is the amount the invoice totals. The difference goes on the last line of the rate, which is where the
	 * core puts a rounding difference too. A rate whose taxable base is not already the announced BT-116 is
	 * refused outright: that is a line the import read wrong, and no rounding convention explains it.
	 *
	 * @param	int						$supplierInvoiceId	Id of the invoice being imported
	 * @param	array<string,mixed>		$parsedHeader		The parsed header, for its BG-23 breakdown
	 * @return	bool										True when every announced rate was carried
	 */
	protected function carryAnnouncedVatOntoLines($supplierInvoiceId, array $parsedHeader): bool
	{
		global $db;

		if (empty($parsedHeader['taxBreakdown']) || !is_array($parsedHeader['taxBreakdown'])) {
			return false;
		}

		$invoice = new FactureFournisseur($db);
		if ($invoice->fetch((int) $supplierInvoiceId) <= 0 || $invoice->fetch_lines() <= 0) {
			return false;
		}

		// The document announces its VAT by rate (BG-23) and not by line, so the lines are grouped the same way.
		$groups = array();
		foreach ($invoice->lines as $line) {
			// A deposit is carried as a negative line of the same rate, and BT-116 is announced before it is
			// deducted: left in, it puts the taxable base of its rate below the announced one and the rate is
			// refused, which is what left a correctly attached deposit unable to be validated (issue #948).
			// Same predicate the module already uses to skip what is not a billed line.
			// The rounding line (BT-114) belongs to no taxable base either (issue #994).
			if ((int) $line->product_type == 9 || !empty($line->fk_remise_except) || SupplierInvoiceHelper::isRoundingLine($line)) {
				continue;
			}
			$rate = (string) price2num($line->tva_tx);
			$groups[$rate]['base'] = ($groups[$rate]['base'] ?? 0) + (float) $line->total_ht;
			$groups[$rate]['vat'] = ($groups[$rate]['vat'] ?? 0) + (float) $line->total_tva;
			$groups[$rate]['lines'] = ($groups[$rate]['lines'] ?? 0) + 1;
			$groups[$rate]['last'] = $line;
		}

		$carry = array();
		foreach ($parsedHeader['taxBreakdown'] as $tax) {
			if (($tax['typeCode'] ?? '') !== 'VAT') {
				continue;
			}
			$rate = (string) price2num($tax['rateApplicablePercent'] ?? 0);
			if (empty($groups[$rate])) {
				return false;
			}

			// The document announces BG-23 with its own sign, which a credit note stored negative reverses.
			$sign = SupplierInvoiceHelper::documentSign($invoice, SupplierInvoiceHelper::announcedTotalTtc($parsedHeader));
			if (!einvoicingAmountsEqual($groups[$rate]['base'], $sign * (float) ($tax['basisAmount'] ?? 0))) {
				return false;
			}

			$difference = round($sign * (float) ($tax['calculatedAmount'] ?? 0) - $groups[$rate]['vat'], 2);
			// A rounding convention moves the VAT of a rate by at most a cent per line, each line VAT being
			// rounded once and their total once more. Beyond that the document says something no convention
			// explains, and it is reported rather than written in.
			if (abs($difference) > 0.01 * ($groups[$rate]['lines'] + 1)) {
				return false;
			}
			if (!einvoicingAmountsEqual($difference, 0.0)) {
				$carry[] = array($groups[$rate]['last'], $difference);
			}
		}

		if (empty($carry)) {
			return false;
		}

		foreach ($carry as $entry) {
			list($line, $difference) = $entry;
			$vat = (float) price2num((float) $line->total_tva + $difference, 'MT');
			$ttc = (float) price2num((float) $line->total_ht + $vat + (float) $line->total_localtax1 + (float) $line->total_localtax2, 'MT');

			$sql = "UPDATE " . MAIN_DB_PREFIX . "facture_fourn_det SET tva = " . ((float) $vat) . ", total_ttc = " . ((float) $ttc);
			$sql .= " WHERE rowid = " . (int) $line->rowid;
			if (!$db->query($sql)) {
				dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
				return false;
			}
		}

		// The header follows the lines it sums, which is what update_price() would do - it is written
		// straight because that call would recompute the VAT of the lines and undo them.
		$sql = "SELECT SUM(total_ht) as ht, SUM(tva) as tva, SUM(total_ttc) as ttc";
		$sql .= " FROM " . MAIN_DB_PREFIX . "facture_fourn_det WHERE fk_facture_fourn = " . (int) $supplierInvoiceId;
		$resql = $db->query($sql);
		if (!$resql || !($totals = $db->fetch_object($resql))) {
			dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
			return false;
		}

		$sql = "UPDATE " . MAIN_DB_PREFIX . "facture_fourn SET";
		$sql .= " total_ht = " . ((float) $totals->ht);
		$sql .= ", total_tva = " . ((float) $totals->tva);
		$sql .= ", total_ttc = " . ((float) $totals->ttc);
		$sql .= " WHERE rowid = " . (int) $supplierInvoiceId;
		if (!$db->query($sql)) {
			dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
			return false;
		}

		return true;
	}

	/**
	 * Move onto a line the gap an EXTENDED document tolerates between its lines and the net amount it announces.
	 *
	 * EXTENDED-CTC-FR replaces BR-CO-10 and BR-S-08 with BR-FREXT-CO-10 and BR-FREXT-S-08: the lines of a rate may
	 * miss its BT-116 by a cent per line. A vendor billing prices that include VAT lands there: four train tickets
	 * add up to 52.56 while the document announces 52.55 + 5.25 = 57.80, which no VAT calculation mode rebuilds
	 * from the lines (issue #1198). The gap goes onto the unit price of the last line of the rate that carries it
	 * to the cent, so the line stays consistent through any later recalculation, which starts from the unit price.
	 *
	 * @param	int					$supplierInvoiceId	Id of the invoice the import has just built
	 * @param	array<string,mixed>	$parsedHeader		Header data of the received document
	 * @return	?array{rows:array<int,array<string,mixed>>,moves:array<int,array{rang:int,gap:float,lines:float,announced:float}>}	The lines as they were and what moved, null when nothing moved
	 */
	protected function moveExtendedBaseGapOntoLines($supplierInvoiceId, array $parsedHeader)
	{
		global $db;

		if (!SupplierInvoiceHelper::isExtendedDocument($parsedHeader) || empty($parsedHeader['taxBreakdown']) || !is_array($parsedHeader['taxBreakdown'])) {
			return null;
		}
		$invoice = new FactureFournisseur($db);
		if ($invoice->fetch((int) $supplierInvoiceId) <= 0 || $invoice->fetch_lines() <= 0) {
			return null;
		}
		$invoice->fetch_thirdparty();
		$sign = SupplierInvoiceHelper::documentSign($invoice, SupplierInvoiceHelper::announcedTotalTtc($parsedHeader));
		// Only a net amount that misses BT-109 is moved: one that totals it is right, whatever BG-23 rounds (issue #1166)
		$announcedHt = SupplierInvoiceHelper::announcedTotalHt($parsedHeader);
		$deposits = SupplierInvoiceHelper::linkedDepositTotals((int) $supplierInvoiceId);
		$ht = $sign * ((float) $invoice->total_ht + $deposits['ttc'] - $deposits['tva']);
		if ($announcedHt === null || abs($ht - $announcedHt) < 0.005) {
			return null;
		}

		// Grouped the way carryAnnouncedVatOntoLines() groups them, for the same reasons
		$groups = array();
		foreach (array_values($invoice->lines) as $position => $line) {
			if ((int) $line->product_type == 9 || !empty($line->fk_remise_except) || SupplierInvoiceHelper::isRoundingLine($line)) {
				continue;
			}
			$rate = (string) price2num($line->tva_tx);
			$groups[$rate]['base'] = ($groups[$rate]['base'] ?? 0) + (float) $line->total_ht;
			$groups[$rate]['lines'][$position + 1] = $line;
		}

		$targets = array();
		foreach ($parsedHeader['taxBreakdown'] as $tax) {
			if (($tax['typeCode'] ?? '') !== 'VAT') {
				continue;
			}
			$rate = (string) price2num($tax['rateApplicablePercent'] ?? 0);
			if (empty($groups[$rate])) {
				return null;
			}
			$gap = round($sign * (float) ($tax['basisAmount'] ?? 0) - $groups[$rate]['base'], 2);
			if (abs($gap) < 0.005) {
				continue;
			}
			// BR-FREXT-S-08: beyond a cent per line, a base that differs is a line the import read wrong
			if (abs($gap) > SupplierInvoiceHelper::extendedTolerance($parsedHeader, $rate) + 0.0001) {
				return null;
			}
			$targets[$rate] = $gap;
		}
		if (empty($targets) || abs($ht + array_sum($targets) - $announcedHt) >= 0.005) {
			return null;
		}

		$columns = 'rowid, pu_ht, pu_ttc, total_ht, tva, total_localtax1, total_localtax2, total_ttc, multicurrency_subprice, multicurrency_total_ht, multicurrency_total_tva, multicurrency_total_ttc';
		$resql = $db->query('SELECT ' . $columns . ' FROM ' . MAIN_DB_PREFIX . 'facture_fourn_det WHERE fk_facture_fourn = ' . (int) $supplierInvoiceId);
		if (!$resql) {
			dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
			return null;
		}
		$rows = array();
		while ($row = $db->fetch_array($resql)) {
			$rows[] = $row;
		}

		$moves = array();
		foreach ($targets as $rate => $gap) {
			$moved = false;
			foreach (array_reverse($groups[$rate]['lines'], true) as $position => $line) {
				$amounts = $this->lineAmountsForTotal($line, (float) $line->total_ht + $sign * $gap, $invoice);
				if ($amounts === null) {
					continue;
				}
				$sql = 'UPDATE ' . MAIN_DB_PREFIX . 'facture_fourn_det SET';
				$sql .= ' pu_ht = ' . ((float) $amounts[3]) . ', pu_ttc = ' . ((float) $amounts[5]);
				$sql .= ', total_ht = ' . ((float) $amounts[0]) . ', tva = ' . ((float) $amounts[1]) . ', total_ttc = ' . ((float) $amounts[2]);
				$sql .= ', total_localtax1 = ' . ((float) $amounts[9]) . ', total_localtax2 = ' . ((float) $amounts[10]);
				$sql .= ', multicurrency_subprice = ' . ((float) $amounts[19]) . ', multicurrency_total_ht = ' . ((float) $amounts[16]);
				$sql .= ', multicurrency_total_tva = ' . ((float) $amounts[17]) . ', multicurrency_total_ttc = ' . ((float) $amounts[18]);
				$sql .= ' WHERE rowid = ' . (int) $line->id;
				if (!$db->query($sql)) {
					dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
					$this->restoreLineAmounts($rows);
					return null;
				}
				$moves[] = array('rang' => (int) $position, 'gap' => $gap, 'lines' => $sign * $groups[$rate]['base'], 'announced' => $sign * $groups[$rate]['base'] + $gap);
				$moved = true;
				break;
			}
			if (!$moved) {
				$this->restoreLineAmounts($rows);
				return null;
			}
		}

		// The header follows its lines; '0' keeps the VAT of each line as calculated from its unit price
		if ($invoice->update_price(1, '0', 0, $invoice->thirdparty) < 0) {
			$this->restoreLineAmounts($rows);
			return null;
		}

		return array('rows' => $rows, 'moves' => $moves);
	}

	/**
	 * Amounts of a line once its unit price is set so that it totals a given net amount.
	 *
	 * @param	object				$line		A line of the supplier invoice
	 * @param	float				$totalHt	Net amount the line has to total, as stored
	 * @param	FactureFournisseur	$invoice	The invoice, with its thirdparty loaded
	 * @return	?array<int,string>				What calcul_price_total() returns, null when no unit price totals that amount
	 */
	protected function lineAmountsForTotal($line, $totalHt, FactureFournisseur $invoice)
	{
		$qty = (float) $line->qty;
		$factor = $qty * (1 - (float) $line->remise_percent / 100);
		if (abs($factor) < 0.000001) {
			return null;
		}
		$pu = (float) price2num($totalHt / $factor, 'MU');
		$localtaxes = array($line->localtax1_type, $line->localtax1_tx, $line->localtax2_type, $line->localtax2_tx);
		// @phpstan-ignore argument.type (a quantity may be decimal, the core documents it int)
		$amounts = calcul_price_total($qty, $pu, (float) $line->remise_percent, (float) $line->tva_tx, (float) $line->localtax1_tx, (float) $line->localtax2_tx, 0, 'HT', (int) $line->info_bits, (int) $line->product_type, $invoice->thirdparty, $localtaxes, 100, (float) ($invoice->multicurrency_tx ?: 1));

		return (abs((float) $amounts[0] - $totalHt) < 0.005) ? $amounts : null;
	}

	/**
	 * Put back the amounts of supplier invoice lines saved by moveExtendedBaseGapOntoLines().
	 *
	 * @param	array<int,array<string,mixed>>	$rows	The lines as read from facture_fourn_det
	 * @return	void
	 */
	protected function restoreLineAmounts(array $rows)
	{
		global $db;

		foreach ($rows as $row) {
			$sets = array();
			foreach ($row as $column => $value) {
				if (!is_string($column) || $column === 'rowid') {
					continue;
				}
				$sets[] = $column . ' = ' . ($value === null ? 'NULL' : (float) $value);
			}
			if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . 'facture_fourn_det SET ' . implode(', ', $sets) . ' WHERE rowid = ' . (int) $row['rowid'])) {
				dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
			}
		}
	}

	/**
	 * Remove attachment nodes to get a smaller XML
	 * @param string $xmlData The XML data to process
	 * @param string $note    What is written in place of the binary, told to whoever reads the XML later
	 * @return string Cleaned XML
	 */
	public static function removeAttachmentFromXml(string $xmlData, string $note = self::ATTACHMENT_REMOVED_NOTE): string
	{
		$xmlData = self::stripStrayXmlDeclarations($xmlData);
		$xmlDoc = ReceivedXmlLoader::loadString($xmlData, __METHOD__);
		if ($xmlDoc->documentElement === null) {
			throw new Exception(__METHOD__ . " : failed to load XML data");
		}

		// Remove AttachedDocument nodes
		$xpath = new DOMXPath($xmlDoc);
		// Voluntary use non namespace specific path (to not have to manage different CII namespaces)
		$attachedDocumentNodes = $xpath->query('//*[local-name()="AdditionalReferencedDocument"]/*[local-name()="AttachmentBinaryObject"]');

		if (count($attachedDocumentNodes) >= 1) {
			foreach ($attachedDocumentNodes as $attachedDocumentNode) {
				// Just replace node value
				$attachedDocumentNode->nodeValue = $note;
				// Or completely remove node if you prefer :
				// if ($attachedDocumentNode && isset($attachedDocumentNode->parentNode)) {
				// 	$attachedDocumentNode->parentNode->removeChild($attachedDocumentNode);
				// }
			}
			return $xmlDoc->saveXML();
		}

		return $xmlData;
	}

	/**
	 * The files an issuer embedded in its invoice (BT-125), decoded and named.
	 *
	 * A base64 blob is only returned when its declared mime code (BT-125-1) is one EN 16931 allows: the
	 * extension is taken from that code, never from the file name the document carries, so a received
	 * document cannot choose the extension its content is stored under.
	 *
	 * @param  string $xmlData The received CII XML
	 * @return array<int,array{filename:string,mimecode:string,extension:string,content:string}>	One entry per readable attachment, in document order
	 */
	public static function extractEmbeddedAttachments(string $xmlData): array
	{
		$attachments = array();

		if ($xmlData === '') {
			return $attachments;
		}

		$xmlDoc = ReceivedXmlLoader::loadString(self::stripStrayXmlDeclarations($xmlData), __METHOD__);
		if ($xmlDoc->documentElement === null) {
			dol_syslog(__METHOD__ . " failed to load XML data, no attachment extracted", LOG_WARNING, 0, '_einvoicing');
			return $attachments;
		}

		$xpath = new DOMXPath($xmlDoc);
		// Namespace agnostic on purpose, like removeAttachmentFromXml() above
		$nodes = $xpath->query('//*[local-name()="AdditionalReferencedDocument"]/*[local-name()="AttachmentBinaryObject"]');
		if ($nodes === false) {
			return $attachments;
		}

		$rank = 0;
		foreach ($nodes as $node) {
			$rank++;
			if (!($node instanceof DOMElement)) {
				continue;
			}

			$mimecode = strtolower(trim($node->getAttribute('mimeCode')));
			if (!isset(self::ATTACHMENT_MIME_EXTENSIONS[$mimecode])) {
				dol_syslog(__METHOD__ . " attachment #" . $rank . " ignored, mime code " . ($mimecode === '' ? '(none)' : $mimecode) . " is not one EN 16931 allows", LOG_WARNING, 0, '_einvoicing');
				continue;
			}

			$base64 = preg_replace('/\s+/', '', (string) $node->nodeValue);
			$content = ($base64 === '' || $base64 === null) ? false : base64_decode($base64, true);
			if ($content === false || $content === '') {
				// An already scrubbed document lands here too: its node holds a note, not base64
				dol_syslog(__METHOD__ . " attachment #" . $rank . " ignored, its content is not readable base64", LOG_WARNING, 0, '_einvoicing');
				continue;
			}

			$extension = self::ATTACHMENT_MIME_EXTENSIONS[$mimecode];

			// The name is a label only: its own extension is dropped, the mime code gives the real one
			$filename = trim($node->getAttribute('filename'));
			if ($filename === '') {
				// Falls back on BT-122, the identifier of the referenced document, never on the
				// text of the parent: that one carries the base64 of this very node
				$filename = trim((string) $xpath->evaluate('string(../*[local-name()="IssuerAssignedID"])', $node));
			}
			$filename = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', basename($filename));
			$filename = dol_sanitizeFileName((string) $filename);
			if ($filename === '' || $filename === '-') {
				$filename = 'attachment' . $rank;
			}

			$attachments[] = array(
				'filename' => $filename,
				'mimecode' => $mimecode,
				'extension' => $extension,
				'content' => $content
			);
		}

		return $attachments;
	}

	/**
	 * The files a received container carries beside the invoice, in the shape of extractEmbeddedAttachments().
	 *
	 * @param  string $file The received document, as the access point returned it
	 * @return array<int,array{filename:string,mimecode:string,extension:string,content:string}>
	 */
	public static function extractContainerAttachments(string $file): array
	{
		return array();
	}

	/**
	 * Store the files the issuer embedded (BT-125) as attached files of the supplier invoice.
	 *
	 * This is what makes them reachable at all: the readers of this module only ever look at the
	 * invoice data of the XML, never at the binary it carries (issue #980).
	 *
	 * @param  FactureFournisseur				$supplierInvoice	The imported supplier invoice
	 * @param  array<int,array{filename:string,mimecode:string,extension:string,content:string}>	$attachments	What extractEmbeddedAttachments() returned
	 * @param  string[]							$return_messages	Messages of the import, completed here
	 * @return string[]							The names actually stored, keyed by the rank of the attachment
	 */
	protected function saveEmbeddedAttachmentsToSupplierInvoice($supplierInvoice, array $attachments, array &$return_messages): array
	{
		global $conf;

		$stored = array();
		$storednames = array();

		if (empty($attachments)) {
			return $stored;
		}

		$tempDir = $conf->einvoicing->dir_temp;
		if (!dol_is_dir($tempDir)) {
			dol_mkdir($tempDir);
		}

		foreach ($attachments as $rank => $attachment) {
			$tempPath = $tempDir . '/in_' . bin2hex(random_bytes(8)) . '_embedded.' . $attachment['extension'];
			if (file_put_contents($tempPath, $attachment['content']) === false) {
				$return_messages[] = 'Failed to write embedded attachment ' . dol_escape_htmltag($attachment['filename']) . ' to temporary location';
				continue;
			}

			$suffix = $this->embeddedAttachmentSuffix($attachment['filename'], $attachment['extension'], (int) $rank, $storednames);

			$res = $this->saveEInvoiceFileToSupplierInvoiceAttachment($supplierInvoice, $tempPath, $suffix, $attachment['extension']);
			if ($res['res'] < 0) {
				dol_delete_file($tempPath, 0, 1);
				$return_messages[] = 'Failed to save embedded attachment as attachment: ' . $res['message'];
				continue;
			}

			$stored[$rank] = $suffix;
			$storednames[] = $suffix . '.' . $attachment['extension'];
			$return_messages[] = 'Embedded attachment ' . dol_escape_htmltag($suffix . '.' . $attachment['extension']) . ' saved as attachment';
		}

		return $stored;
	}

	/**
	 * Suffix an embedded attachment is stored under, in the <ref>-<ref_supplier>_<suffix>.<ext> naming of the other imported files.
	 *
	 * @param  string   $filename		Name of the attachment, without extension
	 * @param  string   $extension		Its extension
	 * @param  int      $rank			Its rank among the attachments
	 * @param  string[] $storednames	Names already stored by this import, with extension
	 * @return string					The name itself, or followed by the rank when another attachment, the received document or its readable view has it
	 */
	protected function embeddedAttachmentSuffix(string $filename, string $extension, int $rank, array $storednames): string
	{
		// The received document, its Original and its readable view are stored after, under these names, and would overwrite it.
		$reserved = in_array(dol_strtolower($filename), array('einvoice', 'original', dol_strtolower(getDolGlobalString('EINVOICING_PDP', 'PDP'))), true);
		if ($reserved || in_array($filename . '.' . $extension, $storednames, true)) {
			return $filename . '_' . ($rank + 1);
		}

		return $filename;
	}

	/**
	 * Clear a draft supplier invoice an import is about to rebuild: its lines, and the discounts its
	 * previous import created for the document level allowances.
	 *
	 * Everything else stays: the invoice keeps its id and reference, and what hangs on them - the files
	 * attached by hand, the events, the contacts, the notes and the lifecycle statuses of the flow.
	 *
	 * @param	int		$invoiceId		Draft supplier invoice
	 * @return	array{res:int,message?:string,invoice?:FactureFournisseur}	res 1 with the cleared invoice, -1 with a message
	 */
	protected function clearSupplierInvoiceForRebuild($invoiceId)
	{
		global $db, $user;

		$invoice = new FactureFournisseur($db);
		if ($invoice->fetch((int) $invoiceId) <= 0) {
			return ['res' => -1, 'message' => 'Failed to load the supplier invoice ' . ((int) $invoiceId) . ' to import again'];
		}
		if ((int) $invoice->status !== FactureFournisseur::STATUS_DRAFT) {
			return ['res' => -1, 'message' => 'The supplier invoice ' . $invoice->ref . ' is no longer a draft, it cannot be imported again'];
		}

		// The discounts of the allowances are created again by the import: freed, they would stay
		// available as credit on the vendor, once per import. Read before the lines that consume them go.
		$einvoicing = new EInvoicing($db);
		$recorded = $einvoicing->getExtraFieldValue($invoice->id, $invoice->element, EInvoicing::EXTRAFIELD_IMPORTED_DISCOUNTS);
		if ($recorded !== null) {
			$ids = array_filter(array_map('intval', explode(',', (string) $recorded)));
		} else {
			$ids = $this->findAllowanceDiscountsOfAnOlderImport($invoice);
		}

		// deleteLine() frees the discount a line consumed, which is right for a deposit or a credit note:
		// the rebuild takes it again.
		foreach ($invoice->lines as $line) {
			if ($invoice->deleteLine($line->id) < 0) {
				return ['res' => -1, 'message' => 'Failed to delete line ' . ((int) $line->id) . ' of supplier invoice ' . $invoice->ref . ': ' . $invoice->error];
			}
		}

		// Only those still free are deleted.
		foreach ($ids as $discountId) {
			$discount = new DiscountAbsolute($db);
			if ($discount->fetch($discountId) <= 0 || !empty($discount->fk_invoice_supplier_line) || !empty($discount->fk_invoice_supplier)) {
				continue;
			}
			if ($discount->delete($user) < 0) {
				return ['res' => -1, 'message' => 'Failed to delete discount ' . $discountId . ' of supplier invoice ' . $invoice->ref . ': ' . $discount->error];
			}
		}

		// Loaded again: the totals and the list of lines have just changed.
		$invoice = new FactureFournisseur($db);
		$invoice->fetch((int) $invoiceId);

		return ['res' => 1, 'invoice' => $invoice];
	}

	/**
	 * The discounts an import made before EXTRAFIELD_IMPORTED_DISCOUNTS existed created for the allowances
	 * of a draft: consumed by one of its lines, taken from no invoice, and created with it - the import
	 * creates them right before the invoice. A discount the user applied later is older or younger.
	 *
	 * @param	FactureFournisseur	$invoice	Draft, with its lines
	 * @return	int[]							Ids of the discounts
	 */
	protected function findAllowanceDiscountsOfAnOlderImport(FactureFournisseur $invoice)
	{
		global $db;

		$sql = "SELECT r.rowid, r.datec, f.datec as invoice_datec FROM " . MAIN_DB_PREFIX . "societe_remise_except as r";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn_det as l ON l.fk_remise_except = r.rowid";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn as f ON f.rowid = l.fk_facture_fourn";
		$sql .= " WHERE f.rowid = " . ((int) $invoice->id);
		$sql .= " AND r.fk_facture_source IS NULL AND r.fk_invoice_supplier_source IS NULL";

		$ids = array();
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
			return $ids;
		}
		while ($obj = $db->fetch_object($resql)) {
			if (abs((int) $db->jdate($obj->datec) - (int) $db->jdate($obj->invoice_datec)) <= 60) {
				$ids[] = (int) $obj->rowid;
			}
		}
		$db->free($resql);

		return $ids;
	}

	/**
	 * Write the header an import has just read onto the draft it rebuilds.
	 *
	 * FactureFournisseur::update() leaves out the currency, and the payment method on Dolibarr 20, so
	 * the two are written by the setters of the core.
	 *
	 * @param	FactureFournisseur	$invoice	Draft, carrying the header of the document
	 * @return	int								Id of the invoice, -1 on error with $invoice->error set
	 */
	protected function updateRebuiltSupplierInvoice(FactureFournisseur $invoice)
	{
		global $db, $user;

		if ($invoice->update($user) <= 0) {
			return -1;
		}
		if (!empty($invoice->mode_reglement_id) && $invoice->setPaymentMethods((int) $invoice->mode_reglement_id) < 0) {
			return -1;
		}

		$sql = "SELECT multicurrency_code FROM " . MAIN_DB_PREFIX . "facture_fourn WHERE rowid = " . ((int) $invoice->id);
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!empty($invoice->multicurrency_code) && (!$obj || (string) $obj->multicurrency_code !== (string) $invoice->multicurrency_code)) {
			if ($invoice->setMulticurrencyCode($invoice->multicurrency_code) < 0) {
				return -1;
			}
		}

		return (int) $invoice->id;
	}

	/**
	 * Delete the files a previous import attached to a supplier invoice, and only those.
	 *
	 * They are told apart by their entry in the ECM index: the origin the import gives them, or, below
	 * Dolibarr 21 where dol_move() drops that origin, their description.
	 *
	 * @param	FactureFournisseur	$invoice	Supplier invoice
	 * @return	void
	 */
	protected function deleteImportedFilesOfSupplierInvoice(FactureFournisseur $invoice)
	{
		global $conf, $db;

		// DOL_DOCUMENT_ROOT is the '..' of install/inc.php for PHPStan, which then cannot find the file.
		require_once DOL_DOCUMENT_ROOT . '/ecm/class/ecmfiles.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$dir = $conf->fournisseur->facture->dir_output . '/' . get_exdir($invoice->id, 2, 0, 0, $invoice, 'invoice_supplier') . dol_sanitizeFileName($invoice->ref);
		if (!is_dir($dir)) {
			return;
		}

		foreach (dol_dir_list($dir, 'files', 0, '', array('(\.meta|_preview.*\.png)$')) as $entry) {
			$ecmfile = new EcmFiles($db);
			$relativepath = preg_replace('/^' . preg_quote(DOL_DATA_ROOT . '/', '/') . '/', '', $dir . '/' . $entry['name']);
			if ($ecmfile->fetch(0, '', $relativepath) <= 0) {
				continue;
			}
			if ($ecmfile->gen_or_uploaded !== 'imported' && $ecmfile->description !== static::IMPORTED_FILE_DESCRIPTION) {
				continue;
			}
			if (!dol_delete_file($dir . '/' . $entry['name'], 0, 0, 0, $invoice)) {
				dol_syslog(__METHOD__ . ' failed to delete ' . $dir . '/' . $entry['name'], LOG_WARNING, 0, '_einvoicing');
			}
		}
	}

	/**
	 * Pull the embedded files out of a received document and store them as attached files.
	 *
	 * The file kept beside the supplier invoice stays the document the access point returned, byte for
	 * byte: what is archived has to be comparable to what arrived. The readability comes from the files
	 * extracted here, not from rewriting the document.
	 *
	 * EINVOICING_SPLIT_XML_WITH_EMBEDDED_PDF_IN_TWO_FILES (hidden) asks for the lighter shape instead:
	 * the binary leaves the attached XML, and the note left in its place names the file that now holds
	 * it. Only a CII document is ever scrubbed - a Factur-X one is stored as the PDF container it
	 * arrived in, which this module never rewrites.
	 *
	 * The copy in database is not concerned and not optional: Document::cleanXmlData() scrubs it
	 * whatever this option says, its 16 Mo cap not being negotiable.
	 *
	 * @param  FactureFournisseur	$supplierInvoice	The imported supplier invoice
	 * @param  string				$sourceXml			The CII XML the import was read from
	 * @param  string				$file				The received document, as the access point returned it
	 * @param  string				$tempFile			The working file holding $file, stored as an attachment right after
	 * @param  string[]				$return_messages	Messages of the import, completed here
	 * @return void
	 */
	protected function storeEmbeddedAttachments($supplierInvoice, $sourceXml, $file, $tempFile, array &$return_messages)
	{
		$attachments = static::extractEmbeddedAttachments((string) $sourceXml);
		$hashes = array();
		foreach ($attachments as $attachment) {
			$hashes[] = md5($attachment['content']);
		}
		foreach (static::extractContainerAttachments((string) $file) as $attachment) {
			if (!in_array(md5($attachment['content']), $hashes, true)) {
				$attachments[] = $attachment;
			}
		}
		if (empty($attachments)) {
			return;
		}

		$stored = $this->saveEmbeddedAttachmentsToSupplierInvoice($supplierInvoice, $attachments, $return_messages);
		if (empty($stored)) {
			return;
		}

		// The attached file is left as the access point returned it, embedded binaries included, unless
		// EINVOICING_SPLIT_XML_WITH_EMBEDDED_PDF_IN_TWO_FILES asks for the lighter XML. The files above
		// are stored either way, and the copy in database stays scrubbed whatever this option says.
		if (!getDolGlobalString('EINVOICING_SPLIT_XML_WITH_EMBEDDED_PDF_IN_TWO_FILES')) {
			return;
		}

		// Scrub the document only when the file stored is that XML itself
		if ((string) $sourceXml !== (string) $file || empty($tempFile) || !file_exists($tempFile)) {
			return;
		}

		$names = array();
		foreach ($attachments as $rank => $attachment) {
			if (isset($stored[$rank])) {
				$names[] = $stored[$rank] . '.' . $attachment['extension'];
			}
		}

		$note = '[Removed at import by ' . static::class . '::removeAttachmentFromXml(), kept as attached file: ' . implode(', ', $names) . ']';

		try {
			$scrubbed = static::removeAttachmentFromXml((string) $file, $note);
		} catch (Exception $e) {
			dol_syslog(__METHOD__ . " could not scrub the stored XML: " . $e->getMessage(), LOG_WARNING, 0, '_einvoicing');
			return;
		}

		if (file_put_contents($tempFile, $scrubbed) === false) {
			dol_syslog(__METHOD__ . " could not write the scrubbed XML to " . $tempFile, LOG_WARNING, 0, '_einvoicing');
		}
	}
}
