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
 * \file		test/phpunit/AlreadyImportedInvoiceTest.php
 * \ingroup		einvoicing
 * \brief		The supplier invoice a received document is linked to instead of being imported again.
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
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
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
 * Tests of CIIProtocol::findAlreadyImportedInvoice()
 */
class AlreadyImportedInvoiceTest extends CommonClassTest
{
	/**
	 * Same number and same total: that invoice. Another total: a conflict. Another number: nothing.
	 *
	 * @return	void
	 */
	public function testTheInvoiceIsFoundOnItsNumberAndItsTotal()
	{
		global $db, $user;

		$db->begin();
		try {
			$vendor = new Societe($db);
			$vendor->name = 'Already imported ' . getmypid();
			$vendor->fournisseur = 1;
			$vendor->code_fournisseur = 'auto';
			$vendor->country_id = 1;
			$this->assertGreaterThan(0, $vendor->create($user), (string) $vendor->error);

			$number = 'AII-' . getmypid();
			$invoice = new FactureFournisseur($db);
			$invoice->socid = $vendor->id;
			$invoice->ref_supplier = $number;
			$invoice->type = FactureFournisseur::TYPE_STANDARD;
			$invoice->date = dol_now();
			$this->assertGreaterThan(0, $invoice->create($user), (string) $invoice->error);
			$db->query("UPDATE " . MAIN_DB_PREFIX . "facture_fourn SET total_ttc = 158.17 WHERE rowid = " . ((int) $invoice->id));

			$protocol = new CIIProtocol($db);
			$header = array('documentno' => $number, 'documenttypecode' => '380', 'grandTotalAmount' => 158.17);
			$this->assertSame((int) $invoice->id, $protocol->findAlreadyImportedInvoice($header, (int) $vendor->id));
			$this->assertSame(0, $protocol->findAlreadyImportedInvoice($header, (int) $vendor->id, (int) $invoice->id), 'the draft being rebuilt is left out');
			$this->assertSame(-3, $protocol->findAlreadyImportedInvoice(array('grandTotalAmount' => 160.00) + $header, (int) $vendor->id));
			$this->assertSame(0, $protocol->findAlreadyImportedInvoice(array('documentno' => $number . '-B') + $header, (int) $vendor->id));

			// A credit note is announced positive, and stored negative
			$db->query("UPDATE " . MAIN_DB_PREFIX . "facture_fourn SET total_ttc = -158.17 WHERE rowid = " . ((int) $invoice->id));
			$this->assertSame((int) $invoice->id, $protocol->findAlreadyImportedInvoice(array('documenttypecode' => '381') + $header, (int) $vendor->id));
		} finally {
			$db->rollback();
		}
	}
}
