<?php
/* Copyright (C) 2025		Mohamed Daoud			<mdaoud@dolicloud.com>
 * Copyright (C) 2025		Laurent Destailleur		<eldy@users.sourceforge.net>
 * Copyright (C) 2026		Charlene Benke			<charlene@patas-monkey.com>
 * Copyright (C) 2026       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2026		Jose Martinez				<jose.martinez@pichinov.com>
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
 * \file    einvoicing/class/actions_einvoicing.class.php
 * \ingroup einvoicing
 * \brief   Hook of module
 */

if ((float) DOL_VERSION < 19) {
	// Relative to this file rather than through dol_buildpath(), for the reason given in
	// einvoicing.class.php: a resolution that fails is silent, and the class would just be missing.
	require_once __DIR__ . '/../compat/commonhookactions.class.php';
} else {
	require_once DOL_DOCUMENT_ROOT . '/core/class/commonhookactions.class.php';
}
require_once __DIR__ . "/einvoicing.class.php";
dol_include_once('/einvoicing/class/providers/PDPProviderManager.class.php');


/**
 * Class for hooks of module
 */
class ActionsEInvoicing extends CommonHookActions  // @phan-suppress-current-line PhanRedefinedExtendedClass
{
	/**
	 * @var string[] Errors the hook reports back to whoever executed it.
	 *
	 * Declared here rather than relied upon from the parent: CommonHookActions only declares ->errors
	 * from Dolibarr 21 and ->warnings from 23, and the compat class this module ships for the versions
	 * before 19 declares neither. Writing to an undeclared property is a deprecation on PHP 8.2, and
	 * reading one back into array_merge() is a fatal TypeError - which is what a failed generation did
	 * on 17 to 20.
	 */
	public $errors = array();

	/**
	 * @var string[] Warnings the hook reports back, on the versions whose core carries them
	 */
	public $warnings = array();

	/**
	 * Hook called after a PDF is created
	 *
	 * @param 	array   		$parameters 	Hook parameters
	 * @param 	CommonObject 	$object 		The object related to the PDF (invoice, order, etc.)
	 * @param 	string  		$action     	Current action
	 * @param 	HookManager 	$hookmanager 	Hook manager instance
	 * @return 	int    			0 or 1
	 */
	public function afterPDFCreation($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs;

		dol_syslog(__METHOD__ . " Hook afterPDFCreation called for object " . get_class($object));

		$outputlangs = $langs;

		// Invoice pdf path
		$pdfPath = $parameters['file'];

		$invoiceObject = $parameters['object'];

		// Check if it's an invoice
		if ($invoiceObject instanceof Facture) {
			/** @var Facture $invoiceObject */

			// This PDF is the one the module is rebuilding to embed the e-invoice into: the caller is
			// producing the document, this hook must not produce it a second time and must not clean up
			// the temporary XML the caller still needs (issue #658). Nothing in $parameters says who
			// called generateDocument(), hence the request-scoped marker.
			if (EInvoicing::isEInvoiceGenerationInProgress($invoiceObject->id)) {
				dol_syslog(__METHOD__ . " the module is rebuilding the PDF of invoice id=" . $invoiceObject->id . " itself, nothing to do here");
				return 0;
			}

			if (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP')) {		// If sync Dolibarr to AP is on
				$einvoicing = new EInvoicing($db);

				// Ask the boolean question: needEInvoiceManagement() answers with a status code, and the codes
				// meaning "out of the e-invoicing scope" are truthy, so testing its answer for truth alone let an
				// ignored invoice (a B2C one when EINVOICING_SKIP_B2C is on, typically) walk into the checks below
				// and be reported as misconfigured.
				if ($einvoicing->mustManageEInvoice($invoiceObject)) {
					// Get current status of e-invoice
					$currentStatusDetails = $einvoicing->fetchLastknownInvoiceStatus($invoiceObject->id, $invoiceObject->ref);

					if (!isset($currentStatusDetails['code']) || !EInvoicing::isIgnoredStatus($currentStatusDetails['code'])) {
						if ($invoiceObject->status != $invoiceObject::STATUS_DRAFT	// Never generate/transmit an e-invoice for a DRAFT (note: at validation the invoice has already status VALIDATED when Dolibarr regenerates the final PDF, so the legitimate flow is preserved).
							&& getDolGlobalString('EINVOICING_EINVOICE_IN_REAL_TIME')) {
							$messagecss = '';
							$message = '';

							// An error returned by this hook makes generateDocument() fail, and the caller drops what it
							// was doing: Paiement::create() refuses the payment, so does the reject of a direct debit, and
							// BonPrelevement::set_infocredit() leaves the lines of the order waiting, without the button to
							// record a reject. What EINVOICING_EINVOICE_CANCEL_IF_EINVOICE_FAILS cancels is the validation:
							// only the rebuild that follows a validation in this request may fail. Any other rebuild (a
							// payment, a direct debit order credited, a reject, the Generate button, a mass action, a job)
							// reports the failure as a warning and keeps the document.
							$rebuildAfterValidation = EInvoicing::isInvoiceValidatedInThisRequest($invoiceObject->id);
							$cancelIfFails = getDolGlobalString('EINVOICING_EINVOICE_CANCEL_IF_EINVOICE_FAILS') && $rebuildAfterValidation;

							// Check configuration
							$result = $einvoicing->checkRequiredinformations($invoiceObject);
							if ($result['res'] < 0) {			// Technical error case
								$message = $langs->trans("InvoiceNotgeneratedDueToConfigurationIssues") . ': <br>' . $result['message'];
								dol_syslog(__METHOD__ . " " . $message);

								if ($cancelIfFails) {
									// Add more conditions like thirdparty nature to avoid blocking invoice creation for non FR companies
									// or for thirdparties that are not subject to E-invoicing obligation
									$messagecss = 'errors';
									setEventMessages($message, array(), $messagecss);
									$this->errors[] = $message;
									return -1;
								} else {
									$messagecss = 'warnings';
									setEventMessages($message, array(), $messagecss);
									$this->warnings[] = $message;
									return 0;
								}
							} elseif ($result['res'] == 0) {	// Warning case
								$message = $langs->trans("InvoiceGeneratedWithWarnings") . ': <br>' . $result['message'];
								$this->warnings[] = $message;

								dol_syslog(__METHOD__ . " " . $message);
								$messagecss = 'warnings';
								//setEventMessages($message, array(), $messagecss);
							}

							require_once __DIR__ . '/protocols/ProtocolManager.class.php';

							// Recipient directory reachability (opt-in): a recipient that is not routable does not make
							// the e-invoice document invalid, only undeliverable, so keep generating it and only warn.
							// The actual transmission is what gets blocked, by the send_to_pdp gate below.
							$routecheck = $einvoicing->checkRecipientRoutableForSend($invoiceObject);
							if (!$routecheck['ok']) {
								// "not routable" is only said when the directory proved it: an unconfirmed answer gets
								// its own wording, or the message would claim more than the directory reported.
								$warnkey = ($routecheck['status'] === 'undetermined') ? "EInvoiceGeneratedButRecipientReachabilityUnconfirmed" : "EInvoiceGeneratedButRecipientNotRoutable";
								$warnmsg = $langs->trans($warnkey) . ': <br>' . $routecheck['message'];
								dol_syslog(__METHOD__ . " " . strip_tags($warnmsg), LOG_WARNING);
								setEventMessages($warnmsg, array(), 'warnings');
								$this->warnings[] = $warnmsg;
							}


							// Generate the einvoice
							$usedProtocols = getDolGlobalString('EINVOICING_PROTOCOL');
							$ProtocolManager = new ProtocolManager($db);
							$protocol = $ProtocolManager->getProtocol($usedProtocols);

							// No protocol set or enabled (EINVOICING_PROTOCOL): getProtocol() returns null, and calling it
							// was a fatal error on every PDF generation of an invoice. Same answer as a configuration issue
							// above: blocking only when EINVOICING_EINVOICE_CANCEL_IF_EINVOICE_FAILS is on, else the PDF is kept.
							if (!is_object($protocol)) {
								$message = $langs->trans("InvoiceNotgeneratedDueToConfigurationIssues") . ': <br>' . $langs->trans("CheckPdpConfiguration");
								dol_syslog(__METHOD__ . " No e-invoicing protocol for EINVOICING_PROTOCOL='" . $usedProtocols . "'", LOG_WARNING);

								if ($cancelIfFails) {
									setEventMessages($message, array(), 'errors');
									$this->errors[] = $message;
									return -1;
								}
								setEventMessages($message, array(), 'warnings');
								$this->warnings[] = $message;
								return 0;
							}

							$result = $protocol->generateInvoice($invoiceObject, $outputlangs, $pdfPath);		// Generate E-invoice (embed into the real generated file)

							// $result is the path of the file, or -1
							// $message is defined if there was a warning in the check.

							if ($result && (!is_numeric($result) || $result > 0)) {		// generation ok
								if (!defined('NOLOGIN')) {	// If in backoffice context
									// No error
									setEventMessages($langs->trans("EInvoiceGenerated"), array(), 'mesgs');

									if ($message !== '') {
										setEventMessages($message, array(), $messagecss);
									}

									// Forward non-blocking size warning from the protocol if any
									if (!empty($protocol->warnings)) {
										setEventMessages($langs->trans("InvoiceGeneratedWithWarnings"), $protocol->warnings, 'warnings');
									}
								}

								// If the precheck is set to auto, we call the precheck function.
								$precheckresult = 0; // 0 = skipped , 1 = success, -1 = failed
								if (getDolGlobalString('EINVOICING_PDP') && getDolGlobalString('EINVOICING_AP_PRECHECK') === 'auto' && !einvoicingIsSendDisabled()) {
									$PDPManager = new PDPProviderManager($db);
									$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
									$precheckAvailable = $provider->hasValidator();
									// generateInvoice() returns -1 or the path of the file it wrote: past the test above, $result is
									// that path. The status read before generating said 'file' = 0 at validation (the definitive
									// ref had no file yet), so the precheck was skipped on the only generation that auto-sends.
									if ($precheckAvailable) {
										$einvoiceFilePath = $result;
										$result = $provider->validateEInvoiceFile($invoiceObject->id, $einvoiceFilePath);
										if ($result['res'] > 0) {
											$precheckresult = 1;
											setEventMessages($langs->trans("InvoicePrecheckSuccessful"), array(), 'mesgs');
										} else {
											$precheckresult = -1;
											setEventMessages($langs->trans("InvoicePrecheckFailed"), array(), 'errors');
										}
									}
								}

								// Optionally transmit to the Access Point right after generation (opt-in + idempotent) and if not yet generated.
								// Without this, validation only generates the Factur-X; the invoice is never sent to the
								// PA (transmission was a manual "send_to_pdp" click only).
								// Restricted to the generation following a validation: the other PDF rebuilds (payment,
								// Generate button, mass/cron) must not deposit the invoice at the PA. The flow_id lock is
								// the reliable guard, as generateInvoice() just reset the syncstatus to GENERATED above.
								if (getDolGlobalString('EINVOICING_AUTO_SEND_ON_GENERATION') && !einvoicingIsSendDisabled() && EInvoicing::isInvoiceValidatedInThisRequest($invoiceObject->id)
									&& empty($currentStatusDetails['transmitted'])
									&& !$einvoicing->isTransmittedLockActive($invoiceObject->id, $invoiceObject->ref) && $precheckresult >= 0) {
									dol_syslog("actions_einvoicing: Invoice seems not yet transmitted and EINVOICING_AUTO_SEND_ON_GENERATION is on, so we try to send it");

									require_once __DIR__ . '/providers/PDPProviderManager.class.php';
									$PDPManager = new PDPProviderManager($db);
									$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
									if (is_object($provider)) {
										$sendres = $provider->sendInvoice($invoiceObject);
										if ($sendres) {
											setEventMessages($langs->trans("InvoiceSuccessfullySentToPDP") . ' - ' . $langs->trans("FlowId") . ': ' . $sendres, null, 'mesgs');
										} else {
											// Don't block validation if auto-send fails: the e-invoice is generated and can still be sent manually.
											$senderrors = $provider->errors ?: array($provider->error);
											$this->warnings = array_merge($this->warnings, (array) $senderrors);
											dol_syslog(__METHOD__ . " auto-send to PA failed: " . implode('; ', (array) $senderrors), LOG_WARNING, 0, "_einvoicing");
										}
									}
								}
							} else {			// generation failed
								// What the hook hands back reaches the user only sometimes: up to Dolibarr 22
								// pdf_sponge copies ->error/->errors and then answers "no error", so the core
								// reports a success; and $object->warnings is displayed by the "Generate document"
								// button alone, from 24, never on the validation path. So say it here, except
								// where the core prints it on its own already: ->errors, from 23 up.
								if ((float) DOL_VERSION < 23 || !$cancelIfFails) {
									$failcss = $cancelIfFails ? 'errors' : 'warnings';
									setEventMessages($langs->trans("EInvoiceNotGenerated"), $protocol->errors, $failcss);
								}

								if ($cancelIfFails) {
									// If einvoice fails here, it must be always an error
									$this->errors = array_merge($this->errors, $protocol->errors);
									return -1;
								} else {
									if (!defined('NOLOGIN')) {	// If in backoffice context
										if ($message !== '') {
											setEventMessages($message, array(), $messagecss);
										}
									}

									// Whether the user is told at all is decided by the core: up to 22 pdf_sponge answers
									// "no error" whatever the hook returned, and $object->warnings is displayed in one
									// place only, core/actions_builddoc.inc.php, which has it from 24. So up to 23 the
									// failure is raised as an error - the only channel that reaches the screen there -
									// with the warnings collected above merged in, so that none of them is dropped.
									// Only after a validation though: HookManager answers -1 as soon as ->errors is not empty,
									// which fails a payment exactly like a blocking error; there the message set above suffices.
									if ((float) DOL_VERSION < 24 && $rebuildAfterValidation) {
										$this->errors = array_merge($this->errors, $this->warnings, $protocol->errors);
										$this->warnings = array();
									} else {
										// Append to the warnings already collected above (configuration, routability, auto-send),
										// which starting the merge from $this->errors used to drop.
										$this->warnings = array_merge($this->warnings, $protocol->errors);	// We want to return the error as a warning.
									}

									return 0;	// We are in case where the failure must not cancel anything (option off, or no validation in this request).
								}
							}
						}
					}
				}
			}
		}

		return 0;
	}

	/**
	 * Hook called after an ODT/ODS document is created.
	 *
	 * Invoice templates rendered from an ODT model emit `afterODTCreation` (not `afterPDFCreation`),
	 * so the e-invoice generation must be triggered here too. Same logic as afterPDFCreation:
	 * $parameters['file'] then points to the .odt, and the protocol derives the matching PDF rendition.
	 *
	 * @param 	array   		$parameters 	Hook parameters
	 * @param 	CommonObject 	$object 		The object related to the document (invoice, order, etc.)
	 * @param 	string  		$action     	Current action
	 * @param 	HookManager 	$hookmanager 	Hook manager instance
	 * @return 	int    			0 or 1
	 */
	public function afterODTCreation($parameters, $object, &$action, $hookmanager)
	{
		return $this->afterPDFCreation($parameters, $object, $action, $hookmanager);
	}


