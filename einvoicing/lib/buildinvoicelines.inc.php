<?php
/* Copyright (C) 2025		SuperAdmin					<daoud.mouhamed@gmail.com>
 * Copyright (C) 2026		Jose Martinez				<jose.martinez@pichinov.com>
 * Copyright (C) 2026       Alexandre Spangaro          <alexandre@inovea-conseil.com>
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
 * \file    einvoicing/lib/buildinvoicelines.inc.php
 * \ingroup einvoicing
 * \brief   Code to generate the array of invoice and lines
 */

/**
 * @phan-file-suppress PhanAccessMethodPrivate
 */

/**
 * @var Conf 		$conf
 * @var DoliDB     	$db
 * @var Societe    	$mysoc
 * @var Translate 	$langs
 * @var User       	$user
 * @var Societe 	$buyerParty
 * @var Facture 	$object
 *
 * @var Translate 	$outputlangs
 * @var Facture    	$invoice
 * @var CIIProtocol|FacturXProtocol	$this
 */
'
@phan-var-force Translate 	$langs
@phan-var-force Translate 	$outputlangs
@phan-var-force Facture   	$invoice
@phan-var-force CIIProtocol|FacturXProtocol	$this
';

// Use customer language
if (!isset($outputlangs) || !($outputlangs instanceof Translate)) {
	$outputlangs = $langs;
}
$newlang = '';

// calcul_price_total(), used below to get the amounts of a line from the same place the invoice got
// them. The protocols reach this file from several entry points, not all of which load the library.
require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
// FactureLigne, used below to read the line a situation line continues. The class lives in
// facture.class.php up to Dolibarr 20 and in factureligne.class.php from 21 on, where
// facture.class.php requires it: this file is the one entry point that works on every version.
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

// Load EInvoicing class
$einvoicing = new EInvoicing($db);


$outputlang = (string) $langs->defaultlang;

if (!is_object($invoice->thirdparty)) {
	$invoice->fetch_thirdparty();
}

$this->sourceinvoice = $invoice;

// Reload object if not a new object (to get all fields)
$tmpfacture = new Facture($db);
$object = $tmpfacture->fetch($invoice->id) > 0 ? $tmpfacture : $invoice;

if (!is_object($object->thirdparty)) {
	$object->fetch_thirdparty();
}

// =====================================================================
// Data collection into $invoiceData and $linesData arrays
// =====================================================================

// Customer references and delivery dates
$customerOrderReferenceList = [];
$deliveryDateList = [];
$this->determineDeliveryDatesAndCustomerOrderNumbers($customerOrderReferenceList, $deliveryDateList, $object);

// Chorus
$chorus = false;
if (getDolGlobalInt('EINVOICING_USE_CHORUS')) {
	$chorus = true;
}
$promise_code = $object->array_options['options_d4d_promise_code'] ?? '';
if ($promise_code == '') {
	// Dolibarr "Réf. client" holds the customer's purchase order number -> BT-13 (see issue #302).
	// The property is ref_client on recent versions and ref_customer on some older ones; accept both.
	// @phan-suppress-next-line PhanDeprecatedProperty  ref_client is the deprecated twin of ref_customer, kept because an invoice built without a fetch may carry only that one.
	$promise_code = $object->ref_client ?? ($object->ref_customer ?? '');
}
if ($promise_code == '' && !empty($customerOrderReferenceList)) {
	$promise_code = $customerOrderReferenceList[0];
}

// Bank account
$account = new Account($db);
if ($object->fk_account > 0) {
	$account->fetch((int) $object->fk_account);
} elseif (getDolGlobalInt('FACTURE_RIB_NUMBER')) {
	$account->fetch(getDolGlobalInt('FACTURE_RIB_NUMBER'));
}

$account_proprio = '';
if ($account->id > 0) {
	// @phan-suppress-next-line PhanDeprecatedProperty  owner_name only exists from Dolibarr 24 on, the module supports 18: proprio is the one that answers on the whole range.
	$account_proprio = trim(!empty($account->proprio) ? $account->proprio : $account->owner_name);	// $account->proprio is for old version compatibility
}
if ($account_proprio == '') {
	dol_syslog('Bank account holder name is empty, please correct it, use socname instead but it could be inccorrect for XRechnung BT-85: Payment account name', LOG_WARNING);
	$account_proprio = $mysoc->name;
}

// Buyer intra VAT (calculated if missing)
if ($object->thirdparty->tva_assuj && empty($object->thirdparty->tva_intra)) {
	$object->thirdparty->tva_intra = $einvoicing->thirdpartyCalcVATIntra($object->thirdparty);
}

// Seller identifiers (mysoc)
$myidprof          = idprof($mysoc);
$mySchemeIdProf    = $this->getIEC6523Code($mysoc->country_code);
// BT-29, whose scheme EINVOICING_PARTY_IDENTIFIER_SCHEME decides. An empty scheme or an empty value
// means the term is not declared at all: it is optional, and BR-CO-26 is satisfied by BT-30 alone.
$myGlobalIdProf    = $this->getPartyIdentifierValue($mysoc);
$mySchemeGlobalIdProf = $this->getIEC6523Code($mysoc->country_code, 1);
$sellerGlobalIds   = ($mySchemeGlobalIdProf !== '' && $myGlobalIdProf !== '')
	? array(array('schemeID' => $mySchemeGlobalIdProf, 'value' => $myGlobalIdProf))
	: array();
// BT-29 again, without scheme: the identifier this customer gave us as its supplier (issue #1151).
$sellerIdByBuyer   = trim((string) $einvoicing->getExtraFieldValue($object->socid, 'societe', EInvoicing::EXTRAFIELD_SELLER_ID_BY_BUYER));
$myUri             = $einvoicing->getSellerCommunicationURI(0);
$mySchemeUri       = $this->getIEC6523Code($mysoc->country_code, 2);
// BT-28, the trading name of the seller: "a name by which the seller is known, other than the
// seller name". The company setup of the core has no such field, so there is nothing to declare
// here and the term is left out of the document (issue #847).
$sellerTradingName = trim((string) ($mysoc->name_alias ?? ''));

// Buyer party resolution.
// The external BILLING contact always fills the buyer contact group (BG-9). Whether it also *replaces*
// the buyer party stays opt-in behind EINVOICING_USE_BILLING_CONTACT_AS_BUYER (head office case):
//   - Case B: the contact belongs to a different thirdparty (distinct legal entity) -> rebuild the
//     whole buyer (name, address, SIREN/SIRET, VAT, routing) from that thirdparty.
//   - Case A: same thirdparty -> keep its SIREN/VAT/routing, only override name/address.
$buyerParty        = $object->thirdparty;	// Societe used for legal id / VAT / routing
$buyerName         = $object->thirdparty->name;
$buyerAddress      = $object->thirdparty->address;
$buyerZip          = $object->thirdparty->zip;
$buyerTown         = $object->thirdparty->town;
$buyerCountryCode  = $object->thirdparty->country_code;
$buyerContactName  = null;
$buyerContactEmail = null;
$buyerContactPhone = null;

$billingContactIds = $object->getIdContact('external', 'BILLING');
if (!empty($billingContactIds) && $object->fetch_contact($billingContactIds[0]) > 0 && is_object($object->contact)) {
	$billingContact = $object->contact;

	// Buyer contact person fields (BG-9): name (BT-56), phone (BT-57) and email (BT-58)
	$tmpcontactname    = trim($billingContact->getFullName($outputlangs));
	$buyerContactName  = ($tmpcontactname !== '') ? $tmpcontactname : null;
	$buyerContactEmail = !empty($billingContact->email) ? $billingContact->email : null;
	$buyerContactPhone = !empty($billingContact->phone_pro) ? $billingContact->phone_pro : (!empty($billingContact->phone_mobile) ? $billingContact->phone_mobile : null);

	if (getDolGlobalInt('EINVOICING_USE_BILLING_CONTACT_AS_BUYER')) {
		$contactSocId = !empty($billingContact->fk_soc) ? $billingContact->fk_soc : $billingContact->socid;

		// Case B: billing contact attached to a different thirdparty (distinct legal entity)
		if (!empty($contactSocId) && $contactSocId != $object->socid) {
			require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
			$recipientSoc = new Societe($db);
			if ($recipientSoc->fetch($contactSocId) > 0 && idprof($recipientSoc) !== '') {
				// Compute intra VAT if missing, same as for the invoice thirdparty
				if ($recipientSoc->tva_assuj && empty($recipientSoc->tva_intra)) {
					$recipientSoc->tva_intra = $einvoicing->thirdpartyCalcVATIntra($recipientSoc);
				}
				$buyerParty       = $recipientSoc;
				$buyerName        = $recipientSoc->name;
				$buyerAddress     = $recipientSoc->address;
				$buyerZip         = $recipientSoc->zip;
				$buyerTown        = $recipientSoc->town;
				$buyerCountryCode = $recipientSoc->country_code;
				dol_syslog('einvoicing: buyer overridden by billing contact thirdparty id=' . $contactSocId . ' (distinct legal entity)', LOG_NOTICE);
			} else {
				dol_syslog('einvoicing: billing contact thirdparty id=' . $contactSocId . ' has no usable professional id, keeping invoice thirdparty as buyer', LOG_NOTICE);
				$contactSocId = 0;	// fall back to case A handling
			}
		}
	}
} elseif (getDolGlobalInt('EINVOICING_USE_BILLING_CONTACT_AS_BUYER')) {
	dol_syslog('einvoicing: EINVOICING_USE_BILLING_CONTACT_AS_BUYER is on but no usable BILLING contact found, using invoice thirdparty as buyer', LOG_NOTICE);
}
// Buyer identifiers (resolved buyer party: invoice thirdparty or billing-contact recipient)
if (!($buyerParty instanceof Societe)) {
	throw new \RuntimeException('einvoicing: invoice thirdparty is not a valid Societe (invoice id=' . $object->id . ')');
}
$sellerTaxRegistrations = einvoicingSellerTaxRegistrations($mysoc, (string) $buyerCountryCode);
// BT-45, the trading name of the buyer: Dolibarr keeps it on the third party as name_alias,
// labelled "Alias name (commercial, trademark, ...)". A term that only repeats the name of the
// party says nothing, and the norm asks for it only when it differs (issue #847).
$buyerTradingName  = trim((string) $buyerParty->name_alias);
if ($buyerTradingName === trim((string) $buyerName)) {
	$buyerTradingName = '';
}
$idprof            = idprof($buyerParty) ?? '';
$schemeIdProf      = $this->getIEC6523Code($buyerParty->country_code);
$globalIdProf      = $this->getPartyIdentifierValue($buyerParty) ?? '';	// BT-46, see BT-29 above
$schemeGlobalIdProf = $this->getIEC6523Code($buyerParty->country_code, 1);
$buyerGlobalIds    = ($schemeGlobalIdProf !== '' && $globalIdProf !== '')
	? array(array('schemeID' => $schemeGlobalIdProf, 'value' => $globalIdProf))
	: array();
