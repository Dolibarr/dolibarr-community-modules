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
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/IncomingFlowChoicesTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for Document::listIncomingFlowsForMapping(), the list of flows the
 *                  manual product mapping (einvoicing/product_mapping.php) can be started from.
 *                  A flow is worth mapping on both sides of the import, so the list holds the received
 *                  supplier invoices of the reception journal, the ones not imported yet first.
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db;

// See RecipientDirectoryTest.php for why DOLIBARR_HTDOCS is honoured before the relative path.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
dol_include_once('einvoicing/class/document.class.php');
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
 * Tests on the list of flows offered by the manual product mapping.
 *
 * Every row is written inside the transaction CommonClassTest opens for the class and rolls back
 * afterwards, so a run leaves nothing behind.
 */
class IncomingFlowChoicesTest extends CommonClassTest
{
	/** @var string Flow received and not imported yet */
	const FLOW_WAITING = 'i_test1050_waiting';
	/** @var string Flow received and imported */
	const FLOW_IMPORTED = 'i_test1050_imported';
	/** @var string Flow of a document sent by us */
	const FLOW_OUTGOING = 'ie_test1050_sent';

	/**
	 * Write a row in the reception journal.
	 *
	 * @param	string	$flowid		Flow id assigned by the platform
	 * @param	string	$status		Processing status of the flow
	 * @param	string	$direction	'In' for a received document, 'Out' for one we sent
	 * @return	void
	 */
	private function receiveFlow($flowid, $status = Document::PROCESSING_IMPORTED, $direction = 'In')
	{
		global $db, $user, $conf;

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "einvoicing_document";
		$sql .= " (entity, provider, flow_id, flow_direction, flow_type, tracking_idref, status, processing_status, submittedat, date_creation, fk_user_creat)";
		$sql .= " VALUES (" . ((int) $conf->entity) . ", 'TEST', '" . $db->escape($flowid) . "', '" . $db->escape($direction) . "', 'SupplierInvoice', 'FA-1050-2', 0,";
		$sql .= " '" . $db->escape($status) . "', '" . $db->idate(dol_now()) . "', '" . $db->idate(dol_now()) . "', " . ((int) $user->id) . ")";

		$this->assertNotFalse($db->query($sql), 'Could not record the received document: ' . $db->lasterror());
	}

	/**
	 * The flows the mapping page offers, read as a map of flow id to entry.
	 *
	 * @return	array<string,array<string,mixed>>	Entries, keyed by flow id
	 */
	private function offeredFlows()
	{
		global $db;

		$offered = array();
		foreach (Document::listIncomingFlowsForMapping($db, 200) as $flow) {
			$this->assertArrayNotHasKey($flow['flowid'], $offered, 'The flow ' . $flow['flowid'] . ' is offered twice');
			$offered[$flow['flowid']] = $flow;
		}

		return $offered;
	}

	/**
	 * A flow not imported yet and a flow already imported are both worth mapping: the first is waiting
	 * for its products, the second is where a mapping is prepared for the next invoice of that vendor.
	 * The one not imported comes first, with its state.
	 *
	 * @return void
	 */
	public function testAFlowNotImportedYetComesFirstWithItsState()
	{
		$this->receiveFlow(self::FLOW_IMPORTED);
		$this->receiveFlow(self::FLOW_WAITING, Document::PROCESSING_TO_VALIDATE);

		$offered = $this->offeredFlows();

		$this->assertArrayHasKey(self::FLOW_WAITING, $offered, 'A flow not imported yet is not offered');
		$this->assertArrayHasKey(self::FLOW_IMPORTED, $offered, 'A flow already imported is not offered');
		$this->assertEquals(1, $offered[self::FLOW_WAITING]['pending'], 'A flow not imported yet is not reported as pending');
		$this->assertEquals('EInvoiceProcessingToValidate', $offered[self::FLOW_WAITING]['reason'], 'A flow not imported yet does not carry its state');
		$this->assertEquals(0, $offered[self::FLOW_IMPORTED]['pending'], 'A flow already imported is reported as pending');
		$order = array_keys($offered);
		$this->assertLessThan(array_search(self::FLOW_IMPORTED, $order, true), array_search(self::FLOW_WAITING, $order, true), 'A flow not imported yet is not offered first');
	}

	/**
	 * A document we sent carries no vendor product reference to map: the list is about what we receive.
	 *
	 * @return void
	 */
	public function testADocumentWeSentIsNotOffered()
	{
		$this->receiveFlow(self::FLOW_OUTGOING, Document::PROCESSING_TO_VALIDATE, 'Out');

		$this->assertArrayNotHasKey(self::FLOW_OUTGOING, $this->offeredFlows(), 'A document we sent is offered to the product mapping');
	}
}
