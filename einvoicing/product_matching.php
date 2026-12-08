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
 *		\file       product_matching.php
 *		\ingroup    einvoicing
 *		\brief      Products of the lines of all the received supplier invoices waiting in the reception journal.
 *
 *		One row per article of a vendor without product, whatever the number of invoices carrying it: the
 *		product given to it is remembered for the vendor, so every invoice gets it. Then the invoices that
 *		need nothing more are imported in one go. The matches remembered are listed below, to correct them.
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
include_once __DIR__.'/class/document.class.php';
include_once __DIR__.'/class/providers/PDPProviderManager.class.php';
include_once __DIR__.'/class/utils/ReceivedInvoiceArticles.class.php';
include_once __DIR__.'/class/utils/EInvoicingMatch.class.php';
include_once __DIR__.'/class/utils/BuyPriceRules.class.php';

$langs->loadLangs(array("einvoicing@einvoicing", "bills", "products", "companies", "other"));

$action = GETPOST('action', 'aZ09');

$permissiontoread = $user->hasRight('einvoicing', 'read');
$permissiontosetproduct = $user->hasRight('einvoicing', 'write');
$permissiontocreateproduct = $permissiontosetproduct && $user->hasRight('produit', 'creer');
// Remembering a vendor reference writes a buying price of the vendor
$permissiontoremember = $permissiontocreateproduct;
$permissiontoimport = $user->hasRight('einvoicing', 'write') && ($user->hasRight('fournisseur', 'facture', 'creer') || $user->hasRight('supplier_invoice', 'creer'));

if (!isModEnabled('einvoicing') || !$permissiontoread) {
	accessforbidden();
}

$provider = null;
if (getDolGlobalString('EINVOICING_PDP')) {
	$providerManager = new PDPProviderManager($db);
	$provider = $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
}
if (is_object($provider) && !$provider->supportsReceptionJournal()) {
	$provider = null;
}
$selfurl = $_SERVER["PHP_SELF"];

$articles = new ReceivedInvoiceArticles($db);
$articles->load($provider);


/*
 * Actions
 */

$picked = array();
foreach ((array) GETPOST('lines', 'array') as $articleid) {
	if (is_string($articleid) && isset($articles->articles[$articleid])) {
		$picked[] = $articleid;
	}
}

if (in_array($action, array('massassign', 'masscreate'), true) && $permissiontoremember) {
	if (empty($picked)) {
		setEventMessages($langs->trans("EInvoiceSelectLines"), null, 'warnings');
	} elseif ($action == 'massassign') {
		$productid = GETPOSTINT('productid');
		$product = new Product($db);
		if ($productid <= 0 || $product->fetch($productid) <= 0) {
			setEventMessages($langs->trans("EInvoiceSelectAProduct"), null, 'warnings');
		} else {
			$done = 0;
			$problems = array();
			foreach ($picked as $articleid) {
				$result = $articles->assign($articleid, $productid, $user);
				if ($result['res'] > 0) {
					$done++;
				} else {
					$problems[] = $result['message'];
				}
			}
			if ($done > 0) {
				setEventMessages($langs->trans("EInvoiceArticlesMatched", $done), null, 'mesgs');
			}
			if (!empty($problems)) {
				setEventMessages('', array_map('dol_escape_htmltag', array_unique($problems)), 'warnings');
			}
		}
	} elseif ($action == 'masscreate') {
		$types = GETPOST('newtype', 'array');
		$refs = GETPOST('newref', 'array');
		$labels = GETPOST('newlabel', 'array');
		$created = 0;
		foreach ($picked as $articleid) {
			$result = $articles->create($articleid, (int) ($types[$articleid] ?? 0), (string) ($refs[$articleid] ?? ''), (string) ($labels[$articleid] ?? ''), $user);
			if ($result['res'] > 0) {
				$created++;
				if (!empty($result['notremembered'])) {
					setEventMessages(dol_escape_htmltag($result['message']), null, 'warnings');
				}
			} else {
				setEventMessages(dol_escape_htmltag($result['message']), null, 'errors');
			}
		}
		if ($created > 0) {
			setEventMessages($langs->trans("EInvoiceProductsCreated", $created), null, 'mesgs');
		}
	}
	header("Location: ".$selfurl);
	exit;
}