$uri               = $einvoicing->getBuyerCommunicationURI($buyerParty, $object);
$reg = array();
if (preg_match('/(\d+):(.+)/', $uri, $reg)) {
	$uri		= (string) $reg[2];
	$schemeUri  = (string) $reg[1];
} else {
	$schemeUri  = $schemeUri  = $this->getIEC6523Code($buyerParty->country_code, 2);
}
// In case of sample tests, we may have this const defined to overwrite buyer Einvoice address ID.
// In common case, this should not be used
if (defined('EINVOICING_FORCE_BUYER_EID')) {
	$uri               = (string) constant('EINVOICING_FORCE_BUYER_EID');
	$schemeUri         = "0225";
}

// Seller contact
$usercontacts = $object->getIdContact('internal', 'SALESREPFOLL');
$object->user = null;
if (!empty($usercontacts) && $object->fetch_user($usercontacts[0]) > 0) {
	$salerepresentative_name          = $object->user->getFullName($outputlangs);
	$salerepresentative_office_phone  = $object->user->office_phone;
	$salerepresentative_office_fax    = $object->user->office_fax;
	$salerepresentative_email         = $object->user->email;
} else {
	// No sales representative assigned to the invoice: the seller contact (BG-6) must describe the
	// seller, so fall back to the emitting company ($mysoc), not the logged-in user. See issue #252.
	$salerepresentative_name          = $mysoc->name;
	$salerepresentative_office_phone  = $mysoc->phone;
	$salerepresentative_office_fax    = $mysoc->fax;
	$salerepresentative_email         = $mysoc->email;
}
if (empty($salerepresentative_office_phone)) {
	$salerepresentative_office_phone = $mysoc->phone;
}
if (empty($salerepresentative_office_fax)) {
	$salerepresentative_office_fax = $mysoc->fax;
}
if (empty($salerepresentative_email)) {
	$salerepresentative_email = $mysoc->email;
}


$outputlangs = $langs;
// Output language (client lang)
if (isset($object->thirdparty->default_lang)) {
	$newlang = $object->thirdparty->default_lang;
}
// @phan-suppress-next-line PhanUndeclaredProperty
if (isset($object->default_lang)) {
	// @phan-suppress-next-line PhanUndeclaredProperty
	$newlang = $object->default_lang;
}
if (GETPOST('lang_id', 'alphanohtml') != "") {
	$newlang = GETPOST('lang_id', 'alphanohtml');
}
if (!empty($newlang)) {
	$outputlangs = new Translate("", $conf);
	$outputlangs->setDefaultLang($newlang);
}
$outputlangs->load("einvoicing@einvoicing");

// Buyer routing code: the Chorus Pro "code service exécutant", read by BR-FR-CPRO-11 and BR-FR-CPRO-13
// of XP Z12-012 as a private identifier of the buyer (BT-46 under scheme 0224). Without it a B2G
// invoice to a buyer whose directory record demands a service code is rejected (issue #678).
// It is a SECOND ram:GlobalID on the buyer party, and the Factur-X EN16931 Schematron caps that element
// at one occurrence (FX-SCH-A-000164): below EXTENDED the code is not sent and the user is told why.
$buildProfile = $this->getBuildXmlProfile($object);
$buyerRoutingCode = trim((string) ($object->array_options['options_d4d_service_code'] ?? ''));
if ($buyerRoutingCode !== '' && $buyerParty->country_code != 'FR') {
	// Scheme 0224 is the French routing code: it means nothing for a buyer of another country.
	$buyerRoutingCode = '';
}
if ($buyerRoutingCode !== '' && !preg_match('/^[A-Za-z0-9+\-_.]{1,100}$/', $buyerRoutingCode)) {
	// BR-FR-24 and BR-FR-26 are both "fatal" on that identifier: alphanumerics plus "+-_." only, and
	// 100 characters at most. The service code is free text typed by a user, so a value that would
	// make the whole document invalid is left out and reported, never emitted.
	$this->warnings[] = $outputlangs->trans('EInvoiceRoutingCodeRejected', $buyerRoutingCode);
	dol_syslog('einvoicing: Chorus service code "' . $buyerRoutingCode . '" breaks BR-FR-24 / BR-FR-26, BT-46 scheme 0224 not emitted', LOG_WARNING);
	$buyerRoutingCode = '';
}
if ($buyerRoutingCode !== '' && !$this->isExtendedProfile($buildProfile)) {
	$this->warnings[] = $outputlangs->trans('EInvoiceRoutingCodeNeedsExtendedProfile', $buyerRoutingCode, $buildProfile);
	dol_syslog('einvoicing: Chorus service code "' . $buyerRoutingCode . '" not emitted as BT-46 scheme 0224, profile ' . $buildProfile . ' allows a single buyer GlobalID', LOG_WARNING);
	$buyerRoutingCode = '';
}

// SIRET of the buyer (BT-46 under scheme 0009), which BR-FR-CPRO-10 makes mandatory on a B2G invoice:
// Chorus Pro routes on the establishment, where BT-47 carries the legal entity (SIREN). It is declared on
// top of the identifier the setup already produces, the way the reference document of Annexe B does
// (0088, 0009 and 0224 side by side), so it needs the same EXTENDED profile as the routing code.
// The warnings below are raised only on an invoice that looks B2G - one carrying at least one of the
// Chorus fields - because Chorus Pro support is a setting of the whole company: a seller that invoices
// both the public sector and private customers would otherwise be told about a missing SIRET on every
// private invoice, where no rule asks for one.
$looksLikeB2GInvoice = $chorus && $this->looksLikeB2GInvoice($object);

$buyerChorusSiret = '';
if ($chorus && $buyerParty->country_code == 'FR') {
	// No ?? here: Dolibarr 18 declares idprof2 a plain string and PHPStan reports the coalesce on
	// that core. The cast is what covers the ?string of the newer ones.
	$buyerChorusSiret = removeAllSpaces((string) $buyerParty->idprof2);
	if ($buyerChorusSiret === '') {
		if ($looksLikeB2GInvoice) {
			$this->warnings[] = $outputlangs->trans('EInvoiceChorusBuyerSiretMissing', $buyerParty->name);
		}
	} elseif (!preg_match('/^\d{14}$/', $buyerChorusSiret)) {
		// A SIRET is 14 digits. Anything else is a typing mistake, and Chorus Pro refuses the invoice on
		// the identifier rather than on the field the operator would go and look at.
		$this->warnings[] = $outputlangs->trans('EInvoiceChorusBuyerSiretMalformed', $buyerParty->idprof2);
		$buyerChorusSiret = '';
	} elseif ($schemeGlobalIdProf === EInvoicing::SCHEME_FR_SIRET && $globalIdProf === $buyerChorusSiret) {
		// EINVOICING_PARTY_IDENTIFIER_SCHEME is already set to 0009: the identifier is there, and emitting
		// it twice would break FX-SCH-A-000164 on the very profile that allows several of them.
		$buyerChorusSiret = '';
	}
	// No profile guard is needed here, unlike the routing code below: this value is only ever emitted
	// under isExtendedProfile($profile) (see buildXML()), and getBuildXmlProfile() already raises the
	// profile to EXTENDED-CTC-FR whenever this invoice looks B2G (see needsExtendedFrProfile()) - the
	// same test $looksLikeB2GInvoice above uses - so an identifier worth emitting always has room.
	// The routing code keeps its guard because its extrafield keeps the value that was typed when the
	// option was on, and the invoice may then be generated with the option off.
}

// SIRET of the seller (BT-29 under scheme 0009), which BR-FR-CPRO-03 and BR-FR-CPRO-09 require on a B2G
// invoice whose seller is identified by a SIREN. Same shape as the buyer SIRET above: declared on top of
// the setup identifier, only on an invoice that looks B2G, and emitted under the EXTENDED profile only.
$sellerChorusSiret = '';
if ($looksLikeB2GInvoice && $mysoc->country_code == 'FR') {
	$sellerChorusSiret = removeAllSpaces((string) $mysoc->idprof2);
	if ($sellerChorusSiret === '') {
		$this->warnings[] = $outputlangs->trans('EInvoiceChorusSellerSiretMissing');
	} elseif (!preg_match('/^\d{14}$/', $sellerChorusSiret)) {
		$this->warnings[] = $outputlangs->trans('EInvoiceChorusSellerSiretMalformed', $mysoc->idprof2);
		$sellerChorusSiret = '';
	} elseif ($mySchemeGlobalIdProf === EInvoicing::SCHEME_FR_SIRET && $myGlobalIdProf === $sellerChorusSiret) {
		$sellerChorusSiret = '';	// Already the setup identifier: a second copy would say nothing more
	}
}

// Contract type (EXT-FR-FE-01) of a B2G invoice: the Chorus extrafield the contract reference comes from
// is the market number, which BR-FR-CPRO-01 qualifies with "GC". An ordinary contract would be "CT", and
// those are the only two values that rule accepts; the module has no field of its own for that case yet.
$contractReferenceTypeCode = '';
if ($chorus && !empty($object->array_options['options_d4d_contract_number'])) {
	$contractReferenceTypeCode = 'GC';
}

// BR-FR-CPRO-15 caps the commitment number (BT-13) at 50 characters. It is worth checking because that
// term does not come from the Chorus extrafield alone: an empty one falls back on the customer reference
// of the invoice, which Dolibarr stores on 255. Reported rather than truncated - a reference cut in half
// no longer designates the commitment it names, and only the operator knows which end matters.
// Its sibling BR-FR-CPRO-14, on the contract reference (BT-12), needs no check here: that one is read from
// the "Market number" extrafield only, whose own column stops at 50 characters.
if ($chorus && dol_strlen((string) $promise_code) > 50) {
	$this->warnings[] = $outputlangs->trans('EInvoiceChorusReferenceTooLong', 'BT-13', dol_strlen((string) $promise_code), $promise_code);
}

