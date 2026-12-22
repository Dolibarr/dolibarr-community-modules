<?php
/* Copyright (C) 2026 Frédéric France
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
 *      \file       test/phpunit/SupplierInvoiceProjectFromOrderTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the project a received supplier invoice takes from the purchase order
 *                  its BT-13 links it to.
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db;

// DOLIBARR_HTDOCS is honoured first so the module can be tested against any of the supported cores
// without moving the working copy.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.commande.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
dol_include_once('einvoicing/class/protocols/CIIProtocol.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

// On Dolibarr 18 and 19 the core has no CommonClassTest: the stand-in of the module loads no user.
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

/**
 * Class SupplierInvoiceProjectFromOrderTest
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class SupplierInvoiceProjectFromOrderTest extends CommonClassTest
{
	/**
	 * @var	Societe	Supplier of the order and of the invoice
	 */
	private $supplier;

	/**
	 * @var	CommonObject[]	Objects to delete at the end of the test, the most dependent first
	 */
	private $created = array();

	/**
	 * A supplier for the test.
	 *
	 * @return void
	 */
	protected function setUp(): void
	{
		global $db, $user;

		parent::setUp();

		if (!isModEnabled('project') || !isModEnabled('supplier_order') || !isModEnabled('supplier_invoice')) {
			$this->markTestSkipped('The modules project, supplier order and supplier invoice must be enabled');
		}

		$this->supplier = new Societe($db);
		$this->supplier->name = 'EINVOICING PROJECT FROM ORDER SUPPLIER';
		$this->supplier->fournisseur = 1;
		$this->supplier->code_fournisseur = 'EINVPFO' . strtoupper(substr(md5(uniqid('', true)), 0, 6));
		$this->supplier->country_id = 1;
		$this->assertGreaterThan(0, $this->supplier->create($user), 'the supplier is created: ' . $this->supplier->error);
	}

	/**
	 * Delete what the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $user;

		foreach (array_reverse($this->created) as $object) {
			$object->delete($user);
		}
		$this->created = array();
		if (!empty($this->supplier->id)) {
			$this->supplier->delete($this->supplier->id, $user);
		}

		parent::tearDown();
	}

	/**
	 * @param	string	$title	Title of the project
	 * @return	int				Id of the project
	 */
	private function createProject($title)
	{
		global $db, $user;

		$project = new Project($db);
		$project->ref = 'EINVPFO' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
		$project->title = $title;
		$project->socid = $this->supplier->id;
		$project->statut = Project::STATUS_DRAFT;
		$this->assertGreaterThan(0, $project->create($user), 'the project is created: ' . $project->error);
		$this->created[] = $project;

		return (int) $project->id;
	}

	/**
	 * @param	int		$projectId	Project of the order, 0 for none
	 * @return	CommandeFournisseur	The order, with its reference
	 */
	private function createOrder($projectId)
	{
		global $db, $user;

		$order = new CommandeFournisseur($db);
		$order->socid = $this->supplier->id;
		$order->date = dol_now();
		$order->fk_project = $projectId;
		$this->assertGreaterThan(0, $order->create($user), 'the order is created: ' . $order->error);
		$this->created[] = $order;

		$reloaded = new CommandeFournisseur($db);
		$reloaded->fetch($order->id);

		return $reloaded;
	}

	/**
	 * @param	int		$projectId	Project of the invoice, 0 for none
	 * @return	FactureFournisseur	The draft invoice, as the import leaves it
	 */
	private function createInvoice($projectId)
	{
		global $db, $user;

		$invoice = new FactureFournisseur($db);
		$invoice->socid = $this->supplier->id;
		$invoice->ref_supplier = 'EINVPFO-' . strtoupper(substr(md5(uniqid('', true)), 0, 8));
		$invoice->type = FactureFournisseur::TYPE_STANDARD;
		$invoice->date = dol_now();
		$invoice->fk_project = $projectId;
		$this->assertGreaterThan(0, $invoice->create($user), 'the invoice is created: ' . $invoice->error);
		$this->created[] = $invoice;

		return $invoice;
	}

	/**
	 * Run the reconciliation of the import with the purchase order.
	 *
	 * @param	FactureFournisseur	$invoice			Supplier invoice
	 * @param	string				$orderRef			BT-13
	 * @param	int					$templateProjectId	Project the invoice took from its recurring template, 0 for none
	 * @return	string									Message of the reconciliation
	 */
	private function link($invoice, $orderRef, $templateProjectId = 0)
	{
		global $db;

		$method = new ReflectionMethod('CIIProtocol', '_linkSupplierInvoiceToPurchaseOrder');
		if (PHP_VERSION_ID < 80100) {
			$method->setAccessible(true);
		}

		return (string) $method->invoke(new CIIProtocol($db), $invoice, $this->supplier->id, $orderRef, $templateProjectId);
	}

	/**
	 * @param	int		$invoiceId	Supplier invoice
	 * @return	int					Its project in database
	 */
	private function projectInDatabase($invoiceId)
	{
		global $db;

		$invoice = new FactureFournisseur($db);
		$invoice->fetch($invoiceId);

		return (int) $invoice->fk_project;
	}

	/**
	 * The invoice takes the project of the order it is linked to.
	 *
	 * @return void
	 */
	public function testInvoiceTakesTheProjectOfTheOrder()
	{
		$projectId = $this->createProject('Project of the order');
		$order = $this->createOrder($projectId);
		$invoice = $this->createInvoice(0);

		$this->assertNotSame('', $this->link($invoice, $order->ref), 'the invoice is linked to the order');
		$this->assertSame($projectId, $this->projectInDatabase($invoice->id), 'the invoice has the project of the order');
	}

	/**
	 * A project already on the invoice is kept.
	 *
	 * @return void
	 */
	public function testProjectOfTheInvoiceIsKept()
	{
		$orderProjectId = $this->createProject('Project of the order');
		$invoiceProjectId = $this->createProject('Project chosen on the invoice');
		$order = $this->createOrder($orderProjectId);
		$invoice = $this->createInvoice($invoiceProjectId);

		$this->link($invoice, $order->ref);
		$this->assertSame($invoiceProjectId, $this->projectInDatabase($invoice->id), 'the project of the invoice is kept');
	}

	/**
	 * The project of the order, the more specific one, replaces the project the invoice took from its
	 * recurring template. A project chosen on the invoice is still kept.
	 *
	 * @return void
	 */
	public function testProjectOfTheOrderReplacesTheProjectOfTheTemplate()
	{
		$orderProjectId = $this->createProject('Project of the order');
		$templateProjectId = $this->createProject('Project of the recurring template');
		$order = $this->createOrder($orderProjectId);
		$invoice = $this->createInvoice($templateProjectId);

		$this->link($invoice, $order->ref, $templateProjectId);
		$this->assertSame($orderProjectId, $this->projectInDatabase($invoice->id), 'the project of the order replaces the project of the template');

		$invoiceProjectId = $this->createProject('Project chosen on the invoice');
		$otherOrder = $this->createOrder($orderProjectId);
		$otherInvoice = $this->createInvoice($invoiceProjectId);

		$this->link($otherInvoice, $otherOrder->ref, $templateProjectId);
		$this->assertSame($invoiceProjectId, $this->projectInDatabase($otherInvoice->id), 'a project that does not come from the template is kept');
	}

	/**
	 * A draft imported again, already linked to the order, takes the project it does not have yet.
	 *
	 * @return void
	 */
	public function testDraftAlreadyLinkedTakesTheProject()
	{
		global $db, $user;

		$order = $this->createOrder(0);
		$invoice = $this->createInvoice(0);
		$this->link($invoice, $order->ref);
		$this->assertSame(0, $this->projectInDatabase($invoice->id), 'an order without project gives none');

		$projectId = $this->createProject('Project set on the order later');
		$order->setProject($projectId);

		$rebuilt = new FactureFournisseur($db);
		$rebuilt->fetch($invoice->id);
		$this->assertSame('', $this->link($rebuilt, $order->ref), 'the invoice is not linked twice');
		$this->assertSame($projectId, $this->projectInDatabase($invoice->id), 'the draft imported again has the project of the order');
	}
}
