<?php
/* Copyright (C) 2023-2026 Eric Seigne <eric.seigne@cap-rel.fr>
 * Copyright (C) 2026		MDW			<mdeweerd@users.noreply.github.com>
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
 * \file    stancer/lib/stancer_dispute.lib.php
 * \ingroup stancer
 * \brief   Dispute, refund, reopen invoice, SEPA codes, fee invoices
 */

/**
 * Reopen the invoice(s) linked to a Stancer payment when a dispute is lost or a refund is confirmed.
 * Finds the invoice(s) via the local Stancer_payments row:
 *  - grouped_invoice_ids (comma-separated) for same-day grouped SEPA debits (returns array<Facture>)
 *  - unique_id (INV=<id>), order_id or llx_paiement fallback for solo payments (returns Facture)
 *
 * @param  string  $paymentStancerId  Stancer payment ID (paym_xxx)
 * @param  string  $reason            Reason for reopening (for the note)
 * @return Facture|Facture[]|int      Facture for solo, array<Facture> for grouped,
 *                                    0 if no invoice found, already unpaid or still fully
 *                                    covered once this payment is cancelled, -1 on error
 *
 * An invoice is reopened only when something is left to pay once this payment is
 * cancelled. Otherwise it would end up validated ("started") with nothing left to pay.
 *
 * The grouped path only returns the array once at least one invoice has been reopened
 * (the empty case returns 0 earlier), so the real type is narrower than Facture[].
 * Documenting a non-empty list here would be wrong for any future caller.
 * @phan-suppress PhanPluginMoreSpecificActualReturnType
 */
function stancerReopenInvoiceFromPayment($paymentStancerId, $reason)
{
	global $db, $user, $conf, $langs;

	if (empty($paymentStancerId)) {
		dol_syslog("stancerReopenInvoiceFromPayment called with empty paymentStancerId", LOG_ERR);
		return -1;
	}

	dol_syslog("stancerReopenInvoiceFromPayment paymentStancerId=$paymentStancerId reason=$reason");

	// Find local payment
	$sp = new Stancer_payments($db);
	$resPayment = $sp->fetch(0, '', $paymentStancerId);
	if (!$resPayment) {
		dol_syslog("stancerReopenInvoiceFromPayment payment $paymentStancerId not found in local DB", LOG_WARNING);
		return 0;
	}

	// Amount of this payment still standing on each invoice (capture minus any RETURN_ already posted)
	$standing = stancerPaymentStandingAllocations($paymentStancerId);
	if (!is_array($standing)) {
		return -1;
	}

	// Grouped payment path: reopen every linked invoice and create ONE reverse Paiement covering all of them.
	if (!empty($sp->grouped_invoice_ids)) {
		$ids = array_filter(array_map('intval', explode(',', (string) $sp->grouped_invoice_ids)));
		dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId is a grouped payment, " . count($ids) . " invoice ids to process");

		if (empty($ids)) {
			dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped_invoice_ids empty after parse", LOG_ERR);
			return 0;
		}

		// One transaction for the whole group: a failure on one invoice or on the reverse
		// payment must not leave invoices reopened while their payments still cover them.
		$db->begin();
		$reopened = array();
		$reverseAmounts = array();
		$reverseRefs = array();
		foreach ($ids as $iid) {
			$facture = new Facture($db);
			if ($facture->fetch($iid) <= 0) {
				dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: cannot fetch invoice id=$iid, skip", LOG_ERR);
				continue;
			}
			if ($facture->status != Facture::STATUS_CLOSED) {
				dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: invoice " . $facture->ref . " is not closed (status=" . $facture->status . "), skip", LOG_DEBUG);
				continue;
			}

			// The invoices of a failed group are often paid again one by one (retry under
			// another paym_id): those stay fully covered and must stay closed.
			$amountStanding = isset($standing['amounts'][$facture->id]) ? $standing['amounts'][$facture->id] : 0.0;
			$remainAfter = stancerInvoiceRemainAfterReturn($facture, $amountStanding);
			if ($remainAfter <= 0) {
				dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: invoice " . $facture->ref
					. " stays fully covered once this payment is cancelled (standing=" . $amountStanding
					. ", total_ttc=" . $facture->total_ttc . ", remain after=" . $remainAfter . "), not reopened", LOG_WARNING);
				continue;
			}

			if ($facture->setUnpaid($user) < 0) {
				dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: setUnpaid failed for " . $facture->ref . ": " . $facture->error, LOG_ERR);
				$db->rollback();
				return -1;
			}
			if (stancerAppendReopenNote($facture, $reason) < 0) {
				$db->rollback();
				return -1;
			}

			$reopened[] = $facture;
			if ($amountStanding > 0) {
				$reverseAmounts[$facture->id] = -1 * $amountStanding;
				$reverseRefs[] = $facture->ref;
			} else {
				dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: invoice " . $facture->ref
					. " holds no amount of this payment, reopened without reverse payment (remain after=" . $remainAfter . ")", LOG_WARNING);
			}
		}

		if (count($reopened) === 0) {
			// Nothing was written in the transaction
			$db->commit();
			dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: no invoice to reopen", LOG_DEBUG);
			return 0;
		}

		if (count($reverseAmounts) > 0) {
			$resReverse = stancerCreateReversePayment($paymentStancerId, $reverseAmounts, $standing['paymentTypeId'], $reason, 'SEPA return ' . implode('+', $reverseRefs));
			if ($resReverse < 0) {
				$db->rollback();
				return -1;
			}
		}

		$db->commit();
		dol_syslog("stancerReopenInvoiceFromPayment $paymentStancerId grouped: " . count($reopened) . " invoice(s) set to unpaid, reason: $reason", LOG_INFO);
		return $reopened;
	}

	// Solo payment path (legacy)
	$invoiceId = stancerResolveInvoiceIdFromPayment($sp, $paymentStancerId);

	if (empty($invoiceId)) {
		dol_syslog("stancerReopenInvoiceFromPayment no invoice found for payment $paymentStancerId (unique_id=" . $sp->unique_id . ", order_id=" . $sp->order_id . ", paiement fallback also failed)", LOG_WARNING);
		return 0;
	}

	$facture = new Facture($db);
	$resFetch = $facture->fetch($invoiceId);
	if ($resFetch <= 0) {
		dol_syslog("stancerReopenInvoiceFromPayment cannot fetch invoice id=$invoiceId: " . $facture->error, LOG_ERR);
		return -1;
	}

	// Only reopen if invoice is currently paid (status = Facture::STATUS_CLOSED = 2)
	if ($facture->status != Facture::STATUS_CLOSED) {
		dol_syslog("stancerReopenInvoiceFromPayment invoice " . $facture->ref . " is not paid (status=" . $facture->status . "), skip", LOG_DEBUG);
		return 0;
	}

	// SAFETY: do NOT reopen an invoice that stays fully covered once this payment is
	// cancelled. Typical case: first Stancer attempt refused -> second attempt captured
	// under a different paym_id. Same outcome with a credit note, or with a RETURN_ already
	// posted for this payment. Reopening would leave a validated invoice with nothing
	// left to pay, and a valid capture would look unpaid.
	$amountStanding = isset($standing['amounts'][$facture->id]) ? $standing['amounts'][$facture->id] : 0.0;
	$remainAfter = stancerInvoiceRemainAfterReturn($facture, $amountStanding);
	if ($remainAfter <= 0) {
		dol_syslog("stancerReopenInvoiceFromPayment ABORT reopen of " . $facture->ref . " for paym=$paymentStancerId: invoice stays fully covered once this payment is cancelled (standing=" . $amountStanding
			. ", total_ttc=" . $facture->total_ttc . ", remain after=" . $remainAfter . "). Likely a retry succeeded under a different Stancer id.", LOG_WARNING);
		return 0;
	}

	// F3: wrap the whole reopen sequence (setUnpaid + reverse payment + bank entry
	// + note) in one transaction so a partial failure leaves nothing half-applied.
	$db->begin();
	$result = $facture->setUnpaid($user);
	if ($result < 0) {
		dol_syslog("stancerReopenInvoiceFromPayment setUnpaid failed on invoice " . $facture->ref . ": " . $facture->error, LOG_ERR);
		$db->rollback();
		return -1;
	}

	// Reverse payment (negative amount) to restore the remain to pay
	if ($amountStanding > 0) {
		$resReverse = stancerCreateReversePayment($paymentStancerId, array($facture->id => -1 * $amountStanding), $standing['paymentTypeId'], $reason, 'SEPA return ' . $facture->ref);
		if ($resReverse < 0) {
			$db->rollback();
			return -1;
		}
	} else {
		dol_syslog("stancerReopenInvoiceFromPayment invoice " . $facture->ref . " holds no amount of $paymentStancerId, reopened without reverse payment (remain after=" . $remainAfter . ")", LOG_WARNING);
	}

	if (stancerAppendReopenNote($facture, $reason) < 0) {
		$db->rollback();
		return -1;
	}

	$db->commit();
	dol_syslog("stancerReopenInvoiceFromPayment invoice " . $facture->ref . " set to unpaid, reason: $reason", LOG_INFO);
	return $facture;
}

/**
 * Amount of a Stancer payment still standing on each invoice: what the Dolibarr
 * payment recorded under its id dispatched, minus the RETURN_<id> reverse payments
 * already posted.
 *
 * @param  string  $paymentStancerId  Stancer payment ID (paym_xxx)
 * @return array{amounts: array<int,float>, paymentTypeId: int}|int  -1 on SQL error
 */
function stancerPaymentStandingAllocations($paymentStancerId)
{
	global $db;

	$result = array('amounts' => array(), 'paymentTypeId' => 0);
	$sql = "SELECT p.num_paiement, p.fk_paiement, pf.fk_facture, pf.amount";
	$sql .= " FROM " . MAIN_DB_PREFIX . "paiement AS p";
	$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "paiement_facture AS pf ON pf.fk_paiement = p.rowid";
	$sql .= " WHERE p.num_paiement IN ('" . $db->escape($paymentStancerId) . "', '" . $db->escape('RETURN_' . $paymentStancerId) . "')";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog("stancerPaymentStandingAllocations SQL error for $paymentStancerId: " . $db->lasterror(), LOG_ERR);
		return -1;
	}
	while ($row = $db->fetch_object($resql)) {
		$iid = (int) $row->fk_facture;
		if (!isset($result['amounts'][$iid])) {
			$result['amounts'][$iid] = 0.0;
		}
		$result['amounts'][$iid] += (float) $row->amount;
		if ((string) $row->num_paiement === (string) $paymentStancerId && (int) $row->fk_paiement > 0) {
			$result['paymentTypeId'] = (int) $row->fk_paiement;
		}
	}
	foreach ($result['amounts'] as $iid => $amount) {
		$amount = (float) price2num($amount, 'MT');
		if ($amount < 0) {
			dol_syslog("stancerPaymentStandingAllocations $paymentStancerId returned more than captured on invoice id=$iid ($amount), counted as 0", LOG_WARNING);
			$amount = 0.0;
		}
		$result['amounts'][$iid] = $amount;
	}
	return $result;
}

