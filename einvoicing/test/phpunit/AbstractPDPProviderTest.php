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
 *      \file       test/phpunit/AbstractPDPProviderTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for AbstractPDPProvider::addEvent(): the event is linked to its object on every
 *                  core. And makeStorableDebugPayload(): the payloads written
 *                  in the trace of an API call stay inside their column. A response bigger than the column
 *                  had its INSERT refused whole, so the call left no trace at all (issue #995).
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
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
dol_include_once('einvoicing/class/protocols/AbstractProtocol.class.php');
dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
// AbstractPDPProvider is abstract: its reference implementation is the one instantiated here.
dol_include_once('einvoicing/class/providers/TestPDPProvider.class.php');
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
class AbstractPDPProviderTest extends CommonClassTest
{
	/**
	 * With no token stored, fetchOAuthTokenDB() gives false: getTokenData() still returns an array, so
	 * the module home page can read its 'token' key without a PHP 8 warning (issue #1191).
	 *
	 * @return	void
	 */
	public function testNoStoredTokenGivesAnEmptyArray()
	{
		$provider = (new ReflectionClass('TestPDPProvider'))->newInstanceWithoutConstructor();
		$property = new ReflectionProperty('AbstractPDPProvider', 'tokenData');
		$property->setAccessible(true);

		$property->setValue($provider, false);
		$this->assertSame(array(), $provider->getTokenData(), 'No stored token gives an empty array, not false');

		$property->setValue($provider, array('token' => 'abc'));
		$this->assertSame(array('token' => 'abc'), $provider->getTokenData(), 'A stored token is returned as is');
	}

	/**
	 * A second connection stands for another request (the cron job while the Synchronize button runs):
	 * syncFlowsLocked() skips its run while that request holds the lock, and runs once it is released.
	 *
	 * @return	void
	 */
	public function testSyncFlowsLockedSkipsAConcurrentRun()
	{
		global $db, $conf, $dolibarr_main_db_pass;

		if (!in_array($db->type, array('mysqli', 'pgsql'))) {
			$this->markTestSkipped('No named lock on the '.$db->type.' driver');
		}
		$other = getDoliDBInstance($conf->db->type, $conf->db->host, $conf->db->user, $dolibarr_main_db_pass, $conf->db->name, (int) $conf->db->port);
		$this->assertTrue((bool) $other->connected, 'A second connection to the test database');
		if ($other->db === $db->db) {
			// pg_connect() of cores before 25 returns the link already open: no second session here
			$this->markTestSkipped('This core shares one PostgreSQL link per process');
		}

		$provider = new TestPDPProvider($db);
		$running = new TestPDPProvider($other);
		$this->assertTrue($running->acquireSyncLock(), 'The run in progress takes the lock');
		$this->assertFalse($provider->acquireSyncLock(), 'Another request cannot take it');

		$result = $provider->syncFlowsLocked(0, 10);
		$this->assertSame(1, $result['res'], 'A skipped run is not an error: the cron job does not fail');
		$this->assertSame(1, $result['alreadyrunning'], 'A skipped run says why');
		$this->assertSame(0, $result['syncedFlows'], 'A skipped run imports nothing');
		$this->assertSame(array(), $result['actions'], 'The document list reads the actions without a guard');

		$running->releaseSyncLock();
		$result = $provider->syncFlowsLocked(0, 10);
		$this->assertArrayNotHasKey('alreadyrunning', $result, 'Once the lock is free, the run goes on');

		// GET_LOCK is re-entrant within a connection: check the release from the other one
		$this->assertTrue($running->acquireSyncLock(), 'syncFlowsLocked() released its lock');
		$running->releaseSyncLock();
		$other->close();
	}

	/**
	 * A slave entity using the master setup lists and reimports the master's flows: it takes the lock
	 * of the master entity, not one of its own.
	 *
	 * @return	void
	 */
	public function testSlaveEntityTakesTheSyncLockOfTheMaster()
	{
		global $db, $conf, $dolibarr_main_db_pass;

		if (!in_array($db->type, array('mysqli', 'pgsql'))) {
			$this->markTestSkipped('No named lock on the '.$db->type.' driver');
		}
		$other = getDoliDBInstance($conf->db->type, $conf->db->host, $conf->db->user, $dolibarr_main_db_pass, $conf->db->name, (int) $conf->db->port);
		if ($other->db === $db->db) {
			$this->markTestSkipped('This core shares one PostgreSQL link per process');
		}

		$master = new TestPDPProvider($other);
		$slave = new TestPDPProvider($db);
		$savedentity = $conf->entity;
		$savedmaster = getDolGlobalString('EINVOICING_MULTICOMPANY_USE_MASTER_SETUP');
		$conf->entity = 1;
		try {
			$this->assertTrue($master->acquireSyncLock(), 'The master entity syncs its flows');
			$conf->entity = 2;
			unset($conf->global->EINVOICING_MULTICOMPANY_USE_MASTER_SETUP);
			$this->assertTrue($slave->acquireSyncLock(), 'An entity with its own setup has its own lock');
			$slave->releaseSyncLock();
			$conf->global->EINVOICING_MULTICOMPANY_USE_MASTER_SETUP = '1';
			$this->assertFalse($slave->acquireSyncLock(), 'A slave of entity 1 waits for the sync of entity 1');
		} finally {
			$conf->entity = $savedentity;
			$conf->global->EINVOICING_MULTICOMPANY_USE_MASTER_SETUP = $savedmaster;
			$master->releaseSyncLock();
			$other->close();
		}
	}

	/**
	 * The event written about an object is linked to it, so the agenda tab of that object shows it.
	 * Dolibarr 18 stores fk_element only and 22 and later elementid only: on 18, every event of the
	 * module was left with no object, and the agenda tab of the invoice stayed empty (issue #1022).
	 *
	 * @return	void
	 */
	public function testAnEventIsLinkedToItsObject()
	{
		global $db, $user;

		$supplier = new Societe($db);
		$supplier->name = 'EINVOICING TEST EVENT LINK';
		$supplier->fournisseur = 1;
		$supplier->code_fournisseur = 'auto';
		$this->assertGreaterThan(0, $supplier->create($user), 'the supplier is created: ' . $supplier->error);

		$invoice = new FactureFournisseur($db);
		$invoice->socid = $supplier->id;
		$invoice->ref_supplier = 'EVT-' . dol_now();
		$invoice->date = dol_now();
		$this->assertGreaterThan(0, $invoice->create($user), 'the supplier invoice is created: ' . $invoice->error);

		$provider = (new ReflectionClass('TestPDPProvider'))->newInstanceWithoutConstructor();
		$eventid = $provider->addEvent('TEST', 'EINVOICING - test', 'test', $invoice);
		$this->assertGreaterThan(0, $eventid, 'the event is created');

		$obj = $db->fetch_object($db->query("SELECT elementtype, fk_element FROM " . MAIN_DB_PREFIX . "actioncomm WHERE id = " . ((int) $eventid)));
		$db->query("DELETE FROM " . MAIN_DB_PREFIX . "actioncomm WHERE id = " . ((int) $eventid));
		$invoice->delete($user);
		$supplier->delete($supplier->id);

		$this->assertSame('invoice_supplier', (string) $obj->elementtype);
		$this->assertSame((int) $invoice->id, (int) $obj->fk_element, 'the event must point at the invoice it is about');
	}

	/**
	 * The event of an import says whether the invoice came in for the first time or was rebuilt by a
	 * re-import: without it, a re-imported draft carried two identical "Import of" events.
	 *
	 * @return	void
	 */
	public function testAReimportWritesItsOwnEvent()
	{
		global $db, $user, $langs;

		$supplier = new Societe($db);
		$supplier->name = 'EINVOICING TEST IMPORT EVENT';
		$supplier->fournisseur = 1;
		$supplier->code_fournisseur = 'auto';
		$this->assertGreaterThan(0, $supplier->create($user), 'the supplier is created: ' . $supplier->error);

		$invoice = new FactureFournisseur($db);
		$invoice->socid = $supplier->id;
		$invoice->ref_supplier = 'IMP-' . dol_now();
		$invoice->date = dol_now();
		$this->assertGreaterThan(0, $invoice->create($user), 'the supplier invoice is created: ' . $invoice->error);

		$provider = (new ReflectionClass('TestPDPProvider'))->newInstanceWithoutConstructor();
		$provider->name = 'TEST';
		$method = new ReflectionMethod('AbstractPDPProvider', 'addSupplierInvoiceImportEvent');
		$method->setAccessible(true);
		$document = (object) array('flow_id' => 'flow-of-the-test');

		$labels = array();
		$notes = array();
		foreach (array(0, (int) $invoice->id) as $rebuildId) {
			AbstractProtocol::$rebuildSupplierInvoiceId = $rebuildId;
			try {
				$eventid = $method->invoke($provider, $invoice, $document);
			} finally {
				AbstractProtocol::$rebuildSupplierInvoiceId = 0;
			}
			$this->assertGreaterThan(0, $eventid, 'the event is created');
			$obj = $db->fetch_object($db->query("SELECT label, note FROM " . MAIN_DB_PREFIX . "actioncomm WHERE id = " . ((int) $eventid)));
			$db->query("DELETE FROM " . MAIN_DB_PREFIX . "actioncomm WHERE id = " . ((int) $eventid));
			$labels[] = (string) $obj->label;
			$notes[] = (string) $obj->note;
		}
		$invoice->delete($user);
		$supplier->delete($supplier->id);

		// The wording belongs to the lang file (and the language of the instance), so compare with the key.
		$this->assertSame('EINVOICING - ' . $langs->transnoentitiesnoconv('EInvoicingEventImportLabel', $invoice->ref_supplier), $labels[0]);
		$this->assertSame('EINVOICING - ' . $langs->transnoentitiesnoconv('EInvoicingEventReimportLabel', $invoice->ref_supplier), $labels[1]);
		$this->assertNotSame($labels[0], $labels[1], 'a re-import must not read like a first import');
		$this->assertStringStartsWith($langs->transnoentitiesnoconv('EInvoicingEventReimportNote', 'flow-of-the-test', 'TEST', einvoicingModuleStamp()), $notes[1]);
	}

	/**
	 * EINVOICING_SAVE_ALWAYS_ALSO (#980): the Original is kept beside the imported Converted, the readable
	 * view of a Factur-X is fetched on 'original+readable' only, and EINVOICING_PREFER_ORIGINAL reads as
	 * 'original' instead of driving the import.
	 *
	 * @return	void
	 */
	public function testSaveAlwaysAlsoKeepsTheOriginalBesideTheConverted()
	{
		global $conf;

		$saved = array(getDolGlobalString('EINVOICING_SAVE_ALWAYS_ALSO'), getDolGlobalString('EINVOICING_PREFER_ORIGINAL'));
		$provider = (new ReflectionClass('TestPDPProvider'))->newInstanceWithoutConstructor();
		$others = new ReflectionMethod('AbstractPDPProvider', 'fetchOtherReceivedFormats');
		$others->setAccessible(true);
		$readable = new ReflectionMethod('AbstractPDPProvider', 'wantsReadableView');
		$readable->setAccessible(true);
		$imported = array('doc_type' => 'Converted', 'documents' => array('Converted' => '<cii/>', 'Original' => '%PDF-1.7'));

		try {
			$conf->global->EINVOICING_SAVE_ALWAYS_ALSO = '';
			$conf->global->EINVOICING_PREFER_ORIGINAL = '';
			$this->assertSame('', AbstractPDPProvider::getSaveAlwaysAlso());
			$this->assertSame(array(), $others->invoke($provider, 'flow', $imported), 'Off by default');
			$this->assertFalse($readable->invoke($provider, 'FACTURX'), 'A Factur-X is already readable');
			$this->assertTrue($readable->invoke($provider, 'CII'));

			$conf->global->EINVOICING_PREFER_ORIGINAL = '1';
			$this->assertSame('original', AbstractPDPProvider::getSaveAlwaysAlso(), 'The former option reads as original');

			$conf->global->EINVOICING_SAVE_ALWAYS_ALSO = 'original';
			$this->assertSame(array('Original' => '%PDF-1.7'), $others->invoke($provider, 'flow', $imported), 'Already fetched, not asked twice');
			$this->assertSame(array(), $others->invoke($provider, 'flow', array('doc_type' => 'Original', 'documents' => array())), 'An imported Original is already kept');
			$this->assertFalse($readable->invoke($provider, 'FACTURX'));

			$conf->global->EINVOICING_SAVE_ALWAYS_ALSO = 'original+readable';
			$this->assertTrue($readable->invoke($provider, 'FACTURX'), 'Asked even for a Factur-X');

			$conf->global->EINVOICING_SAVE_ALWAYS_ALSO = 'anything';
			$this->assertSame('', AbstractPDPProvider::getSaveAlwaysAlso(), 'An unknown value keeps nothing more');
		} finally {
			$conf->global->EINVOICING_SAVE_ALWAYS_ALSO = $saved[0];
			$conf->global->EINVOICING_PREFER_ORIGINAL = $saved[1];
		}
	}

	/**
	 * Call the protected makeStorableDebugPayload() of AbstractPDPProvider.
	 *
	 * @param	string|null	$payload	Payload as the provider received it
	 * @return	string					What would be written in the trace
	 */
	private function makeStorable($payload)
	{
		// Without the constructor: the method under test reads no property, and no setup is loaded
		$provider = (new ReflectionClass('TestPDPProvider'))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod('AbstractPDPProvider', 'makeStorableDebugPayload');
		$method->setAccessible(true);

		return $method->invoke($provider, $payload);
	}

	/**
	 * A payload that fits its column is stored as it is.
	 *
	 * @return	void
	 */
	public function testPayloadThatFitsIsUntouched()
	{
		$xml = '<?xml version="1.0" encoding="UTF-8"?><Invoice>' . str_repeat('<Line>Caf&#233; 1,00</Line>', 100) . '</Invoice>';

		$this->assertSame($xml, $this->makeStorable($xml), 'A payload under the limit must be stored unchanged');
		$this->assertSame('', $this->makeStorable(''), 'An empty payload stays empty');
		$this->assertSame('', $this->makeStorable(null), 'A null payload is stored as an empty string');
	}

	/**
	 * A payload over the limit is stored truncated and says so, instead of losing the whole trace.
	 *
	 * @return	void
	 */
	public function testOversizedPayloadIsTruncatedAndMarked()
	{
		$max = AbstractPDPProvider::LOGCALL_MAX_PAYLOAD_SIZE;
		$xml = str_repeat('a', $max + 5000);

		$stored = $this->makeStorable($xml);

		$this->assertLessThanOrEqual($max, strlen($stored), 'A stored payload never exceeds the size of its column');
		$this->assertSame(str_repeat('a', 1000), substr($stored, 0, 1000), 'The beginning of the payload is the one received');

		// What the marker announces is really what was dropped
		$reg = array();
		$this->assertSame(1, preg_match('/\n\[truncated: (\d+) more bytes\]$/', $stored, $reg), 'A truncated payload says how much it left out');
		$kept = strlen($stored) - strlen($reg[0]);
		$this->assertSame(strlen($xml), $kept + (int) $reg[1], 'Kept bytes plus dropped bytes make the payload back');
	}

	/**
	 * The cut never leaves a multi-byte character in half: half a character makes the column invalid
	 * UTF-8, which is the SQL error 1366 the storable payload exists to avoid.
	 *
	 * @return	void
	 */
	public function testTruncationCutsOnACharacterBoundary()
	{
		$max = AbstractPDPProvider::LOGCALL_MAX_PAYLOAD_SIZE;

		// Four sizes so the cut falls on each byte of the "é" (2 bytes) and of the "€" (3 bytes)
		foreach (array(0, 1, 2, 3) as $shift) {
			$payload = str_repeat('a', $max - 64 - $shift) . str_repeat('é€', 100);

			$stored = $this->makeStorable($payload);

			$this->assertSame(1, preg_match('//u', $stored), 'A truncated payload stays valid UTF-8 (shift ' . $shift . ')');
			$this->assertLessThanOrEqual($max, strlen($stored), 'A stored payload never exceeds the size of its column');
		}
	}

	/**
	 * A status we sent on a supplier invoice can be listed by the platform before it gets its type:
	 * it must still be linked to that invoice, not shown as an unknown customer invoice "NOTFOUND".
	 *
	 * @return	void
	 */
	public function testAnUntypedFlowWeSentOnASupplierInvoiceIsASupplierInvoiceStatus()
	{
		global $db, $conf;

		$savedProvider = getDolGlobalString('EINVOICING_PDP');
		$conf->global->EINVOICING_PDP = 'ESALINK';
		$flowId = 'untyped-lc-' . uniqid();

		try {
			$this->assertGreaterThan(0, (new EInvoicing($db))->storeStatusMessage(1, 'invoice_supplier', 205, '', 'out', $flowId), (string) $db->lasterror());

			$provider = (new ReflectionClass('TestPDPProvider'))->newInstanceWithoutConstructor();
			$provider->db = $db;
			$method = new ReflectionMethod('AbstractPDPProvider', 'resolveFlowType');
			$method->setAccessible(true);

			$resolved = $method->invoke($provider, $flowId, null);
			$typed = $method->invoke($provider, $flowId, 'CustomerInvoice');
			$unknown = $method->invoke($provider, 'not-sent-by-us-' . uniqid(), null);
		} finally {
			$db->query("DELETE FROM " . $db->prefix() . "einvoicing_lifecycle_msg WHERE flow_id = '" . $db->escape($flowId) . "'");
			$conf->global->EINVOICING_PDP = $savedProvider;
		}

		$this->assertSame('SupplierInvoiceLC', $resolved);
		$this->assertSame('CustomerInvoice', $typed, 'A type given by the platform is never replaced');
		$this->assertNull($unknown, 'A flow we never sent keeps its missing type');
	}

	/**
	 * A binary payload is base64-encoded, and what is stored of it decodes: the trace is cut on a
	 * 4-character boundary, not in the middle of an encoded group.
	 *
	 * @return	void
	 */
	public function testBinaryPayloadStaysDecodable()
	{
		$binary = str_repeat("\x00\xff\xfe", 100);	// not valid UTF-8

		$stored = $this->makeStorable($binary);
		$this->assertStringStartsWith('[base64] ', $stored, 'A binary payload is stored base64-encoded');
		$this->assertSame($binary, base64_decode(substr($stored, strlen('[base64] '))), 'A short binary payload is stored whole');

		$max = AbstractPDPProvider::LOGCALL_MAX_PAYLOAD_SIZE;
		$big = str_repeat("\x00\xff\xfe", $max);

		$stored = $this->makeStorable($big);
		$this->assertLessThanOrEqual($max, strlen($stored), 'A stored payload never exceeds the size of its column');
		$this->assertSame(1, preg_match('/\n\[truncated: \d+ more bytes\]$/', $stored), 'A truncated payload says how much it left out');

		$encoded = substr($stored, strlen('[base64] '), strpos($stored, "\n[truncated:") - strlen('[base64] '));
		$decoded = base64_decode($encoded, true);
		$this->assertNotSame(false, $decoded, 'What is stored of a binary payload can still be decoded');
		$this->assertSame(substr($big, 0, strlen($decoded)), $decoded, 'It decodes to the beginning of the payload');
	}
}