// Import the invoices that need nothing more
if ($action == 'importready' && $permissiontoimport && is_object($provider)) {
	$imported = 0;
	foreach ($articles->readyToImport() as $rowid) {
		$result = $provider->processJournalFlow($rowid);
		if ($result['res'] > 0) {
			$imported++;
		} elseif ($result['res'] < 0) {
			$flow = $articles->flows[$rowid];
			setEventMessages($langs->transnoentitiesnoconv("EInvoiceFlowImportFailedNamed", dol_escape_htmltag((string) ($flow->header['documentno'] ?? $flow->document->flow_id))), array(dol_escape_htmltag(dol_string_nohtmltag((string) $result['message']))), 'errors');
		}
	}
	if ($imported > 0) {
		setEventMessages($langs->trans("EInvoiceFlowsImported", $imported), null, 'mesgs');
	}
	header("Location: ".$selfurl);
	exit;
}

// Forget a match remembered
if ($action == 'removevendorrule' && $permissiontoremember) {
	if (BuyPriceRules::setVendorRule($db, GETPOSTINT('socid'), null, null, $user) > 0) {
		setEventMessages($langs->trans("EInvoiceVendorRuleRemoved"), null, 'mesgs');
	}
	header("Location: ".$selfurl);
	exit;
}

if ($action == 'forgetmatch' && $permissiontoremember) {
	if (EInvoicingMatch::forgetRow($db, GETPOSTINT('matchid')) > 0) {
		setEventMessages($langs->trans("EInvoiceMatchForgotten"), null, 'mesgs');
	}
	header("Location: ".$selfurl);
	exit;
}


/*
 * View
 */

$form = new Form($db);

llxHeader('', $langs->trans("EInvoiceProductMatching"), '', '', 0, 0, array('/einvoicing/js/document_flow.js'), array('/einvoicing/css/document_flow.css'), '', 'mod-einvoicing page-product_matching');

// What the script needs, given to it by the DOM: the script holds no PHP
$screenattributes = array(
	'ajax-url' => dol_buildpath('/einvoicing/ajax/flow_choice.php', 1),
	'token' => newToken(),
	'id' => '0',
	'msg-undo' => $langs->transnoentitiesnoconv("Undo"),
	'msg-error' => $langs->transnoentitiesnoconv("Error"),
	'msg-retry' => $langs->transnoentitiesnoconv("EInvoiceRetry"),
	'msg-noresult' => $langs->transnoentitiesnoconv("NoRecordFound"),
	'msg-search' => $langs->transnoentitiesnoconv("EInvoiceTypeToSearch"),
	'msg-blocked' => $langs->transnoentitiesnoconv("EInvoiceImportBlocked"),
);
print '<div id="flowscreen" class="hidden"';
foreach ($screenattributes as $attribute => $value) {
	print ' data-'.$attribute.'="'.dol_escape_htmltag($value).'"';
}
print '></div>';

print load_fiche_titre($langs->trans("EInvoiceProductMatching"), '', 'product');

if (!is_object($provider)) {
	print '<div class="warning">'.$langs->trans("EInvoiceProductMatchingNeedsJournal").'</div>';
	llxFooter();
	$db->close();
	exit;
}

print '<div class="opacitymedium paddingbottom">'.$langs->trans("EInvoiceProductMatchingHelp").'</div>';

// The invoices ready, and the ones waiting for their vendor
$ready = $articles->readyToImport();
if (!empty($ready)) {
	print '<div class="info">';
	print '<form method="POST" action="'.$selfurl.'" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="importready">';
	print $langs->trans("EInvoiceFlowsReadyToImport", count($ready)).' ';
	if ($permissiontoimport) {
		print '<button type="submit" class="button small">'.$langs->trans("EInvoiceImportFlowsReady").'</button>';
	}
	print '</form>';
	print '</div>';
}
$withoutvendor = $articles->withoutVendor();
if (!empty($withoutvendor)) {
	$links = array();
	foreach ($withoutvendor as $rowid) {
		$flow = $articles->flows[$rowid];
		$name = trim((string) ($flow->header['sellername'] ?? ''));
		$links[] = '<a href="'.dol_buildpath('/einvoicing/document_flow.php', 1).'?id='.((int) $rowid).'">'.dol_escape_htmltag(trim((string) ($flow->header['documentno'] ?? $flow->document->flow_id)).($name !== '' ? ' ('.$name.')' : '')).'</a>';
	}
	print '<div class="warning">'.$langs->trans("EInvoiceFlowsWithoutVendor", count($withoutvendor)).' '.implode(', ', $links).'</div>';
}

