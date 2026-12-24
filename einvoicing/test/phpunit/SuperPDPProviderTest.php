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
 *      \file       test/phpunit/SuperPDPProviderTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for SuperPDPProvider::syncFlows(): a flow resolved from the manual-action
 *                  queue is linked to the supplier invoice it created, not to the status syncFlow()
 *                  returns (issue #1288).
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
dol_include_once('einvoicing/class/protocols/AbstractProtocol.class.php');
dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
dol_include_once('einvoicing/class/providers/SuperPDPProvider.class.php');
dol_include_once('einvoicing/class/einvoicingsyncpending.class.php');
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
 * SuperPDP provider answering from memory: the search returns the given flows once, their documents
 * are collected without asking the access point, and syncFlow() books each of them the way the real
 * import does (the journal row of the flow linked to its element).
 */
class SuperPDPProviderTestFake extends SuperPDPProvider
{
	/** @var array<int,array<string,mixed>> Flows the search returns */
	public $fakeFlows = array();
	/** @var array<string,int> Element id booked per flow id, 0 for a flow that creates nothing */
	public $fakeElementIds = array();
	/** @var int Number of searches answered */
	private $searches = 0;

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
		$this->searches++;
		return array('status_code' => 200, 'call_id' => null, 'response' => array('results' => ($this->searches == 1 ? $this->fakeFlows : array())));
	}

	/**
	 * No document is asked to the access point: the flow is described by its listing only.
	 *
	 * @param	string	$flowId 		Flow id
	 * @param	string	$docType 		Document type
	 * @param	string	$callType		Call type
	 * @return	array{status_code:int,response:null|string|array<string,mixed>,errorCode?:string,errorMessage?:string,id?:int,call_id?:string}	Not found
	 */
	protected function fetchFlowDataFromApi($flowId, $docType, $callType = '')
	{
		return array('status_code' => 404, 'response' => null);
	}

	/**
	 * The documents of a flow count as collected, so the flow is processed in the same run.
	 *
	 * @param	string	$flowId			Flow id
	 * @param	string	$flowType		Flow type
	 * @param	string	$flowDirection	'In' or 'Out'
	 * @return	bool					Always true
	 */
	protected function collectFlowDocuments($flowId, $flowType, $flowDirection)
	{
		return true;
	}

	/**
	 * @param	string		$flowId		Flow id
	 * @param	string|null	$call_id	Call id
	 * @return	array{res:int<-1,1>, message:string, postponeflow?:int, actioncode?:string|null, actionurl?:string|null, action?:string|null, actiondata?:array<string,mixed>, businessmessage?:string}	Status, as the real syncFlow() returns it
	 */
	public function syncFlow($flowId, $call_id = null)
	{
		global $conf;

		$elementId = (int) $this->fakeElementIds[$flowId];
		if ($elementId > 0) {
			// The collect recorded the flow in the journal: the import links that row to the invoice
			$sql = "UPDATE " . MAIN_DB_PREFIX . "einvoicing_document";
			$sql .= " SET fk_element_type = 'invoice_supplier', fk_element_id = " . $elementId;
			$sql .= " WHERE entity = " . ((int) $conf->entity) . " AND flow_id = '" . $this->db->escape($flowId) . "'";
			$this->db->query($sql);
		}

		return array('res' => ($elementId > 0 ? 1 : 0), 'message' => '');
	}
}

/**
 * SuperPDP provider whose access point lives on a host name that never resolves (RFC 2606 reserves .invalid),
 * holding a valid token so that callApi() goes straight to the request.
 */