/**
 * Amount left to pay on an invoice once a payment amount is cancelled
 *
 * @param  Facture  $facture          Invoice
 * @param  float    $amountCancelled  Amount of the cancelled payment on this invoice
 * @return float                      Remain to pay, 0 or less when the invoice stays covered
 */
function stancerInvoiceRemainAfterReturn($facture, $amountCancelled)
{
	$covered = (float) $facture->getSommePaiement() + (float) $facture->getSumCreditNotesUsed() + (float) $facture->getSumDepositsUsed();
	return (float) price2num((float) $facture->total_ttc - $covered + $amountCancelled, 'MT');
}

/**
 * Record the RETURN_<id> reverse payment of a cancelled Stancer payment and its bank line
 *
 * @param  string              $paymentStancerId  Stancer payment ID (paym_xxx)
 * @param  array<int,float>    $amounts           Negative amount per invoice id
 * @param  int                 $paymentTypeId     Payment type of the original payment
 * @param  string              $reason            Public note of the reverse payment
 * @param  string              $bankLabel         Label of the bank line
 * @return int                                    Id of the reverse payment, -1 on error
 */
function stancerCreateReversePayment($paymentStancerId, $amounts, $paymentTypeId, $reason, $bankLabel)
{
	global $db, $user;

	if ($paymentTypeId <= 0) {
		dol_syslog("stancerCreateReversePayment $paymentStancerId: payment type of the original payment not found", LOG_ERR);
		return -1;
	}

	$reverse = new Paiement($db);
	$reverse->datepaye = dol_now();
	$reverse->amounts = $amounts;
	$reverse->paiementid = $paymentTypeId;
	$reverse->num_payment = 'RETURN_' . $paymentStancerId;
	$reverse->note_public = $reason;
	// 0: the invoices were just reopened, there is nothing to close
	$reverseId = $reverse->create($user, 0);
	if ($reverseId <= 0) {
		dol_syslog("stancerCreateReversePayment $paymentStancerId: reverse payment creation failed: " . $reverse->error, LOG_ERR);
		return -1;
	}

	$bankAccountId = getDolGlobalInt('STANCER_BANK_ACCOUNT_FOR_PAYMENTS');
	if ($bankAccountId > 0) {
		$resBankAdd = $reverse->addPaymentToBank($user, 'payment', $bankLabel, $bankAccountId, '', '');
		if ($resBankAdd < 0) {
			dol_syslog("stancerCreateReversePayment $paymentStancerId: bank entry of the reverse payment failed: " . $reverse->error, LOG_ERR);
			return -1;
		}
	} else {
		dol_syslog("stancerCreateReversePayment STANCER_BANK_ACCOUNT_FOR_PAYMENTS not configured, reverse payment not added to bank", LOG_WARNING);
	}

	dol_syslog("stancerCreateReversePayment $paymentStancerId: reverse payment id=$reverseId created on " . count($amounts) . " invoice(s) (" . json_encode($amounts) . ")", LOG_INFO);
	return (int) $reverseId;
}

/**
 * Append the reopen reason, dated, to the private note of an invoice
 *
 * @param  Facture  $facture  Invoice
 * @param  string   $reason   Reason for reopening
 * @return int                <0 on error, >0 on success
 */
function stancerAppendReopenNote($facture, $reason)
{
	$noteContent = dol_print_date(dol_now('tzserver'), 'dayhour') . ' - ' . $reason;
	$facture->note_private = (!empty($facture->note_private) ? $facture->note_private . "\n" : '') . $noteContent;
	$res = $facture->update_note($facture->note_private, '_private');
	if ($res < 0) {
		dol_syslog("stancerAppendReopenNote update_note failed for invoice " . $facture->ref . ": " . $facture->error, LOG_ERR);
	}
	return $res;
}

/**
 * Id of the invoice a solo (not grouped) Stancer payment was made for
 *
 * @param  Stancer_payments  $sp                Local payment row
 * @param  string            $paymentStancerId  Stancer payment ID (paym_xxx)
 * @return int                                  Invoice id, 0 when none is found
 */
function stancerResolveInvoiceIdFromPayment($sp, $paymentStancerId)
{
	global $db;

	// Tag first (pattern: INV=<id> or INV=<id>.xxx)
	$invoiceId = 0;
	if (!empty($sp->unique_id) && preg_match('/INV=(\d+)/', $sp->unique_id, $matches)) {
		$invoiceId = (int) $matches[1];
	}

	// Fallback 1: try order_id which contains the invoice ref (e.g. FA2304-1134)
	if (empty($invoiceId) && !empty($sp->order_id)) {
		$facture = new Facture($db);
		$resFetch = $facture->fetch(0, $sp->order_id);
		if ($resFetch > 0) {
			$invoiceId = $facture->id;
		}
	}

	// Fallback 2: find via Dolibarr payment (llx_paiement.num_paiement = paym_xxx -> llx_paiement_facture)
	if (empty($invoiceId)) {
		$sqlPaiement = "SELECT pf.fk_facture FROM " . MAIN_DB_PREFIX . "paiement AS p";
		$sqlPaiement .= " INNER JOIN " . MAIN_DB_PREFIX . "paiement_facture AS pf ON pf.fk_paiement = p.rowid";
		$sqlPaiement .= " WHERE p.num_paiement = '" . $db->escape($paymentStancerId) . "'";
		$sqlPaiement .= " LIMIT 1";
		$resPaiement = $db->query($sqlPaiement);
		if ($resPaiement) {
			$objPaiement = $db->fetch_object($resPaiement);
			if ($objPaiement && !empty($objPaiement->fk_facture)) {
				$invoiceId = (int) $objPaiement->fk_facture;
				dol_syslog("stancerResolveInvoiceIdFromPayment found invoice via llx_paiement.num_paiement=$paymentStancerId -> fk_facture=$invoiceId");
			}
		} else {
			dol_syslog("stancerResolveInvoiceIdFromPayment SQL error on paiement fallback: " . $db->lasterror(), LOG_ERR);
		}
	}

	return (int) $invoiceId;
}

/**
 * Invoices a Stancer payment was made for: every invoice of a grouped SEPA
 * payment, or the single invoice of a solo payment
 *
 * @param  string  $paymentStancerId  Stancer payment ID (paym_xxx)
 * @return Facture[]                  Fetched invoices, empty when none is found
 */
function stancerGetInvoicesFromPayment($paymentStancerId)
{
	global $db;

	$invoices = array();
	$sp = new Stancer_payments($db);
	if (empty($paymentStancerId) || $sp->fetch(0, '', $paymentStancerId) <= 0) {
		dol_syslog("stancerGetInvoicesFromPayment payment $paymentStancerId not found in local DB", LOG_WARNING);
		return $invoices;
	}
	if (!empty($sp->grouped_invoice_ids)) {
		$ids = array_filter(array_map('intval', explode(',', (string) $sp->grouped_invoice_ids)));
	} else {
		$ids = array(stancerResolveInvoiceIdFromPayment($sp, $paymentStancerId));
	}
	foreach ($ids as $iid) {
		if (empty($iid)) {
			dol_syslog("stancerGetInvoicesFromPayment no invoice found for payment $paymentStancerId", LOG_WARNING);
			continue;
		}
		$facture = new Facture($db);
		if ($facture->fetch($iid) <= 0) {
			dol_syslog("stancerGetInvoicesFromPayment cannot fetch invoice id=$iid of payment $paymentStancerId: " . $facture->error, LOG_ERR);
			continue;
		}
		$invoices[] = $facture;
	}
	return $invoices;
}

/**
 * Get human-readable message for a SEPA response code (ISO 20022)
 *
 * @param  string $code  SEPA response code (e.g. 'AC01', 'AM04')
 * @return string        Human-readable message in current language, or the code itself if unknown
 */
function stancerGetSepaResponseMessage($code)
{
	global $langs;
	$langs->load("stancer@stancer");

	$codeMap = array(
		'AC01' => 'StancerSepaAC01',
		'AC04' => 'StancerSepaAC04',
		'AC06' => 'StancerSepaAC06',
		'AC13' => 'StancerSepaAC13',
		'AG01' => 'StancerSepaAG01',
		'AG02' => 'StancerSepaAG02',
		'AM04' => 'StancerSepaAM04',
		'AM05' => 'StancerSepaAM05',
		'BE05' => 'StancerSepaBE05',
		'CNOR' => 'StancerSepaCNOR',
		'DNOR' => 'StancerSepaDNOR',
		'ED05' => 'StancerSepaED05',
		'FF01' => 'StancerSepaFF01',
		'MD01' => 'StancerSepaMD01',
		'MD02' => 'StancerSepaMD02',
		'MD06' => 'StancerSepaMD06',
		'MD07' => 'StancerSepaMD07',
		'MS02' => 'StancerSepaMS02',
		'MS03' => 'StancerSepaMS03',
		'RC01' => 'StancerSepaRC01',
		'RR01' => 'StancerSepaRR01',
		'RR02' => 'StancerSepaRR02',
		'RR03' => 'StancerSepaRR03',
		'RR04' => 'StancerSepaRR04',
		'SL01' => 'StancerSepaSL01',
	);

	if (empty($code)) {
		return '';
	}

	$upperCode = strtoupper(trim($code));
	if (isset($codeMap[$upperCode])) {
		return $langs->transnoentitiesnoconv($codeMap[$upperCode]);
	}

	dol_syslog("stancerGetSepaResponseMessage unknown SEPA code: $code", LOG_WARNING);
	return $code;
}

/**
 * Create a rejection fee invoice for a thirdparty after a SEPA rejection
 *
 * @param  int     $socid        Thirdparty ID
 * @param  string  $responseCode SEPA response code (e.g. 'AC01') for the invoice note
 * @param  string  $invoiceRef   Original invoice ref for context, can be empty
 * @return Facture|string         Invoice object on success, error message string on failure
 */