// Buyer reference (BT-10): a reference owned by the buyer, used to route the invoice inside its own
// organisation. The Chorus Pro service code keeps feeding it when the dedicated property is empty:
// Annexe A of XP Z12-012 documents BT-10 as the "Service Executant" of the public sector, so that
// mapping is a documented usage of the term (issue #678). In between, the default of the customer (issue #1210).
$buyerReference = $einvoicing->getExtraFieldValue($object->id, $object->element, EInvoicing::EXTRAFIELD_BUYER_REFERENCE);
if (trim((string) $buyerReference) === '') {
	$buyerReference = $einvoicing->getExtraFieldValue($object->socid, 'societe', EInvoicing::EXTRAFIELD_BUYER_REFERENCE);
}
if (trim((string) $buyerReference) === '') {
	$buyerReference = $object->array_options['options_d4d_service_code'] ?? null;
}


// Project
if (! ($object->project instanceof Project)) {
	if (method_exists($object, 'fetchProject')) {
		$object->fetchProject();
	} else {
		// @phan-suppress-next-line PhanDeprecatedFunction  fetchProject() only exists from Dolibarr 24 on, and the branch above is what uses it when it does.
		$object->fetch_project();
	}
}

$invoiceRefDocs = [];

// Source invoice (credit note, replacement invoice)
// A replacement invoice (BT-3 = 384) references the invoice it corrects in the same BG-3 slot as a
// credit note does, and BR-FR-CO-04 makes that reference mandatory for it, with a "fatal" flag: one
// sent without it is refused by the access point, and a receiver has nothing to attach it to.
// The type written with it (EXT-FR-FE-02) is the one of the referenced invoice, not of this document.
if (in_array($object->type, array($object::TYPE_CREDIT_NOTE, $object::TYPE_REPLACEMENT)) && !empty($object->fk_facture_source)) {
	$sourceFact = new Facture($this->db);
	if ($sourceFact->fetch($object->fk_facture_source) > 0) {
		$sourceFactDate = new DateTime(dol_print_date($sourceFact->date, 'dayrfc', 'tzserver'));
		$invoiceRefDocs[] = [
			'ref' => $sourceFact->ref,
			'date' => $sourceFactDate,
			'type' => einvoicingDocumentTypeCode($sourceFact, $this->db) ?? '380'
		];
		dol_syslog(get_class($this) . '::generateXML Set source invoice reference ' . $sourceFact->ref . ' for ' . $object->ref);
	} else {
		if ($object->id == 0) { // Specimen case.
			$specimenRefDoc = $object->fk_facture_source ?? 'FA0000-SPECIMEN';
			$sourceFactDate = new DateTime(dol_print_date(dol_now() - 100, 'dayrfc', 'tzserver'));
			$invoiceRefDocs[] = [
				'ref' => $specimenRefDoc,
				'date' => $sourceFactDate,
				'type' => '380'		// The specimen corrects a commercial invoice
			];
			dol_syslog(get_class($this) . '::generateXML Set source invoice reference ' . $specimenRefDoc . ' for specimen ' . $object->ref);
		} else {
			dol_syslog(get_class($this) . '::generateXML Cannot fetch source invoice id=' . $object->fk_facture_source . ' for ' . $object->ref, LOG_WARNING);
		}
	}
}

// Situation invoice: BT-25/BT-26 — reference to the immediately preceding situation invoice.
// XP Z12-012 requires each situation invoice (counter > 1) to carry the reference of the previous
// one in the same cycle so the receiver can reconstruct the chain and verify the cumulated amounts.
// The first situation (counter = 1) has no predecessor and no BG-3 block.
if ($object->type == $object::TYPE_SITUATION && !empty($object->situation_counter) && $object->situation_counter > 1 && !empty($object->situation_cycle_ref)) {
	$object->fetchPreviousNextSituationInvoice();
	if (!empty($object->tab_previous_situation_invoice)) {
		// tab_previous_situation_invoice is ordered ASC by situation_counter: last element is the immediate predecessor
		$prevSituation = end($object->tab_previous_situation_invoice);
		reset($object->tab_previous_situation_invoice);
		if ($prevSituation && !empty($prevSituation->ref)) {
			$prevSituationDate = new DateTime(dol_print_date($prevSituation->date, 'dayrfc', 'tzserver'));
			$invoiceRefDocs[] = [
				'ref'  => $prevSituation->ref,
				'date' => $prevSituationDate,
				'type' => '380'		// Situation invoices are transmitted as standard invoices (380)
			];
			dol_syslog(get_class($this) . '::generateXML Set preceding situation invoice reference ' . $prevSituation->ref . ' for situation invoice ' . $object->ref);
		}
	}
}

