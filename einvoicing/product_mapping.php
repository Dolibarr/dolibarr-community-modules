<?php
/* Copyright (C) 2026       Pierre Grasswill            <da.grumpf@gmail.com>
 * Copyright (C) 2026       Alexandre Spangaro          <alexandre@inovea-conseil.com>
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
 *   	\file       product_mapping.php
 *		\ingroup    einvoicing
 *		\brief      Map the vendor product references of an incoming e-invoice onto existing Dolibarr products.
 *
 *		When the automatic creation of products is disabled, the synchronization of a supplier invoice stops
 *		on the first line whose product cannot be found. This page lists all the lines of the flow, shows
 *		which ones are already resolved, and lets the user link the unresolved ones to existing products.
 *		The link is stored as a vendor reference (llx_product_fournisseur_price), which is the first criteria
 *		used by the product matching, so the next synchronization will find the products by itself.
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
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
include_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
include_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
include_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
include_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
include_once __DIR__.'/class/providers/PDPProviderManager.class.php';
include_once __DIR__.'/class/protocols/ProtocolManager.class.php';
include_once __DIR__.'/class/document.class.php';
include_once __DIR__.'/class/einvoicing.class.php';

// Load translation files required by the page
$langs->loadLangs(array("einvoicing@einvoicing", "products", "companies", "bills", "other"));


/**
 * Price of a single unit of a parsed line, the one this page shows and stores as a buying price.
 *
 * EN 16931 states BT-146 as the price of BT-149 units, so a line priced "2.00 per 100" carries a
 * ChargeAmount of 2.00 - which is not the price of one unit and must not be recorded as one
 * (issues #777 and #778). The protocol owns that arithmetic; this page only asks it.
 *
 * @param	object|null				$protocol	Protocol that parsed the flow, when it knows how to answer
 * @param	array<string,mixed>		$parsedLine	One line as parseInvoiceLines() returns it
 * @return	float								Price of a single unit, without tax
 */
function einvoicingLineUnitPrice($protocol, array $parsedLine)
{
	if (is_object($protocol) && method_exists($protocol, 'resolveLineUnitPrice')) {
		return (float) $protocol->resolveLineUnitPrice($parsedLine);
	}

	return (float) ($parsedLine['netpriceamount'] ?? 0);
}

// Get parameters
$action = GETPOST('action', 'aZ09');
// The flow is picked in the list of the incoming flows the module knows about. The text field next to
// that list answers the flow it does not hold - one older than the synchronization window, or one this
// Dolibarr never received - and wins when it is filled: it is what the user just typed.
$flowid = GETPOST('flowid', 'alphanohtml');
$flowidmanual = trim(GETPOST('flowidmanual', 'alphanohtml'));
if ($flowidmanual !== '') {
	$flowid = $flowidmanual;
}
$socid = GETPOSTINT('socid');

$form = new Form($db);

$permissiontoread = $user->hasRight('einvoicing', 'read');
$permissiontoadd = $user->hasRight('einvoicing', 'write') && $user->hasRight('produit', 'creer');
// The default product of a vendor is a field of its thirdparty card, so it takes the right on the thirdparty.
$permissiontosetdefaultproduct = $user->hasRight('societe', 'creer');

if (!isModEnabled('einvoicing')) {
	accessforbidden();
}
if (!$permissiontoread) {
	accessforbidden();
}

// The hooks of this page (einvoicingBeforeSupplierPriceUpdate on save, einvoicingFindProduct on
// display through findProductFromEinvoiceLine()) register on the einvoicingimport context.
$hookmanager->initHooks(array('einvoicingimport'));


/*
 * Load the lines of the flow
 */

$parsedLines = array();
$parsedHeader = array();
$loaderror = '';
$provider = null;
$protocol = null;

