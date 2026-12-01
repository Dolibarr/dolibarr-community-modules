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
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 * or see https://www.gnu.org/.
 */

/**
 *      \file       test/phpunit/ReceivedValuesEscapingTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the escaping of the values read from a received e-invoice.
 *                  The helpers neutralize the markup a sender can put in a vendor name, a reference
 *                  or a stored message, while keeping the layout tags the module builds itself.
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

// This script must only be run from the command line.
if (PHP_SAPI !== 'cli') {
	echo "Error: this script must be run from the command line (CLI), not through a web server.\n";
	exit(1);
}

global $conf, $user, $langs, $db;

// Same bootstrap as the other test files of this module, see CIIProfileShapeTest.php.
$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
dol_include_once('einvoicing/lib/einvoicing.lib.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class ReceivedValuesEscapingTest extends CommonClassTest
{
	/**
	 * A value the sender controls is fully escaped: no tag of the received document survives.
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
		$this->assertSame(
			'INV&lt;a href=&quot;alert(1)&quot;&gt;X&lt;/a&gt;',
			einvoicingSafeMessageHtml('INV<a href="javascript:alert(1)">X</a>'),
			'a link built from a received invoice number must not reach the page as markup'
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
