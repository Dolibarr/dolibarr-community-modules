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
 * \file		einvoicing/class/utils/BuyPriceRules.class.php
 * \ingroup		einvoicing
 * \brief		What the import of a received invoice may write in the buying prices of its vendor.
 */

require_once __DIR__.'/EInvoicingMatch.class.php';

/**
 * Two decisions, taken apart because they do not weigh the same:
 * - learn: add the reference of a line as a new buying price of the vendor on its product, so the next
 *   invoices find the product by it;
 * - price: write the price of a line on the buying price that already carries its reference. An invoice
 *   does not say whether its price is the usual one or a special one granted on an order, so this one is
 *   a choice, never a habit the module takes alone.
 *
 * Each one is decided, from the most general to the most precise, by the setup of the module, then by
 * the rule of the vendor (llx_einvoicing_extrafields of the thirdparty, shown on its card), then by the choice made on the line of the screen
 * of the received invoice (choices.json of the flow).
 *
 * A vendor may also invoice under a reference that is not the one of its buying price (the one ordered
 * by): the invoiced reference is then linked to that buying price (an alias, see EInvoicingMatch), and
 * is never added as a buying price of its own.
 */
class BuyPriceRules
{
	const LEARN = 'learn';
	const PRICE = 'price';

	/** @var array<string,string>	Constant of the setup of each decision */
	const SETUP_CONSTANTS = array(
		self::LEARN => 'EINVOICING_RECEPTION_LEARN_SUPPLIER_REFS',
		self::PRICE => 'EINVOICING_RECEPTION_UPDATE_SUPPLIER_PRICES',
	);
	/** @var array<string,string>	Name, in llx_einvoicing_extrafields (element_type 'societe'), of the rule of a vendor of each decision: '1' yes, '0' no, no row as the setup says */
	const RULE_NAMES = array(
		self::LEARN => 'buyprice_learn_refs',
		self::PRICE => 'buyprice_update_prices',
	);
	/** Set once the two constants of the setup are written, see materializeSetup() */
	const SETUP_DONE_CONSTANT = 'EINVOICING_RECEPTION_BUYPRICE_SETUP_DONE';

	/** @var array<int,array{learn:?int,price:?int}>	Rules of the vendors already read */
	private static $rules = array();

	/**
	 * What the setup of the module decides.
	 *
	 * The import wrote the references and the prices on every invoice before the two options existed.
	 * Until they are written (activation of the module, or opening of its setup), an installation that
	 * already received invoices keeps doing it, and a new one writes nothing.
	 *
	 * @param	string	$what	self::LEARN or self::PRICE
	 * @return	bool
	 */
	public static function setupDecision($what)
	{
		if (!getDolGlobalString(self::SETUP_DONE_CONSTANT)) {
			return self::legacyDefault();
		}

		return getDolGlobalInt(self::SETUP_CONSTANTS[$what] ?? '') > 0;
	}

	/**
	 * @return	bool	The installation was set up with an access point before the two options existed
	 */
	private static function legacyDefault()
	{
		return getDolGlobalString('EINVOICING_PDP') !== '';
	}