if (!empty($flowid)) {
	if (!getDolGlobalString('EINVOICING_PDP')) {
		$loaderror = $langs->transnoentities("NoPDPDefined");
	} else {
		$providerManager = new PDPProviderManager($db);
		$provider = $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP'));

		if (!is_object($provider)) {
			$loaderror = $langs->transnoentities("FailedToGetProvider", getDolGlobalString('EINVOICING_PDP'));
		} else {
			// Read the flow the way the synchronization does (Converted, then Original, then ReadableView),
			// or a flow it imports stays unreadable here, e.g. on a CLIENT_NOT_CONFIGURED account (#1230).
			$xmlData = '';
			try {
				$xmlData = (string) $provider->fetchFlowXml($flowid, false);
			} catch (Exception $e) {
				$loaderror = $langs->transnoentities("FailedToGetFlowContent", $flowid).' - '.$e->getMessage();
			}

			if (empty($loaderror)) {
				$protocolManager = new ProtocolManager($db);
				$detectedProtocol = ($xmlData === '') ? '' : $protocolManager->detectProtocolFromContent($xmlData);
				$protocol = empty($detectedProtocol) ? null : $protocolManager->getProtocol($detectedProtocol);

				if (!is_object($protocol)) {
					$loaderror = $langs->transnoentities("FailedToDetectProtocolOfFlow", $flowid);
				} else {
					try {
						$parsedHeader = $protocol->parseInvoiceHeader($xmlData);
						$parsedLines = $protocol->parseInvoiceLines($xmlData);
					} catch (Exception $e) {
						$loaderror = $langs->transnoentities("FailedToParseFlowContent", $flowid).' - '.$e->getMessage();
					}
				}
			}
		}
	}
}


/*
 * Vendor of the flow
 *
 * A mapping is stored as a vendor price row, so it is written on a third party: the wrong one, and the
 * references of this vendor end up on another one, without a word. The document names its seller, so
 * the vendor is read from it the way the import reads it - same identifiers, same lookup, read only.
 */

// The lookup comes from the CommonProtocol trait, used by the protocols able to import an invoice.
'@phan-var-force ?CIIProtocol $protocol';
/** @var ?CIIProtocol $protocol */
$socidfromdocument = 0;
if (!empty($parsedHeader) && is_object($protocol) && method_exists($protocol, 'findThirdpartyFromEInvoiceSeller')) {
	$sellerlookup = $protocol->findThirdpartyFromEInvoiceSeller($parsedHeader);
	if (!empty($sellerlookup['res']) && $sellerlookup['res'] > 0) {
		$socidfromdocument = (int) $sellerlookup['res'];
	}
}
if ($socid <= 0 && $socidfromdocument > 0) {
	// No vendor chosen yet: the one the document names is the answer. The user can still change it.
	$socid = $socidfromdocument;
}


/*
 * Actions
 */

if ($action == 'savemapping' && $permissiontoadd && !empty($parsedLines) && $socid > 0) {
	$supplier = new Societe($db);
	if ($supplier->fetch($socid) <= 0) {
		setEventMessages($langs->trans("ErrorRecordNotFound"), null, 'errors');
	} else {
		$nbdone = 0;
		$nberror = 0;

		foreach ($parsedLines as $idx => $parsedLine) {
			$idprod = GETPOSTINT('idprod_'.$idx);
			if ($idprod <= 0) {
				continue;
			}

			$reffourn = trim((string) ($parsedLine['prodsellerid'] ?? ''));

			// einvoicingBeforeSupplierPriceUpdate (context = mapping): let an external module store
			// the correspondence itself and skip update_buyprice(). The hook is called before the continue
			// below so it can also handle a line without a vendor reference (mapping by label, banks, DPD...).
			// For mapping, a positive return counts the line as recorded, because the module stored it itself.
			$parameters = array(
				'productId' => $idprod,
				'socId' => (int) $socid,
				'refFourn' => $reffourn,
				'unitPrice' => einvoicingLineUnitPrice($protocol, $parsedLine),
				'tvaTx' => (float) ($parsedLine['rateApplicablePercent'] ?? 0),
				'qty' => (float) ($parsedLine['billedquantity'] ?? 1),
				'context' => 'mapping',
				'lineData' => $parsedLine,
			);
			$reshook = $hookmanager->executeHooks('einvoicingBeforeSupplierPriceUpdate', $parameters, $supplier, $action);
			if ($reshook > 0) {
				$nbdone++;
				continue;
			}

			if ($reffourn === '') {
				// Without a vendor reference we have nothing to store the mapping on
				continue;
			}

			$productFourn = new ProductFournisseur($db);
			$productFourn->id = $idprod;
			$resultbuyprice = $productFourn->update_buyprice(
				1,															// qty min
				einvoicingLineUnitPrice($protocol, $parsedLine),			// unit price without tax, BT-146 brought back to one unit
				$user,
				'HT',
				$supplier,
				0,															// availability
				$reffourn,													// vendor reference
				(float) ($parsedLine['rateApplicablePercent'] ?? 0)
			);

			if ($resultbuyprice < 0) {
				$nberror++;
				// The vendor reference comes from the received document: escaped before display
				setEventMessages($langs->transnoentities("FailedToMapProduct", dol_escape_htmltag($reffourn)).' - '.dol_escape_htmltag($productFourn->error), null, 'errors');
			} else {
				$nbdone++;
			}
		}

		if ($nbdone > 0) {
			setEventMessages($langs->trans("NbOfProductsMapped", $nbdone), null, 'mesgs');
		}
		if (!$nbdone && !$nberror) {
			setEventMessages($langs->trans("NoProductMapped"), null, 'warnings');
		}

		// Reload the page to run the matching again on fresh data
		header("Location: ".$_SERVER["PHP_SELF"].'?flowid='.urlencode($flowid).'&socid='.((int) $socid));
		exit;
	}
}


