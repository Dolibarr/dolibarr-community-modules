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
 * \file		class/utils/ReceivedInvoiceArticles.class.php
 * \ingroup		einvoicing
 * \brief		The lines without product of all the received invoices waiting in the reception journal.
 */

require_once __DIR__.'/ReceivedInvoiceFlow.class.php';


/**
 * The lines without product of the received supplier invoices waiting in the reception journal, one
 * entry per article of a vendor: an article on several invoices is matched once, and what is matched is
 * remembered for the vendor, so every invoice carrying it gets its product.
 */
class ReceivedInvoiceArticles
{
	/** @var DoliDB */
	public $db;

	/**
	 * @var array<string,array{id:string,socid:int,remember:array{type:string,value:string,label:string},ref:string,label:string,unit:string,vat:float,unitprice:float,flows:array<int,string>,sample:array{rowid:int,key:string}}>	Articles to match, by id
	 */
	public $articles = array();

	/**
	 * @var array<int,ReceivedInvoiceFlow>	Flows waiting, by row of the journal
	 */
	public $flows = array();

	/**
	 * @var array<int,Societe>	Vendors of the articles, by id
	 */
	public $vendors = array();

	/**
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Read the received supplier invoices waiting in the journal of an access point, and their lines
	 * without product.
	 *
	 * @param	?AbstractPDPProvider	$provider	Access point
	 * @return	int							Number of invoices read
	 */
	public function load($provider)
	{
		global $conf;

		$this->articles = array();
		$this->flows = array();
		$this->vendors = array();
		if (!is_object($provider)) {
			return 0;
		}

		$statuses = array(Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_ERROR);
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		$sql .= " AND provider = '".$this->db->escape(ReceivedInvoiceFlow::providerShortName($provider))."'";
		$sql .= " AND flow_type = 'SupplierInvoice' AND flow_direction = 'In'";
		$sql .= " AND processing_status IN ('".implode("', '", array_map(array($this->db, 'escape'), $statuses))."')";
		$sql .= " ORDER BY updatedat ASC, rowid ASC";
		$resql = $this->db->query($sql);
		$rowids = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$rowids[] = (int) $obj->rowid;
		}

		foreach ($rowids as $rowid) {
			$document = new Document($this->db);
			if ($document->fetch($rowid) <= 0) {
				continue;
			}
			$flow = new ReceivedInvoiceFlow($this->db, $document);
			$flow->load($provider);
			$this->flows[$rowid] = $flow;
			$vendor = $flow->vendor;
			if ($flow->loadError !== '' || $flow->vendorId() <= 0 || !($vendor instanceof Societe)) {
				continue;
			}
			$socid = $flow->vendorId();
			$this->vendors[$socid] = $vendor;
			$documentno = trim((string) ($flow->header['documentno'] ?? ''));
			foreach ($flow->lines as $key => $line) {
				if ($flow->lineMatch($key)['res'] > 0) {
					continue;
				}
				$remember = $flow->rememberKey($key);
				if ($remember['type'] === '') {
					continue;	// Nothing to find it again by: matched on the screen of its invoice only
				}
				$id = md5($socid.'|'.$remember['type'].'|'.$remember['value']);
				if (!isset($this->articles[$id])) {
					$this->articles[$id] = array(
						'id' => $id,
						'socid' => $socid,
						'remember' => $remember,
						'ref' => trim((string) ($line['prodsellerid'] ?? '')),
						'label' => trim((string) ($line['prodname'] ?? '')),
						'unit' => trim((string) ($line['billedquantityunitcode'] ?? '')),
						'vat' => (float) ($line['rateApplicablePercent'] ?? 0),
						'unitprice' => method_exists($flow->protocol, 'resolveLineUnitPrice') ? (float) $flow->protocol->resolveLineUnitPrice($line) : (float) ($line['netpriceamount'] ?? 0),
						'flows' => array(),
						'sample' => array('rowid' => $rowid, 'key' => $key),
					);
				}
				$this->articles[$id]['flows'][$rowid] = ($documentno !== '' ? $documentno : (string) $document->flow_id);
			}
		}

		// By vendor, then by label
		$vendors = $this->vendors;
		uasort($this->articles, function ($a, $b) use ($vendors) {
			$cmp = strcasecmp((string) $vendors[$a['socid']]->name, (string) $vendors[$b['socid']]->name);
			return $cmp != 0 ? $cmp : strcasecmp($a['label'], $b['label']);
		});

		return count($this->flows);
	}

	/**
	 * Give an article a product, remembered for its vendor: every invoice carrying it gets it.
	 *
	 * @param	string	$id			Article
	 * @param	int		$productid	Product
	 * @param	User	$user		User
	 * @return	array{res:int,message:string}	1 remembered, -1 failed (the article keeps no product)
	 */
	public function assign($id, $productid, $user)
	{
		$article = $this->articles[$id];
		$flow = $this->flows[$article['sample']['rowid']];
		$key = $article['sample']['key'];
		$flow->setLineProduct($key, (int) $productid);
		$result = $flow->rememberLine($key, $user);
		if ($result['res'] <= 0) {
			// Not remembered: the choice is not left on one invoice of the article only
			$flow->setLineProduct($key, 0);
			return array('res' => -1, 'message' => (string) $result['message']);
		}

		return array('res' => 1, 'message' => (string) $result['message']);
	}

	/**
	 * Create the product of an article and remember it for its vendor.
	 *
	 * @param	string	$id			Article
	 * @param	int		$type		Product::TYPE_PRODUCT or Product::TYPE_SERVICE
	 * @param	string	$ref		Reference
	 * @param	string	$label		Label
	 * @param	User	$user		User
	 * @return	array{res:int,message:string,notremembered?:int}	res = id of the product, < 0 on error; notremembered when created but not remembered (see message)
	 */
	public function create($id, $type, $ref, $label, $user)
	{
		$article = $this->articles[$id];
		$flow = $this->flows[$article['sample']['rowid']];
		$key = $article['sample']['key'];
		$result = $flow->createProductFromLine($key, (int) $type, $ref, $label, $user);
		if ($result['res'] > 0) {
			$remembered = $flow->rememberLine($key, $user);
			if ($remembered['res'] <= 0) {
				return array('res' => (int) $result['res'], 'message' => (string) $remembered['message'], 'notremembered' => 1);
			}
		}

		return $result;
	}

	/**
	 * The invoices that no longer need anything to be imported.
	 *
	 * @return	int[]	Rows of the journal
	 */
	public function readyToImport() // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		$ready = array();
		foreach ($this->flows as $rowid => $flow) {
			if ($flow->loadError === '' && $flow->vendorId() > 0 && empty($flow->importBlockers())) {
				$ready[] = (int) $rowid;
			}
		}

		return $ready;
	}

	/**
	 * The invoices whose vendor has to be chosen before their lines can be matched.
	 *
	 * @return	int[]	Rows of the journal
	 */
	public function withoutVendor() // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		$rowids = array();
		foreach ($this->flows as $rowid => $flow) {
			if ($flow->loadError === '' && $flow->vendorId() <= 0) {
				$rowids[] = (int) $rowid;
			}
		}

		return $rowids;
	}
}
