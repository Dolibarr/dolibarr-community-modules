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
include_once __DIR__.'/lib/einvoicing_document.lib.php';
include_once __DIR__.'/lib/xmlhighlight.lib.php';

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
$journalprovider = is_object($provider) ? (string) preg_replace('/ViaPartner$/', '', (string) $provider->providerName) : '';
$canimport = $permissiontoimport && is_object($provider) && $provider->supportsReceptionJournal() && $journalprovider == $object->provider
	&& in_array((string) $object->processing_status, array(Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_ERROR), true);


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

$importresult = null;
if ($action == 'import' && $canimport) {
	$importresult = $provider->processJournalFlow((int) $object->id);
	if ($importresult['res'] > 0) {
		if ($importresult['elementId'] > 0) {
			setEventMessages($langs->trans("EInvoiceFlowImported"), null, 'mesgs');
			header("Location: ".DOL_URL_ROOT.'/fourn/facture/card.php?id='.((int) $importresult['elementId']));
			exit;
		}
		setEventMessages($langs->trans("EInvoiceFlowImported"), null, 'mesgs');
		header("Location: ".dol_buildpath('/einvoicing/document_card.php', 1).'?id='.((int) $object->id));
		exit;
	}
	if ($importresult['res'] == 0) {
		setEventMessages($importresult['message'], null, 'warnings');
	} else {
		setEventMessages($langs->trans("EInvoiceFlowImportFailed"), null, 'errors');
	}
	// The record changed (status, message, attempts): read it again for the view
	$object->fetch($object->id);
	$canimport = in_array((string) $object->processing_status, array(Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_ERROR), true);
}


/*
 * Read the stored documents (nothing is asked to the access point)
 */

$storeddir = Document::flowStorageDir((string) $object->provider, (string) $object->flow_id);
$storedfiles = ($storeddir !== '' && is_dir($storeddir)) ? dol_dir_list($storeddir, 'files', 0, '', array('^manifest\.json$')) : array();

$xmlData = '';
$protocol = null;
$parsedHeader = array();
$parsedLines = array();
$loaderror = '';
if ($object->processing_status == Document::PROCESSING_DOCS_PENDING) {
	$loaderror = $langs->trans("EInvoiceFlowDocumentsNotAvailable");
} elseif (empty($storedfiles)) {
	$loaderror = $langs->trans("EInvoiceFlowNoStoredDocument");
} elseif (!is_object($provider) || $journalprovider != $object->provider) {
	$loaderror = $langs->trans("EInvoiceFlowOfAnotherAccessPoint", dol_escape_htmltag((string) $object->provider));
} else {
	try {
		$xmlData = (string) $provider->fetchFlowXml((string) $object->flow_id, false);
	} catch (Exception $e) {
		$loaderror = $langs->trans("FailedToGetFlowContent", dol_escape_htmltag((string) $object->flow_id)).' - '.dol_escape_htmltag($e->getMessage());
	}
	if ($loaderror === '') {
		$protocolManager = new ProtocolManager($db);
		$detectedProtocol = ($xmlData === '') ? '' : $protocolManager->detectProtocolFromContent($xmlData);
		$protocol = empty($detectedProtocol) ? null : $protocolManager->getProtocol($detectedProtocol);
		if (!is_object($protocol)) {
			$loaderror = $langs->trans("FailedToDetectProtocolOfFlow", dol_escape_htmltag((string) $object->flow_id));
		} else {
			try {
				$parsedHeader = $protocol->parseInvoiceHeader($xmlData);
				$parsedLines = $protocol->parseInvoiceLines($xmlData);
			} catch (Exception $e) {
				$loaderror = $langs->trans("FailedToParseFlowContent", dol_escape_htmltag((string) $object->flow_id)).' - '.dol_escape_htmltag($e->getMessage());
			}
		}
	}
}


/*
 * What the import would do, read only
 */

