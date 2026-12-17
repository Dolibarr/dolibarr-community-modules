<?php
/* Copyright (C) 2026 Pierre Grasswill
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
 * along with this program. If not, see https://www.gnu.org/licenses/
 */

/**
 *      \file       test/phpunit/EsalinkPDPProviderTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for EsalinkPDPProvider::syncFlows(): a run walks past a full batch of
 *                  already-processed flows instead of stalling on it (issue #1340).
 *      \remarks    To run this script as CLI: phpunit filename.php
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
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/protocols/AbstractProtocol.class.php');
dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
dol_include_once('einvoicing/class/providers/EsalinkPDPProvider.class.php');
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
 * Esalink provider answering from memory, the way flows/search does: updatedAt ascending,
 * updatedAfter exclusive, at most 'limit' rows, and the count of the whole window in 'total'.
 */
class EsalinkPDPProviderTestFake extends EsalinkPDPProvider
{
	/** @var array<int,array<string,mixed>> Flows held by the platform, sorted by updatedAt */
	public $fakeFlows = array();
	/** @var string[] Flow ids syncFlow() was asked for */
	public $synced = array();

	/**
	 * @param	string		$resource		Resource
	 * @param	'POST'|'GET'|'HEAD'|'PUT'|'PUTALREADYFORMATED'|'POSTALREADYFORMATED'|'DELETE'	$method	HTTP method
	 * @param	string|false|array<string,mixed>	$params	Body of the request
	 * @param	array<string,string>	$extraHeaders	Headers
	 * @param	string|null	$callType		Call type
	 * @return	array{status_code:int,response:null|string|array<string,mixed>|mixed,call_id?:?string}	Answer of the search
	 */
	public function callApi($resource, $method, $params = false, $extraHeaders = [], $callType = '')
	{
		$query = json_decode((string) $params, true);
		$after = (string) $query['where']['updatedAfter'];
		$window = array();
		foreach ($this->fakeFlows as $flow) {
			if (strcmp($flow['updatedAt'], $after) > 0) {
				$window[] = $flow;
			}
		}
		$limit = (int) ($query['limit'] ?? 25);

		return array('status_code' => 200, 'call_id' => null, 'response' => array('total' => count($window), 'limit' => $limit, 'results' => array_slice($window, 0, $limit)));
	}

	/**
	 * @param	string		$flowId		Flow id
	 * @param	string|null	$call_id	Call id
	 * @return	array{res:int<-1,1>, message:string, postponeflow?:int, actioncode?:string|null, actionurl?:string|null, action?:string|null, actiondata?:array<string,mixed>, businessmessage?:string}	Status, as the real syncFlow() returns it
	 */
	public function syncFlow($flowId, $call_id = null)
	{
		$this->synced[] = $flowId;
		EsalinkPDPProviderTest::storeFlow($this->db, $flowId);

		return array('res' => 1, 'message' => '');
	}
}

/**
 * Esalink provider answering the metadata of one flow from memory, so the real syncFlow() runs.
 */
class EsalinkPDPProviderTestMetadataFake extends EsalinkPDPProvider
{
	/** @var array<string,mixed> Metadata the platform returns for the flow */
	public $fakeMetadata = array();

