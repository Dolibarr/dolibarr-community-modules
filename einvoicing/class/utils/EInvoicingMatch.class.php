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
 * \file		class/utils/EInvoicingMatch.class.php
 * \ingroup		einvoicing
 * \brief		What a user matched once on a received invoice, found again by the next ones.
 */


/**
 * Matches remembered in llx_einvoicing_match.
 *
 * The product of a line without vendor reference is remembered on its GTIN, else on its label and
 * unit, for its vendor. A label is a fragile key (one word changes and it is lost), so it is compared
 * normalized - case, accents, spaces, punctuation - and with the unit of the line: the same label by
 * the kilogram and by the piece need not be the same product.
 *
 * The vendor of an invoice carrying no SIREN nor VAT number is remembered on its electronic address.
 */
class EInvoicingMatch
{
	const OBJECT_PRODUCT = 'product';
	const OBJECT_THIRDPARTY = 'thirdparty';
	/** A buying price of the vendor (llx_product_fournisseur_price), see BuyPriceRules */
	const OBJECT_BUYPRICE = 'buyprice';

	const TYPE_GTIN = 'gtin';
	const TYPE_LABEL = 'label';
	const TYPE_ADDRESS = 'address';
	/** The reference a vendor writes on its invoices, when it is not the one of its buying price */
	const TYPE_VENDORREF = 'vendorref';

	/**
	 * Key of a label: lower case, no accent, words separated by one space, then the unit of the line.
	 *
	 * @param	string	$label	Label of the line (BT-153)
	 * @param	string	$unit	Unit code of the line (BT-130), as 'KGM' or 'C62'
	 * @return	string			Key, '' for an empty label
	 */
	public static function labelKey($label, $unit = '')
	{
		$text = dol_string_unaccent(trim((string) $label));
		$text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
		$text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
		if ($text === '') {
			return '';
		}
		$key = $text.'|'.strtoupper(trim((string) $unit));
		// A key longer than its column: its start, and a hash of the whole so it stays one key
		if (dol_strlen($key) > 255) {
			$key = dol_substr($key, 0, 222).'#'.md5($key);
		}

		return $key;
	}

	/**
	 * Key of an electronic address of a vendor (BT-34): its scheme and its value, compared without case.
	 *
	 * @param	string	$address	Address
	 * @param	string	$scheme		Scheme (EAS code)
	 * @return	string				Key, '' for an empty address
	 */
	public static function addressKey($address, $scheme = '')
	{
		$address = strtolower(trim((string) $address));
		if ($address === '') {
			return '';
		}

		return dol_substr(trim((string) $scheme).':'.$address, 0, 255);
	}

	/**
	 * What the product of a line without vendor reference is remembered on: its GTIN, else its label.
	 *
	 * @param	array<string,mixed>		$line	Line as the protocol parses it
	 * @return	array{type:string,key:string,label:string}	type '' when the line has neither
	 */
	public static function lineKey(array $line)
	{
		$gtin = trim((string) ($line['prodglobalid'] ?? ''));
		if ($gtin !== '') {
			return array('type' => self::TYPE_GTIN, 'key' => dol_substr(trim((string) ($line['prodglobalidtype'] ?? '')).':'.$gtin, 0, 255), 'label' => $gtin);
		}
		$label = trim((string) ($line['prodname'] ?? ''));
		$key = self::labelKey($label, (string) ($line['billedquantityunitcode'] ?? ''));
		if ($key !== '') {
			return array('type' => self::TYPE_LABEL, 'key' => $key, 'label' => dol_substr($label, 0, 255));
		}

		return array('type' => '', 'key' => '', 'label' => '');
	}

