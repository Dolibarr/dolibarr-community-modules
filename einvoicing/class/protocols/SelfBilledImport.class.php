<?php
/* Copyright (C) 2026       Pierre Grasswill
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */


/**
 * \file    einvoicing/class/protocols/SelfBilledImport.class.php
 * \ingroup einvoicing
 * \brief   Import of a received self-billed document (issue #1080).
 */

require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)

/**
 * A self-billed document (BT-3 389, 501, 500, 471, 473, 261, 502: the list of BR-FR-21 and BR-FR-22) is
 * written by the BUYER on behalf of the seller. When one reaches this Dolibarr, this Dolibarr is the
 * seller: what it holds is a sale, imported here as a draft customer invoice of the buyer, never as a
 * supplier invoice. That invoice was already issued by the buyer, so its e-invoice gets the status
 * "Self-billed" (STATUS_SELF_BILLED), never generated nor sent: validating it must not send a duplicate. A document that cannot be imported is recorded with
 * the reason and the synchronization goes on with the flows behind it.
 *
 * @mixin CIIProtocol
 */
trait SelfBilledImport
{
	/**
	 * Dolibarr type of a self-billed document, null when the code is not a self-billed one.
	 *
	 * The factored ones (501, 473, 502) are the same documents, only paid to the factor (BT-59).
	 *
	 * @param	?string		$documenttypecode	BT-3
	 * @return	?int							Facture::TYPE_*, null if not self-billed
	 */
	public static function selfBilledDolibarrType($documenttypecode)
	{
		$map = array(
			'389' => Facture::TYPE_STANDARD,
			'501' => Facture::TYPE_STANDARD,
			'500' => Facture::TYPE_DEPOSIT,
			'471' => Facture::TYPE_REPLACEMENT,
			'473' => Facture::TYPE_REPLACEMENT,
			'261' => Facture::TYPE_CREDIT_NOTE,
			'502' => Facture::TYPE_CREDIT_NOTE,
		);

		$code = trim((string) $documenttypecode);

		return array_key_exists($code, $map) ? $map[$code] : null;
	}