// The articles to match, the actions on the ones picked in their title (see document_flow.php)
$canedit = $permissiontoremember && !empty($articles->articles);
$massbar = '';
if ($canedit) {
	$massbar .= '<div class="flowmassbar flowmassidle" id="flowmassbar">';
	$massbar .= '<span id="flowlinesnb" class="opacitymedium">'.$langs->trans("EInvoiceNbLinesSelected", '<b>0</b>').'</span>';
	$massbar .= '<select id="flowmassaction" class="flat minwidth200 valignmiddle alignstart" aria-label="'.dol_escape_htmltag($langs->trans("Action")).'">';
	$massbar .= '<option value="">-- '.$langs->trans("SelectAction").' --</option>';
	$massbar .= '<option value="massassign">'.$langs->trans("EInvoiceMassAssign").'</option>';
	$massbar .= '<option value="masscreate">'.$langs->trans("EInvoiceMassCreate").'</option>';
	$massbar .= '</select>';
	$massbar .= '<input type="button" class="button smallpaddingimp" id="flowmassconfirm" value="'.dol_escape_htmltag($langs->trans("Confirm")).'" disabled>';
	if (!empty($conf->use_javascript_ajax)) {
		$massbar .= ajax_combobox('flowmassaction');
	}
	$massbar .= '</div>';
}
print load_fiche_titre($langs->trans("EInvoiceArticlesToMatch", count($articles->articles)), '', '', 0, '', '', $massbar);

print '<form method="POST" action="'.$selfurl.'" id="flowlinesform">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="" id="flowlinesaction">';

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent" id="flowlines">';
print '<tr class="liste_titre">';
if ($canedit) {
	print '<th class="width25 center"><input type="checkbox" id="flowlinesall" aria-label="'.dol_escape_htmltag($langs->trans("SelectAll")).'"></th>';
}
print '<th>'.$langs->trans("VendorProductRef").'</th>';
print '<th>'.$langs->trans("Label").'</th>';
print '<th>'.$langs->trans("Unit").'</th>';
print '<th class="right">'.$langs->trans("PriceUHT").'</th>';
print '<th class="right">'.$langs->trans("VATRate").'</th>';
print '<th>'.$langs->trans("EInvoiceRememberedOnColumn").'</th>';
print '<th>'.$langs->trans("EInvoiceInvoicesCarryingIt").'</th>';
print '</tr>';

$nbcols = ($canedit ? 8 : 7);
if (empty($articles->articles)) {
	print '<tr class="oddeven"><td colspan="'.$nbcols.'"><span class="opacitymedium">'.$langs->trans("EInvoiceNothingToMatch").'</span></td></tr>';
}
$currentvendor = 0;
$remembertypes = array('ref' => 'EInvoiceRememberTypeRef', 'gtin' => 'EInvoiceRememberTypeGtin', 'label' => 'EInvoiceRememberTypeLabel');
foreach ($articles->articles as $articleid => $article) {
	if ($article['socid'] != $currentvendor) {
		$currentvendor = $article['socid'];
		print '<tr class="liste_titre_sub"><td colspan="'.$nbcols.'">'.$articles->vendors[$currentvendor]->getNomUrl(1, 'supplier').'</td></tr>';
	}
	print '<tr class="oddeven flowline" data-line="'.$articleid.'">';
	if ($canedit) {
		print '<td class="center"><input type="checkbox" class="flowlinecheck" name="lines[]" value="'.$articleid.'" aria-label="'.dol_escape_htmltag($article['label']).'"></td>';
	}
	print '<td>'.dol_escape_htmltag($article['ref']).'</td>';
	print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($article['label']).'">'.dol_escape_htmltag($article['label']).'</td>';
	print '<td>'.dol_escape_htmltag($article['unit']).'</td>';
	print '<td class="right nowraponall">'.price($article['unitprice']).'</td>';
	print '<td class="right nowraponall">'.price($article['vat']).'%</td>';
	print '<td class="small">'.$langs->trans($remembertypes[$article['remember']['type']] ?? '').'</td>';
	$links = array();
	foreach ($article['flows'] as $rowid => $documentno) {
		$links[] = '<a href="'.dol_buildpath('/einvoicing/document_flow.php', 1).'?id='.((int) $rowid).'">'.dol_escape_htmltag($documentno).'</a>';
	}
	print '<td>'.implode(', ', $links).'</td>';
	print '</tr>';
}
print '</table>';
print '</div>';