// Collect lines into $linesData array
$linesData         	= [];
$taxBreakdown		= [];
$lines_total_ht 	= $lines_total_tva = $lines_total_ttc = 0;
$grand_total_ht    	= $grand_total_tva = $grand_total_ttc = 0;
$prepaidAmount     	= 0;
$depositlines      	= [];
$lineRowIds        	= [];	// Document line number => llx_facturedet.rowid, for the messages
$lineDiscountIds   	= [];	// Document line number => llx_facturedet.fk_remise_except, 0 when the line is not a discount
$globalDiscounts	= [];
$billing_period    	= [];
$numligne          	= 1;
$hasServiceLine		= false;	// With the VAT mode below, drives the VAT point date code (BT-8)
$hasProductLine		= false;
$buyerOrderLineIds	= $einvoicing->getBuyerOrderLineIds($object);	// llx_facturedet.rowid => buyer's order line (BT-132)
// @phan-suppress-current-line PhanTypeArraySuspiciousNullable
foreach ($object->lines as $line) {
	$isDepositLine = 0;

	// Skip title / subtotal / page-break lines. These are product_type 9 pseudo-lines that carry no VAT, so
	// they must not reach getCategoryRate() (would trigger a VATEX exemption error on rate 0 / no code).
	// Detection is centralized in _isLineFromExternalModule(), which covers both the legacy modSubtotal
	// module and the native core subtotal feature.
	$isSubTotalLine = $this->_isLineFromExternalModule($line, 'modSubtotal');
	if ($isSubTotalLine) {
		continue;
	}

	if ($line->product_type == 1) {		// Product::TYPE_SERVICE
		$hasServiceLine = true;
	} else {
		$hasProductLine = true;
	}

	// For credit notes EN16931 requires positive amounts
	if ($object->type == $object::TYPE_CREDIT_NOTE) {
		$line->subprice     = abs($line->subprice);
		if (isset($line->subprice_ttc)) {	// See the note on BT-148 below: usually not set at all
			$line->subprice_ttc = abs($line->subprice_ttc);
		}
		$line->total_ht     = abs($line->total_ht);
		$line->total_ttc    = abs($line->total_ttc);
		$line->total_tva    = abs($line->total_tva);
		$line->qty          = abs($line->qty);
	}

	// A line carrying recoverable non-collected VAT (TVA NPR) is issued exempt: getCategoryRate() reads
	// info_bits and answers category E with the reason of article 295 of the CGI, and the rate the line
	// states must go with it, since EN 16931 requires 0 there (BR-E-05) and no VAT amount (BR-E-09).
	// Dolibarr already makes the total including tax of such a line equal to its net amount, so this is
	// what makes the document claim the amount the invoice claims (issue #508).
	if (!empty($line->info_bits) && ((int) $line->info_bits & 1)) {
		$line->tva_tx = 0;
		$line->vat_src_code = '';
		$line->total_tva = 0;
		$line->total_ttc = $line->total_ht;
	}

	// VAT category and exemption reason of the line
	$tmparray = $this->getCategoryRate($line, $mysoc, $object);

	$categoryVAT = $tmparray['categoryVAT'];
	$exemptionReason = $tmparray['ExemptionReason'];
	$exemptionReasonCode = $tmparray['ExemptionReasonCode'];

	// EN16931 / Factur-X: a VAT breakdown group (BG-23) is identified by VAT category code (BT-118),
	// VAT rate (BT-119) and the exemption reason (BT-120/BT-121) only - NOT by the Dolibarr vat_src_code.
	// Keying the breakdown by vat_src_code split otherwise identical "S"/rate lines into two
	// ApplicableTradeTax groups (e.g. products carrying code TVAFR20 vs services without code), which
	// the PDP rejects (BR-FXEXT-S08b / BR-S-08: duplicate breakdown, taxable base does not reconcile).
	$vatBreakdownKey = einvoicingVatBreakdownKey($categoryVAT, $line->tva_tx, $exemptionReasonCode, $exemptionReason);

	// if ($line->subprice < 0 || $line->subprice_ttc < 0) {
	// 	throw new Exception("NEGATIVE_UNIT_PRICE_NOT_ALLOWED: Unit price in lines can't be negative. Try to edit the line with ID " . $line->id);
	// }

	// Deposit line - When the final invoice has a line from a deposit invoice, we must store the deposit invoice line + reference
	// This is the first method described into XP_Z12-014 using the line into field BT-153 / BT-154
	// The second method need to use the field BT-113. We don't use it as we use the first method.
	$depositFactRef  = null;
	$depositFactDate = null;
	$lineDiscount    = null;	// Discount the line was built from, when it is a discount line
	if ($line->desc == '(DEPOSIT)' && !empty($line->fk_remise_except)) {
		$isDepositLine   = 1;
		$depositFactRef  = "";
		$depositFactDate = new DateTime();

		$discount    = new DiscountAbsolute($this->db);
		$resdiscount = $discount->fetch($line->fk_remise_except);
		dol_syslog("Fetch discount " . $line->fk_remise_except . ", res=" . $resdiscount, LOG_DEBUG);

		if ($resdiscount > 0) {
			$lineDiscount = $discount;
			$origFact    = new Facture($this->db);
			$resOrigFact = $origFact->fetch($discount->fk_facture_source);
			dol_syslog("Fetch origFact " . $discount->fk_facture_source . ", res=" . $resOrigFact, LOG_DEBUG);
			if ($resOrigFact > 0) {
				$depositFactRef  = $origFact->ref;
				$depositFactDate = new DateTime(dol_print_date($origFact->date, 'dayrfc', 'tzserver'));
			}
		}
		$line->qty      = -$line->qty;				// For a deposit, ->qty should be -1.
		$line->subprice = abs($line->subprice);

		$depositlines[] = [
			'lineId'      => $numligne,
			'invoiceRef'  => $depositFactRef,		// BT-153
			'invoiceDate' => $depositFactDate,
		];

		// Ref of parent deposit invoice
		$invoiceRefDocs[] = [
			'ref' => $depositFactRef,				// BT-25 EXT-FR-FE-BG-06
			'date' => $depositFactDate,				// BT-26 EXT-FR-FE-BG-06
			'type' => '386' 						// 386 = Deposit invoice EXT-FR-FE-137 EXT-FR-FE-02
		];
	}

	// Discount line (Amount) - When fk_remise_except > 0 this is a global discount.
	if ($line->desc != '(DEPOSIT)' && $line->fk_remise_except > 0) {
		$isDiscountLine = 1;

		$discount    = new DiscountAbsolute($this->db);
		$resdiscount = $discount->fetch($line->fk_remise_except);
		dol_syslog("Fetch discount " . $line->fk_remise_except . ", res=" . $resdiscount, LOG_DEBUG);

		$lineDiscount = ($resdiscount > 0 ? $discount : null);

		// BT-97. The description of a discount built from another piece is a sentinel, not a text to
		// show: resolved here, the customer reads which credit note or which excess payment is deducted
		// instead of '(CREDIT_NOTE)'. A discount entered by hand keeps the reason that was typed.
		$discountReason = einvoicingDiscountLabel($lineDiscount, $discount->description ?? '', $outputlangs, einvoicingDiscountRelatedInvoiceRef($lineDiscount, $this->db));

		$globalDiscounts[] = array(
			'value' => (float) $discount->total_ht,
			'reason' => $discountReason ?: ($discount->description ?? 'REMISE'),
			'taxRate' => (float) $discount->tva_tx,
			'categoryVAT' => $categoryVAT,
		);

		// Add (or update) VAT rate to $taxBreakdown
		if (!isset($taxBreakdown[$vatBreakdownKey])) {
			$taxBreakdown[$vatBreakdownKey] = ['tva_tx' => '', 'vat_src_code' => '', 'categoryVAT' => '', 'ExemptionReasonCode' => '', 'ExemptionReason' => '', 'totalHT' => 0, 'totalTVA' => 0];
		}
		$taxBreakdown[$vatBreakdownKey]['tva_tx'] = $line->tva_tx;
		$taxBreakdown[$vatBreakdownKey]['vat_src_code'] = $line->vat_src_code;
		$taxBreakdown[$vatBreakdownKey]['categoryVAT'] = $categoryVAT;
		$taxBreakdown[$vatBreakdownKey]['ExemptionReasonCode'] = $exemptionReasonCode;
		$taxBreakdown[$vatBreakdownKey]['ExemptionReason'] = $exemptionReason;

		$taxBreakdown[$vatBreakdownKey]['totalHT']  -= $discount->total_ht;
		$taxBreakdown[$vatBreakdownKey]['totalTVA'] -= $discount->total_tva;


		$grand_total_ht  -= $discount->total_ht;
		$grand_total_ttc -= $discount->total_ttc;
		$grand_total_tva -= $discount->total_tva;

		continue;	// We don't want to add this line into linesData as it is not a real line but a global discount. It will be added into the headerAllowancesCharges section.
	}

	// Discount line (Percent) - When remise_percent > 0.
	$LineDiscountPercent = (float) ($line->remise_percent ?? 0);

	// Product labels (multilangs)
	$libelle = $description = "";
	if ($newlang != "") {
		if (!isset($line->multilangs)) {
			$tmpproduct = new Product($db);
			$resproduct = $tmpproduct->fetch($line->fk_product);
			if ($resproduct > 0) {
				$getm = $tmpproduct->getMultiLangs();
				if ($getm < 0) {
					dol_syslog("EInvoicing error fetching multilang for product error is " . $tmpproduct->error, LOG_DEBUG);
				}
				$line->multilangs = $tmpproduct->multilangs;
			} else {
				dol_syslog("EInvoicing error fetching product", LOG_DEBUG);
			}
		}
		if (isset($line->multilangs)) {
			$libelle     = $line->multilangs[$newlang]["label"];  // @phan-suppress-current-line PhanTypeArraySuspiciousNullable
			$description = $line->multilangs[$newlang]["description"];  // @phan-suppress-current-line PhanTypeArraySuspiciousNullable
		}
	}
	// A seller who hides the product label on the PDF (the core reads this constant for every line,
	// whatever its name says) keeps it out of the e-invoice too: BT-153 is then named from the
	// description, as for a line with no product. The label stays the last resort, BT-153 being mandatory.
	$hideProductLabel = getDolGlobalString('PDF_HIDE_PRODUCT_LABEL_IN_SUPPLIER_LINES') !== '';
	$productLabel = (empty($libelle) ? ($line->product_label ? $line->product_label : "") : $libelle);
	$libelle = $hideProductLabel ? "" : $productLabel;
	if (empty($description)) {
		$description = $line->desc ? dol_string_nohtmltag($line->desc, 0) : "";
	}
	if (empty($libelle) && !empty($description)) {
		// The first line, line feeds kept (0): the default of dol_string_nohtmltag() turns them into
		// spaces, and BT-153 was the whole description cut at 49 characters. Not dolGetFirstLineOfText(),
		// which appends "..." to an item name whose rest BT-154 carries anyway.
		$libelle = dol_trunc(trim(preg_split('/\R/', dol_string_nohtmltag($description, 0))[0]), 49, 'right', 'UTF-8', 1);
		if ($libelle == $description) {
			$description = "";
		}
	}
	if (empty($libelle)) {
		$libelle = $productLabel;
	}

	// A discount line still standing here is a deposit deducted, and its description is the sentinel the
	// core stores, not a text meant to be read: the customer would read '(DEPOSIT)' in BT-153. Resolved
	// through einvoicingDiscountLabelOfLine(), which also asks the line for its discount - a line of work
	// an operator named '(DEPOSIT)', pointing at none, keeps the name it was given.
	$discountLabel = einvoicingDiscountLabelOfLine($line, $lineDiscount, $outputlangs, einvoicingDiscountRelatedInvoiceRef($lineDiscount, $this->db));
	if ($discountLabel !== '') {
		$libelle     = $discountLabel;
		$description = "";
	}

	// Billing period of the line
	$linePeriodStart = null;
	$linePeriodEnd   = null;
	if (!empty($line->date_start)) {
		$billing_period["start"][$numligne] = $line->date_start;
		$linePeriodStart = $this->_tsToDateTime($line->date_start);
	}
	if (!empty($line->date_end)) {
		$billing_period["end"][$numligne] = $line->date_end;
		$linePeriodEnd = $this->_tsToDateTime($line->date_end);
	}


	// Set amounts for the line

	$line_unit_price = $line->subprice;
	//$line_unit_price = price2num($line_unit_price, 4);			// Note, 4 digits seems common accuracy for unit price with einvoice, but default dolibarr setup is 'MU' so 5.

	// BT-148 gross unit price. subprice_ttc is not a declared property of FactureLigne in any
	// Dolibarr version: compta/facture/card.php sets it dynamically on the line being edited, and
	// nothing else does, so on a line read back from the database or built in memory it is simply
	// absent. Reading it unguarded raised "Undefined property", which PHPUnit turns into an error.
	// Absent means the gross unit price is unknown, which the test at the bottom already handles.
	$line_unit_price_ttc = $line->subprice_ttc ?? 0;
	//$line_unit_price_ttc = price2num($line_unit_price_ttc, 4);	// Note, 4 digits seems common accuracy for unit price with einvoice, but default dolibarr setup is 'MU' so 5.

	$line_unit_price_with_discount = $line_unit_price;
	if ($line->remise_percent) {
		$line_unit_price_with_discount = $line_unit_price * (1 - $line->remise_percent / 100);
	}
	// Progress of the line, which only a situation invoice carries: calcul_price_total() applies it
	// after the discount, exactly like the amounts of the invoice were computed.
	// The test is on the presence of the progress, not on its truthiness: a line left at 0 % has a
	// progress of zero, which used to be read as "no progress at all" and to fall back to 100 %, so
	// the document carried the whole amount of a line the invoice did not invoice yet (issue #666).
	$line_progress = 100;
	if ($object->type == $object::TYPE_SITUATION && isset($line->situation_percent) && (string) $line->situation_percent !== '') {
		$line_progress = (float) $line->situation_percent;
	}

	if ($line_progress != 100) {
		$line_unit_price_with_discount = $line_unit_price_with_discount * $line_progress / 100;
	}
	$line_unit_price_with_discount = price2num($line_unit_price_with_discount, getDolGlobalString('MAIN_APPLY_DISCOUNT_ON_UNIT_PRICE_THEN_ROUND_BEFORE_MULTIPLICATION_BY_QTY', 'MU'));

	// Ask the amounts to the very function that computed the invoice (calcul_price_total(), the one
	// update_price() calls) rather than computing them again: a second implementation silently misses
	// the accuracies and options of the instance by a few cents (issue #505). Round to the two decimals
	// EN 16931 allows on an amount.
	$localtaxes_array = array($line->localtax1_type, $line->localtax1_tx, $line->localtax2_type, $line->localtax2_tx);
	$tmpcal = calcul_price_total($line->qty, $line->subprice, $line->remise_percent, $line->tva_tx, $line->localtax1_tx, $line->localtax2_tx, 0, 'HT', $line->info_bits, $line->product_type, $mysoc, $localtaxes_array, $line_progress);

	$line_total_ht = price2num((float) $tmpcal[0], 2);
	$line_total_tva = price2num((float) $tmpcal[1], 2);
	$line_total_ttc = price2num((float) $line_total_ht + (float) $line_total_tva, 2);

	// Uncomment for test using the most accurate possible calculation (but not following the e-invoice rule to round to 2 digit at each step of calculation)
	if (getDolGlobalInt('EINVOICING_USE_DOLIBARR_ALREADY_CALCULATED_AMOUNTS')) {
		$line_unit_price = $line->subprice;								// Note, 4 digits seems common accuracy for unit price with einvoice but default dolibarr setup is 5.
		$line_unit_price_with_discount = price2num($line->subprice * (1 - $line->remise_percent / 100) * ($line_progress / 100), 'MU');
		$line_total_ht = $line->total_ht;
		$line_total_tva = $line->total_tva;
		$line_total_ttc = $line->total_ttc;
	}

	// Add (or update) VAT rate to $taxBreakdown
	if (!isset($taxBreakdown[$vatBreakdownKey])) {
		$taxBreakdown[$vatBreakdownKey] = ['tva_tx' => '', 'vat_src_code' => '', 'categoryVAT' => '', 'ExemptionReasonCode' => '', 'ExemptionReason' => '', 'totalHT' => 0, 'totalTVA' => 0];
	}
	$taxBreakdown[$vatBreakdownKey]['tva_tx'] = $line->tva_tx;
	$taxBreakdown[$vatBreakdownKey]['vat_src_code'] = $line->vat_src_code;
	$taxBreakdown[$vatBreakdownKey]['categoryVAT'] = $categoryVAT;
	$taxBreakdown[$vatBreakdownKey]['ExemptionReasonCode'] = $exemptionReasonCode;
	$taxBreakdown[$vatBreakdownKey]['ExemptionReason'] = $exemptionReason;

	$taxBreakdown[$vatBreakdownKey]['totalHT']  += $line_total_ht;
	$taxBreakdown[$vatBreakdownKey]['totalTVA'] += $line_total_tva;

	$lines_total_ht  += $line_total_ht;
	$lines_total_ttc += $line_total_ttc;
	$lines_total_tva += $line_total_tva;

	$grand_total_ht  += $line_total_ht;
	$grand_total_ttc += $line_total_ttc;
	$grand_total_tva += $line_total_tva;



	// The rowid of the line, kept beside its document line number: the number places the line in the
	// document, the rowid is what a correction is addressed to, and a message that names only the first
	// leaves its reader to count the lines to find it.
	$lineRowIds[$numligne] = (int) $line->id;
	$lineDiscountIds[$numligne] = (int) ($line->fk_remise_except ?? 0);

	// Filling $linesData (based on $lineTemplate)
	$linesData[$numligne] = [
		'lineid'                    => $numligne,
		'linestatuscode'            => 'NA',
		'linestatusreasoncode'      => 'NA',
		'lineNote'                  => null,
		'buyerorderlineid'          => $buyerOrderLineIds[(int) $line->id] ?? '',	// BT-132 (issue #1192)

		'prodname'                  => $libelle,			// BT-153
		'proddesc'                  => $description,		// BT-154
		'prodsellerid'              => $line->product_ref ? $line->product_ref : "",
		'prodbuyerid'               => ($line->fk_product > 0 ? $einvoicing->getCustomerProductReference($line->fk_product, $object->socid) : ''),	// BT-156 (issue #1151)
		'prodglobalidtype'          => null,
		'prodglobalid'              => null,
		'prodmultilangs'            => [],
		'prodClassificationCode'    => null,
		'prodClassificationScheme'  => null,
		'prodOriginCountry'         => null,

		// Mandatory by Factur-X, EN 16931
		// Unit price excluding tax, discount left out: the line discount is stated as a line allowance
		// (BG-27) further down, whose basis is this price times the quantity.
		// The progress of a situation line belongs to this price: without it price times quantity is not
		// the line amount (BT-131), and a receiver rebuilding the amounts reads the whole line (#672).
		'netpriceamount'            => (float) ($line_progress != 100 ? price2num($line_unit_price * $line_progress / 100, 'MU') : $line_unit_price),		// BT-146
		'netpricebasisquantity'     => null,
		'netpricebasisquantityunitcode' => null,

		'billedquantity'            => $line->qty,
		'billedquantityunitcode'    => "C62",
		'chargeFreeQuantity'        => null,
		'chargeFreeQuantityunitcode' => null,
		'packageQuantity'           => null,
		'packageQuantityunitcode'   => null,

		'lineTotalAmount'           => $line_total_ht,
		'totalAllowanceChargeAmount' => null,

		// For section ApplicableTradeTax
		'categoryCode'              => $categoryVAT,
		'typeCode'                  => 'VAT',
		'rateApplicablePercent'     => $line->tva_tx > 0 ? number_format($line->tva_tx, 2, '.', '') : '0.00',

		'tva_tx'                    => $line->tva_tx,				// For comments only
		'vat_src_code'              => $line->vat_src_code ?? '',	// For comments only
		'ExemptionReason'           => $exemptionReason,			// Set when vat rate is 0
		'ExemptionReasonCode'       => $exemptionReasonCode,		// Set when vat rate is 0

		'calculatedAmount'          => null,

		'lineAllowances'            => [],
		'lineGrossPriceAllowances'  => [],
		'lineremisepercent'         => $line->remise_percent ?? 'NA',

		'linePeriodStart'           => $linePeriodStart,
		'linePeriodEnd'             => $linePeriodEnd,

		'additionalRefDocs'         => [],

		'isDepositLine'             => (bool) $isDepositLine,
		'depositInvoiceRef'         => $depositFactRef,
		'depositInvoiceDate'        => $depositFactDate,

		'parentDocumentNo'          => null,
		'is_deposit'                => $isDepositLine,
		'fk_remise'                 => $line->fk_remise_except ?? null,

		'discountPercent'       	=> $LineDiscountPercent,
	];

	// BT-155 is optional: a ref the PDF hides (MAIN_GENERATE_DOCUMENTS_HIDE_REF) is not sent either.
	if (getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_REF')) {
		$linesData[$numligne]['prodsellerid'] = "";
	}


	// If a unit price including tax is known (rarely)
	if ($line_unit_price_ttc) {
		// This section seems not required.
		// It can be used if the price base is including tax (TTC) and without discount (= Catalog public unit price for individual customers)
		$linesData[$numligne]['grosspriceamount'] = $line_unit_price_ttc;
		$linesData[$numligne]['grosspricebasisquantity'] = null;
		$linesData[$numligne]['grosspricebasisquantityunitcode'] = null;
	}

	$numligne++;
}

