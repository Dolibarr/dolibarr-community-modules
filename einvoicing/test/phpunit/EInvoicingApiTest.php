<?php
/*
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
 *      \file       test/phpunit/EInvoicingApiTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the REST API of the module (class/api_einvoicing.class.php).
 *      \remarks    To run this script as CLI: phpunit filename.php
 *
 * The methods of the API class are called directly, the way Restler calls them once it has
 * authenticated the request: DolibarrApiAccess::$user is the user the API key belongs to.
 */

use Luracast\Restler\RestException;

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
require_once DOL_DOCUMENT_ROOT . '/api/class/api.class.php';
require_once DOL_DOCUMENT_ROOT . '/api/class/api_access.class.php';
dol_include_once('einvoicing/class/api_einvoicing.class.php');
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
 * Tests on the REST API of the module.
 *
 * The e-invoicing rows a test writes on an invoice of the demo database are written inside the
 * transaction CommonClassTest rolls back.
 */
class EInvoicingApiTest extends CommonClassTest
{
	/** @var array<string,mixed> Values of the constants a test changes, restored after it */
	private $savedConstants = array();

	/**
	 * Every test starts as an API user with the e-invoicing and customer invoice read permissions.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		DolibarrApiAccess::$user = $this->makeApiUser(true, false, true);
	}

	/**
	 * Restore the constants a test changed.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf;

		foreach ($this->savedConstants as $name => $value) {
			if ($value === null) {
				unset($conf->global->$name);
			} else {
				$conf->global->$name = $value;
			}
		}
		$this->savedConstants = array();

		parent::tearDown();
	}

	/**
	 * Change a constant in memory for the current test only.
	 *
	 * @param	string	$name	Constant
	 * @param	string	$value	Value
	 * @return	void
	 */
	private function setConstant($name, $value)
	{
		global $conf;

		if (!array_key_exists($name, $this->savedConstants)) {
			$this->savedConstants[$name] = $conf->global->$name ?? null;
		}
		$conf->global->$name = $value;
	}

	/**
	 * An API user, built from the user of the test with the rights forced in memory so the test does
	 * not depend on the rights the demo database grants to that user.
	 *
	 * @param	bool	$read			Grant the e-invoicing read permission
	 * @param	bool	$write			Grant the e-invoicing write permission
	 * @param	bool	$invoiceRead	Grant the customer invoice read permission
	 * @return	User
	 */
	private function makeApiUser($read, $write, $invoiceRead = false)
	{
		global $db, $user;

		$apiUser = new User($db);
		$apiUser->fetch($user->id);
		if (method_exists($apiUser, 'loadRights')) {
			$apiUser->loadRights();
		} else {
			$apiUser->getrights();
		}
		$apiUser->rights->einvoicing = (object) array('read' => (int) $read, 'write' => (int) $write);

		$rights = $apiUser->rights;
		if (!isset($rights->facture) || !is_object($rights->facture)) {
			$rights->facture = new stdClass();
		}
		$rights->facture->lire = (int) $invoiceRead;

		// See every third party, so the access to an invoice does not depend on sales representatives
		$apiUser->socid = 0;
		if (!isset($rights->societe) || !is_object($rights->societe)) {
			$rights->societe = new stdClass();
		}
		if (!isset($rights->societe->client) || !is_object($rights->societe->client)) {
			$rights->societe->client = new stdClass();
		}
		$rights->societe->client->voir = 1;

		return $apiUser;
	}

	/**
	 * Id of the first customer invoice of the database, or skip the test when there is none.
	 *
	 * @return	int
	 */
	private function firstInvoiceId()
	{
		global $db, $conf;

		$resql = $db->query("SELECT rowid FROM " . $db->prefix() . "facture WHERE entity = " . ((int) $conf->entity) . " ORDER BY rowid ASC" . $db->plimit(1));
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!$obj) {
			$this->markTestSkipped('No customer invoice in the database to attach e-invoicing rows to');
		}

