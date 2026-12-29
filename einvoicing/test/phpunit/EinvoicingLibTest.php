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
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * or see https://www.gnu.org/
 */

/**
 *      \file       test/phpunit/EinvoicingLibTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the functions of einvoicing/lib/einvoicing.lib.php: the tax
 *                  identifier of the seller (BT-31 / BT-32), the VAT point date code (BT-8), the
 *                  invoicing period derived from the lines (BG-14), the redirect allowlist of
 *                  the OAuth callback page, the url of a dropdown entry and the state of the
 *                  scheduled synchronization.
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
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
dol_include_once('einvoicing/lib/einvoicing.lib.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class EinvoicingLibTest extends CommonClassTest
{
	/**
	 * @var	string|null|false	Entry of the module Scheduled jobs in $conf->modules before the test, false while untouched
	 */
	private $savedCronModule = false;

	/**
	 * Turn the module Scheduled jobs on or off for this test only, the way isModEnabled() reads it.
	 * tearDown() gives it back as the instance had it.
	 *
	 * @param	bool	$on		True to have it enabled
	 * @return	void
	 */
	private function cronModule($on)
	{
		global $conf;

		if ($this->savedCronModule === false) {
			$this->savedCronModule = isset($conf->modules['cron']) ? $conf->modules['cron'] : null;
		}
		if ($on) {
			$conf->modules['cron'] = 'cron';
		} else {
			unset($conf->modules['cron']);
		}
	}

	/**
	 * A seller, described the way Societe::setMysoc() describes $mysoc.
	 *
	 * @param	int|string	$assuj		->tva_assuj, which the core fills from FACTURE_TVAOPTION
	 * @param	string		$vatNumber	Intra-community VAT number, '' for a company that has none
	 * @param	string		$siren		Professional id 1
	 * @return	Societe
	 */
	private function seller($assuj, $vatNumber, $siren = '000000001')
	{
		global $db;

		$seller = new Societe($db);
		$seller->name = 'Seller';
		$seller->tva_assuj = $assuj;
		$seller->tva_intra = $vatNumber;
		$seller->idprof1 = $siren;
		$seller->country_code = 'FR';

		return $seller;
	}

	/**
	 * The module follows what the core made of the company setup: a seller subject to VAT declares its
	 * VAT number, and nothing about the existing documents changes.
	 *
	 * @return void
	 */
	public function testTheCompanySetupDecidesWhenSubjectToVat()
	{
		$seller = $this->seller(1, 'FR87892304189');

		$this->assertSame('standard', einvoicingSellerVatRegime($seller));
		$this->assertSame(
			array(array('type' => 'VA', 'value' => 'FR87892304189')),
			einvoicingSellerTaxRegistrations($seller)
		);
	}

	/**
	 * "VAT is not used" is FACTURE_TVAOPTION 0, which setMysoc() turns into tva_assuj 0. The seller has
	 * no VAT identifier to declare and its SIREN becomes the tax registration identifier, which is what
	 * BR-E-02 accepts in its place.
	 *
	 * @return void
	 */
	public function testTheSirenIsDeclaredWhenNotSubjectToVat()
	{
		$seller = $this->seller(0, '');

		$this->assertSame('franchise', einvoicingSellerVatRegime($seller));
		$this->assertSame(
			array(array('type' => 'FC', 'value' => '000000001')),
			einvoicingSellerTaxRegistrations($seller)
		);
	}

	/**
	 * A franchise seller that holds a VAT number declares it next to its SIREN when the buyer is abroad:
	 * the e-reporting of an international sale requires it (issue #1351). A domestic sale is unchanged.
	 *
	 * @return void
	 */
	public function testAFranchiseSellerDeclaresItsVatNumberToABuyerAbroad()
	{
		$seller = $this->seller(0, 'FR12000000001');

		$this->assertSame(
			array(array('type' => 'VA', 'value' => 'FR12000000001'), array('type' => 'FC', 'value' => '000000001')),
			einvoicingSellerTaxRegistrations($seller, 'CH')
		);
		$this->assertSame(
			array(array('type' => 'FC', 'value' => '000000001')),
			einvoicingSellerTaxRegistrations($seller, 'FR')
		);
		$this->assertSame(
			array(array('type' => 'FC', 'value' => '000000001')),
			einvoicingSellerTaxRegistrations($seller)
		);
		$this->assertSame(
			array(array('type' => 'FC', 'value' => '000000001')),
			einvoicingSellerTaxRegistrations($this->seller(0, ''), 'CH')
		);
	}

	/**
	 * setMysoc() does not hand over the same type on every supported core, and the module supports
	 * Dolibarr 17 and up. Up to 19 it assigns the constant as it is read from the database:
	 *
	 *   17 / 18 / 19    $this->tva_assuj = $conf->global->FACTURE_TVAOPTION;   ->  the string '0' / '1'
	 *   20 and above    $this->tva_assuj = getDolGlobalInt('FACTURE_TVAOPTION'); ->  the int 0 / 1
	 *
	 * Both forms are pinned here rather than left to whichever core happens to run the suite, since
	 * the answer must not depend on it.
	 *
	 * @return void
	 */
	public function testBothTypesSetMysocHandsOverAreUnderstood()
	{
		// Dolibarr 17 to 19.
		$this->assertSame('franchise', einvoicingSellerVatRegime($this->seller('0', '')));
		$this->assertSame('standard', einvoicingSellerVatRegime($this->seller('1', 'FR87892304189')));

		// Dolibarr 20 and above.
		$this->assertSame('franchise', einvoicingSellerVatRegime($this->seller(0, '')));
		$this->assertSame('standard', einvoicingSellerVatRegime($this->seller(1, 'FR87892304189')));

		// And the registration that follows from each, which is the point of the derivation.
		$this->assertSame(
			array(array('type' => 'FC', 'value' => '000000001')),
			einvoicingSellerTaxRegistrations($this->seller('0', ''))
		);
		$this->assertSame(
			array(array('type' => 'VA', 'value' => 'FR87892304189')),
			einvoicingSellerTaxRegistrations($this->seller('1', 'FR87892304189'))
		);
	}

	/**
	 * admin/company.php only ever writes 1 or 0, but the tva_assuj of a thirdparty also holds the
	 * literal forms and get_default_tva() reads them. This must answer the same as the core does.
	 *
	 * @return void
	 */
	public function testTheLiteralFormsAreReadTheWayTheCoreReadsThem()
	{
		$this->assertSame('franchise', einvoicingSellerVatRegime($this->seller('franchise', '')));
		$this->assertSame('standard', einvoicingSellerVatRegime($this->seller('reel', 'FR87892304189')));
	}

	/**
	 * The company setup is the only thing that decides, and no setting of this module can contradict
	 * it. A second place to state the regime would be a second place for it to be stated differently -
	 * a document declaring exempt lines while claiming a VAT registration, or the reverse - since the
	 * VAT category of each line is derived from the same ->tva_assuj by getCategoryRate(). Any constant
	 * left over from a version that offered the choice is ignored.
	 *
	 * @return void
	 */
	public function testNoModuleSettingCanContradictTheCompanySetup()
	{
		global $conf;

		$conf->global->EINVOICING_SELLER_VAT_REGIME = 'franchise';
		$this->assertSame('standard', einvoicingSellerVatRegime($this->seller(1, 'FR87892304189')));

		$conf->global->EINVOICING_SELLER_VAT_REGIME = 'standard';
		$this->assertSame('franchise', einvoicingSellerVatRegime($this->seller(0, '')));

		unset($conf->global->EINVOICING_SELLER_VAT_REGIME);
	}

	/**
	 * A seller subject to VAT that simply left the field empty must keep getting the explicit
	 * BADVATNUMBER message naming what to fill in. Falling back on its SIREN would build a document
	 * that passes BR-E-02 while stating the company is not registered for VAT, and would hide the
	 * missing field instead of reporting it.
	 *
	 * @return void
	 */
	public function testASellerSubjectToVatWithNoNumberDeclaresNothing()
	{
		$this->assertSame(array(), einvoicingSellerTaxRegistrations($this->seller(1, '')));
	}

	/**
	 * A company with no professional id recorded has nothing to declare either; the caller must not be
	 * handed an entry with an empty value, which would write an empty ram:ID.
	 *
	 * @return void
	 */
	public function testNoRegistrationIsBuiltWithoutAnIdentifierToPutInIt()
	{
		$this->assertSame(array(), einvoicingSellerTaxRegistrations($this->seller(0, '', '')));
	}

	/** @var array<string,string|null> Constants this test overwrites, as they were before */
	private $savedconstants = array();

	/** @var string|null Value of the allowlist constant before this test overwrote it */
	private $savedallowlist = null;

	/** @var bool Whether the constant existed at all before this test */
	private $hadallowlist = false;

	/**
	 * CommonClassTest keeps a reference to $conf, not a copy, so the constants written here would
	 * survive the class and reach whatever runs next. Give them back their initial value.
	 *
	 * @return void
	 */
	protected function tearDown(): void
	{
		global $conf;

		foreach ($this->savedconstants as $key => $value) {
			if ($value === null) {
				unset($conf->global->$key);
			} else {
				$conf->global->$key = $value;
			}
		}
		$this->savedconstants = array();

		if ($this->hadallowlist) {
			$conf->global->EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN = $this->savedallowlist;
		} else {
			unset($conf->global->EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN);
		}
		$this->hadallowlist = false;
		$this->savedallowlist = null;

		if ($this->savedCronModule !== false) {
			if ($this->savedCronModule === null) {
				unset($conf->modules['cron']);
			} else {
				$conf->modules['cron'] = $this->savedCronModule;
			}
			$this->savedCronModule = false;
		}

		parent::tearDown();
	}

	/**
	 * Set the VAT mode of the Tax/VAT module setup, the way its setup page does.
	 *
	 * @param	string	$product	'invoice' or 'payment'
	 * @param	string	$service	'invoice' or 'payment'
	 * @return	void
	 */
	private function setVatMode($product, $service)
	{
		global $conf;

		foreach (array('TAX_MODE_SELL_PRODUCT', 'TAX_MODE_SELL_SERVICE', 'EINVOICING_VAT_POINT_DATE_CODE') as $key) {
			if (!array_key_exists($key, $this->savedconstants)) {
				$this->savedconstants[$key] = isset($conf->global->$key) ? $conf->global->$key : null;
			}
		}

		$conf->global->TAX_MODE_SELL_PRODUCT = $product;
		$conf->global->TAX_MODE_SELL_SERVICE = $service;
		unset($conf->global->EINVOICING_VAT_POINT_DATE_CODE);
	}

	/**
	 * TAX_MODE 0, the French default. BT-8 is what XP Z12-012 annexe A makes of it, the declaration of
	 * the option for the payment of VAT on debits, so a seller who did not take that option declares
	 * nothing on a goods invoice: it has no option to signal and its VAT falls due on a delivery the
	 * document already dates. A document carrying a service is taxed on collection and says so.
	 *
	 * @return void
	 */
	public function testStandardSchemeDeclaresCollectionOnlyWhenItApplies()
	{
		$this->setVatMode('invoice', 'payment');

		$this->assertSame('', einvoicingVatPointDateCode(true, false));
		$this->assertSame('72', einvoicingVatPointDateCode(false, true));
		$this->assertSame('72', einvoicingVatPointDateCode(true, true));
		$this->assertFalse(einvoicingVatOnDebits());

		$this->assertFalse(einvoicingVatDueOnCollection(true, false));
		$this->assertTrue(einvoicingVatDueOnCollection(false, true));
		$this->assertTrue(einvoicingVatDueOnCollection(true, true));
	}

	/**
	 * TAX_MODE 1, "TVA d'apres les debits": the option is general and prevails over every invoice
	 * issued (G1.43), so every document declares 5 whatever it carries, and carries the legal mention
	 * that goes with the option. BR-FR-MAP-03 makes that mandatory on the service invoices. The down
	 * payment is the exception the socle itself carves out.
	 *
	 * @return void
	 */
	public function testDebitsSchemeDeclaresTheInvoiceDateEverywhere()
	{
		$this->setVatMode('invoice', 'invoice');

		$this->assertSame('5', einvoicingVatPointDateCode(true, false));
		$this->assertSame('5', einvoicingVatPointDateCode(false, true));
		$this->assertSame('72', einvoicingVatPointDateCode(true, false, true));
		$this->assertTrue(einvoicingVatOnDebits());

		$this->assertFalse(einvoicingVatDueOnCollection(true, false));
		$this->assertFalse(einvoicingVatDueOnCollection(false, true));
	}

	/**
	 * TAX_MODE 2: everything falls due on collection.
	 *
	 * @return void
	 */
	public function testEverythingOnPaymentDeclaresThePaymentDate()
	{
		$this->setVatMode('payment', 'payment');

		$this->assertSame('72', einvoicingVatPointDateCode(true, false));
		$this->assertSame('72', einvoicingVatPointDateCode(false, true));
		$this->assertFalse(einvoicingVatOnDebits());

		$this->assertTrue(einvoicingVatDueOnCollection(true, false));
		$this->assertTrue(einvoicingVatDueOnCollection(false, false));
	}

	/**
	 * @phpcs:ignore
	 * "La TVA est exigible a l'encaissement de l'acompte pour les livraisons de biens comme pour les prestations de service, meme avec option sur les debits" (XP Z12-014 annexe A).
	 * So a down payment declares the payment date whatever the VAT mode and whatever regime the seller declared, and
	 * Dolibarr building every down payment line as a goods line is why it has to be said explicitly.
	 *
	 * @return void
	 */
	public function testDownPaymentAlwaysDeclaresTheCollection()
	{
		$this->setVatMode('invoice', 'payment');
		$this->assertSame('72', einvoicingVatPointDateCode(true, false, true));

		$this->setVatMode('payment', 'payment');
		$this->assertSame('72', einvoicingVatPointDateCode(true, false, true));

		$this->setVatMode('invoice', 'invoice');
		$this->assertSame('72', einvoicingVatPointDateCode(true, false, true));
		$this->assertSame('72', einvoicingVatPointDateCode(false, true, true));
	}

	/**
	 * A document whose lines are all pseudo-lines (title, subtotal, page break) leaves both flags
	 * false, and there is then no operation taxed on collection to declare.
	 *
	 * @return void
	 */
	public function testDocumentWithoutAnyTaxedLineDeclaresNothing()
	{
		$this->setVatMode('invoice', 'payment');
		$this->assertSame('', einvoicingVatPointDateCode(false, false));
		$this->assertFalse(einvoicingVatDueOnCollection(false, false));
	}

	/**
	 * The exigibility scheme is Dolibarr's, and no setting of this module can contradict it: the same
	 * TAX_MODE the document reads is what the VAT report of the core declares on, so a module override
	 * would have the invoice tell the buyer one regime while its seller declares under another. A
	 * constant left over from the version that offered the choice is ignored, whatever value it holds.
	 *
	 * @return void
	 */
	public function testNoModuleSettingCanContradictTheVatMode()
	{
		global $conf;

		foreach (array('5', '29', '72', 'auto', '3') as $leftover) {
			$this->setVatMode('invoice', 'payment');
			$conf->global->EINVOICING_VAT_POINT_DATE_CODE = $leftover;

			$this->assertSame('', einvoicingVatPointDateCode(true, false), 'leftover '.$leftover);
			$this->assertSame('72', einvoicingVatPointDateCode(false, true), 'leftover '.$leftover);
			$this->assertFalse(einvoicingVatOnDebits(), 'leftover '.$leftover);
			$this->assertFalse(einvoicingVatDueOnCollection(true, false), 'leftover '.$leftover);
			$this->assertTrue(einvoicingVatDueOnCollection(false, true), 'leftover '.$leftover);
		}
	}

	/**
	 * The accumulator buildinvoicelines.inc.php fills, in the shape it fills it: one entry per line
	 * that has the date, keyed by the line number, and the key itself absent when no line has any.
	 *
	 * @param	array<int,?string>	$starts		date_start of each line, null when it has none
	 * @param	array<int,?string>	$ends		date_end of each line, null when it has none
	 * @return	array<string,array<int,int>>
	 */
	private function billingPeriod($starts, $ends)
	{
		$collected = array();
		foreach (array('start' => $starts, 'end' => $ends) as $side => $dates) {
			foreach ($dates as $numligne => $date) {
				if ($date !== null) {
					$collected[$side][$numligne] = (int) (new DateTime($date))->getTimestamp();
				}
			}
		}

		return $collected;
	}

	/**
	 * The period of the document is the one covering its lines: the earliest start and the latest end.
	 *
	 * @return void
	 */
	public function testThePeriodCoversEveryLine()
	{
		$period = einvoicingInvoicingPeriodFromLines($this->billingPeriod(
			array(1 => '2026-06-01', 2 => '2026-05-15', 3 => '2026-07-01'),
			array(1 => '2026-06-30', 2 => '2026-05-31', 3 => '2026-07-31')
		));

		$this->assertSame('2026-05-15', dol_print_date($period['start'], '%Y-%m-%d'));
		$this->assertSame('2026-07-31', dol_print_date($period['end'], '%Y-%m-%d'));
	}

	/**
	 * A single line with a period gives the document that period, unchanged.
	 *
	 * @return void
	 */
	public function testASingleLinePeriodBecomesTheDocumentPeriod()
	{
		$period = einvoicingInvoicingPeriodFromLines($this->billingPeriod(
			array(1 => '2026-06-01'),
			array(1 => '2026-06-30')
		));

		$this->assertSame('2026-06-01', dol_print_date($period['start'], '%Y-%m-%d'));
		$this->assertSame('2026-06-30', dol_print_date($period['end'], '%Y-%m-%d'));
	}

	/**
	 * One side alone is a period the norm accepts, so the other side stays empty rather than being
	 * invented from the invoice date or from the side that is known.
	 *
	 * @return void
	 */
	public function testOneSideAloneIsKeptAsItIs()
	{
		$startOnly = einvoicingInvoicingPeriodFromLines($this->billingPeriod(array(1 => '2026-06-01'), array()));
		$this->assertSame('2026-06-01', dol_print_date($startOnly['start'], '%Y-%m-%d'));
		$this->assertNull($startOnly['end']);

		$endOnly = einvoicingInvoicingPeriodFromLines($this->billingPeriod(array(), array(1 => '2026-06-30')));
		$this->assertNull($endOnly['start']);
		$this->assertSame('2026-06-30', dol_print_date($endOnly['end'], '%Y-%m-%d'));
	}

	/**
	 * An invoice whose lines carry no period at all declares none, which is what the documents
	 * generated before this existed did.
	 *
	 * @return void
	 */
	public function testNothingIsDerivedFromLinesWithoutDates()
	{
		$this->assertSame(array('start' => null, 'end' => null), einvoicingInvoicingPeriodFromLines(array()));
		$this->assertSame(array('start' => null, 'end' => null), einvoicingInvoicingPeriodFromLines(array('start' => array(), 'end' => array())));
	}

	/**
	 * A period that starts after it ends is refused rather than emitted: BR-29 wants the end date on
	 * or after the start date, and a document refused whole because of a header nobody filled in would
	 * be worse than carrying the periods on the lines only. Reachable with one line billed from March
	 * with no end, next to another billed until January with no start.
	 *
	 * @return void
	 */
	public function testAContradictoryPeriodIsNotDerived()
	{
		$period = einvoicingInvoicingPeriodFromLines($this->billingPeriod(
			array(1 => '2026-03-01'),
			array(2 => '2026-01-31')
		));

		$this->assertSame(array('start' => null, 'end' => null), $period);
	}

	/**
	 * The two dates being equal is a one-day period, not a contradiction.
	 *
	 * @return void
	 */
	public function testAOneDayPeriodIsKept()
	{
		$period = einvoicingInvoicingPeriodFromLines($this->billingPeriod(
			array(1 => '2026-06-15'),
			array(1 => '2026-06-15')
		));

		$this->assertSame('2026-06-15', dol_print_date($period['start'], '%Y-%m-%d'));
		$this->assertSame('2026-06-15', dol_print_date($period['end'], '%Y-%m-%d'));
	}

	/**
	 * Set the partner domain allowlist, the way an administrator does.
	 *
	 * @param	string|null	$domains	Comma separated domains, or null to leave the option unset
	 * @return	void
	 */
	private function setAllowlist($domains)
	{
		global $conf;

		if (!$this->hadallowlist && $this->savedallowlist === null) {
			$this->hadallowlist = isset($conf->global->EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN);
			$this->savedallowlist = $this->hadallowlist ? $conf->global->EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN : null;
		}

		if ($domains === null) {
			unset($conf->global->EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN);
		} else {
			$conf->global->EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN = $domains;
		}
	}

	/**
	 * A declared partner domain, and its subdomains, are the destinations the proxy may use.
	 *
	 * @return void
	 */
	public function testAllowedDomainAndItsSubdomainsPass()
	{
		$this->setAllowlist('partner.tld');

		$this->assertTrue(einvoicingIsAllowedRedirectUrl('https://partner.tld/callback'), 'The declared domain itself must be allowed');
		$this->assertTrue(einvoicingIsAllowedRedirectUrl('https://sub.partner.tld/callback'), 'A subdomain of the declared domain must be allowed');
		$this->assertTrue(einvoicingIsAllowedRedirectUrl('http://partner.tld/callback'), 'Plain http on the declared domain must be allowed');
		$this->assertTrue(einvoicingIsAllowedRedirectUrl('HTTPS://PARTNER.TLD/callback'), 'Host comparison must not depend on the case');
	}

	/**
	 * A host that merely ends with an allowed domain is a different host. Matching on the suffix
	 * alone let an attacker register "notpartner.tld" and receive the tokens meant for "partner.tld".
	 *
	 * @return void
	 */
	public function testHostThatOnlyEndsWithAnAllowedDomainIsRefused()
	{
		$this->setAllowlist('partner.tld');

		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https://notpartner.tld/callback'), 'A suffix match must not be enough, the boundary is a dot');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https://partner.tld.evil.tld/callback'), 'The allowed domain must not be a mere prefix of the host either');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https://evil.tld/callback'), 'An unrelated domain must be refused');
	}

	/**
	 * "https://partner.tld@evil.tld/" reads as the allowed domain but the browser goes to evil.tld:
	 * everything before the "@" is a user name. The decision is taken on the host parse_url() gives,
	 * never on the look of the string.
	 *
	 * @return void
	 */
	public function testAnAllowedDomainPlacedInTheUserInfoIsRefused()
	{
		$this->setAllowlist('partner.tld');

		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https://partner.tld@evil.tld/callback'), 'The allowed domain used as a user name must not make the URL allowed');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https://evil.tld#@partner.tld'), 'An allowed domain placed in the fragment must not make the URL allowed');
		$this->assertTrue(einvoicingIsAllowedRedirectUrl('http://partner.tld:8080/callback'), 'A port on an allowed domain does not change the host');
	}

	/**
	 * Several partner domains may be declared, separated by commas and possibly by spaces.
	 *
	 * @return void
	 */
	public function testEveryDeclaredDomainOfTheListIsHonoured()
	{
		$this->setAllowlist('first.tld, second.tld');

		$this->assertTrue(einvoicingIsAllowedRedirectUrl('https://first.tld/callback'), 'The first domain of the list must be allowed');
		$this->assertTrue(einvoicingIsAllowedRedirectUrl('https://second.tld/callback'), 'A domain declared after a space must be allowed too');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https://third.tld/callback'), 'A domain outside the list must be refused');
	}

	/**
	 * TRANSITION. Nothing ever set EINVOICING_SUPERPDPVIAPARTNER_ONLY_DOMAIN, so an empty list is
	 * still read as "every domain", and every proxy deployment keeps working on the day of the
	 * update. This is the very case the security report is about: it is held open on purpose, the
	 * setup pages warn about it, and this test is what will have to be flipped when the option
	 * becomes mandatory.
	 *
	 * @return void
	 */
	public function testAnEmptyAllowlistStillAcceptsEveryDomainForNow()
	{
		$this->setAllowlist(null);

		$this->assertTrue(einvoicingIsAllowedRedirectUrl('https://evil.tld/callback'), 'The transition step accepts any domain while the option is unset');

		global $dolibarr_main_url_root;
		$ownhost = parse_url((string) $dolibarr_main_url_root, PHP_URL_HOST);
		if (is_string($ownhost) && $ownhost !== '') {
			$this->assertTrue(einvoicingIsAllowedRedirectUrl('https://'.$ownhost.'/custom/einvoicing/admin/setup.php'), 'The instance itself stays a valid destination');
		}
	}

	/**
	 * The transition above only lifts the domain comparison. The shape of the destination is judged
	 * in every case: a scheme relative "//evil.tld" or a "javascript:" payload must never reach a
	 * Location header, allowlist or no allowlist.
	 *
	 * @return void
	 */
	public function testTheShapeOfTheUrlIsCheckedEvenWithAnEmptyAllowlist()
	{
		$this->setAllowlist(null);

		$this->assertFalse(einvoicingIsAllowedRedirectUrl(''), 'An empty destination must be refused whatever the allowlist');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('//evil.tld/callback'), 'A scheme relative URL must be refused whatever the allowlist');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('javascript:alert(1)'), 'A javascript payload must be refused whatever the allowlist');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https:///callback'), 'An URL without a host must be refused whatever the allowlist');
	}

	/**
	 * Whatever the allowlist says, only an absolute http(s) URL may reach a Location header. A
	 * scheme relative "//evil.tld" is resolved by the browser to the attacker host, and a
	 * "javascript:" payload turns the redirect into a script execution.
	 *
	 * @return void
	 */
	public function testOnlyAbsoluteHttpUrlsAreAccepted()
	{
		$this->setAllowlist('partner.tld');

		$this->assertFalse(einvoicingIsAllowedRedirectUrl(''), 'An empty destination must be refused');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('//partner.tld/callback'), 'A scheme relative URL must be refused');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('/custom/einvoicing/admin/setup.php'), 'A relative path must be refused');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('javascript:alert(1)'), 'A javascript payload must be refused');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('ftp://partner.tld/callback'), 'A scheme other than http(s) must be refused');
		$this->assertFalse(einvoicingIsAllowedRedirectUrl('https:///callback'), 'An URL without a host must be refused');
	}

	/**
	 * A credit note is a 381, except the credit note of a deposit invoice, which the French list of
	 * BR-FR-04 names an "avoir d'acompte" (503). Every other type keeps its code.
	 *
	 * @return void
	 */
	public function testACreditNoteOfADepositIsA503()
	{
		global $db;

		require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
		require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';

		$user = new User($db);
		$this->assertGreaterThan(0, $user->fetch(1), 'the instance has a user to act as');

		$thirdparty = new Societe($db);
		$thirdparty->name = 'EINVOICING TEST DOCUMENT TYPE';
		$thirdparty->client = 1;
		$thirdparty->fournisseur = 1;
		$thirdparty->code_client = 'EINVDT' . strtoupper(substr(md5(uniqid('', true)), 0, 6));
		$thirdparty->code_fournisseur = 'EINVDS' . strtoupper(substr(md5(uniqid('', true)), 0, 6));
		$this->assertGreaterThan(0, $thirdparty->create($user), 'the third party is created: ' . $thirdparty->error);

		$sources = array();
		foreach (array(Facture::TYPE_STANDARD, Facture::TYPE_DEPOSIT) as $type) {
			$invoice = new Facture($db);
			$invoice->socid = $thirdparty->id;
			$invoice->type = $type;
			$invoice->date = dol_now();
			$this->assertGreaterThan(0, $invoice->create($user), 'the invoice of type ' . $type . ' is created: ' . $invoice->error);
			$sources[$type] = $invoice;
		}
		$this->assertSame('380', einvoicingDocumentTypeCode($sources[Facture::TYPE_STANDARD], $db));
		$this->assertSame('386', einvoicingDocumentTypeCode($sources[Facture::TYPE_DEPOSIT], $db));

		$creditNote = new Facture($db);
		$creditNote->type = Facture::TYPE_CREDIT_NOTE;
		$this->assertSame('381', einvoicingDocumentTypeCode($creditNote, $db), 'no source');
		$creditNote->fk_facture_source = $sources[Facture::TYPE_STANDARD]->id;
		$this->assertSame('381', einvoicingDocumentTypeCode($creditNote, $db), 'source is a commercial invoice');
		$creditNote->fk_facture_source = $sources[Facture::TYPE_DEPOSIT]->id;
		$this->assertSame('503', einvoicingDocumentTypeCode($creditNote, $db), 'source is a deposit invoice');

		// The source of a supplier credit note is read among the supplier invoices, where its id belongs
		$supplierDeposit = new FactureFournisseur($db);
		$supplierDeposit->socid = $thirdparty->id;
		$supplierDeposit->type = FactureFournisseur::TYPE_DEPOSIT;
		$supplierDeposit->ref_supplier = 'EINVDT-' . $thirdparty->id;
		$supplierDeposit->date = dol_now();
		$this->assertGreaterThan(0, $supplierDeposit->create($user), 'the supplier deposit is created: ' . $supplierDeposit->error);
		$supplierCreditNote = new FactureFournisseur($db);
		$supplierCreditNote->type = FactureFournisseur::TYPE_CREDIT_NOTE;
		$supplierCreditNote->fk_facture_source = $supplierDeposit->id;
		$this->assertSame('503', einvoicingDocumentTypeCode($supplierCreditNote, $db), 'supplier credit note of a supplier deposit');

		$replacement = new Facture($db);
		$replacement->type = Facture::TYPE_REPLACEMENT;
		$this->assertSame('384', einvoicingDocumentTypeCode($replacement, $db));
	}

	/**
	 * Pairs of amounts and whether they are the same amount for a document.
	 *
	 * @return	array<string,array{0:float,1:float,2:bool}>
	 */
	public static function amountPairs(): array
	{
		return array(
			'same cents'                        => array(2149.85, 2149.85, true),
			'one cent'                          => array(0.02, 0.01, false),
			'one cent on a credit note'         => array(-1791.55, -1791.54, false),
			'opposite signs'                    => array(12.5, -12.5, false),
			'float noise of a sum'              => array(0.1 + 0.2, 0.3, true),
			'float noise of a subtraction'      => array(0.03 - 0.02, 0.01, true),
			'large amount, float noise'         => array(9999999.99 + 0.01, 10000000.0, true),
			'below the cent, same cent'         => array(358.312, 358.31, true),
			'below the cent, other cent'        => array(358.304, 358.31, false),
			'half a cent rounds away from zero' => array(10.005, 10.01, true),
			'half a cent is not zero'           => array(0.005, 0.0, false),
			'below half a cent is zero'         => array(0.0049, 0.0, true),
			'half a cent under float noise'     => array(937.8249999999971, 937.83, true),
			'3 decimals, large amount'          => array(18415.785, 18415.79, true),
		);
	}

	/**
	 * Two amounts are the same when they round to the same cent, float noise included.
	 *
	 * @dataProvider amountPairs
	 *
	 * @param	float	$amount1	First amount
	 * @param	float	$amount2	Second amount
	 * @param	bool	$expected	Whether they are the same amount
	 * @return	void
	 */
	public function testAmountsAreComparedToTheCent($amount1, $amount2, $expected)
	{
		$this->assertSame($expected, einvoicingAmountsEqual($amount1, $amount2));
		$this->assertSame($expected, einvoicingAmountsEqual($amount2, $amount1), 'the comparison is symmetric');
	}

	/**
	 * Amounts and whether they write a positive cent.
	 *
	 * @return	array<string,array{0:float,1:bool}>
	 */
	public static function signedAmounts(): array
	{
		return array(
			'zero'                          => array(0.0, false),
			'below half a cent'             => array(0.0049, false),
			'half a cent'                   => array(0.005, true),
			'half a cent under float noise' => array(0.004999999999999, true),
			'an amount'                     => array(2149.85, true),
			'minus one cent'                => array(-0.01, false),
		);
	}

	/**
	 * An amount is positive when it writes at least one positive cent.
	 *
	 * @dataProvider signedAmounts
	 *
	 * @param	float	$amount		Amount
	 * @param	bool	$expected	Whether it is positive
	 * @return	void
	 */
	public function testAnAmountIsPositiveFromItsFirstCent($amount, $expected)
	{
		$this->assertSame($expected, einvoicingAmountIsPositive($amount));
	}

	/**
	 * The precision of the instance does not move the comparison: EN 16931 amounts have 2 decimals.
	 *
	 * @return	void
	 */
	public function testAmountsAreComparedToTheCentWhateverTheInstancePrecision()
	{
		global $conf;

		$saved = $conf->global->MAIN_MAX_DECIMALS_TOT ?? null;
		try {
			foreach (array('0', '3', '8') as $decimals) {
				$conf->global->MAIN_MAX_DECIMALS_TOT = $decimals;
				$this->assertTrue(einvoicingAmountsEqual(358.312, 358.31), 'MAIN_MAX_DECIMALS_TOT=' . $decimals);
				$this->assertFalse(einvoicingAmountsEqual(358.32, 358.31), 'MAIN_MAX_DECIMALS_TOT=' . $decimals);
				$this->assertFalse(einvoicingAmountIsPositive(0.0049), 'MAIN_MAX_DECIMALS_TOT=' . $decimals);
			}
		} finally {
			if ($saved === null) {
				unset($conf->global->MAIN_MAX_DECIMALS_TOT);
			} else {
				$conf->global->MAIN_MAX_DECIMALS_TOT = $saved;
			}
		}
	}

	/**
	 * The core puts the URL root in front of a dropdown entry, so the entry must not carry it already.
	 *
	 * @return void
	 */
	public function testADropdownEntryGetsTheUrlRootOnceFromTheCore()
	{
		$page = dol_buildpath('/einvoicing/document_card.php', 1);

		$this->assertSame($page, DOL_URL_ROOT . einvoicingDropdownEntryUrl($page), 'The core must land on the page of this instance');
		$this->assertSame('/custom/einvoicing/document_card.php', einvoicingDropdownEntryUrl('/dolibarr/custom/einvoicing/document_card.php', '/dolibarr'), 'An instance in a sub-path must not get it twice');
		$this->assertSame('/custom/einvoicing/document_card.php', einvoicingDropdownEntryUrl('/custom/einvoicing/document_card.php', ''), 'An instance at the root of its domain has nothing to remove');
	}

	/**
	 * Leave in llx_cronjob a single synchronization job of the module, with the given columns.
	 * The class runs in a transaction that is rolled back, so the rows of the instance come back.
	 *
	 * @param	array<string,string>	$columns	Column => SQL value
	 * @return	void
	 */
	private function syncJob($columns)
	{
		global $conf, $db;

		$db->query("UPDATE ".MAIN_DB_PREFIX."cronjob SET status = 2 WHERE module_name = 'einvoicing' AND methodename = 'cronSyncFlows'");
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."cronjob WHERE label = 'PHPUNIT1142'");
		$columns = array_merge(array(
			'label' => "'PHPUNIT1142'", 'jobtype' => "'method'", 'module_name' => "'einvoicing'", 'methodename' => "'cronSyncFlows'",
			'objectname' => "'Document'", 'frequency' => '15', 'unitfrequency' => "'60'", 'status' => '1', 'processing' => '0',
			'entity' => (string) ((int) $conf->entity),
		), $columns);
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."cronjob (".implode(', ', array_keys($columns)).") VALUES (".implode(', ', $columns).")";
		$this->assertTrue((bool) $db->query($sql), (string) $db->lasterror());
	}

	/**
	 * A failed run is told apart from a job that no longer runs at all, the case the e-mail of the
	 * scheduler can never report (issue #1142).
	 *
	 * @return void
	 */
	public function testTheSyncJobStateComesFromTheRowOfTheScheduler()
	{
		global $db;

		$soon = "'".$db->idate(dol_now() + 600)."'";
		$past = "'".$db->idate(dol_now() - 7200)."'";
		$ran = "'".$db->idate(dol_now() - 300)."'";
		$this->cronModule(true);

		$this->syncJob(array('datelastrun' => $ran, 'datenextrun' => $soon, 'lastresult' => "'0'"));
		$this->assertSame('ok', einvoicingSyncJobState(einvoicingSyncJobHealth($db)));

		$this->syncJob(array('datelastrun' => $ran, 'datenextrun' => $soon, 'lastresult' => "'1'", 'lastoutput' => "'Flow 2 / 5<br>skipped: 1\nERROR_SYNCFLOW - Failed'"));
		$health = einvoicingSyncJobHealth($db);
		$this->assertSame('failed', einvoicingSyncJobState($health));
		$this->assertFalse($health['late']);

		$this->syncJob(array('datelastrun' => $past, 'datenextrun' => $past, 'lastresult' => "'0'"));
		$this->assertSame('late', einvoicingSyncJobState(einvoicingSyncJobHealth($db)), 'A system cron no longer launched leaves the due date behind');

		$this->syncJob(array('datelastrun' => $past, 'datenextrun' => $past, 'lastresult' => "''", 'processing' => '1'));
		$this->assertSame('stuck', einvoicingSyncJobState(einvoicingSyncJobHealth($db)), 'A run that died leaves the job processing, the scheduler skips it forever');

		$this->syncJob(array('datelastrun' => $ran, 'datenextrun' => $soon, 'lastresult' => "''", 'processing' => '1'));
		$this->assertSame('running', einvoicingSyncJobState(einvoicingSyncJobHealth($db)));

		$this->syncJob(array('datenextrun' => $soon));
		$this->assertSame('neverrun', einvoicingSyncJobState(einvoicingSyncJobHealth($db)));

		$this->syncJob(array('datelastrun' => $past, 'datenextrun' => $past, 'lastresult' => "'1'", 'status' => '0'));
		$this->assertSame('disabled', einvoicingSyncJobState(einvoicingSyncJobHealth($db)), 'A disabled job is neither failed nor late');

		$this->syncJob(array('datelastrun' => $past, 'datenextrun' => $past, 'lastresult' => "'1'"));
		$this->cronModule(false);
		$this->assertSame('disabled', einvoicingSyncJobState(einvoicingSyncJobHealth($db)), 'Without the module Scheduled jobs nothing runs the job: neither failed nor late');
		$this->cronModule(true);

		$this->syncJob(array('status' => '2'));
		$this->assertNull(einvoicingSyncJobHealth($db), 'An archived job is not the job of the module');
		$this->assertSame('notfound', einvoicingSyncJobState(null));
	}

	/**
	 * The scheduler stores the output of the job and then the error: the error is what is shown.
	 *
	 * @return void
	 */
	public function testTheSyncJobLinesShowTheErrorNotTheOutput()
	{
		global $db;

		$this->cronModule(true);
		$this->syncJob(array('datelastrun' => "'".$db->idate(dol_now() - 300)."'", 'datenextrun' => "'".$db->idate(dol_now() + 600)."'", 'lastresult' => "'1'", 'lastoutput' => "'Flow <b>2</b> / 5<br>skipped: 1\nERROR_SYNCFLOW - Failed to synchronize flow i_1'"));
		$lines = einvoicingSyncJobHealthLines($db, einvoicingSyncJobHealth($db));

		$this->assertCount(3, $lines, 'State, error and last document');
		$this->assertStringContainsString('ERROR_SYNCFLOW - Failed to synchronize flow i_1</span>', $lines[1][1]);
		$this->assertStringNotContainsString('skipped', strip_tags($lines[1][1]));
	}

	/**
	 * A value the sender of an e-invoice controls is fully escaped: no tag of the received document survives.
	 *
	 * @return void
	 */
	public function testSafeMessageHtmlEscapesReceivedMarkup()
	{
		$this->assertSame(
			'ACME &lt;img src=x onerror=alert(document.domain)&gt;',
			einvoicingSafeMessageHtml('ACME <img src=x onerror=alert(document.domain)>'),
			'an img tag must not reach the page as markup'
		);
		$this->assertSame(
			'&lt;span tabindex=0 autofocus onfocus=alert(1)&gt;x&lt;/span&gt;',
			einvoicingSafeMessageHtml('<span tabindex=0 autofocus onfocus=alert(1)>x</span>'),
			'a span tag with its attributes must not reach the page as markup'
		);
	}

	/**
	 * The layout tags the module builds itself are kept, plain and without attributes.
	 *
	 * @return void
	 */
	public function testSafeMessageHtmlKeepsLayoutTags()
	{
		$this->assertSame(
			'<b>bold</b><br>line2',
			einvoicingSafeMessageHtml('<b>bold</b><br>line2'),
			'the plain bold and line break tags must be kept'
		);
		$this->assertSame(
			'<br>line<br>two',
			einvoicingSafeMessageHtml('<br style="display:block" onmouseover=x()>line<br>two'),
			'a line break carrying attributes is normalized to the plain tag, attributes dropped'
		);
	}

	/**
	 * A message already escaped at its source is not encoded a second time.
	 *
	 * @return void
	 */
	public function testSafeMessageHtmlDoesNotEncodeTwice()
	{
		$once = einvoicingSafeMessageHtml('ACME <img src=x onerror=alert(1)>');

		$this->assertSame($once, einvoicingSafeMessageHtml($once), 'the helper must be idempotent');
		$this->assertSame(
			'already &lt;img&gt; escaped &amp; ok',
			einvoicingSafeMessageHtml('already &lt;img&gt; escaped &amp; ok'),
			'entities must not be double encoded'
		);
		$this->assertSame(
			'legit: A &lt; B &amp; C &gt; D',
			einvoicingSafeMessageHtml('legit: A < B & C > D'),
			'a legitimate text value must stay readable'
		);
	}

	/**
	 * A text prepared for a title attribute cannot break out of it, and stays renderable as HTML.
	 *
	 * @return void
	 */
	public function testHtmlForAttributeEscapesQuotes()
	{
		$attr = einvoicingHtmlForAttribute('<b>code</b><br>' . einvoicingSafeMessageHtml('q"x\'y <img>'));

		$this->assertStringNotContainsString('"', $attr, 'a double quote must not break out of the attribute');
		$this->assertStringNotContainsString("'", $attr, 'a single quote must not break out of the attribute');
		$this->assertStringNotContainsString('<img', $attr, 'the received markup must stay escaped');
	}

	/**
	 * Only http(s) and instance-relative URLs are accepted, the other schemes are refused.
	 *
	 * @return void
	 */
	public function testSafeLinkUrlRefusesDangerousSchemes()
	{
		$this->assertSame('#', einvoicingSafeLinkUrl('javascript:alert(1)'), 'javascript: must be refused');
		$this->assertSame('#', einvoicingSafeLinkUrl('JaVaScRiPt:alert(1)'), 'the scheme check must not be case sensitive');
		$this->assertSame('#', einvoicingSafeLinkUrl('jav&#x09;ascript:alert(1)'), 'a scheme hidden behind entities and control characters must be refused');
		$this->assertSame('#', einvoicingSafeLinkUrl('data:text/html;base64,x'), 'data: must be refused');
		$this->assertSame('#', einvoicingSafeLinkUrl('//evil.com/x'), 'a protocol-relative URL must be refused');
		$this->assertSame('#', einvoicingSafeLinkUrl(''), 'an empty URL must be refused');
	}

	/**
	 * The URLs the module builds itself are accepted.
	 *
	 * @return void
	 */
	public function testSafeLinkUrlKeepsModuleUrls()
	{
		$this->assertSame('/societe/card.php?socid=1', einvoicingSafeLinkUrl('/societe/card.php?socid=1'), 'a site-relative URL must be kept');
		$this->assertSame('http://example.com/x', einvoicingSafeLinkUrl('http://example.com/x'), 'an absolute http URL must be kept');
		$this->assertSame('https://example.com/x', einvoicingSafeLinkUrl('https://example.com/x'), 'an absolute https URL must be kept');
		$this->assertSame('societe/card.php', einvoicingSafeLinkUrl('societe/card.php'), 'a page-relative URL must be kept');
	}
}