	/**
	 * @param	string		$resource		Resource
	 * @param	'POST'|'GET'|'HEAD'|'PUT'|'PUTALREADYFORMATED'|'POSTALREADYFORMATED'|'DELETE'	$method	HTTP method
	 * @param	string|false|array<string,mixed>	$params	Body of the request
	 * @param	array<string,string>	$extraHeaders	Headers
	 * @param	string|null	$callType		Call type
	 * @return	array{status_code:int,response:null|string|array<string,mixed>|mixed,call_id?:?string}	Metadata of the flow
	 */
	public function callApi($resource, $method, $params = false, $extraHeaders = [], $callType = '')
	{
		return array('status_code' => 200, 'call_id' => null, 'response' => json_encode($this->fakeMetadata));
	}
}

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class EsalinkPDPProviderTest extends CommonClassTest
{
	/**
	 * Record a flow as already processed.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	string	$flowId	Flow id
	 * @return	void
	 */
	public static function storeFlow($db, $flowId)
	{
		global $conf, $user;

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "einvoicing_document";
		$sql .= " (entity, provider, flow_id, flow_direction, flow_type, status, submittedat, date_creation, fk_user_creat)";
		$sql .= " VALUES (" . ((int) $conf->entity) . ", 'ESALINK', '" . $db->escape($flowId) . "', 'In', 'SupplierInvoice', 0,";
		$sql .= " '" . $db->idate(dol_now()) . "', '" . $db->idate(dol_now()) . "', " . ((int) $user->id) . ")";
		$db->query($sql);
	}

	/**
	 * 100 flows already processed fill the first batch of the window: the 30 new ones behind them,
	 * one of which shares the updatedAt of the last processed flow, must still be synchronized.
	 *
	 * @return	void
	 */
	public function testAFullBatchOfProcessedFlowsDoesNotStallTheRun()
	{
		global $db, $conf;

		$prefix = 'q1340-' . uniqid() . '-';
		$provider = new EsalinkPDPProviderTestFake($db);
		$provider->providerName = 'ESALINK';
		$new = array();
		for ($n = 0; $n < 130; $n++) {
			$flowId = $prefix . $n;
			// Flows 99 and 100 share their updatedAt: the batch boundary falls inside the group.
			$second = ($n == 100 ? 99 : $n);
			$provider->fakeFlows[] = array('flowId' => $flowId, 'flowDirection' => 'In', 'flowType' => 'SupplierInvoice',
				'updatedAt' => '2026-12-01T10:' . sprintf('%02d:%02d', intdiv($second, 60), $second % 60) . '.000000Z');
			if ($n < 100) {
				self::storeFlow($db, $flowId);
			} else {
				$new[] = $flowId;
			}
		}

		$savedSize = getDolGlobalString('EINVOICING_FLOWS_SYNC_CALL_SIZE');
		$conf->global->EINVOICING_FLOWS_SYNC_CALL_SIZE = 100;
		try {
			$result = $provider->syncFlows(dol_mktime(0, 0, 0, 12, 1, 2026, 'gmt'), 100);
		} finally {
			$conf->global->EINVOICING_FLOWS_SYNC_CALL_SIZE = $savedSize;
			$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_document WHERE flow_id LIKE '" . $db->escape($prefix) . "%'");
		}

		$this->assertSame(1, $result['res'], implode(' / ', $result['details']));
		$this->assertSame($new, $provider->synced, 'every new flow behind the processed ones, once each');
		$this->assertSame(30, $result['syncedFlows']);
	}

	/**
	 * The operator's ceiling counts flows synchronized, not flows looked at.
	 *
	 * @return	void
	 */
	public function testTheCeilingCountsSynchronizedFlows()
	{
		global $db;

		$prefix = 'q1340c-' . uniqid() . '-';
		$provider = new EsalinkPDPProviderTestFake($db);
		$provider->providerName = 'ESALINK';
		for ($n = 0; $n < 30; $n++) {
			$provider->fakeFlows[] = array('flowId' => $prefix . $n, 'flowDirection' => 'In', 'flowType' => 'SupplierInvoice',
				'updatedAt' => '2026-12-01T10:00:' . sprintf('%02d', $n) . '.000000Z');
			if ($n < 10) {
				self::storeFlow($db, $prefix . $n);
			}
		}

		try {
			$result = $provider->syncFlows(dol_mktime(0, 0, 0, 12, 1, 2026, 'gmt'), 5);
		} finally {
			$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_document WHERE flow_id LIKE '" . $db->escape($prefix) . "%'");
		}

		$this->assertSame(1, $result['res'], implode(' / ', $result['details']));
		$this->assertSame(5, $result['syncedFlows']);
		$this->assertSame($prefix . '10', $provider->synced[0]);
	}

	/** @var Facture[] Invoices created by the current test */
	private $createdInvoices = array();
	/** @var string[] Flows synchronized by the current test */
	private $createdFlowIds = array();

	/**
	 * Delete what the current test created.
	 *
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $db, $user;

		foreach ($this->createdFlowIds as $flowId) {
			$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_document WHERE flow_id = '" . $db->escape($flowId) . "'");
		}
		foreach ($this->createdInvoices as $invoice) {
			$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_extlinks WHERE element_id = " . ((int) $invoice->id) . " AND element_type = 'facture'");
			$socid = $invoice->socid;
			$invoice->delete($user);
			$thirdparty = new Societe($db);
			$thirdparty->delete($socid, $user);
		}
		$this->createdInvoices = array();
		$this->createdFlowIds = array();

		parent::tearDown();
	}

	/**
	 * Create a draft customer invoice.
	 *
	 * @return	Facture		The invoice
	 */
	private function createCustomerInvoice()
	{
		global $db, $user;

		$thirdparty = new Societe($db);
		$thirdparty->name = 'EINV untyped flow ' . uniqid();
		$thirdparty->client = 1;
		$thirdparty->code_client = 'EINVUF' . strtoupper(substr(md5(uniqid('', true)), 0, 6));
		$thirdparty->country_id = 1;
		$thirdparty->country_code = 'FR';
		$this->assertGreaterThan(0, $thirdparty->create($user), 'the customer is created: ' . $thirdparty->error);

		$invoice = new Facture($db);
		$invoice->socid = $thirdparty->id;
		$invoice->type = Facture::TYPE_STANDARD;
		$invoice->date = dol_now();
		$this->assertGreaterThan(0, $invoice->create($user), 'the invoice is created: ' . $invoice->error);
		$invoice->fetch($invoice->id);
		$this->createdInvoices[] = $invoice;

		return $invoice;
	}

	/**
	 * Run the real syncFlow() on a flow without flowType and return the stored flow row.
	 *
	 * @param	array<string,mixed>		$metadata	Metadata the platform returns
	 * @return	object						Row of einvoicing_document
	 */
	private function syncUntypedFlow($metadata)
	{
		global $db, $conf;

		$provider = new EsalinkPDPProviderTestMetadataFake($db);
		$provider->providerName = 'ESALINK';
		// submittedAt is required to store the flow, as on the platform
		$provider->fakeMetadata = $metadata + array('submittedAt' => '2026-12-01T10:00:00.000000Z', 'updatedAt' => '2026-12-01T10:00:00.000000Z');
		$this->createdFlowIds[] = $metadata['flowId'];

		$savedProvider = getDolGlobalString('EINVOICING_PDP');
		$conf->global->EINVOICING_PDP = 'ESALINK';
		try {
			$result = $provider->syncFlow($metadata['flowId']);
		} finally {
			$conf->global->EINVOICING_PDP = $savedProvider;
		}
		$this->assertSame(1, $result['res'], $result['message']);

		$resql = $db->query("SELECT fk_element_id, fk_element_type, tracking_idref FROM " . MAIN_DB_PREFIX . "einvoicing_document WHERE flow_id = '" . $db->escape($metadata['flowId']) . "'");
		$row = $db->fetch_object($resql);
		$this->assertNotEmpty($row, 'the flow is stored');

		return $row;
	}

	/**
	 * An outgoing flow still pending, without flowType, carries in its trackingId the ref the module
	 * gave it at sending: it is linked to that invoice.
	 *
	 * @return	void
	 */
	public function testAnUntypedFlowWithTrackingIdIsLinkedToItsInvoice()
	{
		$invoice = $this->createCustomerInvoice();

		$row = $this->syncUntypedFlow(array(
			'flowId' => 'untyped-' . uniqid(),
			'trackingId' => $invoice->ref,
			'flowDirection' => 'Out',
			'acknowledgement' => array('status' => 'Pending'),
		));

		$this->assertSame('facture', $row->fk_element_type);
		$this->assertEquals($invoice->id, $row->fk_element_id, 'the flow is linked to its invoice');
		$this->assertSame($invoice->ref, $row->tracking_idref);
	}

	/**
	 * The Error acknowledgement of such a flow is reported on the invoice it carries the ref of.
	 *
	 * @return	void
	 */
	public function testAnUntypedErrorFlowWithTrackingIdIsReportedOnItsInvoice()
	{
		global $db;

		$invoice = $this->createCustomerInvoice();
		$flowId = 'untyped-err-' . uniqid();

		$row = $this->syncUntypedFlow(array(
			'flowId' => $flowId,
			'trackingId' => $invoice->ref,
			'flowDirection' => 'Out',
			'acknowledgement' => array('status' => 'Error', 'details' => array(array('reasonCode' => 'X', 'reasonMessage' => 'Rejected for test'))),
		));
		$this->assertEquals($invoice->id, $row->fk_element_id);

		$resql = $db->query("SELECT syncstatus, flow_id FROM " . MAIN_DB_PREFIX . "einvoicing_extlinks WHERE element_id = " . ((int) $invoice->id) . " AND element_type = 'facture'");
		$link = $db->fetch_object($resql);
		$this->assertNotEmpty($link, 'the error is recorded on the invoice');
		$this->assertEquals(EInvoicing::STATUS_ERROR, $link->syncstatus);
		$this->assertSame($flowId, $link->flow_id);
	}
}