// A situation invoice states the cumulative work done on each line while the core deducts the previous
// situations in the header (update_price(), "Situations totals"), so what they already asked for is
// carried as a document level allowance: BT-107 brings BT-109 back onto the instalment (issue #674).
// The amount deducted per line is the one its predecessor recorded, read back, not recomputed here.
// With INVOICE_USE_SITUATION = 2 the lines already hold the instalment: there is nothing to deduct.
if (!empty($object->situation_counter) && $object->situation_counter > 1
	&& isset($object->type) && $object->type == $object::TYPE_SITUATION
	&& getDolGlobalInt('INVOICE_USE_SITUATION') == 1) {
	$previousSituations = array();		// Amounts already invoiced, per VAT rate of the current line
	foreach ($object->lines as $line) {
		if (empty($line->fk_prev_id)) {
			continue;					// A line that appears in this situation was never invoiced before
		}
		// The previous line is read with the class of the core, which is the one that knows the
		// shape of llx_facturedet. FactureLigne::fetch() answers -1 when the read failed, 0 when the
		// line is gone and 1 when it is loaded; it is the same method on 18 to 24.
		$prevline = new FactureLigne($db);
		$resprev = $prevline->fetch((int) $line->fk_prev_id);
		if ($resprev < 0) {
			dol_syslog("EInvoicing cannot read the previous situation line " . $line->fk_prev_id . ": " . $prevline->error, LOG_ERR);
			continue;
		}
		if ($resprev == 0 || (empty($prevline->total_ht) && empty($prevline->total_tva))) {
			continue;
		}

		// The allowance reduces the basis of a VAT breakdown group of THIS invoice, so it is filed under
		// the group of the line as it stands now, which is the one the breakdown knows. The key has to be
		// built exactly the way the breakdown above built it, hence the shared helper: filed under any
		// other shape, the deduction lands on a group that does not exist and is silently dropped.
		$tmpcategory = $this->getCategoryRate($line, $mysoc, $object);
		$keyforvatrate = einvoicingVatBreakdownKey($tmpcategory['categoryVAT'], $line->tva_tx, $tmpcategory['ExemptionReasonCode'], $tmpcategory['ExemptionReason']);
		if (!isset($taxBreakdown[$keyforvatrate])) {
			continue;
		}
		if (!isset($previousSituations[$keyforvatrate])) {
			$previousSituations[$keyforvatrate] = array('ht' => 0, 'tva' => 0);
		}
		$previousSituations[$keyforvatrate]['ht'] += (float) $prevline->total_ht;
		$previousSituations[$keyforvatrate]['tva'] += (float) $prevline->total_tva;
	}

	foreach ($previousSituations as $keyforvatrate => $alreadyinvoiced) {
		$deduction_ht = (float) price2num($alreadyinvoiced['ht'], 2);
		$deduction_tva = (float) price2num($alreadyinvoiced['tva'], 2);

		$globalDiscounts[] = array(
			'value' => $deduction_ht,
			'reason' => $langs->transnoentitiesnoconv('EInvoicingDeductionOfPreviousSituations'),
			'taxRate' => (float) $taxBreakdown[$keyforvatrate]['tva_tx'],
			'categoryVAT' => $taxBreakdown[$keyforvatrate]['categoryVAT'],
		);

		$taxBreakdown[$keyforvatrate]['totalHT'] -= $deduction_ht;
		$taxBreakdown[$keyforvatrate]['totalTVA'] -= $deduction_tva;

		$grand_total_ht -= $deduction_ht;
		$grand_total_tva -= $deduction_tva;
		$grand_total_ttc -= ($deduction_ht + $deduction_tva);
	}

	// The deduction is built line by line while the core builds it invoice by invoice: they agree on
	// every shape met so far, and a gap would mean the document is claiming something the invoice does
	// not. Say so rather than transmit it silently.
	if (isset($object->total_ht) && abs($grand_total_ht - (float) $object->total_ht) > 0.01) {
		dol_syslog("EInvoicing situation invoice " . $object->ref . ": the deduction of the previous situations gives "
			. $grand_total_ht . " where the invoice records " . $object->total_ht, LOG_WARNING);
	}
}