function stancerCreateRejectionFeeInvoice($socid, $responseCode = '', $invoiceRef = '')
{
	global $db, $user, $langs, $conf;
	$langs->load("stancer@stancer");

	dol_syslog("stancerCreateRejectionFeeInvoice socid=$socid responseCode=$responseCode invoiceRef=$invoiceRef");

	$productId = getDolGlobalInt('STANCER_SEPA_REJECTION_FEE_PRODUCT_ID', 0);
	if (empty($productId)) {
		dol_syslog("stancerCreateRejectionFeeInvoice STANCER_SEPA_REJECTION_FEE_PRODUCT_ID not configured", LOG_ERR);
		return "STANCER_SEPA_REJECTION_FEE_PRODUCT_ID not configured";
	}

	require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';
	$product = new Product($db);
	$resProd = $product->fetch($productId);
	if ($resProd <= 0) {
		dol_syslog("stancerCreateRejectionFeeInvoice cannot fetch product id=$productId: " . $product->error, LOG_ERR);
		return "Cannot fetch product id=$productId";
	}

	$customerAmount = (float) $product->price;
	if ($customerAmount <= 0) {
		dol_syslog("stancerCreateRejectionFeeInvoice product id=$productId has no price (price=" . $product->price . ")", LOG_ERR);
		return "Product id=$productId has no price configured";
	}

	// Build line description
	$desc = $langs->transnoentitiesnoconv('StancerSepaRejectionFeeDesc');
	if (!empty($responseCode)) {
		$readableReason = stancerGetSepaResponseMessage($responseCode);
		$desc .= ' - ' . $responseCode . ' : ' . $readableReason;
	}
	if (!empty($invoiceRef)) {
		$desc .= ' (' . $langs->transnoentitiesnoconv('StancerSepaRejectionFeeOrigInvoice', $invoiceRef) . ')';
	}

	$db->begin();

	$facture = new Facture($db);
	$facture->socid = (int) $socid;
	$facture->type = Facture::TYPE_STANDARD;
	$facture->date = dol_now();
	$facture->note_private = $langs->transnoentitiesnoconv('StancerSepaRejectionFeeDesc') . ' - ' . $responseCode;

	// Do NOT set any payment mode: this invoice must not be auto-collected by SEPA
	// to avoid an infinite loop (rejection -> fee invoice -> SEPA collection -> rejection -> fee ...)
	// The accountant will handle payment manually.
	$facture->mode_reglement_id = 0;
	$facture->fk_account = 0;

	$factureId = $facture->create($user);
	if ($factureId <= 0) {
		$db->rollback();
		dol_syslog("stancerCreateRejectionFeeInvoice create failed: " . implode(', ', $facture->errors), LOG_ERR);
		return "Invoice create failed: " . implode(', ', $facture->errors);
	}

	$tvaTx = !empty($product->tva_tx) ? $product->tva_tx : 0;
	$resultLine = $facture->addline(
		$desc,
		$customerAmount,
		1,
		$tvaTx,
		0,
		0,
		$product->id,
		0,
		'',
		'',
		0,
		0,
		0,
		'HT'
	);
	if ($resultLine < 0) {
		$db->rollback();
		dol_syslog("stancerCreateRejectionFeeInvoice addline failed: " . implode(', ', $facture->errors), LOG_ERR);
		return "Invoice addline failed: " . implode(', ', $facture->errors);
	}

	$resultValidate = $facture->validate($user);
	if (is_numeric($resultValidate) && $resultValidate <= 0) {
		dol_syslog("stancerCreateRejectionFeeInvoice validate failed, retry without trigger: " . implode(', ', $facture->errors), LOG_WARNING);
		$resultValidate = $facture->validate($user, '', 0, 1, 0);
	}
	if (is_numeric($resultValidate) && $resultValidate <= 0) {
		$db->rollback();
		dol_syslog("stancerCreateRejectionFeeInvoice validate failed: " . implode(', ', $facture->errors), LOG_ERR);
		return "Invoice validate failed: " . implode(', ', $facture->errors);
	}

	$db->commit();
	dol_syslog("stancerCreateRejectionFeeInvoice created and validated invoice " . $facture->ref . " for socid=$socid", LOG_INFO);
	return $facture;
}

/**
 * télécharge une dispute et fais le job
 *
 * @param   string    $id  Stancer dispute id (dspt_xxx)
 * @return  stdClass       Report object with 'error' and 'message' properties
 */
function stancerRefreshOneDispute($id)
{
	global $langs, $db, $user, $conf;
	//pour le cas d'un lancement recursif
	global $accountStancer;
	global $accountMainBank;

	dol_syslog("stancerRefreshOneDispute");
	$stancerApi = new StancerApi();

	$error = 0;

	$mailNotif = false;
	if (getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', '') != '' && getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT_DETAILS', '') != '') {
		$mailNotif = true;
	}

	$output = new StdClass();
	$output->error = '';
	$output->message = '';

	if (is_object($accountStancer)) {
	} else {
		$accountStancer = new Account($db);
		$result = $accountStancer->fetch(getDolGlobalInt('STANCER_BANK_ACCOUNT_FOR_PAYMENTS'));
		if ($result < 0) {
			$error++;
			$output->error = "error STANCER_BANK_ACCOUNT_FOR_PAYMENTS is not defined";
			dol_syslog("stancerRefreshOneDispute STANCER_BANK_ACCOUNT_FOR_PAYMENTS is not defined", LOG_WARNING);
			return $output;
		}
	}

	if (is_object($accountMainBank)) {
	} else {
		$accountMainBank = new Account($db);
		$result = $accountMainBank->fetch(getDolGlobalInt('STANCER_BANK_MAIN_ACCOUNT_FOR_PAYOUTS'));
		if ($result < 0) {
			$error++;
			$output->error = "error STANCER_BANK_MAIN_ACCOUNT_FOR_PAYOUTS is not defined";
			dol_syslog("stancerRefreshOneDispute STANCER_BANK_MAIN_ACCOUNT_FOR_PAYOUTS is not defined", LOG_WARNING);
			return $output;
		}
	}

	//Refresh sur un historique de ... 1 mois, 60 jours ... autre ?
	$nbjour = stancerGetNumberOfDaysToGet();
	$dateFiltre = time() - (3600 * 24 * $nbjour);

	// Fetch dispute data from API
	$dispute = $stancerApi->getDispute($id);
	if ($dispute === false) {
		dol_syslog("stancerRefreshOneDispute cannot fetch dispute $id: " . $stancerApi->error, LOG_ERR);
		$output->error = "stancerRefreshOneDispute cannot fetch dispute $id: " . $stancerApi->error;
		return $output;
	}

	$label = "(BankTransfer)";

	// Get amount from API response
	$amount = 0;
	if (isset($dispute['amount']) && $dispute['amount'] > 0) {
		$amount = $dispute['amount'] / 100;
	}

	// Get dates from API response
	$dateo = isset($dispute['created']) ? (string) $dispute['created'] : null;
	$datev = isset($dispute['date_bank']) ? (string) $dispute['date_bank'] : null;

	// Get label
	$orderId = isset($dispute['order_id']) ? $dispute['order_id'] : '';
	$response = isset($dispute['response']) ? $dispute['response'] : '';
	$labelTo = $orderId . "/" . $response;

	dol_syslog("stancerRefreshOneDispute dispute date is dateo=$dateo / datev=$datev and amount=$amount");

	// If no bank date, transfer is not yet completed
	if (!empty($dateo) && isset($amount)) {
		dol_syslog("stancerRefreshOneDispute add stancerAddTransfertFromAccountToAccount $dateo");
		stancerAddTransfertFromAccountToAccount($accountMainBank, $accountStancer, $dateo, $datev, $label, $labelTo, $amount, $amount, $id, false);
	} else {
		dol_syslog("stancerRefreshOneDispute date or amount error", LOG_WARNING);
		$output->error = "stancerRefreshOneDispute :: error on date=" . json_encode($dateo) . " / " . json_encode($datev) . " or amount=" . json_encode($amount);
	}

	return $output;
}


/**
 * télécharge un remboursement et fais le job
 *
 * @param   string    $id  Stancer refund id (refd_xxx)
 * @return  stdClass       Report object with 'error' and 'message' properties
 */