if ($canedit) {
	// Give the articles picked a product, remembered for their vendor
	print '<dialog id="flowassigndialog" class="flowdialog" aria-labelledby="flowassigntitle">';
	print '<div class="flowdialogtitle" id="flowassigntitle">'.$langs->trans("EInvoiceMassAssign").'</div>';
	print '<p class="opacitymedium flowdialogcount"></p>';
	print '<div class="flowpicker" data-kind="product" data-name="productid">';
	print '<input type="text" class="flat minwidth300 flowpickerinput" autocomplete="off" role="combobox" aria-expanded="false" aria-label="'.dol_escape_htmltag($langs->trans("Product")).'" placeholder="'.dol_escape_htmltag($langs->trans("EInvoiceTypeToSearch")).'">';
	print '<input type="hidden" name="productid" value="">';
	print '<ul class="flowpickerlist" role="listbox" hidden></ul>';
	print '</div>';
	print '<div class="small opacitymedium paddingtop">'.$langs->trans("EInvoiceArticlesRememberedHelp").'</div>';
	print '<div class="flowdialogbuttons">';
	print '<button type="button" class="button button-cancel flowdialogcancel">'.$langs->trans("Cancel").'</button>';
	print '<button type="button" class="button flowdialogsubmit" data-action="massassign">'.$langs->trans("EInvoiceAssign").'</button>';
	print '</div>';
	print '</dialog>';

	// Create a product for each article picked, its fields filled from the article
	print '<dialog id="flowcreatedialog" class="flowdialog" aria-labelledby="flowcreatetitle">';
	print '<div class="flowdialogtitle" id="flowcreatetitle">'.$langs->trans("EInvoiceMassCreate").'</div>';
	print '<p class="opacitymedium">'.$langs->trans("EInvoiceArticlesRememberedHelp").'</p>';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans("Label").'</th><th>'.$langs->trans("Type").'</th><th>'.$langs->trans("Ref").'</th><th>'.$langs->trans("Label").'</th></tr>';
	foreach ($articles->articles as $articleid => $article) {
		$labelref = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', dol_string_unaccent($article['label'])), '-'));
		$newref = ($article['ref'] !== '') ? 'EI-'.dol_sanitizeFileName($article['ref']) : ($labelref !== '' ? 'EI-'.dol_substr($labelref, 0, 40) : '');
		print '<tr class="flowcreaterow hidden" data-line="'.$articleid.'">';
		print '<td class="tdoverflowmax200">'.dol_escape_htmltag($articles->vendors[$article['socid']]->name).'</td>';
		print '<td><select name="newtype['.$articleid.']" class="flat" disabled><option value="0">'.$langs->trans("Product").'</option><option value="1">'.$langs->trans("Service").'</option></select></td>';
		print '<td><input type="text" name="newref['.$articleid.']" class="flat minwidth150" maxlength="128" disabled value="'.dol_escape_htmltag(dol_substr($newref, 0, 128)).'"></td>';
		print '<td><input type="text" name="newlabel['.$articleid.']" class="flat minwidth250" maxlength="255" disabled value="'.dol_escape_htmltag(dol_substr($article['label'], 0, 255)).'"></td>';
		print '</tr>';
	}
	print '</table>';
	print '<div class="flowdialogbuttons">';
	print '<button type="button" class="button button-cancel flowdialogcancel">'.$langs->trans("Cancel").'</button>';
	print '<button type="button" class="button flowdialogsubmit" data-action="masscreate">'.$langs->trans("EInvoiceCreateProducts").'</button>';
	print '</div>';
	print '</dialog>';
}
print '</form>';