/*
 * View
 */

$title = $langs->trans("MapEInvoiceProducts");
$help_url = '';

llxHeader('', $title, $help_url, '', 0, 0, '', '', '', 'mod-einvoicing page-product_mapping');

// Keep the label of the product on 2 lines maximum
print '<style>
.einv-prodlabel { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
/* An input.button uses its own font-size and does not grow like a button made with the a tag: align heights */
input.button { font-size: inherit; line-height: inherit; }
</style>';

if (getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP") && $conf->entity != getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP")) {
	print $langs->trans("EInvoicingInfoManagedByMasterSetup", getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));

	llxFooter();
	exit;
}

print load_fiche_titre($title, '', 'einvoicing.png@einvoicing');

// The mappings saved here are only visible product by product afterwards, so point to the list of them.
$vendorrefsurl = dol_buildpath('/einvoicing/vendorref_list.php', 1).($socid > 0 ? '?search_socid='.((int) $socid) : '');

print '<div class="info"><span class="">'.$langs->trans("MapEInvoiceProductsDesc");
print ' '.$langs->trans("MapEInvoiceProductsDesc2");
print '</span>';
print ' - <a class="" href="'.$vendorrefsurl.'">'.$langs->trans("SeeMappedVendorRefs").'</a>';
print '</div><br>';

// Form to select the flow to work on (prefilled when we come from the synchronization result)
print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'">';
print '<div class="inline-block valignmiddle paddingright">'.$langs->trans("flow_id").' ';
// The incoming flows the module knows about, the ones waiting in the synchronization queue first.
// A combo rather than a plain list: it comes with a search field, and a vendor looking for one of
// its invoices reads the number, not the identifier the platform gave the flow.
$flowchoices = array();
$reasonkeys = array('PRODUCT_NOT_FOUND' => 'ReasonProductNotFoundShort', 'THIRDPARTY_NOT_FOUND' => 'ReasonThirdpartyNotFoundShort', 'SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT' => 'ReasonBadAmountShort');
foreach (Document::listIncomingFlowsForMapping($db) as $flowchoice) {
	$reason = $flowchoice['reason'] ? $langs->trans($reasonkeys[$flowchoice['reason']] ?? $flowchoice['reason']) : '';
	$flowchoices[$flowchoice['flowid']] = implode(' - ', array_filter(array($flowchoice['flowid'], $flowchoice['ref'],
		$flowchoice['date'] ? dol_print_date($flowchoice['date'], 'day') : '', dol_trunc($flowchoice['socname'], 40), $reason)));
}
// The flow of the URL is always offered, even when neither table holds it any more, so refreshing
// the page never silently switches the flow being mapped.
if ($flowid !== '' && !isset($flowchoices[$flowid])) {
	$flowchoices[$flowid] = $flowid;
}
// Written here rather than with Form::selectarray(), which prints the value of an option as it
// stands: a flow id is read from a platform answer and lands in that attribute. ajax_combobox()
// then turns the list into the searchable combo, exactly as selectarray() would have done.
print '<select id="flowid" name="flowid" class="flat minwidth300 maxwidth500">';
print '<option value="">&nbsp;</option>';
foreach ($flowchoices as $choiceid => $choicelabel) {
	print '<option value="'.dol_escape_htmltag($choiceid).'"'.((string) $choiceid === $flowid ? ' selected' : '').'>';
	print dol_escape_htmltag($choicelabel).'</option>';
}
print '</select>';
// ajax_combobox() lives in core/lib/ajax.lib.php, which main.inc.php loads unless the page asks it
// not to (NOREQUIREAJAX), and this one does not.
print ajax_combobox('flowid');
print '</div>';
print '<div class="inline-block valignmiddle paddingright">'.$langs->trans("OrAnotherFlowId").' ';
print '<input type="text" class="width200" name="flowidmanual" value="" placeholder="'.dol_escape_htmltag($langs->trans("flow_id")).'">';
print '</div>';
print ' &nbsp; ';
print '<div class="inline-block valignmiddle paddingright">'.$langs->trans("Supplier").' ';
// Form::select_company() does not read this filter the same way on every version. Until Dolibarr 18
// the criteria is appended to the query as it stands, so it has to be plain SQL; from 18 a criteria
// holding parentheses is converted by forgeSQLFromUniversalSearchCriteria(), and on 24 that conversion
// is no longer conditional - every criteria goes through it. Passing the Universal Search syntax to 17
// therefore ends the page on "DB_ERROR_SYNTAX ... near ':=:1))'", and passing plain SQL to 24 would be
// mangled the other way round.
$vendorfilter = ((float) DOL_VERSION < 18) ? 's.fournisseur = 1' : '(s.fournisseur:=:1)';
print $form->select_company($socid, 'socid', $vendorfilter, 'SelectThirdParty', 0, 0, array(), 0, 'minwidth200');
print '</div>';
print '<input type="submit" class="button small" value="'.$langs->trans("Refresh").'">';
print '</form>';