function stancerRefreshOneRefund($id)
{
	global $langs, $db, $user, $conf;
	//pour le cas d'un lancement recursif
	global $accountStancer;
	global $accountMainBank;

	dol_syslog("stancer [$id] stancerRefreshOneRefund");

	$error = 0;

	$mailNotif = false;
	if (getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', '') != '' && getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT_DETAILS', '') != '') {
		$mailNotif = true;
	}

	$output = new StdClass();
	$output->error = '';
	$output->message = '';

	if (is_object($accountStancer)) {
	} else {
		$accountStancer = new Account($db);
		$result = $accountStancer->fetch(getDolGlobalInt('STANCER_BANK_ACCOUNT_FOR_PAYMENTS'));
		if ($result < 0) {
			$error++;
			$output->error = "[$id] error STANCER_BANK_ACCOUNT_FOR_PAYMENTS is not defined";
			return $output;
		}
	}

	if (is_object($accountMainBank)) {
	} else {
		$accountMainBank = new Account($db);
		$result = $accountMainBank->fetch(getDolGlobalInt('STANCER_BANK_MAIN_ACCOUNT_FOR_PAYOUTS'));
		if ($result < 0) {
			$error++;
			$output->error = "[$id] error STANCER_BANK_MAIN_ACCOUNT_FOR_PAYOUTS is not defined";
			return $output;
		}
	}

	//Refresh sur un historique de ... 1 mois, 60 jours ... autre ?
	$nbjour = stancerGetNumberOfDaysToGet();
	$dateFiltre = time() - (3600 * 24 * $nbjour);

	// $sp = new Stancer_payouts($db);
	try {
		$stancerApi = new StancerApi();
		// $res = $sp->fetch(null, null, $id);
		$json = $stancerApi->getRefund($id);
		if ($json === false) {
			throw new Exception($stancerApi->error);
		}
		// var_dump($json);exit;

		// $resFill = $sp->fillData($refund);
		// if ($resFill < 0) {
		// 	dol_syslog("stancerRefreshOneRefund early return due to fillData < 0: $resFill");
		// 	return -1;
		// }

		//object exist in database ?
		// if ($res) {
		// 	$res2 = $sp->update($user);
		// } else {
		// 	$res2 = $sp->create($user);
		// }

		$label = "(Refund)";
		//Ajout des virements de compte à compte ...

		// if($id == "pout_W1PpmCVl8CUfiRty3BbHRCVl") {
		// 	print $json['total'];
		// 	print "<br />";
		// 	print json_encode($json);exit;
		// }
		$amount = 0;
		if ($json['amount'] > 0) {
			$amount = $json['amount'] / 100;
		}

		//dateo est un timestamp
		$dateo = isset($json['created']) ? (string) $json['created'] : '';
		$datev = null;
		if (!empty($json['date_bank'])) {
			$datev = (string) $json['date_bank'];
		}

		$paymentID = $json['payment'];
		$payment = new Stancer_payments($db);
		$resPayment = $payment->fetch(0, '', $paymentID);
		if ($resPayment) {
			$companyobj = new Societe($db);
			$resCo = $companyobj->fetch($payment->fk_soc);
			if ($resCo) {
				$label = "Remb. " . $companyobj->name . " / " . $payment->order_id;
			} else {
				dol_syslog("stancer [$id] stancerRefreshOneRefund cannot resolve company for fk_soc=" . $payment->fk_soc, LOG_WARNING);
				$label = "Remb. " . $payment->order_id;
			}
		} else {
			dol_syslog("stancer [$id] stancerRefreshOneRefund cannot find payment $paymentID in local DB", LOG_WARNING);
			$label = "(Refund) " . $id;
		}

		dol_syslog("stancer [$id] stancerRefreshOneRefund date is dateo=$dateo / datev=$datev and amount=$amount");

		if (!empty($dateo) && isset($amount) && $amount > 0) {
			dol_syslog("stancer [$id] stancerRefreshOneRefund add bank line");
			// F4: route through the same fiscal-date lock as the fee/transfer bank
			// helpers, and dedup on the Stancer refund id ALONE (not id+amount) so a
			// re-refresh never books a second line.
			if (stancerIsBankLineDateLocked($dateo)) {
				dol_syslog("stancer [$id] stancerRefreshOneRefund date $dateo is in a locked fiscal period, bank line not added", LOG_WARNING);
			} else {
				$sqlDedup = "SELECT rowid FROM " . MAIN_DB_PREFIX . "bank WHERE num_chq = '" . $db->escape($id) . "' AND fk_account = " . ((int) $accountStancer->id);
				$resDedup = $db->query($sqlDedup);
				if ($resDedup && $db->num_rows($resDedup) > 0) {
					dol_syslog("stancer [$id] stancerRefreshOneRefund duplicate entry (by refund id) for account=" . $accountStancer->id . ", do not add line");
				} else {
					// Account::addline() expects a timestamp. Stancer sends a unix timestamp,
					// but a 'YYYY-MM-DD' string can also reach us, so convert accordingly:
					// a blind (int) cast would turn '2024-05-12' into the year 2024.
					$dateots = is_numeric($dateo) ? (int) $dateo : (int) dol_stringtotime($dateo, 1);
					$bank_line_id_from = $accountStancer->addline($dateots, '', $label, (float) price2num(-1 * $amount), $id, 0, $user);
					if (!($bank_line_id_from > 0)) {
						$error++;
						dol_syslog("stancer [$id] stancerRefreshOneRefund addline failed on account=" . $accountStancer->id . " (date=$dateo, amount=$amount): " . $accountStancer->error, LOG_ERR);
					}
				}
			}

			// erics add new line on bank account for Stancer Fees
			// if ($conf->global->STANCER_ADD_FEES == 'PAYOUT') {
			// 	$fees= $refund->getFees() / 100;
			// 	$ref = $refund->getId();
			// 	$bankaccountid = getDolGlobalString('STANCER_BANK_ACCOUNT_FOR_PAYMENTS');
			// 	dol_syslog("STANCER_ADD_FEES is on each DISPUTE in stancer_payouts_list.php ....");
			// 	$resAddPaiment = stancerAddPaimentFeeOnBank($ref, $fees, $bankaccountid, $refund->getId(), $dateo, $datev);
			// 	if ($resAddPaiment < 0) {
			// 		$output->error = "error on stancerAddPaimentFeeOnBank for " .$ref;
			// 	}
			// }
		} else {
			dol_syslog("stancer [$id] stancerRefreshOneRefund cannot add bank line: dateo=" . json_encode($dateo) . " amount=" . json_encode($amount), LOG_ERR);
			$output->error = "[$id] stancerRefreshOneRefund :: missing date or invalid amount (dateo=" . json_encode($dateo) . ", amount=" . json_encode($amount) . ")";
		}
	} catch (Exception $e) {
		$message = $e->getMessage();
		dol_syslog("stancer [$id] stancerRefreshOneRefund exception (1) occurs for id=$id message=" . $message, LOG_ERR);
		$output->error = "[$id] stancerRefreshOneRefund exception (1) occurs for id=$id message=" . $message;
	}
	return $output;
}

/**
 * Fetch all refunds from Stancer API and update local DB
 *
 * @param  bool        $userMessage  Show event messages to user
 * @param  int|null    $lastrun      Last run timestamp or null
 * @return stdClass    Object with error and message properties
 */
function stancerRefreshAllRefunds($userMessage = true, $lastrun = null)
{
	global $langs, $db, $user, $conf;
	dol_syslog("stancerRefreshAllRefunds, lastrun=$lastrun");
	$stancerApi = new StancerApi();

	$output = new StdClass();
	$output->error = '';
	$output->message = '';

	$mailNotif = false;
	if (getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', '') != '' && getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT_DETAILS', '') != '') {
		$mailNotif = true;
	}

	$sr = new Stancer_refunds($db);

	$nbjour = stancerGetNumberOfDaysToGet();
	$dateFiltre = time() - (3600 * 24 * $nbjour);
	if (!empty($lastrun)) {
		$dateFiltre = $lastrun;
	}

	$limit = stancerGetNumberOfItemToGet();
	$start = 0;
	$maxPages = 50;
	$page = 0;
	$counter = 0;

	do {
		$page++;
		dol_syslog("stancerRefreshAllRefunds page=$page, start=$start, limit=$limit");

		$listResult = $stancerApi->listRefunds(['created' => $dateFiltre, 'start' => $start, 'limit' => $limit]);

		if ($listResult === false) {
			dol_syslog("stancerRefreshAllRefunds API error on page $page: " . $stancerApi->error, LOG_ERR);
			$output->error = $stancerApi->error;
			if ($stancerApi->lastHttpCode == 401) {
				setEventMessages($langs->trans('StancerApiAuthError', $stancerApi->error), null, 'errors');
			}
			return $output;
		}

		$refunds = isset($listResult['refunds']) ? $listResult['refunds'] : (is_array($listResult) ? $listResult : []);
		$nbResults = count($refunds);
		dol_syslog("stancerRefreshAllRefunds page=$page got $nbResults results");

		foreach ($refunds as $refundData) {
			$counter++;
			// Reset per refund: the mail track id must never point at the previous refund's invoice
			$reopenRes = null;
			$refundId = isset($refundData['id']) ? $refundData['id'] : '';
			if (empty($refundId)) {
				dol_syslog("stancerRefreshAllRefunds skipping entry with no id", LOG_WARNING);
				continue;
			}

			// Fetch full refund data from API
			$refund = $stancerApi->getRefund($refundId);
			if ($refund === false) {
				dol_syslog("stancerRefreshAllRefunds cannot fetch refund $refundId (HTTP " . $stancerApi->lastHttpCode . "): " . $stancerApi->error, LOG_WARNING);
				if ($stancerApi->lastHttpCode == 401 || $stancerApi->lastHttpCode == 429 || $stancerApi->lastHttpCode >= 500) {
					$output->error = $stancerApi->error;
					dol_syslog("stancerRefreshAllRefunds aborting due to HTTP " . $stancerApi->lastHttpCode, LOG_ERR);
					if ($stancerApi->lastHttpCode == 401) {
						setEventMessages($langs->trans('StancerApiAuthError', $stancerApi->error), null, 'errors');
					} else {
						setEventMessages($langs->trans('StancerApiServerError', $stancerApi->lastHttpCode, $stancerApi->error), null, 'errors');
					}
					return $output;
				}
				continue;
			}

			$sr = new Stancer_refunds($db);
			$res = $sr->fetch(0, null, $refundId);
			$resFill = $sr->fillDataFromApi($refund);
			if ($resFill < 0) {
				dol_syslog("stancerRefreshAllRefunds next loop due to fillDataFromApi < 0: $resFill", LOG_WARNING);
				continue;
			}

			// Resolve fk_soc from related payment
			if (!empty($sr->payment_id) && empty($sr->fk_soc)) {
				$sqlSoc = "SELECT fk_soc FROM " . MAIN_DB_PREFIX . "stancer_stancer_payments";
				$sqlSoc .= " WHERE stancer_id = '" . $db->escape($sr->payment_id) . "'";
				$sqlSoc .= " AND entity = " . ((int) $conf->entity);
				$sqlSoc .= " LIMIT 1";
				$resSoc = $db->query($sqlSoc);
				if ($resSoc) {
					$objSoc = $db->fetch_object($resSoc);
					if ($objSoc && !empty($objSoc->fk_soc)) {
						$sr->fk_soc = (int) $objSoc->fk_soc;
						dol_syslog("stancerRefreshAllRefunds resolved fk_soc=" . $sr->fk_soc . " for refund " . $refundId);
					} else {
						dol_syslog("stancerRefreshAllRefunds no fk_soc found for payment_id=" . $sr->payment_id . " on refund " . $refundId, LOG_WARNING);
					}
				} else {
					dol_syslog("stancerRefreshAllRefunds SQL error resolving fk_soc: " . $db->lasterror(), LOG_ERR);
				}
			}

			if ($res) {
				$sr->update($user);
			} else {
				$sr->create($user);
			}

			// A refund made from a credit note is already recorded on it (negative payment
			// numbered with the refund id): reopening the source invoice would count it twice.
			$recordedOnCreditNote = false;
			$sqlRec = "SELECT rowid FROM " . MAIN_DB_PREFIX . "paiement WHERE num_paiement = '" . $db->escape($refundId) . "' AND entity = " . ((int) $conf->entity) . " LIMIT 1";
			$resRec = $db->query($sqlRec);
			if ($resRec && $db->num_rows($resRec) > 0) {
				$recordedOnCreditNote = true;
			}

			// If refund is confirmed, reopen the linked invoice (or invoices for grouped payments)
			if (!$recordedOnCreditNote && in_array($sr->status, [1, 2]) && !empty($sr->payment_id)) {
				$reopenRes = stancerReopenInvoiceFromPayment($sr->payment_id, $langs->transnoentitiesnoconv('StancerRefundConfirmedReopenReason', $refundId));
				if (is_array($reopenRes)) {
					$refsList = implode('+', array_map(function ($f) {
						return $f->ref; }, $reopenRes));
					dol_syslog("stancerRefreshAllRefunds " . count($reopenRes) . " invoices ($refsList) reopened for confirmed refund $refundId (grouped payment)");
					// Downstream code expects a single Facture object; pick the first as representative.
					$reopenRes = $reopenRes[0];
				} elseif (is_object($reopenRes)) {
					dol_syslog("stancerRefreshAllRefunds invoice " . $reopenRes->ref . " reopened for confirmed refund $refundId");
				}
			}

			// Send mail notification for new refunds
			if (!$res && $mailNotif && !empty($sr->payment_id)) {
				$refundAmount = price($sr->amount / 100, 0, $langs, 1, -1, -1, $sr->currency);
				$refundTrackid = (isset($reopenRes) && is_object($reopenRes) && !empty($reopenRes->id)) ? 'inv' . $reopenRes->id : (!empty($sr->fk_soc) ? 'thi' . $sr->fk_soc : '');
				stancerSendMail(getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', ''), $langs->transnoentitiesnoconv('StancerMailSubjectNewRefund', $refundId, $refundAmount), $langs->transnoentitiesnoconv('StancerMailNewRefund', $refundId, $refundAmount, $sr->payment_id), false, '', $refundTrackid);
			}
		}

		$start += $limit;
	} while ($nbResults >= $limit && $page < $maxPages);

	if ($page >= $maxPages) {
		dol_syslog("stancerRefreshAllRefunds reached max pages ($maxPages), some refunds may not have been synced", LOG_WARNING);
	}

	dol_syslog("stancerRefreshAllRefunds done: $counter refunds processed in $page pages");
	if ($userMessage && $counter > 0) {
		setEventMessages($langs->trans('StancerRefreshDone', $counter), null, 'mesgs');
	}

	return $output;
}


