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
 * \file		einvoicing/class/utils/ReceivedInvoiceFlow.class.php
 * \ingroup		einvoicing
 * \brief		A received supplier invoice waiting in the reception journal, as the screen of the
 *				received invoice and its ajax calls see it: what the import would do, and the choices
 *				of the user that change it.
 */

require_once __DIR__.'/../document.class.php';
require_once __DIR__.'/../protocols/ProtocolManager.class.php';
require_once __DIR__.'/ReceivedInvoiceVendor.class.php';
require_once __DIR__.'/EInvoicingMatch.class.php';

/**
 * Everything is read from the documents stored when the flow was collected: the access point is not
 * called. The vendor and the product of each line are found the way the import finds them, the choices
 * a user made for this invoice first.
 */
class ReceivedInvoiceFlow
{
	/** @var DoliDB */
	public $db;
	/** @var Document	Row of the reception journal */
	public $document;
	/** @var ?AbstractPDPProvider	Access point set up, when it is the one of the flow */
	public $provider = null;
	/** @var ?CIIProtocol	Protocol that read the document */
	public $protocol = null;
	/** @var string	Invoice XML the import reads */
	public $xml = '';
	/** @var array<string,mixed>	Parsed header */
	public $header = array();
	/** @var array<string,array<string,mixed>>	Parsed lines by key, see Document::flowLineKey() */
	public $lines = array();
	/** @var string	Why the document could not be read, as plain text, empty when it could */
	public $loadError = '';
	/** @var ?Societe	Vendor the import would take */
	public $vendor = null;
	/** @var int	Vendor found on the identifiers of the document, whatever the user chose */
	public $vendorFoundId = 0;
	/** @var bool	The vendor is the one a user chose for this invoice */
	public $vendorChosen = false;
	/** @var array{res:int,message:string}	Lookup of the vendor on the identifiers of the document */
	public $vendorLookup = array('res' => 0, 'message' => '');
	/** @var array{socid?:int,lines?:array<string,int>}	Choices of the user for this invoice */
	public $choices = array();

	/**
	 * @param	DoliDB		$db			Database handler
	 * @param	Document	$document	Row of the reception journal
	 */
	public function __construct($db, Document $document)
	{
		$this->db = $db;
		$this->document = $document;
	}

	/**
	 * Name of the access point set up, as the provider column of the journal stores it.
	 *
	 * @param	?AbstractPDPProvider	$provider	Access point
	 * @return	string
	 */
	public static function providerShortName($provider)
	{
		return is_object($provider) ? (string) preg_replace('/ViaPartner$/', '', (string) $provider->providerName) : '';
	}

	/**
	 * Whether a user can still change what the import will do: the invoice is not imported yet.
	 *
	 * @return	bool
	 */
	public function isOpen()
	{
		return in_array((string) $this->document->processing_status, array(Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_ERROR), true);
	}

	/**
	 * Documents stored for the flow, without the files of the module itself.
	 *
	 * @return	array<int,array<string,mixed>>	As dol_dir_list() returns them
	 */
	public function storedFiles() // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php'; // @phpstan-ignore requireOnce.fileNotFound
		$dir = Document::flowStorageDir((string) $this->document->provider, (string) $this->document->flow_id);