	/**
	 * Write the two options of the setup, once: an installation that already used the module keeps
	 * what the import did, a new one starts with nothing written. Done again, it changes nothing, the
	 * constant marking it done staying when the module is disabled.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	void
	 */
	public static function materializeSetup($db)
	{
		global $conf;

		if (getDolGlobalString(self::SETUP_DONE_CONSTANT)) {
			return;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php'; // @phpstan-ignore requireOnce.fileNotFound
		$value = self::legacyDefault() ? '1' : '0';
		foreach (self::SETUP_CONSTANTS as $constant) {
			if (getDolGlobalString($constant) === '') {
				dolibarr_set_const($db, $constant, $value, 'chaine', 0, '', $conf->entity);
			}
		}
		dolibarr_set_const($db, self::SETUP_DONE_CONSTANT, '1', 'chaine', 0, '', $conf->entity);
	}

	/**
	 * Rule of a vendor: null where the setup decides.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$socid	Vendor
	 * @return	array{learn:?int,price:?int}
	 */
	public static function vendorRule($db, $socid)
	{
		$socid = (int) $socid;
		if (!isset(self::$rules[$socid])) {
			self::$rules[$socid] = array(self::LEARN => null, self::PRICE => null);
			if ($socid > 0) {
				$sql = "SELECT name, value FROM ".$db->prefix()."einvoicing_extrafields";
				$sql .= " WHERE element_type = 'societe' AND element_id = ".((int) $socid);
				$sql .= " AND name IN ('".$db->escape(self::RULE_NAMES[self::LEARN])."', '".$db->escape(self::RULE_NAMES[self::PRICE])."')";
				$resql = $db->query($sql);
				while ($resql && ($obj = $db->fetch_object($resql))) {
					$what = array_search((string) $obj->name, self::RULE_NAMES, true);
					if ($what !== false && in_array((string) $obj->value, array('0', '1'), true)) {
						self::$rules[$socid][$what] = (int) $obj->value;
					}
				}
			}
		}

		return self::$rules[$socid];
	}

	/**
	 * Set the rule of a vendor. A decision left to the setup has no row; both left to it, the vendor
	 * has no rule any more.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$socid	Vendor
	 * @param	?int	$learn	1 yes, 0 no, null as the setup says
	 * @param	?int	$price	1 yes, 0 no, null as the setup says
	 * @param	User	$user	User
	 * @return	int				1 done, -1 on error
	 */
	public static function setVendorRule($db, $socid, $learn, $price, $user)
	{
		$socid = (int) $socid;
		unset(self::$rules[$socid]);
		if ($socid <= 0) {
			return -1;
		}
		foreach (array(self::LEARN => $learn, self::PRICE => $price) as $what => $value) {
			$where = " WHERE element_type = 'societe' AND element_id = ".((int) $socid)." AND name = '".$db->escape(self::RULE_NAMES[$what])."'";
			if ($value === null) {
				$sql = "DELETE FROM ".$db->prefix()."einvoicing_extrafields".$where;
			} else {
				$value = ((int) $value > 0 ? '1' : '0');
				$resql = $db->query("SELECT rowid FROM ".$db->prefix()."einvoicing_extrafields".$where);
				if (!$resql) {
					return -1;
				}
				if ($db->fetch_object($resql)) {
					$sql = "UPDATE ".$db->prefix()."einvoicing_extrafields SET value = '".$value."', fk_user_modif = ".((int) $user->id).$where;
				} else {
					$sql = "INSERT INTO ".$db->prefix()."einvoicing_extrafields (element_id, element_type, name, value, date_creation, fk_user_creat)";
					$sql .= " VALUES (".((int) $socid).", 'societe', '".$db->escape(self::RULE_NAMES[$what])."', '".$value."', '".$db->idate(dol_now())."', ".((int) $user->id).")";
				}
			}
			if (!$db->query($sql)) {
				return -1;
			}
		}

		return 1;
	}

	/**
	 * What is decided for a vendor, before any choice on a line.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$socid	Vendor
	 * @param	string	$what	self::LEARN or self::PRICE
	 * @return	bool
	 */
	public static function vendorDecision($db, $socid, $what)
	{
		$rule = self::vendorRule($db, $socid);
		if ($rule[$what] !== null) {
			return $rule[$what] > 0;
		}

		return self::setupDecision($what);
	}

	/**
	 * What is decided for a line: the choice made on it, else what is decided for its vendor.
	 *
	 * @param	DoliDB					$db			Database handler
	 * @param	int						$socid		Vendor
	 * @param	array<string,mixed>		$choices	Choices of the flow, see Document::readFlowChoices()
	 * @param	string					$key		Key of the line, see Document::flowLineKey()
	 * @param	string					$what		self::LEARN or self::PRICE
	 * @return	bool
	 */
	public static function lineDecision($db, $socid, array $choices, $key, $what)
	{
		if (isset($choices[$what]) && is_array($choices[$what]) && isset($choices[$what][$key])) {
			return (int) $choices[$what][$key] > 0;
		}

		return self::vendorDecision($db, $socid, $what);
	}

	/**
	 * Buying price of the vendor carrying a reference on a product: the one of the smallest quantity.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$socid		Vendor
	 * @param	int		$productid	Product, 0 for any product
	 * @param	string	$ref		Reference of the vendor
	 * @return	?array{rowid:int,productid:int,ref:string,quantity:float,unitprice:float,discount:float,netunitprice:float}
	 */
	public static function buyPrice($db, $socid, $productid, $ref)
	{
		$ref = trim((string) $ref);
		if ((int) $socid <= 0 || $ref === '') {
			return null;
		}
		$sql = "SELECT rowid, fk_product, ref_fourn, quantity, unitprice, remise_percent FROM ".$db->prefix()."product_fournisseur_price";
		$sql .= " WHERE fk_soc = ".((int) $socid)." AND ref_fourn = '".$db->escape($ref)."'";
		if ((int) $productid > 0) {
			$sql .= " AND fk_product = ".((int) $productid);
		}
		$sql .= " AND entity IN (".getEntity('productsupplierprice').")";
		$sql .= " ORDER BY quantity ASC, rowid ASC".$db->plimit(1);
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? self::buyPriceRow($obj) : null;
	}

	/**
	 * A buying price by its row.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$rowid	Row of llx_product_fournisseur_price
	 * @param	int		$socid	Vendor it has to be of
	 * @return	?array{rowid:int,productid:int,ref:string,quantity:float,unitprice:float,discount:float,netunitprice:float}
	 */
	public static function buyPriceById($db, $rowid, $socid)
	{
		$sql = "SELECT rowid, fk_product, ref_fourn, quantity, unitprice, remise_percent FROM ".$db->prefix()."product_fournisseur_price";
		$sql .= " WHERE rowid = ".((int) $rowid)." AND fk_soc = ".((int) $socid);
		$sql .= " AND entity IN (".getEntity('productsupplierprice').")";
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? self::buyPriceRow($obj) : null;
	}

	/**
	 * @param	object	$obj	Row read
	 * @return	array{rowid:int,productid:int,ref:string,quantity:float,unitprice:float,discount:float,netunitprice:float}
	 */
	private static function buyPriceRow($obj)
	{
		$unitprice = (float) $obj->unitprice;
		$discount = (float) $obj->remise_percent;

		return array(
			'rowid' => (int) $obj->rowid,
			'productid' => (int) $obj->fk_product,
			'ref' => (string) $obj->ref_fourn,
			'quantity' => (float) $obj->quantity,
			'unitprice' => $unitprice,
			'discount' => $discount,
			// The price the vendor bills once its discount is taken: the one an invoice line compares to
			'netunitprice' => $unitprice * (1 - $discount / 100),
		);
	}

	/**
	 * Whether two unit prices are the same once rounded as the unit prices of Dolibarr.
	 *
	 * @param	float	$a	Price
	 * @param	float	$b	Price
	 * @return	bool
	 */
	public static function samePrice($a, $b)
	{
		return price2num($a, 'MU') == price2num($b, 'MU');
	}

	/**
	 * Buying price an invoiced reference of a vendor is linked to (alias).
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$socid	Vendor
	 * @param	string	$ref	Reference written on the invoice
	 * @return	?array{rowid:int,productid:int,ref:string,quantity:float,unitprice:float,discount:float,netunitprice:float}
	 */
	public static function aliasOf($db, $socid, $ref)
	{
		$ref = trim((string) $ref);
		if ((int) $socid <= 0 || $ref === '') {
			return null;
		}
		$rowid = EInvoicingMatch::find($db, EInvoicingMatch::OBJECT_BUYPRICE, (int) $socid, EInvoicingMatch::TYPE_VENDORREF, $ref);

		return ($rowid > 0) ? self::buyPriceById($db, $rowid, (int) $socid) : null;
	}

	/**
	 * Link an invoiced reference of a vendor to one of its buying prices.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$socid		Vendor
	 * @param	string	$ref		Reference written on the invoice
	 * @param	int		$rowid		Buying price of the vendor
	 * @param	User	$user		User
	 * @return	int					1 linked, -1 refused (the reference is a buying price itself, or the buying price is not of the vendor), -2 on error
	 */
	public static function setAlias($db, $socid, $ref, $rowid, $user)
	{
		$ref = trim((string) $ref);
		$target = self::buyPriceById($db, $rowid, $socid);
		if ($ref === '' || $target === null || $target['ref'] === $ref || self::buyPrice($db, $socid, 0, $ref) !== null) {
			return -1;
		}
		EInvoicingMatch::forget($db, EInvoicingMatch::OBJECT_BUYPRICE, (int) $socid, EInvoicingMatch::TYPE_VENDORREF, $ref);

		return EInvoicingMatch::remember($db, EInvoicingMatch::OBJECT_BUYPRICE, (int) $socid, EInvoicingMatch::TYPE_VENDORREF, $ref, (int) $rowid, $ref, $user) >= 0 ? 1 : -2;
	}

	/**
	 * Undo the link of an invoiced reference.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$socid	Vendor
	 * @param	string	$ref	Reference written on the invoice
	 * @return	int				1 done, 0 there was none, -1 on error
	 */
	public static function removeAlias($db, $socid, $ref)
	{
		return EInvoicingMatch::forget($db, EInvoicingMatch::OBJECT_BUYPRICE, (int) $socid, EInvoicingMatch::TYPE_VENDORREF, trim((string) $ref));
	}

	/**
	 * Buying prices of a vendor matching a search, to link an invoiced reference to one of them.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$socid		Vendor
	 * @param	string	$search		Searched in the reference of the vendor and in the product
	 * @param	string	$exclude	Reference not to offer (the invoiced one)
	 * @return	array<int,array{id:int,ref:string,label:string,blocked:string}>
	 */
	public static function searchVendorRefs($db, $socid, $search, $exclude = '')
	{
		$results = array();
		$search = trim((string) $search);
		if ((int) $socid <= 0 || dol_strlen($search) < 2) {
			return $results;
		}
		$sql = "SELECT pfp.rowid, pfp.ref_fourn, p.ref, p.label FROM ".$db->prefix()."product_fournisseur_price as pfp";
		$sql .= " INNER JOIN ".$db->prefix()."product as p ON p.rowid = pfp.fk_product";
		$sql .= " WHERE pfp.fk_soc = ".((int) $socid);
		$sql .= " AND pfp.entity IN (".getEntity('productsupplierprice').")";
		$sql .= " AND pfp.ref_fourn IS NOT NULL AND pfp.ref_fourn <> ''";
		if ((string) $exclude !== '') {
			$sql .= " AND pfp.ref_fourn <> '".$db->escape((string) $exclude)."'";
		}
		$sql .= natural_search(array('pfp.ref_fourn', 'p.ref', 'p.label'), $search);
		$sql .= " ORDER BY pfp.ref_fourn ASC, pfp.quantity ASC".$db->plimit(40);
		$resql = $db->query($sql);
		$seen = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			// One choice per reference: its other quantities are the same reference
			$refkey = $obj->ref_fourn.'|'.$obj->ref;
			if (isset($seen[$refkey]) || count($results) >= 20) {
				continue;
			}
			$seen[$refkey] = 1;
			$results[] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref_fourn, 'label' => $obj->ref.' - '.$obj->label, 'blocked' => '');
		}

