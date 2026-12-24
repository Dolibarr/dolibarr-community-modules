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
 * \file		einvoicing/class/utils/ReceivedInvoiceVendor.class.php
 * \ingroup		einvoicing
 * \brief		The vendor of a received invoice that no thirdparty carries the identifiers of: the
 *				thirdparties that look like it, and attaching it to one of them.
 */

/**
 * A received invoice is attached to its vendor on structured identifiers only (SIREN, SIRET, VAT
 * number). When no thirdparty carries them, the vendor may still exist: typed without its SIREN,
 * under another name, as a customer only. The thirdparties that look like it are offered here, and
 * the one the user chooses gets the identifiers of the document, so the next invoices find it alone.
 *
 * Nothing is attached on a name: a thirdparty carrying another SIREN or VAT number is shown, but
 * it cannot be chosen.
 */
class ReceivedInvoiceVendor
{
	/** Words that say what a company is, not which one */
	const NAME_STOP_WORDS = array(
		'sa', 'sas', 'sasu', 'sarl', 'eurl', 'eirl', 'ei', 'sci', 'snc', 'scop', 'scm', 'selarl', 'sca', 'gie',
		'gmbh', 'ag', 'kg', 'ltd', 'limited', 'llc', 'inc', 'corp', 'plc', 'srl', 'spa', 'sl', 'bv', 'nv',
		'cie', 'co', 'company', 'societe', 'ste', 'ets', 'etablissements', 'et', 'and', 'de', 'du', 'des',
		'la', 'le', 'les', 'l', 'd', 'the', 'of', 'en',
	);

	/** Number of thirdparties offered */
	const MAX_CANDIDATES = 8;

	/** @var DoliDB */
	private $db;

	/**
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Name reduced to what identifies the company: lower case, no accent, no punctuation, no legal form.
	 *
	 * @param	string	$name	Company name
	 * @return	string[]		Its significant words
	 */
	public static function nameWords($name) // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		$name = dol_strtolower(dol_string_unaccent((string) $name));
		$name = str_replace('.', '', $name);	// S.A.S. is SAS
		$name = (string) preg_replace('/[^a-z0-9]+/', ' ', $name);
		$words = array();
		foreach (explode(' ', $name) as $word) {
			if ($word !== '' && !in_array($word, self::NAME_STOP_WORDS, true)) {
				$words[] = $word;
			}
		}