// The lookups come from the CommonProtocol trait, used by the protocols able to import an invoice.
'@phan-var-force ?CIIProtocol $protocol';
/** @var ?CIIProtocol $protocol */
$vendor = null;
$vendorlookup = array('res' => 0, 'message' => '');
if (!empty($parsedHeader) && is_object($protocol) && method_exists($protocol, 'findThirdpartyFromEInvoiceSeller')) {
	$vendorlookup = $protocol->findThirdpartyFromEInvoiceSeller($parsedHeader);
	if ($vendorlookup['res'] > 0) {
		$vendor = new Societe($db);
		if ($vendor->fetch((int) $vendorlookup['res']) <= 0) {
			$vendor = null;
		}
	}
}
$socid = is_object($vendor) ? (int) $vendor->id : 0;

// An invoice of that vendor already holding that number: the import links it to the document received,
// or stops when its amount is another one. Asked to the protocol, the way the import does.
$existinginvoice = null;
$importblocker = '';
if ($socid > 0 && is_object($protocol) && method_exists($protocol, 'findAlreadyImportedInvoice')) {
	$existingid = $protocol->findAlreadyImportedInvoice($parsedHeader, $socid);
	if ($existingid > 0) {
		$existinginvoice = new FactureFournisseur($db);
		if ($existinginvoice->fetch($existingid) <= 0) {
			$existinginvoice = null;
		}
	} elseif ($existingid < 0) {
		$documentno = (string) ($parsedHeader['documentno'] ?? '');
		$conflicting = ($existingid == -3) ? SupplierInvoiceHelper::conflictingInvoiceByRef($documentno, $socid) : null;
		$conflictinginvoice = new FactureFournisseur($db);
		if ($conflicting && $conflictinginvoice->fetch((int) $conflicting['id']) > 0) {
			$announcedttc = SupplierInvoiceHelper::announcedTotalTtc($parsedHeader) ?? 0.0;
			$importblocker = $langs->transnoentitiesnoconv("EInvoiceFlowSameNumberOtherAmount", $conflictinginvoice->getNomUrl(1), price($conflicting['total_ttc']), price($announcedttc));
		} else {
			$importblocker = dol_escape_htmltag(SupplierInvoiceHelper::refLookupErrorMessage($existingid, $documentno, 'while checking whether it was already imported'));
		}
	}
}

