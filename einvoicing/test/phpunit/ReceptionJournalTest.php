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
 * \file		test/phpunit/ReceptionJournalTest.php
 * \ingroup		einvoicing
 * \brief		The reception journal: a received flow is collected with its documents, whatever its
 *				business data, then processed from the journal. A flow that fails stays there.
 */

global $conf, $user, $langs, $db;

// See RecipientDirectoryTest for why DOLIBARR_HTDOCS is honoured here.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
dol_include_once('einvoicing/class/document.class.php');
dol_include_once('einvoicing/class/providers/SuperPDPProvider.class.php');
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/ecm/class/ecmfiles.class.php';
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
 * An access point answering from a script instead of the network, and processing flows from a script
 * too, so the journal is tested without the import behind it.
 */
class ReceptionJournalTestProvider extends SuperPDPProvider
{
	/** @var array<string,array{status_code:int,response:?string}>	Answer by "flowId|docType" */
	public $answers = array();
	/** @var string[]	Every document asked to the access point, as "flowId|docType" */
	public $calls = array();
	/** @var array<string,array{res:int,message:string,actioncode?:string,action?:string,actionurl?:string}>	Processing result by flowId, success when absent */
	public $results = array();
	/** @var string[]	Flows processed, in order */
	public $processed = array();
	/** @var array<string,string>	Vendor key by flowId */
	public $vendors = array();

	/**
	 * @param	string	$flowId		Flow
	 * @param	string	$docType	Document
	 * @param	string	$callType	Unused
	 * @return	array{status_code:int,response:?string}
	 */
	protected function fetchFlowDataFromApi($flowId, $docType, $callType = '')
	{
		$this->calls[] = $flowId . '|' . $docType;

		return $this->answers[$flowId . '|' . $docType] ?? array('status_code' => 404, 'response' => null);
	}

	/**
	 * @param	string		$flowId		Flow
	 * @param	?string		$call_id	Unused
	 * @return	array{res:int,message:string}
	 */
	public function syncFlow($flowId, $call_id = null)
	{
		global $user;

		$this->processed[] = $flowId;
		if (isset($this->results[$flowId])) {
			return $this->results[$flowId];
		}
		$document = new Document($this->db);
		$document->date_creation = dol_now();
		$document->fk_user_creat = $user->id;
		$document->flow_id = $flowId;
		$document->flow_type = 'SupplierInvoice';
		$document->flow_direction = 'In';
		$document->fk_element_type = 'invoice_supplier';
		$document->fk_element_id = 0;
		$document->tracking_idref = 'PROCESSED';
		$document->submittedat = dol_now();
		$document->updatedat = dol_now();
		$document->provider = $this->journalProviderName();
		$document->entity = 1;
		if ($this->storeProcessedDocument($document) < 0) {
			return array('res' => -1, 'message' => 'store failed');
		}

		return array('res' => 1, 'message' => 'processed');
	}

	/**
	 * @param	string	$flowId		Flow
	 * @return	string
	 */
	protected function collectedFlowVendorKey($flowId)
	{
		return $this->vendors[$flowId] ?? '';
	}

	/**
	 * Expose a protected method to the test.
	 *
	 * @param	string		$method		Method
	 * @param	mixed[]		$args		Arguments
	 * @return	mixed
	 */
	public function call($method, array $args = array())
	{
		return $this->$method(...$args);
	}
}


/**
 * Tests of the reception journal
 */
class ReceptionJournalTest extends CommonClassTest
{
	/** @var string[]	Flows whose stored documents are removed after the test */
	private $flowIds = array();
	/** @var ?string	Reception mode of the instance, put back after the test */
	private $receptionMode = null;

	/**
	 * @return	ReceptionJournalTestProvider
	 */
	private function provider()
	{
		global $db;

		$provider = new ReceptionJournalTestProvider($db);
		$provider->providerName = 'TESTJOURNAL';

		return $provider;
	}