// What the document says about its seller. The mapping is written on that vendor, so it is said out
// loud: a vendor chosen by hand against a document that names another one is a silent mistake.
$vendoridentifiedline = '';
if ($socidfromdocument > 0) {
	$vendorfromdocument = new Societe($db);
	if ($vendorfromdocument->fetch($socidfromdocument) > 0) {
		if ($socid == $socidfromdocument) {
			// Shown with the "Invoice" line below, into a single neutral block
			$vendoridentifiedline = $langs->trans("VendorIdentifiedFromTheDocument").' '.$vendorfromdocument->getNomUrl(1);
		} else {
			print '<div class="warning paddingtop">'.$langs->trans("VendorDiffersFromTheDocument").' '.$vendorfromdocument->getNomUrl(1).'</div>';
		}
	}
} elseif (!empty($parsedHeader)) {
	// The name comes from the document, so it is escaped before it is handed to trans(), which does
	// not escape what it substitutes.
	$sellername = trim((string) ($parsedHeader['sellername'] ?? ''));
	if ($sellername !== '') {
		print '<div class="opacitymedium paddingtop">'.$langs->trans("VendorOfTheDocumentNotFound", dol_escape_htmltag($sellername)).'</div>';
	}
}

print '<br>';

if ($loaderror) {
	// Flow id, platform answer and parser message are external data
	setEventMessages(dol_escape_htmltag($loaderror), null, 'errors');
	print '<div class="error">'.dol_escape_htmltag($loaderror).'</div>';
}

