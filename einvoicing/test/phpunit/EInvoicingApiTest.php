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
 */
class EInvoicingApiTest extends CommonClassTest
{
	/** @var array<string,mixed> Values of the constants a test changes, restored after it */
	private $savedConstants = array();

	/**
	 * Every test starts as an API user with the e-invoicing read permission.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		DolibarrApiAccess::$user = $this->makeApiUser(true, false);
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
	 * An API user, built from the user of the test with the e-invoicing rights forced in memory so the
	 * test does not depend on the rights the demo database grants to that user.
	 *
	 * @param	bool	$read		Grant the e-invoicing read permission
	 * @param	bool	$write		Grant the e-invoicing write permission
	 * @return	User
	 */
	private function makeApiUser($read, $write)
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

		return $apiUser;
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
}
