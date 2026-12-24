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
 *      \file       test/phpunit/EInvoicingTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for einvoicing/class/einvoicing.class.php: the message of a lifecycle status
 *                  is free text in a CDAR and its column holds 255 characters.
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
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
dol_include_once('einvoicing/class/einvoicing.class.php');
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
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class EInvoicingTest extends CommonClassTest
{
	/**
	 * A status whose message is longer than its column is recorded, cut to 255 characters. It was refused
	 * by the database and the status of the vendor was lost.
	 *
	 * @return	void
	 */
	public function testALongStatusMessageIsRecorded()
	{
		global $conf, $db;

		$saved = getDolGlobalString('EINVOICING_PDP');
		$conf->global->EINVOICING_PDP = $saved ?: 'SuperPDP';
		$message = str_repeat('Commentaire du destinataire, é ', 12);
		$id = (new EInvoicing($db))->storeStatusMessage(1, 'invoice_supplier', 210, $message, 'IN', 'test-long-' . uniqid());
		$conf->global->EINVOICING_PDP = $saved;

		$this->assertGreaterThan(0, $id, 'the status is recorded: ' . $db->lasterror());
		$obj = $db->fetch_object($db->query("SELECT lc_status_message FROM " . MAIN_DB_PREFIX . "einvoicing_lifecycle_msg WHERE rowid = " . ((int) $id)));
		$this->assertSame(dol_substr($message, 0, 255), $obj->lc_status_message);
	}

	/**
	 * The subcontractor or co-contractor role only exists for a services invoice (S5/S6): the pre-check
	 * refuses it on an invoice holding goods, and lets a services invoice through (issue #946).
	 *
	 * @return void
	 */
	public function testContractorRoleIsRefusedOnAnInvoiceHoldingGoods()
	{
		global $db;

		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';

		$einvoicing = new EInvoicing($db);
		$invoice = new Facture($db);
		$invoice->id = 990000946;
		$invoice->type = Facture::TYPE_STANDARD;
		$line = new FactureLigne($db);
		$line->product_type = 0;
		$line->desc = 'Concrete';
		$invoice->lines = array($line);

		$einvoicing->insertOrUpdateExtraField($invoice->id, 'facture', EInvoicing::EXTRAFIELD_CONTRACTOR_ROLE, '');
		$this->assertSame(1, $einvoicing->validateInvoiceConfiguration($invoice)['res'], 'No role: goods are fine');

		$this->assertGreaterThan(0, $einvoicing->insertOrUpdateExtraField($invoice->id, 'facture', EInvoicing::EXTRAFIELD_CONTRACTOR_ROLE, EInvoicing::CONTRACTOR_ROLE_SUBCONTRACTOR));
		try {
			$check = $einvoicing->validateInvoiceConfiguration($invoice);
			$this->assertSame(-1, $check['res']);
			$this->assertNotSame('', $check['message']);

			$invoice->lines[0]->product_type = 1;
			$this->assertSame(1, $einvoicing->validateInvoiceConfiguration($invoice)['res'], 'A services invoice may carry the role');
		} finally {
			$einvoicing->insertOrUpdateExtraField($invoice->id, 'facture', EInvoicing::EXTRAFIELD_CONTRACTOR_ROLE, '');
		}
	}

	/**
	 * The despatch advice (BT-16) is the first validated shipment linked to the invoice, directly or through
	 * its order; a draft or cancelled one is skipped, and a disabled module gives nothing (issue #1151).
	 *
	 * @return void
	 */
	public function testDespatchAdviceIsTheFirstValidatedLinkedShipment()
	{
		global $conf, $db;

		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';

		$invoice = new Facture($db);
		$invoice->id = 990001151;
		$orderId = 990001188;
		$prefix = 'T1188-' . uniqid();
		$links = array();
		foreach (array('0' => 0, '1' => -1, 'B' => 1, 'A' => 2) as $suffix => $status) {
			$db->query("INSERT INTO " . MAIN_DB_PREFIX . "expedition (ref, entity, fk_soc, fk_statut) VALUES ('" . $prefix . '-' . $suffix . "', " . ((int) $conf->entity) . ", 1, " . $status . ")");
			$shipmentId = $db->last_insert_id(MAIN_DB_PREFIX . "expedition");
			$links[] = ($suffix === 'A') ? array('commande', $orderId, 'shipping', $shipmentId) : array('shipping', $shipmentId, 'facture', $invoice->id);
		}
		$links[] = array('commande', $orderId, 'facture', $invoice->id);
		foreach ($links as $link) {
			$this->assertTrue((bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "element_element (sourcetype, fk_source, targettype, fk_target) VALUES ('" . $link[0] . "', " . ((int) $link[1]) . ", '" . $link[2] . "', " . ((int) $link[3]) . ")"), (string) $db->lasterror());
		}

		$einvoicing = new EInvoicing($db);
		$saved = array(getDolGlobalString('MAIN_MODULE_EXPEDITION'), getDolGlobalString('MAIN_MODULE_COMMANDE'));
		try {
			$conf->global->MAIN_MODULE_EXPEDITION = 1;
			$conf->global->MAIN_MODULE_COMMANDE = 1;
			$this->assertSame($prefix . '-A', $einvoicing->getDespatchAdviceReference($invoice, 0), 'Found through the order; the draft and the cancelled ones are skipped');
			$conf->global->MAIN_MODULE_COMMANDE = 0;
			$this->assertSame($prefix . '-B', $einvoicing->getDespatchAdviceReference($invoice, 0), 'Orders off: only the direct link is left');
			$conf->global->MAIN_MODULE_EXPEDITION = 0;
			$this->assertSame('', $einvoicing->getDespatchAdviceReference($invoice, 0), 'Shipments off: nothing');
		} finally {
			$conf->global->MAIN_MODULE_EXPEDITION = $saved[0];
			$conf->global->MAIN_MODULE_COMMANDE = $saved[1];
		}
	}

	/**
	 * The Factur-X is found under its two names, and a plain PDF is never taken for one.
	 *
	 * @return void
	 */
	public function testFacturxFileIsFoundUnderItsTwoNames()
	{
		global $conf;

		$dir = $conf->einvoicing->dir_temp . '/facturxpath' . getmypid();
		dol_mkdir($dir);
		$plain = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
		$facturx = $plain . "2 0 obj\n<< /Type /EmbeddedFile >>\nendobj\n";

		$none = EInvoicing::getFacturxFilePath($dir, 'FA1');
		file_put_contents($dir . '/FA1.pdf', $plain);
		$plainonly = EInvoicing::getFacturxFilePath($dir, 'FA1');
		file_put_contents($dir . '/FA1.pdf', $facturx);
		$replaced = EInvoicing::getFacturxFilePath($dir, 'FA1');
		file_put_contents($dir . '/FA1_facturx.pdf', $facturx);
		$both = EInvoicing::getFacturxFilePath($dir, 'FA1');
		dol_delete_dir_recursive($dir);

		$this->assertSame($dir . '/FA1_facturx.pdf', $none);
		$this->assertSame($dir . '/FA1_facturx.pdf', $plainonly, 'A plain PDF is not an e-invoice');
		$this->assertSame($dir . '/FA1.pdf', $replaced);
		$this->assertSame($dir . '/FA1_facturx.pdf', $both);
	}
}
