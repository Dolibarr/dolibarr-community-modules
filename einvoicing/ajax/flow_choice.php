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
 *		\file       einvoicing/ajax/flow_choice.php
 *		\ingroup    einvoicing
 *		\brief      Choices of the user on the screen of a received invoice, saved without reloading it:
 *					the product of a line, remembering it for the vendor, the vendor of the invoice, what
 *					the import writes in the buying prices of the vendor, and the searches they need.
 *
 *		POST only, with the token of the page (the CSRF protection of the core checks it). Answers JSON.
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1); // The page keeps the token it was given
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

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
 * @var Translate $langs
 * @var User $user
 */
include_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php'; // @phpstan-ignore includeOnce.fileNotFound
include_once __DIR__.'/../class/providers/PDPProviderManager.class.php';
include_once __DIR__.'/../class/utils/ReceivedInvoiceFlow.class.php';

$langs->loadLangs(array("einvoicing@einvoicing", "products", "companies"));

top_httphead('application/json');

/**
 * Answer and stop.
 *
 * @param	array<string,mixed>	$answer		Answer
 * @param	int					$code		HTTP status
 * @return	void
 */
function einvoicingFlowAnswer(array $answer, $code = 200)
{
	http_response_code($code);
	print json_encode($answer);
	exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	einvoicingFlowAnswer(array('error' => 'POST only'), 405);
}
if (!isModEnabled('einvoicing') || !$user->hasRight('einvoicing', 'read')) {
	einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
}

$action = GETPOST('action', 'aZ09');
$canedit = $user->hasRight('einvoicing', 'write');
$cancreate = $canedit && $user->hasRight('produit', 'creer');
$cansetvendor = $canedit && $user->hasRight('societe', 'creer');

// Searches: they read the products and thirdparties the user can read, nothing of the flow
if ($action == 'searchproduct') {
	if (!$canedit) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$search = trim(GETPOST('q', 'alphanohtml'));
	$results = array();
	if (dol_strlen($search) >= 2) {
		$sql = "SELECT p.rowid, p.ref, p.label FROM ".MAIN_DB_PREFIX."product as p";
		$sql .= " WHERE p.entity IN (".getEntity('product').")";
		$sql .= " AND p.tobuy = 1";
		$sql .= natural_search(array('p.ref', 'p.label', 'p.barcode'), $search);
		$sql .= " ORDER BY p.ref ASC".$db->plimit(20);
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$results[] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref, 'label' => (string) $obj->label, 'blocked' => '');
		}
	}
	einvoicingFlowAnswer(array('results' => $results));
}

// The actions on a flow
$document = new Document($db);
if ($document->fetch(GETPOSTINT('id')) <= 0) {
	einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorRecordNotFound")), 404);
}
$resql = $db->query("SELECT entity FROM ".MAIN_DB_PREFIX."einvoicing_document WHERE rowid = ".((int) $document->id));
$obj = $resql ? $db->fetch_object($resql) : null;
if (!$obj || (int) $obj->entity != (int) $conf->entity) {
	einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorRecordNotFound")), 404);
}
$providerManager = new PDPProviderManager($db);
$flow = new ReceivedInvoiceFlow($db, $document);
if (!$flow->load(getDolGlobalString('EINVOICING_PDP') ? $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP')) : null)) {
	einvoicingFlowAnswer(array('error' => $flow->loadError), 409);
}
if (!$flow->isOpen()) {
	einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("EInvoiceFlowNotWaitingForProcessing")), 409);
}

if ($action == 'searchthirdparty') {
	if (!$cansetvendor) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$search = trim(GETPOST('q', 'alphanohtml'));
	$results = array();
	if (dol_strlen($search) >= 2) {
		$sql = "SELECT s.rowid, s.nom, s.name_alias, s.siren as idprof1, s.tva_intra, s.zip, s.town FROM ".MAIN_DB_PREFIX."societe as s";
		$sql .= " WHERE s.entity IN (".getEntity('societe').") AND s.status = 1";
		$sql .= natural_search(array('s.nom', 's.name_alias', 's.siren', 's.tva_intra'), $search);
		$sql .= " ORDER BY s.nom ASC".$db->plimit(20);
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$reason = ReceivedInvoiceVendor::blockingReason($obj, $flow->header);
			$results[] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->nom, 'label' => trim(implode(' - ', array_filter(array((string) $obj->name_alias, (string) $obj->idprof1, trim($obj->zip.' '.$obj->town))))), 'blocked' => ($reason === '' ? '' : $langs->transnoentitiesnoconv($reason)));
		}
	}
	einvoicingFlowAnswer(array('results' => $results));
}

if ($action == 'setvendor') {
	if (!$cansetvendor) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$thirdparty = new Societe($db);
	if ($thirdparty->fetch(GETPOSTINT('socid')) <= 0) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorRecordNotFound")), 404);
	}
	$result = $flow->setVendor($thirdparty, $user);
	einvoicingFlowAnswer($result['res'] > 0 ? array('message' => $result['message'], 'reload' => 1) : array('error' => $result['message']), $result['res'] > 0 ? 200 : 422);
}