	/**
	 * A flow of the access point, answered with the documents given.
	 *
	 * @param	ReceptionJournalTestProvider	$provider	Provider
	 * @param	string							$suffix		Distinguishes the flows of a test
	 * @param	string							$type		Flow type
	 * @param	array<string,?string>			$documents	Content by docType, null for a 404, '' for an empty body
	 * @param	string							$updatedAt	updatedAt of the flow
	 * @return	array<string,string>			The flow as the search lists it
	 */
	private function flow($provider, $suffix, $type = 'SupplierInvoice', array $documents = array(), $updatedAt = '2026-11-25T10:00:00.000000Z')
	{
		$flowId = 'tj_' . $suffix . '_' . getmypid();
		$this->flowIds[] = $flowId;
		$metadata = json_encode(array('flowId' => $flowId, 'flowType' => $type, 'flowDirection' => 'In', 'updatedAt' => $updatedAt, 'submittedAt' => $updatedAt, 'trackingId' => 'TRK-' . $suffix));
		$provider->answers[$flowId . '|Metadata'] = array('status_code' => 200, 'response' => $metadata);
		$documents += array('Converted' => '<?xml version="1.0"?><Invoice/>', 'Original' => '<?xml version="1.0"?><Invoice/>', 'ReadableView' => null);
		foreach ($documents as $docType => $content) {
			$provider->answers[$flowId . '|' . $docType] = ($content === null ? array('status_code' => 404, 'response' => null) : array('status_code' => 200, 'response' => $content));
		}

		return array('flowId' => $flowId, 'flowType' => $type, 'flowDirection' => 'In', 'updatedAt' => $updatedAt);
	}

	/**
	 * Each test starts from an empty journal for its access point: the processing reads all of it.
	 *
	 * @return	void
	 */
	protected function setUp(): void
	{
		global $conf, $db;

		parent::setUp();
		$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_document WHERE provider = 'TESTJOURNAL'");
		// The reception mode of the instance under test does not decide: each test sets the one it needs
		$this->receptionMode = $conf->global->EINVOICING_RECEPTION_MODE ?? null;
		unset($conf->global->EINVOICING_RECEPTION_MODE);
	}

	/**
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $conf;

		if ($this->receptionMode !== null) {
			$conf->global->EINVOICING_RECEPTION_MODE = $this->receptionMode;
		}
		foreach ($this->flowIds as $flowId) {
			Document::deleteStoredFlowFiles('TESTJOURNAL', $flowId);
		}
		$this->flowIds = array();
		parent::tearDown();
	}

	/**
	 * A collected flow is recorded as received with its documents, and its processing reads them
	 * from the disk: the access point is not asked again.
	 *
	 * @return	void
	 */
	public function testACollectedFlowIsProcessedFromItsStoredDocuments()
	{
		$provider = $this->provider();
		$flow = $this->flow($provider, 'stored', 'SupplierInvoice', array('Converted' => '<?xml version="1.0"?><Converted/>', 'ReadableView' => '%PDF-1.7 readable'));

		$res = $provider->collectFlow($flow);
		$this->assertSame(1, $res['res'], $res['message']);
		$record = $provider->fetchJournalRecord($flow['flowId']);
		$this->assertSame(Document::PROCESSING_RECEIVED, $record->processing_status);

		$dir = Document::flowStorageDir('TESTJOURNAL', $flow['flowId']);
		$this->assertFileExists($dir . '/Converted.xml');
		$this->assertFileExists($dir . '/ReadableView.pdf');
		$this->assertFileExists($dir . '/Metadata.json');

		$callsAfterCollect = count($provider->calls);
		$converted = $provider->fetchFlowData($flow['flowId'], 'Converted');
		$this->assertSame('<?xml version="1.0"?><Converted/>', $converted['response']);
		$this->assertSame(200, $converted['status_code']);
		$this->assertCount($callsAfterCollect, $provider->calls, 'the stored copy is read, the access point is not asked');
	}

	/**
	 * A document the access point refuses for good is remembered as refused, so the processing does
	 * not ask for it again either.
	 *
	 * @return	void
	 */
	public function testADocumentRefusedForGoodIsNotAskedAgain()
	{
		$provider = $this->provider();
		$flow = $this->flow($provider, 'refused');
		$provider->collectFlow($flow);

		$callsAfterCollect = count($provider->calls);
		$readable = $provider->fetchFlowData($flow['flowId'], 'ReadableView');
		$this->assertSame(404, $readable['status_code']);
		$this->assertCount($callsAfterCollect, $provider->calls);
	}

