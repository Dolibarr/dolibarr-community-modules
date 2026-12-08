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
 * \file		test/phpunit/RefuseReceivedInvoiceTest.php
 * \ingroup		einvoicing
 * \brief		A received invoice of the reception journal refused without being imported, or ignored.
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
dol_include_once('einvoicing/class/providers/SuperPDPProvider.class.php');
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/class/utils/ReceivedInvoiceFlow.class.php');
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
$langs->load('einvoicing@einvoicing');


/**
 * An access point that reads the stored documents and keeps the statuses it is given, without a network.
 */
class RefuseReceivedInvoiceTestProvider extends SuperPDPProvider
{
	/** @var string[]	CDAR files posted */
	public $posted = array();
	/** @var int		HTTP code answered to a posted status */
	public $answerCode = 200;

	/**
	 * @param	string	$flowId		Flow
	 * @param	string	$docType	Document
	 * @param	string	$callType	Unused
	 * @return	array{status_code:int,response:?string}
	 */
	protected function fetchFlowDataFromApi($flowId, $docType, $callType = '')
	{
		return array('status_code' => 404, 'response' => null);
	}

	/**
	 * @param	string					$resource		Resource
	 * @param	string					$method			Method
	 * @param	mixed					$params			Parameters
	 * @param	array<string,string>	$extraHeaders	Headers
	 * @param	string					$callType		Type of call
	 * @return	array<string,mixed>
	 */
	public function callApi($resource, $method, $params = false, $extraHeaders = [], $callType = '')
	{
		if ($method == 'POSTALREADYFORMATED') {
			$this->posted[] = (string) file_get_contents($params['file']->getFilename());
			return array('status_code' => $this->answerCode, 'response' => ($this->answerCode == 200 ? array('flowId' => 'cdar_test') : array('message' => 'Refused by the test')));
		}

		return array('status_code' => 200, 'response' => json_encode(array('acknowledgement' => array('status' => 'Ok'))));
	}
}


/**
 * Tests of the refusal of a received invoice that is not imported
 */
class RefuseReceivedInvoiceTest extends CommonClassTest
{
	/** @var Document	Row of the journal of the test */
	private $document;
	/** @var string		SIREN of the vendor of the test invoice, unknown to the database */
	private $siren;
	/** @var ?string	Access point of the setup, put back after a test */
	private $pdp;

	/**
	 * A received invoice of the sample, from a vendor no thirdparty knows, waiting for validation.
	 *
	 * @return	void
	 */
	protected function setUp(): void
	{
		global $conf, $db, $user;

		parent::setUp();
		$this->pdp = $conf->global->EINVOICING_PDP ?? null;
		$conf->global->EINVOICING_PDP = 'SUPERPDP';	// Where a status sent is recorded

		$this->siren = '9' . str_pad((string) (getmypid() % 100000000), 8, '0', STR_PAD_LEFT);
		$xml = str_replace('000000002', $this->siren, (string) file_get_contents(__DIR__ . '/../samples/SPECIMEN-doli_ok.cii.xml'));

		$this->document = new Document($db);
		$this->document->date_creation = dol_now();
		$this->document->fk_user_creat = $user->id;
		$this->document->flow_id = 'rri_' . getmypid();
		$this->document->flow_type = 'SupplierInvoice';
		$this->document->flow_direction = 'In';
		$this->document->submittedat = dol_now();
		$this->document->provider = 'TESTREFUSE';
		$this->document->entity = 1;
		$this->document->processing_status = Document::PROCESSING_TO_VALIDATE;
		$this->assertGreaterThan(0, $this->document->create($user, 1));

		$dir = Document::flowStorageDir('TESTREFUSE', $this->document->flow_id);
		dol_mkdir($dir);
		file_put_contents($dir . '/Converted.xml', $xml);
		file_put_contents($dir . '/manifest.json', json_encode(array('Converted' => array('status_code' => 200, 'file' => 'Converted.xml'))));
	}

	/**
	 * @return	void
	 */
	protected function tearDown(): void
	{
		global $conf, $user, $db;

		Document::deleteStoredFlowFiles('TESTREFUSE', $this->document->flow_id);
		$db->query("DELETE FROM " . MAIN_DB_PREFIX . "einvoicing_lifecycle_msg WHERE element_type = '" . Document::JOURNAL_ELEMENT_TYPE . "' AND element_id = " . ((int) $this->document->id));
		$this->document->delete($user, 1);
		if ($this->pdp === null) {
			unset($conf->global->EINVOICING_PDP);
		} else {
			$conf->global->EINVOICING_PDP = $this->pdp;
		}
		parent::tearDown();
	}

