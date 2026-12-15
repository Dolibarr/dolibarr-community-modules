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
 *      \file       test/phpunit/ReceivedXmlLoaderTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for the loader of the XML documents the module reads from outside
 *                  the instance. A received document that carries a DOCTYPE is refused: internal
 *                  entities are expanded and a quadratic amplification can exhaust the memory or the
 *                  time of the synchronization (CWE-776).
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
dol_include_once('einvoicing/class/utils/ReceivedXmlLoader.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class ReceivedXmlLoaderTest extends CommonClassTest
{
	/**
	 * A well-formed document without a DOCTYPE is loaded.
	 *
	 * @return void
	 */
	public function testLoadsWithoutDoctype()
	{
		$doc = '<rsm:CrossIndustryInvoice xmlns:rsm="urn:x"><ram:name>ok</ram:name></rsm:CrossIndustryInvoice>';

		$this->assertNotNull(ReceivedXmlLoader::loadString($doc, __METHOD__)->documentElement, 'a plain document must load');
		$this->assertNotNull(ReceivedXmlLoader::loadString("\xEF\xBB\xBF" . $doc, __METHOD__)->documentElement, 'a document with a byte-order mark must load');
		$this->assertNotNull(ReceivedXmlLoader::loadString('<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $doc, __METHOD__)->documentElement, 'a document with a processing instruction must load');
	}

	/**
	 * A document whose prolog declares a DOCTYPE is refused, whatever it carries.
	 *
	 * @return void
	 */
	public function testRefusesDoctype()
	{
		$cases = array(
			'internal entity' => '<!DOCTYPE r [<!ENTITY e "expanded">]><r>&e;</r>',
			'external entity' => '<!DOCTYPE r [<!ENTITY e SYSTEM "file:///etc/hostname">]><r>&e;</r>',
			'remote DTD' => '<!DOCTYPE r SYSTEM "http://evil.example/d.dtd"><r>x</r>',
			'doctype behind a comment' => '<!-- intro --><!DOCTYPE r><r>x</r>',
			'doctype behind a processing instruction' => '<?xml version="1.0"?><!DOCTYPE r><r>x</r>',
			'doctype after the byte-order mark' => "\xEF\xBB\xBF<!DOCTYPE r><r>x</r>",
			'utf-16 document' => mb_convert_encoding('<!DOCTYPE r><r>x</r>', 'UTF-16LE', 'UTF-8'),
			'nested entities' => '<!DOCTYPE r [<!ENTITY a "xxxxxxxxxx"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]><r>&b;</r>',
		);

		foreach ($cases as $label => $xml) {
			$this->assertNull(ReceivedXmlLoader::loadString($xml, __METHOD__)->documentElement, $label . ' must be refused');
		}
	}

	/**
	 * The entity of a refused document is never expanded.
	 *
	 * @return void
	 */
	public function testRefusedEntityIsNotExpanded()
	{
		$doc = ReceivedXmlLoader::loadString('<!DOCTYPE r [<!ENTITY big="' . str_repeat('y', 1000) . '">]><r>&big;</r>', __METHOD__);

		$this->assertNull($doc->documentElement, 'a document carrying an entity must be refused before any expansion');
	}

	/**
	 * The DOCTYPE written as plain text does not refuse the document.
	 *
	 * @return void
	 */
	public function testDoctypeAsTextDoesNotRefuse()
	{
		$cases = array(
			'in a comment after the root' => '<r>x <!-- <!DOCTYPE r> --></r>',
			'in a CDATA section' => '<r><![CDATA[<!DOCTYPE r>]]></r>',
			'in an attribute value' => '<r title="&lt;!DOCTYPE">x</r>',
		);

		foreach ($cases as $label => $xml) {
			$this->assertNotNull(ReceivedXmlLoader::loadString($xml, __METHOD__)->documentElement, 'the DOCTYPE string ' . $label . ' must not refuse the document');
		}
	}

	/**
	 * A malformed or empty string behaves like a refused document: an empty document is returned.
	 *
	 * @return void
	 */
	public function testMalformedAndEmpty()
	{
		$this->assertNull(ReceivedXmlLoader::loadString('<r>unclosed', __METHOD__)->documentElement, 'a malformed document must not load');
		$this->assertNull(ReceivedXmlLoader::loadString('', __METHOD__)->documentElement, 'an empty string must not load');
	}
}