	/**
	 * Import a received self-billed document as a draft customer invoice of the buyer who issued it.
	 *
	 * Opens its own transaction, counted in $this->openedTransactions and closed by
	 * createSupplierInvoiceFromSource() like the supplier import's.
	 *
	 * @param	array<string,mixed>				$parsedHeader			Header of the received document
	 * @param	array<int,array<string,mixed>>	$parsedLines			Its lines
	 * @param	string							$tempFile				Working copy of the received document
	 * @param	?string							$readableViewFile		Readable view sent by the access point
	 * @param	string							$tempFileReadableView	Working copy of the readable view
	 * @param	array<string,string>			$otherFormats			Other documents of the flow, by docType
	 * @return	array{res:int, message:string, element:string, created?:int, notimported?:int}	res > 0 id of the customer invoice; 0 not imported, with 'notimported' and the reason in 'message'; < 0 error
	 */
	protected function importSelfBilledDocument(array $parsedHeader, array $parsedLines, $tempFile, $readableViewFile, $tempFileReadableView, array $otherFormats)
	{
		global $db, $user, $langs, $mysoc;

		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)
		require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)

		$langs->loadLangs(array('bills', 'einvoicing@einvoicing'));

		$code = (string) ($parsedHeader['documenttypecode'] ?? '');
		$ref = trim((string) ($parsedHeader['documentno'] ?? ''));
		$type = self::selfBilledDolibarrType($code);

		// The seller of a self-billed document received here must be this company
		$sellerCheck = $this->selfBilledSellerIsMyCompany($parsedHeader, $mysoc);
		if ($sellerCheck !== '') {
			return $this->selfBilledNotImported($langs->transnoentitiesnoconv('SelfBilledSellerIsNotMyCompany', $ref, $sellerCheck));
		}

		// The buyer is the one who wrote the document: our customer. Matched on its identifiers only.
		$buyerInfo = array(
			'sellercountry' => $parsedHeader['buyercountry'] ?? '',
			'sellerGlobalIds' => $parsedHeader['buyerGlobalIds'] ?? array(),
			'sellerLegalOrgId' => $parsedHeader['buyerLegalOrgId'] ?? '',
			'sellerLegalOrgScheme' => $parsedHeader['buyerLegalOrgScheme'] ?? '',
			'sellerTaxRegistations' => empty($parsedHeader['buyervatnumber']) ? array() : array('VA' => $parsedHeader['buyervatnumber']),
		);
		$found = $this->findThirdpartyFromEInvoiceSeller($buyerInfo);
		$socId = (int) $found['res'];
		if ($socId == 0 && $this->countThirdpartiesWithSiren((string) ($parsedHeader['buyerLegalOrgId'] ?? '')) > 1) {
			$socId = -2;	// fetch() by SIREN finds nothing when several carry it: ambiguous, not missing
		}
		if ($socId <= 0) {
			$who = trim((string) ($parsedHeader['buyername'] ?? '') . ' ' . (string) ($parsedHeader['buyerLegalOrgId'] ?? '') . ' ' . (string) ($parsedHeader['buyervatnumber'] ?? ''));
			$key = ($socId == -2 ? 'SelfBilledBuyerAmbiguous' : 'SelfBilledBuyerNotFound');
			return $this->selfBilledNotImported($langs->transnoentitiesnoconv($key, $ref, $who));
		}

		$db->begin();
		$this->openedTransactions++;

		// Imported before: the same document of the same customer
		$existingId = $this->findSelfBilledInvoice($ref, $socId);
		if ($existingId < 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to look for an earlier import of self-billed document ' . $ref . ': ' . $db->lasterror());
		}
		if ($existingId > 0) {
			return array('res' => $existingId, 'element' => 'facture', 'created' => 0, 'message' => 'Self-billed document ' . $ref . ' already imported as customer invoice id ' . $existingId);
		}

		$invoice = new Facture($db);
		$invoice->socid = $socId;
		$invoice->type = $type;
		$invoice->ref_client = $ref;
		$invoice->date = !empty($parsedHeader['documentdate']) ? dol_stringtotime((string) $parsedHeader['documentdate'], 'tzserver') : dol_now();
		if (!empty($parsedHeader['paymentDueDate'])) {
			$invoice->date_lim_reglement = dol_stringtotime((string) $parsedHeader['paymentDueDate'], 'tzserver');
		}
		$currency = is_array($parsedHeader['invoiceCurrency'] ?? null) ? reset($parsedHeader['invoiceCurrency']) : (string) ($parsedHeader['invoiceCurrency'] ?? '');
		if ($currency !== '') {
			$invoice->multicurrency_code = $currency;
		}
		$invoice->note_private = $langs->transnoentitiesnoconv('SelfBilledInvoiceNote', $ref, $code);

		// A correction must say what it corrects: its BT-25, among the invoices of this customer
		$sourceRef = '';
		if ($type == Facture::TYPE_CREDIT_NOTE || $type == Facture::TYPE_REPLACEMENT) {
			foreach ((array) ($parsedHeader['invoiceRefDocs'] ?? array()) as $refDoc) {
				$sourceRef = trim((string) ($refDoc['IssuerAssignedID'] ?? ''));
				if ($sourceRef !== '') {
					break;
				}
			}
			$sourceId = $this->findSelfBilledInvoice($sourceRef, $socId, true);
			if ($sourceId > 0) {
				$invoice->fk_facture_source = $sourceId;
			} elseif ($type == Facture::TYPE_REPLACEMENT) {
				// Dolibarr replaces only an invoice it holds: say which one is missing, import nothing
				$db->rollback();
				$this->openedTransactions--;
				return $this->selfBilledNotImported($langs->transnoentitiesnoconv('SelfBilledCorrectedInvoiceNotFound', $ref, $sourceRef));
			}
		}

		// Created without lines, so that the lines below are written by addline() and its rules (credit note sign).
		// The due date is BT-9: create() would compute another one from the payment terms otherwise.
		$invoiceId = $invoice->create($user, 0, empty($invoice->date_lim_reglement) ? 0 : $invoice->date_lim_reglement);
		if ($invoiceId <= 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to create the customer invoice of self-billed document ' . $ref . ': ' . $invoice->error . ' ' . implode(', ', (array) $invoice->errors));
		}

		$messages = array();
		if ($this->addSelfBilledLines($invoice, $parsedHeader, $parsedLines, $messages) < 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to add the lines of self-billed document ' . $ref . ': ' . implode(', ', $messages));
		}
		if ($sourceRef !== '' && empty($invoice->fk_facture_source)) {
			$messages[] = $langs->transnoentitiesnoconv('SelfBilledCreditNoteSourceNotFound', $sourceRef);
		}

		// Never sent: the buyer already issued it through its own access point
		$einvoicing = new EInvoicing($db);
		if ($einvoicing->setEInvoiceStatus($invoice, EInvoicing::STATUS_SELF_BILLED, $langs->transnoentitiesnoconv('SelfBilledNotToSend')) < 0) {
			return array('res' => -1, 'element' => 'facture', 'message' => 'Failed to mark the e-invoice of self-billed document ' . $ref . ' as not to send: ' . implode(', ', $einvoicing->errors));
		}

		// The totals of the document are what the customer will pay: a difference must be seen before validating
		$invoice->fetch($invoiceId);
		$announced = (float) ($parsedHeader['grandTotalAmount'] ?? 0);
		if (abs(abs((float) $invoice->total_ttc) - abs($announced)) > 0.01) {
			$gap = $langs->transnoentitiesnoconv('SelfBilledTotalDiffers', price($invoice->total_ttc), price($announced));
			$messages[] = $gap;
			$invoice->update_note(dol_concatdesc($invoice->note_private, $gap), '_private');
		}

		$this->saveSelfBilledFiles($invoice, $tempFile, $readableViewFile ? $tempFileReadableView : '', $otherFormats, $messages);

		return array('res' => $invoiceId, 'element' => 'facture', 'created' => 1, 'message' => 'Self-billed document ' . $ref . ' imported as draft customer invoice ' . $invoice->ref . (empty($messages) ? '' : '. ' . implode(' ', $messages)));
	}

	/**
	 * Result for a self-billed document that is recorded without being imported.
	 *
	 * @param	string		$reason		Why, in words the user can act on
	 * @return	array{res:int, message:string, element:string, notimported:int}
	 */
	protected function selfBilledNotImported($reason)
	{
		dol_syslog(get_class($this) . '::importSelfBilledDocument not imported: ' . $reason, LOG_WARNING, 0, '_einvoicing');

		return array('res' => 0, 'element' => 'invoice_supplier', 'notimported' => 1, 'message' => $reason);
	}

	/**
	 * Whether the seller of a received self-billed document (BG-4) is this company.
	 *
	 * Compared on the SIREN (BT-30, or the first 9 digits of a SIRET) and the VAT number (BT-31). A document
	 * that carries none of them, or a company that has none, cannot be compared and passes.
	 *
	 * @param	array<string,mixed>		$parsedHeader	Header of the received document
	 * @param	?Societe				$mysoc			This company
	 * @return	string									'' when it is, the identifiers of the seller of the document otherwise
	 */
	protected function selfBilledSellerIsMyCompany(array $parsedHeader, $mysoc)
	{
		$docSirens = array();
		$ids = (array) ($parsedHeader['sellerGlobalIds'] ?? array());
		if (!empty($parsedHeader['sellerLegalOrgId'])) {
			$ids[] = $parsedHeader['sellerLegalOrgId'];
		}
		foreach ($ids as $id) {
			$id = removeAllSpaces((string) (is_array($id) ? ($id['value'] ?? '') : $id));
			if (preg_match('/^\d{9}(\d{5})?$/', $id)) {
				$docSirens[] = substr($id, 0, 9);
			}
		}
		$docVat = dol_strtoupper(removeAllSpaces((string) ($parsedHeader['sellervatnumber'] ?? ($parsedHeader['sellerTaxRegistations']['VA'] ?? ''))));

		$mySiren = is_object($mysoc) ? substr(removeAllSpaces((string) $mysoc->idprof1), 0, 9) : '';
		$myVat = is_object($mysoc) ? dol_strtoupper(removeAllSpaces((string) $mysoc->tva_intra)) : '';

		$compared = false;
		if ($mySiren !== '' && !empty($docSirens)) {
			if (in_array($mySiren, $docSirens, true)) {
				return '';
			}
			$compared = true;
		}
		if ($myVat !== '' && $docVat !== '') {
			if ($myVat === $docVat) {
				return '';
			}
			$compared = true;
		}

		return $compared ? trim(implode(' ', array_unique($docSirens)) . ' ' . $docVat) : '';
	}

	/**
	 * Number of thirdparties carrying a SIREN.
	 *
	 * @param	string		$siren		SIREN, or SIRET (its first 9 digits are used)
	 * @return	int						Count, 0 when the identifier is not a SIREN
	 */
	protected function countThirdpartiesWithSiren($siren)
	{
		global $db;

		$siren = substr(removeAllSpaces($siren), 0, 9);
		if (!preg_match('/^\d{9}$/', $siren)) {
			return 0;
		}
		$resql = $db->query("SELECT COUNT(rowid) as nb FROM " . $db->prefix() . "societe WHERE siren = '" . $db->escape($siren) . "' AND entity IN (" . getEntity('societe') . ")");
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? (int) $obj->nb : 0;
	}

	/**
	 * Customer invoice of a customer known by the reference the buyer gave it.
	 *
	 * @param	string		$ref			BT-1 of the self-billed document (stored as ref_client), or a BT-25
	 * @param	int			$socId			Customer
	 * @param	bool		$orOwnRef		Also match on our own reference (a BT-25 may point to an invoice we issued)
	 * @return	int							Id, 0 not found or ambiguous, -1 database error
	 */
	protected function findSelfBilledInvoice($ref, $socId, $orOwnRef = false)
	{
		global $db;

		$ref = trim((string) $ref);
		if ($ref === '' || $socId <= 0) {
			return 0;
		}

		$sql = "SELECT rowid FROM " . $db->prefix() . "facture";
		$sql .= " WHERE fk_soc = " . ((int) $socId);
		$sql .= " AND entity IN (" . getEntity('invoice') . ")";
		$sql .= " AND (ref_client = '" . $db->escape($ref) . "'" . ($orOwnRef ? " OR ref = '" . $db->escape($ref) . "'" : "") . ")";
		$resql = $db->query($sql);
		if (!$resql) {
			return -1;
		}
		$ids = array();
		while ($obj = $db->fetch_object($resql)) {
			$ids[] = (int) $obj->rowid;
		}
		$db->free($resql);

		return count($ids) === 1 ? $ids[0] : 0;
	}

	/**
	 * Write the lines of a self-billed document, and its document level allowances and charges, on the customer invoice.
	 *
	 * Each line totals its BT-131 (resolveLineAmounts()), with its charges in its description. A line whose
	 * BT-155 is the reference of one of our products is linked to it: the buyer copies our item identifier.
	 *
	 * @param	Facture							$invoice		Customer invoice, created
	 * @param	array<string,mixed>				$parsedHeader	Header of the received document
	 * @param	array<int,array<string,mixed>>	$parsedLines	Lines of the received document
	 * @param	string[]						$messages		What to report, completed here
	 * @return	int										1 OK, -1 error
	 */
	protected function addSelfBilledLines(Facture $invoice, array $parsedHeader, array $parsedLines, array &$messages)
	{
		global $db;

		if (empty($parsedLines)) {
			$parsedLines = $this->buildLinesFromVatBreakdown($parsedHeader);
		}

		foreach ($parsedLines as $parsedLine) {
			$desc = $this->resolveLineDescription($parsedLine);
			$qty = (float) ($parsedLine['billedquantity'] ?? 0);
			$amounts = $this->resolveLineAmounts($parsedLine, $qty, (float) $this->resolveLineUnitPrice($parsedLine), 0.0, true);
			if ($amounts['warning'] !== '') {
				$messages[] = $amounts['warning'];
			}
			$charges = $this->buildLineChargesDescription($parsedLine);
			if ($charges !== '') {
				$desc = trim(dol_concatdesc($desc, $charges));
			}
			$period = $this->resolveLinePeriod($parsedLine);

			$productId = 0;
			$productType = ($period['start'] !== null || $period['end'] !== null) ? 1 : 0;
			$sellerItemId = trim((string) ($parsedLine['prodsellerid'] ?? ''));
			if ($sellerItemId !== '') {
				$product = new Product($db);
				if ($product->fetch(0, $sellerItemId) > 0) {
					$productId = (int) $product->id;
					$productType = (int) $product->type;
				}
			}

			$res = $invoice->addline($desc, $amounts['subprice'], $amounts['qty'], (float) ($parsedLine['rateApplicablePercent'] ?? 0), 0, 0, $productId, $amounts['remise_percent'], $period['start'] ?? '', $period['end'] ?? '', 0, 0, '', 'HT', 0, $productType);
			if ($res <= 0) {
				$messages[] = $invoice->error;
				return -1;
			}
		}

		// BG-20 / BG-21: a line each, an allowance lowers the total, a charge raises it
		foreach ((array) ($parsedHeader['headerAllowancesCharges'] ?? array()) as $allowanceCharge) {
			$amount = (float) ($allowanceCharge['actualAmount'] ?? 0);
			if ($amount == 0.0) {
				continue;
			}
			$isCharge = in_array(dol_strtolower(trim((string) ($allowanceCharge['indicator'] ?? ''))), array('true', '1'), true);
			$label = trim((string) ($allowanceCharge['reason'] ?? ''));
			if ($label === '') {
				$label = trim((string) ($allowanceCharge['reasonCode'] ?? ''));
			}
			$signed = $isCharge ? $amount : -$amount;
			if ((int) $invoice->type === Facture::TYPE_CREDIT_NOTE) {
				// addline() writes every line of a credit note negative: an allowance must come back positive
				$res = $this->insertSelfBilledLine($invoice, $label, -$signed, (float) ($allowanceCharge['rateApplicablePercent'] ?? 0));
			} else {
				$res = $invoice->addline($label, $signed, 1, (float) ($allowanceCharge['rateApplicablePercent'] ?? 0));
			}
			if ($res <= 0) {
				$messages[] = $invoice->error;
				return -1;
			}
		}

		return 1;
	}

	/**
	 * Write one line of a single unit at the amount given, sign included, then total the invoice again.
	 *
	 * For the line addline() cannot write: one whose sign is the opposite of the one it forces on a credit note.
	 *
	 * @param	Facture		$invoice	Customer invoice
	 * @param	string		$desc		Description
	 * @param	float		$pu			Unit price excluding tax, signed as it must be stored
	 * @param	float		$vatRate	VAT rate
	 * @return	int						> 0 OK, < 0 error
	 */
	protected function insertSelfBilledLine(Facture $invoice, $desc, $pu, $vatRate)
	{
		global $db, $mysoc;

		require_once DOL_DOCUMENT_ROOT . '/core/lib/price.lib.php';  // @phpstan-ignore requireOnce.fileNotFound (DOL_DOCUMENT_ROOT is '..' in install/inc.php of the core PHPStan indexes)

		$totals = calcul_price_total(1, $pu, 0, $vatRate, 0, 0, 0, 'HT', 0, 1, $mysoc, '', 100, (float) $invoice->multicurrency_tx);

		$line = new FactureLigne($db);
		$line->fk_facture = (int) $invoice->id;
		$line->desc = $desc;
		$line->qty = 1;
		$line->subprice = $pu;
		$line->tva_tx = $vatRate;
		$line->product_type = 1;
		$line->total_ht = $totals[0];
		$line->total_tva = $totals[1];
		$line->total_ttc = $totals[2];
		$line->multicurrency_subprice = $pu * (float) $invoice->multicurrency_tx;
		$line->multicurrency_total_ht = $totals[16];
		$line->multicurrency_total_tva = $totals[17];
		$line->multicurrency_total_ttc = $totals[18];
		$line->rang = $invoice->line_max() + 1;
		if ($line->insert() <= 0) {
			$invoice->error = $line->error;
			return -1;
		}

		return $invoice->update_price(1);
	}

	/**
	 * Keep the received document, its readable view and its Original as attached files of the customer invoice.
	 *
	 * @param	Facture					$invoice			Customer invoice
	 * @param	string					$tempFile			Working copy of the received document
	 * @param	string					$tempReadable		Working copy of the readable view, '' when there is none
	 * @param	array<string,string>	$otherFormats		Other documents of the flow, by docType
	 * @param	string[]				$messages			What to report, completed here
	 * @return	void
	 */
	protected function saveSelfBilledFiles(Facture $invoice, $tempFile, $tempReadable, array $otherFormats, array &$messages)
	{
		global $conf;

		$entity = (int) ($invoice->entity ?: $conf->entity);
		$uploadDir = ($conf->facture->multidir_output[$entity] ?? $conf->facture->dir_output) . '/' . dol_sanitizeFileName($invoice->ref);
		if (!dol_is_dir($uploadDir) && dol_mkdir($uploadDir, einvoicingDataRoot($uploadDir)) < 0) {
			$messages[] = 'Failed to create the directory of the attached files';
			return;
		}

		$prefix = dol_sanitizeFileName($invoice->ref) . '-' . dol_sanitizeFileName($invoice->ref_client);
		$files = array();
		if ($tempFile !== '' && file_exists($tempFile)) {
			$files[$tempFile] = $prefix . '_einvoice.' . static::INVOICE_FILE_EXTENSION;
		}
		if ($tempReadable !== '' && file_exists($tempReadable)) {
			$files[$tempReadable] = $prefix . '_' . dol_sanitizeFileName(getDolGlobalString('EINVOICING_PDP', 'PDP')) . '.pdf';
		}
		foreach ($otherFormats as $docType => $content) {
			if ($docType !== 'Original' || (string) $content === '') {
				continue;
			}
			$ext = (substr((string) $content, 0, 5) === '%PDF-') ? 'pdf' : 'xml';
			$path = $conf->einvoicing->dir_temp . '/in_' . bin2hex(random_bytes(8)) . '_format.' . $ext;
			if (file_put_contents($path, (string) $content) !== false) {
				$files[$path] = $prefix . '_original.' . $ext;
			}
		}

		$moreinfo = array('gen_or_uploaded' => 'imported', 'src_object_type' => $invoice->table_element, 'src_object_id' => $invoice->id, 'description' => static::IMPORTED_FILE_DESCRIPTION);
		foreach ($files as $from => $name) {
			if (!dol_move($from, $uploadDir . '/' . $name, '0', 1, 0, 1, $moreinfo)) {
				$messages[] = 'Failed to attach ' . $name;
			}
		}
	}
}
