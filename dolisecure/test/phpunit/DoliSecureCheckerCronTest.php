<?php
/* Copyright (C) 2026 Joliciel	<contact@joliciel.fr>
 * Copyright (C) 2026		MDW		<mdeweerd@users.noreply.github.com>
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
 *      \file       dolisecure/test/phpunit/DoliSecureCheckerCronTest.php
 *      \ingroup    dolisecure
 *      \brief      PHPUnit test for the cron return-code contract of DoliSecureChecker::doScheduledJob:
 *                  the core cron runner (Cronjob::run_jobs) treats any non-zero, non-bool return as an
 *                  error, so the method must return 0 on success and <>0 on failure.
 *      \remarks    To run as CLI: export DOLIBARR_HTDOCS=/path/to/htdocs, then
 *                  phpunit dolisecure/test/phpunit/DoliSecureCheckerCronTest.php
 */

global $conf, $user, $langs, $db;

// DOLIBARR_HTDOCS is honoured first so the module can be tested against any supported core.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__).'/../../htdocs';
}
if (!file_exists($dolibarrHtdocs.'/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "'.$dolibarrHtdocs.'". Set DOLIBARR_HTDOCS to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs.'/master.inc.php';
dol_include_once('/dolisecure/class/dolisecurechecker.class.php');

/**
 * Stubs check() with a canned result so doScheduledJob can be tested without network or DB access.
 */
class DoliSecureCheckerCronProxy extends DoliSecureChecker
{
	/**
	 * @var array<string,mixed>	Canned result returned by check()
	 */
	public $checkResult = array();

	/**
	 * The stubbed path never touches $this->db, so a null handler is enough.
	 */
	public function __construct()
	{
		parent::__construct(null);
	}

	/**
	 * @param bool $forcerefresh	Ignored: the canned result is always returned
	 * @return array<string,mixed>
	 */
	public function check($forcerefresh = false)
	{
		return $this->checkResult;
	}
}

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 */
class DoliSecureCheckerCronTest extends PHPUnit\Framework\TestCase
{
	/**
	 * @var DoliSecureCheckerCronProxy
	 */
	private $proxy;

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		$this->proxy = new DoliSecureCheckerCronProxy();
	}

	/**
	 * A successful check (status 'ok' or 'vulnerable') must return 0: the cron runner treats any
	 * other non-bool return as a failure and, with an empty $error, shows "Erreur inconnue".
	 *
	 * @return void
	 */
	public function testDoScheduledJobReturnsZeroOnSuccess()
	{
		foreach (array('ok', 'vulnerable') as $status) {
			$this->proxy->checkResult = array('status' => $status, 'date' => 0, 'version' => '24.0.0', 'error' => '', 'cves' => array());
			$this->assertSame(0, $this->proxy->doScheduledJob(0), 'status "'.$status.'" must return 0 (only 0 is OK for the cron runner)');
		}
	}

	/**
	 * A failed check must return a non-zero code and expose the error message so the cron runner
	 * reports it instead of the generic "Erreur inconnue".
	 *
	 * @return void
	 */
	public function testDoScheduledJobReturnsNonZeroAndErrorOnFailure()
	{
		$this->proxy->checkResult = array('status' => 'error', 'date' => 0, 'version' => '24.0.0', 'error' => 'HTTP 503', 'cves' => array());
		$this->assertSame(-1, $this->proxy->doScheduledJob(0));
		$this->assertSame('HTTP 503', $this->proxy->error);
	}
}