if (!empty($parsedLines)) {
	if (empty($socid)) {
		print '<div class="warning">'.$langs->trans("SelectTheSupplierOfThisFlow").'</div>';
	}

	// Run the matching on each line (read only, nothing is created here)
	// The matching method comes from the CommonProtocol trait, used by the protocols able to import an invoice.
	'@phan-var-force ?CIIProtocol $protocol';
	/** @var ?CIIProtocol $protocol */
	$nbtomap = 0;
	$matchresults = array();
	$defaultrouted = array();
	$mixedunset = null;
	foreach ($parsedLines as $idx => $parsedLine) {
		$hasvendorref = (trim((string) ($parsedLine['prodsellerid'] ?? '')) !== '');
		$parsedLine['supplierId'] = $socid;
		$parsedLine['businessProcessId'] = (string) ($parsedHeader['businessProcessId'] ?? '');
		$matchresults[$idx] = ($socid > 0 && is_object($protocol)) ? $protocol->findProductFromEinvoiceLine($parsedLine) : array('res' => 0, 'message' => '');
		// The default product of the vendor is a catch-all answering every line nothing was found for, so a
		// line it caught is routed, not mapped. As long as the line carries a vendor reference it can still
		// be bound to the right product, and it stays in the lines to map.
		$defaultrouted[$idx] = (($matchresults[$idx]['matchtype'] ?? '') == 'defaultrouting');
		// A mixed invoice whose lines need a default the setup does not choose: the import will stop on it
		if ($matchresults[$idx]['res'] < 0) {
			$mixedunset = $matchresults[$idx];
		}
		if ($matchresults[$idx]['res'] <= 0 || ($defaultrouted[$idx] && $hasvendorref)) {
			$nbtomap++;
		}
	}

	print '<div class="neutral">';
	if (!empty($vendoridentifiedline)) {
		print $vendoridentifiedline.'<br>';
	}
	if (!empty($parsedHeader['documentno'])) {
		print $langs->trans("Invoice").' : '.dol_escape_htmltag($parsedHeader['documentno']).' - ';
	}
	print $langs->trans("NbOfLines").' : '.count($parsedLines).' - '.$langs->trans("NbOfLinesToMap").' : '.$nbtomap;
	print '</div><br>';

	if ($mixedunset !== null) {
		print '<div class="warning">'.dol_escape_htmltag($mixedunset['message']).'<br>'.$mixedunset['action'].'</div><br>';
	}

	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="savemapping">';
	print '<input type="hidden" name="flowid" value="'.dol_escape_htmltag($flowid).'">';
	print '<input type="hidden" name="socid" value="'.((int) $socid).'">';

	print '<div class="div-table-responsive'.($flowid ? '-nomin' : '').'">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Line").'</th>';
	print '<th>'.$langs->trans("VendorProductRef").'</th>';
	print '<th>'.$langs->trans("BuyerProductRef").'</th>';
	print '<th>'.$langs->trans("ProductGlobalId").'</th>';
	print '<th>'.$langs->trans("Label").'</th>';
	print '<th class="right">'.$langs->trans("Qty").'</th>';
	print '<th class="right">'.$langs->trans("PriceUHT").'</th>';
	print '<th class="right">'.$langs->trans("VATRate").'</th>';
	print '<th>'.$langs->trans("DolibarrProduct").'</th>';
	print '</tr>';

	foreach ($parsedLines as $idx => $parsedLine) {
		$reffourn = trim((string) ($parsedLine['prodsellerid'] ?? ''));

		print '<tr class="oddeven">';
		print '<td>'.dol_escape_htmltag((string) ($parsedLine['lineid'] ?? ($idx + 1))).'</td>';
		print '<td>'.( dol_escape_htmltag($reffourn) !== '' ? dol_escape_htmltag($reffourn) : '<span class="opacitymedium">'.$langs->trans("NotDefinedInTheInvoice").'</span>').'</td>';
		print '<td>'.dol_escape_htmltag((string) ($parsedLine['prodbuyerid'] ?? '')).'</td>';
		print '<td>'.dol_escape_htmltag((string) ($parsedLine['prodglobalid'] ?? '')).'</td>';
		print '<td class="tdlineheightsmall"><span class="opacitymedium einv-prodlabel">'.dol_escape_htmltag(dol_trunc((string) ($parsedLine['prodname'] ?? ''), 60)).'</span></td>';
		print '<td class="right">'.dol_escape_htmltag((string) ($parsedLine['billedquantity'] ?? '')).' '.dol_escape_htmltag((string) ($parsedLine['billedquantityunitcode'] ?? '')).'</td>';
		print '<td class="right">'.price(einvoicingLineUnitPrice($protocol, $parsedLine)).'</td>';
		print '<td class="right">'.price((float) ($parsedLine['rateApplicablePercent'] ?? 0)).'%</td>';

		print '<td>';
		if ($matchresults[$idx]['res'] > 0 && empty($defaultrouted[$idx])) {
			// Line already resolved by the automatic matching
			$producttmp = new Product($db);
			if ($producttmp->fetch($matchresults[$idx]['res']) > 0) {
				print $producttmp->getNomUrl(1);
			} else {
				print '<span class="opacitymedium">'.$langs->trans("Product").' #'.((int) $matchresults[$idx]['res']).'</span>';
			}
			print ' '.$form->textwithpicto('', $matchresults[$idx]['message'], 1, 'help');
		} elseif ($socid <= 0) {
			print '<span class="opacitymedium">'.$langs->trans("SelectTheSupplierOfThisFlow").'</span>';
		} else {
			// Show the mapping info or selector, then the catch-all the line currently falls back on.
			if ($reffourn === '') {
				// Without a vendor reference, the mapping has nothing to be stored on
				print $form->textwithpicto('<span class="opacitymedium">'.$langs->trans("NotMappable").'</span>', $langs->trans("NotMappableBecauseNoVendorRef"), 1, 'warning');
			} elseif ($permissiontoadd) {
				// Filter on the purchase status (tobuy): the product of a supplier invoice line is bought, and a
				// product created by a previous import is not on sale, so filtering on tosell hides them all.
				print $form->select_produits(0, 'idprod_'.$idx, '', 0, 0, -1, 2, '', 0, array(), 0, '1', 0, 'maxwidth300', 0, '', null, 0, 1);
			} else {
				print '<span class="opacitymedium">'.$langs->trans("NotEnoughPermissions").'</span>';
			}
			if (!empty($defaultrouted[$idx])) {
				$producttmp = new Product($db);
				$routedto = ($producttmp->fetch($matchresults[$idx]['res']) > 0) ? $producttmp->getNomUrl(1) : $langs->trans("Product").' #'.((int) $matchresults[$idx]['res']);
				$routingtype = (string) ($matchresults[$idx]['routingtype'] ?? '');
				$routedkey = ($routingtype == 'catchall' ? 'LineRoutedToCatchallProduct' : ($routingtype == 'service' ? 'LineRoutedToDefaultService' : 'LineRoutedToDefaultProduct'));
				print '<br>';
				print $form->textwithpicto('<span class="opacitymedium">'.$langs->trans($routedkey).'</span> '.$routedto, $langs->trans($routingtype == 'catchall' ? 'LineRoutedToCatchallProductHelp' : 'LineRoutedToDefaultProductHelp'), 1, 'info');
			}
		}
		print '</td>';

		print '</tr>';
	}

	print '</table>';
	print '</div>';

	print '<div class="center paddingtop">';
	if ($nbtomap == 0 && $socid > 0) {
		print '<br><div class="ok paddingbottom">'.$langs->trans("AllLinesOfFlowAreMapped").'</div>';
	}
	if ($socid > 0 && $nbtomap > 0) {
		if ($permissiontoadd) {
			print '<input type="submit" class="button" value="'.$langs->trans("SaveMappingAndCreateVendorRefs").'">';
		} else {
			// A link and not a disabled input: a disabled input shows no tooltip. Same form as the button below.
			print '<a class="button disabled classfortooltip" href="#" title="'.dol_escape_htmltag($langs->trans("NotEnoughPermissions")).'">'.$langs->trans("SaveMappingAndCreateVendorRefs").'</a>';
		}
	}
	// A line without any vendor reference has nothing to be mapped on, and the default product of the vendor
	// is the only answer for it. Same link as the one the synchronization suggests, so the page is not a
	// dead end - and a button, because it is reached when nothing else on the page can be done. Greyed and
	// titled without the right on the thirdparty, rather than absent: the user reads why, not "how?".
	if ($socid > 0) {
		$defaultproducturl = dol_buildpath('/societe/card.php', 1).'?socid='.((int) $socid).'&action=edit&highlight=routing_product_id#treinvoicing';
		// Does the thirdparty already have a default product or service for the import?
		$einvoicingtmp = new EInvoicing($db);
		$defaultroutingexists = false;
		foreach (array('product', 'service') as $routingtype) {
			$defaultrouting = $einvoicingtmp->fetchDefaultRouting($socid, $routingtype);
			if (!empty($defaultrouting) && $defaultrouting != '-1' && $defaultrouting != '0') {
				$defaultroutingexists = true;
			}
		}
		$buttonlabel = $langs->trans($defaultroutingexists ? "ChangeDefaultProductForThirdparty" : "SetDefaultProductForThirdparty");
		if ($permissiontosetdefaultproduct) {
			print '<a class="button" href="'.dol_escape_htmltag($defaultproducturl).'" target="_blank">'.$buttonlabel.'</a>';
		} else {
			print '<a class="button disabled classfortooltip" href="#" title="'.dol_escape_htmltag($langs->trans("NotEnoughPermissions")).'">'.$buttonlabel.'</a>';
		}
	}
	print '<a class="button button-cancel" href="'.dol_buildpath('/einvoicing/document_list.php', 1).'">'.$langs->trans("BackToSynchronization").'</a>';
	print '</div>';

	print '</form>';
} elseif (empty($loaderror) && !empty($flowid)) {
	if (!empty($vendoridentifiedline)) {
		print '<div class="paddingtop"><span class="opacitymedium">'.$vendoridentifiedline.'</span></div>';
	}
	print '<div class="warning">'.$langs->trans("NoLineFoundIntoThisFlow").'</div>';
}

// End of page
llxFooter();
$db->close();