// Last look for a sentinel that reached a field the customer reads: everything above resolves the four
// of them, so anything left is a construction path this file does not know about. Reported on a line
// carrying a discount only - a line of work an operator named (DEPOSIT) is legitimate. The test is an
// equality, never an inclusion, so 'Reprise (DEPOSIT) du chantier' goes out untouched, and it reports
// rather than refuses: a marker in an item name is ugly, not invalid.
$discountSentinels = array_keys(einvoicingDiscountSentinels());
$linesWithNoName = array();
foreach ($linesData as $numligne => $vals) {
	if (trim((string) ($vals['prodname'] ?? '')) === '') {
		$linesWithNoName[] = $numligne.' (id '.($lineRowIds[$numligne] ?? 0).')';
	}
	foreach (array('prodname' => 'BT-153', 'proddesc' => 'BT-154') as $field => $businessTerm) {
		if (!empty($lineDiscountIds[$numligne]) && in_array((string) ($vals[$field] ?? ''), $discountSentinels, true)) {
			dol_syslog("EInvoicing: line ".$numligne." of ".$object->ref." carries the unresolved discount marker ".$vals[$field]." in ".$businessTerm.". The line is a discount whose source piece could not be read.", LOG_ERR);
		}
	}
}

foreach ($globalDiscounts as $discountIndex => $vals) {
	if (in_array((string) ($vals['reason'] ?? ''), $discountSentinels, true)) {
		dol_syslog("EInvoicing: allowance ".$discountIndex." of ".$object->ref." carries the unresolved discount marker ".$vals['reason']." in BT-97. The discount source piece could not be read.", LOG_ERR);
	}
}

// BR-25: a line with no name is refused here rather than after transmission, on a line number the
// seller would then have to go and find, and every such line is named at once to spare a round trip
// per line. Same missing data as the pre-check (validateInvoiceConfiguration()). Placed after both
// halves of the last look above, never between them: a nameless line would otherwise hide the report
// of an unresolved marker in BT-97, the very case that last look exists to catch.
if (!empty($linesWithNoName)) {
	throw new Exception('MISSINGDATA[BR-25]: The line'.(count($linesWithNoName) > 1 ? 's ' : ' ').implode(', ', $linesWithNoName).' of '.$object->ref.' '.(count($linesWithNoName) > 1 ? 'have' : 'has').' no item name (BT-153). Enter a description on the line, or a label on the product it invoices.');
}

// Rounding convention of the totals: Dolibarr sums the amounts already rounded on each line ("total of
// round", the default), unless MAIN_ROUNDOFTOTAL_NOT_TOTALOFROUND rounds the sum instead. The loop
// above always applies the first one, so follow the instance or the document claims a cent less than
// the invoice it stands for (issue #378). Only the VAT is concerned: update_price() never adjusts the
// net amount of a line, so BT-131 and BT-106 are the same either way.
$roundTotalConstName = 'MAIN_ROUNDOFTOTAL_NOT_TOTALOFROUND';
if (in_array($object->element, array('facture_fourn', 'invoice_supplier'))) {
	$roundTotalConstName .= '_SUPPLIER';
}
if (getDolGlobalString($roundTotalConstName) == '1') {		// Same comparison as update_price(), which only treats '1' as "round of total"
	$grand_total_tva = 0;
	foreach ($taxBreakdown as $keyforvatrate => $vals) {
		$taxBreakdown[$keyforvatrate]['totalTVA'] = (float) price2num((float) $vals['totalHT'] * (float) $vals['tva_tx'] / 100, 2);
		$grand_total_tva += $taxBreakdown[$keyforvatrate]['totalTVA'];
	}
	$grand_total_ttc = (float) price2num($grand_total_ht + $grand_total_tva, 2);
}

// Documents this invoice refers to because a discount applied on it comes from them (BT-25/BT-26, BG-3).
// Same rows as the core sums used below (attached by fk_facture, joined on the type of the source invoice,
// never filtered on description), so references and prepaid amount always speak of the same discounts.
// Customer invoices only: a purchase invoice uses fk_invoice_supplier and would match a foreign rowid here.
if ($object->element == 'facture' || $object->element == 'invoice') {
	// Type of the source invoice (BT-X-...), not necessarily a credit note: an '(EXCESS RECEIVED)' is born
	// from a commercial invoice (380), announcing it as 381 would call an avoir an invoice already paid.
	$refDocTypeByInvoiceType = array(
		Facture::TYPE_STANDARD => '380',		// commercial invoice, the source of an excess received
		Facture::TYPE_CREDIT_NOTE => '381',		// credit note
		Facture::TYPE_DEPOSIT => '386',			// deposit invoice, same code as the deposit lines above
		Facture::TYPE_SITUATION => '380',		// situation invoices are transmitted as standard invoices
	);

	$sql = "SELECT re.fk_facture_source, re.description, f.type as sourcetype";
	$sql .= " FROM ".MAIN_DB_PREFIX."societe_remise_except as re";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = re.fk_facture_source";
	$sql .= " WHERE re.fk_facture = ".((int) $object->id);
	$sql .= " AND f.type IN (".$db->sanitize(implode(', ', array_keys($refDocTypeByInvoiceType))).")";
	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$sourceDiscountFact = new Facture($this->db);
			if ($sourceDiscountFact->fetch($obj->fk_facture_source) > 0) {
				$invoiceRefDocs[] = [
					'ref' => $sourceDiscountFact->ref,															// BT-25
					'date' => new DateTime(dol_print_date($sourceDiscountFact->date, 'dayrfc', 'tzserver')),					// BT-26
					'type' => einvoicingDocumentTypeCode($sourceDiscountFact, $this->db) ?? $refDocTypeByInvoiceType[(int) $obj->sourcetype]
				];
				dol_syslog("EInvoicing invoice " . $object->id . " refers to " . $sourceDiscountFact->ref
					. " for the discount " . $obj->description . " applied on it", LOG_DEBUG);
			} else {
				dol_syslog("EInvoicing cannot read the invoice id=" . $obj->fk_facture_source . " a discount applied on invoice "
					. $object->id . " comes from, it will not be referenced", LOG_WARNING);
			}
		}
		$db->free($resql);
	} else {
		dol_syslog("EInvoicing cannot read the discounts applied on invoice " . $object->id . ": " . $db->lasterror(), LOG_WARNING);
	}
}

// Amount already paid (BT-113), which decides what the document still asks for (BT-115). Dolibarr has one
// definition of it, the one getRemainToPay() applies from 18 to 24: payments + deposits used + credit notes
// used, read from the return values only ($object->sumpayed repeats getSommePaiement(), see issue #372).
// The former query, filtered on description = '(CREDIT_NOTE)', lost the '(EXCESS RECEIVED)' discount and the
// deposit used without a line. No double count: a discount row carries fk_facture_line or fk_facture, never both.
$prepaidAmount = 0.0;
foreach (array('getSommePaiement', 'getSumDepositsUsed', 'getSumCreditNotesUsed') as $alreadyPaidMethod) {
	$alreadyPaidPart = $object->$alreadyPaidMethod();

	// A refund of a credit note is stored negative while the document amounts are positive (EN16931).
	// The error is the int -1, a refund of 1.00 the float -1.0.
	if ($alreadyPaidMethod == 'getSommePaiement' && $object->type == $object::TYPE_CREDIT_NOTE && is_float($alreadyPaidPart)) {
		$alreadyPaidPart = abs($alreadyPaidPart);
	}

	// SUM() over no row answers NULL, handed back as it is: this invoice carries nothing of that kind.
	if ($alreadyPaidPart === null || $alreadyPaidPart === '') {
		continue;
	}

	// A failure is -1, and from Dolibarr 22 DiscountAbsolute answers 'ErrorBadElementType'/'ErrorBadSQLquery'.
	// Neither is summed (cast, a string is 0 and -1 adds one euro), the amount is understated and says so.
	if (!is_numeric($alreadyPaidPart) || (float) $alreadyPaidPart < 0) {
		dol_syslog("EInvoicing cannot read what the core counts as already paid for invoice " . $object->id . ": "
			. $alreadyPaidMethod . "() answered '" . (is_scalar($alreadyPaidPart) ? $alreadyPaidPart : gettype($alreadyPaidPart))
			. "' (" . $object->error . "). The prepaid amount of the document is understated.", LOG_ERR);
		continue;
	}

	$prepaidAmount += (float) $alreadyPaidPart;
}

// Invoicing period of the document (BG-14): the earliest start and the latest end of the periods its
// lines carry, Dolibarr having no such field at invoice level. See einvoicingInvoicingPeriodFromLines()
// for why it is derived rather than left empty, and for the case it refuses to derive (issue #572).
$invoicingPeriod = einvoicingInvoicingPeriodFromLines($billing_period);
$invoicingPeriodStart = $invoicingPeriod['start'] !== null ? $this->_tsToDateTime($invoicingPeriod['start']) : null;
$invoicingPeriodEnd = $invoicingPeriod['end'] !== null ? $this->_tsToDateTime($invoicingPeriod['end']) : null;

// Delivery date
// $deliveryDateList already holds 'Y-m-d' days: handing one to dol_print_date(), which expects a
// timestamp, reached a deprecated branch of the core that reads it back as midnight UTC, so BT-72
// was emitted one day early on a server west of UTC (issue #853 on the sending side).
$deliveryDate = !empty($deliveryDateList)
	? new DateTime($deliveryDateList[0])
	: new DateTime(dol_print_date($object->date, 'dayrfc', 'tzserver'));



// VAT exigibility scheme of the seller, which is the VAT mode of the Tax/VAT module setup and nothing
// else. It decides the VAT point date code the document carries (BT-8) and the legal mention that goes
// with the debits option.
$vatOnDebits      = einvoicingVatOnDebits();
$vatPointDateCode = einvoicingVatPointDateCode($hasProductLine, $hasServiceLine, $object->type == $object::TYPE_DEPOSIT);

// A postal address is one free text field in Dolibarr and three terms in EN 16931 (BT-35/36/162 for
// the seller, BT-50/51/163 for the buyer). Handing the whole field to the first of them puts raw
// newlines inside a single element, which the receiving side renders as one run-on line (issue #683).
$sellerAddressLines = $einvoicing->splitAddressLines($mysoc->address ?? '');
$buyerAddressLines  = $einvoicing->splitAddressLines($buyerAddress);