// The matches remembered, to correct them
print '<br>';
print load_fiche_titre($langs->trans("EInvoiceMatchesRemembered"), '', '');
print '<div class="opacitymedium paddingbottom">'.$langs->trans("EInvoiceMatchesRememberedHelp").'</div>';
$sql = "SELECT m.rowid, m.fk_soc, m.object_type, m.match_type, m.label, m.fk_object, m.date_creation, s.nom as socname, p.ref as productref, p.label as productlabel, t.nom as thirdpartyname,";
$sql .= " pfp.ref_fourn as buyref, pfp.fk_product as buyproductid, bp.ref as buyproductref, bp.label as buyproductlabel";
$sql .= " FROM ".MAIN_DB_PREFIX."einvoicing_match as m";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = m.fk_soc";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product as p ON (m.object_type = '".$db->escape(EInvoicingMatch::OBJECT_PRODUCT)."' AND p.rowid = m.fk_object)";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as t ON (m.object_type = '".$db->escape(EInvoicingMatch::OBJECT_THIRDPARTY)."' AND t.rowid = m.fk_object)";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product_fournisseur_price as pfp ON (m.object_type = '".$db->escape(EInvoicingMatch::OBJECT_BUYPRICE)."' AND pfp.rowid = m.fk_object)";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product as bp ON bp.rowid = pfp.fk_product";
$sql .= " WHERE m.entity = ".((int) $conf->entity);
$sql .= " ORDER BY m.date_creation DESC, m.rowid DESC";
$sql .= $db->plimit(500);
$resql = $db->query($sql);
print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Supplier").'</th>';
print '<th>'.$langs->trans("EInvoiceRememberedOnColumn").'</th>';
print '<th>'.$langs->trans("EInvoiceMatchFoundAs").'</th>';
print '<th>'.$langs->trans("DateCreation").'</th>';
print '<th></th>';
print '</tr>';
$nbmatches = 0;
$matchtypes = array('gtin' => 'EInvoiceRememberTypeGtin', 'label' => 'EInvoiceRememberTypeLabel', 'address' => 'EInvoiceRememberTypeAddress', 'vendorref' => 'EInvoiceRememberTypeVendorRef');
while ($resql && ($obj = $db->fetch_object($resql))) {
	$nbmatches++;
	$isproduct = ($obj->object_type == EInvoicingMatch::OBJECT_PRODUCT);
	$isbuyprice = ($obj->object_type == EInvoicingMatch::OBJECT_BUYPRICE);
	print '<tr class="oddeven">';
	print '<td>'.dol_escape_htmltag(($isproduct || $isbuyprice) ? (string) $obj->socname : '').'</td>';
	print '<td><span class="opacitymedium small">'.(isset($matchtypes[(string) $obj->match_type]) ? $langs->trans($matchtypes[(string) $obj->match_type]) : dol_escape_htmltag((string) $obj->match_type)).'</span> '.dol_escape_htmltag((string) $obj->label).'</td>';
	if ($isbuyprice) {
		// The buying price the invoiced reference stands for: its reference, and its product
		$found = ((string) $obj->buyref !== '') ? '<span class="opacitymedium small">'.$langs->trans("EInvoiceRememberTypeBuyRef").'</span> <b>'.dol_escape_htmltag((string) $obj->buyref).'</b> <a href="'.DOL_URL_ROOT.'/product/fournisseurs.php?id='.((int) $obj->buyproductid).'">'.img_picto('', 'product', 'class="pictofixedwidth"').dol_escape_htmltag($obj->buyproductref.' - '.$obj->buyproductlabel).'</a>' : '<span class="opacitymedium">'.$langs->trans("EInvoiceMatchObjectDeleted").'</span>';
	} elseif ($isproduct) {
		$found = ((string) $obj->productref !== '') ? '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.((int) $obj->fk_object).'">'.img_picto('', 'product', 'class="pictofixedwidth"').dol_escape_htmltag($obj->productref.' - '.$obj->productlabel).'</a>' : '<span class="opacitymedium">'.$langs->trans("EInvoiceMatchObjectDeleted").'</span>';
	} else {
		$found = ((string) $obj->thirdpartyname !== '') ? '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.((int) $obj->fk_object).'">'.img_picto('', 'company', 'class="pictofixedwidth"').dol_escape_htmltag((string) $obj->thirdpartyname).'</a>' : '<span class="opacitymedium">'.$langs->trans("EInvoiceMatchObjectDeleted").'</span>';
	}
	print '<td>'.$found.'</td>';
	print '<td>'.dol_print_date($db->jdate($obj->date_creation), 'dayhour', 'tzuser').'</td>';
	print '<td class="right">';
	if ($permissiontoremember) {
		print '<form method="POST" action="'.$selfurl.'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="forgetmatch">';
		print '<input type="hidden" name="matchid" value="'.((int) $obj->rowid).'">';
		print '<button type="submit" class="flowcellbtn classfortooltip" title="'.ReceivedInvoiceFlow::tooltip($langs->transnoentitiesnoconv("EInvoiceForgetMatch")).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv("EInvoiceForgetMatch")).'">'.img_picto('', 'delete').'</button>';
		print '</form>';
	}
	print '</td>';
	print '</tr>';
}
if ($nbmatches == 0) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">'.$langs->trans("EInvoiceNoMatchRemembered").'</span></td></tr>';
}
print '</table>';
print '</div>';