/**
 * Fetch all disputes from Stancer API and update local DB
 *
 * @param  bool        $userMessage  Show event messages to user
 * @param  int|null    $lastrun      Last run timestamp or null
 * @return stdClass    Object with error and message properties
 */
function stancerRefreshAllDisputes($userMessage = true, $lastrun = null)
{
	global $langs, $db, $user, $conf;
	dol_syslog("stancerRefreshAllDisputes, lastrun=$lastrun");

	dol_include_once('/stancer/class/stancer_disputes.class.php');
	$stancerApi = new StancerApi();

	$output = new StdClass();
	$output->error = '';
	$output->message = '';

	$mailNotif = false;
	if (getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', '') != '' && getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT_DETAILS', '') != '') {
		$mailNotif = true;
	}

	$nbjour = stancerGetNumberOfDaysToGet();
	$dateFiltre = time() - (3600 * 24 * $nbjour);
	if (!empty($lastrun)) {
		$dateFiltre = $lastrun;
	}

	$limit = stancerGetNumberOfItemToGet();
	$start = 0;
	$maxPages = 50;
	$page = 0;
	$counter = 0;

	do {
		$page++;
		dol_syslog("stancerRefreshAllDisputes page=$page, start=$start, limit=$limit");

		$listResult = $stancerApi->listDisputes(['created' => $dateFiltre, 'start' => $start, 'limit' => $limit]);

		if ($listResult === false) {
			dol_syslog("stancerRefreshAllDisputes API error on page $page: " . $stancerApi->error, LOG_ERR);
			$output->error = $stancerApi->error;
			if ($stancerApi->lastHttpCode == 401) {
				setEventMessages($langs->trans('StancerApiAuthError', $stancerApi->error), null, 'errors');
			}
			return $output;
		}

		$disputes = isset($listResult['disputes']) ? $listResult['disputes'] : (is_array($listResult) ? $listResult : []);
		$nbResults = count($disputes);
		dol_syslog("stancerRefreshAllDisputes page=$page got $nbResults results");

		foreach ($disputes as $disputeData) {
			$counter++;
			$disputeId = isset($disputeData['id']) ? $disputeData['id'] : '';
			if (empty($disputeId)) {
				dol_syslog("stancerRefreshAllDisputes skipping entry with no id", LOG_WARNING);
				continue;
			}

			// Fetch full dispute data from API
			$dispute = $stancerApi->getDispute($disputeId);
			if ($dispute === false) {
				dol_syslog("stancerRefreshAllDisputes cannot fetch dispute $disputeId (HTTP " . $stancerApi->lastHttpCode . "): " . $stancerApi->error, LOG_WARNING);
				if ($stancerApi->lastHttpCode == 401 || $stancerApi->lastHttpCode == 429 || $stancerApi->lastHttpCode >= 500) {
					$output->error = $stancerApi->error;
					dol_syslog("stancerRefreshAllDisputes aborting due to HTTP " . $stancerApi->lastHttpCode, LOG_ERR);
					if ($stancerApi->lastHttpCode == 401) {
						setEventMessages($langs->trans('StancerApiAuthError', $stancerApi->error), null, 'errors');
					} else {
						setEventMessages($langs->trans('StancerApiServerError', $stancerApi->lastHttpCode, $stancerApi->error), null, 'errors');
					}
					return $output;
				}
				continue;
			}

			$sd = new Stancer_disputes($db);
			$res = $sd->fetch(0, '', $disputeId);
			$oldStatus = $res ? $sd->status : '';
			$resFill = $sd->fillDataFromApi($dispute);
			if ($resFill < 0) {
				dol_syslog("stancerRefreshAllDisputes next loop due to fillDataFromApi < 0: $resFill", LOG_WARNING);
				continue;
			}

			// Resolve fk_soc from related payment
			if (!empty($sd->payment_id) && empty($sd->fk_soc)) {
				$sqlSoc = "SELECT fk_soc FROM " . MAIN_DB_PREFIX . "stancer_stancer_payments";
				$sqlSoc .= " WHERE stancer_id = '" . $db->escape($sd->payment_id) . "'";
				$sqlSoc .= " AND entity = " . ((int) $conf->entity);
				$sqlSoc .= " LIMIT 1";
				$resSoc = $db->query($sqlSoc);
				if ($resSoc) {
					$objSoc = $db->fetch_object($resSoc);
					if ($objSoc && !empty($objSoc->fk_soc)) {
						$sd->fk_soc = (int) $objSoc->fk_soc;
						dol_syslog("stancerRefreshAllDisputes resolved fk_soc=" . $sd->fk_soc . " for dispute " . $disputeId);
					} else {
						dol_syslog("stancerRefreshAllDisputes no fk_soc found for payment_id=" . $sd->payment_id . " on dispute " . $disputeId, LOG_WARNING);
					}
				} else {
					dol_syslog("stancerRefreshAllDisputes SQL error resolving fk_soc: " . $db->lasterror(), LOG_ERR);
				}
			}

			if ($res) {
				$sd->update($user);
			} else {
				$sd->create($user);
			}

			// A dispute means the money came back: one AC_PAYMENT_STANCER_KO per invoice of
			// the payment, deduplicated on the payment id (the payment refresh may have seen
			// the "disputed" status first)
			if (!empty($sd->payment_id)) {
				$disputeDate = stancerApiDate(isset($dispute['created']) ? $dispute['created'] : null);
				$disputeCode = isset($dispute['response']) ? (string) $dispute['response'] : '';
				$disputeMessage = stancerGetSepaResponseMessage($disputeCode);
				if ($disputeMessage === $disputeCode) {
					$disputeMessage = '';
				}
				foreach (stancerGetInvoicesFromPayment($sd->payment_id) as $disputedInvoice) {
					stancerAddPaymentResultEvent($disputedInvoice, false, (string) $sd->payment_id, 'disputed', $disputeCode, $disputeMessage, ($disputeDate instanceof DateTime) ? $disputeDate->getTimestamp() : null);
				}
			}

			// Statuses meaning the money is lost (dispute won by customer or not contestable)
			$lostStatuses = array('lost', 'accepted', 'out_of_time', 'not_contestable');
			$isLost = in_array($sd->status, $lostStatuses);
			$justBecameLost = $isLost && !in_array($oldStatus, $lostStatuses);

			// Reopen invoice + send notifications only once per dispute (ActionComm deduplication)
			if ($isLost && !empty($sd->payment_id)) {
				$actionCodeReopen = 'DISPUTE_REOPEN_' . $disputeId;
				$actioncommCheck = new ActionComm($db);
				// The module requires Dolibarr 15 or above, where getActions() no longer takes the database handler.
				$existingReopen = $actioncommCheck->getActions(0, 0, '', " AND code='AC_" . $db->escape($actionCodeReopen) . "'");

				if (empty($existingReopen)) {
					// Reopen invoice (returns Facture for solo, array<Facture> for grouped, 0 or -1 on failure)
					$reopenRes = stancerReopenInvoiceFromPayment($sd->payment_id, $langs->transnoentitiesnoconv('StancerDisputeLostReopenReason', $disputeId));
					if (is_array($reopenRes)) {
						$refsList = implode('+', array_map(function ($f) {
							return $f->ref; }, $reopenRes));
						dol_syslog("stancerRefreshAllDisputes " . count($reopenRes) . " invoices ($refsList) reopened for lost dispute $disputeId (status=" . $sd->status . ", grouped payment)");
					} elseif (is_object($reopenRes)) {
						dol_syslog("stancerRefreshAllDisputes invoice " . $reopenRes->ref . " reopened for lost dispute $disputeId (status=" . $sd->status . ")");
					} elseif ($reopenRes == 0) {
						dol_syslog("stancerRefreshAllDisputes dispute $disputeId: no invoice found or already unpaid for payment " . $sd->payment_id, LOG_WARNING);
					} else {
						dol_syslog("stancerRefreshAllDisputes dispute $disputeId: error reopening invoice for payment " . $sd->payment_id, LOG_ERR);
					}

					// Record ActionComm on each reopened invoice (or fallback to payment object).
					$actionTargets = array();
					if (is_array($reopenRes)) {
						$actionTargets = $reopenRes;
					} elseif (is_object($reopenRes)) {
						$actionTargets = array($reopenRes);
					}
					if (count($actionTargets) === 0) {
						$fallback = new Stancer_payments($db);
						$fallback->fetch(0, '', $sd->payment_id);
						$actionTargets[] = $fallback;
					}
					foreach ($actionTargets as $actionObject) {
						stancerAddActionComm($actionObject, $actionCodeReopen, $langs->transnoentitiesnoconv('StancerDisputeLostReopenReason', $disputeId), 'Dispute ' . $disputeId . ' status=' . $sd->status, array(), '');
					}
					// For downstream code below (mail template, fee invoice) we use a single representative
					// Facture. On grouped payments we pick the first invoice of the group: the fee invoice
					// is created once for the whole group, and the customer email lists the group refs via the template.
					if (is_array($reopenRes) && count($reopenRes) > 0) {
						$reopenRes = $reopenRes[0];
					}

					// Admin mail notification
					if ($mailNotif) {
						$disputeAmount = price($sd->amount / 100, 0, $langs, 1, -1, -1, strtoupper($sd->currency));
						$clientName = '?';
						if (!empty($sd->fk_soc)) {
							$socForMail = new Societe($db);
							if ($socForMail->fetch($sd->fk_soc) > 0) {
								$clientName = $socForMail->name;
							}
						}
						$invoiceRef = '?';
						$invoiceRefWithLink = '?';
						if (is_object($reopenRes)) {
							$invoiceRef = $reopenRes->ref;
							$invoiceUrl = getDolGlobalString('MAIN_URL_ROOT', '') . '/compta/facture/card.php?facid=' . $reopenRes->id;
							$invoiceRefWithLink = '<a href="' . dol_escape_htmltag($invoiceUrl) . '">' . dol_escape_htmltag($invoiceRef) . '</a>';
						}
						$sepaCode = !empty($sd->response) ? $sd->response : '-';
						$disputeTrackid = is_object($reopenRes) ? 'inv' . $reopenRes->id : (!empty($sd->fk_soc) ? 'thi' . $sd->fk_soc : '');
						stancerSendMail(
							getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', ''),
							$langs->transnoentitiesnoconv('StancerMailSubjectNewDispute', $sd->dispute_type, $invoiceRef, $clientName, $disputeAmount),
							// transnoentitiesnoconv() sprintf's over five parameters at most, so the
							// two remaining fields live in their own key.
							// The body is HTML: every value coming from the API or the database is escaped
							$langs->transnoentitiesnoconv('StancerMailNewDispute', dol_escape_htmltag($clientName), $invoiceRefWithLink, $disputeAmount, dol_escape_htmltag((string) $sd->dispute_type), dol_escape_htmltag((string) $sd->status))
								. $langs->transnoentitiesnoconv('StancerMailNewDisputeDetails', dol_escape_htmltag($sepaCode), dol_escape_htmltag((string) $disputeId)),
							false, '', $disputeTrackid
						);
					}

					// SEPA rejection: customer email via template + fee invoice
					if (!empty($sd->response) && !empty($sd->fk_soc)) {
						// Customer email: only if invoice was found and reopened (we need the Facture object for the template)
						if (is_object($reopenRes) && getDolGlobalString('STANCER_AUTO_MAIL_INVOICES_ERROR', '') != '') {
							$ccEmail = getDolGlobalString('STANCER_EMAIL_INFO_SEPA', '');
							$mailRes = stancerSendInvoiceMailModele(
								getDolGlobalString('STANCER_AUTO_MAIL_INVOICES_ERROR', ''),
								$reopenRes,
								'BILL_SEPADISPUTE_REJECT_SENTBYMAIL',
								0,
								true,
								$ccEmail
							);
							if ($mailRes > 0) {
								dol_syslog("stancerRefreshAllDisputes dispute $disputeId SEPA rejection template email sent for invoice " . $reopenRes->ref . " (code " . $sd->response . ")", LOG_INFO);
							} elseif ($mailRes === null || $mailRes === 0) {
								// F7: null/0 is a skip (dedup or empty from/to recipient), not a failure.
								dol_syslog("stancerRefreshAllDisputes dispute $disputeId SEPA rejection template email skipped for invoice " . $reopenRes->ref, LOG_DEBUG);
							} else {
								dol_syslog("stancerRefreshAllDisputes dispute $disputeId SEPA rejection template email failed for invoice " . $reopenRes->ref . ": result=$mailRes", LOG_ERR);
							}
						} elseif (!is_object($reopenRes)) {
							dol_syslog("stancerRefreshAllDisputes dispute $disputeId cannot send customer template email: no invoice found for payment " . $sd->payment_id, LOG_WARNING);
						} else {
							dol_syslog("stancerRefreshAllDisputes dispute $disputeId STANCER_AUTO_MAIL_INVOICES_ERROR not configured, skip customer email", LOG_DEBUG);
						}

						// Auto-create rejection fee invoice if enabled
						if (getDolGlobalString('STANCER_SEPA_REJECTION_FEE_AUTO_APPLY')) {
							$invoiceRef = is_object($reopenRes) ? $reopenRes->ref : '';
							$feeResult = stancerCreateRejectionFeeInvoice($sd->fk_soc, $sd->response, $invoiceRef);
							if (is_object($feeResult)) {
								dol_syslog("stancerRefreshAllDisputes dispute $disputeId rejection fee invoice created: " . $feeResult->ref, LOG_INFO);
							} else {
								dol_syslog("stancerRefreshAllDisputes dispute $disputeId rejection fee invoice error: " . $feeResult, LOG_ERR);
							}
						}
					}
				} else {
					dol_syslog("stancerRefreshAllDisputes dispute $disputeId already processed (ActionComm $actionCodeReopen exists), skip reopen/mail/fee", LOG_DEBUG);
				}
			}

			// Admin mail for new disputes that are NOT yet lost (informational)
			if (!$res && !$isLost && $mailNotif && !empty($sd->payment_id)) {
				$disputeAmount = price($sd->amount / 100, 0, $langs, 1, -1, -1, strtoupper($sd->currency));
				$clientName = '?';
				if (!empty($sd->fk_soc)) {
					$socForMail = new Societe($db);
					if ($socForMail->fetch($sd->fk_soc) > 0) {
						$clientName = $socForMail->name;
					}
				}
				// Try to find invoice ref from Dolibarr payment
				$invoiceRef = '?';
				$invoiceRefWithLink = '?';
				$sqlInvLookup = "SELECT f.rowid, f.ref FROM " . MAIN_DB_PREFIX . "paiement AS p";
				$sqlInvLookup .= " INNER JOIN " . MAIN_DB_PREFIX . "paiement_facture AS pf ON pf.fk_paiement = p.rowid";
				$sqlInvLookup .= " INNER JOIN " . MAIN_DB_PREFIX . "facture AS f ON f.rowid = pf.fk_facture";
				$sqlInvLookup .= " WHERE p.num_paiement = '" . $db->escape($sd->payment_id) . "'";
				$sqlInvLookup .= " LIMIT 1";
				$resInvLookup = $db->query($sqlInvLookup);
				if ($resInvLookup) {
					$objInvLookup = $db->fetch_object($resInvLookup);
					if ($objInvLookup && !empty($objInvLookup->ref)) {
						$invoiceRef = $objInvLookup->ref;
						$invoiceUrl = getDolGlobalString('MAIN_URL_ROOT', '') . '/compta/facture/card.php?facid=' . $objInvLookup->rowid;
						$invoiceRefWithLink = '<a href="' . $invoiceUrl . '">' . $invoiceRef . '</a>';
					}
				}
				$sepaCode = !empty($sd->response) ? $sd->response : '-';
				$disputeTrackid = (!empty($objInvLookup) && !empty($objInvLookup->rowid)) ? 'inv' . $objInvLookup->rowid : (!empty($sd->fk_soc) ? 'thi' . $sd->fk_soc : '');
				stancerSendMail(
					getDolGlobalString('STANCER_AUTO_MAIL_NOTIFICATIONS_PAYOUT', ''),
					$langs->transnoentitiesnoconv('StancerMailSubjectNewDispute', $sd->dispute_type, $invoiceRef, $clientName, $disputeAmount),
					// transnoentitiesnoconv() sprintf's over five parameters at most, so the
					// two remaining fields live in their own key.
					$langs->transnoentitiesnoconv('StancerMailNewDispute', $clientName, $invoiceRefWithLink, $disputeAmount, $sd->dispute_type, $sd->status)
						. $langs->transnoentitiesnoconv('StancerMailNewDisputeDetails', $sepaCode, $disputeId),
					false, '', $disputeTrackid
				);
			}
		}

		$start += $limit;
	} while ($nbResults >= $limit && $page < $maxPages);

	if ($page >= $maxPages) {
		dol_syslog("stancerRefreshAllDisputes reached max pages ($maxPages), some disputes may not have been synced", LOG_WARNING);
	}

	dol_syslog("stancerRefreshAllDisputes done: $counter disputes processed in $page pages");
	if ($userMessage && $counter > 0) {
		setEventMessages($langs->trans('StancerRefreshDone', $counter), null, 'mesgs');
	}

	return $output;
}