		return $words;
	}

	/**
	 * SIREN of the vendor, read from the document: its legal identifier, its SIRET, or its French VAT number.
	 *
	 * @param	array<string,mixed>	$header		Parsed header of the document
	 * @return	string				9 digits, empty when the document does not give it
	 */
	public static function documentSiren(array $header)
	{
		$candidates = array();
		if (($header['sellerLegalOrgScheme'] ?? '') == '0002') {
			$candidates[] = (string) ($header['sellerLegalOrgId'] ?? '');
		}
		$globalIds = (is_array($header['sellerGlobalIds'] ?? null) ? $header['sellerGlobalIds'] : array());
		$candidates[] = (string) ($globalIds['0002'] ?? '');
		$candidates[] = substr(preg_replace('/\D/', '', (string) ($globalIds['0009'] ?? '')), 0, 9);
		foreach ($candidates as $candidate) {
			$digits = preg_replace('/\D/', '', $candidate);
			if (strlen($digits) == 9) {
				return $digits;
			}
		}
		$vat = self::normalizedVat(self::documentVat($header));
		if (preg_match('/^FR[0-9A-Z]{2}(\d{9})$/', $vat, $reg)) {
			return $reg[1];
		}

		return '';
	}

	/**
	 * VAT number of the vendor, read from the document.
	 *
	 * @param	array<string,mixed>	$header		Parsed header of the document
	 * @return	string
	 */
	public static function documentVat(array $header)
	{
		$vat = (string) ($header['sellerTaxRegistations']['VA'] ?? '');
		if ($vat === '') {
			$vat = (string) ($header['sellervatnumber'] ?? '');
		}

		return self::normalizedVat($vat);
	}

	/**
	 * @param	string	$vat	VAT number as written
	 * @return	string			Upper case, without spaces and separators
	 */
	public static function normalizedVat($vat)
	{
		return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $vat));
	}

	/**
	 * Why a thirdparty cannot be the vendor of the document: it carries another SIREN or VAT number.
	 *
	 * @param	object				$thirdparty		Thirdparty (rowid or id, idprof1, tva_intra)
	 * @param	array<string,mixed>	$header			Parsed header of the document
	 * @return	string								Translation key of the reason, empty when it can be
	 */
	public static function blockingReason($thirdparty, array $header)
	{
		$siren = self::documentSiren($header);
		$ownSiren = (string) preg_replace('/\D/', '', (string) ($thirdparty->idprof1 ?? ''));
		if ($siren !== '' && strlen($ownSiren) == 9 && $ownSiren !== $siren) {
			return 'EInvoiceVendorOtherSiren';
		}
		$vat = self::documentVat($header);
		$ownVat = self::normalizedVat((string) ($thirdparty->tva_intra ?? ''));
		if ($vat !== '' && $ownVat !== '' && $ownVat !== $vat) {
			return 'EInvoiceVendorOtherVat';
		}

		return '';
	}

	/**
	 * Thirdparties that look like the vendor of the document, suppliers and customers alike, the
	 * closest first.
	 *
	 * @param	array<string,mixed>	$header		Parsed header of the document
	 * @return	list<array{id:int,name:string,alias:string,supplier:int,customer:int,idprof1:string,tva_intra:string,zip:string,town:string,score:int,blocked:string}>
	 */
	public function findCandidates(array $header)
	{
		$docWords = array_values(array_unique(array_merge(self::nameWords((string) ($header['sellername'] ?? '')), self::nameWords((string) ($header['sellerTradingName'] ?? '')))));
		$zip = trim((string) ($header['sellerpostcode'] ?? ''));
		$town = dol_strtolower(dol_string_unaccent(trim((string) ($header['sellercity'] ?? ''))));

		$where = array();
		foreach (array_slice($docWords, 0, 4) as $word) {
			if (strlen($word) >= 3) {
				$where[] = "s.nom LIKE '%".$this->db->escape($this->db->escapeforlike($word))."%'";
				$where[] = "s.name_alias LIKE '%".$this->db->escape($this->db->escapeforlike($word))."%'";
			}
		}
		if ($zip !== '') {
			$where[] = "s.zip = '".$this->db->escape($zip)."'";
		}
		if (empty($where)) {
			return array();
		}

		$sql = "SELECT s.rowid, s.nom, s.name_alias, s.fournisseur, s.client, s.siren as idprof1, s.tva_intra, s.zip, s.town";
		$sql .= " FROM ".MAIN_DB_PREFIX."societe as s";
		$sql .= " WHERE s.entity IN (".getEntity('societe').")";
		$sql .= " AND s.status = 1";
		$sql .= " AND (".implode(' OR ', $where).")";
		$sql .= $this->db->plimit(200);
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return array();
		}

		$docName = implode(' ', $docWords);
		$candidates = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$score = 0;
			foreach (array((string) $obj->nom, (string) $obj->name_alias) as $name) {
				$ownName = implode(' ', self::nameWords($name));
				if ($ownName === '' || $docName === '') {
					continue;
				}
				similar_text($docName, $ownName, $percent);
				$common = count(array_intersect($docWords, self::nameWords($name)));
				$score = max($score, (int) round($percent) + 10 * $common);
			}
			if ($zip !== '' && $zip == $obj->zip) {
				$score += 15;
			}
			if ($town !== '' && $town == dol_strtolower(dol_string_unaccent((string) $obj->town))) {
				$score += 10;
			}
			if ($score < 50) {
				continue;
			}
			$candidates[] = array(
				'id' => (int) $obj->rowid,
				'name' => (string) $obj->nom,
				'alias' => (string) $obj->name_alias,
				'supplier' => (int) $obj->fournisseur,
				'customer' => (int) $obj->client,
				'idprof1' => (string) $obj->idprof1,
				'tva_intra' => (string) $obj->tva_intra,
				'zip' => (string) $obj->zip,
				'town' => (string) $obj->town,
				'score' => $score,
				'blocked' => self::blockingReason($obj, $header),
			);
		}
		$this->db->free($resql);

		usort($candidates, function ($a, $b) {
			return $b['score'] - $a['score'];
		});

		return array_slice($candidates, 0, self::MAX_CANDIDATES);
	}

	/**
	 * Make a thirdparty the vendor of the document: it gets the SIREN and VAT number of the document
	 * where it has none, and becomes a supplier. The next invoices of that vendor find it alone.
	 *
	 * @param	Societe				$thirdparty		Thirdparty chosen by the user
	 * @param	array<string,mixed>	$header			Parsed header of the document
	 * @param	User				$user			User attaching it
	 * @return	int									1 when done, 0 when the document gives no identifier to complete it with, -1 on error (see $thirdparty->error)
	 */
	public function attach($thirdparty, array $header, $user)
	{
		if (self::blockingReason($thirdparty, $header) !== '') {
			$thirdparty->error = 'Thirdparty carries another SIREN or VAT number';
			return -1;
		}

		$siren = self::documentSiren($header);
		$vat = self::documentVat($header);
		$changed = false;
		if ($siren !== '' && trim((string) $thirdparty->idprof1) === '') {
			$thirdparty->idprof1 = $siren;
			$changed = true;
		}
		if ($vat !== '' && trim((string) $thirdparty->tva_intra) === '') {
			$thirdparty->tva_intra = $vat;
			$thirdparty->tva_assuj = 1;
			$changed = true;
		}
		$completed = ($siren !== '' && preg_replace('/\D/', '', (string) $thirdparty->idprof1) === $siren)
			|| ($vat !== '' && self::normalizedVat((string) $thirdparty->tva_intra) === $vat);
		$becomesSupplier = empty($thirdparty->fournisseur);
		if ($becomesSupplier) {
			// A customer only so far: it becomes a supplier too, with a supplier code when the setup numbers them
			$thirdparty->fournisseur = 1;
			if (empty($thirdparty->code_fournisseur)) {
				$thirdparty->code_fournisseur = 'auto';
			}
			$changed = true;
		}
		if ($changed && $thirdparty->update($thirdparty->id, $user, 1, 0, ($becomesSupplier ? 1 : 0)) < 0) {
			return -1;
		}

		return $completed ? 1 : 0;
	}
}
