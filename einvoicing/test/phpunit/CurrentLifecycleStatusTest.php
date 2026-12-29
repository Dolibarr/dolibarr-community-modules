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
 * or see https://www.gnu.org/
 */

/**
 * \file		test/phpunit/CurrentLifecycleStatusTest.php
 * \ingroup		einvoicing
 * \brief		The current lifecycle status of a supplier invoice is the latest by date, whatever the order
 *				the statuses were recorded in.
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
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/actions_einvoicing.class.php');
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
 * Tests of the status shown by the list of supplier invoices
 *
 * Rows are written on an element id no invoice uses, inside a transaction rolled back.
 */
class CurrentLifecycleStatusTest extends CommonClassTest
{
	/** @var int Element id used by the rows written here: high enough not to collide with a real invoice */
	const TEST_ELEMENT_ID = 999999043;

	/**
	 * @return	int		Status the list shows for the test element
	 */
	private function listStatus()
	{
		global $db;

		$method = new ReflectionMethod('ActionsEInvoicing', 'getSupplierLifecycleStatusSubQuery');
		$method->setAccessible(true);
		$resql = $db->query("SELECT (" . $method->invoke(null) . ") as status FROM (SELECT " . ((int) self::TEST_ELEMENT_ID) . " as rowid) as f");
		$this->assertNotFalse($resql, (string) $db->lasterror());

		return (int) $db->fetch_object($resql)->status;
	}

	/**
	 * A "Made available" (203) read late is recorded after the approval it precedes.
	 *
	 * @return	void
	 */
	public function testAnOlderStatusRecordedLateDoesNotHideTheApproval()
	{
		global $conf, $db;

		$provider = $conf->global->EINVOICING_PDP ?? null;
		$conf->global->EINVOICING_PDP = 'TEST';
		$db->begin();
		try {
			$einvoicing = new EInvoicing($db);
			$now = dol_now();
			$this->assertGreaterThan(0, $einvoicing->storeStatusMessage(self::TEST_ELEMENT_ID, 'invoice_supplier', EInvoicing::STATUS_APPROVED, '', 'out', 'ie_1', 'Ok', '', $now - 60));
			$this->assertGreaterThan(0, $einvoicing->storeStatusMessage(self::TEST_ELEMENT_ID, 'invoice_supplier', EInvoicing::STATUS_AVAILABLE, '', 'In', 'ie_2', 'Ok', '', $now - 86400));
			$this->assertSame(EInvoicing::STATUS_APPROVED, $this->listStatus());

			// Two statuses of the same second: the last one recorded
			$this->assertGreaterThan(0, $einvoicing->storeStatusMessage(self::TEST_ELEMENT_ID, 'invoice_supplier', EInvoicing::STATUS_PAYMENT_SENT, '', 'out', 'ie_3', 'Ok', '', $now - 60));
			$this->assertSame(EInvoicing::STATUS_PAYMENT_SENT, $this->listStatus());
		} finally {
			$db->rollback();
			if ($provider === null) {
				unset($conf->global->EINVOICING_PDP);
			} else {
				$conf->global->EINVOICING_PDP = $provider;
			}
		}
	}
}