/**
 * Create a refund on Stancer for a given payment
 *
 * @param  string  $paymentStancerId  Stancer payment ID (paym_xxx) or payment intent ID (pi_xxx)
 * @param  int       $amount            Amount to refund in cents (null = full refund)
 * @param  int       $socid             Thirdparty of the refund, when the local payment row does not give it
 * @return stdClass  Object with error and message properties, and refund_id, refund_status on success
 */
function stancerCreateRefund($paymentStancerId, $amount = null, $socid = 0)
{
	global $langs, $db, $user, $conf;

	dol_syslog("stancerCreateRefund paymentStancerId=$paymentStancerId, amount=$amount");

	$output = new StdClass();
	$output->error = '';
	$output->message = '';
	$output->refund_id = '';
	$output->refund_status = '';

	if (empty($paymentStancerId)) {
		$output->error = "stancerCreateRefund: paymentStancerId is required";
		dol_syslog($output->error, LOG_ERR);
		return $output;
	}

	try {
		$stancerApi = new StancerApi();

		// A payment intent (pi_xxx, payments made through the checkout of an online
		// shop) is read and refunded through its own endpoints, /refunds/ only takes a paym_xxx.
		$isPaymentIntent = (strpos($paymentStancerId, 'pi_') === 0);

		// Get the payment from Stancer
		$paymentData = $isPaymentIntent ? $stancerApi->getPaymentIntent($paymentStancerId) : $stancerApi->getPayment($paymentStancerId);
		if ($paymentData === false) {
			throw new Exception($stancerApi->error);
		}

		// Check payment status - can only refund captured payments
		$status = isset($paymentData['status']) ? $paymentData['status'] : '';
		if ($status !== 'captured') {
			$output->error = "stancerCreateRefund: payment status is '$status', can only refund 'captured' payments";
			dol_syslog($output->error, LOG_ERR);
			return $output;
		}

		// Determine refund amount
		if (!empty($amount) && $amount > 0) {
			// Partial refund
			$refundAmount = $amount;
			dol_syslog("stancerCreateRefund: partial refund of $amount cents");
		} else {
			// Full refund - use payment amount
			$refundAmount = $paymentData['amount'];
			dol_syslog("stancerCreateRefund: full refund of " . $paymentData['amount'] . " cents");
		}

		// Create the refund via API
		if ($isPaymentIntent) {
			$refundData = $stancerApi->refundPaymentIntent($paymentStancerId, $refundAmount);
		} else {
			$refundData = $stancerApi->createRefund(array(
				'payment' => $paymentStancerId,
				'amount' => $refundAmount
			));
		}
		if ($refundData === false) {
			throw new Exception($stancerApi->error);
		}

		$refundId = $refundData['id'];
		$output->refund_id = $refundId;
		$output->refund_status = isset($refundData['status']) ? (string) $refundData['status'] : '';
		$output->message = "Refund created successfully: $refundId";
		dol_syslog($output->message);

		// Save refund in local database
		$localRefund = new Stancer_refunds($db);
		$localRefund->refund_id = $refundId;
		$localRefund->payment_id = (!empty($refundData['payment']) ? (string) $refundData['payment'] : $paymentStancerId);
		$localRefund->amount = $refundAmount;
		$localRefund->currency = isset($paymentData['currency']) ? $paymentData['currency'] : 'eur';
		$localRefund->status = Stancer_refunds::STATUS_VALIDATED;
		$localRefund->live_mode = getDolGlobalString('STANCER_IS_PROD', '0');
		$localRefund->created = dol_now();

		// Try to get fk_soc from local payment record
		$localPayment = new Stancer_payments($db);
		$resPayment = $localPayment->fetch(0, '', $paymentStancerId);
		if ($resPayment > 0 && !empty($localPayment->fk_soc)) {
			$localRefund->fk_soc = $localPayment->fk_soc;
		} elseif (!empty($socid)) {
			$localRefund->fk_soc = (int) $socid;
		}

		$resCreate = $localRefund->create($user);
		if ($resCreate < 0) {
			dol_syslog("stancerCreateRefund: warning, could not save refund locally: " . $localRefund->error, LOG_WARNING);
		}
	} catch (Exception $e) {
		$message = $e->getMessage();
		dol_syslog("stancerCreateRefund exception: $message", LOG_ERR);
		$output->error = "stancerCreateRefund exception: $message";
	}

	return $output;
}

