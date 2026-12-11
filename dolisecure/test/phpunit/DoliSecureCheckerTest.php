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
 *      \file       dolisecure/test/phpunit/DoliSecureCheckerTest.php
 *      \ingroup    dolisecure
 *      \brief      PHPUnit tests for DoliSecureChecker: CPE matching, description fallback
 *                  parsing, fixed-version extraction, severity ranking and cache staleness.
 *      \remarks    To run as CLI: export DOLIBARR_HTDOCS=/path/to/htdocs, then
 *                  phpunit dolisecure/test/phpunit/DoliSecureCheckerTest.php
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
 * Exposes the protected matching helpers of DoliSecureChecker so the tests can call them.
 */
class DoliSecureCheckerProxy extends DoliSecureChecker
{
	/**
	 * The helpers under test never touch $this->db, so a null handler is enough.
	 */
	public function __construct()
	{
		parent::__construct(null);
	}

	/**
	 * @param array<string,mixed> $cve		Decoded 'cve' object from the NVD API
	 * @param string				$version	Installed version (X.Y.Z)
	 * @return ?bool
	 */
	public function cpeMatches(array $cve, $version)
	{
		return $this->cpeConfigurationMatches($cve, $version);
	}

	/**
	 * @param string $description	English CVE description
	 * @param string $version		Installed version (X.Y.Z)
	 * @return bool
	 */
	public function descAffected($description, $version)
	{
		return $this->descriptionIndicatesAffected($description, $version);
	}

