<?php
/* Copyright (C) 2026 ATM Consulting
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
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/SupplierInvoiceHelperTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the "supplier invoice refused by the e-invoicing platform"
 *                  business rule (issue #286): SupplierInvoiceHelper::abandonRefusedSupplierInvoice(),
 *                  SupplierInvoiceHelper::onOutboundStatusMessageValidated() and their dispatch from
 *                  EInvoicing::updateStatusMessageValidation().
 *                  Also covers SupplierInvoiceHelper::findIdByRef() and refEmbedsReference().
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db;

// This module is deployed by symlinking this repository into htdocs/custom/einvoicing. Some test runners
// resolve the real (non-symlinked) path of this file before including it, which breaks a fixed
// "../../htdocs/master.inc.php" relative path. DOLIBARR_HTDOCS let's the developer/CI point explicitly at
// the Dolibarr instance to test against; otherwise we fall back to the standard relative path.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/utils/SupplierInvoiceHelper.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

if (empty($user->id)) {
	print "Load permissions for admin user nb 1\n";
	$user->fetch(1);
	// User::loadRights() only exists from Dolibarr 19 on, older versions name it getrights()
	if (method_exists($user, 'loadRights')) {
		$user->loadRights();
	} else {
		$user->getrights();
	}
}
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class SupplierInvoiceHelperTest extends CommonClassTest
{
	/**
	 * Several fixtures of this class validate a supplier invoice, and validating one that came from the
	 * platform now answers its vendor with the "Approved" (205) status - a real call to the Access Point
	 * configured on the instance the suite runs against. None of those tests is about that status, so it
	 * is switched off here; the tests that ARE about it turn it back on explicitly.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		global $conf, $db;

		parent::setUp();

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '0';
		// findIdByRef() is exact by default; the tests that are about the tolerant fallback turn it on
		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MATCH = '0';
		unset($conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MIN_LENGTH);
		// A provider has to be set for storeStatusMessage() to record anything, and the statuses
		// offered on a received invoice are read from a history that starts empty.
		$conf->global->EINVOICING_PDP = 'SUPERPDP';
		$db->query("DELETE FROM " . $db->prefix() . "einvoicing_lifecycle_msg WHERE element_id = " . (int) self::TEST_ELEMENT_ID);
	}

	/**
	 * Create a draft specimen supplier invoice. ref_supplier is made unique per call: several
	 * test methods each create their own specimen inside the same class-wide transaction (see
	 * CommonClassTest::setUpBeforeClass()), and FactureFournisseur::initAsSpecimen() otherwise
	 * always sets the same fixed ref_supplier, which collides with the unique key on a second call.
	 *
	 * @return FactureFournisseur
	 */
	private function createSpecimenSupplierInvoice()
	{
		global $db, $user;

		$localobject = new FactureFournisseur($db);
		$localobject->initAsSpecimen();
		$localobject->ref_supplier = 'SUPPLIER_REF_SPECIMEN_' . uniqid();
		// initAsSpecimen() hardcodes socid = 1, which only exists on an instance still carrying the
		// demo data. Anywhere else the insert fails on the fk_facture_fourn_fk_soc foreign key, so
		// resolve an existing third party instead of assuming that id.
		$localobject->socid = $this->getAnyThirdpartyId();
		$result = $localobject->create($user);
		$this->assertGreaterThan(0, $result, $localobject->errorsToString());

		return $localobject;
	}

	/**
	 * Return the id of any existing third party, so the specimen fixtures do not depend on the
	 * demo data being present.
	 *
	 * @return int	Id of an existing third party
	 */
	private function getAnyThirdpartyId()
	{
		global $db;

		$sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "societe";
		$sql .= " WHERE entity IN (" . getEntity('societe') . ")";
		$sql .= $db->plimit(1);

		$resql = $db->query($sql);
		$this->assertNotEquals(false, $resql, 'Cannot query third parties: ' . $db->lasterror());

		$obj = $db->fetch_object($resql);
		$this->assertNotEquals(null, $obj, 'No third party in database, cannot build the fixture');

		return (int) $obj->rowid;
	}

	/**
	 * Insert a lifecycle status message fixture row directly (bypassing
	 * EInvoicing::storeStatusMessage() so the test does not depend on the EINVOICING_PDP
	 * setup of the environment it runs in).
	 *
	 * @param	int		$elementId			Id of the related element
	 * @param	string	$elementType		Element type ('invoice_supplier', 'facture', ...)
	 * @param	int		$lcStatus			Lifecycle status code sent
	 * @param	string	$lcReasonCode		Reason code sent
	 * @param	string	$lcValidationStatus	What the platform answered: 'Pending' by default, 'Ok' for a status it confirmed
	 * @return	int							Id of the inserted row
	 */
	private function insertLifecycleMessageFixture($elementId, $elementType, $lcStatus, $lcReasonCode, $lcValidationStatus = 'Pending')
	{
		global $db, $user;

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "einvoicing_lifecycle_msg";
		$sql .= " (element_id, element_type, provider, direction, lc_status, lc_status_message, lc_validation_status, lc_validation_message, lc_reason_code, date_creation, fk_user_creat)";
		$sql .= " VALUES (";
		$sql .= (int) $elementId . ", ";
		$sql .= "'" . $db->escape($elementType) . "', ";
		$sql .= "'TEST', ";
		$sql .= "'OUT', ";
		$sql .= (int) $lcStatus . ", ";
		$sql .= "'Test fixture', ";
		$sql .= "'" . $db->escape($lcValidationStatus) . "', ";
		$sql .= "'', ";
		$sql .= "'" . $db->escape($lcReasonCode) . "', ";
		$sql .= "'" . $db->idate(dol_now()) . "', ";
		$sql .= (int) $user->id;
		$sql .= ")";

		$resql = $db->query($sql);
		$this->assertNotFalse($resql, (string) $db->lasterror());

		return (int) $db->last_insert_id(MAIN_DB_PREFIX . 'einvoicing_lifecycle_msg');
	}

	/**
	 * Insert an e-invoicing document row pointing at a supplier invoice. The whole class runs inside
	 * the transaction opened by CommonClassTest::setUpBeforeClass(), so nothing survives the run.
	 *
	 * @param	int		$supplierInvoiceId	Id of the supplier invoice the document describes
	 * @param	string	$processingRule		Rule the platform computed for the flow ('B2B', 'B2BInt', ...), if any
	 * @param	string	$responseForDebug	Raw flow metadata, as kept by the synchronization in debug mode
	 * @return	void
	 */
	private function addEInvoicingDocument($supplierInvoiceId, $processingRule = '', $responseForDebug = '')
	{
		global $db;

		$now = $db->idate(dol_now());

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "einvoicing_document";
		$sql .= " (fk_element_type, fk_element_id, flow_type, flow_syntax, processing_rule, response_for_debug, date_creation, fk_user_creat, status, submittedat, provider)";
		$sql .= " VALUES ('invoice_supplier', " . ((int) $supplierInvoiceId) . ", 'SupplierInvoice', 'UBL'";
		$sql .= ", " . ($processingRule === '' ? "NULL" : "'" . $db->escape($processingRule) . "'");
		$sql .= ", " . ($responseForDebug === '' ? "NULL" : "'" . $db->escape($responseForDebug) . "'");
		$sql .= ", '" . $now . "', 1, 0, '" . $now . "', 'PHPUNIT')";

		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());
	}

	/**
	 * A supplier invoice with no e-invoicing document is not an e-invoice, and nothing is reported.
	 *
	 * @return void
	 */
	public function testNoEInvoicingDocumentIsNotAnEInvoice()
	{
		$invoice = $this->createSpecimenSupplierInvoice();

		$duplicate = false;
		$this->assertFalse(SupplierInvoiceHelper::isEInvoice($invoice->id, false, $duplicate));
		$this->assertFalse($duplicate);
	}

	/**
	 * One e-invoicing document: the answer is yes, with or without the existence check, and no
	 * duplicate is reported. The variant without the existence check is the one that used to fall
	 * through to false in the change this replaces.
	 *
	 * @return void
	 */
	public function testSingleEInvoicingDocumentIsAnEInvoice()
	{
		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);

		$duplicate = false;
		$this->assertTrue(SupplierInvoiceHelper::isEInvoice($invoice->id, false, $duplicate));
		$this->assertFalse($duplicate);

		$duplicate = false;
		$this->assertTrue(SupplierInvoiceHelper::isEInvoice($invoice->id, true, $duplicate));
		$this->assertFalse($duplicate);
	}

	/**
	 * Two e-invoicing documents for the same supplier invoice: still an e-invoice - the question the
	 * predicate is asked has not changed - and the duplicate is reported so the caller can refuse the
	 * operation with an actionable message instead of the predicate throwing from inside a trigger.
	 *
	 * @return void
	 */
	public function testDuplicateEInvoicingDocumentsAreReported()
	{
		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);
		$this->addEInvoicingDocument($invoice->id);

		$duplicate = false;
		$this->assertTrue(SupplierInvoiceHelper::isEInvoice($invoice->id, false, $duplicate));
		$this->assertTrue($duplicate);

		$duplicate = false;
		$this->assertTrue(SupplierInvoiceHelper::isEInvoice($invoice->id, true, $duplicate));
		$this->assertTrue($duplicate);
	}

	/**
	 * A draft invoice, once refused and confirmed, is validated then abandoned with the
	 * dedicated close code and the refusal reason kept as the close note.
	 *
	 * @return void
	 */
	public function testAbandonDraftInvoiceBecomesAbandoned()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = $this->createSpecimenSupplierInvoice();

		$result = SupplierInvoiceHelper::abandonRefusedSupplierInvoice($localobject, $user, 'Wrong amount');
		$this->assertGreaterThan(0, $result, $localobject->errorsToString());

		$localobject->fetch($localobject->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $localobject->status);
		$this->assertEquals(SupplierInvoiceHelper::CLOSECODE_PDPREFUSED, $localobject->close_code);
		$this->assertEquals('Wrong amount', $localobject->close_note);
	}

	/**
	 * An invoice already validated (not a draft anymore) is directly abandoned, without a
	 * second call to validate().
	 *
	 * @return void
	 */
	public function testAbandonValidatedInvoiceSkipsValidation()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = $this->createSpecimenSupplierInvoice();
		$resValidate = $localobject->validate($user);
		$this->assertGreaterThan(0, $resValidate, $localobject->errorsToString());

		$result = SupplierInvoiceHelper::abandonRefusedSupplierInvoice($localobject, $user, 'Duplicate invoice');
		$this->assertGreaterThan(0, $result, $localobject->errorsToString());

		$localobject->fetch($localobject->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $localobject->status);
		$this->assertEquals(SupplierInvoiceHelper::CLOSECODE_PDPREFUSED, $localobject->close_code);
	}

	/**
	 * Calling the abandon a second time on an invoice already abandoned by this same rule is a
	 * no-op (idempotence, needed because both the AJAX polling and the hourly cron may process
	 * the same platform confirmation).
	 *
	 * @return void
	 */
	public function testAbandonAlreadyAbandonedByRuleIsIdempotent()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = $this->createSpecimenSupplierInvoice();
		$resFirst = SupplierInvoiceHelper::abandonRefusedSupplierInvoice($localobject, $user, 'First reason');
		$this->assertGreaterThan(0, $resFirst, $localobject->errorsToString());

		// setCanceled() only updates the database, not the in-memory object (existing core
		// behavior, unrelated to this feature) - re-fetch to reflect the real precondition
		// under which the real caller (onOutboundStatusMessageValidated()) always operates: a
		// freshly fetched invoice.
		$localobject->fetch($localobject->id);

		$resSecond = SupplierInvoiceHelper::abandonRefusedSupplierInvoice($localobject, $user, 'Second reason');
		$this->assertEquals(0, $resSecond);

		$localobject->fetch($localobject->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $localobject->status);
		// Close note from the first call must not have been overwritten by the idempotent no-op call.
		$this->assertEquals('First reason', $localobject->close_note);
	}

	/**
	 * A supplier invoice already paid must never be abandoned.
	 *
	 * @return void
	 */
	public function testAbandonPaidInvoiceFails()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = $this->createSpecimenSupplierInvoice();
		$resValidate = $localobject->validate($user);
		$this->assertGreaterThan(0, $resValidate, $localobject->errorsToString());

		// Simulate a fully paid invoice without going through a real payment workflow: the
		// helper only reads these in-memory properties to take its decision.
		$localobject->paid = 1;
		$localobject->status = FactureFournisseur::STATUS_CLOSED;

		$result = SupplierInvoiceHelper::abandonRefusedSupplierInvoice($localobject, $user, 'Should not apply');
		$this->assertEquals(-1, $result);
		$this->assertNotEmpty($localobject->errors);

		$localobject->fetch($localobject->id);
		$this->assertNotEquals(FactureFournisseur::STATUS_ABANDONED, $localobject->status);
	}

	/**
	 * Build a replacement supplier invoice pointing at a source invoice.
	 *
	 * The type and the source are set on the object rather than written back: they are what the
	 * validation trigger hands over, and what the helper reads to take its decision.
	 *
	 * @param	int	$sourceId	Id of the invoice it replaces
	 * @return	FactureFournisseur
	 */
	private function createReplacementFor($sourceId)
	{
		$replacement = $this->createSpecimenSupplierInvoice();
		$replacement->type = FactureFournisseur::TYPE_REPLACEMENT;
		$replacement->fk_facture_source = $sourceId;

		return $replacement;
	}

	/**
	 * The invoice a replacement e-invoice replaces is closed with the close code the core reserves
	 * for it, so the card stops offering to pay it (issue #549).
	 *
	 * @return void
	 */
	public function testReplacedEInvoiceIsClosed()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$source = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($source->id);
		$this->assertGreaterThan(0, $source->validate($user), $source->errorsToString());

		$replacement = $this->createReplacementFor($source->id);

		$this->assertEquals(1, SupplierInvoiceHelper::closeReplacedSupplierInvoice($replacement, $user));

		$source->fetch($source->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $source->status);
		$this->assertEquals(FactureFournisseur::CLOSECODE_REPLACED, $source->close_code);
	}

	/**
	 * A replacement recorded between two ordinary supplier invoices is none of this module's
	 * business and is left exactly as the core leaves it.
	 *
	 * @return void
	 */
	public function testReplacedPlainSupplierInvoiceIsLeftAlone()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$source = $this->createSpecimenSupplierInvoice();
		$this->assertGreaterThan(0, $source->validate($user), $source->errorsToString());

		$replacement = $this->createReplacementFor($source->id);

		$this->assertEquals(0, SupplierInvoiceHelper::closeReplacedSupplierInvoice($replacement, $user));

		$source->fetch($source->id);
		$this->assertEquals(FactureFournisseur::STATUS_VALIDATED, $source->status);
	}

	/**
	 * An invoice that has been paid is never closed: abandoning it would contradict the payment
	 * already recorded against it.
	 *
	 * @return void
	 */
	public function testReplacedPaidInvoiceIsLeftAlone()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$source = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($source->id);
		$this->assertGreaterThan(0, $source->validate($user), $source->errorsToString());
		$this->assertGreaterThan(0, $source->setPaid($user), $source->errorsToString());

		$replacement = $this->createReplacementFor($source->id);

		$this->assertEquals(0, SupplierInvoiceHelper::closeReplacedSupplierInvoice($replacement, $user));

		$source->fetch($source->id);
		$this->assertNotEquals(FactureFournisseur::STATUS_ABANDONED, $source->status);
	}

	/**
	 * A draft cannot be paid nor transferred to accountancy, so it is left as it is rather than
	 * being validated only to be cancelled.
	 *
	 * @return void
	 */
	public function testReplacedDraftInvoiceIsLeftAlone()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$source = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($source->id);

		$replacement = $this->createReplacementFor($source->id);

		$this->assertEquals(0, SupplierInvoiceHelper::closeReplacedSupplierInvoice($replacement, $user));

		$source->fetch($source->id);
		$this->assertEquals(FactureFournisseur::STATUS_DRAFT, $source->status);
	}

	/**
	 * An invoice that is not a replacement, or one with no source recorded, has nothing to close.
	 *
	 * @return void
	 */
	public function testNonReplacementInvoiceClosesNothing()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$source = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($source->id);
		$this->assertGreaterThan(0, $source->validate($user), $source->errorsToString());

		// Standard type, even though it does carry a source.
		$standard = $this->createSpecimenSupplierInvoice();
		$standard->fk_facture_source = $source->id;
		$this->assertEquals(0, SupplierInvoiceHelper::closeReplacedSupplierInvoice($standard, $user));

		// Replacement type, but no source recorded.
		$orphan = $this->createSpecimenSupplierInvoice();
		$orphan->type = FactureFournisseur::TYPE_REPLACEMENT;
		$this->assertEquals(0, SupplierInvoiceHelper::closeReplacedSupplierInvoice($orphan, $user));

		$source->fetch($source->id);
		$this->assertEquals(FactureFournisseur::STATUS_VALIDATED, $source->status);
	}

	/**
	 * Closing the same replaced invoice a second time changes nothing.
	 *
	 * @return void
	 */
	public function testCloseReplacedIsIdempotent()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$source = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($source->id);
		$this->assertGreaterThan(0, $source->validate($user), $source->errorsToString());

		$replacement = $this->createReplacementFor($source->id);

		$this->assertEquals(1, SupplierInvoiceHelper::closeReplacedSupplierInvoice($replacement, $user));
		$this->assertEquals(0, SupplierInvoiceHelper::closeReplacedSupplierInvoice($replacement, $user));

		$source->fetch($source->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $source->status);
		$this->assertEquals(FactureFournisseur::CLOSECODE_REPLACED, $source->close_code);
	}

	/**
	 * A 'Pending' validation status is not a confirmation: it must never trigger the abandon.
	 *
	 * @return void
	 */
	public function testOnOutboundStatusMessageValidatedPendingIsNoOp()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$result = SupplierInvoiceHelper::onOutboundStatusMessageValidated($db, $user, 999999, EInvoicing::STATUS_REFUSED, 'AUTRE', 'Pending');
		$this->assertEquals(0, $result);
	}

	/**
	 * A confirmed platform-side business error ('Error', e.g. the real BR-FR-CDV-13 case
	 * observed in production) must never trigger the abandon: the Dolibarr invoice keeps its
	 * current status, the error stays visible via the lifecycle message validation fields.
	 *
	 * @return void
	 */
	public function testOnOutboundStatusMessageValidatedErrorIsNoOp()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$result = SupplierInvoiceHelper::onOutboundStatusMessageValidated($db, $user, 999999, EInvoicing::STATUS_REFUSED, 'AUTRE', 'Error');
		$this->assertEquals(0, $result);
	}

	/**
	 * A confirmed ('Ok') message that is not a refusal (e.g. an "Approved" status confirmed)
	 * must never trigger the abandon: the rule only concerns refusals.
	 *
	 * @return void
	 */
	public function testOnOutboundStatusMessageValidatedOkOnOtherStatusIsNoOp()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$result = SupplierInvoiceHelper::onOutboundStatusMessageValidated($db, $user, 999999, EInvoicing::STATUS_APPROVED, '', 'Ok');
		$this->assertEquals(0, $result);
	}

	/**
	 * A confirmed ('Ok') refusal must abandon the related Dolibarr supplier invoice.
	 *
	 * @return void
	 */
	public function testOnOutboundStatusMessageValidatedOkOnRefusedAbandonsInvoice()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = $this->createSpecimenSupplierInvoice();

		$result = SupplierInvoiceHelper::onOutboundStatusMessageValidated($db, $user, $localobject->id, EInvoicing::STATUS_REFUSED, 'AUTRE', 'Ok');
		$this->assertGreaterThan(0, $result);

		$localobject->fetch($localobject->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $localobject->status);
		$this->assertEquals(SupplierInvoiceHelper::CLOSECODE_PDPREFUSED, $localobject->close_code);
	}

	/**
	 * An unknown element id must return a clean error, never an uncaught exception.
	 *
	 * @return void
	 */
	public function testOnOutboundStatusMessageValidatedUnknownElementIdReturnsError()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$result = SupplierInvoiceHelper::onOutboundStatusMessageValidated($db, $user, 999999999, EInvoicing::STATUS_REFUSED, 'AUTRE', 'Ok');
		$this->assertEquals(-1, $result);
	}

	/**
	 * Integration test of the choke point: EInvoicing::updateStatusMessageValidation() must
	 * dispatch to the abandon rule by itself when the persisted message concerns a supplier
	 * invoice refusal confirmed 'Ok' - callers (providers, ajax) do not need to know this rule
	 * exists.
	 *
	 * @return void
	 */
	public function testUpdateStatusMessageValidationDispatchesForSupplierInvoice()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$localobject = $this->createSpecimenSupplierInvoice();
		$lcId = $this->insertLifecycleMessageFixture($localobject->id, 'invoice_supplier', EInvoicing::STATUS_REFUSED, 'AUTRE');

		$einvoicing = new EInvoicing($db);
		$result = $einvoicing->updateStatusMessageValidation($lcId, '', 'Ok', '');
		$this->assertEquals(1, $result);

		$localobject->fetch($localobject->id);
		$this->assertEquals(FactureFournisseur::STATUS_ABANDONED, $localobject->status);
		$this->assertEquals(SupplierInvoiceHelper::CLOSECODE_PDPREFUSED, $localobject->close_code);
	}

	/**
	 * Lifecycle messages for other element types (e.g. customer invoices) must never be
	 * impacted by this rule: updateStatusMessageValidation() must keep returning 1 (persistence
	 * succeeded) without any dispatch side effect.
	 *
	 * @return void
	 */
	public function testUpdateStatusMessageValidationIgnoresOtherElementTypes()
	{
		global $conf, $user, $langs, $db;
		$conf = $this->savconf;
		$user = $this->savuser;
		$langs = $this->savlangs;
		$db = $this->savdb;

		$lcId = $this->insertLifecycleMessageFixture(999999, 'facture', EInvoicing::STATUS_PAID, '');

		$einvoicing = new EInvoicing($db);
		$result = $einvoicing->updateStatusMessageValidation($lcId, '', 'Ok', '');
		$this->assertEquals(1, $result);
	}

	/**
	 * A received e-invoice with nothing answered yet: validating it has to tell the vendor "Approved"
	 * (205), which is what the buyer owes on an invoice it accepts (issue #572 follow-up, 205 on
	 * validation).
	 *
	 * @return void
	 */
	public function testValidatingAReceivedEInvoiceAnswersApproved()
	{
		global $conf, $db;

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);

		$einvoicing = new EInvoicing($db);
		$this->assertTrue(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
	}

	/**
	 * A flow the platform filed as B2B international gets no lifecycle answer: it refuses every status but
	 * the payment event, so nothing is sent on validation and nothing is offered by hand (issue #799).
	 *
	 * @return void
	 */
	public function testInternationalFlowGetsNoLifecycleAnswer()
	{
		global $conf, $db;

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id, EInvoicing::PROCESSING_RULE_INTERNATIONAL);

		$einvoicing = new EInvoicing($db);
		$this->assertSame('B2BInt', $einvoicing->getFlowProcessingRule((int) $invoice->id, 'invoice_supplier'));
		$this->assertTrue($einvoicing->isInternationalFlow((int) $invoice->id, 'invoice_supplier'));
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
		$this->assertSame(array(), $einvoicing->getSendableStatusesForReceivedInvoice((int) $invoice->id, 'invoice_supplier'));
	}

	/**
	 * A domestic flow keeps its lifecycle: "Approved" is sent on validation, and both answers are
	 * offered by hand. The rule is the only thing that differs from the test above.
	 *
	 * @return void
	 */
	public function testDomesticFlowKeepsItsLifecycleAnswer()
	{
		global $conf, $db;

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id, 'B2B');

		$einvoicing = new EInvoicing($db);
		$this->assertFalse($einvoicing->isInternationalFlow((int) $invoice->id, 'invoice_supplier'));
		$this->assertTrue(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
		$statuses = $einvoicing->getSendableStatusesForReceivedInvoice((int) $invoice->id, 'invoice_supplier');
		$this->assertArrayHasKey(EInvoicing::STATUS_APPROVED, $statuses);
		$this->assertArrayHasKey(EInvoicing::STATUS_REFUSED, $statuses);
	}

	/**
	 * A flow synchronized before the column existed still carries the rule in the raw metadata kept in
	 * debug mode: it is read from there, so an instance in the middle of the case is covered without a
	 * new synchronization.
	 *
	 * @return void
	 */
	public function testProcessingRuleFallsBackOnDebugMetadata()
	{
		global $db;

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id, '', '{"processingRule":"B2BInt","flowId":"i_1","processingRuleSource":"Computed"}');

		$einvoicing = new EInvoicing($db);
		$this->assertTrue($einvoicing->isInternationalFlow((int) $invoice->id, 'invoice_supplier'));
		$this->assertSame(array(), $einvoicing->getSendableStatusesForReceivedInvoice((int) $invoice->id, 'invoice_supplier'));
	}

	/**
	 * An invoice that never came from the platform has no vendor waiting for a status: nothing is sent,
	 * whatever the setup says.
	 *
	 * @return void
	 */
	public function testValidatingAPlainSupplierInvoiceAnswersNothing()
	{
		global $conf, $db;

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		$invoice = $this->createSpecimenSupplierInvoice();

		$einvoicing = new EInvoicing($db);
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
	}

	/**
	 * The status is sent once. A second validation - a draft reopened and validated again - must not
	 * repeat it, since the lifecycle is already closed on the platform side.
	 *
	 * @return void
	 */
	public function testApprovedIsNotSentTwice()
	{
		global $conf, $db;

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);
		$this->insertLifecycleMessageFixture($invoice->id, 'invoice_supplier', EInvoicing::STATUS_APPROVED, '');

		$einvoicing = new EInvoicing($db);
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
	}

	/**
	 * An invoice already refused is not approved afterwards by a validation: 205 and 210 both close the
	 * lifecycle, and answering both would contradict what the vendor was already told.
	 *
	 * @return void
	 */
	public function testARefusedInvoiceIsNotApprovedLater()
	{
		global $conf, $db;

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);
		$this->insertLifecycleMessageFixture($invoice->id, 'invoice_supplier', EInvoicing::STATUS_REFUSED, 'REJ_LIT');

		$einvoicing = new EInvoicing($db);
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
	}

	/**
	 * The two switches that turn it off: the dedicated one, for an instance where validating an invoice
	 * does not mean approving it, and the one of the reception. The switch of the customer invoices does not.
	 *
	 * @return void
	 */
	public function testTheSetupCanTurnTheAnswerOff()
	{
		global $conf, $db;

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);
		$einvoicing = new EInvoicing($db);

		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '0';
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';

		unset($conf->global->EINVOICING_ONLY_GENERATE, $conf->global->EINVOICING_DISABLE_SYNC_DOLI_TO_AP);
		$conf->global->EINVOICING_DISABLE_SYNC_AP_TO_DOLI = '1';
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
		unset($conf->global->EINVOICING_DISABLE_SYNC_AP_TO_DOLI);

		// An instance that only receives its invoices through the platform still answers its vendors
		$conf->global->EINVOICING_DISABLE_SYNC_DOLI_TO_AP = '1';
		$this->assertTrue(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
		unset($conf->global->EINVOICING_DISABLE_SYNC_DOLI_TO_AP);

		// And back to the default, to be sure the two lines above are what changed the answer.
		$this->assertTrue(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $invoice->id, 'invoice_supplier'));
	}
	/**
	 * "Payment transmitted" (211) follows the same switches: sent when only the customer invoices are disabled,
	 * not sent when the reception is. The test provider sends nothing and answers with its own name.
	 *
	 * @return void
	 */
	public function testPaymentTransmittedFollowsTheReceptionSwitch()
	{
		global $conf, $db, $langs, $user;

		dol_include_once('einvoicing/core/triggers/interface_98_modEInvoicing_EInvoicingTriggers.class.php');

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);
		$paidinvoice = new class ($db) extends FactureFournisseur {
			/**
			 * @param	int			$multicurrency	Unused
			 * @return	float						Amount paid
			 */
			public function getSommePaiement($multicurrency = 0)
			{
				return 120.0;
			}
		};
		$paidinvoice->fetch($invoice->id);

		$conf->modules['einvoicing'] = 'einvoicing';
		$conf->global->EINVOICING_PDP = 'TESTPDP';
		$conf->global->EINVOICING_SEND_PAYMENT_SENT_STATUS = '1';
		unset($conf->global->EINVOICING_ONLY_GENERATE);

		$attempts = array();
		foreach (array('EINVOICING_DISABLE_SYNC_DOLI_TO_AP', 'EINVOICING_DISABLE_SYNC_AP_TO_DOLI') as $switch) {
			unset($conf->global->EINVOICING_DISABLE_SYNC_DOLI_TO_AP, $conf->global->EINVOICING_DISABLE_SYNC_AP_TO_DOLI);
			$conf->global->$switch = '1';
			$_SESSION['dol_events'] = array();
			$trigger = new InterfaceEInvoicingTriggers($db);
			$trigger->runTrigger('BILL_SUPPLIER_PAYED', $paidinvoice, $user, $langs, $conf);
			$attempts[$switch] = (strpos((string) json_encode($_SESSION['dol_events']), 'sendStatusMessage') !== false);
		}
		unset($conf->global->EINVOICING_DISABLE_SYNC_AP_TO_DOLI, $conf->global->EINVOICING_SEND_PAYMENT_SENT_STATUS);
		$_SESSION['dol_events'] = array();

		$this->assertTrue($attempts['EINVOICING_DISABLE_SYNC_DOLI_TO_AP'], 'disabling the customer invoices must not silence the answer');
		$this->assertFalse($attempts['EINVOICING_DISABLE_SYNC_AP_TO_DOLI'], 'nothing is answered when the reception is disabled');
	}


	/**
	 * Create a received document correcting another one: a credit note, or a replacement invoice.
	 *
	 * @param	int		$sourceId	Id of the supplier invoice it corrects
	 * @param	int		$type		FactureFournisseur::TYPE_CREDIT_NOTE or TYPE_REPLACEMENT
	 * @return	FactureFournisseur
	 */
	private function createCorrectingSupplierInvoice(int $sourceId, int $type)
	{
		global $db;

		$correcting = $this->createSpecimenSupplierInvoice();

		// initAsSpecimen() builds a standard invoice, and the type is not something create() takes from
		// the object on every version this module supports: set both columns where they are read from.
		$sql = "UPDATE " . MAIN_DB_PREFIX . "facture_fourn";
		$sql .= " SET type = " . (int) $type . ", fk_facture_source = " . (int) $sourceId;
		$sql .= " WHERE rowid = " . (int) $correcting->id;
		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());

		return $correcting;
	}

	/**
	 * The mark of issue #861, end to end: an import that could not reproduce the totals of the document
	 * blocks the invoice, and the block is lifted the moment the invoice totals what was announced -
	 * the mark keeps those figures precisely so it can be re-evaluated without the document.
	 *
	 * @return void
	 */
	public function testATotalsMismatchBlocksUntilTheInvoiceAgrees()
	{
		global $db;

		$invoice = $this->createSpecimenSupplierInvoice();
		$stored = new FactureFournisseur($db);
		$this->assertGreaterThan(0, $stored->fetch((int) $invoice->id));

		$this->assertNull(SupplierInvoiceHelper::totalsMismatch((int) $invoice->id), 'an invoice carries no mark to begin with');
		$this->assertFalse(SupplierInvoiceHelper::totalsMismatchBlocks((int) $invoice->id));

		// The import could not rebuild what the document announces: 130.00 including VAT, 30.00 of VAT.
		SupplierInvoiceHelper::flagTotalsMismatch((int) $invoice->id, 30.00, 130.00);

		$announced = SupplierInvoiceHelper::totalsMismatch((int) $invoice->id);
		$this->assertIsArray($announced);
		$this->assertEquals(130.00, $announced['ttc'], 'the mark keeps what the document announces');
		$this->assertEquals(30.00, $announced['tva']);
		$this->assertTrue(SupplierInvoiceHelper::totalsMismatchBlocks((int) $invoice->id), 'and it blocks while the invoice says otherwise');

		// Same invoice, marked against the totals it actually carries: there is nothing left to block.
		SupplierInvoiceHelper::flagTotalsMismatch((int) $invoice->id, abs((float) $stored->total_tva), abs((float) $stored->total_ttc));
		$this->assertFalse(SupplierInvoiceHelper::totalsMismatchBlocks((int) $invoice->id), 'an invoice that totals the document blocks nothing');

		SupplierInvoiceHelper::clearTotalsMismatch((int) $invoice->id);
		$this->assertNull(SupplierInvoiceHelper::totalsMismatch((int) $invoice->id));
	}

	/**
	 * A credit note is stored negative: announced positive it is reversed, signed like an invoice it is taken
	 * as received (issue #1077). Any other type keeps the sign of its document.
	 *
	 * @return void
	 */
	public function testDocumentSignOfType()
	{
		$this->assertSame(-1, SupplierInvoiceHelper::documentSignOfType(FactureFournisseur::TYPE_CREDIT_NOTE, 100.0));
		$this->assertSame(1, SupplierInvoiceHelper::documentSignOfType(FactureFournisseur::TYPE_CREDIT_NOTE, -100.0));
		$this->assertSame(-1, SupplierInvoiceHelper::documentSignOfType(FactureFournisseur::TYPE_CREDIT_NOTE, null));
		$this->assertSame(1, SupplierInvoiceHelper::documentSignOfType(FactureFournisseur::TYPE_STANDARD, 100.0));
		$this->assertSame(1, SupplierInvoiceHelper::documentSignOfType(FactureFournisseur::TYPE_STANDARD, -100.0));
	}

	/**
	 * A line of a credit note owes or credits relative to the sign of the credit note, and has no sign
	 * without an amount (issue #1077).
	 *
	 * @return void
	 */
	public function testCreditNoteLineSign()
	{
		$line = (object) array('qty' => 1, 'subprice' => 20);
		$this->assertSame(-1, SupplierInvoiceHelper::creditNoteLineSign($line, -1), 'a refund of a credit note announced positive');
		$this->assertSame(1, SupplierInvoiceHelper::creditNoteLineSign($line, 1), 'a fee of a credit note signed like an invoice');
		$this->assertSame(1, SupplierInvoiceHelper::creditNoteLineSign((object) array('qty' => -1, 'subprice' => 20), -1), 'a fee of a credit note announced positive');
		$this->assertSame(0, SupplierInvoiceHelper::creditNoteLineSign((object) array('qty' => 0, 'subprice' => 20), -1));
	}

	/**
	 * The comparison is made on the absolute values: Dolibarr stores a credit note negative while
	 * BT-110 and BT-112 are always announced positive, the document type carrying the sign.
	 *
	 * @return void
	 */
	public function testTotalsAgreeWithDocumentComparesAbsoluteValues()
	{
		global $db;

		$creditNote = new FactureFournisseur($db);
		$creditNote->type = FactureFournisseur::TYPE_CREDIT_NOTE;
		$creditNote->total_tva = -20.00;
		$creditNote->total_ttc = -120.00;

		$this->assertTrue(SupplierInvoiceHelper::totalsAgreeWithDocument($creditNote, 20.00, 120.00));
		$this->assertFalse(SupplierInvoiceHelper::totalsAgreeWithDocument($creditNote, 20.00, 130.00), 'a cent apart is a difference, not a rounding');
		$this->assertTrue(SupplierInvoiceHelper::totalsAgreeWithDocument($creditNote, 20.001, 119.999), 'the tolerance is there for the float representation only');
	}

	/**
	 * An invoice the import could not reproduce is not one to approve: approving it commits to paying
	 * a figure the vendor did not bill. Refusing it stays offered - that is the answer it deserves.
	 *
	 * @return void
	 */
	public function testAnInvoiceThatDoesNotTotalItsDocumentCannotBeApproved()
	{
		global $db;

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);

		$einvoicing = new EInvoicing($db);
		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($invoice->id, 'invoice_supplier')));
		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered, 'nothing blocks an invoice that totals its document');

		SupplierInvoiceHelper::flagTotalsMismatch((int) $invoice->id, 30.00, 130.00);

		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($invoice->id, 'invoice_supplier')));
		$this->assertNotContains(EInvoicing::STATUS_APPROVED, $offered, 'an invoice that does not total its document cannot be approved');
		$this->assertNotContains(EInvoicing::STATUS_PARTIALLY_APPROVED, $offered, 'nor partially approved, which accepts it too');
		$this->assertContains(EInvoicing::STATUS_REFUSED, $offered, 'refusing the document is what is left to do');

		SupplierInvoiceHelper::clearTotalsMismatch((int) $invoice->id);
	}

	/**
	 * The rule of issue #594: an invoice we refused is cancelled and owes nothing, so the credit note
	 * the vendor issues to close the matter cannot be accepted in its turn.
	 *
	 * @return void
	 */
	public function testCreditNoteOfARefusedInvoiceCannotBeAccepted()
	{
		global $conf, $db;

		$source = $this->createSpecimenSupplierInvoice();
		$this->insertLifecycleMessageFixture($source->id, 'invoice_supplier', EInvoicing::STATUS_REFUSED, 'NON_CONFORME', 'Ok');
		$creditNote = $this->createCorrectingSupplierInvoice((int) $source->id, FactureFournisseur::TYPE_CREDIT_NOTE);
		$this->addEInvoicingDocument($creditNote->id);

		$this->assertSame((int) $source->id, SupplierInvoiceHelper::refusedSourceOfCreditNote((int) $creditNote->id));

		$einvoicing = new EInvoicing($db);
		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($creditNote->id, 'invoice_supplier')));

		$this->assertNotContains(EInvoicing::STATUS_APPROVED, $offered, 'the credit note of a refused invoice cannot be approved');
		$this->assertNotContains(EInvoicing::STATUS_PARTIALLY_APPROVED, $offered, 'nor partially approved, which accepts it too');
		$this->assertContains(EInvoicing::STATUS_REFUSED, $offered, 'refusing it is exactly what is left to do');

		// Validating it in the accounts is the other way of accepting it, and it must not answer 205.
		$conf->global->EINVOICING_SEND_APPROVED_ON_VALIDATION = '1';
		$this->assertFalse(SupplierInvoiceHelper::shouldSendApprovedOnValidation($einvoicing, (int) $creditNote->id, 'invoice_supplier'));
	}

	/**
	 * A refusal the platform has not confirmed yet can still be rejected, so it does not close
	 * anything: the credit note stays open to every answer until then.
	 *
	 * @return void
	 */
	public function testCreditNoteOfAnInvoiceRefusedButNotConfirmedIsStillOpen()
	{
		global $db;

		$source = $this->createSpecimenSupplierInvoice();
		$this->insertLifecycleMessageFixture($source->id, 'invoice_supplier', EInvoicing::STATUS_REFUSED, 'NON_CONFORME', 'Pending');
		$creditNote = $this->createCorrectingSupplierInvoice((int) $source->id, FactureFournisseur::TYPE_CREDIT_NOTE);
		$this->addEInvoicingDocument($creditNote->id);

		$this->assertSame(0, SupplierInvoiceHelper::refusedSourceOfCreditNote((int) $creditNote->id));

		$einvoicing = new EInvoicing($db);
		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($creditNote->id, 'invoice_supplier')));
		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered);
	}

	/**
	 * The nuance that makes the rule right rather than merely strict: a replacement invoice also
	 * references the document it corrects, and it is the corrected invoice the vendor sends *after* a
	 * refusal. Refusing that one too would leave the operation with no acceptable document at all.
	 *
	 * @return void
	 */
	public function testReplacementInvoiceOfARefusedInvoiceStaysAcceptable()
	{
		global $db;

		$source = $this->createSpecimenSupplierInvoice();
		$this->insertLifecycleMessageFixture($source->id, 'invoice_supplier', EInvoicing::STATUS_REFUSED, 'NON_CONFORME', 'Ok');
		$replacement = $this->createCorrectingSupplierInvoice((int) $source->id, FactureFournisseur::TYPE_REPLACEMENT);
		$this->addEInvoicingDocument($replacement->id);

		$this->assertSame(0, SupplierInvoiceHelper::refusedSourceOfCreditNote((int) $replacement->id));

		$einvoicing = new EInvoicing($db);
		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($replacement->id, 'invoice_supplier')));
		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered, 'a replacement invoice is what one accepts after refusing the first one');
	}

	/**
	 * And an ordinary credit note, on an invoice nobody refused, is answered like any other document.
	 *
	 * @return void
	 */
	public function testCreditNoteOfAnInvoiceNobodyRefusedIsUnaffected()
	{
		global $db;

		$source = $this->createSpecimenSupplierInvoice();
		$creditNote = $this->createCorrectingSupplierInvoice((int) $source->id, FactureFournisseur::TYPE_CREDIT_NOTE);
		$this->addEInvoicingDocument($creditNote->id);

		$this->assertSame(0, SupplierInvoiceHelper::refusedSourceOfCreditNote((int) $creditNote->id));

		$einvoicing = new EInvoicing($db);
		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($creditNote->id, 'invoice_supplier')));
		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered);
	}

	/**
	 * A draft is not in the accounts and cannot be paid, so "Payment transmitted" has nothing to
	 * describe on it - even once the answer to the vendor has been given and accepted. Validating the
	 * invoice is what makes the payment possible, and the status with it.
	 *
	 * @return void
	 */
	public function testADraftIsNeverOfferedThePaymentStatus()
	{
		global $db;

		$invoice = $this->createSpecimenSupplierInvoice();
		$this->addEInvoicingDocument($invoice->id);
		// The answer is given and confirmed, so the draft state is the only thing left holding the
		// payment status back.
		$this->insertLifecycleMessageFixture($invoice->id, 'invoice_supplier', EInvoicing::STATUS_APPROVED, '', 'Ok');

		$einvoicing = new EInvoicing($db);

		$this->assertSame(FactureFournisseur::STATUS_DRAFT, (int) $invoice->status, 'initAsSpecimen() creates a draft');
		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($invoice->id, 'invoice_supplier')));
		$this->assertNotContains(EInvoicing::STATUS_PAYMENT_SENT, $offered, 'a draft has not been paid');

		// Validate it the way the card does, without going through validate(): the reference and the
		// triggers it fires are not what is being tested here, the status column is.
		$sql = "UPDATE " . MAIN_DB_PREFIX . "facture_fourn";
		$sql .= " SET fk_statut = " . (int) FactureFournisseur::STATUS_VALIDATED;
		$sql .= " WHERE rowid = " . (int) $invoice->id;
		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());

		$offered = array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice($invoice->id, 'invoice_supplier')));
		$this->assertContains(EInvoicing::STATUS_PAYMENT_SENT, $offered, 'a validated and approved invoice is the one that gets paid');
	}

	/**
	 * Build a reference no other row of the instance can carry, long enough and not purely numeric,
	 * so the fixtures of the findIdByRef() tests never collide with real data.
	 *
	 * @return string	Unique reference
	 */
	private function uniqueSupplierRef()
	{
		return 'PR605' . strtoupper(bin2hex(random_bytes(5)));
	}

	/**
	 * A reference shorter than the default minimum length of the tolerant fallback, and unique per
	 * call. It carries a letter on purpose: an all digits reference is refused by another rule, and
	 * the test that uses this one is about the length, not about the digits.
	 *
	 * @return string
	 */
	private function uniqueShortSupplierRef()
	{
		return 'A' . strtoupper(bin2hex(random_bytes(2)));
	}

	/**
	 * Create a draft supplier invoice carrying an explicit ref_supplier.
	 *
	 * @param	string	$refSupplier	Value to store in ref_supplier
	 * @param	int		$socId			Supplier id, resolved to any existing third party when 0
	 * @return	FactureFournisseur		The created invoice
	 */
	private function createSupplierInvoiceWithRef($refSupplier, $socId = 0)
	{
		global $db, $user;

		$localobject = new FactureFournisseur($db);
		$localobject->initAsSpecimen();
		$localobject->ref_supplier = $refSupplier;
		$localobject->socid = ($socId > 0 ? $socId : $this->getAnyThirdpartyId());
		$result = $localobject->create($user);
		$this->assertGreaterThan(0, $result, $localobject->errorsToString());

		return $localobject;
	}

	/**
	 * The delimiter rule of the tolerant fallback, on its own: no database, no option, just the
	 * cases that decide whether the fallback is safe enough to be offered at all.
	 *
	 * @return void
	 */
	public function testRefEmbedsReferenceDelimiterRule()
	{
		$cases = array(
			// stored ref_supplier, reference looked for, expected
			array('PLTHDDD5OAAABBB - TEST-GROUP-2026-07-06-19407 - EVENEMENT 30/06/2026 A PARIS', 'TEST-GROUP-2026-07-06-19407', true),
			array('TEST-GROUP-2026-07-06-19407', 'TEST-GROUP-2026-07-06-19407', true),
			array('FA202610', 'FA202610', true),
			array('PAY123 - FA202610 - dinner', 'FA202610', true),
			array('X-FA202610', 'FA202610', true),
			array('fa202610', 'FA202610', true),
			// A gap that was removed still counts as a delimiter
			array('acompte FA 2026 10 solde', 'FA202610', true),
			array("acompte FA\xc2\xa02026 10 solde", 'FA202610', true),
			array("acompte\tFA202610 solde", 'FA202610', true),
			array('facture FA202610 du 12/03', 'FA 2026 10', true),
			// The first occurrence is glued, the second one is delimited
			array('FA2026100 et FA202610', 'FA202610', true),
			// The cases the rule exists for: a longer reference must not answer for a shorter one
			array('FA2026100', 'FA202610', false),
			array('INV-2026-1000', 'INV-2026-100', false),
			array('XFA202610', 'FA202610', false),
			array('FA202610suite', 'FA202610', false),
			// Nothing to look for, nothing to look into
			array('', 'FA202610', false),
			array('FA202610', '', false),
			array('FA202610', '   ', false),
			array(null, 'FA202610', false),
			array('FA202610', null, false),
		);

		foreach ($cases as $case) {
			list($stored, $ref, $expected) = $case;
			$this->assertSame(
				$expected,
				SupplierInvoiceHelper::refEmbedsReference($stored, $ref),
				'ref_supplier "' . $stored . '" against reference "' . $ref . '"'
			);
		}
	}

	/**
	 * The exact match is the default and needs no option.
	 *
	 * @return void
	 */
	public function testFindIdByRefMatchesAnExactReference()
	{
		$ref = $this->uniqueSupplierRef();
		$invoice = $this->createSupplierInvoiceWithRef($ref);

		$this->assertSame((int) $invoice->id, SupplierInvoiceHelper::findIdByRef($ref, (int) $invoice->socid));
	}

	/**
	 * A reference nothing carries is not found, and an empty one is not looked for at all.
	 *
	 * @return void
	 */
	public function testFindIdByRefReportsAnUnknownReferenceAsNotFound()
	{
		$socId = $this->getAnyThirdpartyId();

		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef($this->uniqueSupplierRef(), $socId));
		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef('', $socId));
		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef(null, $socId));
		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef($this->uniqueSupplierRef(), 0));
	}

	/**
	 * Without the option, a reference buried in a longer ref_supplier is NOT found: this is the
	 * behaviour that existed before the helper, and it stays the default.
	 *
	 * @return void
	 */
	public function testFindIdByRefIgnoresAnEmbeddedReferenceByDefault()
	{
		$ref = $this->uniqueSupplierRef();
		$invoice = $this->createSupplierInvoiceWithRef('PAY123 - ' . $ref . ' - dinner');

		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef($ref, (int) $invoice->socid));
	}

	/**
	 * With the option on, that same reference is found.
	 *
	 * @return void
	 */
	public function testFindIdByRefMatchesAnEmbeddedReferenceWhenTolerant()
	{
		global $conf;

		$ref = $this->uniqueSupplierRef();
		$invoice = $this->createSupplierInvoiceWithRef('PAY123 - ' . $ref . ' - dinner');

		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MATCH = '1';

		$this->assertSame((int) $invoice->id, SupplierInvoiceHelper::findIdByRef($ref, (int) $invoice->socid));
	}

	/**
	 * The case the tolerant matching of PR #605 got wrong: an invoice numbered one digit longer must
	 * never answer for the shorter reference, or the incoming invoice is silently declared a
	 * duplicate and never imported.
	 *
	 * @return void
	 */
	public function testFindIdByRefRefusesALongerGluedReferenceWhenTolerant()
	{
		global $conf;

		$ref = $this->uniqueSupplierRef();
		$invoice = $this->createSupplierInvoiceWithRef($ref . '0');

		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MATCH = '1';

		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef($ref, (int) $invoice->socid));
	}

	/**
	 * An exact match answers alone, even when other invoices embed the same reference.
	 *
	 * @return void
	 */
	public function testFindIdByRefPrefersTheExactMatch()
	{
		global $conf;

		$ref = $this->uniqueSupplierRef();
		$exact = $this->createSupplierInvoiceWithRef($ref);
		$this->createSupplierInvoiceWithRef('PAY123 - ' . $ref . ' - dinner', (int) $exact->socid);

		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MATCH = '1';

		$this->assertSame((int) $exact->id, SupplierInvoiceHelper::findIdByRef($ref, (int) $exact->socid));
	}

	/**
	 * Two candidates and no exact match is an ambiguity, reported as such instead of guessed.
	 *
	 * @return void
	 */
	public function testFindIdByRefReportsSeveralCandidatesWhenTolerant()
	{
		global $conf;

		$ref = $this->uniqueSupplierRef();
		$first = $this->createSupplierInvoiceWithRef('PAY123 - ' . $ref . ' - dinner');
		$this->createSupplierInvoiceWithRef('PAY456 - ' . $ref . ' - taxi', (int) $first->socid);

		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MATCH = '1';

		$this->assertSame(-2, SupplierInvoiceHelper::findIdByRef($ref, (int) $first->socid));
	}

	/**
	 * A short or purely numeric reference is a substring of far too many others, so the tolerant
	 * fallback does not even look for it.
	 *
	 * @return void
	 */
	public function testFindIdByRefNeverSubstringSearchesAShortOrNumericReference()
	{
		global $conf;

		// A fixed value here survives any run that dies before the class-wide rollback, and the
		// lookup below then answers "ambiguous" on that instance for good.
		$shortRef = $this->uniqueShortSupplierRef();
		$numericRef = (string) mt_rand(100000000, 999999999);
		$invoice = $this->createSupplierInvoiceWithRef('PAY123 - ' . $shortRef . ' - ' . $numericRef . ' - dinner');

		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MATCH = '1';

		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef($shortRef, (int) $invoice->socid));
		$this->assertSame(0, SupplierInvoiceHelper::findIdByRef($numericRef, (int) $invoice->socid));

		// The minimum length is configurable, and lowering it brings the short reference back
		$conf->global->EINVOICING_TOLERANT_SUPPLIER_REF_MIN_LENGTH = '4';
		$this->assertSame((int) $invoice->id, SupplierInvoiceHelper::findIdByRef($shortRef, (int) $invoice->socid));
	}

	/**
	 * An ambiguity and a database failure are two different problems, and neither of them is a
	 * missing document.
	 *
	 * @return void
	 */
	public function testRefLookupErrorMessageDistinguishesAmbiguityFromDatabaseError()
	{
		$ambiguous = SupplierInvoiceHelper::refLookupErrorMessage(-2, 'FA202610', 'linked to document FA202611');
		$this->assertStringContainsString('Several supplier invoices match', $ambiguous);
		$this->assertStringContainsString('FA202610', $ambiguous);
		$this->assertStringContainsString('linked to document FA202611', $ambiguous);

		$dbError = SupplierInvoiceHelper::refLookupErrorMessage(-1, 'FA202610', 'linked to document FA202611');
		$this->assertStringContainsString('Database error', $dbError);
		$this->assertStringNotContainsString('Several supplier invoices match', $dbError);
	}

	/** @var int Element id used by the records written here: high enough not to collide with a real invoice */
	const TEST_ELEMENT_ID = 999999002;

	/** @var string Element type of a supplier invoice, the only side that receives */
	const TEST_ELEMENT_TYPE = 'invoice_supplier';

	/**
	 * Record an outgoing status the way sendStatusMessage() does once the platform answered.
	 *
	 * @param	int		$statusCode			Lifecycle status sent
	 * @param	string	$validationStatus	What the platform answered ('Ok' = accepted)
	 * @return	void
	 */
	private function sent($statusCode, $validationStatus = 'Ok')
	{
		global $db;

		$einvoicing = new EInvoicing($db);
		$einvoicing->storeStatusMessage(self::TEST_ELEMENT_ID, self::TEST_ELEMENT_TYPE, $statusCode, '', 'Out', 'ie_999001', $validationStatus);
	}

	/**
	 * What the card would offer for the test invoice, as a list of status codes.
	 *
	 * @return	int[]	Status codes still sendable
	 */
	private function offered()
	{
		global $db;

		$einvoicing = new EInvoicing($db);

		return array_map('intval', array_keys($einvoicing->getSendableStatusesForReceivedInvoice(self::TEST_ELEMENT_ID, self::TEST_ELEMENT_TYPE)));
	}

	/**
	 * An invoice on which nothing was sent yet is waiting for an answer: approving or refusing it are
	 * the two ways of giving it. "Payment transmitted" is offered too, since only a refusal blocks it.
	 *
	 * @return void
	 */
	public function testNothingSentYetOffersTheAnswerAndThePayment()
	{
		$offered = $this->offered();

		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered);
		$this->assertContains(EInvoicing::STATUS_REFUSED, $offered);
		$this->assertContains(EInvoicing::STATUS_PAYMENT_SENT, $offered, 'only a refusal blocks the payment status');
	}

	/**
	 * A "Partially approved" accepted by the platform settles the answer just as an approval does: the
	 * invoice is going to be paid, so the status reporting that payment becomes reachable.
	 *
	 * @return void
	 */
	public function testPartiallyApprovedAlsoOpensThePaymentStatus()
	{
		$this->sent(EInvoicing::STATUS_PARTIALLY_APPROVED);

		$offered = $this->offered();

		$this->assertContains(EInvoicing::STATUS_PAYMENT_SENT, $offered);
		$this->assertNotContains(EInvoicing::STATUS_REFUSED, $offered, 'an accepted invoice cannot then be refused');
	}

	/**
	 * An approval the platform has not confirmed yet settles nothing: it can still be rejected, and
	 * until it is confirmed the invoice is in the same place as one nobody answered - which still
	 * offers the payment status, since only a refusal blocks it.
	 *
	 * @return void
	 */
	public function testAPendingApprovalStillOpensThePaymentStatus()
	{
		$this->sent(EInvoicing::STATUS_APPROVED, 'Pending');

		$offered = $this->offered();

		$this->assertContains(EInvoicing::STATUS_PAYMENT_SENT, $offered);
		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered, 'the answer is still the thing to send');
		$this->assertContains(EInvoicing::STATUS_REFUSED, $offered);
	}

	/**
	 * The regression this guards, and the point of issue #548: an approved invoice is going to be paid,
	 * so "Payment transmitted" has to stay reachable. The card used to hide the whole button group as
	 * soon as an "Approved" was accepted, which made the manual 211 unreachable in the normal order of
	 * things - approve, then pay.
	 *
	 * @return void
	 */
	public function testApprovedStillAllowsThePaymentStatus()
	{
		$this->sent(EInvoicing::STATUS_APPROVED);

		$offered = $this->offered();

		$this->assertContains(EInvoicing::STATUS_PAYMENT_SENT, $offered, 'the payment status is what follows an approval');
		$this->assertNotContains(EInvoicing::STATUS_APPROVED, $offered, 'an accepted status is not offered twice');
		$this->assertNotContains(EInvoicing::STATUS_REFUSED, $offered, 'an approved invoice cannot then be refused');
	}

	/**
	 * Refusing ends the exchange: an invoice sent back to its vendor is not going to be paid, so nothing
	 * is left to send and the button group disappears.
	 *
	 * @return void
	 */
	public function testRefusedEndsTheExchange()
	{
		$this->sent(EInvoicing::STATUS_REFUSED);

		$this->assertSame(array(), $this->offered());
	}

	/**
	 * Once approved and paid, nothing is left either.
	 *
	 * @return void
	 */
	public function testApprovedThenPaidLeavesNothingToSend()
	{
		$this->sent(EInvoicing::STATUS_APPROVED);
		$this->sent(EInvoicing::STATUS_PAYMENT_SENT);

		$this->assertSame(array(), $this->offered());
	}

	/**
	 * A status the platform refused is not a status sent: it has to stay offered, otherwise a rejected
	 * send would leave the user with no way to retry.
	 *
	 * @return void
	 */
	public function testARejectedSendRemainsRetryable()
	{
		$this->sent(EInvoicing::STATUS_APPROVED, 'Error');

		$offered = $this->offered();

		$this->assertContains(EInvoicing::STATUS_APPROVED, $offered);
		$this->assertContains(EInvoicing::STATUS_REFUSED, $offered, 'nothing was accepted, so the choice is still open');
		$this->assertContains(EInvoicing::STATUS_PAYMENT_SENT, $offered, 'a rejected approval is not a refusal, so the payment status stays open too');
	}

	/**
	 * Invoice totals, announced totals, and whether the invoice agrees with its document.
	 *
	 * @return	array<string,array{0:float,1:float,2:float,3:float,4:int,5:bool}>
	 */
	public static function invoiceTotals(): array
	{
		return array(
			'same cents'                            => array(358.31, 2149.85, 358.31, 2149.85, FactureFournisseur::TYPE_STANDARD, true),
			'one cent of VAT'                       => array(358.28, 2149.85, 358.31, 2149.85, FactureFournisseur::TYPE_STANDARD, false),
			'float noise of a sum of lines'         => array(0.1 + 0.2, 1.1 + 2.2, 0.3, 3.3, FactureFournisseur::TYPE_STANDARD, true),
			'instance on 3 decimals, half cents'    => array(1.015, 6.105, 1.02, 6.11, FactureFournisseur::TYPE_STANDARD, true),
			'credit note on 3 decimals, half cents' => array(-1.015, -6.105, 1.02, 6.11, FactureFournisseur::TYPE_CREDIT_NOTE, true),
		);
	}

	/**
	 * The VAT and the total of the invoice are confronted to the cent the document writes.
	 *
	 * @dataProvider invoiceTotals
	 *
	 * @param	float	$totalTva		VAT total of the invoice
	 * @param	float	$totalTtc		Total of the invoice
	 * @param	float	$announcedTva	BT-110
	 * @param	float	$announcedTtc	BT-112
	 * @param	int		$type			Type of the invoice
	 * @param	bool	$expected		Whether they agree
	 * @return	void
	 */
	public function testTheInvoiceAgreesWithItsDocumentToTheCent($totalTva, $totalTtc, $announcedTva, $announcedTtc, $type, $expected)
	{
		global $db;

		$invoice = new FactureFournisseur($db);
		$invoice->id = 0;
		$invoice->type = $type;
		$invoice->total_tva = $totalTva;
		$invoice->total_ttc = $totalTtc;

		$this->assertSame($expected, SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, $announcedTva, $announcedTtc));
	}

	/**
	 * BT-115 is read when it answers BR-CO-16 to the cent.
	 *
	 * @return	void
	 */
	public function testThePayableIsReadWhenItAnswersToTheCent()
	{
		$this->assertEquals(1.02, SupplierInvoiceHelper::announcedTotalTtc(array('grandTotalAmount' => 1.015, 'duePayableAmount' => 1.02)), 'half a cent writes the same cent');
		$this->assertEquals(1.0, SupplierInvoiceHelper::announcedTotalTtc(array('grandTotalAmount' => 1.0, 'duePayableAmount' => 1.01)), 'one cent is a contradiction');
		$this->assertEquals(3.3, SupplierInvoiceHelper::announcedTotalTtc(array('grandTotalAmount' => 1.1 + 2.2, 'duePayableAmount' => 3.3)), 'float noise is none');
	}

	/**
	 * Method 1 deposit deduction (XP Z12-014 3.2.19 option 1): a deposit reprise line leaves
	 * BT-110 and BT-112 already net of the deposit and BT-113 equal to 0, while Method 2
	 * announces totals before deduction and BT-113 equal to the deposit.
	 *
	 * @return	void
	 */
	public function testTotalsAgreeWithMethod1AndMethod2LinkedDeposits()
	{
		global $db, $user;

		$socid = $this->getAnyThirdpartyId();

		$deposit = new FactureFournisseur($db);
		$deposit->initAsSpecimen('nolines');
		$deposit->ref_supplier = 'DEP_' . uniqid();
		$deposit->socid = $socid;
		$deposit->type = FactureFournisseur::TYPE_DEPOSIT;
		$this->assertGreaterThan(0, $deposit->create($user));
		$this->assertGreaterThan(0, $deposit->addline('Deposit 20%', 12.59, 20.0, 0, 0, 1));
		$this->assertGreaterThan(0, $deposit->validate($user));

		$discount = new DiscountAbsolute($db);
		$discount->description = '(DEPOSIT)';
		$discount->discount_type = 1;
		$discount->fk_soc = $socid;
		$discount->socid = $socid;
		$discount->fk_invoice_supplier_source = $deposit->id;
		$discount->amount_ht = 12.59;
		$discount->amount_tva = 2.52;
		$discount->amount_ttc = 15.11;
		$discount->tva_tx = 20.0;
		$this->assertGreaterThan(0, $discount->create($user));

		$invoice = new FactureFournisseur($db);
		$invoice->initAsSpecimen('nolines');
		$invoice->ref_supplier = 'INV_' . uniqid();
		$invoice->socid = $socid;
		$invoice->type = FactureFournisseur::TYPE_STANDARD;
		$this->assertGreaterThan(0, $invoice->create($user));
		$this->assertGreaterThan(0, $invoice->addline('Product', 12.59, 20.0, 0, 0, 1));
		$this->assertGreaterThan(0, $invoice->insert_discount($discount->id));
		$this->assertGreaterThan(0, $invoice->fetch($invoice->id));

		// Method 1: BT-110 = 0.00, BT-112 = 0.00, BT-113 = 0.00 (or null when checked from mismatch mark)
		$this->assertTrue(SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, 0.00, 0.00, 0.00));
		$this->assertTrue(SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, 0.00, 0.00, null));
		$this->assertFalse(SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, 1.00, 1.00, 0.00));

		// Method 2: BT-110 = 2.52, BT-112 = 15.11, BT-113 = 15.11
		$this->assertTrue(SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, 2.52, 15.11, 15.11));
		$this->assertFalse(SupplierInvoiceHelper::totalsAgreeWithDocument($invoice, 2.52, 15.11, 5.00));
	}
}