/**
 * Create a refund for a Dolibarr payment record
 *
 * @param  int       $paymentRowId  Local payment rowid in llx_stancer_stancer_payments
 * @param  int       $amount        Amount to refund in cents (null = full refund)
 * @return stdClass  Object with error and message properties
 */
function stancerCreateRefundFromPaymentId($paymentRowId, $amount = null)
{
	global $db;

	dol_syslog("stancerCreateRefundFromPaymentId paymentRowId=$paymentRowId, amount=$amount");

	$output = new StdClass();
	$output->error = '';
	$output->message = '';
	$output->refund_id = '';

	$payment = new Stancer_payments($db);
	$res = $payment->fetch($paymentRowId);

	if ($res <= 0) {
		$output->error = "stancerCreateRefundFromPaymentId: payment not found with rowid=$paymentRowId";
		dol_syslog($output->error, LOG_ERR);
		return $output;
	}

	if (empty($payment->stancer_id)) {
		$output->error = "stancerCreateRefundFromPaymentId: payment has no stancer_id";
		dol_syslog($output->error, LOG_ERR);
		return $output;
	}

	return stancerCreateRefund($payment->stancer_id, $amount);
}

/**
 * Stancer payments a credit note can be refunded on: the card payments recorded on its
 * source invoice. A payment recorded by an online shop through the REST API carries the
 * payment intent id (pi_xxx) in num_paiement and is unknown to llx_stancer_stancer_payments,
 * so the Dolibarr payments are read first, then the local Stancer payments as a fallback.
 *
 * @param  Facture  $creditNote  Credit note
 * @return array<string,array{stancer_id:string,paid:float,paiementid:int,label:string}>  Keyed by Stancer id
 */
function stancerCreditNoteRefundSources($creditNote)
{
	global $db, $langs;

	$sources = array();
	if (empty($creditNote->fk_facture_source)) {
		return $sources;
	}
	$sourceId = (int) $creditNote->fk_facture_source;

	$sql = "SELECT p.ref, p.num_paiement, p.fk_paiement, SUM(pf.amount) AS paid";
	$sql .= " FROM " . MAIN_DB_PREFIX . "paiement AS p";
	$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "paiement_facture AS pf ON pf.fk_paiement = p.rowid";
	$sql .= " WHERE pf.fk_facture = " . $sourceId;
	$sql .= " AND (p.num_paiement LIKE 'pi\_%' OR p.num_paiement LIKE 'paym\_%')";
	$sql .= " GROUP BY p.ref, p.num_paiement, p.fk_paiement";
	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$paid = (float) price2num($obj->paid, 'MT');
			if ($paid <= 0) {
				continue;
			}
			$sources[(string) $obj->num_paiement] = array(
				'stancer_id' => (string) $obj->num_paiement,
				'paid' => $paid,
				'paiementid' => (int) $obj->fk_paiement,
				'label' => $obj->ref . ' - ' . $obj->num_paiement . ' - ' . price($paid, 0, $langs, 1, -1, -1, $creditNote->multicurrency_code ?: getDolGlobalString('MAIN_MONNAIE')),
			);
		}
		$db->free($resql);
	} else {
		dol_syslog("stancerCreditNoteRefundSources SQL error: " . $db->lasterror(), LOG_ERR);
	}

	// Fallback: a captured payment of the module whose Dolibarr payment does not carry its id
	$sp = new Stancer_payments($db);
	$resSP = $sp->fetchAll('DESC', 't.rowid', 0, 0, array(
		'customsql' => "live_mode = '" . getDolGlobalString('STANCER_IS_PROD', '0') . "' AND status = '" . Stancer_payments::STATUS_CAPTURED . "' AND (unique_id LIKE '%INV=" . $sourceId . "' OR unique_id LIKE '%INV=" . $sourceId . ".%')"
	));
	if (is_array($resSP)) {
		foreach ($resSP as $payment) {
			if (empty($payment->stancer_id) || isset($sources[$payment->stancer_id]) || empty($payment->amount)) {
				continue;
			}
			$paid = (float) price2num($payment->amount / 100, 'MT');
			$sources[$payment->stancer_id] = array(
				'stancer_id' => (string) $payment->stancer_id,
				'paid' => $paid,
				'paiementid' => (int) dol_getIdFromCode($db, 'CB', 'c_paiement', 'code', 'id', 1),
				'label' => $payment->stancer_id . ' - ' . price($paid, 0, $langs, 1, -1, -1, getDolGlobalString('MAIN_MONNAIE')),
			);
		}
	}

	return $sources;
}

/**
 * Amount already refunded on a Stancer payment, read from Stancer (refunds that failed or
 * were not honored are left out). There is no idempotency key on the refund endpoints:
 * this is what keeps a second refund from going through.
 *
 * @param  string  $stancerId  Payment intent (pi_xxx) or payment (paym_xxx) ID
 * @return int|false           Amount in cents, false when Stancer could not be read
 */
function stancerRefundedAmountCents($stancerId)
{
	$stancerApi = new StancerApi();
	$refunds = $stancerApi->listRefundsOf($stancerId);
	if ($refunds === false) {
		dol_syslog("stancerRefundedAmountCents $stancerId: " . $stancerApi->error, LOG_ERR);
		return false;
	}
	$total = 0;
	foreach ($refunds as $refund) {
		$status = isset($refund['status']) ? (string) $refund['status'] : '';
		if (in_array($status, array('failed', 'not_honored', 'payment_canceled'), true)) {
			continue;
		}
		$total += (int) (isset($refund['amount']) ? $refund['amount'] : 0);
	}
	return $total;
}

/**
 * Remaining amount of a credit note, positive (a credit note is stored negative)
 *
 * @param  Facture  $creditNote  Credit note
 * @return float
 */
function stancerCreditNoteRemain($creditNote)
{
	return (float) price2num(abs((float) $creditNote->getRemainToPay(0)), 'MT');
}

/**
 * Customer orders of a credit note that can still be cancelled: those linked to the
 * credit note or to its source invoice, validated or in process.
 *
 * @param  Facture  $creditNote  Credit note
 * @return Commande[]
 */
function stancerCreditNoteOrdersToCancel($creditNote)
{
	global $db;

	require_once DOL_DOCUMENT_ROOT . '/commande/class/commande.class.php';
	$invoiceIds = array((int) $creditNote->id);
	if (!empty($creditNote->fk_facture_source)) {
		$invoiceIds[] = (int) $creditNote->fk_facture_source;
	}
	$orders = array();
	$sql = "SELECT DISTINCT ee.fk_source FROM " . MAIN_DB_PREFIX . "element_element AS ee";
	$sql .= " WHERE ee.sourcetype = 'commande' AND ee.targettype = 'facture' AND ee.fk_target IN (" . $db->sanitize(implode(',', $invoiceIds)) . ")";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog("stancerCreditNoteOrdersToCancel SQL error: " . $db->lasterror(), LOG_ERR);
		return $orders;
	}
	while ($obj = $db->fetch_object($resql)) {
		$order = new Commande($db);
		if ($order->fetch((int) $obj->fk_source) > 0 && in_array((int) $order->statut, array(Commande::STATUS_VALIDATED, Commande::STATUS_SHIPMENTONPROCESS), true)) {
			$orders[] = $order;
		}
	}
	$db->free($resql);
	return $orders;
}