	/**
	 * A flow whose documents are not available yet is kept, waiting for them, and becomes received
	 * once the access point gives them.
	 *
	 * @return	void
	 */
	public function testAFlowWithoutItsDocumentsIsKeptUntilTheyCome()
	{
		$provider = $this->provider();
		$flow = $this->flow($provider, 'pending', 'SupplierInvoice', array('Converted' => '', 'Original' => ''));

		$res = $provider->collectFlow($flow);
		$this->assertSame(1, $res['res']);
		$this->assertSame(Document::PROCESSING_DOCS_PENDING, $provider->fetchJournalRecord($flow['flowId'])->processing_status);

		$provider->answers[$flow['flowId'] . '|Original'] = array('status_code' => 200, 'response' => '<?xml version="1.0"?><Invoice/>');
		$this->assertSame(1, $provider->call('collectPendingFlowDocuments'));
		$this->assertSame(Document::PROCESSING_RECEIVED, $provider->fetchJournalRecord($flow['flowId'])->processing_status);
	}

	/**
	 * A flow listed again is not collected twice.
	 *
	 * @return	void
	 */
	public function testAFlowListedAgainIsNotCollectedTwice()
	{
		global $db;

		$provider = $this->provider();
		$flow = $this->flow($provider, 'twice');

		$this->assertSame(1, $provider->collectFlow($flow)['res']);
		$this->assertSame(0, $provider->collectFlow($flow)['res']);

		$obj = $db->fetch_object($db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "einvoicing_document WHERE flow_id = '" . $db->escape($flow['flowId']) . "'"));
		$this->assertEquals(1, $obj->nb);
	}

	/**
	 * A flow taken by one run is not taken by another one.
	 *
	 * @return	void
	 */
	public function testAFlowIsProcessedByOneRunOnly()
	{
		$provider = $this->provider();
		$flow = $this->flow($provider, 'claim');
		$provider->collectFlow($flow);
		$record = $provider->fetchJournalRecord($flow['flowId']);

		$this->assertTrue($provider->call('claimCollectedFlow', array($record)));
		$this->assertFalse($provider->call('claimCollectedFlow', array($record)), 'the second run finds it taken');
	}

	/**
	 * By default the processing stops on the first failure, as it always did, and the flow stays in
	 * the journal in error, the ones behind it still received. A success writes onto the record of the
	 * flow and removes its stored documents.
	 *
	 * @return	void
	 */
	public function testTheProcessingStopsOnAFailureAndKeepsTheFlow()
	{
		global $conf;

		$provider = $this->provider();
		$first = $this->flow($provider, 'ok', 'SupplierInvoice', array(), '2026-11-25T09:00:00.000000Z');
		$failing = $this->flow($provider, 'ko', 'SupplierInvoice', array(), '2026-11-25T10:00:00.000000Z');
		$behind = $this->flow($provider, 'behind', 'SupplierInvoice', array(), '2026-11-25T11:00:00.000000Z');
		foreach (array($first, $failing, $behind) as $flow) {
			$provider->collectFlow($flow);
		}
		$provider->results[$failing['flowId']] = array('res' => -1, 'message' => 'Product not found');
		unset($conf->global->EINVOICING_RECEPTION_CONTINUE_ON_ERROR);

		$out = $provider->call('processCollectedFlows', array(null, 0));

		$this->assertSame(1, $out['error']);
		$this->assertSame(array($first['flowId'], $failing['flowId']), $provider->processed);
		$this->assertSame(Document::PROCESSING_IMPORTED, $provider->fetchJournalRecord($first['flowId'])->processing_status);
		$this->assertDirectoryDoesNotExist(Document::flowStorageDir('TESTJOURNAL', $first['flowId']), 'the documents of a processed flow are removed');
		$failed = $provider->fetchJournalRecord($failing['flowId']);
		$this->assertSame(Document::PROCESSING_ERROR, $failed->processing_status);
		$this->assertEquals(1, $failed->nb_attempts);
		$this->assertSame(Document::PROCESSING_RECEIVED, $provider->fetchJournalRecord($behind['flowId'])->processing_status);
		$this->assertDirectoryExists(Document::flowStorageDir('TESTJOURNAL', $failing['flowId']), 'the documents of a failed flow are kept');
	}

	/**
	 * With EINVOICING_RECEPTION_CONTINUE_ON_ERROR, the run goes on with the other vendors, while the
	 * invoices of the vendor that failed and the statuses of supplier invoices wait.
	 *
	 * @return	void
	 */
	public function testWithContinueOnErrorTheVendorThatFailedWaits()
	{
		global $conf;

		$provider = $this->provider();
		$failing = $this->flow($provider, 'v1a', 'SupplierInvoice', array(), '2026-11-25T09:00:00.000000Z');
		$sameVendor = $this->flow($provider, 'v1b', 'SupplierInvoice', array(), '2026-11-25T10:00:00.000000Z');
		$otherVendor = $this->flow($provider, 'v2', 'SupplierInvoice', array(), '2026-11-25T11:00:00.000000Z');
		$status = $this->flow($provider, 'lc', 'SupplierInvoiceLC', array(), '2026-11-25T12:00:00.000000Z');
		$customerStatus = $this->flow($provider, 'clc', 'CustomerInvoiceLC', array(), '2026-11-25T13:00:00.000000Z');
		foreach (array($failing, $sameVendor, $otherVendor, $status, $customerStatus) as $flow) {
			$provider->collectFlow($flow);
		}
		$provider->vendors = array($failing['flowId'] => 'id:111', $sameVendor['flowId'] => 'id:111', $otherVendor['flowId'] => 'id:222');
		$provider->results[$failing['flowId']] = array('res' => -1, 'message' => 'Product not found');
		$conf->global->EINVOICING_RECEPTION_CONTINUE_ON_ERROR = 1;

		try {
			$out = $provider->call('processCollectedFlows', array(null, 0));
		} finally {
			unset($conf->global->EINVOICING_RECEPTION_CONTINUE_ON_ERROR);
		}

		$this->assertSame(0, $out['error']);
		$this->assertSame(1, $out['failed']);
		$this->assertSame(2, $out['waiting']);
		$this->assertSame(array($failing['flowId'], $otherVendor['flowId'], $customerStatus['flowId']), $provider->processed);
		$this->assertSame(Document::PROCESSING_RECEIVED, $provider->fetchJournalRecord($sameVendor['flowId'])->processing_status);
		$this->assertSame(Document::PROCESSING_RECEIVED, $provider->fetchJournalRecord($status['flowId'])->processing_status);
	}

	/**
	 * A status the vendor sent about one of its invoices, as a CDAR naming that invoice.
	 *
	 * @param	string	$invoiceRef		Number of the invoice of the vendor
	 * @return	string
	 */
	private static function vendorStatusCdar($invoiceRef)
	{
		$template = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossDomainAcknowledgementAndResponse xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossDomainAcknowledgementAndResponse:100" xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100">
	<rsm:AcknowledgementDocument>
		<ram:ReferenceReferencedDocument>
			<ram:IssuerAssignedID>%s</ram:IssuerAssignedID>
			<ram:ProcessConditionCode>212</ram:ProcessConditionCode>
		</ram:ReferenceReferencedDocument>
	</rsm:AcknowledgementDocument>
</rsm:CrossDomainAcknowledgementAndResponse>
XML;

		return sprintf($template, $invoiceRef);
	}

	/**
	 * In reception mode 'validate', a received supplier invoice waits for a user instead of being
	 * imported, the status of the vendor about it waits for it, and the statuses about our own invoices
	 * are processed. Imported by the user, the invoice lets its status through on the next run.
	 *
	 * @return	void
	 */
	public function testInValidateModeASupplierInvoiceWaitsForAUser()
	{
		global $conf;

		$provider = $this->provider();
		$invoice = $this->flow($provider, 'val_inv', 'SupplierInvoice', array(), '2026-11-25T09:00:00.000000Z');
		$customerStatus = $this->flow($provider, 'val_clc', 'CustomerInvoiceLC', array(), '2026-11-25T10:00:00.000000Z');
		$vendorStatus = $this->flow($provider, 'val_lc', 'SupplierInvoiceLC', array('Original' => self::vendorStatusCdar('TJ-NOT-IMPORTED-' . getmypid())), '2026-11-25T11:00:00.000000Z');
		foreach (array($invoice, $customerStatus, $vendorStatus) as $flow) {
			$provider->collectFlow($flow);
		}
		$conf->global->EINVOICING_RECEPTION_MODE = 'validate';

		try {
			$out = $provider->call('processCollectedFlows', array(null, 0));

			$this->assertSame(1, $out['tovalidate']);
			$this->assertSame(1, $out['waiting']);
			$this->assertSame(array($customerStatus['flowId']), $provider->processed);
			$this->assertSame(Document::PROCESSING_TO_VALIDATE, $provider->fetchJournalRecord($invoice['flowId'])->processing_status);
			$this->assertSame(Document::PROCESSING_RECEIVED, $provider->fetchJournalRecord($vendorStatus['flowId'])->processing_status);

			// A second run leaves the invoice where it is
			$provider->call('processCollectedFlows', array(null, 0));
			$this->assertSame(array($customerStatus['flowId']), $provider->processed);

			$res = $provider->processJournalFlow((int) $provider->fetchJournalRecord($invoice['flowId'])->rowid);
			$this->assertSame(1, $res['res'], $res['message']);
			$this->assertSame(Document::PROCESSING_IMPORTED, $provider->fetchJournalRecord($invoice['flowId'])->processing_status);

			// Already imported: nothing to do
			$again = $provider->processJournalFlow((int) $provider->fetchJournalRecord($invoice['flowId'])->rowid);
			$this->assertSame(0, $again['res']);

			// No supplier invoice waits any more: the status is processed
			$provider->call('processCollectedFlows', array(null, 0));
			$this->assertSame(array($customerStatus['flowId'], $invoice['flowId'], $vendorStatus['flowId']), $provider->processed);
		} finally {
			unset($conf->global->EINVOICING_RECEPTION_MODE);
		}
	}

	/**
	 * In reception mode 'validate', an invoice whose import by a user failed keeps its error and its
	 * message, and the synchronization does not import it again behind the back of the user.
	 *
	 * @return	void
	 */
	public function testInValidateModeAFailedImportIsNotRetriedByTheSynchronization()
	{
		global $conf;

		$provider = $this->provider();
		$invoice = $this->flow($provider, 'val_ko', 'SupplierInvoice');
		$provider->collectFlow($invoice);
		$provider->results[$invoice['flowId']] = array('res' => -1, 'message' => 'Product not found');
		$conf->global->EINVOICING_RECEPTION_MODE = 'validate';

		try {
			$provider->call('processCollectedFlows', array(null, 0));
			$rowid = (int) $provider->fetchJournalRecord($invoice['flowId'])->rowid;

			$res = $provider->processJournalFlow($rowid);
			$this->assertSame(-1, $res['res']);
			$this->assertStringContainsString('Product not found', $res['message']);
			$this->assertSame(Document::PROCESSING_ERROR, $provider->fetchJournalRecord($invoice['flowId'])->processing_status);

			$provider->call('processCollectedFlows', array(null, 0));
			$this->assertSame(array($invoice['flowId']), $provider->processed, 'imported once, by the user');
			$this->assertSame(Document::PROCESSING_ERROR, $provider->fetchJournalRecord($invoice['flowId'])->processing_status);
		} finally {
			unset($conf->global->EINVOICING_RECEPTION_MODE);
		}
	}

	/**
	 * A record written by an older version, or by a provider that does not collect, is a processed flow.
	 *
	 * @return	void
	 */
	public function testARecordWrittenInOneGoIsProcessed()
	{
		global $db, $user;

		$document = new Document($db);
		$document->date_creation = dol_now();
		$document->fk_user_creat = $user->id;
		$document->flow_id = 'tj_oneshot_' . getmypid();
		$document->submittedat = dol_now();
		$document->provider = 'TESTJOURNAL';
		$document->entity = 1;
		$this->assertGreaterThan(0, $document->create($user, 1));

		$this->assertSame(Document::PROCESSING_IMPORTED, $document->processing_status);
	}

	/**
	 * A draft imported from a received flow is deleted: the flow waits for validation again, with the
	 * e-invoice the import had attached to the draft copied back. Without it, the flow waits for its
	 * documents, which the next synchronization asks the access point for.
	 *
	 * @return	void
	 */
	public function testADeletedDraftSendsItsFlowBackToValidation()
	{
		global $conf, $db, $user;

		$provider = $this->provider();
		$flow = $this->flow($provider, 'draft');
		$provider->collectFlow($flow);
		$provider->call('processCollectedFlows', array(null, 0));
		$this->assertSame(Document::PROCESSING_IMPORTED, $provider->fetchJournalRecord($flow['flowId'])->processing_status);

		// The draft the flow was imported into, with the e-invoice the import attached to it
		$draft = new FactureFournisseur($db);
		$draft->id = 990000 + (getmypid() % 9999);
		$draft->ref = '(PROVTJ' . getmypid() . ')';
		$draft->entity = 1;
		$db->query("UPDATE " . MAIN_DB_PREFIX . "einvoicing_document SET fk_element_id = " . ((int) $draft->id) . " WHERE flow_id = '" . $db->escape($flow['flowId']) . "'");
		$dir = $conf->fournisseur->facture->dir_output . '/' . get_exdir($draft->id, 2, 0, 0, $draft, 'invoice_supplier') . dol_sanitizeFileName($draft->ref);
		dol_mkdir($dir);
		$name = dol_sanitizeFileName($draft->ref) . '-F001_einvoice.xml';
		file_put_contents($dir . '/' . $name, '<?xml version="1.0"?><Invoice/>');
		$ecmfile = new EcmFiles($db);
		$ecmfile->filepath = preg_replace('/^' . preg_quote(DOL_DATA_ROOT . '/', '/') . '/', '', $dir);
		$ecmfile->filename = $name;
		$ecmfile->label = md5($name);
		$ecmfile->fullpath_orig = $name;
		$ecmfile->gen_or_uploaded = 'imported';
		$ecmfile->entity = 1;
		$this->assertGreaterThan(0, $ecmfile->create($user));

		try {
			$this->assertSame(1, Document::returnImportedFlowsOfDeletedDraft($db, $draft, 'TESTJOURNAL'));
			$this->assertSame(Document::PROCESSING_TO_VALIDATE, $provider->fetchJournalRecord($flow['flowId'])->processing_status);
			$stored = $provider->readStoredFlowDocument($flow['flowId'], 'Converted');
			$this->assertSame('<?xml version="1.0"?><Invoice/>', $stored['response'] ?? null);

			// A second flow of a draft with nothing attached waits for its documents
			$ecmfile->delete($user);
			dol_delete_file($dir . '/' . $name);
			Document::deleteStoredFlowFiles('TESTJOURNAL', $flow['flowId']);
			$this->assertSame(1, Document::returnImportedFlowsOfDeletedDraft($db, $draft, 'TESTJOURNAL'));
			$this->assertSame(Document::PROCESSING_DOCS_PENDING, $provider->fetchJournalRecord($flow['flowId'])->processing_status);
		} finally {
			if ($ecmfile->id > 0) {
				$ecmfile->delete($user);
			}
			dol_delete_dir_recursive($dir);
		}
	}

	/**
	 * The documents left with a flow that is imported (a draft whose deletion failed after they were
	 * copied back) are removed by the next synchronization.
	 *
	 * @return	void
	 */
	public function testDocumentsLeftWithAnImportedFlowAreRemoved()
	{
		$provider = $this->provider();
		$flow = $this->flow($provider, 'orphan');
		$provider->collectFlow($flow);
		$provider->call('processCollectedFlows', array(null, 0));
		Document::writeFlowChoices('TESTJOURNAL', $flow['flowId'], array('socid' => 1));
		$this->assertDirectoryExists(Document::flowStorageDir('TESTJOURNAL', $flow['flowId']));

		$this->assertSame(1, $provider->call('removeOrphanStoredFlowFiles'));
		$this->assertDirectoryDoesNotExist(Document::flowStorageDir('TESTJOURNAL', $flow['flowId']));
	}
}
