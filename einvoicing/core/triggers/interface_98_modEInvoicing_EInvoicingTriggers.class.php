<?php
/* Copyright (C) 2023		Laurent Destailleur			<eldy@users.sourceforge.net>
 * Copyright (C) 2026		Mohamed DAOUD				<daoud.mouhamed@gmail.com>
 * Copyright (C) 2026		Frédéric France				<frederic.france@free.fr>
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
 * \file    core/triggers/interface_98_modEInvoicing_EInvoicingTriggers.class.php
 * \ingroup einvoicing
 * \brief   Triggers for EInvoicing module
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
// The classes below happen to be already loaded when the action comes from the module screens, but not
// when a trigger fires from a context that never went through them: cron, CLI, REST API, bank import...
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/providers/PDPProviderManager.class.php');


/**
 *  Class of triggers for EInvoicing module
 */
class InterfaceEInvoicingTriggers extends DolibarrTriggers
{
	/**
	 * Warnings reported by the trigger (declared by DolibarrTriggers only since Dolibarr 23)
	 * @var string[]
	 */
	public $warnings = array();

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->family = "einvoicing";
		$this->description = "EInvoicing triggers.";
		$this->version = 'dolibarr';
		$this->picto = 'einvoicing@einvoicing';
	}

	/**
	 * EInvoicing trigger run function
	 *
	 * @param string 		$action 	Event action code
	 * @param CommonObject 	$object 	Object
	 * @param User 			$user 		Object user
	 * @param Translate 	$langs 		Object langs
	 * @param Conf 			$conf 		Object conf
	 * @return int              		Return integer <0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('einvoicing')) {
			return 0;
		}

		$error = 0;

		// Not every object sent to the triggers has an id (WebHost API calls, the Context of ExternalAccess...)
		dol_syslog("Trigger '".$this->name."' for action '".$action."' launched by ".__FILE__.". id=".(!empty($object->id) ? $object->id : ''));

		// Note: Option EINVOICING_AUTO_SEND_ON_GENERATION is managed in hook afterPDFCreation(), which is
		// told by the BILL_VALIDATE case below that a validation is what triggers the coming generation.

		// THIRD PARTIES
		if ($action == 'COMPANY_CREATE' || $action == 'COMPANY_MODIFY') {
			/** @var Societe $object */
			$einvoicing = new EInvoicing($this->db);

			$socId = $object->id;

			// Thirdparty routing ID
			$routingId = GETPOST('routing_id', 'alphanohtml');
			if ($routingId !== '') {
				$existing = $einvoicing->fetchDefaultRouting($socId, 'thirdparty');
				if (empty($existing)) {
					$result = $einvoicing->addRouting($socId, $routingId, '', 'thirdparty');
				} else {
					$result = $einvoicing->setDefaultRouting($socId, $routingId, '', '', '', 'thirdparty');
				}
				if ($result < 0) {
					$error++;
					$this->errors[] = $langs->trans('FailedToSaveRoutingID').' '.$einvoicing->error;
				}
			}

			// Default product and default service for import.
			// The combo posts '-1' for the empty entry and '' for a cleared ajax input: both mean "no
			// default any more" and delete the routing. A save that does not carry the field at all (API,
			// mass action, import) or whose field could not show the current value (routing_*_id_shown)
			// must leave it untouched.
			foreach (array('product', 'service') as $routingType) {
				$htmlname = 'routing_' . $routingType . '_id';
				if (!GETPOSTISSET($htmlname)) {
					continue;
				}
				$routingProductId = GETPOST($htmlname, 'aZ09');
				if ($routingProductId === '-1' || $routingProductId === '0') {
					$routingProductId = '';
				}
				$shownProductId = GETPOST($htmlname . '_shown', 'aZ09');
				if ($shownProductId === '-1' || $shownProductId === '0') {
					$shownProductId = '';
				}
				$existing = $einvoicing->fetchDefaultRouting($socId, $routingType);
				$result = 0;
				if ($routingProductId === '') {
					if ($shownProductId !== '' && !empty($existing)) {
						// setDefaultRouting() with an empty value only deletes the existing routing
						$result = $einvoicing->setDefaultRouting($socId, '', '', '', '', $routingType);
						if ($result < 0) {
							$error++;
							$this->errors[] = $langs->trans('FailedToDeleteRoutingID').' '.$einvoicing->error;
						}
					}
				} else {
					if (empty($existing)) {
						$result = $einvoicing->addRouting($socId, $routingProductId, '', $routingType);
					} else {
						$result = $einvoicing->setDefaultRouting($socId, $routingProductId, '', '', '', $routingType);
					}
					if ($result < 0) {
						$error++;
						$this->errors[] = $langs->trans('FailedToSaveRoutingID').' '.$einvoicing->error;
					}
				}
			}

			// Per-supplier override of EINVOICING_MERGE_LINE_CHARGES_INTO_DESCRIPTION (community decision,
			// issue #969). '' means "use the global default" and deletes any existing override;
			// insertOrUpdateExtraField() already turns an empty value into that delete.
			if (GETPOSTISSET('merge_line_charges')) {
				$mergeLineCharges = GETPOST('merge_line_charges', 'aZ09');
				$result = $einvoicing->insertOrUpdateExtraField($socId, 'societe', EInvoicing::EXTRAFIELD_MERGE_LINE_CHARGES, ($mergeLineCharges === '1' || $mergeLineCharges === '0') ? $mergeLineCharges : '');
				if ($result < 0) {
					$error++;
					$this->errors[] = $langs->trans('FailedToSaveMergeLineChargesOption').' '.$einvoicing->error;
				}
			}

			// What the import of its received invoices writes in the buying prices of this vendor. '' leaves
			// the decision to the setup. A save that does not carry the fields (API, mass action, import)
			// leaves the rule untouched.
			if (GETPOSTISSET('einvoicing_buyprice_learn_refs') || GETPOSTISSET('einvoicing_buyprice_update_prices')) {
				require_once dirname(__DIR__, 2) . '/class/utils/BuyPriceRules.class.php';
				$current = BuyPriceRules::vendorRule($this->db, $socId);
				$values = array();
				foreach (array(BuyPriceRules::LEARN, BuyPriceRules::PRICE) as $what) {
					$htmlname = 'einvoicing_' . BuyPriceRules::RULE_NAMES[$what];
					if (!GETPOSTISSET($htmlname)) {
						$values[$what] = $current[$what];
						continue;
					}
					$posted = GETPOST($htmlname, 'aZ09');
					$values[$what] = ($posted === '1' ? 1 : ($posted === '0' ? 0 : null));
				}
				if (BuyPriceRules::setVendorRule($this->db, $socId, $values[BuyPriceRules::LEARN], $values[BuyPriceRules::PRICE], $user) < 0) {
					$error++;
					$this->errors[] = $this->db->lasterror();
				}
			}

			// Identifier this customer gave us as its supplier, sent as BT-29 (issue #1151). An empty value
			// deletes it. A save that does not carry the field (API, mass action, import) leaves it untouched.
			if (GETPOSTISSET('einvoicing_seller_id_by_buyer')) {
				$result = $einvoicing->insertOrUpdateExtraField($socId, 'societe', EInvoicing::EXTRAFIELD_SELLER_ID_BY_BUYER, trim(GETPOST('einvoicing_seller_id_by_buyer', 'alphanohtml')));
				if ($result < 0) {
					$error++;
					$this->errors[] = $langs->trans('FailedToSaveSellerIdByBuyer').' '.$einvoicing->error;
				}
			}

			// Buyer reference of this customer, sent as BT-10 on its invoices that have none (issue #1210).
			// Same rules: an empty value deletes it, a save that does not carry the field leaves it untouched.
			if (GETPOSTISSET('einvoicing_buyer_reference')) {
				$result = $einvoicing->insertOrUpdateExtraField($socId, 'societe', EInvoicing::EXTRAFIELD_BUYER_REFERENCE, trim(GETPOST('einvoicing_buyer_reference', 'alphanohtml')));
				if ($result < 0) {
					$error++;
					$this->errors[] = $langs->trans('FailedToSaveCustomerBuyerReference').' '.$einvoicing->error;
				}
			}

			if ($error) {
				return -4;
			}
		}

		if ($action == 'COMPANY_MODIFY') {
			/** @var Societe $object */
			// If we modify the country of a thirdparty, we can update status of its invoice
			// FR->other: status must be modified from "To generate" into "To ignore"
			// Other->FR: status must be modified from "To ignore" into "To generate"
			// TODO
		}

		// ORDER AND INVOICE LINES: the line of the buyer's purchase order a line bills (BT-132, issue #1192).
		// Entered into the line form of the order or invoice card: a save that does not post the field (API,
		// clone, creation from another object) leaves it untouched. An empty value deletes it.
		if (in_array($action, array('LINEORDER_INSERT', 'LINEORDER_MODIFY', 'LINEBILL_INSERT', 'LINEBILL_MODIFY'), true) && (int) $object->id > 0) {
			$einvoicing = new EInvoicing($this->db);
			$elementType = (strpos($action, 'LINEORDER_') === 0) ? 'commandedet' : 'facturedet';
			$value = null;
			if (GETPOSTISSET('einvoice_buyer_order_line_id')) {
				$value = trim(GETPOST('einvoice_buyer_order_line_id', 'alphanohtml'));
			} elseif ($action == 'LINEBILL_INSERT' && (int) $object->origin_id > 0
				&& in_array(self::originOf($object), array('commande', 'order', 'commandedet', 'orderline'), true)) {
				// An invoice line made from an order line takes its value: the card passes 'commande' and the
				// line id, Facture::create() with lines that keep their origin the line element and its id.
				$value = (string) $einvoicing->getExtraFieldValue((int) $object->origin_id, 'commandedet', EInvoicing::EXTRAFIELD_BUYER_ORDER_LINE_ID);
			}
			if ($value !== null && $einvoicing->insertOrUpdateExtraField((int) $object->id, $elementType, EInvoicing::EXTRAFIELD_BUYER_ORDER_LINE_ID, $value) < 0) {
				$this->errors = array_merge($this->errors, $einvoicing->errors);
				return -1;
			}
		}
		// Facture::createFromOrder() (automatic billing, API) gives its lines no origin: match them on the order
		if ($action == 'BILL_CREATE') {
			'@phan-var-force Facture $object';
			/** @var Facture $object */
			if ((int) $object->origin_id > 0 && (int) $object->type != Facture::TYPE_DEPOSIT && in_array(self::originOf($object), array('commande', 'order'), true)) {
				$einvoicing = new EInvoicing($this->db);
				if ($einvoicing->copyBuyerOrderLineIdsFromOrder((int) $object->id, (int) $object->origin_id) < 0) {
					$this->errors = array_merge($this->errors, $einvoicing->errors);
					return -1;
				}
			}
		}
		if ($action == 'ORDER_DELETE' && (int) $object->id > 0) {
			$einvoicing = new EInvoicing($this->db);
			if ($einvoicing->deleteLineExtraFields('commandedet', (int) $object->id) < 0) {
				$this->errors = array_merge($this->errors, $einvoicing->errors);
				return -1;
			}
		}
		if (($action == 'LINEORDER_DELETE' || $action == 'LINEBILL_DELETE') && (int) $object->id > 0) {
			$einvoicing = new EInvoicing($this->db);
			if ($einvoicing->insertOrUpdateExtraField((int) $object->id, $action == 'LINEORDER_DELETE' ? 'commandedet' : 'facturedet', EInvoicing::EXTRAFIELD_BUYER_ORDER_LINE_ID, '') < 0) {
				$this->errors = array_merge($this->errors, $einvoicing->errors);
				return -1;
			}
		}

		// INVOICES AND PAYMENT
		if ($action == 'BILL_CREATE') {
			/** @var Facture $object */
			'@phan-var-force Facture $object';
			/** @var Facture $object */

			if (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP')) {		// If sync Dolibarr to AP is on
				$einvoicing = new EInvoicing($this->db);

				if (GETPOSTISSET('seteinvoicestatus')) {
					$statustouse = GETPOST('seteinvoicestatus');
				} else {
					$statustouse = $einvoicing->needEInvoiceManagement($object);
				}

				// When invoice is created
				$result = $einvoicing->setEInvoiceStatus($object, $statustouse, '');
				if ($result < 0) {
					$this->errors = array_merge($this->errors, $einvoicing->errors);
					return -1;
				}
			}
		}

		if ($action == 'BILL_VALIDATE') {
			/** @var Facture $object */
			'@phan-var-force Facture $object';
			/** @var Facture $object */

			// Set a flag so the hook afterPDFCreation() can know with isEInvoiceGenerationInProgress() if PDF already generated and
			// can decide to not regenerate the PDF a second time.
			EInvoicing::setInvoiceValidatedInThisRequest($object->id);

			if (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP')) {		// If sync Dolibarr to AP is on
				$einvoicing = new EInvoicing($this->db);

				// Ask the boolean question: needEInvoiceManagement() answers with a status code, and the codes
				// meaning "out of the e-invoicing scope" are truthy, so testing its answer for truth alone let an
				// ignored invoice (a B2C one when EINVOICING_SKIP_B2C is on, typically) walk into the checks below
				// and be reported as misconfigured.

				if ($einvoicing->mustManageEInvoice($object)) {
					// Get current status of e-invoice
					$statusinfo = $einvoicing->fetchLastknownInvoiceStatus($object->id, (string) $object->ref);

					// If $statusinfo is $einvoicing::STATUS_IGNORE or STATUS_IGNORE_2, we do nothing.

					// If einvoice was set to $einvoicing::STATUS_NOT_GENERATED or $einvoicing::STATUS_UNKNOWN, we set it to STATUS_IGNORE (if not qualified for einvoice) or STATUS_NOT_GENERATED (if qualified for einvoice)
					if ($statusinfo['code'] == $einvoicing::STATUS_NOT_GENERATED || $statusinfo['code'] == $einvoicing::STATUS_UNKNOWN) {
						if (getDolGlobalString('EINVOICING_EINVOICE_IN_REAL_TIME')) {
							$messagecss = '';
							$message = '';

							// Check configuration
							$checkresult = $einvoicing->checkRequiredinformations($object);
							if ($checkresult['res'] < 0) {		// Error case
								$message = $langs->trans("InvoiceNotgeneratedDueToConfigurationIssues") . ': <br>' . $checkresult['message'];
								dol_syslog(__METHOD__ . " " . $message);

								if (getDolGlobalString('EINVOICING_EINVOICE_CANCEL_IF_EINVOICE_FAILS')) {
									$error++;
									$messagecss = 'errors';
									$this->errors[] = $checkresult['message'];
									return -1;		// This should generate a rollback. Note: if invoice was paid on an online payment, payment on provider may have been recorded, only an email has been set to admin to explain action after payment were canceled.
								} else {
									$messagecss = 'warnings';
									if ((float) DOL_VERSION >= 23) {
										$this->warnings[] = $message;
									}
								}
							} elseif ($checkresult['res'] == 0) {	// Warning case
								$message = $langs->trans("InvoiceGeneratedWithWarnings") . ': <br>' . $checkresult['message'];
								if ((float) DOL_VERSION >= 23) {
									$this->warnings[] = $message;
								}

								dol_syslog(__METHOD__ . " " . $message);
								$messagecss = 'warnings';
								//setEventMessages($message, array(), $messagecss);
							}
						}

						// Test if invoice need to be managed by EInvoice and set the new status to use
						if ($statusinfo['code'] == $einvoicing::STATUS_UNKNOWN) {
							$statustouse = $einvoicing::STATUS_IGNORE;	// default status to use if none of following rules match
							$needEinvoice = $einvoicing->needEInvoiceManagement($object);
							if ($needEinvoice) {
								$statustouse = $needEinvoice;
							}

							$newobject = dol_clone($object, 2);
							$newobject->ref = (string) $object->newref;

							$result = $einvoicing->setEInvoiceStatus($newobject, $statustouse, '');
							if ($result < 0) {
								$this->errors = array_merge($this->errors, $einvoicing->errors);
								return -1;
							}
						}
					}
				}
			}
		}

		if ($action == 'BILL_UNVALIDATE') {
			/** @var Facture $object */
			'@phan-var-force Facture $object';
			/** @var Facture $object */
			$einvoicing = new EInvoicing($this->db);

			// Lock on the REAL PA state (persistent flow_id), not the Dolibarr syncstatus which is reset to
			// GENERATED by a regenerate and would otherwise unlock a transmitted invoice. Honors the
			// EINVOICING_ALLOW_RESEND_TRANSMITTED opt-out.
			if ($einvoicing->isTransmittedLockActive($object->id, (string) $object->ref)) {
				$this->errors[] = $langs->trans('EinvoicingCantUnvalidateATransmittedInvoice');
				return -3;
			}
		}

		if ($action == 'BILL_DELETE') {
			/** @var Facture $object */
			'@phan-var-force Facture $object';
			/** @var Facture $object */
			$einvoicing = new EInvoicing($this->db);

			// Lock on the REAL PA state (persistent flow_id), see BILL_UNVALIDATE above.
			if ($einvoicing->isTransmittedLockActive($object->id, (string) $object->ref)) {
				$this->errors[] = $langs->trans('EinvoicingCantDeleteATransmittedInvoice');
				return -1;
			}
			// The core deletes the lines without their trigger: their buyer's order line (BT-132) goes here
			if ($einvoicing->deleteLineExtraFields('facturedet', (int) $object->id) < 0) {
				$this->errors = array_merge($this->errors, $einvoicing->errors);
				return -1;
			}
		}

		if ($action == 'BILL_MODIFY') {
			/** @var Facture $object */
			'@phan-var-force Facture $object';
			/** @var Facture $object */
			$einvoicing = new EInvoicing($this->db);

			// Lock on the REAL PA state (persistent flow_id), see BILL_UNVALIDATE above.
			if ($einvoicing->isTransmittedLockActive($object->id, (string) $object->ref)) {
				// Fields that are locked after transmission.
				$lockedFields = array(
					'ref',
					'date',
					'date_lim_reglement',
					'multicurrency_code',
					'total_ht',
					'total_tva',
					'total_ttc',
					'fk_soc',
					'cond_reglement_id',
					'mode_reglement_id'
				);

				// Check if the invoice is transmitted to EInvoicing.
				$currentStatusDetails = $einvoicing->fetchLastknownInvoiceStatus($object->id, (string) $object->ref);

				if ($currentStatusDetails['transmitted'] == 1) {	// If invoice already transmitted
					// If invoice is transmitted, check if any locked field is modified.;
					foreach ($lockedFields as $field) {
						if ($object->$field != $object->oldcopy->$field) {
							$this->errors[] = $langs->trans('EinvoicingCantModifyATransmittedInvoice');
							return -2;
						}
					}
					return 1; // Return >0 if OK.
				}
			}
		}

		// fr:212 (Encaissee) is reported per cash-in, not once when the invoice gets fully paid: the reform
		// expects the date and the amount of EVERY payment, partial ones included, so a 2-instalment invoice
		// owes 2 statuses. Hooking the payment creation (and not BILL_PAYED) also covers the invoices that
		// stay partially paid forever, the refunds (negative lines, XP Z12-012 rule P1.15), and skips the
		// write-offs (abandon / bad debt) where nothing moves.
		if ($action == 'PAYMENT_CUSTOMER_CREATE') {
			/** @var Paiement $object */
			'@phan-var-force Paiement $object';
			/** @var Paiement $object */

			if (!einvoicingIsSendDisabled()) {		// If sync Dolibarr to AP is on
				require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';

				foreach ($object->amounts as $facid => $amount) {
					$amount = (float) $amount;
					if (empty($amount)) {		// A payment line with no amount moves nothing
						continue;
					}

					$invoice = new Facture($this->db);
					if ($invoice->fetch((int) $facid) <= 0) {
						dol_syslog(__METHOD__ . ' Cannot load invoice id=' . $facid . ' of payment id=' . $object->id, LOG_ERR, 0, '_einvoicing');
						continue;
					}

					// Rule P1.17: a cash-out carries the reason of the cancellation (MDT-126). The comment
					// of the payment is what the operator typed about this very refund.
					$reason = '';
					if ($amount < 0) {
						$reason = trim((string) ($object->note_private ?: $object->note_public));
					}

					$this->sendCashedInStatus($invoice, $amount, $langs, $reason);
				}
			}
		}

		// SUPPLIER INVOICES AND PAYMENTS
		if ($action == 'BILL_SUPPLIER_VALIDATE') {
			/** @var FactureFournisseur $object */
			'@phan-var-force FactureFournisseur $object';
			/** @var FactureFournisseur $object */
			// An invoice the import could not make total what its document announces never becomes
			// payable by being validated: the totals are confronted again here, so an invoice corrected
			// to the figures the vendor bills validates normally and drops the mark (issue #861).
			$announced = SupplierInvoiceHelper::totalsMismatch((int) $object->id);
			if ($announced !== null) {
				// A prepaid amount can be set because of a document referencing the invoice it was paid on (BG-3).
				$isEinvoicePrepaidSameAsInvoiceDepositsOrDiscounts = SupplierInvoiceHelper::totalsAgreeWithDocument($object, $announced['tva'], $announced['ttc'], $announced['prepaid'] ?? null);
				if ($isEinvoicePrepaidSameAsInvoiceDepositsOrDiscounts) {
					// Total prepaid announced is same than the sum of deposits or discounts on the referenced doc.
					// In this case, we can clear the tag EXTRAFIELD_TOTALS_MISMATCH.
					SupplierInvoiceHelper::clearTotalsMismatch((int) $object->id);
				} elseif (isset($announced['prepaid'])
					&& SupplierInvoiceHelper::totalsAgreeWithDocument($object, $announced['tva'], $announced['ttc'])) {
					// Totals is correct but deduction missing: saying the invoice does not total the document
					// would send the operator looking at figures that do match. Name what is missing.
					$this->errors[] = $langs->trans(
						'EInvoicePrepaidMismatchBlocksValidation',
						price2num($announced['prepaid'], 'MT'),
						price2num(SupplierInvoiceHelper::linkedDepositAmount((int) $object->id), 'MT')
					);
					return -1;
				} elseif (isset($announced['lines'], $announced['linetotal'])) {
					// The document contradicts itself (BR-CO-10): pointing at two totals that may well be
					// equal, as they are on the reported document, told the operator nothing (issue #1198).
					$this->errors[] = $langs->trans(
						'EInvoiceLineTotalMismatchBlocksValidation',
						price2num($announced['lines'], 'MT'),
						price2num($announced['linetotal'], 'MT'),
						price2num($announced['tva'], 'MT')
					);
					return -1;
				} else {
					$this->errors[] = $langs->trans(
						'EInvoiceTotalsMismatchBlocksValidation',
						price2num($announced['ttc'], 'MT'),
						price2num($announced['tva'], 'MT'),
						price2num(abs((float) $object->total_ttc), 'MT'),
						price2num(abs((float) $object->total_tva), 'MT')
					);
					return -1;
				}
			}

			$duplicate = false;
			if (getDolGlobalInt('EINVOICING_SUPPLIER_INVOICE_CHECK_CONSISTENCY_ON_VALIDATION') && SupplierInvoiceHelper::isEInvoice($object->id, false, $duplicate)) {
				if ($duplicate) {
					// Comparing against one of two conflicting e-invoicing documents would be meaningless
					$this->errors[] = $langs->trans('EinvoicingDuplicateDocumentForSupplierInvoice', $object->id);
					return -1;
				}
				// Ensure e-invoice and dol-invoice contains consistent data
				$resComparison = SupplierInvoiceHelper::checkDolInvoiceAndEInvoiceConsistency($object);
				if (!$resComparison['identical']) {
					$this->errors[] = $langs->trans('EInvoiceAndDolInvoiceComparisonFailed');
					foreach ($resComparison['errors'] as $errorMsg) {
						$this->errors[] = '- ' . $errorMsg;
					}
					return -1;
				}
			}

			// A validated replacement invoice supersedes the one it replaces, which must not stay open
			// for payment. The core does exactly that on the customer side and nothing on the supplier
			// side, so a replaced supplier invoice used to keep every action of an ordinary one
			// (issue #549). Never escalated to $this->errors: a failure here must not undo a validation
			// the operator asked for, and the log carries the reason.
			if (SupplierInvoiceHelper::closeReplacedSupplierInvoice($object, $user) > 0) {
				setEventMessage($langs->trans("ModuleEInvoicingName") . ' : ' . $langs->trans('EInvoiceReplacedSupplierInvoiceClosed', $object->ref), 'mesgs');
			}

			// fr:205 (Approved) is the answer the buyer owes its vendor on a received invoice, and
			// validating that invoice in Dolibarr is the act of accepting it: it leaves the draft state to
			// enter the accounts and become payable. So the status is sent here rather than waiting for
			// someone to remember the button on the card, which is how it was reported until now - and a
			// vendor left without an answer has no way to tell an accepted invoice from a forgotten one.
			$einvoicing = new EInvoicing($this->db);
			if (SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $object->id, $object->element)) {
				$PDPManager = new PDPProviderManager($this->db);
				$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));

				$result = $provider->sendStatusMessage($object, EInvoicing::STATUS_APPROVED);

				if ($result['res'] > 0) {
					setEventMessage($langs->trans("ModuleEInvoicingName") . ' : ' . $langs->trans('EInvStatus205Approved'), 'mesgs');
				} else {
					// Never escalated to $this->errors / a negative return: that would roll back the
					// validation the operator asked for, and the status can still be sent by hand from the
					// card afterwards. dol_syslog is the only channel that reliably surfaces this outside
					// an interactive session (cron, API, mass validation, ...).
					dol_syslog(__METHOD__ . ' Failed to send approved status (205) to platform for supplier invoice id=' . $object->id . ' : ' . $result['message'], LOG_ERR);
					setEventMessage($langs->trans("ModuleEInvoicingName") . ' : ' . $result['message'], 'errors');
				}
			}
		}

		// fr:211 (Paiement transmis) is what we, as the buyer, tell the vendor once we have paid one of
		// its invoices. Nothing in the reform makes it mandatory and it costs a platform flow, so it is
		// sent only when EINVOICING_SEND_PAYMENT_SENT_STATUS is on, and only once per invoice: a payment
		// deleted then recorded anew makes Dolibarr classify the invoice paid a second time.
		if ($action == 'BILL_SUPPLIER_PAYED') {
			/** @var FactureFournisseur $object */
			'@phan-var-force FactureFournisseur $object';
			/** @var FactureFournisseur $object */

			if (getDolGlobalInt('EINVOICING_SEND_PAYMENT_SENT_STATUS') && !einvoicingIsSendDisabled()) {
				$paidAmount = (float) $object->getSommePaiement();

				// Nothing to tell on a write-off (nothing was paid), nor on an invoice that never came
				// from the platform: the vendor would not know the status we are answering to.
				if ($paidAmount > 0 && SupplierInvoiceHelper::isEInvoice($object->id)) {
					$einvoicing = new EInvoicing($this->db);

					if (!$einvoicing->hasSentStatusMessage($object->id, $object->element, EInvoicing::STATUS_PAYMENT_SENT)) {
						$PDPManager = new PDPProviderManager($this->db);
						$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));

						// No date: the CDAR takes the day of the payment, not the moment this trigger runs
						$result = $provider->sendStatusMessage($object, EInvoicing::STATUS_PAYMENT_SENT, '', array('amount' => $paidAmount));

						if ($result['res'] > 0) {
							setEventMessage($langs->trans("ModuleEInvoicingName").' : '.$langs->trans('EInvStatus211PaymentTransmitted'), 'mesgs');
						} else {
							// Never escalated to $this->errors / a negative return: that would roll back the
							// payment Dolibarr just recorded, and a platform notification failure must not
							// undo a real payment. dol_syslog is the only channel that reliably surfaces
							// this outside an interactive session (cron, API, bank import, ...).
							dol_syslog(__METHOD__ . ' Failed to send payment transmitted status (211) to platform for supplier invoice id=' . $object->id . ' : ' . $result['message'], LOG_ERR);
							setEventMessage($langs->trans("ModuleEInvoicingName").' : '.$result['message'], 'errors');
						}
					}
				}
			}
		}

		if ($action == 'BILL_SUPPLIER_DELETE') {
			/** @var FactureFournisseur $object */
			'@phan-var-force FactureFournisseur $object';
			/** @var FactureFournisseur $object */
			$duplicate = false;
			if (SupplierInvoiceHelper::isEInvoice($object->id, true, $duplicate)) {
				if ($duplicate) {
					$this->errors[] = $langs->trans('EinvoicingDuplicateDocumentForSupplierInvoice', $object->id);
					return -1;
				}

				// A draft holds no accounting entry and says nothing to the platform, so removing it
				// repudiates nothing, and it is the only way out of an import booked on the wrong vendor.
				// Re-read through the core class: the object handed to a trigger is not always fresh, and
				// ->status is the property to read (->statut is a @deprecated alias since 19). An invoice
				// that cannot be re-read keeps status -1, which is no draft, so the deletion is refused.
				$status = -1;
				$invoicetodelete = new FactureFournisseur($this->db);
				if ($invoicetodelete->fetch((int) $object->id) > 0) {
					$status = (int) $invoicetodelete->status;
				} else {
					dol_syslog(__METHOD__ . ' Cannot re-read the supplier invoice id=' . ((int) $object->id) . ' being deleted: its deletion is refused', LOG_ERR);
				}

				if ($status !== FactureFournisseur::STATUS_DRAFT) {
					// A new key rather than the wording that was here: the old one asked to approve or refuse
					// the invoice, which never unlocked the deletion, and its translations still say so.
					$this->errors[] = $langs->trans('EinvoicingCantDeleteAValidatedSupplierInvoice');
					return -1;
				}

				// The received flow goes back to the reception journal, waiting for validation, with its
				// documents: the vendor or the products can be corrected and the invoice imported again.
				if (getDolGlobalString('EINVOICING_PDP')) {
					$providerManager = new PDPProviderManager($this->db);
					$provider = $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
					if (is_object($provider) && $provider->supportsReceptionJournal()) {
						dol_include_once('einvoicing/class/document.class.php');
						$providershort = (string) preg_replace('/ViaPartner$/', '', (string) $provider->providerName);
						if (Document::returnImportedFlowsOfDeletedDraft($this->db, $invoicetodelete, $providershort) < 0) {
							$this->errors[] = $langs->trans('EinvoicingFailedToDetachTheFlowOfADeletedSupplierInvoice', $object->id);
							return -1;
						}
					}
				}

				if ($this->detachEInvoicingRecordsOfSupplierInvoice((int) $object->id) < 0) {
					$this->errors[] = $langs->trans('EinvoicingFailedToDetachTheFlowOfADeletedSupplierInvoice', $object->id);
					return -1;
				}
			}
		}

		// EINVOICING DOCUMENTS
		if ($action == 'DOCUMENT_DELETE' || $action == 'EINVOICING_DOCUMENT_DELETE') {	// core 25 builds it from the prefix
			/**
			 * @var Document $object
			 */
			'@phan-var-force Document $object';
			/** @var Document $object */
			$duplicate = false;

			// A flow does not always carry a supplier invoice id: a lifecycle message never resolves one,
			// a failed import never booked one, and the column is nullable. Passing null on raises a
			// TypeError on the int parameter of isEInvoice() and ends a mass deletion on a PHP fatal.
			// Such a flow is linked to nothing, so the deletion is allowed, as for the detached (0) case.
			$linkedsupplierinvoiceid = (int) $object->fk_element_id;

			if ($object->fk_element_type == 'invoice_supplier' && $linkedsupplierinvoiceid > 0 && SupplierInvoiceHelper::isEInvoice($linkedsupplierinvoiceid, true, $duplicate)) {
				$lastid = 0;

				// Test if einvoice is the last one(in this case, we may accept to delete the document, record will be loaded at next sync
				// If not, we refuse to delete the document.
				// Restricted to the entities the deletion is made from: on a multicompany setup the highest
				// rowid of the whole table usually belongs to another entity, and the flow being deleted
				// would then be refused (or accepted) on the strength of a record its owner cannot even see.
				$sqlgetlast = "SELECT rowid FROM ".MAIN_DB_PREFIX."einvoicing_document";
				$sqlgetlast .= " WHERE entity IN (".getEntity($object->element).")";
				$sqlgetlast .= " ORDER BY rowid DESC LIMIT 1";
				$resql = $this->db->query($sqlgetlast);
				if ($resql) {
					$obj = $this->db->fetch_object($resql);
					if ($obj) {
						$lastid = $obj->rowid;
					}
				}

				if ($object->id != $lastid) {	// If not the last one,
					$this->errors[] = $duplicate
						? $langs->trans('EinvoicingDuplicateDocumentForSupplierInvoice', $object->fk_element_id)
						: $langs->trans('EinvoicingCantDeleteADocumentLinkedToAnExistingSupplierInvoice', $object->id, $object->fk_element_id);
					return -1;
				}
			}
		}

		return 0;
	}

	/**
	 * Report a cash-in or a cash-out (status 212 "Encaissee") of a customer invoice to the Approved Platform.
	 *
	 * Errors are never escalated to $this->errors / a negative return: that would roll back the payment
	 * Dolibarr just recorded (Paiement::create() aborts on a trigger failure). dol_syslog is the only
	 * channel that surfaces the problem outside an interactive session (cron, API, bank import, ...).
	 *
	 * @param  Facture   $invoice Invoice, or credit note, the money moved on
	 * @param  float     $amount  Amount (TTC) of this payment, reported as the MEN blocks of the CDAR: positive for a cash-in, negative for a refund
	 * @param  Translate $langs   Translate object
	 * @param  string    $reason  Reason of the cancellation (MDT-126), on a refund only
	 * @return void
	 */
	private function sendCashedInStatus($invoice, $amount, Translate $langs, $reason = '')
	{
		$einvoicing = new EInvoicing($this->db);
		$result = $einvoicing->reportCashIn($invoice, $amount, $reason);

		if ($result['res'] > 0) {
			$done = $amount < 0 ? 'EInvStatus212PaymentRefunded' : 'EInvStatus212PaymentReceived';
			setEventMessage($langs->trans("ModuleEInvoicingName").' : '.$langs->trans($done), 'mesgs');
		} elseif ($result['res'] == -2) {
			// A deposit the platform refused is not a deposit: correct, re-send, then report the cash-in by hand.
			dol_syslog(__METHOD__ . ' Cash-in not reported for invoice id=' . $invoice->id . ': the platform refused its deposit (status ' . EInvoicing::STATUS_ERROR . '), there is nothing to report the payment on', LOG_WARNING, 0, '_einvoicing');
			setEventMessage($langs->trans("ModuleEInvoicingName") . ' : ' . $langs->trans('EInvoiceCashInNotReportedDepositRefused', $invoice->ref), 'warnings');
		} elseif ($result['res'] < 0) {
			dol_syslog(__METHOD__ . ' Failed to send paid status (212) to platform for invoice id=' . $invoice->id . ' : ' . $result['message'], LOG_ERR);
			setEventMessage($langs->trans("ModuleEInvoicingName").' : '.$result['message'], 'errors');
		}
	}

	/**
	 * Element an object or a line was made from: origin_type from Dolibarr 20, origin before.
	 *
	 * @param	CommonObject|CommonObjectLine	$object		Object of the trigger
	 * @return	string								Element, '' if none
	 */
	private static function originOf($object)
	{
		if (!empty($object->origin_type)) {
			return (string) $object->origin_type;
		}

		return (string) $object->origin;	// @phan-suppress-current-line PhanDeprecatedProperty
	}

	/**
	 * Detach the e-invoicing records of a supplier invoice that is about to be deleted.
	 *
	 * The incoming flow belongs to the platform and keeps its lifecycle, so it is only unlinked
	 * (fk_element_id emptied). The extlinks row describes the local element and is removed with it.
	 * Runs inside the transaction opened by FactureFournisseur::delete(), which rolls back on failure.
	 *
	 * @param	int		$supplierInvoiceId	Id of the supplier invoice being deleted
	 * @return	int							Return integer <0 if KO, >0 if OK
	 */
	private function detachEInvoicingRecordsOfSupplierInvoice($supplierInvoiceId)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " SET fk_element_id = 0";
		$sql .= " WHERE fk_element_type = 'invoice_supplier'";
		$sql .= " AND fk_element_id = ".((int) $supplierInvoiceId);
		if (!$this->db->query($sql)) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return -1;
		}

		$sql = "DELETE FROM ".MAIN_DB_PREFIX."einvoicing_extlinks";
		$sql .= " WHERE element_type = 'invoice_supplier'";
		$sql .= " AND element_id = ".((int) $supplierInvoiceId);
		if (!$this->db->query($sql)) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return -1;
		}

		return 1;
	}
}