	/**
	 * Overload the addMoreActionsButtons function : replacing the parent's function with the one below
	 *
	 * @param	array<string,mixed>	$parameters     Hook metadata (context, etc...)
	 * @param	CommonObject		$object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param	?string				$action			Current action (if set). Generally create or edit or null
	 * @param	HookManager			$hookmanager	Hook manager propagated to allow calling another hook
	 * @return	int									Return integer < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function addMoreActionsButtons($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs, $user;

		// Buttons are only for customer and supplier invoices
		if (!is_object($object) || !in_array($object->element, ['facture', 'invoice_supplier'])) {
			return 0;
		}

		$langs->load("einvoicing@einvoicing");
		$einvoicing = new EInvoicing($db);
		$checkConfig = $einvoicing->checkModulePrerequisites();
		if ($checkConfig < 0) {
			print 'Warning: Einvoicing module enabled but no provider defined in setup';
			dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
			return 0;
		}

		$forcedisabling = '';
		// Add buttons in invoice card (we test context invoicescard but also main for old versions of module)
		if (in_array($object->element, ['facture']) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE')) && preg_match('/invoicecard|main/', $parameters['currentcontext'] ?? '')) {
			// Get current status of e-invoice
			$currentStatusDetails = $einvoicing->fetchLastknownInvoiceStatus($object->id, $object->ref);

			// Already transmitted to the PA (persistent flow_id): regenerate/re-send are locked by default
			// (immutable invoice; correct with a credit note / corrective invoice). Opt out with
			// EINVOICING_ALLOW_RESEND_TRANSMITTED.
			$locked = $einvoicing->isTransmittedLockActive($object->id, $object->ref);
			// Regenerate and send are also offered again on an invoice the seller's AP rejected at emission.
			$sendLocked = $locked && !$einvoicing->isOnlyRejectedAtEmission((int) $object->id);

			if (!empty($currentStatusDetails['otherprovider'])) {
				$forcedisabling = $langs->trans("WarningEinvoicingInvoiceStatusDifferentProvider", $currentStatusDetails['otherprovider']);
			}

			$url_button = array();

			if ($object->status == Facture::STATUS_VALIDATED || $object->status == Facture::STATUS_CLOSED) {
				// if E-invoice is not generated, show button to generate e-invoice
				// STATUS_IGNORE_2 has no entry in STATUS_LABEL_KEYS, so the "unknown code" fallback below used to
				// offer the generation button on an invoice explicitly excluded from e-invoicing. An ignored
				// invoice has nothing to generate, whatever its code is known or not.
				if (
					!EInvoicing::isIgnoredStatus($currentStatusDetails['code'])
					&& ($currentStatusDetails['code'] == $einvoicing::STATUS_NOT_GENERATED
						|| !array_key_exists($currentStatusDetails['code'], $einvoicing::STATUS_LABEL_KEYS))
				) {
					$url_button[] = array(
						'lang' => 'einvoicing',
						'enabled' => true,
						'perm' => ($forcedisabling ? -1 : ((bool) $user->hasRight("facture", "creer"))),
						'label' => $langs->trans('GenerateEinvoice'),
						//'help' => $langs->trans('GenerateEinvoiceHelp'),
						'url' => '/compta/facture/card.php?id=' . $object->id . '&action=generate_einvoice&token=' . newToken()
					);
				}

				// If the e-invoice is generated but not sent, or if it was sent and a validation error was received,
				// display the button to regenerate the e-invoice.
				// EINVOICING_ALLOW_REGEN_TRANSMITTED forces the regenerate button even on a transmitted-locked
				// invoice (dev only: let's you rebuild the CII/Factur-X to inspect the XML; nothing is re-sent).
				if (getDolGlobalString('EINVOICING_ALLOW_REGEN_TRANSMITTED')) {
					$perm = (bool) $user->hasRight("facture", "creer");
				} elseif (!$sendLocked && in_array($currentStatusDetails['code'], [
					$einvoicing::STATUS_GENERATED,
					$einvoicing::STATUS_ERROR,
					$einvoicing::STATUS_UNKNOWN,
					$einvoicing::STATUS_AWAITING_VALIDATION,		// We may retry to Regenerate/resend. We should get an error if we do, but it is interesting to test the retry.
					$einvoicing::STATUS_AWAITING_ACK,				// We may retry to Regenerate/resend. We should get an error if we do, but it is interesting to test the retry.
					$einvoicing::STATUS_REJECTED					// unlocked only when rejected at emission, see EInvoicing::isOnlyRejectedAtEmission()
				])) {
					$perm = (bool) $user->hasRight("facture", "creer");
				} else {
					$perm = false;
				}
				$url_button[] = array(
					'lang' => 'einvoicing',
					'enabled' => true,
					'perm' => ($forcedisabling ? -1 : $perm),
					'label' => $langs->trans('RegenerateEinvoice'),
					'text' => $forcedisabling,
					//'help' => $langs->trans('RegenerateEinvoiceHelp'),
					'url' => '/compta/facture/card.php?id=' . $object->id . '&action=generate_einvoice&token=' . newToken()
				);

				// If the e-invoice is generated, display the button to precheck the e-invoice with the Access Point validation service if available.
				if (getDolGlobalString('EINVOICING_PDP') && getDolGlobalString('EINVOICING_AP_PRECHECK') === 'manuel' && !einvoicingIsSendDisabled()) {
					$PDPManager = new PDPProviderManager($db);
					$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
					$precheckAvailable = $provider->hasValidator();
					if (!empty($currentStatusDetails['file']) && $currentStatusDetails['file'] == 1 && $precheckAvailable) {
						$url_button[] = array(
							'lang' => 'einvoicing',
							'enabled' => true,
							'perm' => (bool) $user->hasRight("facture", "creer"),
							'label' => $langs->trans('PrecheckEinvoice'),
							'url' => '/compta/facture/card.php?id=' . $object->id . '&action=precheck_einvoice&token=' . newToken()
						);
					}
				}

				// If the e-invoice is generated but not sent, or if it was sent and a validation error was
				// received, display the button to (re)send the e-invoice.
				// Re-send is offered for not-yet-transmitted states, plus AWAITING_*/REJECTED as a deliberate
				// retry/correction affordance. Once REALLY transmitted (persistent flow_id) it is locked, unless the
				// seller's AP only ever rejected it at emission, or EINVOICING_ALLOW_RESEND_TRANSMITTED is set. Both
				// are read in a single place, EInvoicing::isSendLocked() (assigned to $sendLocked above),
				// which the server-side send_to_pdp gate
				// uses too, so the button visibility here and the real enforcement can never drift apart.
				if (!$sendLocked && !einvoicingIsSendDisabled() && in_array($currentStatusDetails['code'], [
					$einvoicing::STATUS_GENERATED,
					$einvoicing::STATUS_ERROR,
					$einvoicing::STATUS_UNKNOWN,
					$einvoicing::STATUS_AWAITING_VALIDATION,		// retry affordance (PA will refuse a duplicate)
					$einvoicing::STATUS_AWAITING_ACK,				// retry affordance (PA will refuse a duplicate)
					$einvoicing::STATUS_REJECTED					// resend after correcting a rejected e-invoice (unlocked only when rejected at emission)
				])) {
					$resend = false;
					if (in_array($currentStatusDetails['code'], [$einvoicing::STATUS_AWAITING_VALIDATION, $einvoicing::STATUS_AWAITING_ACK, $einvoicing::STATUS_REJECTED])) {
						$resend = true;
					}
					$url_button[] = array(
						'lang' => 'einvoicing',
						'enabled' => 1,
						'perm' => ($forcedisabling ? -1 : ((bool) $user->hasRight("einvoicing", "write") && ($currentStatusDetails['file'] == 1))),
						'label' => $langs->trans('sendToPDP' . ($resend ? '2' : '')),
						'text' => $forcedisabling,
						//'help' => $langs->trans('SendToPDPHelp'),
						'url' => '/compta/facture/card.php?id=' . $object->id . '&action=send_to_pdp&token=' . newToken()
					);
				}