	/**
	 * @param array<string,mixed> $cve			Decoded 'cve' object from the NVD API
	 * @param string				$description	English CVE description
	 * @return ?string
	 */
	public function fixedVersion(array $cve, $description)
	{
		return $this->extractFixedVersion($cve, $description);
	}
}

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 */
class DoliSecureCheckerTest extends PHPUnit\Framework\TestCase
{
	/**
	 * @var DoliSecureCheckerProxy
	 */
	private $proxy;

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		$this->proxy = new DoliSecureCheckerProxy();
	}

	/**
	 * The installed version is DOL_VERSION stripped of any dev/alpha suffix.
	 *
	 * @return void
	 */
	public function testGetInstalledVersionStripsSuffix()
	{
		$version = $this->proxy->getInstalledVersion();
		$this->assertMatchesRegularExpression('/^[0-9]+(\.[0-9]+)*$/', $version, 'DOL_VERSION='.DOL_VERSION);
	}

	/**
	 * @return void
	 */
	public function testGetCacheDelayDefaultsTo24Hours()
	{
		global $conf;
		$saved = isset($conf->global->DOLISECURE_CACHE_DELAY_HOURS) ? $conf->global->DOLISECURE_CACHE_DELAY_HOURS : null;
		unset($conf->global->DOLISECURE_CACHE_DELAY_HOURS);
		$this->assertSame(24 * 3600, $this->proxy->getCacheDelay());
		if ($saved !== null) {
			$conf->global->DOLISECURE_CACHE_DELAY_HOURS = $saved;
		}
	}

	/**
	 * @return void
	 */
	public function testIsCacheStale()
	{
		global $conf;
		$saveddate = isset($conf->global->DOLISECURE_LAST_CHECK_DATE) ? $conf->global->DOLISECURE_LAST_CHECK_DATE : null;
		$saveddelay = isset($conf->global->DOLISECURE_CACHE_DELAY_HOURS) ? $conf->global->DOLISECURE_CACHE_DELAY_HOURS : null;

		unset($conf->global->DOLISECURE_LAST_CHECK_DATE);
		$this->assertTrue($this->proxy->isCacheStale(), 'no date cached means stale');

		$conf->global->DOLISECURE_LAST_CHECK_DATE = dol_now();
		$this->assertFalse($this->proxy->isCacheStale(), 'fresh date means not stale');

		$conf->global->DOLISECURE_LAST_CHECK_DATE = dol_now() - 25 * 3600;
		unset($conf->global->DOLISECURE_CACHE_DELAY_HOURS);
		$this->assertTrue($this->proxy->isCacheStale(), '25h old with a 24h delay means stale');

		$conf->global->DOLISECURE_CACHE_DELAY_HOURS = '48';
		$this->assertFalse($this->proxy->isCacheStale(), '25h old with a 48h delay means not stale');

		if ($saveddate !== null) {
			$conf->global->DOLISECURE_LAST_CHECK_DATE = $saveddate;
		} else {
			unset($conf->global->DOLISECURE_LAST_CHECK_DATE);
		}
		if ($saveddelay !== null) {
			$conf->global->DOLISECURE_CACHE_DELAY_HOURS = $saveddelay;
		}
	}

	/**
	 * @return void
	 */
	public function testGetMaxSeverityOrdersByDanger()
	{
		$this->assertSame('', DoliSecureChecker::getMaxSeverity(array()));
		$this->assertSame('LOW', DoliSecureChecker::getMaxSeverity(array(array('severity' => 'LOW'))));
		$this->assertSame('CRITICAL', DoliSecureChecker::getMaxSeverity(array(
			array('severity' => 'LOW'),
			array('severity' => 'HIGH'),
			array('severity' => 'CRITICAL'),
			array('severity' => 'MEDIUM'),
		)));
		$this->assertSame('HIGH', DoliSecureChecker::getMaxSeverity(array(
			array('severity' => 'high'),
			array('severity' => ''),
		)));
	}

	/**
	 * @return void
	 */
	public function testSeverityColorsReturnsBgAndBorder()
	{
		foreach (array('CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'UNKNOWN') as $severity) {
			$colors = DoliSecureChecker::severityColors($severity);
			$this->assertArrayHasKey('bg', $colors);
			$this->assertArrayHasKey('border', $colors);
			$this->assertMatchesRegularExpression('/^#[0-9a-fA-F]{6}$/', $colors['bg']);
		}
	}

	/**
	 * Description fallback: inclusive upper bound "up to X".
	 *
	 * @return void
	 */
	public function testDescriptionUpToIsInclusive()
	{
		$desc = 'Dolibarr up to 21.0.2 is affected by this issue.';
		$this->assertTrue($this->proxy->descAffected($desc, '21.0.2'));
		$this->assertTrue($this->proxy->descAffected($desc, '21.0.0'));
		$this->assertFalse($this->proxy->descAffected($desc, '21.0.3'));
	}

	/**
	 * Description fallback: exclusive upper bound "prior to X".
	 *
	 * @return void
	 */
	public function testDescriptionPriorToIsExclusive()
	{
		$desc = 'Dolibarr prior to 22.0.0 is affected.';
		$this->assertTrue($this->proxy->descAffected($desc, '21.9.9'));
		$this->assertFalse($this->proxy->descAffected($desc, '22.0.0'));
	}

	/**
	 * Description fallback: explicit inclusive range "vA through vB".
	 *
	 * @return void
	 */
	public function testDescriptionThroughRange()
	{
		$desc = 'Dolibarr v20.0.0 through v20.0.3 is affected.';
		$this->assertTrue($this->proxy->descAffected($desc, '20.0.0'));
		$this->assertTrue($this->proxy->descAffected($desc, '20.0.3'));
		$this->assertFalse($this->proxy->descAffected($desc, '20.0.4'));
	}

	/**
	 * Description fallback: slash-separated exact list.
	 *
	 * @return void
	 */
	public function testDescriptionSlashList()
	{
		$desc = 'Dolibarr 23.0.0/23.0.1 are affected.';
		$this->assertTrue($this->proxy->descAffected($desc, '23.0.1'));
		$this->assertFalse($this->proxy->descAffected($desc, '23.0.2'));
	}

	/**
	 * Description fallback: a description that never mentions Dolibarr must not match.
	 *
	 * @return void
	 */
	public function testDescriptionWithoutDolibarrNeverMatches()
	{
		$this->assertFalse($this->proxy->descAffected('Some product up to 99.0 is affected.', '1.0.0'));
		$this->assertFalse($this->proxy->descAffected('', '1.0.0'));
	}

	/**
	 * CPE matching: exact pinned version, no range.
	 *
	 * @return void
	 */
	public function testCpeExactVersion()
	{
		$cve = array('configurations' => array(array('nodes' => array(array('cpeMatch' => array(
			array('criteria' => 'cpe:2.3:a:dolibarr:dolibarr:21.0.0:*:*:*:*:*:*:*', 'vulnerable' => true),
		))))));
		$this->assertTrue($this->proxy->cpeMatches($cve, '21.0.0'));
		$this->assertFalse($this->proxy->cpeMatches($cve, '21.0.1'), 'a Dolibarr CPE entry exists but does not pin this version');
	}

	/**
	 * CPE matching: versionEndExcluding bound, with the escaped CPE product name.
	 *
	 * @return void
	 */
	public function testCpeVersionEndExcluding()
	{
		$cve = array('configurations' => array(array('nodes' => array(array('cpeMatch' => array(
			array('criteria' => 'cpe:2.3:a:dolibarr:dolibarr_erp\\/crm:*:*:*:*:*:*:*:*', 'vulnerable' => true, 'versionEndExcluding' => '22.0.0'),
		))))));
		$this->assertTrue($this->proxy->cpeMatches($cve, '21.0.0'));
		$this->assertFalse($this->proxy->cpeMatches($cve, '22.0.0'));
	}

	/**
	 * CPE matching: no configuration data at all means "unknown" (null), not "not affected".
	 *
	 * @return void
	 */
	public function testCpeNoDataReturnsNull()
	{
		$this->assertNull($this->proxy->cpeMatches(array(), '21.0.0'));
		$cve = array('configurations' => array(array('nodes' => array(array('cpeMatch' => array(
			array('criteria' => 'cpe:2.3:a:otherproduct:other:*:*:*:*:*:*:*:*', 'vulnerable' => true),
		))))));
		$this->assertNull($this->proxy->cpeMatches($cve, '21.0.0'), 'only non-Dolibarr CPE entries means no usable data');
	}

	/**
	 * Fixed version: only an exclusive upper bound is ever reported.
	 *
	 * @return void
	 */
	public function testExtractFixedVersion()
	{
		$cve = array('configurations' => array(array('nodes' => array(array('cpeMatch' => array(
			array('criteria' => 'cpe:2.3:a:dolibarr:dolibarr:*:*:*:*:*:*:*:*', 'vulnerable' => true, 'versionEndExcluding' => '22.0.0'),
		))))));
		$this->assertSame('22.0.0', $this->proxy->fixedVersion($cve, ''));
		$this->assertSame('22.0.0', $this->proxy->fixedVersion(array(), 'Dolibarr prior to 22.0.0 is affected.'));
		$this->assertNull($this->proxy->fixedVersion(array(), 'Dolibarr up to 21.0.2 is affected.'), 'an inclusive bound does not tell which version fixes it');
		$this->assertNull($this->proxy->fixedVersion(array(), 'Dolibarr is affected.'));
	}
}
