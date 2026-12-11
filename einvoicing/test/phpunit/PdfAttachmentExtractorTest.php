<?php
/* Copyright (C) 2026		Pierre Grasswill			<da.grumpf@gmail.com>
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
 *      \file       test/phpunit/PdfAttachmentExtractorTest.php
 *      \ingroup    test
 *      \brief      PHPUnit test for PdfAttachmentExtractor, which reads the invoice attached to a
 *                  received Factur-X PDF with the PDF parser of the core. The point of the class is
 *                  that the reception path no longer loads composer at all, so that is asserted here
 *                  too: this file must never make a horstoeko class exist.
 *      \remarks    To run this script as CLI: phpunit filename.php
 */

global $conf, $user, $langs, $db;

$dolibarrHtdocs = getenv('DOLIBARR_HTDOCS');
if (!$dolibarrHtdocs) {
	$dolibarrHtdocs = dirname(__FILE__) . '/../../htdocs';
}
if (!file_exists($dolibarrHtdocs . '/master.inc.php')) {
	throw new \RuntimeException('Could not locate master.inc.php under "' . $dolibarrHtdocs . '/". Set the environment variable (export DOLIBARR_HTDOCS=...) to the htdocs directory of the Dolibarr instance to test against.');
}

require_once $dolibarrHtdocs . '/master.inc.php';
dol_include_once('einvoicing/class/utils/PdfAttachmentExtractor.class.php');
require_once __DIR__ . '/CommonClassTestCompat.inc.php';

/**
 * Class for PHPUnit tests
 *
 * @backupGlobals disabled
 * @backupStaticAttributes enabled
 * @remarks	backupGlobals must be disabled to have db,conf,user and lang not erased.
 */
class PdfAttachmentExtractorTest extends CommonClassTest
{
	/**
	 * A Factur-X container shipped by this repository, which a received document looks like.
	 *
	 * @return	string				Full path of the sample
	 */
	private function facturxSample()
	{
		return dirname(__FILE__) . '/../samples/INVTEST-dol_ok.facturx.pdf';
	}

	/**
	 * A PDF that carries no attachment at all: the carrier the mergers build on.
	 *
	 * @return	string				Full path of the sample
	 */
	private function plainPdfSample()
	{
		return dirname(__FILE__) . '/../../doc/00_ZugferdDocumentPdfBuilder_PrintLayout.pdf';
	}

	/**
	 * The invoice attached to a Factur-X container is read back, and it is the CII the module parses.
	 *
	 * @return	void
	 */
	public function testTheAttachedInvoiceIsRead()
	{
		$sample = $this->facturxSample();
		$this->assertFileExists($sample, 'The Factur-X sample of the repository is missing');

		$xml = PdfAttachmentExtractor::getInvoiceXmlFromFile($sample);

		$this->assertNotEmpty($xml, 'Nothing was extracted from the Factur-X sample');
		$dom = new DOMDocument();
		$this->assertTrue($dom->loadXML($xml), 'What was extracted is not parsable XML');
		$this->assertSame('CrossIndustryInvoice', $dom->documentElement->localName, 'What was extracted is not a CII invoice');
	}

	/**
	 * Reading the container from its content and from its path give the very same bytes.
	 *
	 * @return	void
	 */
	public function testReadingFromContentAndFromFileAgree()
	{
		$sample = $this->facturxSample();

		$fromFile = PdfAttachmentExtractor::getInvoiceXmlFromFile($sample);
		$fromContent = PdfAttachmentExtractor::getInvoiceXmlFromContent((string) file_get_contents($sample));

		$this->assertSame($fromFile, $fromContent, 'The same container read two ways gave two different invoices');
	}

	/**
	 * A comment line between the trailer and startxref, as iText writes, does not hide the invoice.
	 *
	 * @return	void
	 */
	public function testACommentBeforeStartxrefDoesNotHideTheInvoice()
	{
		$content = (string) file_get_contents($this->facturxSample());
		$commented = preg_replace('/>>(\s*startxref\s+\d+\s+%%EOF\s*)$/', ">>\n%iText-7.1.15 for .NET$1", $content, 1, $count);
		$this->assertSame(1, $count, 'The sample has no trailer followed by startxref to put a comment in');

		$this->assertSame(PdfAttachmentExtractor::getInvoiceXmlFromContent($content), PdfAttachmentExtractor::getInvoiceXmlFromContent($commented));
	}

	/**
	 * The name under which the invoice is attached is decoded, whatever form the container used.
	 *
	 * @return	void
	 */
	public function testTheAttachmentIsNamedAsFacturxRequires()
	{
		$parser = new PdfAttachmentExtractor((string) file_get_contents($this->facturxSample()), 'test');
		$attachments = $parser->getEmbeddedFiles();
		$parser->cleanUp();

		$this->assertArrayHasKey('factur-x.xml', $attachments, 'The attachment was not found under the name Factur-X gives it, but as: ' . implode(', ', array_keys($attachments)));
	}