// Filling $invoiceData (based on $invoiceTemplate)
// BR-O-02/03/04 and BR-O-11 to BR-O-14: a document that says an operation is outside the scope of VAT
// ("Not subject to VAT", BT-118 = O) carries no VAT identifier at all, and cannot describe anything
// else beside it. The category only ever reaches here from the VAT dictionary of Dolibarr 24 and
// above - see CommonProtocol::vatCategoryForExemptionCode() - so nothing below changes on an older core.
$sellerVatNumber = $mysoc->tva_intra ?? 'FRSPECIMEN';
$buyerVatNumber = $buyerParty->tva_intra ?? '';
$notSubjectToVatGroups = 0;
foreach ($taxBreakdown as $tmpbreakdown) {
	if (($tmpbreakdown['categoryVAT'] ?? '') === 'O') {
		$notSubjectToVatGroups++;
	}
}
if ($notSubjectToVatGroups > 0 && count($taxBreakdown) > 1) {
	// Refused here rather than after transmission: the rule points at the document as a whole, so the
	// message names the categories that cannot sit together instead of a line number.
	$tmpcategories = array();
	foreach ($taxBreakdown as $tmpbreakdown) {
		$tmpcategories[] = (string) ($tmpbreakdown['categoryVAT'] ?? '');
	}
	throw new Exception('UNSUPPORTEDVATMIX[BR-O-11]: The invoice ' . $object->ref . ' mixes an operation outside the scope of VAT with taxed or exempt ones (categories ' . implode(', ', array_unique($tmpcategories)) . '). An invoice that declares a "Not subject to VAT" breakdown can carry no other one: issue the operations outside the scope of VAT on their own invoice.');
}
if ($notSubjectToVatGroups > 0) {
	// BT-31, BT-48 and BT-63 must be absent. Dropping them is not enough: a seller that charges VAT has
	// only a BT-31 to declare, so removing it would leave the party with no tax registration at all -
	// the very hole issue #560 closed for exempt sellers. Its SIREN takes the place, as BT-32 under
	// schemeID FC, exactly what einvoicingSellerTaxRegistrations() builds for a seller with no VAT
	// number. BT-30 carries the same SIREN a few elements above and is not touched by BR-O.
	$sellerVatNumber = '';
	$buyerVatNumber = '';
	// No ?? here: Dolibarr 18 declares idprof1 a plain string and PHPStan reports the coalesce on
	// that core. The cast is what covers the ?string of the newer ones.
	$sellerSiren = trim((string) $mysoc->idprof1);
	$sellerTaxRegistrations = array_values(array_filter($sellerTaxRegistrations, function ($tmpregistration) {
		return $tmpregistration['type'] !== 'VA';
	}));
	if (empty($sellerTaxRegistrations) && $sellerSiren !== '') {
		$sellerTaxRegistrations[] = array('type' => 'FC', 'value' => $sellerSiren);
	}
}

// The PMT, PMD, AAB, and TXD notes are handled separately.
// The other EINVOICING_EXTRA_<CODE> constants are added as structured notes BT-21 / BT-22.
$documentNotes = array();

$sqlExtraNotes = 'SELECT name, value';
$sqlExtraNotes .= ' FROM '.MAIN_DB_PREFIX.'const';
$sqlExtraNotes .= " WHERE name LIKE 'EINVOICING_EXTRA_%'";
$sqlExtraNotes .= ' AND entity = '.((int) $conf->entity);
$sqlExtraNotes .= ' ORDER BY name ASC';

$resqlExtraNotes = $db->query($sqlExtraNotes);

if (!$resqlExtraNotes) {
	dol_syslog('ExtraNotes - SQL error while loading extra notes: '.$db->lasterror(), LOG_ERR);
} else {
	while ($extraNote = $db->fetch_object($resqlExtraNotes)) {
		$subjectCode = substr($extraNote->name, strlen('EINVOICING_EXTRA_'));

		$content = trim((string) $extraNote->value);

		// Only 3-character UNTDID codes are accepted.
		if (!preg_match('/^[A-Z0-9]{3}$/', $subjectCode)) {
			continue;
		}

		if ($content === '') {
			continue;
		}

		// These codes already have dedicated variables.
		if (in_array($subjectCode, array('PMT', 'PMD', 'AAB', 'TXD'), true)) {
			continue;
		}

		$documentNotes[] = array('subjectCode' => $subjectCode, 'content' => $content);
	}

	$db->free($resqlExtraNotes);
}

$invoiceData = [
	// Document part
	'documentno'           => $object->ref,												// BT-25
	'documenttypecode'     => $this->_getTypeOfInvoice($object),						// BT-3 Set the type of invoice (standard, deposit, credit note)
	'documentdate'         => new DateTime(dol_print_date($object->date, 'dayrfc', 'tzserver')),	// BT-26
	'invoiceCurrency'      => $object->multicurrency_code,
	'taxCurrency'          => null,
	'documentname'         => null,
	'documentlanguage'     => $outputlang,
	'effectiveSpecifiedPeriod' => 'NA',

	'documentDeliveryDate' => $deliveryDate,

	'invoicingPeriodStart' => $invoicingPeriodStart,										// BT-73
	'invoicingPeriodEnd'   => $invoicingPeriodEnd,										// BT-74

	// $prepaidAmount is what the document reports in BT-113, and BR-FR-CO-09 ties the "already paid"
	// frames to it, so the frame has to be decided from the same figure.
	// Values allowed by BR-FR-08: B1, S1, M1, B2, S2, M2, S3, B4, S4, M4, S5, S6, B7, S7, B8, S8, M8, B9, S9, M9
	'businessProcessId'    => $this->getBillingProcessID($object, $prepaidAmount, (string) $einvoicing->getExtraFieldValue($object->id, $object->element, EInvoicing::EXTRAFIELD_CONTRACTOR_ROLE)),
	'isTestDocument'       => !empty($object->specimen),

	// Notes
	// BR-FR-05 makes the three notes below mandatory and BR-FR-06 fixes what each subject code carries:
	// PMT the fixed recovery indemnity, PMD the late payment penalties, AAB the early payment discount.
	// The fallbacks reproduce the wording of the XP Z12-012 annex B examples, because the penalties and the
	// EUR 40 indemnity are owed by operation of law (art. L.441-10 and D.441-5 C. com.): they cannot be none.
	'documentNotePublic'   => $object->note_public ?: "",
	'documentNotePMT'      => getDolGlobalString('EINVOICING_PMT') ?: $outputlangs->transnoentities('RecoveryFeesMention'),
	'documentNotePMD'      => getDolGlobalString('EINVOICING_PMD') ?: $outputlangs->transnoentities('LatePaymentPenaltiesMention'),
	'documentNoteAAB'      => getDolGlobalString('EINVOICING_AAB') ?: $outputlangs->transnoentities('EarlyPaymentDiscountMention'),
	// Legal mention that goes with the "TVA d'après les débits" option, mandatory on the invoices of a
	// seller who took it. The structured form of the same information is the VAT point date code below.
	'documentNoteTXD'      => $vatOnDebits ? $outputlangs->transnoentities('VATOnDebitsMention') : '',
	// BR-FR-CPRO-00: a note with subject code ADN and content B2G flags the invoice as B2G for the platforms.
	'documentNoteADN'      => $looksLikeB2GInvoice ? 'B2G' : '',
	'documentNotes'        => $documentNotes,  // BT-21 / BT-22

	// BT-8 (VAT point date code), which tells the buyer when the VAT falls due, hence from when it can be
	// deducted. See einvoicingVatPointDateCode() for the rule and what the French socle names.
	'vatDueDateTypeCode'   => $vatPointDateCode,

	// Seller part
	'sellername'                => $mysoc->name,
	'sellerids'                 => $sellerIdByBuyer,

	'sellerlineone'             => $sellerAddressLines[0],
	'sellerlinetwo'             => $sellerAddressLines[1],
	'sellerlinethree'           => $sellerAddressLines[2],
	'sellerpostcode'            => $mysoc->zip,
	'sellercity'                => $mysoc->town,
	'sellercountry'             => $mysoc->country_code,
	'sellersubdivision'         => null,

	'sellercontactpersonname'   => $salerepresentative_name,
	'sellercontactdepartmentname' => null,
	'sellercontactphoneno'      => $salerepresentative_office_phone,
	'sellercontactfaxno'        => $salerepresentative_office_fax,
	'sellercontactemailaddr'    => $salerepresentative_email,

	'sellerCommunicationUriScheme' => $mySchemeUri,
	'sellerCommunicationUri'    => $myUri,

	'sellerGlobalIds'           => $sellerGlobalIds,
	'sellerChorusSiret'         => $sellerChorusSiret,
	// BT-31 and/or BT-32 as the VAT regime of the seller and the buyer country call for - see
	// einvoicingSellerTaxRegistrations(). A seller that does not charge VAT must still identify itself,
	// or every exempt line trips BR-E-02 (issue #560).
	'sellerTaxRegistations'     => $sellerTaxRegistrations,
	'sellervatnumber'           => $sellerVatNumber,

	'sellerLegalOrgId'          => $myidprof,
	'sellerLegalOrgScheme'      => $mySchemeIdProf,
	'sellerTradingName'         => $sellerTradingName,

	// Buyer part
	'buyername'                 => $buyerName,
	'buyerids'                  => (empty($buyerGlobalIds) ? '' : $idprof),

	'buyerlineone'              => $buyerAddressLines[0],
	'buyerlinetwo'              => $buyerAddressLines[1],
	'buyerlinethree'            => $buyerAddressLines[2],
	'buyerpostcode'             => $buyerZip,
	'buyercity'                 => $buyerTown,
	'buyercountry'              => $buyerCountryCode,
	'buyersubdivision'          => null,

	'buyervatnumber'            => $buyerVatNumber,
	'buyerGlobalIds'            => $buyerGlobalIds,
	'buyerRoutingCode'          => ($buyerRoutingCode !== '' ? $buyerRoutingCode : null),
	'buyerChorusSiret'          => $buyerChorusSiret,

	'buyerLegalOrgId'           => $idprof,
	'buyerLegalOrgScheme'       => $schemeIdProf,
	'buyerTradingName'          => $buyerTradingName,

	'buyerReference'            => $buyerReference,

	// URIUniversalCommunication
	'buyerCommunicationUriScheme' => $schemeUri,
	'buyerCommunicationUri'    	=> $uri,

	'buyercontactpersonname'    => $buyerContactName,
	'buyercontactemailaddr'     => $buyerContactEmail,
	'buyercontactphoneno'       => $buyerContactPhone,

	// Totals parts
	'grandTotalAmount'          => $grand_total_ttc,
	'duePayableAmount'          => $grand_total_ttc - $prepaidAmount,
	'lineTotalAmount'           => $lines_total_ht,
	'chargeTotalAmount'         => 0.0,
	'allowanceTotalAmount'      => array_sum(array_column($globalDiscounts, 'value')), // We sum all global discounts defined in the invoice
	'taxBasisTotalAmount'       => $grand_total_ht,
	'taxTotalAmount'            => $grand_total_tva,
	'roundingAmount'            => null,
	'totalPrepaidAmount'        => $prepaidAmount,

	'iban_id'                   => $account->id,
	'iban'                      => removeAllSpaces($account->iban),
	'bic'                       => removeAllSpaces($account->bic),
	'accountName'               => $account_proprio,
	'accountRef'                => $account->ref,
	'accountLabel'              => $account->label,

	'paymentDueDate'            => new DateTime(dol_print_date($object->date_lim_reglement, 'dayrfc', 'tzserver')),
	'paymentTermsText'          => $langs->transnoentitiesnoconv("PaymentConditions") . ": " . $langs->transnoentitiesnoconv("PaymentCondition" . $object->cond_reglement_code),

	// Allowances / charges part
	'headerAllowancesCharges'   => [],

	// Referenced documents part
	'invoiceRefDocs'            => $invoiceRefDocs,		// BG-3
	'orderReference'            => $promise_code,
	'contractReference'         => $object->array_options['options_d4d_contract_number'] ?? null,
	'contractReferenceTypeCode' => $contractReferenceTypeCode,
	'despatchAdviceRef'         => $einvoicing->getDespatchAdviceReference($object),	// BT-16 (issue #1151)

	// VAT breakdown for section ApplicableHeaderTradeSettlement
	'taxBreakdown'              => $taxBreakdown,

	// Internal data (useful for the builder)
	'_chorus'                   => $chorus,
	'_depositlines'             => $depositlines,
	'_globalDiscounts'          => $globalDiscounts,
	'_customerOrderReferenceList' => $customerOrderReferenceList,
	'_project'                  => ($object->project instanceof Project) ? $object->project : null,
];


