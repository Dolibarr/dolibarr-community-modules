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
 *		\file       document_flow.php
 *		\ingroup    einvoicing
 *		\brief      Screen of a received supplier invoice waiting in the reception journal.
 *
 *		Shows what the import would do with the invoice before anything is written: the vendor the
 *		document is attached to, the product each line would get, the totals and what the import would
 *		stop on. Everything is read from the documents stored when the flow was collected, the access
 *		point is not called. The only action is the import itself.
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { // @phpstan-ignore booleanNot.alwaysTrue
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = @include "../../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}
/**
 * The main.inc.php has been included so the following variable are now defined:
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */
include_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php'; // @phpstan-ignore includeOnce.fileNotFound
include_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php'; // @phpstan-ignore includeOnce.fileNotFound
include_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php'; // @phpstan-ignore includeOnce.fileNotFound
include_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php'; // @phpstan-ignore includeOnce.fileNotFound
include_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php'; // @phpstan-ignore includeOnce.fileNotFound
// dolPrintHTMLForAttribute(), called by Document::getNomUrl(), is only in the core from Dolibarr 19
include_once __DIR__.'/compat/functions.lib.php';
include_once __DIR__.'/class/document.class.php';
include_once __DIR__.'/class/providers/PDPProviderManager.class.php';
include_once __DIR__.'/class/protocols/ProtocolManager.class.php';
include_once __DIR__.'/class/utils/ReceivedInvoiceVendor.class.php';
include_once __DIR__.'/lib/einvoicing_document.lib.php';
include_once __DIR__.'/lib/xmlhighlight.lib.php';

include_once __DIR__.'/class/utils/ReceivedInvoiceFlow.class.php';

// Load translation files required by the page
$langs->loadLangs(array("einvoicing@einvoicing", "bills", "products", "companies", "other"));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');

$object = new Document($db);
if ($id <= 0 || $object->fetch($id) <= 0) {
	accessforbidden($langs->trans("ErrorRecordNotFound"));
}

$permissiontoread = $user->hasRight('einvoicing', 'read');
// The import creates a supplier invoice, and may create its products and vendor as the setup says
$permissiontoimport = $user->hasRight('einvoicing', 'write') && ($user->hasRight('fournisseur', 'facture', 'creer') || $user->hasRight('supplier_invoice', 'creer'));
// Attaching the vendor completes the thirdparty card, creating it opens that card
$permissiontosetvendor = $user->hasRight('einvoicing', 'write') && $user->hasRight('societe', 'creer');
// Choosing the product of a line is a choice on the flow. Remembering it for the vendor writes a buying
// price, and creating a product creates one: both take the right on products.
$permissiontosetproduct = $user->hasRight('einvoicing', 'write');
$permissiontocreateproduct = $permissiontosetproduct && $user->hasRight('produit', 'creer');

if (!isModEnabled('einvoicing') || !$permissiontoread) {
	accessforbidden();
}
// Read from the table: fetchCommon() leaves the entity of this object empty
$resqlentity = $db->query("SELECT entity FROM ".MAIN_DB_PREFIX."einvoicing_document WHERE rowid = ".((int) $object->id));
$objentity = $resqlentity ? $db->fetch_object($resqlentity) : null;
if (!$objentity || (int) $objentity->entity != (int) $conf->entity) {
	accessforbidden();
}

$provider = null;
if (getDolGlobalString('EINVOICING_PDP')) {
	$providerManager = new PDPProviderManager($db);
	$provider = $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
}
$selfurl = $_SERVER["PHP_SELF"].'?id='.((int) $object->id);


/*
 * Actions
 */

// A document received, as stored. Served here and not by document.php: from Dolibarr 24 the core reads
// the directory of the file as the reference of an object of the module, and fails on it.
// A read, so a parameter of its own rather than an action, which the CSRF protection asks a token for.
$docname = GETPOST('getfile', 'alphanohtml');
if ($docname !== '') {
	$storeddir = Document::flowStorageDir((string) $object->provider, (string) $object->flow_id);
	if (!preg_match('/^(Metadata|Original|Converted|ReadableView)\.(pdf|xml|json|bin)$/', $docname, $reg) || $storeddir === '' || !is_readable($storeddir.'/'.$docname)) {
		httponly_accessforbidden($langs->trans("ErrorFileNotFound", ''), 404);
	}
	// Preview of an XML or a JSON in the preview window of the core: a page of the module showing it
	// escaped, never the file itself, which could carry a stylesheet rendering HTML
	if (GETPOSTINT('preview') && in_array($reg[2], array('xml', 'json'), true)) {
		$content = (string) file_get_contents($storeddir.'/'.$docname);
		if ($reg[2] == 'json') {
			$decoded = json_decode($content, true);
			// Kept with its line breaks, so the pretty print shows
			$html = htmlspecialchars($decoded === null ? $content : (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		} else {
			$html = einvoicingXmlSourceToHtml($content);
		}
		einvoicingPrintSourcePreviewPage($html, $docname);
		exit;
	}
	$types = array('pdf' => 'application/pdf', 'xml' => 'application/xml', 'json' => 'application/json', 'bin' => 'application/octet-stream');
	$downloadname = dol_sanitizeFileName((string) $object->flow_id).'_'.$docname;
	header('Content-Type: '.$types[$reg[2]]);
	header('X-Content-Type-Options: nosniff');
	// Only the PDF is shown in the browser: an XML served inline can carry a stylesheet that renders HTML
	header('Content-Disposition: '.($reg[2] == 'pdf' ? 'inline' : 'attachment').'; filename="'.$downloadname.'"');
	header('Content-Length: '.dol_filesize($storeddir.'/'.$docname));
	readfile($storeddir.'/'.$docname);
	exit;
}

$flow = new ReceivedInvoiceFlow($db, $object);
$canimport = $permissiontoimport && is_object($provider) && $provider->supportsReceptionJournal()
	&& ReceivedInvoiceFlow::providerShortName($provider) == $object->provider && $flow->isOpen();

$importresult = null;
if ($action == 'import' && $canimport) {
	$importresult = $provider->processJournalFlow((int) $object->id);
	if ($importresult['res'] > 0) {
		setEventMessages($langs->trans("EInvoiceFlowImported"), null, 'mesgs');
		header("Location: ".($importresult['elementId'] > 0 ? DOL_URL_ROOT.'/fourn/facture/card.php?id='.((int) $importresult['elementId']) : dol_buildpath('/einvoicing/document_card.php', 1).'?id='.((int) $object->id)));
		exit;
	}
	if ($importresult['res'] == 0) {
		setEventMessages($importresult['message'], null, 'warnings');
	} else {
		setEventMessages($langs->trans("EInvoiceFlowImportFailed"), null, 'errors');
	}
	// The record changed (status, message, attempts): read it again for the view
	$object->fetch($object->id);
	$canimport = $flow->isOpen();
}

$flow->load($provider);

// The XML the import reads, for the preview window: extracted from a PDF (Factur-X) or read from the
// access point, it is not always one of the documents stored
if (GETPOSTINT('showxml')) {
	if ($flow->xml === '') {
		httponly_accessforbidden($langs->trans("ErrorFileNotFound", ''), 404);
	}
	einvoicingPrintSourcePreviewPage(einvoicingXmlSourceToHtml($flow->xml), $langs->transnoentitiesnoconv("EInvoiceFlowXml"));
	exit;
}

// Actions on the lines picked: give them a product, create one for each, or take the choices back
$selectedkeys = array();
foreach ((array) GETPOST('lines', 'array') as $key) {
	if (is_string($key) && isset($flow->lines[$key])) {
		$selectedkeys[] = $key;
	}
}
if (in_array($action, array('massassign', 'masscreate', 'massunset', 'massbuyall', 'massbuynone'), true) && $permissiontosetproduct && $flow->isOpen() && $flow->vendorId() > 0) {
	if (empty($selectedkeys)) {
		setEventMessages($langs->trans("EInvoiceSelectLines"), null, 'warnings');
	} elseif ($action == 'massassign') {
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php'; // @phpstan-ignore requireOnce.fileNotFound
		$productid = GETPOSTINT('productid');
		$product = new Product($db);
		if ($productid <= 0 || $product->fetch($productid) <= 0) {
			setEventMessages($langs->trans("EInvoiceSelectAProduct"), null, 'warnings');
		} else {
			$remembered = 0;
			$problems = array();
			foreach ($selectedkeys as $key) {
				$flow->setLineProduct($key, $productid);
				if (GETPOSTINT('remember') && $permissiontocreateproduct) {
					$result = $flow->rememberLine($key, $user);
					if ($result['res'] > 0) {
						$remembered++;
					} elseif ($result['res'] < 0) {
						$problems[] = $result['message'];
					}
				}
			}
			setEventMessages($langs->trans("EInvoiceLinesAssigned", count($selectedkeys), $remembered, count($selectedkeys) - $remembered), null, 'mesgs');
			if (!empty($problems)) {
				setEventMessages('', array_map('dol_escape_htmltag', array_unique($problems)), 'warnings');
			}
		}
	} elseif ($action == 'masscreate' && $permissiontocreateproduct) {
		$types = GETPOST('newtype', 'array');
		$refs = GETPOST('newref', 'array');
		$labels = GETPOST('newlabel', 'array');
		$created = 0;
		foreach ($selectedkeys as $key) {
			$result = $flow->createProductFromLine($key, (int) ($types[$key] ?? 0), (string) ($refs[$key] ?? ''), (string) ($labels[$key] ?? ''), $user);
			if ($result['res'] > 0) {
				$created++;
			} else {
				setEventMessages(dol_escape_htmltag($result['message']), null, 'errors');
			}
		}
		if ($created > 0) {
			setEventMessages($langs->trans("EInvoiceProductsCreated", $created), null, 'mesgs');
		}
	} elseif ($action == 'massunset') {
		foreach ($selectedkeys as $key) {
			$flow->setLineProduct($key, 0);
		}
	} elseif (($action == 'massbuyall' || $action == 'massbuynone') && $permissiontocreateproduct) {
		// What the import writes in the buying prices of the vendor, decided for the lines picked
		foreach ($selectedkeys as $key) {
			$flow->setLineBuyChoice($key, BuyPriceRules::LEARN, $action == 'massbuyall');
			$flow->setLineBuyChoice($key, BuyPriceRules::PRICE, $action == 'massbuyall');
		}
		setEventMessages($langs->trans($action == 'massbuyall' ? "EInvoiceBuyMassAllDone" : "EInvoiceBuyMassNoneDone", count($selectedkeys)), null, 'mesgs');
	}
	header("Location: ".$selfurl);
	exit;
}


/**
 * Date of the document, as the CII writes it (format 102, YYYYMMDD) or as an ISO date.
 *
 * @param	mixed	$value	Date read in the document
 * @return	string			Date to show, the value as it stands when it is not a date
 */
function einvoicingFlowDate($value)
{
	$value = trim((string) $value);
	if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', $value, $reg)) {
		return dol_print_date(dol_mktime(12, 0, 0, (int) $reg[2], (int) $reg[3], (int) $reg[1]), 'day');
	}

	return dol_escape_htmltag($value);
}


/*
 * View
 */

$form = new Form($db);
$header = $flow->header;
$isopen = $flow->isOpen();
$caneditlines = $permissiontosetproduct && $isopen && $flow->vendorId() > 0;
$blockers = $flow->loadError === '' ? $flow->importBlockers() : array();

llxHeader('', $langs->trans("EInvoiceReceivedFlow"), '', '', 0, 0, array('/einvoicing/js/document_flow.js'), array('/einvoicing/css/document_flow.css'), '', 'mod-einvoicing page-document_flow');

// What the script needs, given to it by the DOM: the script holds no PHP
$screenattributes = array(
	'ajax-url' => dol_buildpath('/einvoicing/ajax/flow_choice.php', 1),
	'token' => newToken(),
	'id' => (string) ((int) $object->id),
	'msg-undo' => $langs->transnoentitiesnoconv("Undo"),
	'msg-error' => $langs->transnoentitiesnoconv("Error"),
	'msg-retry' => $langs->transnoentitiesnoconv("EInvoiceRetry"),
	'msg-noresult' => $langs->transnoentitiesnoconv("NoRecordFound"),
	'msg-search' => $langs->transnoentitiesnoconv("EInvoiceTypeToSearch"),
	'msg-search-buyref' => $langs->transnoentitiesnoconv("EInvoiceBuyRefSearch"),
	'msg-blocked' => $langs->transnoentitiesnoconv("EInvoiceImportBlocked"),
);
print '<div id="flowscreen" class="hidden"';
foreach ($screenattributes as $attribute => $value) {
	print ' data-'.$attribute.'="'.dol_escape_htmltag($value).'"';
}
print '></div>';

$head = documentPrepareHead($object);
print dol_get_fiche_head($head, 'flow', $langs->trans("Document"), -1, $object->picto, 0, '', '', 0, '', 1);

// Banner: the number of the invoice as its reference, the vendor under it, the status on the right
$documentno = trim((string) ($header['documentno'] ?? ''));
$object->ref = ($documentno !== '' ? $documentno : (string) $object->flow_id);
$typecodes = array(380 => 'InvoiceStandard', 381 => 'InvoiceAvoir', 384 => 'InvoiceReplacement', 386 => 'InvoiceDeposit');
$typecode = (string) ($header['documenttypecode'] ?? '');
$morehtmlref = '<div class="refidno">';
if ($typecode !== '') {
	$morehtmlref .= '<span class="opacitymedium">'.(isset($typecodes[(int) $typecode]) ? $langs->trans($typecodes[(int) $typecode]) : $langs->trans("Type").' '.dol_escape_htmltag($typecode)).'</span><br>';
}
if (!empty($header)) {
	$morehtmlref .= img_picto('', 'company', 'class="pictofixedwidth"');
	if (is_object($flow->vendor)) {
		$morehtmlref .= $flow->vendor->getNomUrl(0, 'supplier');
		if ($flow->vendorChosen) {
			$morehtmlref .= ' <span class="opacitymedium small">('.$langs->trans("EInvoiceVendorChosenForThisInvoiceShort").')</span>';
		}
	} elseif ($flow->vendorLookup['res'] < 0) {
		$morehtmlref .= '<span class="warning">'.dol_escape_htmltag((string) $flow->vendorLookup['message']).'</span>';
	} elseif (getDolGlobalInt('EINVOICING_THIRDPARTIES_AUTO_GENERATION')) {
		$morehtmlref .= dol_escape_htmltag((string) ($header['sellername'] ?? '')).' <span class="opacitymedium small">('.$langs->trans("EInvoiceVendorWillBeCreatedShort").')</span>';
	} else {
		$morehtmlref .= '<span class="warning">'.img_warning('', 'class="paddingright"').$langs->transnoentitiesnoconv("EInvoiceVendorNotFoundShort", dol_escape_htmltag((string) ($header['sellername'] ?? ''))).'</span>';
	}
	if ($permissiontosetvendor && $isopen) {
		$morehtmlref .= ' <button type="button" class="flowcellbtn classfortooltip" id="flowvendoredit" title="'.ReceivedInvoiceFlow::tooltip($langs->transnoentitiesnoconv("EInvoiceChangeVendor")).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv("EInvoiceChangeVendor")).'">'.img_picto('', 'edit').'</button>';
	}
	// What the import writes in the buying prices of this vendor, for all its invoices
	if ($flow->vendorId() > 0 && $permissiontocreateproduct && $isopen) {
		$vendorrule = BuyPriceRules::vendorRule($db, $flow->vendorId());
		$hasrule = ($vendorrule[BuyPriceRules::LEARN] !== null || $vendorrule[BuyPriceRules::PRICE] !== null);
		$rulehelp = $langs->transnoentitiesnoconv("EInvoiceVendorRuleButton").' - '.$langs->transnoentitiesnoconv("EInvoiceVendorRuleSummary",
			$langs->transnoentitiesnoconv(BuyPriceRules::vendorDecision($db, $flow->vendorId(), BuyPriceRules::LEARN) ? "Yes" : "No"),
			$langs->transnoentitiesnoconv(BuyPriceRules::vendorDecision($db, $flow->vendorId(), BuyPriceRules::PRICE) ? "Yes" : "No"));
		$morehtmlref .= ' <button type="button" class="flowcellbtn classfortooltip'.($hasrule ? ' flowruleset' : '').'" id="flowrulesedit" title="'.ReceivedInvoiceFlow::tooltip($rulehelp).'" aria-label="'.dol_escape_htmltag($rulehelp).'"><span class="fa fa-tags'.($hasrule ? '' : ' opacitymedium').'"></span></button>';
	}
	$sellerids = array();
	$docsiren = ReceivedInvoiceVendor::documentSiren($header);
	$docvat = ReceivedInvoiceVendor::documentVat($header);
	if ($docsiren !== '') {
		$sellerids[] = $langs->trans("ProfId1Short").' '.$docsiren;
	}
	if ($docvat !== '') {
		$sellerids[] = $langs->trans("VATIntraShort").' '.$docvat;
	}
	if (!empty($sellerids)) {
		$morehtmlref .= '<br><span class="opacitymedium small">'.$langs->trans("EInvoiceOnTheInvoice").' '.dol_escape_htmltag(trim((string) ($header['sellername'] ?? '')).' - '.implode(', ', $sellerids)).'</span>';
	}
}
$morehtmlref .= '</div>';
$linkback = '<a href="'.dol_buildpath('/einvoicing/document_list.php', 1).'?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
$morehtmlstatus = Document::processingStatusBadge((string) $object->processing_status);
// The banner prints the ref as HTML: the number written in the invoice is shown as text
$bannerref = $object->ref;
$object->ref = dol_escape_htmltag($bannerref);
dol_banner_tab($object, 'id', $linkback, 1, 'rowid', 'ref', $morehtmlref, '', 0, '', $morehtmlstatus);
$object->ref = $bannerref;

print '<div class="fichecenter">';

// Left: dates and how the processing went
print '<div class="fichehalfleft">';
print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';
if (!empty($header)) {
	print '<tr><td class="titlefield">'.$langs->trans("DateInvoice").'</td><td>'.einvoicingFlowDate($header['documentdate'] ?? '').'</td></tr>';
	if (!empty($header['paymentDueDate'])) {
		print '<tr><td>'.$langs->trans("DateMaxPayment").'</td><td>'.einvoicingFlowDate($header['paymentDueDate']).'</td></tr>';
	}
	if (!empty($header['paymentTermsText'])) {
		print '<tr><td>'.$langs->trans("PaymentConditions").'</td><td>'.dol_escape_htmltag((string) $header['paymentTermsText']).'</td></tr>';
	}
}
print '<tr><td class="titlefield">'.$langs->trans("EInvoiceReceivedOn").'</td><td>'.dol_print_date($object->submittedat, 'dayhour', 'tzuser').'</td></tr>';
if ((int) $object->nb_attempts > 0) {
	print '<tr><td>'.$langs->trans("EInvoiceProcessingAttempts").'</td><td>'.((int) $object->nb_attempts);
	if (!empty($object->date_lastattempt)) {
		print ' <span class="opacitymedium">- '.dol_print_date($object->date_lastattempt, 'dayhour', 'tzuser').'</span>';
	}
	print '</td></tr>';
}
print '</table>';
print '</div>';

// Right: what the invoice amounts to, and the documents received
print '<div class="fichehalfright">';
print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';
if (!empty($header)) {
	$currency = (string) ($header['invoiceCurrency'] ?? '');
	if (!preg_match('/^[A-Z]{3}$/', $currency)) {
		$currency = '';	// Printed as is by price(): only an ISO 4217 code
	}
	print '<tr><td class="titlefield">'.$langs->trans("AmountHT").'</td><td class="nowraponall flowamount">'.price((float) ($header['taxBasisTotalAmount'] ?? 0), 0, $langs, 1, -1, -1, $currency).'</td></tr>';
	print '<tr><td>'.$langs->trans("AmountVAT").'</td><td class="nowraponall flowamount">'.price((float) ($header['taxTotalAmount'] ?? 0), 0, $langs, 1, -1, -1, $currency).'</td></tr>';
	print '<tr><td>'.$langs->trans("AmountTTC").'</td><td class="nowraponall flowamount"><b>'.price((float) ($header['grandTotalAmount'] ?? 0), 0, $langs, 1, -1, -1, $currency).'</b></td></tr>';
}
$storedfiles = $flow->storedFiles();
if (!empty($storedfiles) || $flow->xml !== '') {
	$doclabels = array('ReadableView' => 'EInvoiceFlowDocReadableView', 'Original' => 'EInvoiceFlowDocOriginal', 'Converted' => 'EInvoiceFlowDocConverted', 'Metadata' => 'EInvoiceFlowDocMetadata');
	$links = array();
	$canpreview = ($conf->browser->layout != 'phone' || getDolGlobalString('MAIN_SHOW_PREVIEW_PICTO_EVEN_ON_PHONE')) && !empty($conf->use_javascript_ajax);
	foreach (array_keys($doclabels) as $doctype) {
		foreach ($storedfiles as $storedfile) {
			$filename = (string) $storedfile['name'];
			if (preg_replace('/\..*$/', '', $filename) !== $doctype) {
				continue;
			}
			$url = $selfurl.'&getfile='.urlencode($filename);
			$label = $langs->trans($doclabels[$doctype]);
			$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
			// As the core shows an attached file: its name opens or downloads it, a magnifier previews it
			$link = '<span class="nowraponall"><a href="'.dol_escape_htmltag($url).'" target="_blank" rel="noopener noreferrer">'.img_mime($filename, '', 'pictofixedwidth'.(in_array($extension, array('pdf', 'xml'), true) ? ' flowmime'.$extension : '')).$label.'</a>';
			if ($canpreview && in_array($extension, array('pdf', 'xml', 'json'), true)) {
				$previewurl = ($extension == 'pdf') ? $url : $url.'&preview=1';
				$link .= ' <a class="pictopreview documentpreview" href="'.dol_escape_htmltag($previewurl).'" mime="'.($extension == 'pdf' ? 'application/pdf' : 'text/html').'" data-title="'.dol_escape_htmltag($label).'" target="_blank" rel="noopener noreferrer">'.img_picto($langs->trans("Preview"), 'search-plus', 'class="pictofixedwidth"').'</a>';
			}
			$links[] = $link.'</span>';
		}
	}
	// The XML the import reads, when it is none of the files above (extracted from a Factur-X PDF)
	$xmlisstored = false;
	foreach ($storedfiles as $storedfile) {
		if (preg_match('/\.xml$/i', (string) $storedfile['name']) && trim((string) file_get_contents((string) $storedfile['fullname'])) === trim($flow->xml)) {
			$xmlisstored = true;
		}
	}
	if ($flow->xml !== '' && !$xmlisstored) {
		$xmlurl = $selfurl.'&showxml=1';
		$link = '<span class="nowraponall"><a href="'.dol_escape_htmltag($xmlurl).'" target="_blank" rel="noopener noreferrer">'.img_mime('invoice.xml', '', 'pictofixedwidth flowmimexml').$langs->trans("EInvoiceFlowXml").'</a>';
		if ($canpreview) {
			$link .= ' <a class="pictopreview documentpreview" href="'.dol_escape_htmltag($xmlurl).'" mime="text/html" data-title="'.dol_escape_htmltag($langs->trans("EInvoiceFlowXml")).'" target="_blank" rel="noopener noreferrer">'.img_picto($langs->trans("Preview"), 'search-plus', 'class="pictofixedwidth"').'</a>';
		}
		$links[] = $link.'</span>';
	}
	print '<tr><td class="titlefield">'.$langs->trans("EInvoiceFlowReceivedDocuments").'</td><td>'.implode(' &nbsp; ', $links).'</td></tr>';
}
print '</table>';
print '</div>';

print '</div>';
print '<div class="clearboth"></div>';
print dol_get_fiche_end();

// What went wrong last time, and what can be done about it
if ((string) $object->processing_message !== '') {
	$iserror = ($object->processing_status == Document::PROCESSING_ERROR);
	print '<div class="'.($iserror ? 'error' : 'info').'">'.($iserror ? '<b>'.$langs->trans("EInvoiceLastImportAttempt").'</b> ' : '').dol_escape_htmltag((string) $object->processing_message);
	if (is_array($importresult) && $importresult['res'] < 0) {
		foreach ($importresult['actions'] as $tmpaction) {
			if (!empty($tmpaction['action'])) {
				print '<br>'.$tmpaction['action'];
			}
		}
	}
	print '</div>';
}
if ($flow->loadError !== '') {
	print '<div class="warning">'.dol_escape_htmltag($flow->loadError).'</div>';
}
$existinginvoice = $flow->existingInvoice();
if ($existinginvoice) {
	print '<div class="warning">'.$langs->transnoentitiesnoconv("EInvoiceFlowAlreadyImportedAs", $existinginvoice->getNomUrl(1)).'</div>';
}

// The single action of the screen. Greyed, saying why, while the import would stop for sure.
print '<div class="tabsAction" id="flowactions">';
if ($isopen) {
	$blocked = !empty($blockers);
	if ($canimport) {
		print '<form method="POST" action="'.$selfurl.'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="import">';
		print '<button type="submit" id="flowimport" class="butAction'.($blocked ? ' butActionRefused' : '').'"'.($blocked ? ' disabled' : '');
		print ' title="'.dol_escape_htmltag($blocked ? $langs->transnoentitiesnoconv("EInvoiceImportBlocked").' '.implode(' ', $blockers) : '').'">'.$langs->trans("EInvoiceImportFlow").'</button>';
		print '</form>';
		// Under the button, what the screen does not say already: the lines without product have their badge
		$shownblockers = $flow->loadError === '' ? $flow->importBlockers(false) : array();
		print '<div id="flowblockers" class="opacitymedium small'.(empty($shownblockers) ? ' hidden' : '').'">'.dol_escape_htmltag(implode(' ', $shownblockers)).'</div>';
	} else {
		print '<span class="butActionRefused classfortooltip" title="'.dol_escape_htmltag($langs->trans("NotEnoughPermissions")).'">'.$langs->trans("EInvoiceImportFlow").'</span>';
	}
}
print '</div>';

// Lines
if (!empty($flow->lines)) {
	$nbmissing = 0;
	foreach (array_keys($flow->lines) as $key) {
		if ($flow->lineMatch($key)['res'] <= 0) {
			$nbmissing++;
		}
	}
	$titleextra = ($flow->vendorId() > 0) ? ' <span id="flowmissing" class="badge badge-warning'.($nbmissing > 0 ? '' : ' hidden').'">'.$langs->trans("EInvoiceNbLinesWithoutProduct", $nbmissing).'</span>' : '';
	// Actions on the lines picked, in the title as on the lists of the core: their place is kept while
	// no line is picked, so picking one moves nothing on the screen
	$massbar = '';
	if ($caneditlines) {
		$massbar .= '<div class="flowmassbar flowmassidle" id="flowmassbar">';
		$massbar .= '<span id="flowlinesnb" class="opacitymedium">'.$langs->trans("EInvoiceNbLinesSelected", '<b>0</b>').'</span>';
		$massbar .= '<select id="flowmassaction" class="flat minwidth200 valignmiddle alignstart" aria-label="'.dol_escape_htmltag($langs->trans("Action")).'">';
		$massbar .= '<option value="">-- '.$langs->trans("SelectAction").' --</option>';
		$massbar .= '<option value="massassign">'.$langs->trans("EInvoiceMassAssign").'</option>';
		if ($permissiontocreateproduct) {
			$massbar .= '<option value="masscreate">'.$langs->trans("EInvoiceMassCreate").'</option>';
		}
		$massbar .= '<option value="massunset">'.$langs->trans("EInvoiceMassUnset").'</option>';
		if ($permissiontocreateproduct) {
			$massbar .= '<option value="massbuyall">'.$langs->trans("EInvoiceBuyMassAll").'</option>';
			$massbar .= '<option value="massbuynone">'.$langs->trans("EInvoiceBuyMassNone").'</option>';
		}
		$massbar .= '</select>';
		$massbar .= '<input type="button" class="button smallpaddingimp" id="flowmassconfirm" value="'.dol_escape_htmltag($langs->trans("Confirm")).'" disabled>';
		if (!empty($conf->use_javascript_ajax)) {
			$massbar .= ajax_combobox('flowmassaction');
		}
		$massbar .= '</div>';
	}
	print load_fiche_titre($langs->trans("EInvoiceFlowLines", count($flow->lines)).$titleextra, '', '', 0, '', '', $massbar);

	print '<form method="POST" action="'.$selfurl.'" id="flowlinesform">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="" id="flowlinesaction">';

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent" id="flowlines">';
	print '<tr class="liste_titre">';
	if ($caneditlines) {
		print '<th class="width25 center"><input type="checkbox" id="flowlinesall" aria-label="'.dol_escape_htmltag($langs->trans("SelectAll")).'"></th>';
	}
	print '<th class="width25 opacitymedium" title="'.dol_escape_htmltag($langs->trans("Line")).'">#</th>';
	print '<th>'.$langs->trans("VendorProductRef").'</th>';
	print '<th>'.$langs->trans("Label").'</th>';
	print '<th class="right">'.$langs->trans("Qty").'</th>';
	print '<th class="right">'.$langs->trans("PriceUHT").'</th>';
	print '<th class="right">'.$langs->trans("VATRate").'</th>';
	print '<th class="right">'.$langs->trans("TotalHT").'</th>';
	print '<th class="minwidth300">'.$langs->trans("DolibarrProduct").'</th>';
	print '</tr>';

	foreach ($flow->lines as $key => $line) {
		$unitprice = method_exists($flow->protocol, 'resolveLineUnitPrice') ? (float) $flow->protocol->resolveLineUnitPrice($line) : (float) ($line['netpriceamount'] ?? 0);
		$reffourn = trim((string) ($line['prodsellerid'] ?? ''));
		$label = trim((string) ($line['prodname'] ?? ''));
		print '<tr class="oddeven flowline" data-line="'.$key.'" data-ref="'.dol_escape_htmltag($reffourn).'" data-label="'.dol_escape_htmltag($label).'" data-vat="'.price2num((float) ($line['rateApplicablePercent'] ?? 0)).'">';
		if ($caneditlines) {
			print '<td class="center"><input type="checkbox" class="flowlinecheck" name="lines[]" value="'.$key.'" aria-label="'.dol_escape_htmltag($label).'"></td>';
		}
		print '<td class="opacitymedium small">'.dol_escape_htmltag((string) ($line['lineid'] ?? '')).'</td>';
		print '<td class="flowrefcell" data-line="'.$key.'">'.$flow->renderRefCell($key, $permissiontosetproduct && $permissiontocreateproduct).'</td>';
		print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($label).'">'.dol_escape_htmltag($label).'</td>';
		print '<td class="right nowraponall">'.dol_escape_htmltag((string) ($line['billedquantity'] ?? '')).' '.dol_escape_htmltag((string) ($line['billedquantityunitcode'] ?? '')).'</td>';
		print '<td class="right nowraponall">'.price($unitprice).'</td>';
		print '<td class="right nowraponall">'.price((float) ($line['rateApplicablePercent'] ?? 0)).'%</td>';
		print '<td class="right nowraponall">'.price((float) ($line['lineTotalAmount'] ?? 0)).'</td>';
		print '<td class="flowproductcell" data-line="'.$key.'">'.$flow->renderProductCell($key, $permissiontosetproduct, $permissiontocreateproduct).'</td>';
		print '</tr>';
	}
	print '</table>';
	print '</div>';

	// Give the lines picked a product: the product, and whether to remember it for the vendor
	if ($caneditlines) {
		print '<dialog id="flowassigndialog" class="flowdialog" aria-labelledby="flowassigntitle">';
		print '<div class="flowdialogtitle" id="flowassigntitle">'.$langs->trans("EInvoiceMassAssign").'</div>';
		print '<p class="opacitymedium flowdialogcount"></p>';
		print '<div class="flowpicker" data-kind="product" data-name="productid">';
		print '<input type="text" class="flat minwidth300 flowpickerinput" autocomplete="off" role="combobox" aria-expanded="false" aria-label="'.dol_escape_htmltag($langs->trans("Product")).'" placeholder="'.dol_escape_htmltag($langs->trans("EInvoiceTypeToSearch")).'">';
		print '<input type="hidden" name="productid" value="">';
		print '<ul class="flowpickerlist" role="listbox" hidden></ul>';
		print '</div>';
		if ($permissiontocreateproduct) {
			print '<label class="flowremember"><input type="checkbox" name="remember" value="1"> '.$langs->transnoentitiesnoconv("EInvoiceRememberForVendorShort", dol_escape_htmltag($flow->vendor->name)).'</label>';
			print '<div class="small opacitymedium">'.$langs->trans("EInvoiceRememberForVendorHelp").'</div>';
		}
		print '<div class="flowdialogbuttons">';
		print '<button type="button" class="button button-cancel flowdialogcancel">'.$langs->trans("Cancel").'</button>';
		print '<button type="button" class="button flowdialogsubmit" data-action="massassign">'.$langs->trans("EInvoiceAssign").'</button>';
		print '</div>';
		print '</dialog>';

		// Create a product for each line picked, its fields filled from the line
		if ($permissiontocreateproduct) {
			print '<dialog id="flowcreatedialog" class="flowdialog" aria-labelledby="flowcreatetitle">';
			print '<div class="flowdialogtitle" id="flowcreatetitle">'.$langs->trans("EInvoiceMassCreate").'</div>';
			print '<p class="opacitymedium">'.$langs->trans("EInvoiceMassCreateHelp").'</p>';
			print '<table class="noborder centpercent">';
			print '<tr class="liste_titre"><th>'.$langs->trans("Line").'</th><th>'.$langs->trans("Type").'</th><th>'.$langs->trans("Ref").'</th><th>'.$langs->trans("Label").'</th></tr>';
			foreach ($flow->lines as $key => $line) {
				$reffourn = trim((string) ($line['prodsellerid'] ?? ''));
				print '<tr class="flowcreaterow hidden" data-line="'.$key.'">';
				print '<td>'.dol_escape_htmltag((string) ($line['lineid'] ?? '')).'</td>';
				print '<td><select name="newtype['.$key.']" class="flat" disabled><option value="0">'.$langs->trans("Product").'</option><option value="1">'.$langs->trans("Service").'</option></select></td>';
				// The reference the import would give it, else one made from the label
				$labelref = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', dol_string_unaccent(trim((string) ($line['prodname'] ?? '')))), '-'));
				$newref = ($reffourn !== '') ? 'EI-'.dol_sanitizeFileName($reffourn) : ($labelref !== '' ? 'EI-'.dol_substr($labelref, 0, 40) : '');
				print '<td><input type="text" name="newref['.$key.']" class="flat minwidth150" maxlength="128" disabled value="'.dol_escape_htmltag(dol_substr($newref, 0, 128)).'"></td>';
				print '<td><input type="text" name="newlabel['.$key.']" class="flat minwidth250" maxlength="255" disabled value="'.dol_escape_htmltag(dol_substr(trim((string) ($line['prodname'] ?? '')), 0, 255)).'"></td>';
				print '</tr>';
			}
			print '</table>';
			print '<div class="flowdialogbuttons">';
			print '<button type="button" class="button button-cancel flowdialogcancel">'.$langs->trans("Cancel").'</button>';
			print '<button type="button" class="button flowdialogsubmit" data-action="masscreate">'.$langs->trans("EInvoiceCreateProducts").'</button>';
			print '</div>';
			print '</dialog>';
		}
	}
	print '</form>';
}

// What the import writes in the buying prices of the vendor, for all its invoices: as the setup says, or
// its own rule
if ($flow->vendorId() > 0 && $permissiontocreateproduct && $isopen) {
	$vendorrule = BuyPriceRules::vendorRule($db, $flow->vendorId());
	print '<dialog id="flowrulesdialog" class="flowdialog" aria-labelledby="flowrulestitle">';
	print '<div class="flowdialogtitle" id="flowrulestitle">'.$langs->transnoentitiesnoconv("EInvoiceVendorRuleTitle", dol_escape_htmltag($flow->vendor->name)).'</div>';
	print '<p class="opacitymedium">'.$langs->trans("EInvoiceVendorRuleHelp").'</p>';
	print '<table class="noborder centpercent flowrulestable">';
	foreach (array(BuyPriceRules::LEARN => 'EInvoiceVendorRuleLearn', BuyPriceRules::PRICE => 'EInvoiceVendorRulePrice') as $what => $labelkey) {
		$current = $vendorrule[$what];
		$setuplabel = $langs->transnoentitiesnoconv("EInvoiceVendorRuleAsSetup", $langs->transnoentitiesnoconv(BuyPriceRules::setupDecision($what) ? "Yes" : "No"));
		print '<tr class="oddeven"><td><label for="flowrule'.$what.'">'.$langs->trans($labelkey).'</label>';
		print '<div class="small opacitymedium">'.$langs->trans($labelkey.'Help').'</div></td>';
		print '<td class="right"><select id="flowrule'.$what.'" name="'.$what.'" class="flat minwidth200">';
		print '<option value=""'.($current === null ? ' selected' : '').'>'.dol_escape_htmltag($setuplabel).'</option>';
		print '<option value="1"'.($current === 1 ? ' selected' : '').'>'.$langs->trans("Yes").'</option>';
		print '<option value="0"'.($current === 0 ? ' selected' : '').'>'.$langs->trans("No").'</option>';
		print '</select></td></tr>';
	}
	print '</table>';
	print '<div class="small opacitymedium paddingtop">'.$langs->trans("EInvoiceVendorRuleLinesHelp").'</div>';
	print '<div class="flowdialogbuttons">';
	print '<button type="button" class="button button-cancel flowdialogcancel">'.$langs->trans("Cancel").'</button>';
	print '<button type="button" class="button" id="flowrulessubmit">'.$langs->trans("Save").'</button>';
	print '</div>';
	print '</dialog>';
}

// Choose the vendor: the thirdparties that look like it first, any other one by a search
if (!empty($header) && $permissiontosetvendor && $isopen) {
	$vendorhelper = new ReceivedInvoiceVendor($db);
	// The current vendor is not one to choose
	$candidates = array_values(array_filter($vendorhelper->findCandidates($header), function ($candidate) use ($flow) {
		return $candidate['id'] != $flow->vendorId();
	}));
	print '<dialog id="flowvendordialog" class="flowdialog" aria-labelledby="flowvendortitle">';
	print '<div class="flowdialogtitle" id="flowvendortitle">'.$langs->trans("EInvoiceChangeVendor").'</div>';
	if ($flow->vendorFoundId > 0) {
		print '<p class="opacitymedium">'.$langs->trans("EInvoiceChangeVendorForThisInvoice").'</p>';
	} elseif (ReceivedInvoiceVendor::documentSiren($header) === '' && ReceivedInvoiceVendor::documentVat($header) === '') {
		$sellerAddress = trim((string) ($header['sellerCommunicationUri'] ?? ''));
		if ($sellerAddress !== '') {
			print '<p class="opacitymedium">'.$langs->transnoentitiesnoconv("EInvoiceVendorWithoutIdentifierAddress", dol_escape_htmltag($sellerAddress)).'</p>';
		} else {
			print '<p class="opacitymedium">'.$langs->trans("EInvoiceVendorWithoutIdentifier").'</p>';
		}
	} else {
		print '<p class="opacitymedium">'.$langs->trans("EInvoiceVendorWillBeCompleted").'</p>';
	}
	if (!empty($candidates)) {
		print '<div class="small opacitymedium paddingbottom">'.$langs->trans("EInvoiceVendorLookalikes").'</div>';
		print '<ul class="flowcandidates">';
		foreach ($candidates as $candidate) {
			$blocked = ($candidate['blocked'] !== '');
			$detail = trim(implode(' - ', array_filter(array($candidate['idprof1'], trim($candidate['zip'].' '.$candidate['town'])))));
			print '<li class="'.($blocked ? 'opacitymedium' : '').'">';
			print '<label><input type="radio" name="flowvendorpick" value="'.$candidate['id'].'"'.($blocked ? ' disabled' : '').'> <b>'.dol_escape_htmltag($candidate['name']).'</b>';
			if ($detail !== '') {
				print ' <span class="opacitymedium small">'.dol_escape_htmltag($detail).'</span>';
			}
			if ($blocked) {
				print ' <span class="small">('.$langs->trans($candidate['blocked']).')</span>';
			}
			print '</label></li>';
		}
		print '</ul>';
	}
	print '<div class="small opacitymedium paddingtop">'.$langs->trans("EInvoiceVendorSearchOther").'</div>';
	print '<div class="flowpicker" data-kind="thirdparty" data-name="flowvendorsearch">';
	print '<input type="text" class="flat minwidth300 flowpickerinput" autocomplete="off" role="combobox" aria-expanded="false" aria-label="'.dol_escape_htmltag($langs->trans("ThirdParty")).'" placeholder="'.dol_escape_htmltag($langs->trans("EInvoiceTypeToSearch")).'">';
	print '<input type="hidden" name="flowvendorsearch" value="">';
	print '<ul class="flowpickerlist" role="listbox" hidden></ul>';
	print '</div>';

	// A new thirdparty, its card filled with what the document says
	$address = implode("\n", array_filter(array((string) ($header['sellerlineone'] ?? ''), (string) ($header['sellerlinetwo'] ?? ''), (string) ($header['sellerlinethree'] ?? ''))));
	$countryid = 0;
	if (!empty($header['sellercountry'])) {
		$resqlcountry = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."c_country WHERE code = '".$db->escape((string) $header['sellercountry'])."'");
		$objcountry = $resqlcountry ? $db->fetch_object($resqlcountry) : null;
		$countryid = $objcountry ? (int) $objcountry->rowid : 0;
	}
	$createparams = array_filter(array(
		'action' => 'create',
		'type' => 'f',
		'fournisseur' => 1,
		'name' => (string) ($header['sellername'] ?? ''),
		'name_alias' => (string) ($header['sellerTradingName'] ?? ''),
		'address' => $address,
		'zipcode' => (string) ($header['sellerpostcode'] ?? ''),
		'town' => (string) ($header['sellercity'] ?? ''),
		'email' => (string) ($header['sellercontactemailaddr'] ?? ''),
		'idprof1' => ReceivedInvoiceVendor::documentSiren($header),
		'tva_intra' => ReceivedInvoiceVendor::documentVat($header),
		'country_id' => $countryid,
		'backtopage' => $selfurl,
	), function ($value) {
		return $value !== '' && $value !== 0;
	});
	print '<div class="flowdialogbuttons">';
	print '<a class="butActionSmall flowdialogsecondary" href="'.DOL_URL_ROOT.'/societe/card.php?'.dol_escape_htmltag(http_build_query($createparams)).'">'.img_picto('', 'add', 'class="pictofixedwidth"').$langs->trans("EInvoiceCreateVendor").'</a>';
	print '<span>';
	print '<button type="button" class="button button-cancel flowdialogcancel">'.$langs->trans("Cancel").'</button>';
	print '<button type="button" class="button" id="flowvendorsubmit">'.$langs->trans("EInvoiceAttachVendor").'</button>';
	print '</span>';
	print '</div>';
	print '</dialog>';
}

// End of page
llxFooter();
$db->close();