		return (int) $obj->rowid;
	}

	/**
	 * Write the rows the synchronization leaves for a customer invoice, after removing the ones it had.
	 *
	 * @param	int								$invoiceId		Invoice id
	 * @param	int								$syncStatus		Status kept in llx_einvoicing_extlinks
	 * @param	array<int,array<string,mixed>>	$messages		Lifecycle rows, oldest first
	 * @return	void
	 */
	private function writeHistory($invoiceId, $syncStatus, $messages)
	{
		global $db, $user;

		$db->query("DELETE FROM " . $db->prefix() . "einvoicing_extlinks WHERE element_type = 'facture' AND element_id = " . ((int) $invoiceId));
		$db->query("DELETE FROM " . $db->prefix() . "einvoicing_lifecycle_msg WHERE element_type = 'facture' AND element_id = " . ((int) $invoiceId));

		$provider = getDolGlobalString('EINVOICING_PDP', 'TEST');

		$sql = "INSERT INTO " . $db->prefix() . "einvoicing_extlinks (element_id, element_type, provider, date_creation, fk_user_creat, flow_id, syncstatus, syncref, synccomment)";
		$sql .= " VALUES (" . ((int) $invoiceId) . ", 'facture', '" . $db->escape($provider) . "', '" . $db->idate(dol_now()) . "', " . ((int) $user->id);
		$sql .= ", 'flow-api-test', " . ((int) $syncStatus) . ", 'API-TEST', 'Comment of the last sync')";
		$this->assertNotFalse($db->query($sql), (string) $db->lasterror());

		foreach ($messages as $i => $message) {
			$sql = "INSERT INTO " . $db->prefix() . "einvoicing_lifecycle_msg";
			$sql .= " (element_id, element_type, provider, flow_id, direction, lc_status, lc_status_message, lc_validation_status, lc_validation_message, lc_reason_code, lc_recipient_roles, date_creation, fk_user_creat)";
			$sql .= " VALUES (" . ((int) $invoiceId) . ", 'facture', '" . $db->escape($provider) . "', 'flow-api-test'";
			$sql .= ", '" . $db->escape($message['direction']) . "', " . ((int) $message['status']) . ", '" . $db->escape($message['message'] ?? '') . "'";
			$sql .= ", 'Ok', '', '" . $db->escape($message['reason'] ?? '') . "', '" . $db->escape($message['roles'] ?? '') . "'";
			$sql .= ", '" . $db->idate(dol_now() - 3600 + $i) . "', " . ((int) $user->id) . ")";
			$this->assertNotFalse($db->query($sql), (string) $db->lasterror());
		}
	}

	/**
	 * Run a call that must be refused, and return the HTTP code it was refused with.
	 *
	 * @param	callable	$call	The call
	 * @return	int
	 */
	private function refusedWith($call)
	{
		try {
			$call();
		} catch (RestException $e) {
			return (int) $e->getCode();
		}
		$this->fail('The call was not refused');
	}

	/**
	 * @return void
	 */
	public function testStatusNeedsTheReadPermission()
	{
		DolibarrApiAccess::$user = $this->makeApiUser(false, false);
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getSystemStatus();
		}));
	}

	/**
	 * Checking the Access Point calls it, refreshes the token and writes the call log: more than a read.
	 *
	 * @return void
	 */
	public function testRemoteCheckNeedsTheWritePermission()
	{
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api) {
			$api->getSystemStatus(1);
		}));
	}

	/**
	 * @return void
	 */
	public function testStatusAnswersEveryPart()
	{
		$api = new EInvoicingApi();
		$status = $api->getSystemStatus();

		foreach (array('module', 'configured', 'mode', 'access_point', 'protocol', 'company', 'synchronization', 'remote_check') as $key) {
			$this->assertArrayHasKey($key, $status);
		}
		$this->assertTrue($status['module']['enabled']);
		$this->assertNotSame('', $status['module']['version']);
		$this->assertContains($status['company']['configuration']['result'], array(-1, 0, 1));
		$this->assertIsInt($status['synchronization']['pending_flows']);
		$this->assertNull($status['remote_check'], 'The Access Point is only called when asked');
	}

	/**
	 * Whatever the token holds, only whether there is one and when it expires is told.
	 *
	 * @return void
	 */
	public function testStatusNeverExposesTheToken()
	{
		$this->setConstant('EINVOICING_PDP', 'TESTPDP');

		$api = new EInvoicingApi();
		$status = $api->getSystemStatus();

		$this->assertSame('TESTPDP', $status['access_point']['code']);
		$this->assertSame(array('stored', 'expired', 'expires_at'), array_keys($status['access_point']['token']));
		$this->assertIsBool($status['access_point']['token']['stored']);
	}

	/**
	 * @return void
	 */
	public function testStatusOfAnInstanceWithoutAccessPoint()
	{
		$this->setConstant('EINVOICING_PDP', '');

		$api = new EInvoicingApi();
		$status = $api->getSystemStatus();

		$this->assertFalse($status['configured']);
		$this->assertSame('', $status['access_point']['code']);
		$this->assertFalse($status['access_point']['available']);
		$this->assertFalse($status['access_point']['token']['stored']);
		$this->assertNull($status['synchronization']['last_flow_update']);
	}

	/**
	 * The e-invoicing permission alone does not open an invoice the user may not read.
	 *
	 * @return void
	 */
	public function testInvoiceNeedsTheInvoicePermission()
	{
		$invoiceId = $this->firstInvoiceId();
		DolibarrApiAccess::$user = $this->makeApiUser(true, false, false);
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api, $invoiceId) {
			$api->getInvoiceStatus($invoiceId);
		}));
	}

	/**
	 * @return void
	 */
	public function testInvoiceNeedsTheReadPermission()
	{
		$invoiceId = $this->firstInvoiceId();
		DolibarrApiAccess::$user = $this->makeApiUser(false, false, true);
		$api = new EInvoicingApi();

		$this->assertSame(403, $this->refusedWith(function () use ($api, $invoiceId) {
			$api->getInvoiceStatus($invoiceId);
		}));
	}

	/**
	 * @return void
	 */
	public function testUnknownInvoiceIsNotFound()
	{
		$api = new EInvoicingApi();

		$this->assertSame(404, $this->refusedWith(function () use ($api) {
			$api->getInvoiceStatus(999999042);
		}));
	}

	/**
	 * A customer invoice rejected by the buyer's AP: the status names that AP, as the invoice card does.
	 *
	 * @return void
	 */
	public function testInvoiceRejectedByTheBuyerAccessPoint()
	{
		global $db;

		$invoiceId = $this->firstInvoiceId();
		$this->writeHistory($invoiceId, EInvoicing::STATUS_REJECTED, array(
			array('direction' => 'IN', 'status' => EInvoicing::STATUS_DEPOSITED, 'message' => 'Deposited'),
			array('direction' => 'IN', 'status' => EInvoicing::STATUS_REJECTED, 'message' => 'Unknown address', 'reason' => 'DEST_INC', 'roles' => 'SE,BY'),
		));

		$api = new EInvoicingApi();
		$status = $api->getInvoiceStatus($invoiceId);

		$einvoicing = new EInvoicing($db);
		$expectedLabel = $einvoicing->getStatusLabel(EInvoicing::STATUS_REJECTED, 'facture', 'SE,BY');

		$this->assertSame($invoiceId, $status['id']);
		$this->assertSame('facture', $status['element']);
		$this->assertSame(EInvoicing::STATUS_REJECTED, $status['status']['code']);
		$this->assertSame(EInvoicing::STATUS_REJECTED, $status['status']['stored_code']);
		$this->assertSame($expectedLabel, $status['status']['label']);
		$this->assertStringNotContainsString('<', $status['status']['label']);
		$this->assertSame('Comment of the last sync', $status['info']);
		$this->assertSame('DEST_INC', $status['reason']['code']);
		$this->assertSame($einvoicing->getReasonLabel(EInvoicing::STATUS_REJECTED, 'DEST_INC'), $status['reason']['label']);
		$this->assertSame('flow-api-test', $status['flow_id']);
		$this->assertTrue($status['transmitted']);
		$this->assertTrue($status['ever_transmitted']);
		$this->assertTrue($status['send_locked'], 'An invoice the Access Point already received may not be sent again');
		$this->assertIsBool($status['managed']);

		$message = $status['last_lifecycle_message'];
		$this->assertIsArray($message);
		$this->assertSame(EInvoicing::STATUS_REJECTED, $message['status_code']);
		$this->assertSame($expectedLabel, $message['status_label']);
		$this->assertSame('Unknown address', $message['status_message']);
		$this->assertSame('DEST_INC', $message['reason_code']);
		$this->assertSame('SE,BY', $message['recipient_roles']);
		$this->assertSame('IN', $message['direction']);
	}
}