// Payment mode
if ($object->mode_reglement_code) {
	$invoiceData['paymentMeansCode'] = $this->_getPaymentMeanNumber($object);
	$invoiceData['paymentMeansText'] = (string) $langs->transnoentitiesnoconv("PaymentType" . $object->mode_reglement_code);
}


// Delivery address (CII ShipToTradeParty / BG-15): external "SHIPPING" contact, else a linked shipment.
// buildShipToTradePartyBuilder function only emits the node when the resolved address
// actually differs from the buyer address and carries a country code; nothing resolved => ship-to = buyer.
// A shipping contact is a person and BT-70 names a party, so BG-15 names its thirdparty like the PDF
// does (pdfBuildThirdpartyName(), pdf_build_address(), issue #683).
$shipAddress = null;

if (method_exists($object, 'liste_contact')) {
	$shipContacts = $object->liste_contact(-1, 'external', 0, 'SHIPPING');
	if (is_array($shipContacts) && count($shipContacts) > 0) {
		if (count($shipContacts) > 1) {
			dol_syslog('einvoicing: invoice ' . $object->id . ' has ' . count($shipContacts) . ' external SHIPPING contacts; using the first (contact id ' . $shipContacts[0]['id'] . ')', LOG_WARNING);
		}
		require_once DOL_DOCUMENT_ROOT . '/contact/class/contact.class.php';
		$shipContact = new Contact($db);
		if ($shipContact->fetch($shipContacts[0]['id']) > 0) {
			$shipAddress = einvoicingShipToFromContact($shipContact, $object->thirdparty, $outputlangs, $db);
		}
	}
}

// Fallback: a linked shipment may carry a distinct delivery address (no SHIPPING contact needed).
if ($shipAddress === null && !empty($object->linkedObjectsIds['shipping']) && is_array($object->linkedObjectsIds['shipping'])) {
	require_once DOL_DOCUMENT_ROOT . '/expedition/class/expedition.class.php';
	require_once DOL_DOCUMENT_ROOT . '/contact/class/contact.class.php';
	foreach ($object->linkedObjectsIds['shipping'] as $expeditionId) {
		$tmpexpedition = new Expedition($db);
		// The use of fk_delivery_address was never supported by the core. This feature was never used.
		// @phan-suppress-next-line PhanDeprecatedProperty
		if ($tmpexpedition->fetch($expeditionId) > 0 && !empty($tmpexpedition->fk_delivery_address)) {
			$shipContact = new Contact($db);
			// @phan-suppress-next-line PhanDeprecatedProperty
			if ($shipContact->fetch((int) $tmpexpedition->fk_delivery_address) > 0) {
				$shipAddress = einvoicingShipToFromContact($shipContact, $object->thirdparty, $outputlangs, $db);
				break;
			}
		}
	}
}

if ($shipAddress !== null) {
	$invoiceData['_shipFromContactBill'] = array(
		'address' => $object->thirdparty->address,
		'zip'     => $object->thirdparty->zip,
		'town'    => $object->thirdparty->town,
		'country' => $object->thirdparty->country_code,
	);
	// Split here rather than in the writer, so the three address terms of a party are decided in one
	// place for the seller, the buyer and the deliver-to party alike.
	$shipAddressLines = $einvoicing->splitAddressLines($shipAddress['address']);
	$shipAddress['lineone']   = $shipAddressLines[0];
	$shipAddress['linetwo']   = $shipAddressLines[1];
	$shipAddress['linethree'] = $shipAddressLines[2];
	$invoiceData['_shipFromContactShip'] = $shipAddress;
}


// Section to control data and throw errors in case of problem, to avoid generating non compliant XML
// --------------------------------------------------------------------------------------------------
// The amounts above come from calcul_price_total(), so they are expressed in the accounting currency of
// the company, while BT-5 announces $object->multicurrency_code. A foreign currency invoice would claim
// an amount it does not mean, and BR-FR-CO-12 refuses it anyway: BT-5 other than EUR makes the VAT total
// in accounting currency (BT-6, BT-111) mandatory, and neither is built here.
if (!empty($object->multicurrency_code) && $object->multicurrency_code != $conf->currency) {
	throw new Exception('UNSUPPORTEDCURRENCY: The invoice ' . $object->ref . ' is issued in ' . $object->multicurrency_code . ' but the e-invoice can only be built in the accounting currency of your company (' . $conf->currency . ').');
}
if (empty($idprof)) {
	throw new Exception('BADTHIRDPARTYPROFID: The main professional ID of the buyer ' . $buyerParty->name . ' is empty.');
}
if (empty($myidprof)) {
	throw new Exception('BADPROFID: The professional ID of your company is empty. Fix this in your company or module setup page.');
}
// G1.89 makes the SIREN nine digits and BR-FR-32 refuses, as fatal, any party identifier under scheme
// 0002 that is not nine of them. Nine digits and not nine characters: the core never validates
// idprof1 when the record is saved, so a value like "12345678A" is storable and a length test alone
// lets it reach a document the access point rejects.
if ($mySchemeIdProf == "0002" && !preg_match('/^\d{9}$/', $myidprof)) {
	throw new Exception('BADPROFID: The professional ID ' . $myidprof . ' has type SIREN but is not made of exactly 9 digits. Fix this in your company or einvoice module setup page.');
}
if ($mysoc->country_code == 'FR' && !empty($mysoc->idprof1) && !empty($mysoc->idprof2)) {
	if (strpos(removeAllSpaces($mysoc->idprof2), removeAllSpaces($mysoc->idprof1)) !== 0) {
		throw new Exception('BADVALUEFORSIRENORSIRET: The seller has both a SIREN and SIRET but SIRET does not start with value of SIREN.');
	}
}
if ($buyerParty->country_code == 'FR' && !empty($buyerParty->idprof1) && !empty($buyerParty->idprof2)) {
	if (strpos(removeAllSpaces($buyerParty->idprof2), removeAllSpaces($buyerParty->idprof1)) !== 0) {
		throw new Exception('BADVALUEFORSIRENORSIRET: The buyer has both a SIREN "' . $buyerParty->idprof1 . '" and SIRET "' . $buyerParty->idprof2 . '" but SIRET does not start with value of SIREN.');
	}
}
if (!empty($mysoc->tva_intra) && !empty($mysoc->country_code) && substr($mysoc->tva_intra, 0, 2) != $mysoc->country_code) {
	throw new Exception('BADVATNUMBER: The VAT number of your company must start with your country code.');
}
if (!empty($buyerParty->tva_intra) && !empty($buyerParty->country_code) && substr($buyerParty->tva_intra, 0, 2) != $buyerParty->country_code) {
	throw new Exception('BADVATNUMBER: The VAT number of the thirdparty ' . $buyerParty->name . ' must start with its 2 letter country code.');
}
// The buyer registration identifier gets the same control as the seller one above: G1.63 makes the
// SIREN of both parties mandatory, and BR-FR-32 tests every party carrying scheme 0002, not just the
// seller. idprof() truncates a SIRET to nine characters, so a SIRET typed into the SIREN field is
// what reaches this - which the import of a received document can itself produce.
if ($schemeIdProf == "0002" && !preg_match('/^\d{9}$/', $idprof)) {
	throw new Exception('BADTHIRDPARTYPROFID: The professional ID ' . $idprof . ' of the customer ' . $buyerParty->name . ' has type SIREN but is not made of exactly 9 digits. Fix this in the record of that third party.');
}
// BT-40 and BT-55 are the only mandatory terms of a postal address (BR-09, BR-11), and BT-27 and
// BT-44 are mandatory too (BR-06, BR-07). One test per party, each naming the record to open: a
// document refused by the access point on a rule pointing at nothing the user can see is what the
// placeholders removed above used to produce. trim() rather than empty(), which also refuses "0".
if (trim((string) $mysoc->country_code) === '') {
	throw new Exception('BADADDRESS: The country of your company is empty. Fix this in the setup of your company.');
}
if (trim((string) $buyerCountryCode) === '') {
	throw new Exception('BADADDRESS: The country of the customer ' . $buyerParty->name . ' is empty. Fix this in the record of that third party.');
}
if (trim((string) $mysoc->name) === '') {
	throw new Exception('BADPARTYNAME: The name of your company (BT-27) is empty. Fix this in the setup of your company.');
}
if (trim((string) $buyerName) === '') {
	throw new Exception('BADPARTYNAME: The name of the customer (BT-44) is empty. Fix this in the record of that third party.');
}


// In output, we have
// $invoiceData and $linesData