/**
 * Refund a credit note by card through Stancer, then record it in Dolibarr: negative
 * payment on the credit note (Stancer refund id as its number, on the Stancer bank
 * account), credit note classified paid when nothing is left, linked orders cancelled
 * on request.
 *
 * Stancer is called first and cannot be undone: everything that can refuse is checked
 * before. When Stancer refunds but Dolibarr cannot record it, the refund id is returned
 * so the payment can be entered by hand, and nothing is retried.
 *
 * @param  Facture  $creditNote   Credit note, validated
 * @param  string   $stancerId    Payment intent or payment to refund, one of stancerCreditNoteRefundSources()
 * @param  float    $amount       Amount to refund, positive
 * @param  bool     $cancelOrder  Cancel the orders of stancerCreditNoteOrdersToCancel()
 * @param  User     $user         User
 * @return stdClass               error (empty on success), refund_id, warnings (array)
 */
function stancerRefundCreditNote($creditNote, $stancerId, $amount, $cancelOrder, $user)
{
	global $db, $langs, $conf;

	require_once DOL_DOCUMENT_ROOT . '/compta/paiement/class/paiement.class.php';
	dol_include_once('/stancer/class/stancer_refunds.class.php');

	$output = new stdClass();
	$output->error = '';
	$output->refund_id = '';
	$output->warnings = array();
	$amount = (float) price2num($amount, 'MT');

	if ($creditNote->type != Facture::TYPE_CREDIT_NOTE || $creditNote->status != Facture::STATUS_VALIDATED || !empty($creditNote->paye)) {
		$output->error = $langs->trans('StancerRefundCreditNoteNotOpen');
		return $output;
	}
	if (!empty($creditNote->multicurrency_code) && $creditNote->multicurrency_code != $conf->currency) {
		$output->error = $langs->trans('StancerRefundCurrencyNotSupported', $creditNote->multicurrency_code);
		return $output;
	}
	$sources = stancerCreditNoteRefundSources($creditNote);
	if (empty($sources[$stancerId])) {
		$output->error = $langs->trans('StancerRefundNoPaymentFound');
		return $output;
	}
	$source = $sources[$stancerId];
	$remain = stancerCreditNoteRemain($creditNote);
	if ($amount <= 0 || $amount > $remain) {
		$output->error = $langs->trans('StancerRefundAmountOutOfRange', price($amount), price($remain));
		return $output;
	}

	// Two clicks or two users at the same time: only one refund may run per credit note
	$lockName = 'stancer_refund_' . ((int) $conf->entity) . '_' . ((int) $creditNote->id);
	$locked = false;
	if (in_array($db->type, array('mysql', 'mysqli'), true)) {
		$resLock = $db->query("SELECT GET_LOCK('" . $db->escape($lockName) . "', 0) AS l");
		$objLock = $resLock ? $db->fetch_object($resLock) : null;
		if (!$objLock || (int) $objLock->l !== 1) {
			$output->error = $langs->trans('StancerRefundAlreadyRunning');
			return $output;
		}
		$locked = true;
	}

	try {
		// Ceiling: what this payment paid on the source invoice, less what Stancer already refunded
		$refundedCents = stancerRefundedAmountCents($stancerId);
		if ($refundedCents === false) {
			$output->error = $langs->trans('StancerRefundCannotReadRefunds');
			return $output;
		}
		$amountCents = StancerApi::toCents($amount);
		$ceilingCents = StancerApi::toCents($source['paid']) - $refundedCents;
		if ($amountCents > $ceilingCents) {
			$output->error = $langs->trans('StancerRefundOverPaid', price($amount), price($source['paid']), price($refundedCents / 100));
			return $output;
		}

		$result = stancerCreateRefund($stancerId, $amountCents, (int) $creditNote->socid);
		if (!empty($result->error)) {
			$output->error = $langs->trans('StancerRefundError', $result->error);
			return $output;
		}
		$output->refund_id = $result->refund_id;
		dol_syslog("stancerRefundCreditNote " . $creditNote->ref . ": Stancer refund " . $result->refund_id . " of " . $amountCents . " cents on " . $stancerId);

		// Record it in Dolibarr
		$bankAccountId = getDolGlobalInt('STANCER_BANK_ACCOUNT_FOR_PAYMENTS');
		$db->begin();
		$paiement = new Paiement($db);
		$paiement->datepaye = dol_now();
		$paiement->amounts = array($creditNote->id => -$amount);
		$paiement->multicurrency_amounts = array($creditNote->id => -$amount);
		$paiement->paiementid = $source['paiementid'];
		$paiement->num_payment = $result->refund_id;
		$paiement->fk_account = $bankAccountId;
		$paiement->note_private = $langs->transnoentitiesnoconv('StancerRefundPaymentNote', $result->refund_id, $stancerId);
		$paiementId = $paiement->create($user, 1);
		$recorded = ($paiementId > 0);
		if ($recorded && $bankAccountId > 0) {
			$recorded = ($paiement->addPaymentToBank($user, 'payment', '(CustomerInvoicePaymentBack)', $bankAccountId, '', '') > 0);
		}
		if (!$recorded) {
			$db->rollback();
			dol_syslog("stancerRefundCreditNote " . $creditNote->ref . ": refund " . $result->refund_id . " done at Stancer but the payment could not be recorded: " . $paiement->error, LOG_ERR);
			$output->error = $langs->trans('StancerRefundNotRecorded', $result->refund_id, $paiement->error);
			return $output;
		}
		$db->commit();

		if ($cancelOrder) {
			foreach (stancerCreditNoteOrdersToCancel($creditNote) as $order) {
				if ($order->cancel() < 0) {
					$output->warnings[] = $langs->trans('StancerRefundOrderNotCancelled', $order->ref, $order->error);
				}
			}
		}
	} finally {
		if ($locked) {
			$db->query("SELECT RELEASE_LOCK('" . $db->escape($lockName) . "')");
		}
	}

	return $output;
}

/**
 * Create invoice from propal
 *
 * @param DoliDB    $db         Database handler
 * @param User      $user       User object
 * @param int       $propal_id  ID du devis source
 * @param array     $options    Options (date_facture, type, deposit_percent)
 * @return string|Facture facture dolibarr ou message d'erreur
 */
function stancerCreateInvoiceFromPropal($db, $user, $propal_id, $options = [])
{
	// Load propal
	$propal = new Propal($db);
	$result = $propal->fetch($propal_id);
	if ($result <= 0) {
		dol_syslog("stancerCreateInvoiceFromPropal : propal unknown !", LOG_WARNING);
		return 'Erreur: Devis introuvable (ID: ' . $propal_id . ')';
	}
	$propal->fetch_lines();
	if (empty($propal->lines)) {
		dol_syslog("stancerCreateInvoiceFromPropal : propal with no lines !", LOG_WARNING);
		return 'Erreur: Le devis n\'a aucune ligne';
	}

	// Créer la facture
	$facture = new Facture($db);
	$facture->socid = $propal->socid;
	$facture->type = isset($options['type']) ? $options['type'] : Facture::TYPE_STANDARD;
	$facture->date = isset($options['date_facture']) ? $options['date_facture'] : dol_now();
	$facture->cond_reglement_id = $propal->cond_reglement_id;
	$facture->mode_reglement_id = $propal->mode_reglement_id;
	$facture->fk_project = $propal->fk_project;
	// Checked on the real sources (facture.class.php 18.0.8): create() inserts $ref_customer
	// when it is set and falls back on $ref_client, which is also the property the core itself
	// fills when it builds an invoice from another document. Feeding $ref_client stays right
	// on Dolibarr 15..21. The cast keeps trim() from receiving null on a propal without ref.
	// @phan-suppress-next-line PhanDeprecatedProperty
	$facture->ref_client = (string) $propal->ref_client;
	$facture->note_private = $propal->note_private;
	$facture->note_public = $propal->note_public;
	$facture->model_pdf = $propal->model_pdf;
	$facture->fk_account = $propal->fk_account;

	// Link to the source proposal
	// $origin_type does not exist on CommonObject before Dolibarr 19, so $origin is the
	// only property that records the source element on the whole supported range.
	// @phan-suppress-next-line PhanDeprecatedProperty
	$facture->origin = 'propal';
	$facture->origin_id = $propal->id;

	// Multidevise
	if (!empty($propal->multicurrency_code)) {
		$facture->multicurrency_code = $propal->multicurrency_code;
		$facture->multicurrency_tx = $propal->multicurrency_tx;
	}

	$db->begin();

	// Créer l'entête de la facture
	$facture_id = $facture->create($user);
	if ($facture_id <= 0) {
		$db->rollback();
		dol_syslog("stancerCreateInvoiceFromPropal : error creating invoice !", LOG_WARNING);
		return 'Erreur création facture: ' . implode(', ', $facture->errors);
	}

	// Add the lines
	foreach ($propal->lines as $line) {
		// Skip lines with a null quantity
		if (empty($line->qty)) {
			dol_syslog("stancerCreateInvoiceFromPropal : line with quantity = 0, next");
			continue;
		}

		$result = $facture->addline(
			$line->desc,
			$line->subprice,
			$line->qty,
			$line->tva_tx,
			$line->localtax1_tx,
			$line->localtax2_tx,
			$line->fk_product,
			$line->remise_percent,
			$line->date_start,
			$line->date_end,
			0,                              // ventil
			$line->info_bits,
			$line->fk_remise_except,
			'HT',
			0,                              // pu_ttc
			$line->product_type,
			$line->rang,
			$line->special_code,
			'propal',                       // origin
			$line->id,                      // origin_id (ligne du devis)
			0,                              // fk_parent_line
			$line->fk_fournprice,
			$line->pa_ht,
			// Propal::fetch_lines() fills $label from the custom_label column on Dolibarr 15..21
			// and no other property carries that text.
			// @phan-suppress-next-line PhanDeprecatedProperty
			$line->label,
			$line->array_options,
			100,                            // situation_percent
			0,                              // fk_prev_id
			$line->fk_unit,
			$line->multicurrency_subprice
		);

		if ($result < 0) {
			$db->rollback();
			dol_syslog("stancerCreateInvoiceFromPropal : error adding line, rollback ! " . json_encode($facture->errors), LOG_WARNING);
			return 'Erreur ajout ligne: ' . implode(', ', $facture->errors);
		}
	}

	// Créer le lien dans element_element
	$facture->add_object_linked('propal', $propal->id);

	$db->commit();

	return $facture;
}
