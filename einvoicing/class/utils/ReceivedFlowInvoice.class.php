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
 * \file		class/utils/ReceivedFlowInvoice.class.php
 * \ingroup		einvoicing
 * \brief		A received supplier invoice that is not in Dolibarr, as a status about it needs it.
 */

require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php'; // @phpstan-ignore requireOnce.fileNotFound


/**
 * A supplier invoice read from a flow of the reception journal, never stored.
 *
 * A status about an invoice is addressed by the SIREN of its vendor, its number and its date, all of
 * them in the document received: refusing an invoice does not need it in Dolibarr. This object gives
 * the CDAR what it reads on a supplier invoice, and says where the status is to be recorded: on the
 * row of the reception journal, since there is no invoice.
 */
class ReceivedFlowInvoice extends FactureFournisseur
{
	/**
	 * @var int		Row of the reception journal the invoice was read from
	 */
	public $journalRowid = 0;

	/**
	 * @var string	XML of the e-invoice received, where the CDAR reads the identifiers of the vendor
	 */
	public $receivedXml = '';

	/**
	 * @var string	Name of the vendor on the invoice, for the messages when no thirdparty is known
	 */
	public $sellerName = '';

	/**
	 * The invoice of a flow of the reception journal.
	 *
	 * @param	DoliDB					$db		Database handler
	 * @param	ReceivedInvoiceFlow		$flow	Flow, loaded
	 * @return	ReceivedFlowInvoice
	 */
	public static function fromFlow($db, $flow)
	{
		$invoice = new self($db);
		$invoice->journalRowid = (int) $flow->document->id;
		$invoice->receivedXml = (string) $flow->xml;
		$invoice->sellerName = trim((string) ($flow->header['sellername'] ?? ''));
		$invoice->ref = trim((string) ($flow->header['documentno'] ?? ''));
		$invoice->ref_supplier = $invoice->ref;
		$date = trim((string) ($flow->header['documentdate'] ?? ''));
		$invoice->date = ($date !== '' ? (int) dol_stringtotime($date, 'tzserver') : 0);
		$invoice->date_creation = $invoice->date;
		$invoice->socid = $flow->vendorId();
		if ($invoice->socid > 0) {
			$invoice->fetch_thirdparty();
		}

		return $invoice;
	}
}