		return ($dir !== '' && is_dir($dir)) ? dol_dir_list($dir, 'files', 0, '', array('^(manifest|choices)\\.json$')) : array();
	}

	/**
	 * Read the stored document, then find the vendor and the product of each line.
	 *
	 * @param	?AbstractPDPProvider	$provider	Access point set up
	 * @return	bool								False when the document cannot be read, see $loadError
	 */
	public function load($provider)
	{
		global $langs;

		$this->choices = Document::readFlowChoices((string) $this->document->provider, (string) $this->document->flow_id);
		if ($this->document->processing_status == Document::PROCESSING_DOCS_PENDING) {
			$this->loadError = $langs->transnoentitiesnoconv("EInvoiceFlowDocumentsNotAvailable");
			return false;
		}
		if (empty($this->storedFiles())) {
			$this->loadError = $langs->transnoentitiesnoconv("EInvoiceFlowNoStoredDocument");
			return false;
		}
		if (!is_object($provider) || self::providerShortName($provider) != $this->document->provider) {
			$this->loadError = $langs->transnoentitiesnoconv("EInvoiceFlowOfAnotherAccessPoint", (string) $this->document->provider);
			return false;
		}
		$this->provider = $provider;

		try {
			$this->xml = (string) $provider->fetchFlowXml((string) $this->document->flow_id, false);
		} catch (Exception $e) {
			$this->loadError = $langs->transnoentitiesnoconv("FailedToGetFlowContent", (string) $this->document->flow_id).' - '.$e->getMessage();
			return false;
		}
		$protocolManager = new ProtocolManager($this->db);
		$detected = ($this->xml === '') ? '' : $protocolManager->detectProtocolFromContent($this->xml);
		$protocol = empty($detected) ? null : $protocolManager->getProtocol($detected);
		if (!is_object($protocol) || !method_exists($protocol, 'findThirdpartyFromEInvoiceSeller')) {
			$this->loadError = $langs->transnoentitiesnoconv("FailedToDetectProtocolOfFlow", (string) $this->document->flow_id);
			return false;
		}
		'@phan-var-force CIIProtocol $protocol';
		/** @var CIIProtocol $protocol */
		$this->protocol = $protocol;
		try {
			$this->header = $protocol->parseInvoiceHeader($this->xml);
			foreach ($protocol->parseInvoiceLines($this->xml) as $line) {
				$this->lines[Document::flowLineKey($line)] = $line;
			}
		} catch (Exception $e) {
			$this->loadError = $langs->transnoentitiesnoconv("FailedToParseFlowContent", (string) $this->document->flow_id).' - '.$e->getMessage();
			return false;
		}

		$this->resolveVendor();

		return true;
	}

	/**
	 * The vendor the import would take: the one a user chose for this invoice, else the one carrying the
	 * identifiers of the document.
	 *
	 * @return	void
	 */
	public function resolveVendor()
	{
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$this->vendorLookup = $this->protocol->findThirdpartyFromEInvoiceSeller($this->header);
		$this->vendorFoundId = max(0, (int) $this->vendorLookup['res']);
		$this->vendor = null;
		$this->vendorChosen = false;
		$socid = $this->vendorFoundId;
		if (!empty($this->choices['socid'])) {
			$socid = (int) $this->choices['socid'];
			$this->vendorChosen = true;
		}
		if ($socid > 0) {
			$vendor = new Societe($this->db);
			if ($vendor->fetch($socid) > 0) {
				$this->vendor = $vendor;
			}
		}
	}

	/**
	 * @return	int		Id of the vendor the import would take, 0 when none
	 */
	public function vendorId()
	{
		return is_object($this->vendor) ? (int) $this->vendor->id : 0;
	}

	/**
	 * The product the import would give a line, and how it is found.
	 *
	 * @param	string	$key	Key of the line
	 * @return	array{res:int,message:string,matchtype?:string,routingtype?:string,action?:string}	'res' > 0 the product, 0 none, < 0 an error the setup has to solve
	 */
	public function lineMatch($key)
	{
		$chosen = (int) ($this->choices['lines'][$key] ?? 0);
		if ($chosen > 0) {
			return array('res' => $chosen, 'message' => '', 'matchtype' => 'chosen');
		}
		if ($this->vendorId() <= 0 || !isset($this->lines[$key])) {
			return array('res' => 0, 'message' => '');
		}
		$line = $this->lines[$key];
		$line['supplierId'] = $this->vendorId();
		$line['businessProcessId'] = (string) ($this->header['businessProcessId'] ?? '');

		return $this->protocol->findProductFromEinvoiceLine($line);
	}

	/**
	 * What the product of a line is remembered on for the vendor: its vendor reference, as a buying price
	 * of the vendor, else its GTIN, else its label and unit, as a match of the module (EInvoicingMatch).
	 *
	 * @param	string	$key	Key of the line
	 * @return	array{type:string,value:string,label:string}	type 'ref', 'gtin', 'label', or '' when the line has none. value is what is stored, label what is shown.
	 */
	public function rememberKey($key)
	{
		$line = $this->lines[$key] ?? array();
		$ref = trim((string) ($line['prodsellerid'] ?? ''));
		if ($ref !== '') {
			return array('type' => 'ref', 'value' => $ref, 'label' => $ref);
		}
		$matchkey = EInvoicingMatch::lineKey($line);

		return array('type' => $matchkey['type'], 'value' => $matchkey['key'], 'label' => $matchkey['label']);
	}

	/**
	 * Product remembered for the vendor on what a line is remembered on.
	 *
	 * @param	array{type:string,value:string,label:string}	$remember	As rememberKey() gives it
	 * @return	int				Product, 0 when none
	 */
	public function rememberedProduct($remember)
	{
		if ($this->vendorId() <= 0 || $remember['type'] === '' || $remember['value'] === '') {
			return 0;
		}
		if ($remember['type'] != 'ref') {
			return EInvoicingMatch::find($this->db, EInvoicingMatch::OBJECT_PRODUCT, $this->vendorId(), $remember['type'], $remember['value']);
		}
		$sql = "SELECT fk_product FROM ".MAIN_DB_PREFIX."product_fournisseur_price";
		$sql .= " WHERE fk_soc = ".$this->vendorId()." AND ref_fourn = '".$this->db->escape($remember['value'])."'";
		$sql .= " AND entity IN (".getEntity('productsupplierprice').")";
		$sql .= $this->db->plimit(1);
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;

		return $obj ? (int) $obj->fk_product : 0;
	}

	/**
	 * Give a line a product for this invoice only.
	 *
	 * @param	string	$key		Key of the line
	 * @param	int		$productid	Product, 0 to take the choice back
	 * @return	bool
	 */
	public function setLineProduct($key, $productid)
	{
		if (!isset($this->lines[$key])) {
			return false;
		}
		if ($productid > 0) {
			$this->choices['lines'][$key] = (int) $productid;
		} else {
			unset($this->choices['lines'][$key]);
		}

		return Document::writeFlowChoices((string) $this->document->provider, (string) $this->document->flow_id, $this->choices);
	}

	/**
	 * The messages of the methods below are plain text: the page escapes them, the ajax calls show them as text.
	 *
	 * Remember the product of a line for the vendor: its vendor reference (or label) is recorded on the
	 * product as a buying price of the vendor, so the next invoices find it alone. The choice for this
	 * invoice is then no longer needed.
	 *
	 * @param	string	$key	Key of the line
	 * @param	User	$user	User
	 * @return	array{res:int,message:string,created?:bool}	1 remembered ('created' when the buying price is new), 0 nothing to remember it on, -1 refused (see message)
	 */
	public function rememberLine($key, $user)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$match = $this->lineMatch($key);
		$remember = $this->rememberKey($key);
		if ($match['res'] <= 0 || $this->vendorId() <= 0 || $remember['type'] === '') {
			return array('res' => 0, 'message' => $langs->transnoentitiesnoconv("EInvoiceNothingToRemember"));
		}
		$already = $this->rememberedProduct($remember);
		if ($already > 0 && $already != $match['res']) {
			return array('res' => -1, 'message' => $langs->transnoentitiesnoconv("EInvoiceVendorRefUsedByAnotherProduct", $remember['label']));
		}
		if ($already <= 0 && $remember['type'] != 'ref') {
			if (EInvoicingMatch::remember($this->db, EInvoicingMatch::OBJECT_PRODUCT, $this->vendorId(), $remember['type'], $remember['value'], (int) $match['res'], $remember['label'], $user) < 0) {
				return array('res' => -1, 'message' => $this->db->lasterror());
			}
		} elseif ($already <= 0 && $this->vendor instanceof Societe) {
			$line = $this->lines[$key];
			$unitprice = method_exists($this->protocol, 'resolveLineUnitPrice') ? (float) $this->protocol->resolveLineUnitPrice($line) : (float) ($line['netpriceamount'] ?? 0);
			$productfourn = new ProductFournisseur($this->db);
			$productfourn->id = (int) $match['res'];
			if ($productfourn->update_buyprice(1, $unitprice, $user, 'HT', $this->vendor, 0, $remember['value'], (float) ($line['rateApplicablePercent'] ?? 0)) < 0) {
				return array('res' => -1, 'message' => (string) $productfourn->error);
			}
		}
		$this->setLineProduct($key, 0);

		return array('res' => 1, 'created' => ($already <= 0), 'message' => $langs->transnoentitiesnoconv(self::rememberLangKey($remember['type'], 'EInvoiceRememberedOn'), $remember['label']));
	}

	/**
	 * Forget what was remembered for the vendor on a line: the buying price of the vendor carrying its
	 * reference (or label) on its product is removed. The line keeps the product for this invoice.
	 *
	 * @param	string	$key	Key of the line
	 * @param	User	$user	User
	 * @return	array{res:int,message:string}	1 forgotten, 0 nothing was remembered, -1 on error
	 */
	public function forgetLine($key, $user)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$match = $this->lineMatch($key);
		$remember = $this->rememberKey($key);
		if ($match['res'] <= 0 || $this->vendorId() <= 0 || $remember['type'] === '') {
			return array('res' => 0, 'message' => $langs->transnoentitiesnoconv("EInvoiceNothingToForget"));
		}
		if ($remember['type'] != 'ref') {
			if ($this->rememberedProduct($remember) != (int) $match['res']) {
				return array('res' => 0, 'message' => $langs->transnoentitiesnoconv("EInvoiceNothingToForget"));
			}
			if (EInvoicingMatch::forget($this->db, EInvoicingMatch::OBJECT_PRODUCT, $this->vendorId(), $remember['type'], $remember['value']) < 0) {
				return array('res' => -1, 'message' => $this->db->lasterror());
			}
			$this->setLineProduct($key, (int) $match['res']);

			return array('res' => 1, 'message' => $langs->transnoentitiesnoconv("EInvoiceForgotten", $remember['label']));
		}
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."product_fournisseur_price";
		$sql .= " WHERE fk_soc = ".$this->vendorId()." AND fk_product = ".((int) $match['res']);
		$sql .= " AND ref_fourn = '".$this->db->escape($remember['value'])."'";
		$sql .= " AND entity IN (".getEntity('productsupplierprice').")";
		$resql = $this->db->query($sql);
		$rowids = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$rowids[] = (int) $obj->rowid;
		}
		if (empty($rowids)) {
			return array('res' => 0, 'message' => $langs->transnoentitiesnoconv("EInvoiceNothingToForget"));
		}
		$productfourn = new ProductFournisseur($this->db);
		foreach ($rowids as $rowid) {
			if ($productfourn->remove_product_fournisseur_price($rowid) < 0) {
				return array('res' => -1, 'message' => (string) $productfourn->error);
			}
		}
		// Nothing changes for this invoice: the line keeps its product
		$this->setLineProduct($key, (int) $match['res']);

		return array('res' => 1, 'message' => $langs->transnoentitiesnoconv("EInvoiceForgotten", $remember['label']));
	}

	/**
	 * Create a product from a line, the way the import would create it, and give it to the line for
	 * this invoice.
	 *
	 * @param	string	$key		Key of the line
	 * @param	int		$type		Product::TYPE_PRODUCT or Product::TYPE_SERVICE
	 * @param	string	$ref		Reference
	 * @param	string	$label		Label
	 * @param	User	$user		User
	 * @return	array{res:int,message:string}	res = id of the product, < 0 on error
	 */
	public function createProductFromLine($key, $type, $ref, $label, $user)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$line = $this->lines[$key] ?? null;
		if ($line === null) {
			return array('res' => -1, 'message' => $langs->transnoentitiesnoconv("ErrorRecordNotFound"));
		}
		$product = new Product($this->db);
		$product->ref = trim($ref);
		$product->label = trim($label);
		$product->type = ($type == 1 ? 1 : 0);
		$product->ref_ext = trim((string) ($line['prodsellerid'] ?? ''));
		// Written by the vendor: kept as text, the product card prints a description that looks like HTML as is
		$product->description = dol_nl2br(dol_escape_htmltag(trim((string) ($line['proddesc'] ?? '')), 0, 1));
		$product->tva_tx = (float) ($line['rateApplicablePercent'] ?? 0);
		$product->status = 0;		// Not to sell
		$product->status_buy = 1;	// To buy
		if (isModEnabled('barcode') && $product->check_barcode('', $product->barcode_type_code) == -2) {
			$product->barcode = ((float) DOL_VERSION < 20) ? '-1' : 'auto';
		}
		if ($product->label === '') {
			return array('res' => -1, 'message' => $langs->transnoentitiesnoconv("ErrorFieldRequired", $langs->transnoentitiesnoconv("Label")));
		}
		if ($product->create($user) <= 0) {
			$langs->load('errors');
			return array('res' => -1, 'message' => implode(', ', array_map(array($langs, 'trans'), array_filter(array_merge(array($product->error), (array) $product->errors)))));
		}
		$this->setLineProduct($key, (int) $product->id);

		return array('res' => (int) $product->id, 'message' => $langs->transnoentitiesnoconv("EInvoiceProductCreated", $product->ref));
	}

	/**
	 * Make a thirdparty the vendor of this invoice.
	 *
	 * When no thirdparty carries the identifiers of the document, the chosen one gets them and the next
	 * invoices find it alone. When another one carries them, or the document gives none, the choice holds
	 * for this invoice only: two thirdparties carrying the same SIREN would be worse than the mistake.
	 *
	 * @param	Societe		$thirdparty		Thirdparty chosen
	 * @param	User		$user			User
	 * @return	array{res:int,message:string}	1 done, -1 refused (see message)
	 */
	public function setVendor($thirdparty, $user)
	{
		global $langs;

		$reason = ReceivedInvoiceVendor::blockingReason($thirdparty, $this->header);
		if ($reason !== '') {
			return array('res' => -1, 'message' => $langs->transnoentitiesnoconv($reason));
		}
		if ($this->vendorFoundId > 0 && $this->vendorFoundId == (int) $thirdparty->id) {
			unset($this->choices['socid']);
			$message = $langs->transnoentitiesnoconv("EInvoiceVendorChosenForThisInvoice", $thirdparty->name);
		} elseif ($this->vendorFoundId > 0) {
			$this->choices['socid'] = (int) $thirdparty->id;
			$message = $langs->transnoentitiesnoconv("EInvoiceVendorChosenForThisInvoice", $thirdparty->name);
		} else {
			$helper = new ReceivedInvoiceVendor($this->db);
			$res = $helper->attach($thirdparty, $this->header, $user);
			if ($res < 0) {
				return array('res' => -1, 'message' => (string) $thirdparty->error);
			}
			$addresskey = EInvoicingMatch::addressKey((string) ($this->header['sellerCommunicationUri'] ?? ''), (string) ($this->header['sellerCommunicationUriScheme'] ?? ''));
			if ($res > 0) {
				unset($this->choices['socid']);
				$message = $langs->transnoentitiesnoconv("EInvoiceVendorAttached", $thirdparty->name);
			} elseif (ReceivedInvoiceVendor::documentSiren($this->header) === '' && ReceivedInvoiceVendor::documentVat($this->header) === '' && $addresskey !== ''
				&& EInvoicingMatch::remember($this->db, EInvoicingMatch::OBJECT_THIRDPARTY, 0, EInvoicingMatch::TYPE_ADDRESS, $addresskey, (int) $thirdparty->id, (string) $this->header['sellerCommunicationUri'], $user) >= 0) {
				// No SIREN nor VAT number to give it: the vendor is found by its electronic address
				unset($this->choices['socid']);
				$message = $langs->transnoentitiesnoconv("EInvoiceVendorRememberedOnAddress", $thirdparty->name, (string) $this->header['sellerCommunicationUri']);
			} else {
				$this->choices['socid'] = (int) $thirdparty->id;
				$message = $langs->transnoentitiesnoconv("EInvoiceVendorChosenForThisInvoice", $thirdparty->name);
			}
		}
		// The products chosen for the lines were chosen for the previous vendor
		unset($this->choices['lines']);
		Document::writeFlowChoices((string) $this->document->provider, (string) $this->document->flow_id, $this->choices);

		return array('res' => 1, 'message' => $message);
	}

	/**
	 * What would make the import stop, said before it is tried.
	 *
	 * @param	bool		$withMissingLines	false: without the count of lines without product, a screen that
	 *											shows it already (badge of the lines) says the rest only
	 * @return	string[]	Reasons, empty when the import can go
	 */
	public function importBlockers($withMissingLines = true) // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		global $langs;

		$reasons = array();
		if ($this->vendorId() <= 0 && $this->vendorLookup['res'] >= 0 && !getDolGlobalInt('EINVOICING_THIRDPARTIES_AUTO_GENERATION')) {
			$reasons[] = $langs->transnoentitiesnoconv("EInvoiceBlockedNoVendor");
		}
		if ($this->vendorLookup['res'] < 0 && !$this->vendorChosen) {
			$reasons[] = (string) $this->vendorLookup['message'];
		}
		if ($this->vendorId() > 0) {
			$missing = 0;
			$errors = array();
			foreach (array_keys($this->lines) as $key) {
				$match = $this->lineMatch($key);
				if ($match['res'] < 0) {
					$errors[] = (string) $match['message'];
				} elseif ($match['res'] == 0 && !getDolGlobalInt('EINVOICING_PRODUCTS_AUTO_GENERATION') && !getDolGlobalInt('EINVOICING_IMPORT_AS_FREE_LINES')) {
					$missing++;
				}
			}
			if ($missing > 0 && $withMissingLines) {
				$reasons[] = $langs->transnoentitiesnoconv("EInvoiceBlockedLinesWithoutProduct", (string) $missing);
			}
			$reasons = array_merge($reasons, array_unique($errors));
		}

		return $reasons;
	}

	/**
	 * Supplier invoice of the vendor already holding the number of the document.
	 *
	 * @return	?FactureFournisseur
	 */
	public function existingInvoice()
	{
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$documentno = trim((string) ($this->header['documentno'] ?? ''));
		if ($this->vendorId() <= 0 || $documentno === '') {
			return null;
		}
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture_fourn";
		$sql .= " WHERE fk_soc = ".$this->vendorId()." AND ref_supplier = '".$this->db->escape($documentno)."'";
		$sql .= " AND entity IN (".getEntity('supplier_invoice').")";
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if (!$obj) {
			return null;
		}
		$invoice = new FactureFournisseur($this->db);

		return ($invoice->fetch((int) $obj->rowid) > 0) ? $invoice : null;
	}

	/**
	 * Translation key of a message about what a line is remembered on.
	 *
	 * @param	string	$type		'ref', 'gtin' or 'label'
	 * @param	string	$prefix		Start of the key
	 * @param	string	$suffix		End of the key
	 * @return	string
	 */
	private static function rememberLangKey($type, $prefix, $suffix = '')
	{
		$names = array('ref' => 'Ref', 'gtin' => 'Gtin', 'label' => 'Label');

		return $prefix.($names[$type] ?? 'Label').$suffix;
	}

	/**
	 * Cell "Dolibarr product" of a line: the product and how it is found, or what the import will do,
	 * with the actions the user has on it.
	 *
	 * @param	string	$key			Key of the line
	 * @param	bool	$canedit		The user may change it
	 * @param	bool	$cancreate		The user may create a product and remember it for the vendor
	 * @return	string					HTML
	 */
	public function renderProductCell($key, $canedit, $cancreate)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$canedit = $canedit && $this->isOpen() && $this->vendorId() > 0;
		$match = $this->lineMatch($key);
		$out = '<div class="flowproduct">';
		$how = '';
		if ($match['res'] > 0) {
			$product = new Product($this->db);
			$out .= '<span class="flowproductname">'.(($product->fetch((int) $match['res']) > 0) ? $product->getNomUrl(1) : $langs->trans("Product").' #'.((int) $match['res'])).'</span>';
			$matchtype = (string) ($match['matchtype'] ?? '');
			if ($matchtype == 'chosen') {
				$how = $langs->trans("EInvoiceProductChosenForThisInvoice");
			} elseif ($matchtype == 'defaultrouting') {
				$routingtype = (string) ($match['routingtype'] ?? '');
				$how = $langs->trans($routingtype == 'catchall' ? 'LineRoutedToCatchallProduct' : ($routingtype == 'service' ? 'LineRoutedToDefaultService' : 'LineRoutedToDefaultProduct'));
			} else {
				$remember = $this->rememberKey($key);
				if ($remember['type'] !== '' && $this->rememberedProduct($remember) == (int) $match['res']) {
					$how = $langs->trans(self::rememberLangKey($remember['type'], 'EInvoiceProductFoundBy'));
				} else {
					$how = $langs->trans("EInvoiceProductFoundAuto").' <span class="classfortooltip" title="'.self::tooltip((string) $match['message']).'">'.img_picto('', 'info').'</span>';
				}
			}
		} elseif ($match['res'] < 0) {
			$out .= img_warning('', 'class="pictofixedwidth"').'<span class="warning">'.dol_escape_htmltag((string) $match['message']).'</span>';
		} elseif ($this->vendorId() <= 0) {
			$out .= '<span class="opacitymedium">'.$langs->trans("EInvoiceProductNeedsTheVendor").'</span>';
		} elseif (getDolGlobalInt('EINVOICING_PRODUCTS_AUTO_GENERATION')) {
			$out .= img_picto('', 'info', 'class="pictofixedwidth"').$langs->trans("EInvoiceProductWillBeCreated");
		} elseif (getDolGlobalInt('EINVOICING_IMPORT_AS_FREE_LINES')) {
			$out .= img_picto('', 'info', 'class="pictofixedwidth"').$langs->trans("EInvoiceLineWillBeFree");
		} else {
			$out .= '<span class="flowproductmissing classfortooltip" title="'.self::tooltip($langs->transnoentitiesnoconv("EInvoiceProductNotFoundHelp")).'">'.img_warning('', 'class="pictofixedwidth"').$langs->trans("EInvoiceProductNotFound").'</span>';
		}

		if ($canedit) {
			$out .= ' <button type="button" class="flowcellbtn flowproductedit classfortooltip" data-line="'.$key.'" title="'.self::tooltip($langs->transnoentitiesnoconv("EInvoiceChangeProduct")).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv("EInvoiceChangeProduct")).'">'.img_picto('', 'edit', 'class="paddingrightonly"').'</button>';
			if ($match['res'] == 0 && $cancreate) {
				$out .= ' <button type="button" class="flowcellbtn flowproductcreate classfortooltip" data-line="'.$key.'" title="'.self::tooltip($langs->transnoentitiesnoconv("EInvoiceCreateProductFromLine")).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv("EInvoiceCreateProductFromLine")).'"><span class="fa fa-plus-circle"></span></button>';
			}
			if (($match['matchtype'] ?? '') == 'chosen') {
				$out .= ' <button type="button" class="flowcellbtn flowproductunset classfortooltip" data-line="'.$key.'" title="'.self::tooltip($langs->transnoentitiesnoconv("EInvoiceUnsetProduct")).'" aria-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv("EInvoiceUnsetProduct")).'"><span class="fa fa-undo"></span></button>';
			}
		}

		// Remembering for the vendor: offered on a product the line got otherwise than by its reference
		if ($match['res'] > 0 && $this->vendorId() > 0 && !in_array((string) ($match['matchtype'] ?? ''), array('defaultrouting'), true)) {
			$remember = $this->rememberKey($key);
			if ($remember['type'] !== '') {
				$remembered = ($this->rememberedProduct($remember) == (int) $match['res']);
				// Plain texts, escaped once for the tooltip and once for the attribute (see tooltip())
				$help = $langs->transnoentitiesnoconv(self::rememberLangKey($remember['type'], 'EInvoiceRememberOn', 'Help'), $this->vendor->name, $remember['label']);
				if ($remembered && $canedit && $cancreate) {
					$forgethelp = $langs->transnoentitiesnoconv("EInvoiceForgetHelp", $this->vendor->name, $remember['label']);
					$out .= ' <button type="button" class="flowcellbtn flowproductforget flowremembered classfortooltip" data-line="'.$key.'" aria-pressed="true" title="'.self::tooltip($forgethelp).'" aria-label="'.dol_escape_htmltag($forgethelp).'"><span class="fa fa-thumbtack"></span></button>';
				} elseif ($remembered) {
					$out .= ' <span class="flowremembered classfortooltip" title="'.self::tooltip($langs->transnoentitiesnoconv("EInvoiceRememberedHelp", $this->vendor->name)).'"><span class="fa fa-thumbtack"></span></span>';
				} elseif ($canedit && $cancreate) {
					$out .= ' <button type="button" class="flowcellbtn flowproductremember classfortooltip" data-line="'.$key.'" title="'.self::tooltip($help).'" aria-label="'.dol_escape_htmltag($help).'"><span class="fa fa-thumbtack opacitymedium"></span> <span class="small">'.$langs->trans("EInvoiceRemember").'</span></button>';
				}
			}
		}
		if ($how !== '') {
			$out .= '<div class="small opacitymedium">'.$how.'</div>';
		}
		$out .= '</div>';

		return $out;
	}

	/**
	 * Title attribute of a tooltip of Dolibarr (class classfortooltip) showing a plain text.
	 *
	 * The tooltip shows its title as HTML: the text is escaped once to be HTML, then once more to
	 * be the value of the attribute. A label of the invoice is shown as written, never as markup.
	 *
	 * @param	string	$text	Plain text, not encoded (transnoentitiesnoconv())
	 * @return	string			Value of the title attribute
	 */
	public static function tooltip($text)
	{
		return dol_escape_htmltag(dol_escape_htmltag((string) $text));
	}
}