	/**
	 * A Factur-X whose XML stream is zlib-framed deflate with no Adler-32 checksum at its end, as
	 * PDFsharp-extended writes it, is read: gzuncompress() refuses such a stream, so the extractor
	 * must fall back to another way of inflating it.
	 *
	 * @return	void
	 */
	public function testAFlateStreamWithoutChecksumIsRead()
	{
		$sample = dirname(__FILE__) . '/../samples/INVTEST-no_adler32.facturx.pdf';
		$this->assertFileExists($sample, 'The Factur-X sample without checksum is missing');

		$xml = PdfAttachmentExtractor::getInvoiceXmlFromFile($sample);

		$this->assertNotEmpty($xml, 'Nothing was extracted from the Factur-X sample without checksum');
		$dom = new DOMDocument();
		$this->assertTrue($dom->loadXML($xml), 'What was extracted is not parsable XML');
		$this->assertSame('CrossIndustryInvoice', $dom->documentElement->localName, 'What was extracted is not a CII invoice');
		$this->assertSame((string) file_get_contents(dirname(__FILE__) . '/../samples/SPECIMEN-doli_ok.cii.xml'), $xml, 'The invoice read back is not the one that was embedded');
	}

	/**
	 * A Factur-X whose cross-reference is a stream listing compressed objects before the uncompressed
	 * ones is read. tcpdi does not count the compressed entries, so every object after them is filed
	 * under a wrong number, and the object stream, whose /Length is an object written after it, was
	 * then read with no length at all and the parser looped until it ran out of memory.
	 *
	 * @return	void
	 */
	public function testACrossReferenceStreamWithCompressedObjectsIsRead()
	{
		$sample = dirname(__FILE__) . '/../samples/INVTEST-xref_stream.facturx.pdf';
		$this->assertFileExists($sample, 'The Factur-X sample with a cross-reference stream is missing');

		$xml = PdfAttachmentExtractor::getInvoiceXmlFromFile($sample);

		$this->assertNotEmpty($xml, 'Nothing was extracted from the Factur-X sample with a cross-reference stream');
		$dom = new DOMDocument();
		$this->assertTrue($dom->loadXML($xml), 'What was extracted is not parsable XML');
		$this->assertSame('CrossIndustryInvoice', $dom->documentElement->localName, 'What was extracted is not a CII invoice');
		$this->assertSame((string) file_get_contents(dirname(__FILE__) . '/../samples/SPECIMEN-doli_ok.cii.xml'), $xml, 'The invoice read back is not the one that was embedded');
	}

	/**
	 * A PDF carrying no invoice is refused, rather than answered with something empty that the rest
	 * of the reception would take for a document.
	 *
	 * @return	void
	 */
	public function testAPdfWithoutAnyAttachmentIsRefused()
	{
		$sample = $this->plainPdfSample();
		$this->assertFileExists($sample, 'The plain PDF sample of the repository is missing');

		$caught = null;
		try {
			PdfAttachmentExtractor::getInvoiceXmlFromFile($sample);
		} catch (Exception $e) {
			$caught = $e;
		}

		$this->assertNotNull($caught, 'A PDF with no attachment was read as if it carried an invoice');
	}

	/**
	 * A file that is not a PDF is refused too, and by an exception the reception already catches.
	 *
	 * @return	void
	 */
	public function testSomethingThatIsNotAPdfIsRefused()
	{
		$caught = null;
		try {
			PdfAttachmentExtractor::getInvoiceXmlFromContent('<?xml version="1.0"?><a/>');
		} catch (Exception $e) {
			$caught = $e;
		}

		$this->assertNotNull($caught, 'A file that is not a PDF was read as if it carried an invoice');
	}

	/**
	 * A parser that reads one object out of a string, without a PDF around it.
	 *
	 * @return	PdfAttachmentExtractor
	 */
	private function objectReader()
	{
		return new class ('') extends PdfAttachmentExtractor {
			/**
			 * @param	string		$data			Unused
			 */
			public function __construct($data)
			{
			}

			/**
			 * @param	string		$data			Serialized object
			 * @return	array						Object, then the offset that follows it
			 */
			public function read($data)
			{
				return $this->getRawObject(0, $data);
			}
		};
	}

	/**
	 * A dictionary ending on a hexadecimal string, as iText writes a file specification, is read.
	 *
	 * @return	void
	 */
	public function testADictionaryEndingOnAHexStringIsRead()
	{
		$data = '<</Desc<>/Type/Filespec/UF<6661637475722d782e786d6c>>>';

		list($object, $offset) = $this->objectReader()->read($data);

		$this->assertSame(PDF_TYPE_DICTIONARY, $object[0]);
		$this->assertSame(array(PDF_TYPE_HEX, ''), $object[1]['/Desc']);
		$this->assertSame(array(PDF_TYPE_HEX, '6661637475722d782e786d6c'), $object[1]['/UF']);
		$this->assertSame(strlen($data), $offset);
	}

	/**
	 * A dictionary that is never closed is refused instead of being read forever.
	 *
	 * @return	void
	 */
	public function testAnUnclosedDictionaryIsRefused()
	{
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('dictionary not closed');

		$this->objectReader()->read('<</Type/Filespec/UF<6661>');
	}

	/**
	 * What all of the above is for: reading a received Factur-X pulls no composer library, so it
	 * cannot be stopped by the PHP those libraries ask for.
	 *
	 * @return	void
	 * @depends testTheAttachedInvoiceIsRead
	 */
	public function testReadingAContainerLoadsNoComposerLibrary()
	{
		$this->assertFalse(
			class_exists('horstoeko\zugferd\ZugferdDocumentPdfReaderExt', false),
			'Reading a Factur-X container brought a composer class in, which is what puts a floor under the PHP version of the reception'
		);
	}
}
