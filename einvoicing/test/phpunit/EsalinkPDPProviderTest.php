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
}