	/**
	 * Object remembered on a key.
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	string	$objectType		self::OBJECT_PRODUCT, self::OBJECT_THIRDPARTY or self::OBJECT_BUYPRICE
	 * @param	int		$socid			Vendor, 0 for a thirdparty
	 * @param	string	$matchType		Type of the key
	 * @param	string	$key			Key
	 * @return	int						Id of the object, 0 when none
	 */
	public static function find($db, $objectType, $socid, $matchType, $key)
	{
		global $conf;

		if ((string) $key === '') {
			return 0;
		}
		// Only an object that still exists: a product, a thirdparty or a buying price deleted since is not found
		$sql = "SELECT m.fk_object FROM ".$db->prefix()."einvoicing_match as m";
		$sql .= " INNER JOIN ".$db->prefix().($objectType == self::OBJECT_PRODUCT ? "product" : ($objectType == self::OBJECT_BUYPRICE ? "product_fournisseur_price" : "societe"))." as o ON o.rowid = m.fk_object";
		$sql .= " WHERE m.entity = ".((int) $conf->entity);
		$sql .= " AND m.fk_soc = ".((int) $socid);
		$sql .= " AND m.object_type = '".$db->escape($objectType)."'";
		$sql .= " AND m.match_type = '".$db->escape($matchType)."'";
		$sql .= " AND m.match_key = '".$db->escape($key)."'";
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? (int) $obj->fk_object : 0;
	}

	/**
	 * Remember an object on a key.
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	string	$objectType		self::OBJECT_PRODUCT, self::OBJECT_THIRDPARTY or self::OBJECT_BUYPRICE
	 * @param	int		$socid			Vendor, 0 for a thirdparty
	 * @param	string	$matchType		Type of the key
	 * @param	string	$key			Key
	 * @param	int		$objectId		Product or thirdparty
	 * @param	string	$label			What the key was made from, as the invoice wrote it
	 * @param	User	$user			User
	 * @return	int						1 remembered, 0 it was already, -1 the key holds another object, -2 on error
	 */
	public static function remember($db, $objectType, $socid, $matchType, $key, $objectId, $label, $user)
	{
		global $conf;

		if ((string) $key === '' || (int) $objectId <= 0) {
			return -2;
		}
		$already = self::find($db, $objectType, $socid, $matchType, $key);
		if ($already > 0) {
			return ($already == (int) $objectId) ? 0 : -1;
		}
		// A match left by an object deleted since holds the key: it goes
		self::forget($db, $objectType, $socid, $matchType, $key);
		$sql = "INSERT INTO ".$db->prefix()."einvoicing_match (entity, fk_soc, object_type, match_type, match_key, fk_object, label, date_creation, fk_user_creat)";
		$sql .= " VALUES (".((int) $conf->entity).", ".((int) $socid).", '".$db->escape($objectType)."', '".$db->escape($matchType)."',";
		$sql .= " '".$db->escape($key)."', ".((int) $objectId).", '".$db->escape(dol_substr((string) $label, 0, 255))."', '".$db->idate(dol_now())."', ".((int) $user->id).")";

		return $db->query($sql) ? 1 : -2;
	}

	/**
	 * Forget what is remembered on a key.
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	string	$objectType		self::OBJECT_PRODUCT, self::OBJECT_THIRDPARTY or self::OBJECT_BUYPRICE
	 * @param	int		$socid			Vendor, 0 for a thirdparty
	 * @param	string	$matchType		Type of the key
	 * @param	string	$key			Key
	 * @return	int						1 forgotten, 0 nothing was remembered, -1 on error
	 */
	public static function forget($db, $objectType, $socid, $matchType, $key)
	{
		global $conf;

		$sql = "DELETE FROM ".$db->prefix()."einvoicing_match";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		$sql .= " AND fk_soc = ".((int) $socid);
		$sql .= " AND object_type = '".$db->escape($objectType)."'";
		$sql .= " AND match_type = '".$db->escape($matchType)."'";
		$sql .= " AND match_key = '".$db->escape($key)."'";
		$resql = $db->query($sql);
		if (!$resql) {
			return -1;
		}

		return $db->affected_rows($resql) > 0 ? 1 : 0;
	}

	/**
	 * Forget a match by its row, for the list of the matches.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$rowid	Row
	 * @return	int				1 forgotten, 0 not found, -1 on error
	 */
	public static function forgetRow($db, $rowid)
	{
		global $conf;

		$resql = $db->query("DELETE FROM ".$db->prefix()."einvoicing_match WHERE rowid = ".((int) $rowid)." AND entity = ".((int) $conf->entity));
		if (!$resql) {
			return -1;
		}

		return $db->affected_rows($resql) > 0 ? 1 : 0;
	}
}
