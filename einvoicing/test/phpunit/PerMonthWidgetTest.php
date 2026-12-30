<?php
/* Copyright (C) 2026		Frédéric France			<frederic.france@free.fr>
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
 * \file		test/phpunit/PerMonthWidgetTest.php
 * \ingroup		einvoicing
 * \brief		The widget of the invoices per month counts each issued or received invoice flow once, in the month
 *				it was submitted.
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
require_once __DIR__ . '/../../core/boxes/box_einvoicing_permonth.php';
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
 * Tests of the widget of the invoices per month
 *
 * Counts are compared before and after the rows written here, inside a transaction rolled back, so the
 * documents already in the database do not matter.
 */
class PerMonthWidgetTest extends CommonClassTest
{
	/**
	 * @return	int		Reference time: 2026-12-15 12:00 GMT
	 */
	private function now()
	{
		return dol_mktime(12, 0, 0, 12, 15, 2026, 'gmt');
	}

	/**
	 * Record a flow document
	 *
	 * @param	string	$type		Flow type
	 * @param	string	$direction	Flow direction
	 * @param	string	$flowid		Flow id
	 * @param	int		$date		Submission date
	 * @param	int		$entity		Entity, the current one if 0
	 * @return	void
	 */
	private function addDocument($type, $direction, $flowid, $date, $entity = 0)
	{
		global $conf, $db;

		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "einvoicing_document (provider, flow_type, flow_direction, flow_id, submittedat, entity, date_creation, fk_user_creat, status)";
		$sql .= " VALUES ('TEST', '" . $db->escape($type) . "', '" . $db->escape($direction) . "', '" . $db->escape($flowid) . "',";
		$sql .= " '" . $db->idate($date) . "', " . ((int) ($entity ? $entity : $conf->entity)) . ", '" . $db->idate($this->now()) . "', 1, 0)";
		$this->assertTrue((bool) $db->query($sql), (string) $db->lasterror());
	}

	/**
	 * Months, order and counts of the issued and received invoices.
	 *
	 * @return	void
	 */
	public function testMonthlyCounts()
	{
		global $db;

		$box = new box_einvoicing_permonth($db);
		$before = $box->getMonthlyCounts($this->now(), 12);
		$this->assertCount(12, $before);
		$periods = array_keys($before);
		$this->assertSame('2026-01', $periods[0]);
		$this->assertSame('2026-12', $periods[11]);

		$december = dol_mktime(10, 0, 0, 12, 3, 2026, 'gmt');
		$november = dol_mktime(23, 30, 0, 11, 30, 2026, 'gmt');
		$this->addDocument('CustomerInvoice', 'Out', 'permonth-a', $december);
		$this->addDocument('CustomerInvoice', 'Out', 'permonth-b', $december);
		$this->addDocument('CustomerInvoice', 'Out', 'permonth-b', $december);		// same flow recorded twice
		$this->addDocument('SupplierInvoice', 'In', 'permonth-c', $november);
		$this->addDocument('SupplierInvoiceLC', 'In', 'permonth-d', $december);		// a status, not an invoice
		$this->addDocument('CustomerInvoice', 'In', 'permonth-e', $december);		// not an issued invoice
		$this->addDocument('SupplierInvoice', 'In', '', $december);					// no flow id
		$this->addDocument('CustomerInvoice', 'Out', 'permonth-f', dol_mktime(12, 0, 0, 12, 20, 2025, 'gmt'));	// before the first month
		$this->addDocument('CustomerInvoice', 'Out', 'permonth-g', $december, 999);	// another entity

		$after = $box->getMonthlyCounts($this->now(), 12);
		$this->assertSame($before['2026-12']['issued'] + 2, $after['2026-12']['issued']);
		$this->assertSame($before['2026-12']['received'], $after['2026-12']['received']);
		$this->assertSame($before['2026-11']['received'] + 1, $after['2026-11']['received']);
		$this->assertSame($before['2026-11']['issued'], $after['2026-11']['issued']);
		$this->assertSame($before['2026-01'], $after['2026-01']);
	}

	/**
	 * The widget shows a chart to a user allowed to read the e-invoicing documents, a notice to any other.
	 *
	 * @return	void
	 */
	public function testBoxNeedsReadRight()
	{
		global $conf, $db, $user;

		$conf->use_javascript_ajax = 1;
		$saved = isset($user->rights->einvoicing) ? $user->rights->einvoicing : null;

		$user->rights->einvoicing = new stdClass();
		$user->rights->einvoicing->read = 1;
		$box = new box_einvoicing_permonth($db);
		$this->assertFalse($box->hidden);
		$box->loadBox();
		$this->assertNotEmpty($box->info_box_head['text']);
		$this->assertArrayHasKey('textnoformat', $box->info_box_contents[0][0]);

		$user->rights->einvoicing->read = 0;
		$box = new box_einvoicing_permonth($db);
		$this->assertTrue($box->hidden);
		$box->loadBox();
		$this->assertArrayNotHasKey('textnoformat', $box->info_box_contents[0][0]);

		$user->rights->einvoicing = $saved;
	}
}