	/**
	 * @return	RefuseReceivedInvoiceTestProvider
	 */
	private function provider()
	{
		global $db;

		$provider = new RefuseReceivedInvoiceTestProvider($db);
		$provider->providerName = 'TESTREFUSE';

		return $provider;
	}

	/**
	 * @return	string		Status of the flow of the test in the journal
	 */
	private function status()
	{
		$this->document->fetch($this->document->id);

		return (string) $this->document->processing_status;
	}

	/**
	 * @return	string		A reason of a refusal
	 */
	private function reason()
	{
		global $db;

		$einvoicing = new EInvoicing($db);

		$reasons = array_keys((array) $einvoicing->getReasonsByStatus(EInvoicing::STATUS_REFUSED, 0));

		return (string) reset($reasons);
	}

	/**
	 * The refusal is about the invoice as its vendor sent it - its number, its date, its SIREN - and is
	 * recorded on the row of the journal, which is then refused.
	 *
	 * @return	void
	 */
	public function testARefusalGoesToTheVendorOfTheDocumentAndIsRecordedOnTheJournal()
	{
		global $db;

		$provider = $this->provider();
		$result = $provider->refuseJournalFlow((int) $this->document->id, $this->reason());

		$this->assertSame(1, $result['res'], $result['message']);
		$this->assertSame(Document::PROCESSING_REFUSED, $this->status());
		$this->assertCount(1, $provider->posted);
		$cdar = $provider->posted[0];
		$this->assertStringContainsString('<ram:IssuerAssignedID>SPECIMEN-260506-212250</ram:IssuerAssignedID>', $cdar);
		$this->assertStringContainsString('>' . $this->siren . '</ram:GlobalID>', $cdar);
		$this->assertStringContainsString('20260506', $cdar);
		$this->assertStringContainsString('315143296_1940', $cdar, 'sent to the electronic address of the vendor on its invoice');

		$einvoicing = new EInvoicing($db);
		$this->assertTrue($einvoicing->hasLiveStatusMessage((int) $this->document->id, Document::JOURNAL_ELEMENT_TYPE, EInvoicing::STATUS_REFUSED));

		// Refused, it does not wait any more: a second refusal sends nothing
		$this->assertSame(0, $provider->refuseJournalFlow((int) $this->document->id, $this->reason())['res']);
		$this->assertCount(1, $provider->posted);
	}

	/**
	 * A refusal without its reason, or one the access point does not take, leaves the invoice waiting.
	 *
	 * @return	void
	 */
	public function testARefusalNotSentLeavesTheInvoiceWaiting()
	{
		$provider = $this->provider();
		$this->assertSame(-1, $provider->refuseJournalFlow((int) $this->document->id, '')['res']);
		$this->assertSame(-1, $provider->refuseJournalFlow((int) $this->document->id, 'NOT_A_REASON')['res']);
		$this->assertCount(0, $provider->posted);
		$this->assertSame(Document::PROCESSING_TO_VALIDATE, $this->status());

		$provider->answerCode = 400;
		$this->assertSame(-1, $provider->refuseJournalFlow((int) $this->document->id, $this->reason())['res']);
		$this->assertSame(Document::PROCESSING_TO_VALIDATE, $this->status());
		$this->assertStringContainsString('Refused by the test', (string) $this->document->processing_message);
	}

	/**
	 * An ignored invoice is neither imported nor answered, and can be taken back.
	 *
	 * @return	void
	 */
	public function testAnIgnoredInvoiceCanBeTakenBack()
	{
		$provider = $this->provider();

		$this->assertSame(1, $provider->ignoreJournalFlow((int) $this->document->id));
		$this->assertSame(Document::PROCESSING_IGNORED, $this->status());
		$this->assertTrue($this->document->isReceivedInvoiceNotImported());
		$this->assertFalse((new ReceivedInvoiceFlow($this->document->db, $this->document))->isOpen(), 'ignored, it cannot be changed');
		$this->assertSame(0, $provider->refuseJournalFlow((int) $this->document->id, $this->reason())['res']);
		$this->assertCount(0, $provider->posted);

		$this->assertSame(1, $provider->reopenJournalFlow((int) $this->document->id));
		$this->assertSame(Document::PROCESSING_TO_VALIDATE, $this->status());
		$this->assertSame(0, $provider->reopenJournalFlow((int) $this->document->id), 'only an ignored invoice is taken back');
	}
}