// What the import may write in the buying prices of the vendor, for all its invoices
if ($action == 'setvendorrule') {
	if (!$cancreate || $flow->vendorId() <= 0) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$values = array();
	foreach (array(BuyPriceRules::LEARN, BuyPriceRules::PRICE) as $what) {
		$posted = GETPOST($what, 'aZ09');
		$values[$what] = ($posted === '1' ? 1 : ($posted === '0' ? 0 : null));
	}
	if (BuyPriceRules::setVendorRule($db, $flow->vendorId(), $values[BuyPriceRules::LEARN], $values[BuyPriceRules::PRICE], $user) < 0) {
		einvoicingFlowAnswer(array('error' => $db->lasterror()), 500);
	}
	einvoicingFlowAnswer(array('message' => $langs->transnoentitiesnoconv("EInvoiceVendorRuleSaved", $flow->vendor->name), 'reload' => 1));
}

// The actions on a line
if (!$canedit || $flow->vendorId() <= 0) {
	einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
}
$key = GETPOST('line', 'aZ09');
if (!isset($flow->lines[$key])) {
	einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorRecordNotFound")), 404);
}
// The buying prices of the vendor, to link the reference a line is invoiced under to one of them
if ($action == 'searchbuyref') {
	if (!$cancreate) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	einvoicingFlowAnswer(array('results' => BuyPriceRules::searchVendorRefs($db, $flow->vendorId(), GETPOST('q', 'alphanohtml'), trim((string) ($flow->lines[$key]['prodsellerid'] ?? '')))));
}
$previous = $flow->lineMatch($key);
$answer = array('line' => $key, 'previous' => (($previous['matchtype'] ?? '') == 'chosen') ? (int) $previous['res'] : 0);

if ($action == 'setproduct' || $action == 'unsetproduct') {
	$productid = ($action == 'setproduct') ? GETPOSTINT('productid') : 0;
	if ($action == 'setproduct') {
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php'; // @phpstan-ignore requireOnce.fileNotFound
		$product = new Product($db);
		if ($productid <= 0 || $product->fetch($productid) <= 0) {
			einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorRecordNotFound")), 404);
		}
	}
	if (!$flow->setLineProduct($key, $productid)) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorFailToCreateFile", 'choices.json')), 500);
	}
	$answer['message'] = $langs->transnoentitiesnoconv($productid > 0 ? "EInvoiceLineProductSet" : "EInvoiceLineProductUnset");
} elseif ($action == 'remember') {
	if (!$cancreate) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$result = $flow->rememberLine($key, $user);
	if ($result['res'] <= 0) {
		einvoicingFlowAnswer(array('error' => $result['message']), 422);
	}
	$answer['message'] = $result['message'];
	// Undone by forgetting it, only when this call created the buying price: one that was already
	// there was not made here, and is not removed from here
	if (!empty($result['created'])) {
		$answer['undo'] = 'forget';
	}
} elseif ($action == 'forget') {
	if (!$cancreate) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$result = $flow->forgetLine($key, $user);
	if ($result['res'] <= 0) {
		einvoicingFlowAnswer(array('error' => $result['message']), 422);
	}
	$answer['message'] = $result['message'];
	$answer['undo'] = 'remember';
} elseif ($action == 'setlinebuy') {
	if (!$cancreate) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$what = GETPOST('what', 'aZ09');
	$value = GETPOSTINT('value') > 0;
	if (!$flow->setLineBuyChoice($key, $what, $value)) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("ErrorFailToCreateFile", 'choices.json')), 500);
	}
	$answer['message'] = $langs->transnoentitiesnoconv(($what == BuyPriceRules::LEARN ? 'EInvoiceBuyChoiceLearn' : 'EInvoiceBuyChoicePrice').($value ? 'Yes' : 'No'));
} elseif ($action == 'setalias') {
	if (!$cancreate) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$result = $flow->setLineAlias($key, GETPOSTINT('rowid'), $user);
	if ($result['res'] <= 0) {
		einvoicingFlowAnswer(array('error' => $result['message']), 422);
	}
	$answer['message'] = $result['message'];
	$answer['undo'] = 'unsetalias';
} elseif ($action == 'unsetalias') {
	if (!$cancreate) {
		einvoicingFlowAnswer(array('error' => $langs->transnoentitiesnoconv("NotEnoughPermissions")), 403);
	}
	$result = $flow->removeLineAlias($key);
	if ($result['res'] < 0) {
		einvoicingFlowAnswer(array('error' => $result['message']), 500);
	}
	$answer['message'] = $result['message'];
} else {
	einvoicingFlowAnswer(array('error' => 'Unknown action'), 400);
}

$answer['cell'] = $flow->renderProductCell($key, $canedit, $cancreate);
$answer['refcell'] = $flow->renderRefCell($key, $canedit && $cancreate);
$answer['blockers'] = $flow->importBlockers();
$answer['blockersshown'] = $flow->importBlockers(false);	// Under the button: the badge of the lines says the rest
$answer['missing'] = 0;
foreach (array_keys($flow->lines) as $linekey) {
	if ($flow->lineMatch($linekey)['res'] <= 0) {
		$answer['missing']++;
	}
}
$answer['missinglabel'] = $langs->transnoentitiesnoconv("EInvoiceNbLinesWithoutProduct", (string) $answer['missing']);
einvoicingFlowAnswer($answer);
