<?php
/* Copyright (C) 2025		SuperAdmin					<daoud.mouhamed@gmail.com>
 * Copyright (C) 2025       Frédéric France         <frederic.france@free.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    lib/einvoicing_document.lib.php
 * \ingroup einvoicing
 * \brief   Library files with common functions for Document
 */

/**
 * Prepare array of tabs for Document
 *
 * @param	Document	$object					Document
 * @return 	array<array{string,string,string}>	Array of tabs
 */
function documentPrepareHead($object)
{
	global $db, $langs, $conf;

	$langs->load("einvoicing@einvoicing");

	$showtabofpagecontact = getDolGlobalInt('MAIN_EINVOICING_SHOW_PAGE_OF_CONTACT');
	$showtabofpagenote = getDolGlobalInt('MAIN_EINVOICING_SHOW_PAGE_OF_NOTE');
	$showtabofpagedocument = getDolGlobalInt('MAIN_EINVOICING_SHOW_PAGE_OF_DOCUMENT');
	$showtabofpageagenda = getDolGlobalInt('MAIN_EINVOICING_SHOW_PAGE_OF_AGENDA');

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/einvoicing/document_card.php", 1) . '?id=' . $object->id;
	$head[$h][1] = $langs->trans("Document");
	$head[$h][2] = 'card';
	$h++;

	// A received supplier invoice waiting in the reception journal: what the import would do with it
	if (method_exists($object, 'isReceivedInvoiceNotImported') && $object->isReceivedInvoiceNotImported()) {
		$head[$h][0] = dol_buildpath("/einvoicing/document_flow.php", 1) . '?id=' . $object->id;
		$head[$h][1] = $langs->trans("EInvoiceReceivedFlow");
		$head[$h][2] = 'flow';
		$h++;
	}

	if ($showtabofpagecontact) {
		$head[$h][0] = dol_buildpath("/einvoicing/document_contact.php", 1) . '?id=' . $object->id;
		$head[$h][1] = $langs->trans("Contacts");
		$head[$h][2] = 'contact';
		$h++;
	}

	if ($showtabofpagenote) {
		if (isset($object->fields['note_public']) || isset($object->fields['note_private'])) {
			$nbNote = 0;
			if (!empty($object->note_private)) {
				$nbNote++;
			}
			if (!empty($object->note_public)) {
				$nbNote++;
			}
			$head[$h][0] = dol_buildpath('/einvoicing/document_note.php', 1) . '?id=' . $object->id;
			$head[$h][1] = $langs->trans('Notes');
			if ($nbNote > 0) {
				$head[$h][1] .= (!getDolGlobalInt('MAIN_OPTIMIZEFORTEXTBROWSER') ? '<span class="badge marginleftonlyshort">'.$nbNote.'</span>' : '');
			}
			$head[$h][2] = 'note';
			$h++;
		}
	}

	if ($showtabofpagedocument) {
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		require_once DOL_DOCUMENT_ROOT.'/core/class/link.class.php';
		$upload_dir = $conf->einvoicing->dir_output."/document/".dol_sanitizeFileName($object->ref);
		$nbFiles = count(dol_dir_list($upload_dir, 'files', 0, '', '(\.meta|_preview.*\.png)$'));
		$nbLinks = Link::count($db, $object->element, $object->id);
		$head[$h][0] = dol_buildpath("/einvoicing/document_document.php", 1) . '?id=' . $object->id;
		$head[$h][1] = $langs->trans('Documents');
		if (($nbFiles + $nbLinks) > 0) {
			$head[$h][1] .= '<span class="badge marginleftonlyshort">'.($nbFiles + $nbLinks).'</span>';
		}
		$head[$h][2] = 'document';
		$h++;
	}

	if ($showtabofpageagenda) {
		$head[$h][0] = dol_buildpath("/einvoicing/document_agenda.php", 1) . '?id=' . $object->id;
		$head[$h][1] = $langs->trans("Events");
		$head[$h][2] = 'agenda';
		$h++;
	}

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@einvoicing:/einvoicing/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@einvoicing:/einvoicing/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, $object, $head, $h, 'document@einvoicing');

	complete_head_from_modules($conf, $langs, $object, $head, $h, 'document@einvoicing', 'remove');

	return $head;
}