class SuperPDPProviderUnresolvedHostFake extends SuperPDPProvider
{
	/**
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->tokenData = array('token' => 'test-token', 'refresh_token' => '', 'token_expires_at' => dol_now() + 3600);
	}

	/**
	 * @param	string	$mode	Mode
	 * @return	string			URL of the access point, on a host that does not resolve
	 */
	public function getApiUrl($mode = 'api')
	{
		return 'https://einvoicing-test-host.invalid/';
	}
}

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class SuperPDPProviderTest extends CommonClassTest
{
	/**
	 * A queued incoming flow that finally imports keeps the id of the supplier invoice it created. A flow
	 * that created nothing gets no link at all, rather than the type of an invoice it does not have.
	 *
	 * @return	void
	 */
	public function testAResolvedQueuedFlowIsLinkedToTheInvoiceItCreated()
	{
		global $db, $conf, $user;

		$savedQueue = getDolGlobalString('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE');
		$conf->global->EINVOICING_ENABLE_MANUAL_ACTION_QUEUE = 1;
		// The flows are imported in the same run, not left in the reception journal to validate
		$savedMode = $conf->global->EINVOICING_RECEPTION_MODE ?? null;
		unset($conf->global->EINVOICING_RECEPTION_MODE);
		$invoiceFlow = 'q1288-inv-' . uniqid();
		$statusFlow = 'q1288-lc-' . uniqid();
		$invoiceId = 987654321;

		$provider = new SuperPDPProviderTestFake($db);
		$provider->providerName = 'SUPERPDP';
		$provider->fakeElementIds = array($invoiceFlow => $invoiceId, $statusFlow => 0);
		$rows = array();
		try {
			foreach (array($invoiceFlow, $statusFlow) as $n => $flowId) {
				$flow = array('flowId' => $flowId, 'flowDirection' => 'In', 'flowType' => 'SupplierInvoice', 'updatedAt' => '2026-12-01T10:00:0' . $n . '.000000Z');
				$provider->fakeFlows[] = $flow;
				$this->assertGreaterThan(0, (new EInvoicingSyncPending($db))->queueFromFlow($flow, 'SUPERPDP', 'THIRDPARTY_NOT_FOUND', '', array(), $user));
			}

			$result = $provider->syncFlows();

			foreach (array($invoiceFlow, $statusFlow) as $flowId) {
				$pending = new EInvoicingSyncPending($db);
				$this->assertGreaterThan(0, $pending->fetchByFlowId($flowId, 'SUPERPDP'));
				$rows[$flowId] = $pending;
			}
		} finally {
			$conf->global->EINVOICING_ENABLE_MANUAL_ACTION_QUEUE = $savedQueue;
			if ($savedMode !== null) {
				$conf->global->EINVOICING_RECEPTION_MODE = $savedMode;
			}
			foreach (array('einvoicing_document', 'einvoicing_sync_pending') as $table) {
				$db->query("DELETE FROM " . MAIN_DB_PREFIX . $table . " WHERE flow_id IN ('" . $db->escape($invoiceFlow) . "', '" . $db->escape($statusFlow) . "')");
			}
		}

		$this->assertSame(1, $result['res'], implode(' / ', $result['details']));
		$this->assertSame(EInvoicingSyncPending::STATUS_RESOLVED, (int) $rows[$invoiceFlow]->status);
		$this->assertSame('invoice_supplier', (string) $rows[$invoiceFlow]->fk_element_type);
		$this->assertSame($invoiceId, (int) $rows[$invoiceFlow]->fk_element_id, 'the invoice created, not the status 1');
		$this->assertSame(EInvoicingSyncPending::STATUS_RESOLVED, (int) $rows[$statusFlow]->status);
		$this->assertEmpty($rows[$statusFlow]->fk_element_type, 'a flow that created no invoice is not typed as one');
		$this->assertEmpty($rows[$statusFlow]->fk_element_id);
	}

	/**
	 * EU PROXY only swaps the host of the SuperPDP API URLs: paths are kept, and an entry that is not an
	 * API URL (the public web site, the credentials) is left as it is.
	 *
	 * @return	void
	 */
	public function testEuProxySwapsOnlyTheApiHost()
	{
		$config = array(
			'provider_url'  => 'https://superpdp.tech/',
			'prod_auth_url' => 'https://api.superpdp.tech/oauth2/',
			'test_auth_url' => 'https://api.superpdp.tech/oauth2/',
			'prod_api_url'  => 'https://api.superpdp.tech/afnor-flow/v1/',
			'test_api_url'  => 'https://api.superpdp.tech/afnor-flow/v1/',
			'ap_api_url'    => 'https://api.superpdp.tech/v1.beta/',
			'prod_afnor_directory_url' => 'https://api.superpdp.tech/afnor-directory/',
			'test_afnor_directory_url' => 'https://api.superpdp.tech/afnor-directory/',
			'client_id'     => 'api.superpdp.tech/',
		);

		$proxied = SuperPDPProvider::applyEuProxy($config);

		$this->assertSame('https://euproxy.superpdp.tech/oauth2/', $proxied['prod_auth_url']);
		$this->assertSame('https://euproxy.superpdp.tech/oauth2/', $proxied['test_auth_url']);
		$this->assertSame('https://euproxy.superpdp.tech/afnor-flow/v1/', $proxied['prod_api_url']);
		$this->assertSame('https://euproxy.superpdp.tech/afnor-flow/v1/', $proxied['test_api_url']);
		$this->assertSame('https://euproxy.superpdp.tech/v1.beta/', $proxied['ap_api_url']);
		$this->assertSame('https://euproxy.superpdp.tech/afnor-directory/', $proxied['prod_afnor_directory_url']);
		$this->assertSame('https://euproxy.superpdp.tech/afnor-directory/', $proxied['test_afnor_directory_url']);
		$this->assertSame('https://superpdp.tech/', $proxied['provider_url'], 'the public web site is not proxied');
		$this->assertSame('api.superpdp.tech/', $proxied['client_id'], 'only URL entries are rewritten');
		$this->assertSame($proxied, SuperPDPProvider::applyEuProxy($proxied), 'applying it twice changes nothing');
	}

	/**
	 * A call that never reached the access point (its host name does not resolve) says so: the curl error is in the
	 * response kept for the call log and in the description of the failure. It used to read as a bare "Error 400 - ",
	 * an HTTP code the access point never sent.
	 *
	 * @return	void
	 */
	public function testACallThatNeverLeftTheInstanceGivesTheCurlError()
	{
		global $db;

		$provider = new SuperPDPProviderUnresolvedHostFake($db);
		// No call type: nothing is written to the call log, only the answer is checked
		$response = $provider->callApi('flows/search', 'POST', '{}');

		$this->assertNotEquals(200, $response['status_code']);
		$this->assertNotEmpty($response['curl_error_no'], 'getURLContent() reports a curl error');
		$this->assertStringContainsString('Curl error ' . $response['curl_error_no'], $response['response'], 'the response kept for the call log names the curl error');
		$this->assertStringContainsString('Curl error ' . $response['curl_error_no'], SuperPDPProvider::describeFailedCall($response));
	}

	/**
	 * The description of a failed call gives the HTTP code, then the error of the access point, then the curl error.
	 *
	 * @return	void
	 */
	public function testDescribeFailedCall()
	{
		$this->assertSame('HTTP 400', SuperPDPProvider::describeFailedCall(array('status_code' => 400, 'response' => 'Error 400 - ')));
		$this->assertSame('HTTP 422 - INVALID_DATE - updatedAfter is not a date', SuperPDPProvider::describeFailedCall(array('status_code' => 422, 'errorCode' => 'INVALID_DATE', 'errorMessage' => 'updatedAfter is not a date')));
		$this->assertSame('HTTP 400 - Curl error 1 - Failed to resolve the host name api.example.com', SuperPDPProvider::describeFailedCall(array('status_code' => 400, 'curl_error_no' => 1, 'curl_error_msg' => 'Failed to resolve the host name api.example.com')));

		// The curl error alone, as the call log of both providers shows it
		$this->assertSame('', SuperPDPProvider::describeCurlError(array('status_code' => 400)));
		$this->assertSame('Curl error 7', SuperPDPProvider::describeCurlError(array('curl_error_no' => 7)));
		$this->assertSame('Curl error 1 - Failed to resolve the host name api.example.com', SuperPDPProvider::describeCurlError(array('curl_error_no' => 1, 'curl_error_msg' => 'Failed to resolve the host name api.example.com')));
	}
}