				// Report a payment (212) by hand: the payment trigger sends it once, and nothing sends it again
				// when that fails (platform down, temporary directory not writable...).
				if (!einvoicingIsSendDisabled()) {
					'@phan-var-force Facture $object';
					/** @var Facture $object */
					$cashInState = $einvoicing->getCashInReportState($object);
					if ($cashInState !== 0 && count($einvoicing->getCashInPayments($object->id)) > 0) {
						$url_button[] = array(
							'lang' => 'einvoicing',
							'enabled' => true,
							'perm' => (!$forcedisabling && $cashInState > 0 && $user->hasRight('einvoicing', 'write') && $user->hasRight('facture', 'creer')),
							'label' => $langs->trans('EInvoiceReportPayment'),
							'text' => ($cashInState < 0 ? $langs->trans('EInvoiceCashInNotReportedDepositRefused', (string) $object->ref) : $forcedisabling),
							'url' => '/compta/facture/card.php?id=' . $object->id . '&action=report_payment&token=' . newToken()
						);
					}
				}
			}

			if (empty($parameters['context']) || !preg_match('/takepospay/', $parameters['context'])) {
				print '<!-- Current AP: ' . getDolGlobalString('EINVOICING_PDP') . ' -->';
				if (!empty($url_button)) {
					// dolGetButtonAction() only supports an array $url (dropdown mode) since Dolibarr 18;
					// use our own polyfill below that version.
					// Pass the visible label as the 1st arg ($label), not the 2nd ($text). On Dolibarr 18/19
					// the dropdown <a> renders only $label; v22+ falls back to $text when $label is empty,
					// but to keep behavior consistent across versions we always use $label.
					if ((float) DOL_VERSION < 18) {
						print einvoicingDolGetButtonActionDropdown($langs->trans('einvoice'), $url_button);
					} elseif ((float) DOL_VERSION < 22) {
						print dolGetButtonAction($langs->trans('einvoice'), '', 'default', $url_button, '', true);
					} else {
						print dolGetButtonAction('', $langs->trans('einvoice'), 'default', $url_button, '', true);
					}
				}

				// Once transmitted to the PA, the invoice is immutable. The BILL_UNVALIDATE / BILL_MODIFY
				// triggers already refuse the change server-side, but the core "Modify" (re-open) button
				// stays clickable and would just throw an error. There is no clean hook to remove a single
				// core button, so neutralize it client-side (disable + tooltip) for a clear UX. The trigger
				// remains the real enforcement (defense in depth). Honors EINVOICING_ALLOW_RESEND_TRANSMITTED.
				if ($locked && (empty($parameters['context']) || !preg_match('/takepospay/', $parameters['context']))) {
					print "\n<!-- einvoicing: lock core Modify button (transmitted invoice) -->\n";
					// Match by href (action=modif) so it works regardless of the button class / Dolibarr
					// version (top-level butAction or v22+ dropdown item).
					$jsmsg = json_encode($langs->trans('EInvoiceTransmittedModifyDisabled'));
					print '<script>jQuery(function($){var t=' . $jsmsg . ';$("div.tabsAction a[href*=\'action=modif\']").each(function(){$(this).removeClass("butAction").addClass("butActionRefused").removeAttr("href").css("cursor","not-allowed").attr("title",t).on("click",function(e){e.preventDefault();e.stopImmediatePropagation();return false;});});});</script>';
				}
			}
		}


		// Add buttons in supplier invoice card (we test context invoicesuppliercard but also main for old versions of module)
		if (in_array($object->element, ['invoice_supplier']) && !einvoicingReceptionDisabled() && preg_match('/invoicesuppliercard|main/', $parameters['currentcontext'] ?? '')) {
			$url_button = array();

			// The EXTENDED document announced two VAT totals and the invoice keeps the one rounded per line (issue #1166)
			dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
			$vatTotals = SupplierInvoiceHelper::vatRoundedPerLine((int) $object->id);
			if ($vatTotals !== null) {
				print '<div class="warning">' . $langs->trans('EInvoiceVatRoundedPerLineNote', price($vatTotals['invoice']), price($vatTotals['announced'])) . '</div>';
			}

			// Check if this invoice is present into einvoicing_extlinks table to know if it is an imported invoice from PDP or not
			$sql = "SELECT rowid, provider FROM " . $db->prefix() . "einvoicing_extlinks";
			$sql .= " WHERE element_type = '" . $db->escape($object->element) . "'";
			$sql .= " AND element_id = " . (int) $object->id;
			$sql .= " LIMIT 1";

			$resql = $db->query($sql);
			if ($resql && $db->num_rows($resql) > 0) {
				$db->free($resql);
				// Offer what the exchange still allows, rather than closing it on the first final status:
				// the button group used to disappear as soon as an "Approved" (205) was accepted, while
				// the payment - and the "Payment transmitted" (211) that reports it - necessarily comes
				// after the approval (issue #548).
				$availableStatuses = $einvoicing->getSendableStatusesForReceivedInvoice($object->id, $object->element);

				// Nothing is offered on a flow the platform filed as B2B international: say why, rather
				// than letting its HTTP 400 do it on the first click (issue #799).
				$processingRule = $einvoicing->getFlowProcessingRule($object->id, $object->element);
				if ($processingRule === EInvoicing::PROCESSING_RULE_INTERNATIONAL) {
					print '<div class="info">' . $langs->trans('EInvoiceFlowInternationalNoLifecycle', $processingRule) . '</div>';
				}

				// A button that quietly disappears looks like a bug. Say why the credit note of a refused
				// invoice cannot be accepted, and name the invoice it credits (issue #594).
				dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
				$refusedSourceId = SupplierInvoiceHelper::refusedSourceOfCreditNote((int) $object->id);
				if ($refusedSourceId > 0) {
					$sourceInvoice = new FactureFournisseur($db);
					$sourceRef = ($sourceInvoice->fetch($refusedSourceId) > 0) ? ($sourceInvoice->ref_supplier ?: $sourceInvoice->ref) : (string) $refusedSourceId;
					print '<div class="info">' . $langs->trans('EInvoiceCreditNoteOfRefusedInvoice', $sourceRef) . '</div>';
				}

				// Accepting a received invoice validates it, so on a draft those statuses also need the right
				// the core asks for a validation (fourn/facture/card.php, $usercanvalidate). Left to
				// dolGetButtonAction() to render: an empty perm drops the dropdown entry before Dolibarr 22 and
				// shows it disabled after. Not -1: it is truthy, so the old cores would show it enabled.
				$canvalidate = ((!getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $user->hasRight('fournisseur', 'facture', 'creer'))
					|| (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $user->hasRight('fournisseur', 'supplier_invoice_advance', 'validate')));
				$isdraft = ((int) $object->status === FactureFournisseur::STATUS_DRAFT);

				foreach ($availableStatuses as $code => $label) {
					$perm = ($forcedisabling ? -1 : ((bool) $user->hasRight("fournisseur", "facture", "creer") && empty($forcedisabling)));
					if ($perm === true && $isdraft && !$canvalidate && in_array((int) $code, EInvoicing::STATUSES_ACCEPTING_A_DOCUMENT, true)) {
						$perm = false;
					}

					$url_button[] = array(
						'lang' => 'einvoicing',
						'enabled' => true,
						'perm' => $perm,
						'label' => (string) (is_array($label) ? ($label['label'] ?? '') : $label),
						'url' => '/fourn/facture/card.php?id=' . $object->id . '&action=sendStatusMessage&pdpstatuscode=' . $code . '&token=' . newToken()
					);
				}

				// A vendor billed on a subscription has a recurring template carrying the settings chosen
				// once for it. Offered on a draft not attached to one yet, whatever the import decided
				// on its own: this is where the operator says which template this document stands for.
				'@phan-var-force FactureFournisseur $object';
				/** @var FactureFournisseur $object */
				if ($isdraft && empty($object->fk_fac_rec_source) && !empty($object->socid)) {
					dol_include_once('einvoicing/class/utils/RecurringSupplierInvoiceHelper.class.php');
					if (RecurringSupplierInvoiceHelper::listTemplatesOfVendor((int) $object->socid)) {
						$url_button[] = array(
							'lang' => 'einvoicing',
							'enabled' => true,
							'perm' => ($forcedisabling ? -1 : (bool) $user->hasRight('fournisseur', 'facture', 'creer')),
							'label' => $langs->trans('EInvoiceAttachToRecurringTemplate'),
							'url' => '/fourn/facture/card.php?id=' . $object->id . '&action=attach_rectemplate&token=' . newToken()
						);
					}
				}
			}

			// Offer to import a received document again, on the invoice it was booked on: this is where
			// a wrong vendor is noticed, and the vendor of an existing supplier invoice cannot be changed.
			// The action itself lives on the flow card, which is also where a flow whose draft has already
			// been deleted is picked up again.
			// Greyed rather than hidden when it cannot be used, so the user reads why.
			if (!empty($object->id)) {
				$sql = "SELECT rowid FROM " . $db->prefix() . "einvoicing_document";
				$sql .= " WHERE fk_element_type = 'invoice_supplier'";
				$sql .= " AND fk_element_id = " . ((int) $object->id);
				$sql .= " AND flow_direction = 'In'";
				$sql .= " AND flow_type = 'SupplierInvoice'";
				$sql .= " AND entity IN (" . getEntity('document') . ")";
				$sql .= " LIMIT 1";

				$resql = $db->query($sql);
				if ($resql && ($objdoc = $db->fetch_object($resql))) {
					// Only a draft can be imported again (Document::reimport() refuses anything else). The reason travels as the
					// entry tooltip, which some cores do not show (see the commit message for the versions).
					$reimportofadraft = ((int) $object->status === FactureFournisseur::STATUS_DRAFT);
					$reimportallowed = $user->hasRight('einvoicing', 'write');
					$reimporturl = dol_buildpath('/einvoicing/document_card.php', 1) . '?id=' . ((int) $objdoc->rowid) . '&action=reimport&token=' . newToken();
					$reimportentry = array(
						'lang' => 'einvoicing',
						'enabled' => true,
						'perm' => (($reimportallowed && $reimportofadraft) ? 1 : 0),
						'label' => 'EInvoiceReimport',
						'urlroot' => $reimporturl,
						// 'url' is defined for backward compatibility with v18 and v19, which ignore 'urlroot'
						'url' => einvoicingDropdownEntryUrl($reimporturl),
						'attr' => array()
					);
					if (!$reimportallowed) {
						$reimportentry['attr']['title'] = $langs->trans('NotEnoughPermissions');
					} elseif (!$reimportofadraft) {
						$reimportentry['attr']['title'] = $langs->trans('EInvoiceReimportOnlyOnADraft');
					}
					if (!empty($url_button)) {
						$reimportentry['attr']['style'] = 'border-top: 1px solid #ddd;';
					}
					$url_button[] = $reimportentry;
				}
				if ($resql) {
					$db->free($resql);
				}
			}

			if (!empty($url_button)) {
				// A greyed entry keeps the button style of the theme (nowrap !important, centered): it would overflow the narrow dropdown.
				foreach ($url_button as $key => $entry) {
					$url_button[$key]['attr']['style'] = 'white-space: normal !important; text-align: start; ' . ($entry['attr']['style'] ?? '');
				}
				if ((float) DOL_VERSION < 18) {
					print einvoicingDolGetButtonActionDropdown($langs->trans('einvoice'), $url_button);
				} elseif ((float) DOL_VERSION < 22) {
					print dolGetButtonAction($langs->trans('einvoice'), '', 'default', $url_button, '', true);
				} else {
					$params = array('forceDropdownButtons' => true);	// This is supported on v24+ only
					print dolGetButtonAction('', $langs->trans('einvoice'), 'default', $url_button, '', true, $params);
				}
			}
		}

		// Add button to change the entity (multi-company) of a supplier invoice (we test context invoicesuppliercard but also main for old versions of module)
		if (getDolGlobalString('EINVOICING_ALLOW_MULTICOMPANY_INVOICE_MOVE') && isModEnabled('multicompany') && in_array($object->element, ['invoice_supplier'])
			&& !empty($object->id) && preg_match('/invoicesuppliercard|main/', $parameters['currentcontext'] ?? '')) {
			// isEditable() only exists since Dolibarr 23 and answers a negative code when refused. Before, same
			// rule as the core card offers "Modify" with: no payment and not dispatched in bookkeeping.
			$editable = method_exists($object, 'isEditable') ? ($object->isEditable() > 0)
				: ($object->getSommePaiement() == 0 && $object->getVentilExportCompta() == 0);
			if (!$user->hasRight('fournisseur', 'facture', 'creer')) {
				print '<span class="butActionRefused classfortooltip" title="' . dol_escape_htmltag($langs->trans('NotEnoughPermissions')) . '">'
					. $langs->trans('ChangeEntity') . '</span>';
			} elseif ($editable) {
				print '<a class="butAction" href="' . DOL_URL_ROOT . '/fourn/facture/card.php?id=' . $object->id . '&action=change_entity&token=' . newToken() . '">'
					. $langs->trans('ChangeEntity') . '</a>';
			} else {
				print '<span class="butActionRefused classfortooltip" title="' . dol_escape_htmltag($langs->trans('EInvDisabledBecauseNotEditable')) . '">'
					. $langs->trans('ChangeEntity') . '</span>';
			}
		}

		return 0;
	}

	/**
	 * Overload the doActions
	 *
	 * @param	array<string,mixed>	$parameters     Hook metadata (context, etc...)
	 * @param	CommonObject		$object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param	?string				$action			Current action (if set). Generally create or edit or null
	 * @param	HookManager			$hookmanager	Hook manager propagated to allow calling another hook
	 * @return	int									Return integer < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function doActions($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs, $user, $conf;

		// Only an admin can disable and enable a module: the others are not told, nor is the check run
		if (!empty($user->admin)) {
			EInvoicing::warnIfReactivationNeeded();
		}

		// Before anything else, and before the early return below: a list of the core builds its
		// $arrayfields before it knows any action, and the versions that offer no 'completeArrayFields'
		// hook pass the array by reference here instead. See addFieldsToList().
		if (isset($parameters['arrayfields'])) {
			self::addFieldsToList($parameters['arrayfields'], $parameters['context']);
		}

		if (empty($action)) {
			return 0;
		}

		//dol_syslog(__METHOD__ . " Hook doActions called for object " . get_class($object) . " action=" . $action);
		$redirectto = '';

		$einvoicing = new EInvoicing($db);
		$checkConfig = $einvoicing->checkModulePrerequisites();
		if ($checkConfig < 0) {
			dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
			return 0;
		}
		$langs->load("einvoicing@einvoicing");
		$contexts = explode(':', $parameters['context']);

		$outputlangs = $langs;

		$error = 0;
		$currentStatusDetails = null;

		$isFactureContext = isset($object->element) && in_array($object->element, ['facture']) && !getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP');
		$isSupplierInvoiceContext = isset($object->element) && in_array($object->element, ['invoice_supplier']) && !einvoicingReceptionDisabled();
		$isThirdpartyContext = array_intersect(['thirdpartycard', 'thirdpartycomm'], $contexts)
			&& (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI') || getDolGlobalString('EINVOICING_ONLY_GENERATE'));

		if (!$isFactureContext && !$isSupplierInvoiceContext && !$isThirdpartyContext) {
			// Nothing relevant to this hook call for the current object/context: skip the transaction entirely.
			return 0;
		}

		if ($isFactureContext) {
			'@phan-var-force Facture $object';
			/** @var Facture $object */
			$permissiontoedit = $user->hasRight('facture', 'write');

			$db->begin();

			if ($action == 'add') {
				// On create, we can do nothing here. We will update the einvoice status into the CREATE trigger.
			} else {
				// Get current status of e-invoice
				$currentStatusDetails = $einvoicing->fetchLastknownInvoiceStatus($object->id, $object->ref);
				// Action to set the E-invoice status manually
				if ($action == 'seteinvoicestatus' && $permissiontoedit) {
					$result = $einvoicing->setEInvoiceStatus($object, GETPOSTINT('seteinvoicestatus'), '');
					if ($result < 0) {
						$error++;
						$this->errors = array_merge($this->errors, $einvoicing->errors);
					}
				}
			}

			// Action to set an invoice-level routing ID override
			if ($action == 'setoverriderouting' && $permissiontoedit && is_array($currentStatusDetails)) {
				$overrideRoutingId = GETPOST('override_routing_id', 'alphanohtml');
				$result = $einvoicing->insertOrUpdateExtLink($object->id, $object->element, '', $currentStatusDetails['code'], $object->ref, $currentStatusDetails['info'], $overrideRoutingId);
				if ($result < 0) {
					$error++;
					$this->errors = array_merge($this->errors, $einvoicing->errors);
				}
			}

			// Action to force the despatch advice reference of the invoice (BT-16, issue #1151)
			if ($action == 'setdespatchadvice' && $permissiontoedit) {
				$despatchAdvice = GETPOST('einvoice_despatch_advice', 'alphanohtml');
				$result = $einvoicing->insertOrUpdateExtraField($object->id, $object->element, EInvoicing::EXTRAFIELD_DESPATCH_ADVICE_REFERENCE, $despatchAdvice);
				if ($result < 0) {
					$error++;
					$this->errors = array_merge($this->errors, $einvoicing->errors);
				}
			}

			// Action to set the buyer reference of the invoice (BT-10, issue #678)
			if ($action == 'setbuyerreference' && $permissiontoedit) {
				$buyerReference = GETPOST('einvoice_buyer_reference', 'alphanohtml');
				$result = $einvoicing->insertOrUpdateExtraField($object->id, $object->element, EInvoicing::EXTRAFIELD_BUYER_REFERENCE, $buyerReference);
				if ($result < 0) {
					$error++;
					$this->errors = array_merge($this->errors, $einvoicing->errors);
				}
			}

			// Action to set the role the invoice is issued under (BT-23 S5/S6, issue #946)
			if ($action == 'setcontractorrole' && $permissiontoedit && $object->element == 'facture') {
				$contractorRole = GETPOST('einvoice_contractor_role', 'aZ09');
				if (!in_array($contractorRole, array(EInvoicing::CONTRACTOR_ROLE_SUBCONTRACTOR, EInvoicing::CONTRACTOR_ROLE_COCONTRACTOR))) {
					$contractorRole = '';
				}
				$result = $einvoicing->insertOrUpdateExtraField($object->id, $object->element, EInvoicing::EXTRAFIELD_CONTRACTOR_ROLE, $contractorRole);
				if ($result < 0) {
					$error++;
					$this->errors = array_merge($this->errors, $einvoicing->errors);
				}
			}

			// An invoice already transmitted (a flow_id is assigned) is immutable: re-sending it makes the PA
			// refuse a duplicate, and regenerating it would only reset the local status. Block both; correct a
			// transmitted invoice with a credit note. The lock is based on the persistent flow_id, not on the
			// resettable status. EINVOICING_ALLOW_RESEND_TRANSMITTED / _ALLOW_REGEN_TRANSMITTED opt out.
			$lockedActions = getDolGlobalString('EINVOICING_ALLOW_REGEN_TRANSMITTED')
				? array('send_to_pdp')
				: array('send_to_pdp', 'generate_einvoice');
			if (in_array($action, $lockedActions) && isset($currentStatusDetails)
				&& $einvoicing->isSendLocked($object->id, $object->ref)) {
				setEventMessages($langs->trans('EInvoiceAlreadyTransmittedLocked', $currentStatusDetails['flow_id']), null, 'warnings');
				$action = '';
			}

			// Action to send invoice to Access Point
			if (
				$action == 'send_to_pdp' && $permissiontoedit && !einvoicingIsSendDisabled()
				&& is_array($currentStatusDetails)
				&& $currentStatusDetails['file'] == 1
				&& in_array($currentStatusDetails['code'], [
					$einvoicing::STATUS_GENERATED,
					$einvoicing::STATUS_ERROR,
					$einvoicing::STATUS_UNKNOWN,
					$einvoicing::STATUS_REJECTED			// resend a corrected rejected e-invoice (unlocked only when rejected at emission)
				])
			) {
				// Same gates and same transmission as the mass action of the invoice list
				$PDPManager = new PDPProviderManager($db);
				$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));

				$sendresult = $this->sendOneInvoiceToAccessPoint($object, $einvoicing, $provider);

				foreach ($sendresult['warnings'] as $warning) {
					// Non-blocking warning: notify user but proceed with sending
					dol_syslog(__METHOD__ . " " . $warning);
					setEventMessages($warning, array(), 'warnings');
				}

				if ($sendresult['res'] > 0) {
					$messages = array();
					$messages[] = $langs->trans("InvoiceSuccessfullySentToPDP");
					$messages[] = $langs->trans("FlowId") . ": " . $sendresult['flowid'];
					setEventMessages('', $messages, 'mesgs');
					// Once transmitted, the invoice is locked from re-edit/regenerate/re-send: the
					// BILL_UNVALIDATE / BILL_MODIFY triggers and the guards above key on the persistent
					// flow_id (EInvoicing::isTransmittedLockActive), overridable via EINVOICING_ALLOW_RESEND_TRANSMITTED.
				} elseif ($sendresult['res'] < 0) {
					$error++;
					foreach ($sendresult['errors'] as $senderror) {
						dol_syslog(__METHOD__ . " " . $senderror, LOG_ERR);
					}
					$this->errors = array_merge($this->errors, $sendresult['errors']);
				}
			}

			// Action to generate the E-invoice alone
			if ($action == 'generate_einvoice' && $permissiontoedit) {
				// Same gates and same generation as the mass action of the invoice list
				require_once __DIR__ . '/protocols/ProtocolManager.class.php';
				$ProtocolManager = new ProtocolManager($db);
				$protocol = $ProtocolManager->getProtocol(getDolGlobalString('EINVOICING_PROTOCOL'));

				$genresult = $this->generateOneEInvoice($object, $einvoicing, $protocol, $outputlangs);

				if ($genresult['res'] > 0) {
					dol_syslog(__METHOD__ . " Invoice generated successfully for invoice ID " . $object->id);

					$this->warnings = array_merge($this->warnings, $genresult['warnings']);
					if (!defined('NOLOGIN')) {	// If in backoffice context
						if (!empty($this->warnings)) {
							setEventMessages($langs->trans("InvoiceGeneratedWithWarnings"), $this->warnings, 'warnings');
						} else {
							setEventMessages($langs->trans("EInvoiceGenerated"), array(), 'mesgs');
						}
					}

					if ($genresult['precheck'] === 1) {
						setEventMessages($langs->trans("InvoicePrecheckSuccessful"), array(), 'mesgs');
					} elseif ($genresult['precheck'] === 0) {
						dol_syslog(__METHOD__ . " Invoice precheck failed for invoice ID " . $object->id);
					}
				} elseif ($genresult['res'] < 0) {
					$error++;
					dol_syslog(__METHOD__ . " " . implode(',', $genresult['errors']));
					$this->errors = array_merge($this->errors, $genresult['errors']);
					$this->warnings = array();
				} elseif ($genresult['reason'] !== '' && !defined('NOLOGIN')) {
					// Nothing generated on purpose (excluded or transmitted invoice): say why instead of nothing
					setEventMessages($genresult['reason'], array(), 'warnings');
				}
			}

			// Action to precheck the E-invoice with the Access Point validation service (only if not already sent)
			if (
				$action == 'precheck_einvoice' && $permissiontoedit && !einvoicingIsSendDisabled()
				&& is_array($currentStatusDetails)
				&& $currentStatusDetails['file'] == 1
			) {
				// Call precheck method of the Access Point provider
				$PDPManager = new PDPProviderManager($db);
				$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
				$einvoiceFilePath = $einvoicing->getEInvoiceFilePath($object->ref);
				$result = $provider->validateEInvoiceFile($object->id, $einvoiceFilePath);
				if ($result['res'] > 0) {
					setEventMessages($langs->trans("InvoicePrecheckSuccessful"), array(), 'mesgs');
				} else {
					setEventMessages($langs->trans("InvoicePrecheckFailed"), array(), 'errors');
				}
			}

			// Action to report a payment (212) by hand, with the same gates as the payment trigger
			if ($action == 'confirm_report_payment' && GETPOST('confirm', 'alpha') == 'yes'
				&& $permissiontoedit && $user->hasRight('einvoicing', 'write') && !einvoicingIsSendDisabled()) {
				$payments = $einvoicing->getCashInPayments($object->id);
				$payment = $payments[GETPOSTINT('paymentid')] ?? null;
				if ($payment === null) {
					setEventMessages($langs->trans('ErrorRecordNotFound'), null, 'errors');
				} else {
					// Rule P1.17: a cash-out carries the reason of the cancellation (MDT-126), the comment of the payment
					$reason = ($payment['amount'] < 0 ? trim($payment['note']) : '');
					$result = $einvoicing->reportCashIn($object, $payment['amount'], $reason);
					if ($result['res'] > 0) {
						setEventMessages($langs->trans($payment['amount'] < 0 ? 'EInvStatus212PaymentRefunded' : 'EInvStatus212PaymentReceived'), null, 'mesgs');
					} elseif ($result['res'] == -2) {
						setEventMessages($langs->trans('EInvoiceCashInNotReportedDepositRefused', (string) $object->ref), null, 'warnings');
					} elseif ($result['res'] == 0) {
						setEventMessages($langs->trans('EInvoiceNoPaymentToReport', (string) $object->ref), null, 'warnings');
					} else {
						// Not $error++: the lifecycle rows and the call log the provider wrote must survive the failure
						setEventMessages($result['message'], null, 'errors');
					}
				}
			}

			if ($error) {
				$db->rollback();
				return -1;
			} else {
				$db->commit();
				return 0;
			}
		}


		if ($isSupplierInvoiceContext) {
			'@phan-var-force FactureFournisseur $object';
			/** @var FactureFournisseur $object */
			$permissiontoedit = $user->hasRight('fournisseur', 'facture', 'creer');
			// Who may validate a supplier invoice is decided by the core, in fourn/facture/card.php
			// ($usercanvalidate): the "create" right is enough, unless advanced permissions are on, where
			// validating has a right of its own. Approving a received invoice validates it (see below),
			// so it takes that same right.
			$permissiontovalidate = ((!getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $permissiontoedit)
				|| (getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && $user->hasRight('fournisseur', 'supplier_invoice_advance', 'validate')));

			if ($action == 'confirm_sendStatusMessage' && $permissiontoedit) {
				$db->begin();

				$PDPManager = new PDPProviderManager($db);
				$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
				$pdpstatuscode = GETPOSTINT('pdpstatuscode') ?: 0;
				$statusRaison = GETPOST('statusRaison', 'alpha');

				// The card offers no status on a flow filed as B2B international; a status posted anyway
				// would only collect the platform's refusal (issue #799).
				$processingRule = $einvoicing->getFlowProcessingRule((int) $object->id, $object->element);
				if ($processingRule === EInvoicing::PROCESSING_RULE_INTERNATIONAL) {
					$message = $langs->trans('EInvoiceFlowInternationalStatusRefused', $processingRule);
					setEventMessages($message, array(), 'errors');
					$this->errors[] = $message;

					$db->commit();

					return 0;
				}

				// If the status we try to set is Approved, check that the invoice we try to approve is not a credit note to correct a supplier invoice that were already refused.
				// If parent invoice was refused, we must block the Approval because we need to refuse the credit note also.
				if (in_array($pdpstatuscode, EInvoicing::STATUSES_ACCEPTING_A_DOCUMENT, true)) {
					dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
					$refusedSourceId = SupplierInvoiceHelper::refusedSourceOfCreditNote((int) $object->id);
					if ($refusedSourceId > 0) {
						$sourceInvoice = new FactureFournisseur($db);
						$sourceRef = ($sourceInvoice->fetch($refusedSourceId) > 0) ? ($sourceInvoice->ref_supplier ?: $sourceInvoice->ref) : (string) $refusedSourceId;
						$message = $langs->trans('EInvoiceCannotAcceptCreditNoteOfRefusedInvoice', $sourceRef);
						dol_syslog(__METHOD__ . ' ' . strip_tags($message), LOG_WARNING, 0, '_einvoicing');
						setEventMessages($message, array(), 'errors');
						$this->errors[] = $message;

						$db->commit();

						return 0;
					}
				}

				// Validating a received invoice in Dolibarr is the act of accepting it - that is why the
				// BILL_SUPPLIER_VALIDATE trigger answers 205 by itself - so an approval given from the card
				// validates it too. Validation comes first: a status accepted by the platform cannot be taken
				// back, while a validation that fails (numbering, closed period, ...) must leave it untouched.
				$sendtheanswer = true;
				$justvalidated = false;
				if (in_array($pdpstatuscode, EInvoicing::STATUSES_ACCEPTING_A_DOCUMENT, true) && (int) $object->status === FactureFournisseur::STATUS_DRAFT) {
					if (!$permissiontovalidate) {
						$message = $langs->trans('EInvoiceApprovalNeedsValidateRight');
						setEventMessages($message, array(), 'errors');
						$this->errors[] = $message;

						$db->commit();

						return 0;
					}

					if ($object->validate($user) <= 0) {
						$error++;
						$this->errors = array_merge($this->errors, $object->errors);
						setEventMessages($langs->trans('EInvoiceApprovalCouldNotValidate'), $object->errors ? $object->errors : array($object->error), 'errors');

						$db->rollback();

						return -1;
					}

					setEventMessages($langs->trans('EInvoiceApprovalValidatedTheInvoice', (string) $object->ref), array(), 'mesgs');

					$justvalidated = true;
				}

				// A CDAR deposit is irreversible: a status the platform did not reject is never sent twice.
				if ($einvoicing->hasLiveStatusMessage($object->id, $object->element, $pdpstatuscode)) {
					$sendtheanswer = false;

					// The validation above may have sent it already (EINVOICING_SEND_APPROVED_ON_VALIDATION).
					if (!$justvalidated) {
						setEventMessages($langs->trans('EInvoiceStatusAlreadySentToPlatform', $einvoicing->getStatusLabel($pdpstatuscode)), array(), 'warnings');
					}
				}

				$result = array('res' => 1, 'message' => '');
				if ($sendtheanswer) {
					$result = $provider->sendStatusMessage($object, $pdpstatuscode, $statusRaison); // Send status message
				}

				if ($result['res'] > 0) {
					if ($result['message'] !== '') {
						setEventMessages($result['message'], array(), 'mesgs');
					}
				} else {
					$error++;
					$this->errors = array_merge($this->errors, $provider->errors);
					setEventMessages($result['message'], $provider->errors, 'errors');
				}

				if ($error) {
					$db->rollback();
					return -1;
				} else {
					$db->commit();
					return 0;
				}
			}

			// Action to attach the invoice to a recurring template of its vendor (issue #997)
			if ($action == 'confirm_attach_rectemplate' && $permissiontoedit) {
				$db->begin();

				dol_include_once('einvoicing/class/utils/RecurringSupplierInvoiceHelper.class.php');
				dol_include_once('fourn/class/fournisseur.facture-rec.class.php');

				$templateId = GETPOSTINT('rec_template_id');
				$template = new FactureFournisseurRec($db);

				if ($templateId <= 0 || $template->fetch($templateId) <= 0) {
					$error++;
					setEventMessages($langs->trans('EInvoiceRecurringTemplateNotFound'), null, 'errors');
				} elseif ((int) $template->socid !== (int) $object->socid) {
					// A template of another vendor would bring its bank account and its project onto this
					// invoice, and show it as generated by a subscription it has nothing to do with.
					$error++;
					setEventMessages($langs->trans('EInvoiceRecurringTemplateOtherVendor'), null, 'errors');
				} else {
					$attachRes = RecurringSupplierInvoiceHelper::attachStoredInvoice($object, $template, $user);
					if ($attachRes['res'] < 0) {
						$error++;
						setEventMessages($langs->trans('EInvoiceRecurringTemplateAttachFailed'), array($attachRes['message']), 'errors');
					} else {
						$message = $langs->trans('EInvoiceRecurringTemplateAttached', (string) $template->ref);
						if (!empty($attachRes['fields'])) {
							$message .= ' ' . $langs->trans('EInvoiceRecurringTemplateFieldsTaken', implode(', ', $attachRes['fields']));
						}
						setEventMessages($message, null, 'mesgs');

						// A no-op on a template that already generated the invoice of this period: only one
						// of the two ever applies, the draft below is the other one.
						if (RecurringSupplierInvoiceHelper::skipNextGeneration($template, $user) > 0) {
							setEventMessages($langs->trans('EInvoiceRecurringTemplateGenerationSkipped', (string) $template->ref), null, 'mesgs');
						}

						$generatedDraftId = RecurringSupplierInvoiceHelper::findGeneratedDraft((int) $template->id, (int) $object->socid, (int) $object->id);
						if ($generatedDraftId > 0) {
							$generatedDraft = new FactureFournisseur($db);
							if ($generatedDraft->fetch($generatedDraftId) > 0) {
								if (GETPOST('deletegenerateddraft', 'alpha')) {
									if ($generatedDraft->delete($user) > 0) {
										setEventMessages($langs->trans('EInvoiceRecurringTemplateDraftDeleted', (string) $generatedDraft->ref), null, 'mesgs');
									} else {
										$error++;
										setEventMessages($langs->trans('EInvoiceRecurringTemplateDraftNotDeleted', (string) $generatedDraft->ref), $generatedDraft->errors, 'errors');
									}
								} else {
									setEventMessages($langs->trans('EInvoiceRecurringTemplateDraftExists', $generatedDraft->getNomUrl(1)), null, 'warnings');
								}
							}
						}
					}
				}

				if ($error) {
					$db->rollback();
					return -1;
				} else {
					$db->commit();
					return 0;
				}
			}

			// Action to change the entity (multi-company) of a supplier invoice
			if ($action == 'confirm_change_entity' && $permissiontoedit) {
				$db->begin();

				$newEntity = GETPOSTINT('new_entity');
				if ($newEntity > 0) {
					// Check that the supplier (fk_soc) is visible in the target entity
					$socId = (int) $object->socid;
					$socVisible = false;
					if ($socId > 0) {
						// Get the entity of the thirdparty
						$sqlSoc = "SELECT entity FROM " . $db->prefix() . "societe WHERE rowid = " . ((int) $socId);
						$resqlSoc = $db->query($sqlSoc);
						if ($resqlSoc) {
							$objSoc = $db->fetch_object($resqlSoc);
							$db->free($resqlSoc);
							if ($objSoc) {
								// Temporarily switch to the target entity to compute getEntity('societe')
								$savedEntity = $conf->entity;
								$conf->entity = $newEntity;
								$visibleEntities = getEntity('societe');
								$conf->entity = $savedEntity;

								$socEntity = (int) $objSoc->entity;
								$visibleArray = explode(',', $visibleEntities);
								$socVisible = in_array($socEntity, array_map('intval', $visibleArray));
							}
						}
					}

					if (!$socVisible) {
						$error++;
						setEventMessages($langs->trans('ErrorSupplierNotVisibleInEntity', $object->thirdparty->name ?? $socId, $newEntity), null, 'errors');
					} else {
						$oldEntity = (int) ($object->entity > 0 ? $object->entity : $conf->entity);

						$result = $object->setValueFrom('entity', $newEntity);
						if ($result > 0) {
							// Move the invoice files to the new entity's directory
							$fileMoveResult = $this->moveSupplierInvoiceFilesToEntity($object, $oldEntity, $newEntity);
							if ($fileMoveResult < 0) {
								$error++;
								setEventMessages($langs->trans('WarningEntityChangedFileMoveFailed'), null, 'warnings');
							} else {
								dol_include_once('/multicompany/class/actions_multicompany.class.php');
								// @phan-suppress-next-line PhanUndeclaredClassMethod ActionsMulticompany is an external module class not analyzed by phan
								$actionsmulticompany = new ActionsMulticompany($db);
								// @phan-suppress-next-line PhanUndeclaredClassMethod ActionsMulticompany is an external module class not analyzed by phan
								$actionsmulticompany->switchEntity($newEntity);

								setEventMessages($langs->trans('EntityChangedSuccess', $newEntity), null, 'mesgs');
								$redirectto = $_SERVER['PHP_SELF'] . '?id=' . $object->id;
							}
						} else {
							$error++;
							setEventMessages($object->error, $object->errors, 'errors');
						}
					}
				} else {
					$error++;
					setEventMessages($langs->trans('ErrorEntityRequired'), null, 'errors');
				}

				if ($error) {
					$db->rollback();
					return -1;
				} else {
					$db->commit();

					if ($redirectto) {
						header("Location: " . $redirectto);
						exit;
					}
					return 0;
				}
			}

			// Record on the vendor the payment account the received document announces (BT-84/85/86).
			// Only ever on this explicit confirmation: the import itself writes nothing of the kind.
			if ($action == 'confirm_einvoice_addpayeeban' && GETPOST('confirm') == 'yes') {
				dol_include_once('einvoicing/class/utils/PayeeBankAccountHelper.class.php');
				/** @var FactureFournisseur $object */

				if (!getDolGlobalInt('EINVOICING_THIRDPARTIES_ADD_PAYEE_BANK_ACCOUNT')) {
					setEventMessages($langs->trans('EInvoicePayeeAccountAddNotEnabled'), array(), 'errors');
					return 0;
				}
				if (!PayeeBankAccountHelper::userCanAddAccount($user)) {
					setEventMessages($langs->trans('NotEnoughPermissions'), array(), 'errors');
					return 0;
				}

				// Read the document again rather than trust the posted values: only what it really
				// announces may be recorded on the vendor
				$payeeAccounts = PayeeBankAccountHelper::announcedAccounts($db, $object);
				$payeeAccountIdx = GETPOSTINT('payeeaccount');
				if (!isset($payeeAccounts[$payeeAccountIdx])) {
					setEventMessages($langs->trans('EInvoicePayeeAccountNotFound'), array(), 'errors');
					return 0;
				}

				$addError = '';
				$resadd = PayeeBankAccountHelper::addAccountToThirdparty($db, $user, (int) $object->socid, $payeeAccounts[$payeeAccountIdx], (string) $object->ref_supplier, $addError);
				if ($resadd > 0) {
					setEventMessages($langs->trans('EInvoicePayeeAccountAdded', dol_escape_htmltag($payeeAccounts[$payeeAccountIdx]['iban'])), array(), 'mesgs');
				} elseif ($resadd == 0) {
					setEventMessages($langs->trans('EInvoicePayeeAccountAlreadyKnown', dol_escape_htmltag($payeeAccounts[$payeeAccountIdx]['iban'])), array(), 'warnings');
				} else {
					$this->errors[] = $addError;
					setEventMessages($langs->trans('EInvoicePayeeAccountAddFailed', dol_escape_htmltag($addError)), array(), 'errors');
					return -1;
				}

				return 0;
			}
		}

		if ($isThirdpartyContext) {
			$db->begin();

			$permissiontoedit = $user->hasRight('societe', 'creer');

			// $object->id may be empty at hook time if core hasn't fetched the object yet
			$socId = !empty($object->id) ? (int) $object->id : GETPOSTINT('id');

			// Save einvoice ID from creation formonly
			// (action=update excludes intentionally : in edit mode, we are using the routing edit array)
			if ($action == 'add' && !empty($socId) && $permissiontoedit) {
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
						setEventMessages($langs->trans('FailedToSaveRoutingID').' '.$einvoicing->error, null, 'errors');
					}
				}

				// Default product and default service for import
				foreach (array('product', 'service') as $routingType) {
					$routingProductId = GETPOST('routing_' . $routingType . '_id', 'aZ09');
					if ($routingProductId !== '' && $routingProductId !== '-1' && !einvoicingReceptionDisabled()) {
						$existing = $einvoicing->fetchDefaultRouting($socId, $routingType);
						if (empty($existing)) {
							$result = $einvoicing->addRouting($socId, $routingProductId, '', $routingType);
						} else {
							$result = $einvoicing->setDefaultRouting($socId, $routingProductId, '', '', '', $routingType);
						}
						if ($result < 0) {
							$error++;
							setEventMessages($langs->trans('FailedToSaveRoutingID').' '.$einvoicing->error, null, 'errors');
						}
					}
				}
			}

			// Add a new routing entry
			if ($action == 'pdp_addrouting' && !empty($socId) && $permissiontoedit) {
				$newRoutingId = GETPOST('new_routing_id', 'alphanohtml');
				$newRoutingInfo = GETPOST('new_routing_info', 'alphanohtml');
				if (!empty($newRoutingId)) {
					$result = $einvoicing->addRouting($socId, $newRoutingId, $newRoutingInfo, 'thirdparty');
					if ($result < 0) {
						$error++;
						setEventMessages($langs->trans('FailedToSaveRoutingID').' '.$einvoicing->error, null, 'errors');
					}
				}
			}

			// Delete a routing entry
			if ($action == 'pdp_deleterouting' && !empty($socId) && $permissiontoedit) {
				$routingRowid = GETPOSTINT('routing_rowid');
				if ($routingRowid > 0) {
					$result = $einvoicing->deleteRouting($routingRowid, $socId);
					if ($result < 0) {
						$error++;
						setEventMessages($langs->trans('FailedToDeleteRoutingID').' '.$einvoicing->error, null, 'errors');
					}
				}
			}

			// Set a routing entry as default
			if ($action == 'pdp_setdefaultrouting' && !empty($socId) && $permissiontoedit) {
				$routingRowid = GETPOSTINT('routing_rowid');
				if ($routingRowid > 0) {
					$result = $einvoicing->setRoutingAsDefault($routingRowid, $socId);
					if ($result < 0) {
						$error++;
						setEventMessages($langs->trans('FailedToSetDefaultRoutingID').' '.$einvoicing->error, null, 'errors');
					}
				}
			}

			if ($error) {
				$db->rollback();
				return -1;
			} else {
				$db->commit();
				return 0;
			}
		}

		return 0;
	}

	/**
	 * Add the e-invoice mass actions to the combo of the customer invoice list.
	 *
	 * @param array<string,mixed>	$parameters		Array of parameters
	 * @param CommonObject|null		$object			Object (not provided for this hook)
	 * @param string				$action			Action code
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									0 to let the caller add its own actions too
	 */
	public function addMoreMassActions($parameters, $object, &$action, $hookmanager)
	{
		global $langs;

		if (!$this->isMassSendAvailable($parameters)) {
			return 0;
		}

		$langs->load("einvoicing@einvoicing");

		$massactions = array('einvoicing_generate' => "EInvoiceMassGenerate");
		if (!einvoicingIsSendDisabled()) {
			$massactions['einvoicing_send_to_pdp'] = "EInvoiceMassSendToPDP";
		}

		$out = '';
		foreach ($massactions as $code => $key) {
			$label = $langs->trans($key);
			$out .= '<option value="'.$code.'" data-html="'.dol_escape_htmltag($label).'">'.$label.'</option>';
		}
		$this->resprints = $out;

		return 0;
	}

	/**
	 * Transmit the selected invoices to the Access Point.
	 *
	 * Only the invoices whose e-invoice file is already generated and not transmitted yet are sent;
	 * nothing is generated here, so the mass action never depends on the document generation of a
	 * given protocol. The others are counted and reported, never silently dropped.
	 *
	 * @param array<string,mixed>	$parameters		Array of parameters, with 'toselect' and 'massaction'
	 * @param CommonObject			$object			Object of the list
	 * @param string				$action			Action code
	 * @param HookManager			$hookmanager	Hook manager
	 * @return int									1 when the mass action was handled, <0 on setup error
	 */
	public function doMassActions($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs;

		$massaction = empty($parameters['massaction']) ? '' : $parameters['massaction'];
		if (!in_array($massaction, array('einvoicing_send_to_pdp', 'einvoicing_generate'))) {
			return 0;
		}
		if (!$this->isMassSendAvailable($parameters)) {
			return 0;
		}
		if ($massaction == 'einvoicing_send_to_pdp' && einvoicingIsSendDisabled()) {
			$this->errors[] = $langs->trans("CheckPdpConfiguration");
			return -1;
		}

		$langs->load("einvoicing@einvoicing");

		$einvoicing = new EInvoicing($db);
		if ($einvoicing->checkModulePrerequisites() < 0) {
			$this->errors[] = $langs->trans("CheckPdpConfiguration");
			return -1;
		}

		$provider = null;
		if ($massaction == 'einvoicing_send_to_pdp') {
			require_once __DIR__ . '/providers/PDPProviderManager.class.php';
			$PDPManager = new PDPProviderManager($db);
			$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
			if (!is_object($provider)) {
				$this->errors[] = $langs->trans("CheckPdpConfiguration");
				return -1;
			}
		} else {
			require_once __DIR__ . '/protocols/ProtocolManager.class.php';
		}

		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';

		$toselect = (isset($parameters['toselect']) && is_array($parameters['toselect'])) ? $parameters['toselect'] : array();
		$done = 0;
		$skipped = 0;
		$failed = 0;
		$lines = array();

		foreach ($toselect as $id) {
			$invoice = new Facture($db);
			if ($invoice->fetch((int) $id) <= 0) {
				$failed++;
				$lines[] = $langs->trans("ErrorLoadingInvoice") . ' (id ' . ((int) $id) . ')';
				continue;
			}

			if ($massaction == 'einvoicing_send_to_pdp') {
				$result = $this->sendOneInvoiceToAccessPoint($invoice, $einvoicing, $provider);
				$okline = $langs->trans("FlowId") . ' ' . $result['flowid'];
			} else {
				// A protocol per invoice: the object collects the warnings and the errors of the one
				// document it produced, and must not carry them over to the next invoice of the batch.
				$ProtocolManager = new ProtocolManager($db);
				$protocol = $ProtocolManager->getProtocol(getDolGlobalString('EINVOICING_PROTOCOL'));
				$result = $this->generateOneEInvoice($invoice, $einvoicing, $protocol, $langs);
				$okline = $langs->trans("EInvoiceGenerated");
			}

			if ($result['res'] > 0) {
				$done++;
				$lines[] = $invoice->ref . ' : ' . $okline . (empty($result['warnings']) ? '' : ' - ' . implode(' - ', $result['warnings']));
			} elseif ($result['res'] == 0) {
				$skipped++;
				$lines[] = $invoice->ref . ' : ' . $result['reason'];
			} else {
				$failed++;
				$lines[] = $invoice->ref . ' : ' . implode(' - ', $result['errors']);
			}
		}

		$summary = ($massaction == 'einvoicing_send_to_pdp') ? "EInvoiceMassSendResult" : "EInvoiceMassGenerateResult";
		setEventMessages($langs->trans($summary, $done, $skipped, $failed), $lines, $failed ? 'warnings' : 'mesgs');

		return 1;
	}

	/**
	 * Generate the e-invoice document of one invoice, with the gates of the invoice card.
	 *
	 * @param Facture		$invoice		Invoice whose e-invoice has to be produced
	 * @param EInvoicing	$einvoicing		Module object, reused over a batch
	 * @param object|null	$protocol		Protocol of the module, one instance per invoice
	 * @param Translate		$outputlangs	Output language
	 * @return array{res:int<-1,1>, reason:string, precheck:string|int, warnings:string[], errors:string[]}	res: 1 generated, 0 skipped (reason), -1 failed (errors)
	 */
	private function generateOneEInvoice($invoice, $einvoicing, $protocol, $outputlangs)
	{
		global $db, $langs;

		$out = array('res' => 0, 'reason' => '', 'precheck' => '', 'warnings' => array(), 'errors' => array());

		if (!is_object($protocol)) {
			$out['res'] = -1;
			$out['errors'][] = $langs->trans("CheckPdpConfiguration");
			return $out;
		}

		// Regenerating a transmitted invoice resets its local status and re-opens the trap the send gate
		// closes, so it is refused here as on the invoice card, unless EINVOICING_ALLOW_REGEN_TRANSMITTED.
		if (!getDolGlobalString('EINVOICING_ALLOW_REGEN_TRANSMITTED')
			&& $einvoicing->isSendLocked($invoice->id, (string) $invoice->ref)) {
			$status = $einvoicing->fetchLastknownInvoiceStatus($invoice->id, (string) $invoice->ref);
			$out['reason'] = $langs->trans('EInvoiceAlreadyTransmittedLocked', is_array($status) ? $status['flow_id'] : '');
			return $out;
		}

		// An invoice excluded from e-invoicing (B2C, out of scope, set aside by the user...) has nothing to
		// generate. The card hides the button, but the action URL and the mass action reach this method too,
		// and a generation would replace the ignored status by "generated", putting the invoice back on the
		// way to the access point.
		$status = $einvoicing->fetchLastknownInvoiceStatus($invoice->id, (string) $invoice->ref);
		if (is_array($status) && isset($status['code']) && EInvoicing::isIgnoredStatus($status['code'])) {
			$out['reason'] = $langs->trans('EInvoiceNotGeneratedInvoiceIgnored');
			return $out;
		}

		$invoice->fetch_thirdparty();

		$check = $einvoicing->checkRequiredinformations($invoice);
		if ($check['res'] < 0) {
			$out['res'] = -1;
			$out['errors'][] = $langs->trans("InvoiceNotgeneratedDueToConfigurationIssues") . ': ' . strip_tags($check['message']);
			return $out;
		} elseif ($check['res'] == 0) {
			$out['warnings'][] = strip_tags($check['message']);
		}

		// A recipient that is not routable does not make the document invalid, only undeliverable: keep
		// generating and only warn. The transmission is what gets blocked, by the send gate.
		$routecheck = $einvoicing->checkRecipientRoutableForSend($invoice);
		if (!$routecheck['ok']) {
			$warnkey = ($routecheck['status'] === 'undetermined') ? "EInvoiceGeneratedButRecipientReachabilityUnconfirmed" : "EInvoiceGeneratedButRecipientNotRoutable";
			$out['warnings'][] = $langs->trans($warnkey) . ': ' . strip_tags($routecheck['message']);
		}

		$result = $protocol->generateInvoice($invoice, $outputlangs);
		if (!$result || (is_numeric($result) && $result <= 0)) {
			// On failure the warnings are part of the story: they are moved into the errors, as the card does
			$out['res'] = -1;
			$out['errors'] = array_merge((array) $protocol->errors, $out['warnings']);
			$out['warnings'] = array();
			return $out;
		}

		$out['res'] = 1;
		$out['warnings'] = array_merge($out['warnings'], (array) $protocol->warnings);

		// Precheck the e-invoice with the validation service of the Access Point when the setup asks for it
		if (getDolGlobalString('EINVOICING_PDP') && getDolGlobalString('EINVOICING_AP_PRECHECK') === 'auto' && !einvoicingIsSendDisabled()) {
			require_once __DIR__ . '/providers/PDPProviderManager.class.php';
			$PDPManager = new PDPProviderManager($db);
			$provider = $PDPManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
			if (is_object($provider) && $provider->hasValidator()) {
				$precheck = $provider->validateEInvoiceFile($invoice->id, $einvoicing->getEInvoiceFilePath($invoice->ref));
				$out['precheck'] = ($precheck['res'] > 0) ? 1 : 0;
				if ($out['precheck'] === 0) {
					$out['warnings'][] = $langs->trans("InvoicePrecheckFailed");
				}
			}
		}

		return $out;
	}

	/**
	 * Tell whether the e-invoice mass actions apply to the current call.
	 *
	 * @param array<string,mixed>	$parameters		Parameters of the hook, with its 'context'
	 * @return bool
	 */
	private function isMassSendAvailable($parameters)
	{
		global $user;

		$contexts = explode(':', empty($parameters['context']) ? '' : $parameters['context']);
		if (!in_array('invoicelist', $contexts)) {
			return false;
		}

		return !getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') && $user->hasRight('facture', 'write');
	}

	/**
	 * Transmit one already generated e-invoice to the Access Point, with the gates of the invoice card.
	 *
	 * @param Facture			$invoice		Invoice to transmit
	 * @param EInvoicing		$einvoicing		Module object, reused over a batch
	 * @param object|null		$provider		Access Point provider
	 * @return array{res:int<-1,1>, flowid:string, reason:string, warnings:string[], errors:string[]}	res: 1 sent, 0 skipped (reason), -1 failed (errors)
	 */
	private function sendOneInvoiceToAccessPoint($invoice, $einvoicing, $provider)
	{
		global $langs;

		$out = array('res' => 0, 'flowid' => '', 'reason' => '', 'warnings' => array(), 'errors' => array());

		if (!is_object($provider)) {
			$out['res'] = -1;
			$out['errors'][] = $langs->trans("CheckPdpConfiguration");
			return $out;
		}

		$status = $einvoicing->fetchLastknownInvoiceStatus($invoice->id, (string) $invoice->ref);

		// An invoice already transmitted is immutable: re-sending it makes the PA refuse a duplicate.
		// Keyed on the persistent flow_id, like the invoice card, and honors EINVOICING_ALLOW_RESEND_TRANSMITTED.
		if ($einvoicing->isSendLocked($invoice->id, (string) $invoice->ref)) {
			$out['reason'] = $langs->trans('EInvoiceAlreadyTransmittedLocked', is_array($status) ? $status['flow_id'] : '');
			return $out;
		}

		if (!is_array($status) || empty($status['file']) || !in_array($status['code'], array(
			$einvoicing::STATUS_GENERATED,
			$einvoicing::STATUS_ERROR,
			$einvoicing::STATUS_UNKNOWN,
			$einvoicing::STATUS_REJECTED	// past the lock above: rejected at emission only, or EINVOICING_ALLOW_RESEND_TRANSMITTED
		))) {
			$out['reason'] = $langs->trans("EInvoiceNotGeneratedYetSoNotSent");
			return $out;
		}

		$invoice->fetch_thirdparty();

		$checkResult = $einvoicing->checkRequiredinformations($invoice);
		if ($checkResult['res'] < 0) {
			$out['res'] = -1;
			$out['errors'][] = $langs->trans("InvoiceNotSentToPDPDueToThirdpartyIssues") . ': ' . strip_tags($checkResult['message']);
			return $out;
		} elseif ($checkResult['res'] == 0) {
			$out['warnings'][] = strip_tags($checkResult['message']);
		}

		// Gate on recipient directory reachability (opt-in): do not transmit to a recipient the platform
		// would reject for a routing error (fr:213).
		$routecheck = $einvoicing->checkRecipientRoutableForSend($invoice);
		if (!$routecheck['ok']) {
			$errkey = ($routecheck['status'] === 'undetermined') ? "EInvoiceNotSentRecipientReachabilityUnconfirmed" : "EInvoiceNotSentRecipientNotRoutable";
			$out['res'] = -1;
			$out['errors'][] = $langs->trans($errkey) . ': ' . strip_tags($routecheck['message']);
			return $out;
		}

		$flowid = $provider->sendInvoice($invoice);
		if ($flowid) {
			$out['res'] = 1;
			$out['flowid'] = (string) $flowid;
			return $out;
		}

		$out['res'] = -1;
		$out['errors'] = $provider->errors ? $provider->errors : array($provider->error);

		return $out;
	}

	/**
	 * formConfirm
	 *
	 * @param array			$parameters		Array of parameters
	 * @param CommonObject	$object			Object
	 * @param string		$action			Action code
	 * @param HookManager	$hookmanager	Hook manager
	 * @return int
	 */
	public function formConfirm($parameters, $object, &$action, $hookmanager)
	{
		global $conf, $db, $langs, $form, $user;

		if (empty($object->element)) {
			return 0;
		}

		$einvoicing = new EInvoicing($db);
		$checkConfig = $einvoicing->checkModulePrerequisites();
		if ($checkConfig < 0) {
			dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
			return 0;
		}
		$langs->load("einvoicing@einvoicing");

		// Confirmation of the payment to report (212) by hand. The count of statuses already sent is what tells
		// the operator which payment went unreported: none of them names the payment it reports.
		if (in_array($object->element, ['facture']) && $action == 'report_payment') {
			$form = new Form($db);
			'@phan-var-force Facture $object';

			$values = array();
			$default = '';
			foreach ($einvoicing->getCashInPayments($object->id) as $paymentId => $payment) {
				$values[$paymentId] = $payment['ref'] . ' - ' . dol_print_date($payment['date'], 'day') . ' - ' . price($payment['amount'], 0, $langs, 1, -1, -1, $conf->currency);
				$default = $paymentId;	// The most recent one
			}
			$formquestion = array(
				array('type' => 'select', 'name' => 'paymentid', 'label' => $langs->trans('Payment'), 'values' => $values, 'default' => $default, 'select_show_empty' => 0)
			);
			$question = $langs->trans('ConfirmReportPayment', (string) $object->ref, count($values), $einvoicing->countSentStatusMessages($object->id, $object->element, 212));

			$this->resprints .= $form->formconfirm(
				DOL_URL_ROOT . '/compta/facture/card.php?id=' . $object->id,
				$langs->trans('EInvoiceReportPayment'),
				$question,
				'confirm_report_payment',
				$formquestion,
				'yes',
				1,
				250
			);
		}

		if (in_array($object->element, ['invoice_supplier']) && !einvoicingReceptionDisabled()) {
			// Clone confirmation
			if ($action == 'sendStatusMessage') {
				$form = new Form($db);
				$pdpstatuscode = GETPOST('pdpstatuscode', 'alpha');

				$formquestion = array();
				if (in_array($pdpstatuscode, array_values($einvoicing::STATUS_REQUIRING_REASONS))) {
					$formquestion = array(
						'array' => [
							'type' => 'select',
							'name' => 'statusRaison',
							'label' => $langs->trans("SelectStatusReason"),
							'value' => '',
							'values' => $einvoicing->getReasonsByStatus($pdpstatuscode, 1),
							'select_translate' => 1
						]
					);
				}

				// Accepting a draft validates it in the accounts (see doActions()): say so, rather than
				// letting the reference appear on an invoice the user only meant to answer for.
				$question = $langs->trans('ConfirmSendStatusMessage', (string) $object->ref, (string) $einvoicing->getStatusLabel($pdpstatuscode));
				if (in_array((int) $pdpstatuscode, EInvoicing::STATUSES_ACCEPTING_A_DOCUMENT, true) && (int) $object->status === FactureFournisseur::STATUS_DRAFT) {
					$question = $langs->trans('ConfirmSendStatusMessageAndValidate', (string) $object->ref, (string) $einvoicing->getStatusLabel($pdpstatuscode));
				}

				$formconfirm = $form->formconfirm(
					DOL_URL_ROOT . "/fourn/facture/card.php?id={$object->id}&action=confirm_sendStatusMessage&pdpstatuscode={$pdpstatuscode}",
					$langs->trans('SendStatusMessage'),
					$question,
					'confirm_sendStatusMessage',
					$formquestion,
					'yes',
					1,
					250
				);

				$this->resprints .= $formconfirm;
			}

			// Confirmation popup to attach the invoice to a recurring template of its vendor (issue #997)
			if ($action == 'attach_rectemplate') {
				'@phan-var-force FactureFournisseur $object';
				/** @var FactureFournisseur $object */
				$form = new Form($db);
				$langs->loadLangs(array('bills', 'banks', 'projects', 'suppliers'));

				dol_include_once('einvoicing/class/utils/RecurringSupplierInvoiceHelper.class.php');
				$templateList = array();
				foreach (RecurringSupplierInvoiceHelper::listTemplatesOfVendor((int) $object->socid) as $template) {
					$templateLabel = $template['title'];
					if ($template['ref_supplier'] !== '') {
						$templateLabel .= ' (' . $template['ref_supplier'] . ')';
					}
					if (!empty($template['suspended'])) {
						$templateLabel .= ' - ' . $langs->transnoentities('Disabled');
					}
					$templateList[$template['id']] = $templateLabel;
				}

				$formquestion = array(
					array(
						'type' => 'select',
						'name' => 'rec_template_id',
						'label' => $langs->trans('RepeatableSupplierInvoice'),
						'values' => $templateList,
						'default' => '',
						'select_show_empty' => 1
					),
					array(
						'type' => 'checkbox',
						'name' => 'deletegenerateddraft',
						'label' => $langs->trans('EInvoiceDeleteDraftGeneratedByTemplate'),
						'value' => 0
					)
				);
				$formconfirm = $form->formconfirm(
					DOL_URL_ROOT . '/fourn/facture/card.php?id=' . $object->id . '&action=confirm_attach_rectemplate',
					$langs->trans('EInvoiceAttachToRecurringTemplate'),
					$langs->trans('EInvoiceConfirmAttachToRecurringTemplate', (string) $object->ref),
					'confirm_attach_rectemplate',
					$formquestion,
					'yes',
					1,
					280
				);
				$this->resprints .= $formconfirm;
			}

			// Confirmation popup to change the entity (multi-company) of a supplier invoice
			if ($action == 'change_entity') {
				$form = new Form($db);

				// Build the dropdown of entities from the multicompany module
				$entityList = array();
				if (isModEnabled('multicompany')) {
					dol_include_once('/multicompany/class/dao_multicompany.class.php');
					// @phan-suppress-next-line PhanUndeclaredClassMethod DaoMulticompany is an external module class not analyzed by phan
					$mc = new DaoMulticompany($db);
					// @phan-suppress-next-line PhanUndeclaredClassMethod DaoMulticompany is an external module class not analyzed by phan
					if ($mc->getEntities(false, false, true, true) > 0) {
						// @phan-suppress-next-line PhanUndeclaredClassProperty DaoMulticompany is an external module class not analyzed by phan
						foreach ($mc->entities as $entityId => $entityObj) {
							if ($entityId == $object->entity) {
								continue;	// Do not offer the current entity
							}
							$entityList[$entityId] = $entityObj->label;
						}
					}
				}

				$formquestion = array(
					array(
						'type' => 'select',
						'name' => 'new_entity',
						'label' => $langs->trans('EntityNumber'),
						'values' => $entityList,
						'default' => '',
						'select_show_empty' => 1,
						'select_key_in_label' => 1
					)
				);
				$formconfirm = $form->formconfirm(
					DOL_URL_ROOT . '/fourn/facture/card.php?id=' . $object->id . '&action=confirm_change_entity',
					$langs->trans('ChangeEntity'),
					$langs->trans('ConfirmChangeEntity', (string) $object->ref),
					'confirm_change_entity',
					$formquestion,
					'yes',
					1,
					250
				);
				$this->resprints .= $formconfirm;
			}

			// Confirmation before recording on the vendor the account the received document announces.
			// It defaults to "no": a bank account read from an incoming document is what an invoice
			// fraud carries too, so the user has to say it is the right one.
			if ($action == 'einvoice_addpayeeban') {
				dol_include_once('einvoicing/class/utils/PayeeBankAccountHelper.class.php');
				'@phan-var-force FactureFournisseur $object';
				/** @var FactureFournisseur $object */

				$payeeAccounts = PayeeBankAccountHelper::announcedAccounts($db, $object);
				$payeeAccountIdx = GETPOSTINT('payeeaccount');
				if (isset($payeeAccounts[$payeeAccountIdx]) && PayeeBankAccountHelper::addAccountOffered($user)) {
					$form = new Form($db);

					$object->fetch_thirdparty();
					$vendorName = is_object($object->thirdparty) ? $object->thirdparty->name : '';

					// Escaped before reaching trans(): the IBAN and the reference are written by the sender
					$question = $langs->trans('EInvoicePayeeAccountAddConfirm', dol_escape_htmltag($payeeAccounts[$payeeAccountIdx]['iban']), dol_escape_htmltag($vendorName), dol_escape_htmltag((string) $object->ref_supplier));
					$question .= '<br><br>' . $langs->trans('EInvoicePayeeAccountFraudWarning');

					$formconfirm = $form->formconfirm(
						$_SERVER["PHP_SELF"] . '?id=' . ((int) $object->id) . '&action=confirm_einvoice_addpayeeban&payeeaccount=' . ((int) $payeeAccountIdx),
						$langs->trans('EInvoicePayeeAccountAdd'),
						$question,
						'confirm_einvoice_addpayeeban',
						'',
						'no',
						1,
						360
					);

					$this->resprints .= $formconfirm;
				}
			}
		}

		return 0;
	}

	/**
	 * Hook called when displaying object card
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function formObjectOptions($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs;

		$einvoicing = new EInvoicing($db);
		$checkConfig = $einvoicing->checkModulePrerequisites();
		if ($checkConfig < 0) {
			dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
			return 0;
		}

		$langs->load("einvoicing@einvoicing");

		if (empty($parameters['tpl_context'])) {	// Do not show the new fields when we are in the public form to register a thirdparty.
			// Add block in invoice card. Kept open under EINVOICING_ONLY_GENERATE: this block also carries the
			// generation status/history, not only the send-related parts (those are gated individually inside it).
			if (in_array($object->element, ['facture']) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
				'@phan-var-force Facture $object';
				/** @var Facture $object */
				$this->resprints .= $einvoicing->EInvoiceCardBlock($object, $action, $parameters);		// Output fields in card, including js for refreshing state
			}

			// Add block in supplier invoice card (reception only)
			if (in_array($object->element, ['invoice_supplier']) && !einvoicingReceptionDisabled()) {
				'@phan-var-force FactureFournisseur $object';
				/** @var FactureFournisseur $object */
				$this->resprints .= $einvoicing->supplierInvoiceCardBlock($object, $action, $parameters);		// Output fields in card, including js for refreshing state
			}

			// Add block in product/service card  (reception only)
			if (in_array($object->element, ['product']) && !einvoicingReceptionDisabled()) {
				'@phan-var-force Product $object';
				/** @var Product $object */
				$this->resprints .= $einvoicing->productServiceCardBlock($object, $action, $parameters);		// Output fields in card, including js for refreshing state
			}

			// Add block in thirdparty card. Kept open under EINVOICING_ONLY_GENERATE: the Routing ID part
			// stays settable (it only feeds the generated document); the reception-only "default product for
			// import" part is gated individually inside thirdpartyCardBlock().
			if (in_array($object->element, ['societe']) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
				'@phan-var-force Societe $object';
				/** @var Societe $object */
				$this->resprints .= $einvoicing->thirdpartyCardBlock($object, $action, $parameters);		// Output fields in card
			}
		}

		return 0;
	}


	/**
	 * Field of the buyer's order line (BT-132, issue #1192) into the form adding a line to a customer order
	 * or to a customer invoice (free entry, for an invoice not made from an order).
	 *
	 * @param	array<string,mixed>	$parameters		Hook parameters
	 * @param	CommonObject		$object			Order or invoice the line is added to
	 * @param	string				$action			Current action
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									0, the standard form goes on
	 */
	public function formCreateProductOptions($parameters, $object, &$action, $hookmanager)
	{
		$this->resprints = '';
		if (self::buyerOrderLineIdApplies($object)) {
			$this->resprints = self::buyerOrderLineIdInput(GETPOST('einvoice_buyer_order_line_id', 'alphanohtml'));
		}

		return 0;
	}

	/**
	 * Field of the buyer's order line (BT-132, issue #1192) into the form editing a line of a customer order
	 * or invoice. The template does not print ->resPrint for this hook: the field is printed here.
	 *
	 * @param	array<string,mixed>	$parameters		Hook parameters, with the line edited into 'line'
	 * @param	CommonObject		$object			Order or invoice of the line
	 * @param	string				$action			Current action
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									0, the standard form goes on
	 */
	public function formEditProductOptions($parameters, $object, &$action, $hookmanager)
	{
		global $db;

		$line = $parameters['line'] ?? null;
		if (self::buyerOrderLineIdApplies($object) && is_object($line) && (int) $line->id > 0) {
			$einvoicing = new EInvoicing($db);
			$value = GETPOSTISSET('einvoice_buyer_order_line_id') ? GETPOST('einvoice_buyer_order_line_id', 'alphanohtml') : (string) $einvoicing->getExtraFieldValue((int) $line->id, $object->element == 'commande' ? 'commandedet' : 'facturedet', EInvoicing::EXTRAFIELD_BUYER_ORDER_LINE_ID);
			print self::buyerOrderLineIdInput($value);
		}

		return 0;
	}

	// phpcs:disable PEAR.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
	/**
	 * Buyer's order line (BT-132, issue #1192) under the description of a line of an order or an invoice.
	 * The hook exists from Dolibarr 22: before, the value is seen into the line edit form.
	 *
	 * @param	array<string,mixed>	$parameters		Hook parameters, with the line shown into 'line'
	 * @param	CommonObject		$object			Order or invoice of the line
	 * @param	string				$action			Current action
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									0, the standard view goes on
	 */
	public function objectLineView_BeforeProductExtrafield($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs;

		$this->resprints = '';
		$line = $parameters['line'] ?? null;
		if (!self::buyerOrderLineIdApplies($object) || !is_object($line) || (int) $line->id <= 0) {
			return 0;
		}
		// One query for all the lines of the object, not one per line shown
		static $cache = array();
		$key = $object->element . '-' . (int) $object->id;
		if (!isset($cache[$key])) {
			$einvoicing = new EInvoicing($db);
			$cache[$key] = $einvoicing->getBuyerOrderLineIds($object);
		}
		if (($cache[$key][(int) $line->id] ?? '') !== '') {
			$langs->load('einvoicing@einvoicing');
			$this->resprints = '<br><span class="opacitymedium">' . $langs->trans('EInvoiceBuyerOrderLineId') . ' :</span> ' . dol_escape_htmltag($cache[$key][(int) $line->id]);
		}

		return 0;
	}
	// phpcs:enable

	/**
	 * Whether the buyer's order line (BT-132) is shown on the lines of this object: a customer order or invoice.
	 *
	 * @param	mixed	$object			Object of the hook
	 * @return	bool
	 */
	private static function buyerOrderLineIdApplies($object)
	{
		if (!is_object($object) || empty($object->element) || !in_array($object->element, array('commande', 'facture'), true)) {
			return false;
		}

		// The buyer's order line number (BT-132) is shown on the lines only when the option is on: off
		// by default, a constant that does not exist keeps the field hidden.
		if (!getDolGlobalString('EINVOICING_BUYER_ORDER_LINE_ID')) {
			return false;
		}

		return !getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE');
	}

	/**
	 * Input of the buyer's order line (BT-132), for the line forms of an order or an invoice.
	 *
	 * @param	string	$value	Value to show
	 * @return	string			HTML
	 */
	private static function buyerOrderLineIdInput($value)
	{
		global $form, $langs;

		$langs->load('einvoicing@einvoicing');
		$label = $langs->trans('EInvoiceBuyerOrderLineId');
		if (is_object($form)) {
			$label = $form->textwithpicto($label, $langs->trans('EInvoiceBuyerOrderLineIdHelp'));
		}

		return '<div class="einvoicebuyerorderline paddingtop">' . $label . ' <input type="text" name="einvoice_buyer_order_line_id" class="width100" maxlength="255" value="' . dol_escape_htmltag((string) $value) . '"></div>';
	}

	/**
	 * Complete the $arrayfields with custom fields to be able to use them in list views (like thirdparty or invoice list)
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function completeArrayFields($parameters, $object, &$action, $hookmanager)
	{
		if (isset($parameters['arrayfields'])) {
			self::addFieldsToList($parameters['arrayfields'], $parameters['context']);
		}

		return 0;
	}

	/**
	 * Declare the columns of the module in the list of fields a list of the core offers to display.
	 *
	 * Called from two hooks on purpose: the core runs 'completeArrayFields' only from Dolibarr 22 on
	 * the customer invoice list and 23 on the two others, while 'doActions' gets the same array by
	 * reference from 18, 19 and 20. Without both, the checkboxes of the module do not exist at all on
	 * the older cores. Writing the same keys twice, where both hooks run, changes nothing.
	 *
	 * @param 	array<string,mixed>	$arrayfields	Fields of the list, as the core passes them by reference
	 * @param 	string				$context		Value of $parameters['context'] as the hook manager builds it
	 * @return 	void
	 */
	protected static function addFieldsToList(&$arrayfields, $context)
	{
		$contexts = explode(':', $context);

		if (in_array('invoicelist', $contexts, true) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			// Add fields to invoice list
			$arrayfields['pdp_provider'] = array(
				'label' => 'einvoicingSourceTitle',
				'checked' => 1,
				'position' => 899,
				'enabled' => '1',
				'perms' => '1'
			);
			$arrayfields['einvoicegenerated'] = array(
				'label' => 'EInvoiceFile',
				'checked' => -1,
				'position' => 900,
				'enabled' => 1,
				'perms' => '1'
			);
			$arrayfields['pdp_syncstatus'] = array(
				'label' => 'PDPSyncStatus',
				'checked' => 1,
				'position' => 901,
				'enabled' => '1',
				'perms' => '1'
			);
		}

		if (in_array('supplierinvoicelist', $contexts, true) && !einvoicingReceptionDisabled()) {
			$arrayfields['pdp_provider'] = array(
				'label' => 'einvoicingSourceTitle',
				'checked' => 1,
				'position' => 900,
				'enabled' => '1',
				'perms' => '1'
			);
			$arrayfields['pdp_lcstatus'] = array(
				'label' => 'einvoicingInvoiceStatus',
				'checked' => 1,
				'position' => 901,
				'enabled' => '1',
				'perms' => '1'
			);
		}

		if (in_array('thirdpartylist', $contexts, true)) {
			// Routing ID column: kept even under EINVOICING_ONLY_GENERATE, like the field on the thirdparty card.
			if (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI') || getDolGlobalString('EINVOICING_ONLY_GENERATE')) {
				$arrayfields['routing_id'] = array(
					'label' => 'RoutingIdField',
					'help' => 'SpecificRoutingFieldHelp',
					'checked' => -1,
					'position' => 900,
					'enabled' => 1,
					'perms' => '1'
				);
			}
			// Default product for import: reception only.
			if (!einvoicingReceptionDisabled()) {
				$arrayfields['routing_product_id'] = array(
					'label' => 'DefaultProductEBilling',
					'checked' => -1,
					'position' => 901,
					'enabled' => '1',
					'perms' => '1'
				);
			}
		}
	}



	/**
	 * Build the sub query returning the last lifecycle status validated by the Access Point for a supplier invoice.
	 * Same selection rule as the one used by EInvoicing::supplierInvoiceCardBlock() so list and card always agree.
	 *
	 * @return string								SQL sub query (without the surrounding parenthesis), correlated on f.rowid
	 */
	protected static function getSupplierLifecycleStatusSubQuery()
	{
		$sql = 'SELECT lc.lc_status FROM ' . MAIN_DB_PREFIX . 'einvoicing_lifecycle_msg as lc';
		$sql .= " WHERE lc.element_type = 'invoice_supplier' AND lc.element_id = f.rowid";
		$sql .= " AND lc.lc_validation_status = 'Ok'";
		$sql .= ' ORDER BY lc.' . str_replace(', ', ', lc.', EInvoicing::LIFECYCLE_LATEST_FIRST) . ' LIMIT 1';

		return $sql;
	}

	/**
	 * Build the sub query returning the recipients the last lifecycle status of a customer invoice was
	 * addressed to. Same source as EInvoicing::fetchLastknownInvoiceStatus(), which the card reads, so
	 * a rejection is named the same way in the list and on the card (issue #973).
	 *
	 * The last message is found with MAX(rowid), not with ORDER BY rowid DESC LIMIT 1: the index on
	 * (element_type, element_id, lc_validation_status) cannot give the rowid order when the validation status
	 * is free, so MySQL 8 walked the whole table backward on its primary key, once per invoice of the list,
	 * before sorting and limiting it (4 s for 5,000 invoices and 1,300 messages). MAX() reads the messages of
	 * the invoice through that index.
	 *
	 * @return string								SQL sub query (without the surrounding parenthesis), correlated on f.rowid
	 */
	protected static function getCustomerLifecycleRolesSubQuery()
	{
		$sql = 'SELECT lc.lc_recipient_roles FROM ' . MAIN_DB_PREFIX . 'einvoicing_lifecycle_msg as lc';
		$sql .= ' WHERE lc.rowid = (SELECT MAX(lcmax.rowid) FROM ' . MAIN_DB_PREFIX . 'einvoicing_lifecycle_msg as lcmax';
		$sql .= " WHERE lcmax.element_type = 'facture' AND lcmax.element_id = f.rowid)";

		return $sql;
	}

	/**
	 * Add SELECT fields
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListSelect($parameters, $object, &$action, $hookmanager)
	{
		// Compatibility with Dolibarr <= 19: the thirdparty list (sales representative) and both invoice lists
		// (user contact) can end their FROM with a comma join, and a JOIN added after it by printFieldListFrom()
		// no longer sees the alias of the main table ("Unknown column 's.rowid' in 'on clause'"). So no join is
		// added there and the same values are read by sub queries. To remove once Dolibarr 19 is no longer supported.
		if ((float) DOL_VERSION <= 19) {
			global $db;

			$elementtype = self::getExtLinkElementType(explode(':', $parameters['context']));
			if (in_array($elementtype, ['facture', 'invoice_supplier', 'societe'], true)) {
				$this->resprints .= ', (' . self::getExtLinkSubQuery($elementtype, 'rowid') . ') AS pdplink_id';
				$this->resprints .= ', (' . self::getExtLinkSubQuery($elementtype, 'provider') . ') AS pdp_provider';
			}
			if ($elementtype == 'facture') {
				$this->resprints .= ', (' . self::getExtLinkSubQuery('facture', 'syncstatus') . ') AS pdp_syncstatus';
				$this->resprints .= ', (' . self::getCustomerLifecycleRolesSubQuery() . ') AS pdp_lcrecipients';
			} elseif ($elementtype == 'invoice_supplier') {
				$this->resprints .= ', (' . self::getSupplierLifecycleStatusSubQuery() . ') AS pdp_lcstatus';
			} elseif ($elementtype == 'societe') {
				$this->resprints .= ', (SELECT defrt.routing_id FROM ' . $db->prefix() . 'einvoicing_routing as defrt';
				$this->resprints .= ' WHERE defrt.fk_soc = s.rowid';	// Same row as the join of printFieldListFrom()
				$this->resprints .= " AND defrt.routing_type = 'thirdparty' AND defrt.active = 1 AND defrt.is_default = 1 LIMIT 1) AS routing_id";
			}

			return 0;
		}

		// Invoice list
		if (in_array('invoicelist', explode(':', $parameters['context']))) {
			// The link exists as soon as the invoice does, so the access point stays empty until the invoice is transmitted
			$this->resprints .= ', ext.rowid AS pdplink_id, CASE WHEN ' . self::getTransmittedCondition('ext') . ' THEN ext.provider ELSE NULL END AS pdp_provider';
			$this->resprints .= ', ext.syncstatus AS pdp_syncstatus';
			$this->resprints .= ', (' . self::getCustomerLifecycleRolesSubQuery() . ') AS pdp_lcrecipients';
		}

		// Supplier invoice list, Product list, Soc list
		if (in_array('supplierinvoicelist', explode(':', $parameters['context']))) {
			$this->resprints .= ', ext.rowid AS pdplink_id, ext.provider AS pdp_provider';
			// Last known lifecycle status accepted by the Access Point, same source as the one shown on the invoice card
			$this->resprints .= ', (' . self::getSupplierLifecycleStatusSubQuery() . ') AS pdp_lcstatus';
		}

		if (in_array('thirdpartylist', explode(':', $parameters['context']))) {
			$this->resprints .= ', ext.rowid AS pdplink_id, ext.provider AS pdp_provider';
			$this->resprints .= ', rt.routing_id AS routing_id';
		}

		if (in_array('societelist', explode(':', $parameters['context']))) {
			$this->resprints .= ', ext.rowid AS pdplink_id, ext.provider AS pdp_provider';
			$this->resprints .= ', rt.routing_id AS routing_id';
		}

		return 0;
	}

	/**
	 * Build the condition restricting the join on einvoicing_extlinks (aliased 'ext') to a single row.
	 *
	 * An element can carry several links (one per provider, registered directly and through a partner), and
	 * every extra link would duplicate the element in the core list and in its record count. The row kept
	 * here is the one EInvoicing::fetchLastknownInvoiceStatus() keeps, so a list and a card never disagree.
	 *
	 * @param 	'facture'|'invoice_supplier'|'societe'|'product'	$elementtype	Value of einvoicing_extlinks.element_type, which also tells which list of the core is being built
	 * @return 	string															Condition to append to the ON clause of the join
	 */
	protected static function getExtLinkJoinCondition($elementtype)
	{
		return ' AND ext.rowid = (' . self::getExtLinkSubQuery($elementtype, 'rowid') . ')';
	}

	/**
	 * Build the sub query returning one column of the einvoicing_extlinks row kept for an element of a core list
	 * (see getExtLinkJoinCondition()).
	 *
	 * @param 	'facture'|'invoice_supplier'|'societe'|'product'	$elementtype	Value of einvoicing_extlinks.element_type, which also tells which list of the core is being built
	 * @param 	'rowid'|'provider'|'syncstatus'						$field			Column of einvoicing_extlinks to return
	 * @return 	string															SQL sub query (without the surrounding parenthesis)
	 */
	protected static function getExtLinkSubQuery($elementtype, $field)
	{
		global $db;

		// The 'ViaPartner' suffix tells how the provider is reached, not which provider it is.
		$providershort = preg_replace('/ViaPartner$/', '', getDolGlobalString('EINVOICING_PDP'));
		$sqlcurrentprovider = "sub.provider IN ('" . $db->escape($providershort) . "', '" . $db->escape($providershort . 'ViaPartner') . "')";

		if ($elementtype == 'facture' && $field == 'provider') {
			$sqlfield = 'CASE WHEN ' . self::getTransmittedCondition('sub') . ' THEN sub.provider ELSE NULL END';
		} else {
			$sqlfield = 'sub.' . $db->sanitize($field);
		}
		$sql = 'SELECT ' . $sqlfield . ' FROM ' . $db->prefix() . 'einvoicing_extlinks as sub';
		$sql .= " WHERE sub.element_type = '" . $db->escape($elementtype) . "'";
		if ($elementtype == 'societe') {
			$sql .= ' AND sub.element_id = s.rowid';	// Alias of the thirdparty in the thirdparty list of the core
		} elseif ($elementtype == 'product') {
			$sql .= ' AND sub.element_id = p.rowid';	// Alias of the product in the product list of the core
		} else {
			$sql .= ' AND sub.element_id = f.rowid';	// Alias of the invoice in both invoice lists of the core
		}
		$sql .= ' ORDER BY CASE WHEN ' . $sqlcurrentprovider . ' THEN 0 ELSE 1 END,';
		// fetchLastknownInvoiceStatus() keeps the LAST link read for the configured provider, but the
		// FIRST one read for another provider, so the two cases do not order the rowid the same way.
		$sql .= ' CASE WHEN ' . $sqlcurrentprovider . ' THEN -sub.rowid ELSE sub.rowid END';
		$sql .= ' LIMIT 1';

		return $sql;
	}

	/**
	 * Build the condition telling that a customer invoice was transmitted to the access point: same rule as
	 * 'transmitted' and 'everTransmitted' of EInvoicing::fetchLastknownInvoiceStatus().
	 *
	 * @param 	'ext'|'sub'		$alias		Alias of einvoicing_extlinks in the query
	 * @return 	string						SQL condition, with its surrounding parenthesis
	 */
	protected static function getTransmittedCondition($alias)
	{
		global $db;

		$nottransmitted = array_merge(
			array(EInvoicing::STATUS_UNKNOWN, EInvoicing::STATUS_NOT_GENERATED, EInvoicing::STATUS_GENERATED),
			EInvoicing::STATUS_IGNORE_CODES
		);

		// Generating a transmitted invoice again resets its status, but keeps its flow_id
		return '(' . $alias . ".flow_id <> '' OR " . $alias . '.syncstatus NOT IN (' . $db->sanitize(implode(',', $nottransmitted)) . '))';
	}

	/**
	 * Return the einvoicing_extlinks.element_type of the elements a core list shows.
	 *
	 * @param 	string[]	$contexts		Contexts of the hook
	 * @return 	string						Element type, or '' when the list is not one the module completes
	 */
	protected static function getExtLinkElementType($contexts)
	{
		$elementtypes = [
			'invoicelist' => 'facture',
			'supplierinvoicelist' => 'invoice_supplier',
			'thirdpartylist' => 'societe',
			'societelist' => 'societe',
			'productservicelist' => 'product',
		];
		foreach ($elementtypes as $context => $elementtype) {
			if (in_array($context, $contexts, true)) {
				return $elementtype;
			}
		}

		return '';
	}

	/**
	 * Add FROM / JOIN
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListFrom($parameters, $object, &$action, $hookmanager)
	{
		global $db;

		// Dolibarr <= 19: no join, see printFieldListSelect()
		if ((float) DOL_VERSION <= 19) {
			return 0;
		}

		// Supplier invoice list, Product list, Soc list
		$contexts = explode(':', $parameters['context']);

		if (array_intersect($contexts, ['invoicelist', 'supplierinvoicelist', 'thirdpartylist', 'productservicelist', 'societelist'])) {
			if (in_array('thirdpartylist', $contexts, true)) {
				$this->resprints .= ' LEFT JOIN ' . $db->prefix() . "einvoicing_extlinks as ext ON ext.element_id = s.rowid AND ext.element_type = 'societe'" . self::getExtLinkJoinCondition('societe');
				$this->resprints .= ' LEFT JOIN ' . $db->prefix() . "einvoicing_routing rt ON rt.fk_soc = s.rowid";
				// A thirdparty can hold several routing rows, so joining on fk_soc alone repeats it in the list.
				// Keep the active default routing of type 'thirdparty', the row the card and
				// EInvoicing::fetchDefaultRouting() show. Stays empty, never filtering, when there is none.
				$this->resprints .= " AND rt.routing_type = 'thirdparty' AND rt.active = 1 AND rt.is_default = 1";
			}

			if (in_array('invoicelist', explode(':', $parameters['context']))) {
				$this->resprints .= " LEFT JOIN " . $db->prefix() . "einvoicing_extlinks as ext ON ext.element_id = f.rowid AND ext.element_type = 'facture'" . self::getExtLinkJoinCondition('facture');
			}

			if (in_array('supplierinvoicelist', $contexts, true)) {
				$this->resprints .= ' LEFT JOIN ' . $db->prefix() . "einvoicing_extlinks as ext ON ext.element_id = f.rowid AND ext.element_type = 'invoice_supplier'" . self::getExtLinkJoinCondition('invoice_supplier');
			}

			if (in_array('productservicelist', $contexts, true)) {
				$this->resprints .= ' LEFT JOIN ' . $db->prefix() . "einvoicing_extlinks as ext ON ext.element_id = p.rowid AND ext.element_type = 'product'" . self::getExtLinkJoinCondition('product');
			}
		}

		return 0;
	}

	/**
	 * Add WHERE (search filters)
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListWhere($parameters, $object, &$action, $hookmanager)
	{
		global $db;

		$contexts = explode(':', $parameters['context']);

		if (array_intersect($contexts, ['invoicelist', 'supplierinvoicelist', 'thirdpartylist', 'productservicelist', 'societelist'])) {
			// The 'search_pdplinked' select option is built from the provider name with any trailing
			// 'ViaPartner' stripped (see printFieldListOption()), and that is also what document.provider
			// gets stored as (see e.g. SuperPDPProvider::providershort). Comparing against the raw
			// EINVOICING_PDP config value here would never match for a *ViaPartner provider, silently
			// turning this filter into a no-op.
			$tmpeinvoicingpartner = preg_replace('/ViaPartner/i', '', getDolGlobalString('EINVOICING_PDP'));
			if (GETPOST('search_pdplinked', 'alpha') !== '' && GETPOST('search_pdplinked', 'alpha') == $tmpeinvoicingpartner) {
				if ((float) DOL_VERSION <= 19) {	// No join, see printFieldListSelect()
					$this->resprints .= ' AND (' . self::getExtLinkSubQuery(self::getExtLinkElementType($contexts), 'provider') . ") = '" . $db->escape($tmpeinvoicingpartner) . "'";
				} else {
					$this->resprints .= " AND ext.provider = '" . $db->escape($tmpeinvoicingpartner) . "'";
					if (in_array('invoicelist', $contexts, true)) {	// Same rule as the column, see printFieldListSelect()
						$this->resprints .= ' AND ' . self::getTransmittedCondition('ext');
					}
				}
			}
		}

		// The routing identifier is a column of einvoicing_routing, joined by printFieldListFrom() into the
		// thirdparty list only, never on the 'ext' alias (einvoicing_extlinks). Filter on a subquery of its
		// own, not on the joined row: a thirdparty can hold several routing identifiers while the list shows
		// only one, so a condition on the joined row would answer 'no result' for all the others.
		if (in_array('thirdpartylist', $contexts, true) && GETPOST('search_routing_id', 'alpha') !== '') {
			$this->resprints .= ' AND EXISTS (SELECT 1 FROM ' . $db->prefix() . 'einvoicing_routing as subrt';
			$this->resprints .= ' WHERE subrt.fk_soc = s.rowid';	// Alias of the thirdparty in the thirdparty list of the core
			$this->resprints .= " AND subrt.routing_type = 'thirdparty' AND subrt.active = 1";
			$this->resprints .= natural_search('subrt.routing_id', GETPOST('search_routing_id', 'alpha'));
			$this->resprints .= ")";
		}

		if (in_array('invoicelist', $contexts) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			if (GETPOST('search_pdp_syncstatus', 'alpha') !== '' && GETPOST('search_pdp_syncstatus', 'alpha') != -2) {
				if ((float) DOL_VERSION <= 19) {	// No join, see printFieldListSelect()
					$this->resprints .= ' AND (' . self::getExtLinkSubQuery('facture', 'syncstatus') . ') = ' . ((int) GETPOST('search_pdp_syncstatus'));
				} else {
					$this->resprints .= ' AND ext.syncstatus = ' . ((int) GETPOST('search_pdp_syncstatus'));
				}
			}
		}

		if (in_array('supplierinvoicelist', $contexts) && !einvoicingReceptionDisabled() && GETPOST('search_pdp_lcstatus', 'alpha') !== '' && GETPOST('search_pdp_lcstatus', 'alpha') != -2) {
			$this->resprints .= ' AND (' . self::getSupplierLifecycleStatusSubQuery() . ') = ' . GETPOSTINT('search_pdp_lcstatus');
		}

		// Supplier invoice lines to bind to accountancy : always exclude invoices abandoned
		// because their refusal was confirmed by the e-invoicing platform (PDP/PA), they must
		// never be transferred to accountancy.
		if (in_array('accountancysupplierlist', $contexts)) {
			require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
			dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');

			$this->resprints .= ' AND NOT (f.fk_statut = ' . ((int) FactureFournisseur::STATUS_ABANDONED)
				. " AND f.close_code = '" . $db->escape(SupplierInvoiceHelper::CLOSECODE_PDPREFUSED) . "')";
		}

		return 0;
	}


	/**
	 * Add GROUP BY fields
	 * Mandatory for the fields added by printFieldListSelect() on lists that build a GROUP BY clause,
	 * otherwise MySQL rejects the query with sql_mode=only_full_group_by (error 1055).
	 * Only supplierinvoicelist is concerned: thirdpartylist/societelist call the hook without any
	 * GROUP BY clause, and productservicelist selects no column from the joined table.
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListGroupBy($parameters, $object, &$action, $hookmanager)
	{
		// Dolibarr <= 19: no join, so no column of it, see printFieldListSelect()
		if ((float) DOL_VERSION > 19 && in_array('supplierinvoicelist', explode(':', $parameters['context']), true)) {
			$this->resprints .= ', ext.rowid, ext.provider';
		}

		return 0;
	}

	/**
	 * Filter options
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListOption($parameters, $object, &$action, $hookmanager)
	{
		global $form, $db;

		if (in_array('invoicelist', explode(':', $parameters['context'])) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			$einvoicing = new EInvoicing($db);
			$checkConfig = $einvoicing->checkModulePrerequisites();
			if ($checkConfig < 0) {
				dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
				return 0;
			}

			$tmpeinvoicingpartner = preg_replace('/ViaPartner/i', '', getDolGlobalString('EINVOICING_PDP'));
			$listofoptions = array(
				$tmpeinvoicingpartner => $tmpeinvoicingpartner,
			);

			// AP platform
			if (empty($parameters['arrayfields']['pdp_provider']) || !empty($parameters['arrayfields']['pdp_provider']['checked'])) {
				print '<td class="liste_titre">';
				print $form->selectarray(
					'search_pdplinked',
					$listofoptions,
					GETPOST('search_pdplinked', 'alpha'),
					-2,
					0,
					0,
					'',
					0,
					0,
					0,
					'',
					'width100 '
				);
				print '</td>';
			}

			// E-invoice file: no filter, but the cell keeps the filters under their own column
			if (!empty($parameters['arrayfields']['einvoicegenerated']['checked'])) {
				print '<td class="liste_titre"></td>';
			}

			// E-invoice status
			if (empty($parameters['arrayfields']['pdp_syncstatus']) || !empty($parameters['arrayfields']['pdp_syncstatus']['checked'])) {
				print '<td class="liste_titre pdp_syncstatus">';
				$listofoptions = $einvoicing->getEinvoiceStatusOptions(0, 0, 0, 0, 1, 0, 1);

				// Remove option related to E-invoice generation status
				//unset($listofoptions[$einvoicing::STATUS_NOT_GENERATED]);
				//unset($listofoptions[$einvoicing::STATUS_GENERATED]);

				// Remove unknown status because "unknown" means there is no status set so we can't search on it.
				//if (in_array($action, array('add', 'create', 'edit', 'save'))) {
				unset($listofoptions[$einvoicing::STATUS_UNKNOWN]);
				//}

				// Einvoice status
				print $form->selectarray(
					'search_pdp_syncstatus',
					$listofoptions,
					GETPOST('search_pdp_syncstatus', 'alpha'),
					-2,
					0,
					0,
					'',
					0,
					0,
					0,
					'',
					'width100 '
				);
				print '</td>';
			}
		}

		// Supplier invoice list, Product list, Soc list
		if (in_array('supplierinvoicelist', explode(':', $parameters['context'])) && !einvoicingReceptionDisabled()) {
			$tmpeinvoicingpartner = preg_replace('/ViaPartner/i', '', getDolGlobalString('EINVOICING_PDP'));
			$listofoptions = array(
				$tmpeinvoicingpartner => $tmpeinvoicingpartner,
			);

			// AP platform
			if (empty($parameters['arrayfields']['pdp_provider']) || !empty($parameters['arrayfields']['pdp_provider']['checked'])) {
				print '<td class="liste_titre">';
				print $form->selectarray(
					'search_pdplinked',
					$listofoptions,
					GETPOST('search_pdplinked', 'alpha'),
					-2,
					0,
					0,
					'',
					0,
					0,
					0,
					'',
					'width100 '
				);
				print '</td>';
			}

			// E-invoice status of the supplier invoice into the Access Point system
			if (empty($parameters['arrayfields']['pdp_lcstatus']) || !empty($parameters['arrayfields']['pdp_lcstatus']['checked'])) {
				$einvoicing = new EInvoicing($db);
				print '<td class="liste_titre pdp_lcstatus">';
				print $form->selectarray(
					'search_pdp_lcstatus',
					$einvoicing->getEinvoiceStatusOptions(0, 1),
					GETPOST('search_pdp_lcstatus', 'alpha'),
					-2,
					0,
					0,
					'',
					0,
					0,
					0,
					'',
					'width100 '
				);
				print '</td>';
			}
		}


		if (in_array('thirdpartylist', explode(':', $parameters['context'])) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			// 'routing_id' is the field addFieldsToList() declares for that list; 'einvoicegenerated' is the
			// one of the invoice list, so the column of the thirdparty list never followed its own checkbox
			if (!empty($parameters['arrayfields']['routing_id']['checked'])) {
				print '<td class="liste_titre">';
				print '<input type="text" name="search_routing_id" value="' . dolPrintHTMLForAttribute(GETPOST('search_routing_id', 'alpha')) . '" class="minwidth50 maxwidth100">';
				print '</td>';
			}
		}

		// @phan-suppress-next-line PhanPluginEmptyStatementIf
		if (in_array('productlist', explode(':', $parameters['context'])) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI'))) {
			// None yet
		}

		return 0;
	}


	/**
	 * Column titles
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListTitle($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs;

		$contexts = explode(':', $parameters['context']);

		if (in_array('invoicelist', $contexts) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			$einvoicing = new EInvoicing($db);
			$checkConfig = $einvoicing->checkModulePrerequisites();
			if ($checkConfig < 0) {
				dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
				return 0;
			}

			if (empty($parameters['arrayfields']['pdp_provider']) || !empty($parameters['arrayfields']['pdp_provider']['checked'])) {
				print_liste_field_titre($langs->transnoentitiesnoconv('einvoicingSourceTitle'));
			}

			// Einvoice generated or not
			if (!empty($parameters['arrayfields']['einvoicegenerated']['checked'])) {
				print_liste_field_titre($langs->transnoentitiesnoconv('EInvoiceFile'), '', '', '', $parameters['param'] ?? '', '', $parameters['sortfield'] ?? '', $parameters['sortorder'] ?? '', 'center ');
			}

			// syncstatus
			if (empty($parameters['arrayfields']['pdp_syncstatus']) || !empty($parameters['arrayfields']['pdp_syncstatus']['checked'])) {
				print_liste_field_titre($langs->transnoentitiesnoconv('PDPSyncStatus'), '', '', '', $parameters['param'] ?? '', '', $parameters['sortfield'] ?? '', $parameters['sortorder'] ?? '', 'center ');
			}
		}

		// Supplier invoice list, Product list, Soc list
		if (in_array('supplierinvoicelist', $contexts) && !einvoicingReceptionDisabled()) {
			if (empty($parameters['arrayfields']['pdp_provider']) || !empty($parameters['arrayfields']['pdp_provider']['checked'])) {
				print_liste_field_titre($langs->transnoentitiesnoconv('einvoicingSourceTitle'));
			}
			if (empty($parameters['arrayfields']['pdp_lcstatus']) || !empty($parameters['arrayfields']['pdp_lcstatus']['checked'])) {
				print_liste_field_titre($langs->transnoentitiesnoconv('einvoicingInvoiceStatus'), '', '', '', $parameters['param'] ?? '', '', '', '', 'center ');
			}
		}

		if (in_array('thirdpartylist', $contexts) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			if (!empty($parameters['arrayfields']['routing_id']['checked'])) {
				print_liste_field_titre($langs->transnoentitiesnoconv('einvoicingThirdPartyRoutingTitle'));
			}
		}

		// @phan-suppress-next-line PhanPluginEmptyStatementIf
		if (in_array('productlist', $contexts) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || !getDolGlobalString('EINVOICING_DISABLE_SYNC_AP_TO_DOLI'))) {
			// None yet
		}

		return 0;
	}


	/**
	 * Row values
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function printFieldListValue($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs;

		$contexts = explode(':', $parameters['context']);

		// The blocks below count their cells into the caller's column counter, which sizes the list footer,
		// and a hook is not guaranteed to receive it already built. Only create the key when it is missing:
		// the caller passes it by reference (list.php builds 'totalarray' => &$totalarray), so replacing an
		// existing one would write through that reference and reset the count already accumulated.
		if (!array_key_exists('totalarray', $parameters)) {
			$parameters['totalarray'] = array('nbfield' => 0);
		} elseif (!array_key_exists('nbfield', $parameters['totalarray'])) {
			$parameters['totalarray']['nbfield'] = 0;
		}

		if (in_array('invoicelist', $contexts) && (!getDolGlobalString('EINVOICING_DISABLE_SYNC_DOLI_TO_AP') || getDolGlobalString('EINVOICING_ONLY_GENERATE'))) {
			$einvoicing = new EInvoicing($db);
			$checkConfig = $einvoicing->checkModulePrerequisites();
			if ($checkConfig < 0) {
				dol_syslog(__METHOD__ . "EINVOICING Module is not correctly configured.");
				return 0;
			}

			$obj = $parameters['obj'];

			if (empty($parameters['arrayfields']['pdp_provider']) || !empty($parameters['arrayfields']['pdp_provider']['checked'])) {
				print '<td class="tdoverflowmax100">';
				if ($obj->pdplink_id) {
					print dolPrintHTML($obj->pdp_provider);
				}
				print '</td>';
				if (isset($parameters['i']) && empty($parameters['i'])) {
					$parameters['totalarray']['nbfield']++;
				}
			}

			// E-invoice generation status
			if (!empty($parameters['arrayfields']['einvoicegenerated']['checked'])) {
				$tmparray = $einvoicing->fetchLastknownInvoiceStatus($obj->id, $obj->ref);
				$einvoiceGenerated = $tmparray['file'];
				print '<td class="center tdoverflowmax100">';
				if ($einvoiceGenerated) {
					print '<i class="fas fa-check-circle" style="color:green;" title="' . $langs->trans('EInvoiceGenerated') . '"></i>';
				}
				print '</td>';
				if (isset($parameters['i']) && empty($parameters['i'])) {
					$parameters['totalarray']['nbfield']++;
				}
			}

			// E-invoice sync status
			if (empty($parameters['arrayfields']['pdp_syncstatus']) || !empty($parameters['arrayfields']['pdp_syncstatus']['checked'])) {
				$currentStatusDetails = $obj->pdp_syncstatus ? $einvoicing->getStatusLabel($obj->pdp_syncstatus, 'facture', $obj->pdp_lcrecipients ?? '') : '';
				print '<td class="center tdoverflowmax100" title="' . dolPrintHTMLForAttribute($currentStatusDetails) . '">';
				print $obj->pdp_syncstatus ? $einvoicing->getStatusBadge($obj->pdp_syncstatus, 'facture', $obj->pdp_lcrecipients ?? '') : '';
				print '</td>';
				if (isset($parameters['i']) && empty($parameters['i'])) {
					$parameters['totalarray']['nbfield']++;
				}
			}
		}

		// Supplier invoice list, Product list, Soc list
		if (in_array('supplierinvoicelist', $contexts) && !einvoicingReceptionDisabled()) {
			$obj = $parameters['obj'];

			if (empty($parameters['arrayfields']['pdp_provider']) || !empty($parameters['arrayfields']['pdp_provider']['checked'])) {
				print '<td class="tdoverflowmax100">';
				if ($obj->pdplink_id) {
					print dolPrintHTML($obj->pdp_provider);
				}
				print '</td>';
				if (isset($parameters['i']) && empty($parameters['i'])) {
					$parameters['totalarray']['nbfield']++;
				}
			}

			// E-invoice status of the supplier invoice into the Access Point system
			if (empty($parameters['arrayfields']['pdp_lcstatus']) || !empty($parameters['arrayfields']['pdp_lcstatus']['checked'])) {
				$einvoicing = new EInvoicing($db);
				$currentStatusDetails = $obj->pdp_lcstatus ? $einvoicing->getStatusLabel((int) $obj->pdp_lcstatus, 'invoice_supplier') : '-';
				print '<td class="center tdoverflowmax100" title="' . dolPrintHTMLForAttribute($currentStatusDetails) . '">';
				print $obj->pdp_lcstatus ? $einvoicing->getStatusBadge((int) $obj->pdp_lcstatus, 'invoice_supplier') : '-';
				print '</td>';
				if (isset($parameters['i']) && empty($parameters['i'])) {
					$parameters['totalarray']['nbfield']++;
				}
			}
		}

		if (in_array('thirdpartylist', explode(':', $parameters['context']), true)) {
			if (!empty($parameters['arrayfields']['routing_id']['checked'])) {
				$obj = $parameters['obj'];

				print '<td class="tdoverflowmax125">';
				print dolPrintHTML($obj->routing_id);
				print '</td>';
				if (isset($parameters['i']) && empty($parameters['i'])) {
					$parameters['totalarray']['nbfield']++;
				}
			}
		}

		return 0;
	}


	/**
	 * isEditable
	 *
	 * @param array<string,mixed> 	$parameters		Array of parameters
	 * @param CommonObject			$object			Object invoice
	 * @param string		 		$action			Code action
	 * @param HookManager			$hookmanager	Hookmanager
	 * @return int									Result
	 */
	public function isEditable($parameters, $object, &$action, $hookmanager)
	{
		global $langs, $db;

		// Only target customer invoices
		if (!in_array($object->element, ['facture'])) {
			return 0;
		}

		$einvoicing = new EInvoicing($db);
		$currentStatusDetails = $einvoicing->fetchLastknownInvoiceStatus($object->id, $object->ref);

		// Block modification if invoice is already transmitted to PDP
		if ($currentStatusDetails['transmitted'] == 1) {
			$langs->load("einvoicing@einvoicing");

			$this->results = [
				'result' => -100, 	// Custom error code. Must be higher that core reserve code between -1...-50
				'error'  => $langs->trans('InvoiceLinkedToPdpCannotBeModified')
			];

			return 1;
		}

		return 0;
	}

	/**
	 * Called by Societe::mergeCompany() when two thirdparties are merged, so the e-invoicing
	 * routing IDs registered on the absorbed thirdparty (llx_einvoicing_routing.fk_soc) are not
	 * silently orphaned and lost on the surviving one.
	 *
	 * @param array{soc_origin:int,soc_dest:int} 	$parameters		Array of parameters (soc_origin = absorbed thirdparty id, soc_dest = surviving thirdparty id)
	 * @param CommonObject							$object			Destination thirdparty object
	 * @param string								$action			Code action
	 * @param HookManager							$hookmanager	Hookmanager
	 * @return int									0 on success/nothing to do, -1 on error (sets $this->error/$this->errors)
	 */
	public function replaceThirdparty($parameters, $object, &$action, $hookmanager)
	{
		global $db;

		$socOrigin = (int) ($parameters['soc_origin'] ?? 0);
		$socDest = (int) ($parameters['soc_dest'] ?? 0);

		if ($socOrigin <= 0 || $socDest <= 0) {
			return 0;
		}

		$sql = "UPDATE " . $db->prefix() . "einvoicing_routing";
		$sql .= " SET fk_soc = " . (int) $socDest;
		$sql .= " WHERE fk_soc = " . (int) $socOrigin;

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__ . " Failed to reassign einvoicing_routing.fk_soc from " . $socOrigin . " to " . $socDest . ": " . $db->lasterror(), LOG_ERR);
			$this->error = $db->lasterror();
			$this->errors[] = $this->error;
			return -1;
		}

		return 0;
	}

	/**
	 * Move the physical files of a supplier invoice from one entity's directory to another,
	 * and update the ecm_files index accordingly.
	 *
	 * Uses dol_move() for each file so that the ecm_files index (filepath, filename, ref hash)
	 * is updated by Dolibarr core. A final SQL UPDATE corrects the entity column, which
	 * dol_move() does not change on an existing record.
	 *
	 * @param CommonObject $object     The supplier invoice object
	 * @param int          $oldEntity  Source entity ID
	 * @param int          $newEntity  Target entity ID
	 * @return int                      1 on success, -1 on error
	 */
	private function moveSupplierInvoiceFilesToEntity($object, $oldEntity, $newEntity)
	{
		global $conf, $db;

		$folderPart = get_exdir($object->id, 2, 0, 0, $object, 'invoice_supplier');
		$ref = dol_sanitizeFileName($object->ref);

		// Source directory (old entity) - dir_output already points to the current (old) entity's root
		$sourceDir = $conf->fournisseur->facture->dir_output . '/' . $folderPart . $ref;

		// Target directory (new entity) - build manually since multidir_output only has the current entity
		$targetRoot = DOL_DATA_ROOT;
		if (isModEnabled('multicompany') && $newEntity > 1) {
			$targetRoot .= '/' . $newEntity;
		}
		$targetDir = $targetRoot . '/fournisseur/facture/' . $folderPart . $ref;

		// If source directory does not exist, there is nothing to move
		if (!is_dir($sourceDir)) {
			return 1;
		}

		// Create the target directory structure if needed
		if (!is_dir($targetDir)) {
			if (!dol_mkdir($targetDir, DOL_DATA_ROOT)) {
				dol_syslog(__METHOD__ . " Failed to create target directory: " . $targetDir, LOG_ERR);
				return -1;
			}
		}

		// List all files recursively (including subdirectories like thumbs/)
		$fileList = dol_dir_list($sourceDir, 'files', 1);

		$moveError = 0;
		foreach ($fileList as $fileEntry) {
			$relativePath = substr($fileEntry['fullname'], strlen($sourceDir) + 1);
			$destFile = $targetDir . '/' . $relativePath;

			// Ensure the target subdirectory exists (for files inside subdirectories)
			$destParent = dirname($destFile);
			if (!is_dir($destParent)) {
				dol_mkdir($destParent, DOL_DATA_ROOT);
			}

			// dol_move handles the physical move and updates ecm_files (filepath, filename, ref hash)
			$result = dol_move($fileEntry['fullname'], $destFile, '0', 1, 0, 1);
			if (!$result) {
				dol_syslog(__METHOD__ . " Failed to move file " . $fileEntry['fullname'] . " to " . $destFile, LOG_ERR);
				$moveError++;
			}
		}

		if ($moveError > 0) {
			return -1;
		}

		// Remove now-empty source directory tree
		dol_delete_dir_recursive($sourceDir);

		// dol_move updated filepath/filename in ecm_files but kept the old entity.
		// Fix the entity column for all records of this invoice.
		$sql = "UPDATE " . $db->prefix() . "ecm_files";
		$sql .= " SET entity = " . ((int) $newEntity);
		$sql .= " WHERE src_object_type = '" . $db->escape($object->table_element) . "' AND src_object_id = " . ((int) $object->id);

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__ . " Failed to update ecm_files entity: " . $db->lasterror(), LOG_ERR);
			return -1;
		}

		return 1;
	}

	/**
	 * Add a link to the read-only XML viewer on the line of the e-invoice file, in the document list
	 * of an invoice card (issue #687).
	 *
	 * The core offers no preview there: dolIsAllowedForPreview() white-lists mime subtypes that hold
	 * neither xml nor the Factur-X pdf. This hook runs once per file line, which is where the link goes.
	 *
	 * @param array{colspan:int,socid:int|string,id:int|string,modulepart:string,relativepath:string}	$parameters		Array of parameters
	 * @param array<string,mixed>																		$object			The file of the line being rendered
	 * @param string																					$action			Code action
	 * @param HookManager																				$hookmanager	Hookmanager
	 * @return int																										0 in all cases (the line is completed, never replaced)
	 */
	public function formBuilddocLineOptions($parameters, $object, &$action, $hookmanager)
	{
		global $langs, $user;

		$this->resprints = '';

		$modulepart = (string) ($parameters['modulepart'] ?? '');
		$invoiceid = (int) ($parameters['id'] ?? 0);
		$relativepath = (string) ($parameters['relativepath'] ?? '');
		if ($invoiceid <= 0 || strpos($relativepath, '/') === false) {
			return 0;
		}

		// Only the line of the XML. The PDF of the core, and the Factur-X one, are previewed by the core
		// itself and have nothing to gain here. The line is recognised by the name the module gives the
		// file it writes, which costs nothing: the viewer resolves the path of the file on its own, and
		// prints nothing if it does not find it.
		$matches = array();
		if ($modulepart == 'facture') {
			// Sent to a customer: <ref>/<ref>_cii.xml, the name EInvoicing::getEInvoiceXmlFilePath() builds
			if (!$user->hasRight('facture', 'lire') || substr($relativepath, -8) !== '_cii.xml') {
				return 0;
			}
			$urlparam = '';
		} elseif ($modulepart == 'facture_fournisseur') {
			// Received from a supplier: <ref>-<ref supplier>_einvoice.xml, and _original.xml on option, the
			// names CIIProtocol::saveEInvoiceFileToSupplierInvoiceAttachment() gives the files it saves
			if (!$user->hasRight('fournisseur', 'facture', 'lire') || !preg_match('/_(einvoice|original)\.xml$/', $relativepath, $matches)) {
				return 0;
			}
			$urlparam = '&element=supplier&format='.$matches[1];
		} else {
			return 0;
		}

		$langs->load("einvoicing@einvoicing");

		// The 'documentpreview' class is what the core binds (lib_foot.js.php) to its own preview dialog:
		// it reads href, mime and data-title and frames the answer, so the XML opens where a PDF opens,
		// instead of in a page of its own. Without javascript the href is simply followed, and the same
		// page answers as a full page. The file name keeps the download link the core gives it.
		$url = dol_buildpath('/einvoicing/xmlpreview.php', 1).'?id='.$invoiceid.$urlparam.'&mode=raw';

		$anchorid = 'einvoicingxmlpreview'.$invoiceid.(empty($matches[1]) ? '' : $matches[1]);
		$this->resprints = '<td class="right nowraponall">';
		$this->resprints .= $this->einvoiceXmlPreviewAnchor($url, $anchorid);

		// The core closes the cell holding the file name before this hook is executed, so the only place
		// the hook can write is a cell of its own at the end of the line. The picto belongs next to the
		// ones the core puts on the previewable files, so it is moved into that first cell, and the cell
		// this hook had to open is dropped, leaving the line with the columns it had. Without javascript
		// nothing moves: the picto stays at the end of the line and still opens the file.
		$this->resprints .= '<script nonce="'.getNonce().'" type="text/javascript">
			jQuery(function() {
				var picto = document.getElementById("'.$anchorid.'");
				if (!picto || !picto.parentNode || !picto.parentNode.parentNode) {
					return;
				}
				var cell = picto.parentNode;
				var line = cell.parentNode;
				// Same class the core gives the name of a file that carries a picto, so the picto lands
				// in the same column as the ones of the lines that already had one
				var name = line.cells[0].querySelector("span.spanoverflow");
				if (name) {
					name.className += " widthcentpercentminusx valignmiddle";
				}
				line.cells[0].appendChild(picto);
				line.removeChild(cell);
			});
			</script>';
		$this->resprints .= '</td>';

		return 0;
	}

	/**
	 * The preview picto of the XML, with the markup FormFile::showPreview() gives its own.
	 *
	 * The 'documentpreview' class is what the core binds (lib_foot.js.php) to its preview dialog: it
	 * reads href, mime and data-title and frames the answer, so the XML opens where a PDF opens.
	 * Without javascript the href is simply followed, and the same page answers as a full page.
	 *
	 * @param  string $url      Address of the viewer for this invoice
	 * @param  string $anchorid Identifier of the anchor, so a script can find it again
	 * @return string           The anchor, ready to print
	 */
	private function einvoiceXmlPreviewAnchor($url, $anchorid)
	{
		global $langs;

		$out = '<a id="'.$anchorid.'" class="pictopreview documentpreview" href="'.$url.'" mime="text/html"';
		$out .= ' data-title="'.dol_escape_htmltag($langs->trans("EInvoiceXmlPreviewTitle")).'"';
		$out .= ' target="_blank" rel="noopener noreferrer"';
		$out .= ' title="'.dol_escape_htmltag($langs->trans("EInvoicePreviewXml")).'">';
		$out .= '<span class="fas fa-search-plus pictofixedwidth" style=" color: #808080;"></span>';
		$out .= '</a>';

		return $out;
	}

	/**
	 * Put the same preview picto on the XML of the "Documents" tab, which has no line hook of its own.
	 *
	 * That tab is drawn by FormFile::list_of_documents(), whose only hook, showFilesList, replaces the
	 * whole list instead of completing a line - and returns an int, so it cannot even hand HTML back.
	 * The picto is therefore placed from the footer, which runs before the core binds
	 * 'documentpreview' on ready: the anchor is in the DOM by then and is bound like a native one.
	 *
	 * @param  array<string,mixed>	$parameters		Array of parameters
	 * @param  CommonObject|null	$object			The object the page shows
	 * @param  string				$action			Code action
	 * @param  HookManager			$hookmanager	Hookmanager
	 * @return int									0 in all cases, the page is only completed
	 */
	public function printCommonFooter($parameters, $object, &$action, $hookmanager)
	{
		global $langs, $user;

		$this->resprints = '';

		// The name of each file the module writes, and what the viewer needs to read that one back
		$contexts = is_array($hookmanager->contextarray) ? $hookmanager->contextarray : array();
		if (in_array('invoicesuppliercarddocument', $contexts, true)) {
			if (!$user->hasRight('fournisseur', 'facture', 'lire')) {
				return 0;
			}
			$targets = array();
			foreach (array('einvoice', 'original') as $format) {
				$targets['_'.$format.'.xml'] = array('&element=supplier&format='.$format, $format);
			}
		} elseif (in_array('invoicedocument', $contexts, true)) {
			if (!$user->hasRight('facture', 'lire')) {
				return 0;
			}
			$targets = array('_cii.xml' => array('', ''));
		} else {
			return 0;
		}

		$invoiceid = (is_object($object) && !empty($object->id)) ? (int) $object->id : GETPOSTINT('id');
		if ($invoiceid <= 0) {
			return 0;
		}

		$langs->load("einvoicing@einvoicing");

		// Printed, not returned: printCommonFooter() of the core never prints the resPrint of this hook,
		// it only reads its return value to decide whether to print its own block.
		// The line is found on the name of the file the module writes, the one the viewer reads back.
		// Nothing is inserted when that file is not listed, so a tab without an XML is left untouched.
		foreach ($targets as $suffix => $target) {
			$url = dol_buildpath('/einvoicing/xmlpreview.php', 1).'?id='.$invoiceid.$target[0].'&mode=raw';
			$anchorid = 'einvoicingxmlpreview'.$invoiceid.$target[1];
			$anchor = $this->einvoiceXmlPreviewAnchor($url, $anchorid);

			print '<script nonce="'.getNonce().'" type="text/javascript">
			(function() {
				var links = document.querySelectorAll(\'table a[href*="'.dol_escape_js($suffix).'"]\');
				if (!links.length || document.getElementById("'.$anchorid.'")) {
					return;
				}
				var name = links[0].parentNode;
				if (!name) {
					return;
				}
				name.insertAdjacentHTML("beforeend", '.json_encode($anchor).');
			})();
			</script>'."\n";
		}

		return 0;
	}

	/**
	 * Add the state of the scheduled synchronization to the open elements dashboard of the home page
	 * (issue #1142). It counts as one late element while the job failed or no longer runs. Hidden when
	 * the synchronization is not scheduled: module Scheduled jobs off, job disabled or not found.
	 *
	 * @param	array<string,mixed>	$parameters		Hook parameters
	 * @param	object				$object			Unused
	 * @param	string				$action			Unused
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									0 in all cases, the dashboard is only completed
	 */
	public function addOpenElementsDashboardLine($parameters, $object, &$action, $hookmanager)
	{
		global $db, $langs, $user;

		if (!$user->hasRight('einvoicing', 'read')) {
			return 0;
		}

		include_once DOL_DOCUMENT_ROOT.'/core/class/workboardresponse.class.php';	// @phpstan-ignore includeOnce.fileNotFound (PHPStan takes DOL_DOCUMENT_ROOT from install/inc.php of the core, where it is '..')
		$langs->load("einvoicing@einvoicing");

		$code = einvoicingSyncJobState(einvoicingSyncJobHealth($db));
		if (in_array($code, array('notfound', 'disabled'), true)) {
			return 0;
		}
		$problem = in_array($code, array('stuck', 'failed', 'late'), true);

		$board = new WorkboardResponse();
		$board->label = $langs->trans("EInvoicingSyncJobBoard", einvoicingSyncJobStateLabel($code));
		$board->url = dol_buildpath('/einvoicing/einvoicingindex.php', 1);
		$board->img = img_object('', 'einvoicing@einvoicing');
		$board->nbtodo = $problem ? 1 : 0;
		$board->nbtodolate = $problem ? 1 : 0;

		$this->results = array('einvoicing_sync' => $board);

		return 0;
	}

	/**
	 * Put the line of addOpenElementsDashboardLine() in the Invoices card of the core, so it takes the look
	 * of the core instead of a card of its own
	 *
	 * @param	array<string,mixed>	$parameters		Hook parameters
	 * @param	object				$object			Unused
	 * @param	string				$action			Unused
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int									0 in all cases
	 */
	public function addOpenElementsDashboardGroup($parameters, $object, &$action, $hookmanager)
	{
		// The core merges the returned groups over its own: the group is returned whole, the line added to it
		if (empty($parameters['dashboardgroup']['facture']['stats']) || !is_array($parameters['dashboardgroup']['facture']['stats'])) {
			return 0;
		}
		$group = $parameters['dashboardgroup']['facture'];
		$group['stats'][] = 'einvoicing_sync';
		$this->results = array('facture' => $group);

		return 0;
	}
}
