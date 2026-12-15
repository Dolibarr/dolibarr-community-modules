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
 * \file    einvoicing/class/utils/ReceivedXmlLoader.class.php
 * \ingroup einvoicing
 * \brief   Loader for the XML documents the module reads from outside the instance
 */

/**
 * A received document can carry a DOCTYPE: internal entities are expanded and a quadratic
 * amplification can exhaust the memory or the time of the synchronization (CWE-776), and a
 * failed flow is retried at each run. The loader refuses such a document, once before parsing
 * (when the declaration is in the prolog, so nothing is expanded) and once after parsing
 * (DOMDocument::$doctype, which catches what the first look cannot see, for instance a UTF-16
 * document), and always loads with LIBXML_NONET so an external entity can never make a network
 * call. A refused document behaves like a malformed one: the caller gets an empty document.
 *
 * This class must stay free of any composer import: CIIProtocol includes it, and the CII protocol
 * works on an instance where the php prerequisites of the module were never installed.
 */
class ReceivedXmlLoader
{
	/**
	 * Load a received XML string into a DOMDocument.
	 *
	 * @param  string      $xml     The XML string as received, may be malformed or empty
	 * @param  string      $context Method or place the load is done from, for the log lines
	 * @return \DOMDocument The loaded document, or an empty document when the string is malformed or carries a DOCTYPE
	 */
	public static function loadString($xml, $context = '')
	{
		$xml = (string) $xml;
		$context = ($context !== '' ? $context . ' ' : '');

		$doc = new \DOMDocument();
		if ($xml === '' || self::prologDeclaresDoctype($xml)) {
			// Nothing is parsed at all: the declaration is refused before any entity is expanded
			if ($xml !== '') {
				dol_syslog($context . 'received XML carries a DOCTYPE, refused', LOG_WARNING, 0, '_einvoicing');
			}
			return $doc;
		}

		$previous = libxml_use_internal_errors(true);
		$loaded = $doc->loadXML($xml, LIBXML_NONET);
		$error = $loaded ? null : libxml_get_last_error();
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		if (!$loaded) {
			dol_syslog($context . 'received XML is not well formed: ' . ($error ? trim($error->message) . ' (line ' . $error->line . ')' : 'unknown error'), LOG_ERR, 0, '_einvoicing');
			return new \DOMDocument();
		}

		if ($doc->doctype !== null) {
			// The first look cannot see this case (UTF-16, entities in the prolog): the document
			// was parsed, so log and hand an empty one back, because some callers carry on with it.
			dol_syslog($context . 'received XML carries a DOCTYPE, refused', LOG_WARNING, 0, '_einvoicing');
			return new \DOMDocument();
		}

		return $doc;
	}

	/**
	 * Whether the prolog of the received string carries a DOCTYPE declaration.
	 *
	 * The leading run of prolog constructs (byte-order mark, whitespace, processing instructions,
	 * comments, and a possible DOCTYPE) is matched first, so a declaration written inside a comment
	 * or past the root element does not refuse the document. A prolog the first look cannot see,
	 * UTF-16 for instance, is caught by DOMDocument::$doctype after parsing.
	 *
	 * @param  string $xml The XML string as received
	 * @return bool   True when the prolog declares a DOCTYPE
	 */
	private static function prologDeclaresDoctype($xml)
	{
		$reg = array();
		// The run stops by itself at the first construct that is not one of those, the root element
		// or garbage: no offset arithmetic on a string whose encoding is not known yet.
		preg_match('/\A(?:\xEF\xBB\xBF|\s|<\?.*?\?>|<!--.*?-->|<!DOCTYPE.*?>)*+/s', $xml, $reg);
		$prolog = $reg[0] ?? '';

		// A comment can mention a DOCTYPE without declaring one: drop the comments before looking
		$prolog = preg_replace('/<!--.*?-->/s', '', $prolog);

		return (bool) preg_match('/<!DOCTYPE/i', $prolog);
	}
}