$matchresults = array();
$nblinesnotfound = 0;
foreach ($parsedLines as $idx => $parsedLine) {
	$parsedLine['supplierId'] = $socid;
	$parsedLine['businessProcessId'] = (string) ($parsedHeader['businessProcessId'] ?? '');
	$matchresults[$idx] = ($socid > 0 && is_object($protocol)) ? $protocol->findProductFromEinvoiceLine($parsedLine) : array('res' => 0, 'message' => '');
	if ($matchresults[$idx]['res'] <= 0) {
		$nblinesnotfound++;
	}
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
$title = $langs->trans("EInvoiceReceivedFlow");

llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-einvoicing page-document_flow');

$head = documentPrepareHead($object);
print dol_get_fiche_head($head, 'flow', $langs->trans("Document"), -1, $object->picto, 0, '', '', 0, '', 1);

$linkback = '<a href="'.dol_buildpath('/einvoicing/document_list.php', 1).'?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($object, 'id', $linkback, 1, 'rowid', 'ref', '<div class="refidno"></div>');

print '<div class="fichecenter">';
print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';

print '<tr><td class="titlefield">'.$langs->trans("EInvoiceProcessingStatus").'</td><td>';
print Document::processingStatusBadge((string) $object->processing_status);
if ((int) $object->nb_attempts > 0) {
	print ' <span class="opacitymedium">'.$langs->trans("EInvoiceProcessingAttempts").': '.((int) $object->nb_attempts);
	if (!empty($object->date_lastattempt)) {
		print ' - '.dol_print_date($object->date_lastattempt, 'dayhour', 'tzuser');
	}
	print '</span>';
}
print '</td></tr>';
if ((string) $object->processing_message !== '') {
	print '<tr><td>'.$langs->trans("EInvoiceProcessingMessage").'</td><td>';
	print '<span class="'.($object->processing_status == Document::PROCESSING_ERROR ? 'error' : 'opacitymedium').'">'.dol_escape_htmltag((string) $object->processing_message).'</span>';
	print '</td></tr>';
}

if (!empty($parsedHeader)) {
	// Invoice
	$typecodes = array(380 => 'InvoiceStandard', 381 => 'InvoiceAvoir', 384 => 'InvoiceReplacement', 386 => 'InvoiceDeposit');
	$typecode = (string) ($parsedHeader['documenttypecode'] ?? '');
	print '<tr><td>'.$langs->trans("RefSupplier").'</td><td><b>'.dol_escape_htmltag($documentno).'</b>';
	if ($typecode !== '') {
		print ' <span class="opacitymedium">- '.(isset($typecodes[(int) $typecode]) ? $langs->trans($typecodes[(int) $typecode]) : $langs->trans("Type")).' ('.dol_escape_htmltag($typecode).')</span>';
	}
	print '</td></tr>';
	print '<tr><td>'.$langs->trans("DateInvoice").'</td><td>'.einvoicingFlowDate($parsedHeader['documentdate'] ?? '').'</td></tr>';
	if (!empty($parsedHeader['paymentDueDate'])) {
		print '<tr><td>'.$langs->trans("DateMaxPayment").'</td><td>'.einvoicingFlowDate($parsedHeader['paymentDueDate']).'</td></tr>';
	}

	// Vendor
	$sellername = trim((string) ($parsedHeader['sellername'] ?? ''));
	$sellerids = array();
	if (!empty($parsedHeader['sellerLegalOrgId'])) {
		$sellerids[] = $langs->trans("ProfId1Short").' '.(string) $parsedHeader['sellerLegalOrgId'];
	}
	if (!empty($parsedHeader['sellerTaxRegistations']['VA'])) {
		$sellerids[] = $langs->trans("VATIntraShort").' '.(string) $parsedHeader['sellerTaxRegistations']['VA'];
	}
	print '<tr><td>'.$langs->trans("Supplier").'</td><td>';
	print dol_escape_htmltag($sellername);
	if (!empty($sellerids)) {
		print ' <span class="opacitymedium">('.dol_escape_htmltag(implode(', ', $sellerids)).')</span>';
	}
	print '<br>';
	if (is_object($vendor)) {
		print img_picto('', 'tick', 'class="pictofixedwidth"').$langs->trans("EInvoiceVendorFoundAs").' '.$vendor->getNomUrl(1, 'supplier');
	} elseif ($vendorlookup['res'] < 0) {
		print img_warning('', 'class="pictofixedwidth"').dol_escape_htmltag((string) $vendorlookup['message']);
	} elseif (getDolGlobalInt('EINVOICING_THIRDPARTIES_AUTO_GENERATION')) {
		print img_picto('', 'info', 'class="pictofixedwidth"').$langs->trans("EInvoiceVendorWillBeCreated");
	} else {
		print img_warning('', 'class="pictofixedwidth"').$langs->trans("EInvoiceVendorNotFound");
	}
	print '</td></tr>';

	// Totals announced by the document
	$currency = (string) ($parsedHeader['invoiceCurrency'] ?? '');
	print '<tr><td>'.$langs->trans("AmountHT").'</td><td>'.price((float) ($parsedHeader['taxBasisTotalAmount'] ?? 0), 0, $langs, 1, -1, -1, $currency).'</td></tr>';
	print '<tr><td>'.$langs->trans("AmountVAT").'</td><td>'.price((float) ($parsedHeader['taxTotalAmount'] ?? 0), 0, $langs, 1, -1, -1, $currency).'</td></tr>';
	print '<tr><td>'.$langs->trans("AmountTTC").'</td><td><b>'.price((float) ($parsedHeader['grandTotalAmount'] ?? 0), 0, $langs, 1, -1, -1, $currency).'</b></td></tr>';
}

// The documents received, as stored
if (!empty($storedfiles)) {
	$doclabels = array('Metadata' => 'EInvoiceFlowDocMetadata', 'Original' => 'EInvoiceFlowDocOriginal', 'Converted' => 'EInvoiceFlowDocConverted', 'ReadableView' => 'EInvoiceFlowDocReadableView');
	print '<tr><td>'.$langs->trans("EInvoiceFlowReceivedDocuments").'</td><td>';
	$links = array();
	foreach ($storedfiles as $storedfile) {
		$doctype = preg_replace('/\..*$/', '', (string) $storedfile['name']);
		$url = $_SERVER["PHP_SELF"].'?id='.((int) $object->id).'&getfile='.urlencode((string) $storedfile['name']);
		$label = isset($doclabels[$doctype]) ? $langs->trans($doclabels[$doctype]) : (string) $storedfile['name'];
		$links[] = '<a href="'.dol_escape_htmltag($url).'" target="_blank" rel="noopener noreferrer">'.img_mime((string) $storedfile['name'], '', 'pictofixedwidth').dol_escape_htmltag($label).'</a>';
	}
	print implode(' &nbsp; ', $links);
	print '</td></tr>';
}

print '</table>';
print '</div>';

print dol_get_fiche_end();


// Buttons
print '<div class="tabsAction">';
if ($socid > 0 && $nblinesnotfound > 0 && !$existinginvoice) {	// Linking to an invoice leaves its lines alone
	print dolGetButtonAction('', $langs->trans("MapEInvoiceProducts"), 'default', dol_buildpath('/einvoicing/product_mapping.php', 1).'?flowid='.urlencode((string) $object->flow_id).'&socid='.((int) $socid), '', $user->hasRight('einvoicing', 'write'));
}
if (in_array((string) $object->processing_status, array(Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_ERROR), true)) {
	$importlabel = $langs->trans($existinginvoice ? "EInvoiceLinkFlow" : "EInvoiceImportFlow");
	if ($canimport && $importblocker !== '') {
		print dolGetButtonAction(dol_string_nohtmltag($importblocker), $importlabel, 'default', '#', '', false);
	} elseif ($canimport) {
		print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="import">';
		print '<input type="submit" class="butAction" value="'.dol_escape_htmltag($importlabel).'">';
		print '</form>';
	} else {
		print dolGetButtonAction($langs->trans("NotEnoughPermissions"), $importlabel, 'default', '#', '', false);
	}
}
print '</div>';

if ($loaderror !== '') {
	print '<div class="warning">'.$loaderror.'</div>';
}

// What the import said when it failed: its message is shown above with the status, here are the
// actions to do, with their links
if (is_array($importresult) && $importresult['res'] < 0) {
	$actionstodo = array();
	foreach ($importresult['actions'] as $tmpaction) {
		if (!empty($tmpaction['action'])) {
			$actionstodo[] = $tmpaction['action'];
		}
	}
	if (!empty($actionstodo)) {
		print '<div class="warning">'.implode('<br>', $actionstodo).'</div>';
	}
}

if ($existinginvoice) {
	print '<div class="info">'.$langs->transnoentitiesnoconv("EInvoiceFlowLinksExistingInvoice", $existinginvoice->getNomUrl(1)).'</div>';
} elseif ($importblocker !== '') {
	print '<div class="warning">'.$importblocker.'</div>';
}

// Lines
if (!empty($parsedLines)) {
	print load_fiche_titre($langs->trans("EInvoiceFlowLines", count($parsedLines)), '', '');

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Line").'</th>';
	print '<th>'.$langs->trans("VendorProductRef").'</th>';
	print '<th>'.$langs->trans("Label").'</th>';
	print '<th class="right">'.$langs->trans("Qty").'</th>';
	print '<th class="right">'.$langs->trans("PriceUHT").'</th>';
	print '<th class="right">'.$langs->trans("VATRate").'</th>';
	print '<th class="right">'.$langs->trans("TotalHT").'</th>';
	print '<th>'.$langs->trans("DolibarrProduct").'</th>';
	print '</tr>';

	foreach ($parsedLines as $idx => $parsedLine) {
		$unitprice = (is_object($protocol) && method_exists($protocol, 'resolveLineUnitPrice')) ? (float) $protocol->resolveLineUnitPrice($parsedLine) : (float) ($parsedLine['netpriceamount'] ?? 0);

		print '<tr class="oddeven">';
		print '<td>'.dol_escape_htmltag((string) ($parsedLine['lineid'] ?? ($idx + 1))).'</td>';
		print '<td>'.dol_escape_htmltag((string) ($parsedLine['prodsellerid'] ?? '')).'</td>';
		print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag((string) ($parsedLine['prodname'] ?? '')).'">'.dol_escape_htmltag((string) ($parsedLine['prodname'] ?? '')).'</td>';
		print '<td class="right nowraponall">'.dol_escape_htmltag((string) ($parsedLine['billedquantity'] ?? '')).' '.dol_escape_htmltag((string) ($parsedLine['billedquantityunitcode'] ?? '')).'</td>';
		print '<td class="right nowraponall">'.price($unitprice).'</td>';
		print '<td class="right nowraponall">'.price((float) ($parsedLine['rateApplicablePercent'] ?? 0)).'%</td>';
		print '<td class="right nowraponall">'.price((float) ($parsedLine['lineTotalAmount'] ?? 0)).'</td>';

		print '<td>';
		$match = $matchresults[$idx];
		if ($match['res'] > 0) {
			$producttmp = new Product($db);
			print ($producttmp->fetch((int) $match['res']) > 0) ? $producttmp->getNomUrl(1) : $langs->trans("Product").' #'.((int) $match['res']);
			if (($match['matchtype'] ?? '') == 'defaultrouting') {
				$routingtype = (string) ($match['routingtype'] ?? '');
				print ' <span class="opacitymedium">('.$langs->trans($routingtype == 'catchall' ? 'LineRoutedToCatchallProduct' : ($routingtype == 'service' ? 'LineRoutedToDefaultService' : 'LineRoutedToDefaultProduct')).')</span>';
			}
			print ' '.$form->textwithpicto('', dol_escape_htmltag((string) $match['message']), 1, 'help');
		} elseif ($match['res'] < 0) {
			print img_warning('', 'class="pictofixedwidth"').'<span class="warning">'.dol_escape_htmltag((string) $match['message']).'</span>';
		} elseif ($socid <= 0) {
			print '<span class="opacitymedium">'.$langs->trans("EInvoiceProductNeedsTheVendor").'</span>';
		} elseif (getDolGlobalInt('EINVOICING_PRODUCTS_AUTO_GENERATION')) {
			print img_picto('', 'info', 'class="pictofixedwidth"').$langs->trans("EInvoiceProductWillBeCreated");
		} elseif (getDolGlobalInt('EINVOICING_IMPORT_AS_FREE_LINES')) {
			print img_picto('', 'info', 'class="pictofixedwidth"').$langs->trans("EInvoiceLineWillBeFree");
		} else {
			print img_warning('', 'class="pictofixedwidth"').$langs->trans("EInvoiceProductNotFound");
		}
		print '</td>';
		print '</tr>';
	}

	print '</table>';
	print '</div>';
}

// The XML the import reads, escaped token by token by einvoicingXmlSourceToHtml()
if ($xmlData !== '') {
	print '<br><details><summary class="cursorpointer">'.$langs->trans("EInvoiceFlowShowXml").'</summary>';
	print '<pre class="xmlsource">'.einvoicingXmlSourceToHtml($xmlData).'</pre>';
	print einvoicingXmlSourceCss(1, function_exists('getNonce') ? getNonce() : '');
	print '</details>';
}

// End of page
llxFooter();
$db->close();