// The vendors whose buying prices the import treats otherwise than the setup says
print '<br>';
print load_fiche_titre($langs->trans("EInvoiceVendorRules"), '', '');
print '<div class="opacitymedium paddingbottom">'.$langs->trans("EInvoiceVendorRulesHelp", $langs->transnoentities(BuyPriceRules::setupDecision(BuyPriceRules::LEARN) ? "Yes" : "No"), $langs->transnoentities(BuyPriceRules::setupDecision(BuyPriceRules::PRICE) ? "Yes" : "No")).'</div>';
// One row per decision of a vendor in llx_einvoicing_extrafields, gathered by vendor
$sql = "SELECT r.element_id as fk_soc, s.nom as socname, MAX(r.tms) as date_modification";
$sql .= ", MAX(CASE WHEN r.name = '".$db->escape(BuyPriceRules::RULE_NAMES[BuyPriceRules::LEARN])."' THEN r.value END) as learn_refs";
$sql .= ", MAX(CASE WHEN r.name = '".$db->escape(BuyPriceRules::RULE_NAMES[BuyPriceRules::PRICE])."' THEN r.value END) as update_prices";
$sql .= " FROM ".MAIN_DB_PREFIX."einvoicing_extrafields as r";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = r.element_id";
$sql .= " WHERE r.element_type = 'societe'";
$sql .= " AND r.name IN ('".$db->escape(BuyPriceRules::RULE_NAMES[BuyPriceRules::LEARN])."', '".$db->escape(BuyPriceRules::RULE_NAMES[BuyPriceRules::PRICE])."')";
$sql .= " AND (s.rowid IS NULL OR s.entity IN (".getEntity('societe')."))";
$sql .= " GROUP BY r.element_id, s.nom";
$sql .= " ORDER BY s.nom ASC";
$sql .= $db->plimit(1000);
$resql = $db->query($sql);
print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Supplier").'</th>';
print '<th class="center">'.$langs->trans("EInvoiceVendorRuleLearn").'</th>';
print '<th class="center">'.$langs->trans("EInvoiceVendorRulePrice").'</th>';
print '<th>'.$langs->trans("DateModification").'</th>';
print '<th></th>';
print '</tr>';
$nbrules = 0;
while ($resql && ($obj = $db->fetch_object($resql))) {
	$nbrules++;
	print '<tr class="oddeven">';
	print '<td>'.((string) $obj->socname !== '' ? '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.((int) $obj->fk_soc).'">'.img_picto('', 'company', 'class="pictofixedwidth"').dol_escape_htmltag((string) $obj->socname).'</a>' : '<span class="opacitymedium">'.$langs->trans("EInvoiceMatchObjectDeleted").'</span>').'</td>';
	foreach (array($obj->learn_refs, $obj->update_prices) as $value) {
		print '<td class="center">'.($value === null ? '<span class="opacitymedium">'.$langs->trans("EInvoiceVendorRuleAsSetupShort").'</span>' : $langs->trans((int) $value > 0 ? "Yes" : "No")).'</td>';
	}
	print '<td>'.dol_print_date($db->jdate($obj->date_modification), 'dayhour', 'tzuser').'</td>';
	print '<td class="right">';
	if ($permissiontoremember) {
		print '<form method="POST" action="'.$selfurl.'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="removevendorrule">';
		print '<input type="hidden" name="socid" value="'.((int) $obj->fk_soc).'">';
		print '<button type="submit" class="flowcellbtn classfortooltip" title="'.ReceivedInvoiceFlow::tooltip($langs->transnoentitiesnoconv("EInvoiceVendorRuleRemove")).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv("EInvoiceVendorRuleRemove")).'">'.img_picto('', 'delete').'</button>';
		print '</form>';
	}
	print '</td>';
	print '</tr>';
}
if ($nbrules == 0) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">'.$langs->trans("EInvoiceNoVendorRule").'</span></td></tr>';
}
print '</table>';
print '</div>';

llxFooter();
$db->close();