		return $results;
	}

	/**
	 * Write the buying price of an imported line, as decided.
	 *
	 * @param	DoliDB					$db			Database handler
	 * @param	User					$user		User
	 * @param	Societe					$vendor		Vendor
	 * @param	array{productId:int,unitPrice:float,refFourn:string,tvaTx:float,lineKey?:string}	$entry	Line imported
	 * @param	array<string,mixed>		$choices	Choices of the flow, see Document::readFlowChoices()
	 * @return	array{res:int,status:string,message:string}	res < 0 on error. status: 'learned', 'updated', 'unchanged', 'notlearned', 'notupdated'
	 */
	public static function applyToImportedLine($db, $user, $vendor, array $entry, array $choices)
	{
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$socid = (int) $vendor->id;
		$key = (string) ($entry['lineKey'] ?? '');
		$unitprice = (float) $entry['unitPrice'];
		$existing = self::buyPrice($db, $socid, (int) $entry['productId'], (string) $entry['refFourn']);
		if ($existing === null) {
			if (!self::lineDecision($db, $socid, $choices, $key, self::LEARN)) {
				return array('res' => 0, 'status' => 'notlearned', 'message' => '');
			}
			$productfourn = new ProductFournisseur($db);
			$productfourn->id = (int) $entry['productId'];
			if ($productfourn->update_buyprice(1, $unitprice, $user, 'HT', $vendor, 0, (string) $entry['refFourn'], (float) $entry['tvaTx']) < 0) {
				return array('res' => -1, 'status' => '', 'message' => (string) $productfourn->error);
			}

			return array('res' => 1, 'status' => 'learned', 'message' => '');
		}
		if (self::samePrice($existing['netunitprice'], $unitprice)) {
			return array('res' => 0, 'status' => 'unchanged', 'message' => '');
		}
		if (!self::lineDecision($db, $socid, $choices, $key, self::PRICE)) {
			return array('res' => 0, 'status' => 'notupdated', 'message' => '');
		}

		return self::updateBuyPrice($db, $user, $vendor, $existing['rowid'], $unitprice);
	}

	/**
	 * Write a unit price on a buying price, keeping its quantity, its discount and its other conditions:
	 * the price written is the one that, once its discount taken, gives the price of the invoice.
	 *
	 * @param	DoliDB		$db			Database handler
	 * @param	User		$user		User
	 * @param	Societe		$vendor		Vendor
	 * @param	int			$rowid		Buying price
	 * @param	float		$unitprice	Unit price billed, discount taken
	 * @return	array{res:int,status:string,message:string}
	 */
	public static function updateBuyPrice($db, $user, $vendor, $rowid, $unitprice)
	{
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$current = new ProductFournisseur($db);
		if ($current->fetch_product_fournisseur_price((int) $rowid) <= 0) {
			return array('res' => -1, 'status' => '', 'message' => (string) $current->error);
		}
		$discount = (float) $current->fourn_remise_percent;
		if ($discount >= 100) {
			return array('res' => 0, 'status' => 'notupdated', 'message' => '');
		}
		$quantity = max(1, (float) $current->fourn_qty);
		$listprice = $unitprice / (1 - $discount / 100);

		$productfourn = new ProductFournisseur($db);
		$productfourn->id = (int) $current->product_id;
		$productfourn->product_fourn_price_id = (int) $rowid;
		$result = $productfourn->update_buyprice(
			$quantity,
			(float) price2num($listprice * $quantity, 'MU'),
			$user,
			'HT',
			$vendor,
			$current->fk_availability,
			(string) $current->ref_supplier,
			(float) $current->fourn_tva_tx,
			(float) $current->fourn_charges,
			$discount,
			(float) $current->fourn_remise,
			(int) $current->fourn_tva_npr,
			(int) $current->delivery_time_days,
			(string) $current->supplier_reputation,
			array(),
			(string) $current->default_vat_code,
			0,
			'HT',
			1,
			'',
			(string) $current->desc_supplier
		);
		if ($result < 0) {
			return array('res' => -1, 'status' => '', 'message' => (string) $productfourn->error);
		}

		return array('res' => 1, 'status' => 'updated', 'message' => '');
	}
}
