<?php
/* Copyright (C) 2017       Laurent Destailleur         <eldy@users.sourceforge.net>
 * Copyright (C) 2023-2025  Frédéric France             <frederic.france@free.fr>
 * Copyright (C) 2025       SuperAdmin                  <daoud.mouhamed@gmail.com>
 * Copyright (C) 2026       MDW                         <mdeweerd@users.noreply.github.com>
 * Copyright (C) 2026       Alexandre Spangaro          <alexandre@inovea-conseil.com>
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
 * \file        class/document.class.php
 * \ingroup     einvoicing
 * \brief       This file is a CRUD class file for Document (Create/Read/Update/Delete)
 */

// Put here all includes required by your class file
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
// getNomUrl() calls dolPrintHTMLForAttribute(), added to the core in Dolibarr 19: the backport is loaded here
// because a caller outside this module has no reason to know this class needs it.
require_once __DIR__ . '/../compat/functions.lib.php';
// showOutputField() needs einvoicingSafeMessageHtml() for the stored fields that carry received values
require_once __DIR__ . '/../lib/einvoicing.lib.php';
//require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
//require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';

/**
 * Class for Document
 */
class Document extends CommonObject
{
	/**
	 * @var string 		ID of module.
	 */
	public $module = 'einvoicing';

	/**
	 * @var string 		ID to identify managed object.
	 */
	public $element = 'document';

	/**
	 * @var string		Prefix to check for any trigger code of any business class to prevent bad value for trigger code.
	 * @see CommonTrigger::call_trigger()
	 */
	public $TRIGGER_PREFIX = 'DOCUMENT';	// EINVOICING_DOCUMENT from core 25, see __construct()

	/**
	 * @var string 		Name of table without prefix where object is stored. This is also the key used for extrafields management (so extrafields know the link to the parent table).
	 */
	public $table_element = 'einvoicing_document';

	/**
	 * @var string 		If permission must be checked with hasRight('einvoicing', 'read') and not hasright('einvoicing', 'document', 'read'), you can uncomment this line
	 */
	//public $element_for_permission = 'einvoicing';

	/**
	 * @var string 		String with name of icon for document. Must be a 'fa-xxx' fontawesome code (or 'fa-xxx_fa_color_size') or 'document@einvoicing' if picto is file 'img/object_document.png'.
	 */
	public $picto = 'fa-file-alt';

	/**
	 * @var int<0,1>	Does object support extrafields ? 0=No, 1=Yes
	 */
	public $isextrafieldmanaged = 0;

	/**
	 * @var int<0,1>|string		Does this object support multicompany module ?
	 * 							0=No test on entity, 1=Test with field entity in local table, 'field@table'=Test entity into the field@table (example 'fk_soc@societe')
	 */
	public $ismultientitymanaged = 1;


	const STATUS_DRAFT = 0;
	const STATUS_VALIDATED = 1;
	const STATUS_CANCELED = 9;

	/**
	 * Reception journal. A flow is recorded as soon as it is collected, with its documents stored on disk,
	 * then processed from that record. A record written by an older version has been processed.
	 */
	const PROCESSING_RECEIVED = 'received';			// Collected with its documents, waiting to be processed
	const PROCESSING_DOCS_PENDING = 'docs_pending';	// Collected, but the platform did not give its documents yet
	const PROCESSING_PROCESSING = 'processing';		// Taken by a synchronization that is processing it
	const PROCESSING_IMPORTED = 'imported';			// Processed: the invoice is imported, or the status recorded
	const PROCESSING_ERROR = 'error';				// The last processing failed, see processing_message
	const PROCESSING_TO_VALIDATE = 'to_validate';	// Received supplier invoice waiting for a user to import it (reception mode 'validate')
	/**
	 * Element type a lifecycle status is recorded with when it is about a row of the reception journal
	 */
	const JOURNAL_ELEMENT_TYPE = 'einvoicing_document';
	/** Name, in llx_einvoicing_extrafields of a journal row, of the number (BT-1) of the invoice refused from the journal */
	const EXTRAFIELD_REFUSED_REF = 'journal_refused_ref';
	/** Name, in llx_einvoicing_extrafields of a journal row, of the SIREN of the vendor of the invoice refused from the journal */
	const EXTRAFIELD_REFUSED_SIREN = 'journal_refused_siren';

	const PROCESSING_REFUSED = 'refused';			// Received supplier invoice refused without being imported: the refusal was sent to the vendor
	const PROCESSING_IGNORED = 'ignored';			// Received supplier invoice ignored by a user, never imported nor answered

	/**
	 *  'type' field format:
	 *  	'integer', 'integer:ObjectClass:PathToClass[:AddCreateButtonOrNot[:Filter[:Sortfield]]]',
	 *  	'select' (list of values are in 'options'. for integer list of values are in 'arrayofkeyval'),
	 *  	'sellist:TableName:LabelFieldName[:KeyFieldName[:KeyFieldParent[:Filter[:CategoryIdType[:CategoryIdList[:SortField]]]]]]',
	 *  	'chkbxlst:...',
	 *  	'varchar(x)',
	 *  	'text', 'text:none', 'html',
	 *   	'double(24,8)', 'real', 'price', 'stock',
	 *  	'date', 'datetime', 'timestamp', 'duration',
	 *  	'boolean', 'checkbox', 'radio', 'array',
	 *  	'email', 'phone', 'url', 'password', 'ip'
	 *		Note: Filter must be a Dolibarr Universal Filter syntax string. Example: "(t.ref:like:'SO-%') or (t.date_creation:<:'20160101') or (t.status:!=:0) or (t.nature:is:NULL)"
	 *  'length' the length of field. Example: 255, '24,8'
	 *  'label' the translation key.
	 *  'langfile' the key of the language file for translation.
	 *  'alias' the alias used into some old hard coded SQL requests
	 *  'picto' is code of a picto to show before value in forms
	 *  'enabled' is a condition when the field must be managed (Example: 1 or 'getDolGlobalInt("MY_SETUP_PARAM")' or 'isModEnabled("multicurrency")' ...)
	 *  'position' is the sort order of field.
	 *  'notnull' is set to 1 if not null in database. Set to -1 if we must set data to null if empty ('' or 0).
	 *  'visible' says if field is visible in list (Examples: 0=Not visible, 1=Visible on list and create/update/view forms, 2=Visible on list only, 3=Visible on create/update/view form only (not list), 4=Visible on list and update/view form (not create). 5=Visible on list and view form (not create/not update). 6=visible on list and update/view form (not update). Using a negative value means field is not shown by default on list but can be selected for viewing)
	 *  'noteditable' says if field is not editable (1 or 0)
	 *  'alwayseditable' says if field can be modified also when status is not draft ('1' or '0')
	 *  'default' is a default value for creation (can still be overwritten by the Setup of Default Values if the field is editable in creation form). Note: If default is set to '(PROV)' and field is 'ref', the default value will be set to '(PROVid)' where id is rowid when a new record is created.
	 *  'index' if we want an index in database.
	 *  'foreignkey'=>'tablename.field' if the field is a foreign key (it is recommended to name the field fk_...).
	 *  'searchall' is 1 if we want to search in this field when making a search from the quick search button.
	 *  'isameasure' must be set to 1 or 2 if field can be used for measure. Field type must be summable like integer or double(24,8). Use 1 in most cases, or 2 if you don't want to see the column total into list (for example for percentage)
	 *  'css' and 'cssview' and 'csslist' is the CSS style to use on field. 'css' is used in creation and update. 'cssview' is used in view mode. 'csslist' is used for columns in lists. For example: 'css'=>'minwidth300 maxwidth500 widthcentpercentminusx', 'cssview'=>'wordbreak', 'csslist'=>'tdoverflowmax200'
	 *  'placeholder' to set the placeholder of a varchar field.
	 *  'help' and 'helplist' is a 'TranslationString' to use to show a tooltip on field. You can also use 'TranslationString:keyfortooltiponlick' for a tooltip on click.
	 *  'showoncombobox' if value of the field must be visible into the label of the combobox that list record
	 *  'disabled' is 1 if we want to have the field locked by a 'disabled' attribute. In most cases, this is never set into the definition of $fields into class, but is set dynamically by some part of code like the constructor of the class.
	 *  'arrayofkeyval' to set a list of values if type is a list of predefined values. For example: array("0"=>"Draft","1"=>"Active","-1"=>"Cancel"). Note that type can be 'integer' or 'varchar'
	 *  'autofocusoncreate' to have field having the focus on a create form. Only 1 field should have this property set to 1.
	 *  'comment' is not used. You can store here any text of your choice. It is not used by application.
	 *	'validate' is 1 if you need to validate the field with $this->validateField(). Need MAIN_ACTIVATE_VALIDATION_RESULT.
	 *  'copytoclipboard' is 1 or 2 to allow to add a picto to copy value into clipboard (1=picto after label, 2=picto after value)
	 *
	 *  Note: To have value dynamic, you can set value to 0 in definition and edit the value on the fly into the constructor.
	 */

	// BEGIN MODULEBUILDER PROPERTIES
	/**
	 * @inheritdoc
	 * Array with all fields and their property. Do not use it as a static var. It may be modified by constructor.
	 */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "ID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "1", "noteditable" => "1", "index" => "1", "css" => "left", "comment" => "Id"),
		"provider" => array("type" => "varchar(50)", "label" => "AccessPoint", "langfile" => "einvoicing@einvoicing", "enabled" => "1", 'position' => 5, 'notnull' => 1, "visible" => "-1", "comment" => "EInvoice Platform provider"),
		"flow_id" => array("type" => "varchar(255)", "label" => "flow_id", "enabled" => "1", 'position' => 10, 'notnull' => 0, "visible" => "1", "comment" => "EInvoice flow UUID", "csslist" => "tdoverflowmax100"),
		"call_id" => array("type" => "varchar(50)", "label" => "TransactionID", "enabled" => "1", 'position' => 20, 'notnull' => 0, "visible" => "1", "comment" => "Reference to the original call", "csslist" => "tdoverflowmax100"),
		"flow_type" => array("type" => "varchar(255)", "label" => "flow_type", "enabled" => "1", 'position' => 40, 'notnull' => 0, "visible" => "1", "comment" => "Flow type ('sync', 'CustomerInvoice', 'Manual...', etc.)"),
		"flow_direction" => array("type" => "varchar(10)", "label" => "flow_direction", "enabled" => "1", 'position' => 50, 'notnull' => 0, "visible" => "1", "comment" => "In or Out", 'csslist' => 'center'),
		"flow_syntax" => array("type" => "varchar(50)", "label" => "flow_syntax", "enabled" => "1", 'position' => 60, 'notnull' => 0, "visible" => "-1", "comment" => "Document syntax (Factur-X, CII, UBL, etc.)"),
		"flow_profile" => array("type" => "varchar(50)", "label" => "flow_profile", "enabled" => "1", 'position' => 70, 'notnull' => 0, "visible" => "-1", "comment" => "Profile used (Basic, Cius, etc.)"),
		"processing_rule" => array("type" => "varchar(50)", "label" => "ProcessingRule", "enabled" => "1", 'position' => 75, 'notnull' => 0, "visible" => "-1", "help" => "ProcessingRuleHelp", "comment" => "Rule the platform computed for the flow (B2B, B2BInt, NotApplicable, ...)"),
		"document_body" => array("type" => "text", "label" => "document_body", "enabled" => "1", 'position' => 110, 'notnull' => 0, "visible" => "0", "comment" => "Full document content XML"),
		"fk_element_type" => array("type" => "varchar(100)", "label" => "fk_element_type", "enabled" => "1", 'position' => 120, 'notnull' => 0, "visible" => "1",),
		"fk_element_id" => array("type" => "integer", "label" => "fk_element_id", "enabled" => "1", 'position' => 130, 'notnull' => 0, "visible" => "-1",),
		"tracking_idref" => array("type" => "varchar(255)", "label" => "RefObject", "enabled" => "1", 'position' => 135, 'notnull' => 0, "visible" => "1", "comment" => "Document tracking identifier", "csslist" => "nowraponall"),
		"submittedat" => array("type" => "datetime", "label" => "submittedAt", "enabled" => "1", 'position' => 140, 'notnull' => 1, "visible" => "-1", "comment" => "submittedAt (PDP Date)"),
		"updatedat" => array("type" => "datetime", "label" => "updatedAt", "enabled" => "1", 'position' => 150, 'notnull' => 0, "visible" => "1", "comment" => "updatedAt (PDP Date)"),
		"entity" => array("type" => "integer", "label" => "entity", "enabled" => "1", 'position' => 170, 'notnull' => 0, "visible" => "0", "comment" => "Multi-entity support"),
		"flow_uiid" => array("type" => "varchar(255)", "label" => "flow_uiid", "enabled" => "1", 'position' => 180, 'notnull' => 0, "visible" => "0",),
		"cdar_lifecycle_code" => array("type" => "varchar(50)", "label" => "cdar_lifecycle_code", "enabled" => "1", 'position' => 101, 'notnull' => 0, "visible" => "-1",),
		"cdar_lifecycle_label" => array("type" => "varchar(255)", "label" => "cdar_lifecycle_label", "enabled" => "1", 'position' => 102, 'notnull' => 0, "visible" => "-1", "csslist" => "tdoverflowmax150",),
		"cdar_reason_code" => array("type" => "varchar(50)", "label" => "cdar_reason_code", "enabled" => "1", 'position' => 103, 'notnull' => 0, "visible" => "-1",),
		"cdar_reason_desc" => array("type" => "varchar(255)", "label" => "cdar_reason_desc", "enabled" => "1", 'position' => 104, 'notnull' => 0, "visible" => "-1",),
		"cdar_reason_detail" => array("type" => "text", "label" => "cdar_reason_detail", "enabled" => "1", 'position' => 105, 'notnull' => 0, "visible" => "-1",),
		"ack_status" => array("type" => "varchar(50)", "label" => "ack_status", "enabled" => "1", 'position' => 80, 'notnull' => 0, "visible" => "-1", "comment" => "Acknowledgment status (Success, Error, Pending)"),
		"ack_reason_code" => array("type" => "varchar(255)", "label" => "ack_reason_code", "enabled" => "1", 'position' => 90, 'notnull' => 0, "visible" => "-1", "comment" => "Reason code if error"),
		"ack_info" => array("type" => "text", "label" => "ack_info", "enabled" => "1", 'position' => 100, 'notnull' => 0, "visible" => "-1", "comment" => "Additional information if error/warning"),
		"date_creation" => array("type" => "datetime", "label" => "DateSyncro", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-1",),
		"tms" => array("type" => "timestamp", "label" => "DateModification", "enabled" => "1", 'position' => 501, 'notnull' => 0, "visible" => "-2",),
		"fk_user_creat" => array("type" => "integer:User:user/class/user.class.php", "label" => "UserAuthor", "picto" => "user", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2", "csslist" => "tdoverflowmax150",),
		"fk_user_modif" => array("type" => "integer:User:user/class/user.class.php", "label" => "UserModif", "picto" => "user", "enabled" => "1", 'position' => 511, 'notnull' => -1, "visible" => "-2", "csslist" => "tdoverflowmax150",),
		"response_for_debug" => array("type" => "text", "label" => "RetreivedMessage", "enabled" => "1", 'position' => 700, 'notnull' => 0, "visible" => "-1", "comment" => "Full response body (JSON) of flow"),
		"xml_data" => array("type" => "text", "label" => "XmlData", "enabled" => "1", 'position' => 701, 'notnull' => 0, "visible" => "0", "comment" => "Document XML data (without PDF)"),
		"processing_status" => array("type" => "varchar(16)", "label" => "EInvoiceProcessingStatus", "langfile" => "einvoicing@einvoicing", "enabled" => "1", 'position' => 160, 'notnull' => 0, "visible" => "1", "index" => "1", "arrayofkeyval" => array('docs_pending' => 'EInvoiceProcessingDocsPending', 'received' => 'EInvoiceProcessingReceived', 'to_validate' => 'EInvoiceProcessingToValidate', 'processing' => 'EInvoiceProcessingProcessing', 'imported' => 'EInvoiceProcessingImported', 'error' => 'EInvoiceProcessingError', 'refused' => 'EInvoiceProcessingRefused', 'ignored' => 'EInvoiceProcessingIgnored'), "comment" => "Where the flow stands in the reception journal: docs_pending, received, to_validate, processing, imported, error, refused, ignored"),
		"processing_message" => array("type" => "text", "label" => "EInvoiceProcessingMessage", "langfile" => "einvoicing@einvoicing", "enabled" => "1", 'position' => 161, 'notnull' => 0, "visible" => "-1", "comment" => "Last message of the processing, the business error to solve"),
		"nb_attempts" => array("type" => "integer", "label" => "EInvoiceProcessingAttempts", "langfile" => "einvoicing@einvoicing", "enabled" => "1", 'position' => 162, 'notnull' => 0, "visible" => "-1", "comment" => "Number of processing attempts"),
		"date_lastattempt" => array("type" => "datetime", "label" => "EInvoiceProcessingLastAttempt", "langfile" => "einvoicing@einvoicing", "enabled" => "1", 'position' => 163, 'notnull' => 0, "visible" => "-1", "comment" => "Date of the last processing attempt"),
		//"status" => array("type" => "integer", "label" => "Status", "enabled" => "1", 'position' => 2000, 'notnull' => 1, "visible" => "0", "index" => "1", "arrayofkeyval" => array("0" => "Brouillon", "1" => "Valid&eacute;", "9" => "Annul&eacute;"), "validate" => "1",),
	);
	public $rowid;
	public $date_creation;
	public $tms;
	public $fk_user_creat;
	public $fk_user_modif;
	public $status;
	public $call_id;
	public $flow_id;
	public $tracking_idref;
	public $flow_type;
	public $flow_direction;
	public $flow_syntax;
	public $flow_profile;
	public $processing_rule;
	public $ack_status;
	public $ack_reason_code;
	public $ack_info;
	public $document_body;
	public $fk_element_id;
	public $fk_element_type;
	public $submittedat;
	public $updatedat;
	public $provider;
	public $entity;
	public $flow_uiid;
	public $cdar_lifecycle_code;
	public $cdar_lifecycle_label;
	public $cdar_reason_code;
	public $cdar_reason_desc;
	public $cdar_reason_detail;
	public $response_for_debug;
	/**
	 * @var ?string		Where the flow stands in the reception journal, one of the PROCESSING_* constants
	 */
	public $processing_status;
	/**
	 * @var ?string		Last message of the processing
	 */
	public $processing_message;
	/**
	 * @var ?int		Number of processing attempts
	 */
	public $nb_attempts;
	/**
	 * @var null|int|string	Date of the last processing attempt
	 */
	public $date_lastattempt;
	// END MODULEBUILDER PROPERTIES

	// Contains raw XML content (/!\ may not be identical to original XML content from AP file because it can be partially cleaned (like attachment files) to preserve XML size stored in database)
	// It allows to work on XML data (even if AP is down) but will not suit for all usages (be aware of limitations)
	public $xml_data;


	// If this object has a subtable with lines

	// /**
	//  * @var string    Name of subtable line
	//  */
	// public $table_element_line = 'einvoicing_documentline';

	// /**
	//  * @var string    Field name with ID of parent key if this object has a parent, Or Field name of in child tables to link to this record.
	//  */
	// public $fk_element = 'fk_document';

	// /**
	//  * @var string    Name of subtable class that manage subtable lines
	//  */
	// public $class_element_line = 'Documentline';

	// /**
	//  * @var array	List of child tables. To test if we can delete object.
	//  */
	// protected $childtables = array('mychildtable' => array('name'=>'Document', 'fk_element'=>'fk_document'));

	// /**
	//  * @var array    List of child tables. To know object to delete on cascade.
	//  *               If name matches '@ClassName:FilePathClass:ParentFkFieldName' (the recommended mode) it will
	//  *               call method ClassName->deleteByParentField(parentId, 'ParentFkFieldName') to fetch and delete child object.
	//  *               Using an array like childtables should not be implemented because a child may have other child, so we must only use the method that call deleteByParentField().
	//  */
	// protected $childtablesoncascade = array('einvoicing_documentdet');

	// /**
	//  * @var DocumentLine[]     Array of subtable lines
	//  */
	// public $lines = array();



	/**
	 * Constructor
	 *
	 * @param	DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		global $langs;

		$this->db = $db;

		// Core 18-24 build DOCUMENT_CREATE/MODIFY/DELETE from the class name, core 25 from this prefix
		// (Dolibarr#40716): the Module_object_xxx prefix only from 25, so no core logs a prefix error.
		if ((float) DOL_VERSION >= 25) {
			$this->TRIGGER_PREFIX = 'EINVOICING_DOCUMENT';
		}

		if (!getDolGlobalInt('MAIN_SHOW_TECHNICAL_ID') && isset($this->fields['rowid']) && !empty($this->fields['ref'])) {
			$this->fields['rowid']['visible'] = 0;
		}
		if (!isModEnabled('multicompany') && isset($this->fields['entity'])) {
			$this->fields['entity']['enabled'] = 0;
		}

		$this->fields['flow_type']['arrayofkeyval'] = array(
			'CustomerInvoice' => 'FlowTypeCustomerInvoice',
			'CustomerInvoiceLC' => 'FlowTypeCustomerInvoiceLC',
			'SupplierInvoice' => 'FlowTypeSupplierInvoice',
			'SupplierInvoiceLC' => 'FlowTypeSupplierInvoiceLC',
		);

		// Unset fields that are disabled
		foreach ($this->fields as $key => $val) {
			if (isset($val['enabled']) && empty($val['enabled'])) {
				unset($this->fields[$key]);
			}
		}

		// Translate some data of arrayofkeyval
		if (is_object($langs)) {
			foreach ($this->fields as $key => $val) {
				if (!empty($val['arrayofkeyval']) && is_array($val['arrayofkeyval'])) {
					foreach ($val['arrayofkeyval'] as $key2 => $val2) {
						$this->fields[$key]['arrayofkeyval'][$key2] = $langs->trans($val2);
					}
				}
			}
		}
	}

	/**
	 * Create object into database
	 *
	 * @param	User		$user		User that creates
	 * @param	int<0,1> 	$notrigger	0=launch triggers after, 1=disable triggers
	 * @return	int<-1,max>				Return integer <0 if KO, Id of created object if OK
	 */
	public function create(User $user, $notrigger = 0)
	{
		$this->truncateFreeTextFields();
		// A record written in one go, after the processing of its flow, is a processed flow.
		if (empty($this->processing_status)) {
			$this->processing_status = self::PROCESSING_IMPORTED;
		}
		$result = $this->createCommon($user, $notrigger);

		// uncomment lines below if you want to validate object after creation
		// if ($result > 0) {
		// $this->fetch($this->id); // needed to retrieve some fields (ie date_creation for masked ref)
		// $resultupdate = $this->validate($user, $notrigger);
		// if ($resultupdate < 0) { return $resultupdate; }
		// }

		return $result;
	}

	/**
	 * Clone an object into another one
	 *
	 * @param	User 	$user		User that creates
	 * @param	int 	$fromid		Id of object to clone
	 * @return	self|int<-1,-1>		New object created, <0 if KO
	 */
	public function createFromClone(User $user, $fromid)
	{
		global $langs, $extrafields;
		$error = 0;

		dol_syslog(__METHOD__, LOG_DEBUG);

		$object = new self($this->db);

		$this->db->begin();

		// Load source object
		$result = $object->fetchCommon($fromid);
		if ($result > 0 && !empty($object->table_element_line)) {
			$object->fetchLines();
		}

		// get lines so they will be clone
		//foreach($this->lines as $line)
		//	$line->fetch_optionals();

		// Reset some properties. unset() rather than an empty value is what the core does in its own
		// createFromClone(): createCommon() below builds the INSERT from the properties that are set.
		// @phan-suppress-next-line PhanTypeObjectUnsetDeclaredProperty
		unset($object->id);
		// @phan-suppress-next-line PhanTypeObjectUnsetDeclaredProperty
		unset($object->fk_user_creat);
		// @phan-suppress-next-line PhanTypeObjectUnsetDeclaredProperty
		unset($object->import_key);

		// Clear fields
		if (property_exists($object, 'ref')) {
			$object->ref = empty($this->fields['ref']['default']) ? "Copy_Of_".$object->ref : $this->fields['ref']['default'];
		}
		if (property_exists($object, 'label')) {
			$object->label = empty($this->fields['label']['default']) ? $langs->trans("CopyOf")." ".$object->label : $this->fields['label']['default']; // @phan-suppress-current-line PhanUndeclaredProperty
		}
		if (property_exists($object, 'status')) {
			$object->status = self::STATUS_DRAFT;
		}
		if (property_exists($object, 'date_creation')) {
			$object->date_creation = dol_now();
		}
		if (property_exists($object, 'date_modification')) {
			$object->date_modification = null;
		}
		// ...
		// Clear extrafields that are unique
		if (is_array($object->array_options) && count($object->array_options) > 0) {
			$extrafields->fetch_name_optionals_label($this->table_element);
			foreach ($object->array_options as $key => $option) {
				$shortkey = preg_replace('/options_/', '', $key);
				if (!empty($extrafields->attributes[$this->table_element]['unique'][$shortkey])) {
					//var_dump($key);
					//var_dump($clonedObj->array_options[$key]); exit;
					unset($object->array_options[$key]);
				}
			}
		}

		// Create clone
		$object->context['createfromclone'] = 'createfromclone';
		$result = $object->createCommon($user);
		if ($result < 0) {
			$error++;
			$this->setErrorsFromObject($object);
		}

		if (!$error) {
			// copy internal contacts
			if ($this->copy_linked_contact($object, 'internal') < 0) {
				$error++;
			}
		}

		if (!$error) {
			// copy external contacts if same company
			if (!empty($object->socid) && ((property_exists($this, 'fk_soc') && ($this->fk_soc == $object->socid)) || (property_exists($this, 'socid') && ($this->socid == $object->socid)))) {	// @phpstan-ignore-line @phan-suppress-current-line PhanUndeclaredProperty
				if ($this->copy_linked_contact($object, 'external') < 0) {
					$error++;
				}
			}
		}

		unset($object->context['createfromclone']);

		// End
		if (!$error) {
			$this->db->commit();
			return $object;
		} else {
			$this->db->rollback();
			return -1;
		}
	}

	/**
	 * Load object in memory from the database
	 *
	 * @param	int    		$id   			Id object
	 * @param	string 		$ref  			Ref
	 * @param	int<0,1>	$noextrafields	0=Default to load extrafields, 1=No extrafields
	 * @param	int<0,1>	$nolines		0=Default to load lines, 1=No lines
	 * @return	int<-1,1>					Return integer <0 if KO, 0 if not found, >0 if OK
	 */
	public function fetch($id, $ref = null, $noextrafields = 0, $nolines = 0)
	{
		$result = $this->fetchCommon($id, $ref, '', $noextrafields);
		if ($result > 0 && !empty($this->table_element_line) && empty($nolines)) {
			$this->fetchLines($noextrafields);
		}
		return $result;
	}

	/**
	 * Load object lines in memory from the database
	 *
	 * @param	int<0,1>	$noextrafields	0=Default to load extrafields, 1=No extrafields
	 * @return 	int<-1,1>					Return integer <0 if KO, 0 if not found, >0 if OK
	 */
	public function fetchLines($noextrafields = 0)
	{
		$this->lines = array();

		$result = $this->fetchLinesCommon('', $noextrafields);
		return $result;
	}


	/**
	 * Load list of objects in memory from the database.
	 * Using a fetchAll() with limit = 0 is a very bad practice. Instead try to forge yourself an optimized SQL request with
	 * your own loop with start and stop pagination.
	 *
	 * @param	string		$sortorder	Sort Order
	 * @param	string		$sortfield	Sort field
	 * @param	int<0,max>	$limit		Limit the number of lines returned
	 * @param	int<0,max>	$offset		Offset
	 * @param	string		$filter		Filter as an Universal Search string.
	 *                                  Example: '((client:=:1) OR ((client:>=:2) AND (client:<=:3))) AND (client:!=:8) AND (nom:like:'a%')'
	 * @param	string		$filtermode	No longer used
	 * @return	array<int,self>|int<-1,-1>	 <0 if KO, array of pages if OK
	 */
	public function fetchAll($sortorder = '', $sortfield = '', $limit = 1000, $offset = 0, string $filter = '', $filtermode = 'AND') // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		dol_syslog(__METHOD__, LOG_DEBUG);

		$records = array();

		$sql = "SELECT ";
		$sql .= $this->getFieldList('t');
		$sql .= " FROM ".$this->db->prefix().$this->table_element." as t";
		if (!empty($this->isextrafieldmanaged) && $this->isextrafieldmanaged == 1) {
			$sql .= " LEFT JOIN ".$this->db->prefix().$this->table_element."_extrafields as te ON te.fk_object = t.rowid";
		}
		if (!empty($this->ismultientitymanaged) && (int) $this->ismultientitymanaged == 1) {
			$sql .= " WHERE t.entity IN (".getEntity($this->element).")";
		} elseif (preg_match('/^\w+@\w+$/', (string) $this->ismultientitymanaged)) {
			$tmparray = explode('@', (string) $this->ismultientitymanaged);
			$sql .= " LEFT JOIN ".$this->db->prefix().$this->db->sanitize($tmparray[1])." as pt ON t.".$this->db->sanitize($tmparray[0])." = pt.rowid";
			$sql .= " WHERE pt.entity IN (".getEntity($this->element).")";
		} else {
			$sql .= " WHERE 1 = 1";
		}

		// Manage filter
		$errormessage = '';
		$sql .= forgeSQLFromUniversalSearchCriteria($filter, $errormessage);
		if ($errormessage) {
			$this->errors[] = $errormessage;
			dol_syslog(__METHOD__.' '.implode(',', $this->errors), LOG_ERR);
			return -1;
		}

		if (!empty($sortfield)) {
			$sql .= $this->db->order($sortfield, $sortorder);
		}
		if (!empty($limit)) {
			$sql .= $this->db->plimit($limit, $offset);
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			$num = $this->db->num_rows($resql);
			$i = 0;
			while ($i < ($limit ? min($limit, $num) : $num)) {
				$obj = $this->db->fetch_object($resql);

				$record = new self($this->db);
				$record->setVarsFromFetchObj($obj);

				if (!empty($record->isextrafieldmanaged)) {
					$record->fetch_optionals();
				}

				$records[$record->id] = $record;

				$i++;
			}
			$this->db->free($resql);

			return $records;
		} else {
			$this->errors[] = 'Error '.$this->db->lasterror();
			dol_syslog(__METHOD__.' '.implode(',', $this->errors), LOG_ERR);

			return -1;
		}
	}

	/**
	 * List the incoming invoice flows a manual product mapping can be started from, most useful first.
	 *
	 * Two sources, because a flow is worth mapping on both sides of the import: the queue of the flows a
	 * synchronization could not import (llx_einvoicing_sync_pending, where a PRODUCT_NOT_FOUND lands) and
	 * the incoming documents already received (llx_einvoicing_document). A flow held by both is listed
	 * once, as a pending one: that is the state the user has something to do about.
	 *
	 * The vendor is only the one Dolibarr already knows: the supplier invoice of a received document
	 * names it, a queued flow does not (it is often queued because no third party was found), so the
	 * issuer name carried by the document is shown instead. Nothing is guessed here - the mapping page
	 * reads the identifiers of the seller in the document itself.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$limit		Maximum number of flows read per source
	 * @return	array<int,array{flowid:string,ref:string,date:int,socid:int,socname:string,reason:string,pending:int}>	Flows, the queued ones first, most recent first
	 */
	public static function listIncomingFlowsForMapping($db, $limit = 50)
	{
		$flows = array();
		$seen = array();

		// Flows a synchronization left in the queue: a missing product is what this list is for, but a
		// flow queued for another reason may carry unmapped lines too, so the reason is shown, not filtered.
		$sql = "SELECT sp.flow_id, sp.tracking_idref, sp.reason_code, sp.match_data, sp.flow_updatedat, sp.date_creation";
		$sql .= " FROM ".$db->prefix()."einvoicing_sync_pending as sp";
		$sql .= " WHERE sp.entity IN (".getEntity('einvoicing').")";
		$sql .= " AND sp.status = 0";
		$sql .= " AND (sp.flow_direction IS NULL OR sp.flow_direction <> 'Out')";
		$sql .= " ORDER BY sp.date_creation DESC, sp.rowid DESC";
		$sql .= $db->plimit($limit);

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$db->lasterror(), LOG_ERR);
		} else {
			while ($obj = $db->fetch_object($resql)) {
				$flowid = (string) $obj->flow_id;
				if ($flowid === '' || isset($seen[$flowid])) {
					continue;
				}
				$seen[$flowid] = 1;
				$matchdata = json_decode((string) $obj->match_data, true);
				$flows[] = array(
					'flowid' => $flowid,
					'ref' => (string) $obj->tracking_idref,
					'date' => (int) $db->jdate($obj->flow_updatedat ? $obj->flow_updatedat : $obj->date_creation),
					'socid' => 0,
					'socname' => is_array($matchdata) ? (string) ($matchdata['name'] ?? '') : '',
					'reason' => (string) $obj->reason_code,
					'pending' => 1,
				);
			}
			$db->free($resql);
		}

		// Documents already received. The vendor comes from the supplier invoice the flow was booked on,
		// which is the only link between a flow and a third party this table holds.
		$sql = "SELECT d.flow_id, d.tracking_idref, d.submittedat, s.rowid as socid, s.nom as socname";
		$sql .= " FROM ".$db->prefix()."einvoicing_document as d";
		$sql .= " LEFT JOIN ".$db->prefix()."facture_fourn as ff ON (d.fk_element_type = 'invoice_supplier' AND ff.rowid = d.fk_element_id)";
		$sql .= " LEFT JOIN ".$db->prefix()."societe as s ON s.rowid = ff.fk_soc";
		$sql .= " WHERE d.entity IN (".getEntity('document').")";
		$sql .= " AND d.flow_direction = 'In'";
		$sql .= " AND d.flow_type = 'SupplierInvoice'";
		$sql .= " AND d.flow_id IS NOT NULL AND d.flow_id <> ''";
		$sql .= " ORDER BY d.submittedat DESC, d.rowid DESC";
		$sql .= $db->plimit($limit);

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$db->lasterror(), LOG_ERR);

			return $flows;
		}

		while ($obj = $db->fetch_object($resql)) {
			$flowid = (string) $obj->flow_id;
			if ($flowid === '' || isset($seen[$flowid])) {
				continue;
			}
			$seen[$flowid] = 1;
			$flows[] = array(
				'flowid' => $flowid,
				'ref' => (string) $obj->tracking_idref,
				'date' => (int) $db->jdate($obj->submittedat),
				'socid' => (int) $obj->socid,
				'socname' => (string) $obj->socname,
				'reason' => '',
				'pending' => 0,
			);
		}
		$db->free($resql);

		return $flows;
	}

	/**
	 * Update object into database
	 *
	 * @param	User		$user		User that modifies
	 * @param	int<0,1>	$notrigger	0=launch triggers after, 1=disable triggers
	 * @return	int<-1,1>				Return integer <0 if KO, >0 if OK
	 */
	public function update(User $user, $notrigger = 0)
	{
		$this->truncateFreeTextFields();

		return $this->updateCommon($user, $notrigger);
	}

	/**
	 * The label and reason of a lifecycle status are free text in the CDAR, the columns hold 255 characters,
	 * the notes keep the whole text in cdar_reason_detail.
	 *
	 * @return	void
	 */
	private function truncateFreeTextFields()
	{
		foreach (array('cdar_lifecycle_label', 'cdar_reason_desc') as $field) {
			if (isset($this->$field)) {
				$this->$field = dol_substr((string) $this->$field, 0, 255);
			}
		}
	}

	/**
	 * Flows recorded more than once in the reception journal. Concurrent synchronizations of older
	 * versions could write them, and they keep the unique key of the journal from being created.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	array<string,int>	Number of records by flow identifier
	 */
	public static function fetchDuplicateFlowRecords($db) // @phan-suppress-current-line PhanPluginMoreSpecificActualReturnType
	{
		$duplicates = array();
		$sql = "SELECT flow_id, COUNT(rowid) as nb FROM ".$db->prefix()."einvoicing_document";
		$sql .= " WHERE flow_id IS NOT NULL AND flow_id <> ''";
		$sql .= " GROUP BY entity, provider, flow_id";
		$sql .= " HAVING COUNT(rowid) > 1";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$duplicates[(string) $obj->flow_id] = (int) $obj->nb;
			}
			$db->free($resql);
		}

		return $duplicates;
	}

	/**
	 * Badge telling where a flow stands in the reception journal.
	 *
	 * @param	string	$status		One of the PROCESSING_* constants, empty for a record older than the journal
	 * @param	string	$message	Message of the last processing, shown on hover
	 * @return	string				HTML
	 */
	public static function processingStatusBadge($status, $message = '')
	{
		global $langs;

		$status = (string) $status;
		if ($status === '') {
			return '';
		}
		$types = array(
			self::PROCESSING_DOCS_PENDING => 'status0',
			self::PROCESSING_RECEIVED => 'status1',
			self::PROCESSING_TO_VALIDATE => 'status3',
			self::PROCESSING_PROCESSING => 'status7',
			self::PROCESSING_IMPORTED => 'status4',
			self::PROCESSING_ERROR => 'status8',
			self::PROCESSING_REFUSED => 'status9',
			self::PROCESSING_IGNORED => 'status5',
		);
		$labels = array(
			self::PROCESSING_DOCS_PENDING => 'EInvoiceProcessingDocsPending',
			self::PROCESSING_RECEIVED => 'EInvoiceProcessingReceived',
			self::PROCESSING_TO_VALIDATE => 'EInvoiceProcessingToValidate',
			self::PROCESSING_PROCESSING => 'EInvoiceProcessingProcessing',
			self::PROCESSING_IMPORTED => 'EInvoiceProcessingImported',
			self::PROCESSING_ERROR => 'EInvoiceProcessingError',
			self::PROCESSING_REFUSED => 'EInvoiceProcessingRefused',
			self::PROCESSING_IGNORED => 'EInvoiceProcessingIgnored',
		);
		$label = isset($labels[$status]) ? $langs->trans($labels[$status]) : dol_escape_htmltag($status);
		$title = ((string) $message !== '') ? $label.' - '.(string) $message : $label;

		// The message goes in the tooltip, which dolGetBadge() escapes
		return dolGetStatus($label, $label, '', $types[$status] ?? 'status0', 5, '', array('tooltip' => $title));
	}

	/**
	 * Message of the processing of a flow as stored in the journal: plain text, with nothing a later
	 * output may turn back into markup. dol_string_nohtmltag() decodes the entities, so a message
	 * holding "&amp;lt;img ...&amp;gt;" (data of a received invoice) would come out as a tag.
	 *
	 * @param	string	$message	Message, text or HTML
	 * @return	string				Plain text
	 */
	public static function journalMessage($message)
	{
		return str_replace(array('<', '>'), array("\u{2039}", "\u{203A}"), dol_string_nohtmltag((string) $message));
	}

	/**
	 * Whether this record is a received supplier invoice still waiting in the reception journal, the
	 * flows the screen of a received flow is for.
	 *
	 * @return	bool
	 */
	public function isWaitingReceivedInvoice()
	{
		return $this->flow_type == 'SupplierInvoice' && $this->flow_direction == 'In'
			&& in_array((string) $this->processing_status, array(self::PROCESSING_DOCS_PENDING, self::PROCESSING_RECEIVED, self::PROCESSING_TO_VALIDATE, self::PROCESSING_PROCESSING, self::PROCESSING_ERROR), true);
	}

	/**
	 * Whether the flow is a received supplier invoice that was not imported: waiting, refused or ignored.
	 * Such a flow is seen on the screen of the received invoice.
	 *
	 * @return	bool
	 */
	public function isReceivedInvoiceNotImported()
	{
		return $this->isWaitingReceivedInvoice()
			|| ($this->flow_type == 'SupplierInvoice' && $this->flow_direction == 'In'
				&& in_array((string) $this->processing_status, array(self::PROCESSING_REFUSED, self::PROCESSING_IGNORED), true));
	}

	/**
	 * Whether the flow is a received supplier invoice refused or ignored from the journal. It is never
	 * in the accounts, so its row and its stored documents are the only trace in Dolibarr that it was
	 * received, and of the answer it got: they are not deleted.
	 *
	 * @return	bool
	 */
	public function isKeptForRecord()
	{
		return $this->flow_type == 'SupplierInvoice' && $this->flow_direction == 'In'
			&& in_array((string) $this->processing_status, array(self::PROCESSING_REFUSED, self::PROCESSING_IGNORED), true);
	}

	/**
	 * Number of received supplier invoices waiting for a user to import them.
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	int
	 */
	public static function countFlowsToValidate($db)
	{
		global $conf;

		$sql = "SELECT COUNT(rowid) as nb FROM ".$db->prefix()."einvoicing_document";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		$sql .= " AND processing_status = '".$db->escape(self::PROCESSING_TO_VALIDATE)."'";
		$resql = $db->query($sql);
		if (!$resql) {
			return 0;
		}
		$obj = $db->fetch_object($resql);
		$db->free($resql);

		return $obj ? (int) $obj->nb : 0;
	}

	/**
	 * Directory holding the documents of a collected flow until it is processed.
	 *
	 * @param	string	$provider	Access point, as stored in the provider column
	 * @param	string	$flowId		Flow identifier on the access point
	 * @return	string				Absolute path, empty when the flow identifier is empty
	 */
	public static function flowStorageDir($provider, $flowId)
	{
		global $conf;

		if ((string) $flowId === '') {
			return '';
		}
		$base = $conf->einvoicing->multidir_output[$conf->entity] ?? $conf->einvoicing->dir_output;

		return $base.'/flows/'.dol_sanitizeFileName((string) $provider).'/'.dol_sanitizeFileName((string) $flowId);
	}

	/**
	 * What a user chose on the screen of a received invoice for this invoice only: the vendor it is
	 * attached to ('socid') and the product of some of its lines ('lines', product id by line key).
	 * Kept with the stored documents of the flow, so it goes away with them once the flow is imported.
	 *
	 * @param	string	$provider	Access point, as stored in the provider column
	 * @param	string	$flowId		Flow identifier on the access point
	 * @return	array{socid?:int,lines?:array<string,int>}
	 */
	public static function readFlowChoices($provider, $flowId)
	{
		$dir = self::flowStorageDir($provider, $flowId);
		if ($dir === '' || !is_readable($dir.'/choices.json')) {
			return array();
		}
		$choices = json_decode((string) file_get_contents($dir.'/choices.json'), true);

		return is_array($choices) ? $choices : array();
	}

	/**
	 * Record what a user chose for one received invoice, see readFlowChoices().
	 *
	 * @param	string								$provider	Access point, as stored in the provider column
	 * @param	string								$flowId		Flow identifier on the access point
	 * @param	array{socid?:int,lines?:array<string,int>}	$choices	Choices, replacing the previous ones
	 * @return	bool
	 */
	public static function writeFlowChoices($provider, $flowId, array $choices)
	{
		$dir = self::flowStorageDir($provider, $flowId);
		if ($dir === '' || dol_mkdir($dir) < 0) {
			return false;
		}
		if (file_put_contents($dir.'/choices.json', json_encode($choices)) === false) {
			return false;
		}
		dolChmod($dir.'/choices.json');

		return true;
	}

	/**
	 * Key of a line of a received invoice in the choices of a user, the same on the screen and at import:
	 * its number, vendor reference and label, as the document gives them.
	 *
	 * @param	array<string,mixed>	$line	Line as parseInvoiceLines() returns it
	 * @return	string
	 */
	public static function flowLineKey(array $line)
	{
		return md5(trim((string) ($line['lineid'] ?? '')).'|'.trim((string) ($line['prodsellerid'] ?? '')).'|'.trim((string) ($line['prodname'] ?? '')));
	}

	/**
	 * The choices of a user for a received flow known only by its identifier, as the import knows it.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	string	$flowId		Flow identifier on the access point
	 * @return	array{socid?:int,lines?:array<string,int>}
	 */
	public static function readFlowChoicesOfFlow($db, $flowId)
	{
		global $conf;

		if ((string) $flowId === '') {
			return array();
		}
		$sql = "SELECT provider FROM ".$db->prefix()."einvoicing_document";
		$sql .= " WHERE flow_id = '".$db->escape((string) $flowId)."'";
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= $db->plimit(1);
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;

		return $obj ? self::readFlowChoices((string) $obj->provider, (string) $flowId) : array();
	}

	/**
	 * A draft imported from a received flow is deleted: the flow goes back to the reception journal,
	 * waiting for validation, with the documents the import had attached to the draft. They are copied,
	 * not moved: the core deletes the directory of the draft after this, inside a transaction files do
	 * not follow, and a deletion that fails must not leave the draft without its e-invoice.
	 *
	 * Runs inside the transaction of FactureFournisseur::delete().
	 *
	 * @param	DoliDB				$db			Database handler
	 * @param	FactureFournisseur	$invoice	Draft being deleted
	 * @param	string				$provider	Access point whose flows are concerned, as the provider column stores it
	 * @return	int								Number of flows sent back, -1 on error
	 */
	public static function returnImportedFlowsOfDeletedDraft($db, $invoice, $provider)
	{
		global $conf, $langs;

		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php'; // @phpstan-ignore requireOnce.fileNotFound
		require_once DOL_DOCUMENT_ROOT.'/ecm/class/ecmfiles.class.php'; // @phpstan-ignore requireOnce.fileNotFound

		$sql = "SELECT rowid, flow_id FROM ".$db->prefix()."einvoicing_document";
		$sql .= " WHERE fk_element_type = 'invoice_supplier' AND fk_element_id = ".((int) $invoice->id);
		$sql .= " AND flow_type = 'SupplierInvoice' AND flow_direction = 'In'";
		$sql .= " AND provider = '".$db->escape((string) $provider)."'";
		$sql .= " AND entity = ".((int) $conf->entity);
		$resql = $db->query($sql);
		if (!$resql) {
			return -1;
		}
		$records = array();
		while ($obj = $db->fetch_object($resql)) {
			$records[] = $obj;
		}
		if (empty($records)) {
			return 0;
		}

		// The documents the import attached: its e-invoice and the Original kept beside it
		$invoicedir = $conf->fournisseur->facture->dir_output.'/'.get_exdir($invoice->id, 2, 0, 0, $invoice, 'invoice_supplier').dol_sanitizeFileName($invoice->ref);
		$imported = array();
		if (is_dir($invoicedir)) {
			foreach (dol_dir_list($invoicedir, 'files', 0, '', array('(\.meta|_preview.*\.png)$')) as $entry) {
				if (!preg_match('/_(einvoice|original)\.([a-z0-9]+)$/i', $entry['name'], $reg)) {
					continue;
				}
				$ecmfile = new EcmFiles($db);
				$relativepath = preg_replace('/^'.preg_quote(DOL_DATA_ROOT.'/', '/').'/', '', $invoicedir.'/'.$entry['name']);
				if ($ecmfile->fetch(0, '', $relativepath) <= 0 || ($ecmfile->gen_or_uploaded !== 'imported' && $ecmfile->description !== 'File imported by the einvoicing module')) {
					continue;
				}
				$imported[(strtolower($reg[1]) == 'einvoice' ? 'Converted' : 'Original')] = array('path' => $invoicedir.'/'.$entry['name'], 'ext' => strtolower($reg[2]));
			}
		}

		$langs->load('einvoicing@einvoicing');
		foreach ($records as $record) {
			$status = self::PROCESSING_DOCS_PENDING;	// Nothing to copy back: the next synchronization asks the access point
			$dir = self::flowStorageDir((string) $provider, (string) $record->flow_id);
			if (!empty($imported) && dol_mkdir($dir) >= 0) {
				$manifest = array();
				foreach ($imported as $docType => $file) {
					$name = $docType.'.'.$file['ext'];
					if (dol_copy($file['path'], $dir.'/'.$name) > 0) {
						$manifest[$docType] = array('status_code' => 200, 'file' => $name);
					}
				}
				if (!empty($manifest)) {
					file_put_contents($dir.'/manifest.json', json_encode($manifest));
					dolChmod($dir.'/manifest.json');
					$status = self::PROCESSING_TO_VALIDATE;
				}
			}
			$sql = "UPDATE ".$db->prefix()."einvoicing_document";
			$sql .= " SET processing_status = '".$db->escape($status)."'";
			$sql .= ", processing_message = '".$db->escape($langs->transnoentitiesnoconv('EInvoiceDraftDeleted', $invoice->ref))."'";
			$sql .= " WHERE rowid = ".((int) $record->rowid);
			if (!$db->query($sql)) {
				return -1;
			}
		}

		return count($records);
	}

	/**
	 * Put back among the invoices waiting a received invoice refused from the journal whose refusal the
	 * platform rejected: it was not refused, the vendor knows nothing of it.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$rowid		Row of the journal
	 * @param	string	$reason		What the platform answered
	 * @return	bool				True when the invoice waits again
	 */
	public static function reopenRejectedRefusal($db, $rowid, $reason)
	{
		global $langs;

		$langs->load('einvoicing@einvoicing');
		$message = $langs->transnoentitiesnoconv('EInvoiceRefusalRejected', trim((string) $reason) !== '' ? trim((string) $reason) : '-');
		$sql = "UPDATE ".$db->prefix()."einvoicing_document SET processing_status = '".$db->escape(self::PROCESSING_TO_VALIDATE)."'";
		$sql .= ", processing_message = '".$db->escape(dol_trunc(self::journalMessage($message), 65000, 'right', 'UTF-8', 1))."'";
		$sql .= " WHERE rowid = ".((int) $rowid)." AND processing_status = '".$db->escape(self::PROCESSING_REFUSED)."'";
		$resql = $db->query($sql);
		if (!$resql || $db->affected_rows($resql) != 1) {
			return false;
		}
		// Not refused: its credit note is not one to refuse (see SupplierInvoiceHelper::refusedJournalInvoice())
		$db->query("DELETE FROM ".$db->prefix()."einvoicing_extrafields WHERE element_type = '".$db->escape(self::JOURNAL_ELEMENT_TYPE)."' AND element_id = ".((int) $rowid)
			." AND name IN ('".$db->escape(self::EXTRAFIELD_REFUSED_REF)."', '".$db->escape(self::EXTRAFIELD_REFUSED_SIREN)."')");

		return true;
	}

	/**
	 * Remove the documents stored for a collected flow.
	 *
	 * @param	string	$provider	Access point, as stored in the provider column
	 * @param	string	$flowId		Flow identifier on the access point
	 * @return	void
	 */
	public static function deleteStoredFlowFiles($provider, $flowId)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

		$dir = self::flowStorageDir($provider, $flowId);
		if ($dir !== '' && is_dir($dir)) {
			dol_delete_dir_recursive($dir);
		}
	}

	/**
	 * Delete object in database
	 *
	 * @param	User		$user		User that deletes
	 * @param	int<0,1> 	$notrigger	0=launch triggers, 1=disable triggers
	 * @return	int<-1,1>				Return integer <0 if KO, >0 if OK
	 */
	public function delete(User $user, $notrigger = 0)
	{
		global $langs;

		if ($this->isKeptForRecord()) {
			$langs->load('einvoicing@einvoicing');
			$this->error = $langs->transnoentitiesnoconv('EInvoiceFlowKeptForRecord');
			$this->errors[] = $this->error;
			return -1;
		}
		$result = $this->deleteCommon($user, $notrigger);
		if ($result > 0) {
			self::deleteStoredFlowFiles((string) $this->provider, (string) $this->flow_id);
		}

		return $result;
		//return $this->deleteCommon($user, $notrigger, 1);
	}

	/**
	 * Import a received document again, from the access point, into the draft it was booked on.
	 *
	 * The draft is rebuilt in place: its lines and the files the previous import attached are replaced,
	 * its header is read again - vendor included, the reason this exists: fix the third party data, then
	 * import again. It keeps its id and reference, and with them the files attached by hand, the events,
	 * the contacts, the notes and the lifecycle statuses. A validated invoice is refused, it is an
	 * accounting record. With no invoice left, the document is imported as a new one.
	 * A received lifecycle status (SupplierInvoiceLC) not attached to any invoice is processed again,
	 * so it is attached and recorded on the supplier invoice it refers to, if found now.
	 *
	 * @param	User				$user		User asking for the import
	 * @return	array{res:int,message:string}	res > 0 is the id of the supplier invoice
	 */
	public function reimport(User $user)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
		require_once __DIR__.'/providers/PDPProviderManager.class.php';
		require_once __DIR__.'/protocols/AbstractProtocol.class.php';

		$langs->load('einvoicing@einvoicing');

		if ($this->flow_direction !== 'In' || $this->fk_element_type !== 'invoice_supplier') {
			return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportNotAReceivedInvoice'));
		}
		if (empty($this->flow_id)) {
			return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportNoFlowId'));
		}

		$providerManager = new PDPProviderManager($this->db);
		$provider = $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
		if (empty($provider)) {
			return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportNoProvider'));
		}

		// A lifecycle status already attached to an invoice has been applied: nothing to do again.
		$isLifecycleStatus = ($this->flow_type === 'SupplierInvoiceLC');
		if ($isLifecycleStatus && (int) $this->fk_element_id > 0) {
			return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportLifecycleAlreadyApplied'));
		}

		// The draft this document was booked on, if it is still there: the import rebuilds it.
		$draftId = 0;
		if (!$isLifecycleStatus && (int) $this->fk_element_id > 0) {
			$draft = new FactureFournisseur($this->db);
			if ($draft->fetch((int) $this->fk_element_id) > 0) {
				if ((int) $draft->status !== FactureFournisseur::STATUS_DRAFT) {
					return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportInvoiceIsNotADraft', $draft->ref));
				}
				$draftId = (int) $draft->id;
			}
		}

		AbstractProtocol::$rebuildSupplierInvoiceId = $draftId;
		try {
			$res = $provider->syncFlow($this->flow_id);
		} finally {
			AbstractProtocol::$rebuildSupplierInvoiceId = 0;
		}
		// A lifecycle status still not attached (res=0) has been stored again anyway: take that record
		// over below so this line is refreshed instead of duplicated, then report the failure.
		$lifecycleNotAttached = ($isLifecycleStatus && isset($res['res']) && $res['res'] == 0);
		if (!$lifecycleNotAttached && (!isset($res['res']) || $res['res'] <= 0)) {
			return array('res' => -1, 'message' => (string) ($res['message'] ?? ''));
		}

		// The import writes onto the record of its flow (see AbstractPDPProvider::storeProcessedDocument()),
		// which is this line. A record written beside it comes from a provider or a version that still
		// creates one per import, and is moved onto this line below.
		$importedRecord = $this->fetchRecordWrittenByImport();
		if (!($importedRecord instanceof Document)) {
			$this->fetch($this->id);
			if ($lifecycleNotAttached) {
				return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportLifecycleNotAttached').' '.(string) ($res['message'] ?? ''));
			}
			$invoiceId = (int) $this->fk_element_id;

			return array('res' => ($invoiceId > 0 ? $invoiceId : ($draftId > 0 ? $draftId : 1)), 'message' => (string) ($res['message'] ?? ''));
		}

		// The invoice the import has just booked the document on, to send the user straight to it.
		$invoiceId = (int) $importedRecord->fk_element_id;

		// Move that record onto this line, so the flow keeps the line it already had in the list
		// instead of losing it for a new one describing the same flow.
		if ($this->adoptRecordWrittenByImport($importedRecord, $user) < 0) {
			dol_syslog(__METHOD__.' imported flow '.$this->flow_id.' again but could not move record '.$importedRecord->id.' onto record '.$this->id.': '.$this->error, LOG_WARNING);
		}

		if ($lifecycleNotAttached) {
			return array('res' => -1, 'message' => $langs->trans('EInvoiceReimportLifecycleNotAttached').' '.(string) ($res['message'] ?? ''));
		}

		return array('res' => ($invoiceId > 0 ? $invoiceId : 1), 'message' => (string) ($res['message'] ?? ''));
	}

	/**
	 * Find the record an import has just written for this flow, that is the most recent record of the
	 * same flow other than this one.
	 *
	 * @return	?Document		The record, null when the import wrote none
	 */
	private function fetchRecordWrittenByImport()
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE flow_id = '".$this->db->escape($this->flow_id)."'";
		$sql .= " AND fk_element_type = 'invoice_supplier'";
		$sql .= " AND entity IN (".getEntity($this->element).")";
		$sql .= " AND rowid <> ".((int) $this->id);
		$sql .= " ORDER BY rowid DESC LIMIT 1";

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);

			return null;
		}

		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (empty($obj)) {
			return null;
		}

		$record = new Document($this->db);
		if ($record->fetch((int) $obj->rowid) <= 0) {
			return null;
		}

		return $record;
	}

	/**
	 * Take over what an import has just written for this flow, and remove the record it wrote.
	 *
	 * Everything the access point said about the flow is taken, including the invoice it has just been
	 * booked on; what belongs to this line as a line - its id, its entity, and who created it when -
	 * is kept, which is the whole point: the flow keeps its place in the list.
	 *
	 * @param	Document	$record		Record written by the import, deleted once its content is taken
	 * @param	User		$user		User asking for the import
	 * @return	int<-1,1>				1 when the record has been taken over, -1 on error
	 */
	private function adoptRecordWrittenByImport(Document $record, User $user)
	{
		// The identity of the line, as opposed to what it says about the flow.
		$ownfields = array('rowid', 'entity', 'date_creation', 'tms', 'fk_user_creat', 'fk_user_modif');

		$this->db->begin();

		foreach (array_keys($this->fields) as $field) {
			if (in_array($field, $ownfields)) {
				continue;
			}
			$this->$field = $record->$field;
		}
		$this->fk_user_modif = $user->id;

		if ($this->update($user) <= 0) {
			$this->db->rollback();

			return -1;
		}

		// The trigger refuses the deletion of a flow linked to a supplier invoice that exists, which is
		// exactly what this record is: it is not deleted here as a flow the user gives up on, it is the
		// same flow, on the line above. Its content has just been written there, so nothing is lost.
		if ($record->delete($user, 1) <= 0) {
			$this->error = $record->error ? $record->error : implode(', ', (array) $record->errors);
			$this->db->rollback();

			return -1;
		}

		$this->db->commit();

		return 1;
	}

	/**
	 *  Delete a line of object in database
	 *
	 *	@param	User		$user		User that delete
	 *  @param	int			$idline		Id of line to delete
	 *  @param	int<0,1>	$notrigger	0=launch triggers after, 1=disable triggers
	 *  @return	int<-2,1>				>0 if OK, <0 if KO
	 */
	public function deleteLine(User $user, $idline, $notrigger = 0)
	{
		if ($this->status < 0) {
			$this->error = 'ErrorDeleteLineNotAllowedByObjectStatus';
			return -2;
		}

		return $this->deleteLineCommon($user, $idline, $notrigger);
	}


	/**
	 *	Validate object
	 *
	 *	@param	User		$user		User making status change
	 *  @param	int<0,1>	$notrigger	1=Does not execute triggers, 0= execute triggers
	 *	@return	int<-1,1>				Return integer <=0 if OK, 0=Nothing done, >0 if KO
	 */
	public function validate($user, $notrigger = 0)
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

		$error = 0;

		// Protection
		if ($this->status == self::STATUS_VALIDATED) {
			dol_syslog(get_class($this)."::validate action abandoned: already validated", LOG_WARNING);
			return 0;
		}

		$now = dol_now();

		$this->db->begin();

		// The object has no ref column and the module ships no numbering model: fetchCommon() fills
		// $this->ref with the row id, and the reference the user sees is tracking_idref.
		$num = (string) $this->ref;
		$this->newref = $num;

		if (!empty($num)) {
			// Validate
			$sql = "UPDATE ".$this->db->prefix().$this->table_element;
			$sql .= " SET ";
			if (!empty($this->fields['ref'])) {
				$sql .= " ref = '".$this->db->escape($num)."',";
			}
			$sql .= " status = ".self::STATUS_VALIDATED;
			if (!empty($this->fields['date_validation'])) {
				$sql .= ", date_validation = '".$this->db->idate($now)."'";
			}
			if (!empty($this->fields['fk_user_valid'])) {
				$sql .= ", fk_user_valid = ".((int) $user->id);
			}
			$sql .= " WHERE rowid = ".((int) $this->id);

			dol_syslog(get_class($this)."::validate()", LOG_DEBUG);
			$resql = $this->db->query($sql);
			if (!$resql) {
				dol_print_error($this->db);
				$this->error = $this->db->lasterror();
				$error++;
			}

			if (!$error && !$notrigger) {
				// Call trigger
				$result = $this->call_trigger($this->TRIGGER_PREFIX.'_VALIDATE', $user);
				if ($result < 0) {
					$error++;
				}
				// End call triggers
			}
		}

		if (!$error) {
			$this->oldref = $this->ref;

			// Rename directory if dir was a temporary ref
			if (preg_match('/^[\(]?PROV/i', $this->ref)) {
				// Now we rename also files into index
				$sql = 'UPDATE '.$this->db->prefix()."ecm_files set filename = CONCAT('".$this->db->escape($this->newref)."', SUBSTR(filename, ".(strlen($this->ref) + 1).")), filepath = 'document/".$this->db->escape($this->newref)."'";
				$sql .= " WHERE filename LIKE '".$this->db->escape($this->ref)."%' AND filepath = 'document/".$this->db->escape($this->ref)."' and entity = ".((int) $conf->entity);
				$resql = $this->db->query($sql);
				if (!$resql) {
					$error++;
					$this->error = $this->db->lasterror();
				}
				$sql = 'UPDATE '.$this->db->prefix()."ecm_files set filepath = 'document/".$this->db->escape($this->newref)."'";
				$sql .= " WHERE filepath = 'document/".$this->db->escape($this->ref)."' and entity = ".((int) $conf->entity);
				$resql = $this->db->query($sql);
				if (!$resql) {
					$error++;
					$this->error = $this->db->lasterror();
				}

				// We rename directory ($this->ref = old ref, $num = new ref) in order not to lose the attachments
				$oldref = dol_sanitizeFileName($this->ref);
				$newref = dol_sanitizeFileName($num);
				$dirsource = $conf->einvoicing->dir_output.'/document/'.$oldref;
				$dirdest = $conf->einvoicing->dir_output.'/document/'.$newref;
				if (!$error && file_exists($dirsource)) {
					dol_syslog(get_class($this)."::validate() rename dir ".$dirsource." into ".$dirdest);

					if (@rename($dirsource, $dirdest)) {
						dol_syslog("Rename ok");
						// Rename docs starting with $oldref with $newref
						$listoffiles = dol_dir_list($conf->einvoicing->dir_output.'/document/'.$newref, 'files', 1, '^'.preg_quote($oldref, '/'));
						foreach ($listoffiles as $fileentry) {
							$dirsource = $fileentry['name'];
							$dirdest = preg_replace('/^'.preg_quote($oldref, '/').'/', $newref, $dirsource);
							$dirsource = $fileentry['path'].'/'.$dirsource;
							$dirdest = $fileentry['path'].'/'.$dirdest;
							@rename($dirsource, $dirdest);
						}
					}
				}
			}
		}

		// Set new ref and current status
		if (!$error) {
			$this->ref = $num;
			$this->status = self::STATUS_VALIDATED;
		}

		if (!$error) {
			$this->db->commit();
			return 1;
		} else {
			$this->db->rollback();
			return -1;
		}
	}


	/**
	 *	Set draft status
	 *
	 *	@param	User		$user		Object user that modify
	 *  @param	int<0,1>	$notrigger	1=Does not execute triggers, 0=Execute triggers
	 *	@return	int<0,1>				Return integer <0 if KO, >0 if OK
	 */
	public function setDraft($user, $notrigger = 0)
	{
		// Protection
		if ($this->status <= self::STATUS_DRAFT) {
			return 0;
		}

		return $this->setStatusCommon($user, self::STATUS_DRAFT, $notrigger, $this->TRIGGER_PREFIX.'_UNVALIDATE');
	}

	/**
	 *	Set cancel status
	 *
	 *	@param	User		$user		Object user that modify
	 *  @param	int<0,1>	$notrigger	1=Does not execute triggers, 0=Execute triggers
	 *	@return	int<-1,1>				Return integer <0 if KO, 0=Nothing done, >0 if OK
	 */
	public function cancel($user, $notrigger = 0)
	{
		// Protection
		if ($this->status != self::STATUS_VALIDATED) {
			return 0;
		}

		return $this->setStatusCommon($user, self::STATUS_CANCELED, $notrigger, $this->TRIGGER_PREFIX.'_CANCEL');
	}

	/**
	 *	Set back to validated status
	 *
	 *	@param	User		$user			Object user that modify
	 *  @param	int<0,1>	$notrigger		1=Does not execute triggers, 0=Execute triggers
	 *	@return	int<-1,1>					Return integer <0 if KO, 0=Nothing done, >0 if OK
	 */
	public function reopen($user, $notrigger = 0)
	{
		// Protection
		if ($this->status == self::STATUS_VALIDATED) {
			return 0;
		}

		return $this->setStatusCommon($user, self::STATUS_VALIDATED, $notrigger, $this->TRIGGER_PREFIX.'_REOPEN');
	}

	/**
	 * getTooltipContentArray
	 *
	 * @param	array<string,string> 	$params 	Params to construct tooltip data
	 * @since 	v18
	 * @return	array{optimize?:string,picto?:string,ref?:string}
	 */
	public function getTooltipContentArray($params)
	{
		global $langs;

		$datas = [];

		if (getDolGlobalInt('MAIN_OPTIMIZEFORTEXTBROWSER')) {
			return ['optimize' => $langs->trans("ShowDocument")];
		}
		$datas['picto'] = img_picto('', $this->picto).' <u>'.$langs->trans("Document").'</u>';
		if (isset($this->status)) {
			$datas['picto'] .= ' '.$this->getLibStatut(5);
		}
		if (property_exists($this, 'ref')) {
			$datas['ref'] = '<br><b>'.$langs->trans('Ref').':</b> '.$this->ref;
		}
		if (property_exists($this, 'label')) {
			$datas['ref'] = '<br>'.$langs->trans('Label').':</b> '.$this->label;
		}

		return $datas;
	}

	/**
	 *  Return a link to the object card (with optionally the picto)
	 *
	 *  @param	int     $withpicto                  Include picto in link (0=No picto, 1=Include picto into link, 2=Only picto)
	 *  @param	string  $option                     On what the link point to ('nolink', ...)
	 *  @param	int     $notooltip                  1=Disable tooltip
	 *  @param	string  $morecss                    Add more css on link
	 *  @param	int     $save_lastsearch_value      -1=Auto, 0=No save of lastsearch_values when clicking, 1=Save lastsearch_values whenclicking
	 *  @return	string                              String with URL
	 */
	public function getNomUrl($withpicto = 0, $option = '', $notooltip = 0, $morecss = '', $save_lastsearch_value = -1)
	{
		global $conf, $langs, $hookmanager;

		if (!empty($conf->dol_no_mouse_hover)) {
			$notooltip = 1; // Force disable tooltips
		}

		$result = '';
		$params = [
			'id' => (string) $this->id,
			'objecttype' => $this->element.($this->module ? '@'.$this->module : ''),
			'option' => $option,
		];
		$classfortooltip = 'classfortooltip';
		$dataparams = '';
		if (getDolGlobalInt('MAIN_ENABLE_AJAX_TOOLTIP')) {
			$classfortooltip = 'classforajaxtooltip';
			$dataparams = ' data-params="'.dol_escape_htmltag(json_encode($params)).'"';
			$label = '';
		} else {
			$label = implode($this->getTooltipContentArray($params));
		}

		$baseurl = dol_buildpath('/einvoicing/document_card.php', 1);
		$query = ['id' => $this->id];
		if ($option !== 'nolink') {
			// Add param to save lastsearch_values or not
			$add_save_lastsearch_values = ($save_lastsearch_value == 1 ? 1 : 0);
			if ($save_lastsearch_value == -1 && isset($_SERVER["PHP_SELF"]) && preg_match('/list\.php/', $_SERVER["PHP_SELF"])) {
				$add_save_lastsearch_values = 1;
			}
			if ($add_save_lastsearch_values) {
				$query = array_merge($query, ['save_lastsearch_values' => 1]);
			}
		}
		$url = $baseurl . '?' . http_build_query($query);

		$linkclose = '';
		if (empty($notooltip)) {
			if (getDolGlobalInt('MAIN_OPTIMIZEFORTEXTBROWSER')) {
				$label = $langs->trans("ShowDocument");
				$linkclose .= ' alt="'.dolPrintHTMLForAttribute($label).'"';
			}
			$linkclose .= ($label ? ' title="'.dolPrintHTMLForAttribute($label).'"' : ' title="tocomplete"');
			$linkclose .= $dataparams.' class="'.$classfortooltip.($morecss ? ' '.$morecss : '').'"';
		} else {
			$linkclose = ($morecss ? ' class="'.$morecss.'"' : '');
		}

		if ($option == 'nolink') {
			$linkstart = '<span';
		} else {
			$linkstart = '<a href="'.$url.'"';
		}
		$linkstart .= $linkclose.'>';
		if ($option == 'nolink') {
			$linkend = '</span>';
		} else {
			$linkend = '</a>';
		}

		$result .= $linkstart;

		if (empty($this->showphoto_on_popup)) {
			if ($withpicto) {
				$result .= img_object(($notooltip ? '' : $label), ($this->picto ? $this->picto : 'generic'), (($withpicto != 2) ? 'class="paddingright"' : ''), 0, 0, $notooltip ? 0 : 1);
			}
		} else {
			if ($withpicto) {
				require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

				list($class, $module) = explode('@', $this->picto);
				$upload_dir = $conf->$module->multidir_output[$conf->entity]."/$class/".dol_sanitizeFileName($this->ref);
				$filearray = dol_dir_list($upload_dir, "files");
				$filename = $filearray[0]['name'];
				if (!empty($filename)) {
					$pospoint = strpos($filearray[0]['name'], '.');

					$pathtophoto = $class.'/'.$this->ref.'/thumbs/'.substr($filename, 0, $pospoint).'_mini'.substr($filename, $pospoint);
					if (!getDolGlobalString(strtoupper($module.'_'.$class).'_FORMATLISTPHOTOSASUSERS')) {
						$result .= '<div class="floatleft inline-block valignmiddle divphotoref"><div class="photoref"><img class="photo'.$module.'" alt="No photo" border="0" src="'.DOL_URL_ROOT.'/viewimage.php?modulepart='.$module.'&entity='.$conf->entity.'&file='.urlencode($pathtophoto).'"></div></div>';
					} else {
						$result .= '<div class="floatleft inline-block valignmiddle divphotoref"><img class="photouserphoto userphoto" alt="No photo" border="0" src="'.DOL_URL_ROOT.'/viewimage.php?modulepart='.$module.'&entity='.$conf->entity.'&file='.urlencode($pathtophoto).'"></div>';
					}

					$result .= '</div>';
				} else {
					$result .= img_object(($notooltip ? '' : $label), ($this->picto ? $this->picto : 'generic'), ($notooltip ? (($withpicto != 2) ? 'class="paddingright"' : '') : 'class="'.(($withpicto != 2) ? 'paddingright ' : '').'"'), 0, 0, $notooltip ? 0 : 1);
				}
			}
		}

		if ($withpicto != 2) {
			$result .= $this->ref;
		}

		$result .= $linkend;
		//if ($withpicto != 2) $result.=(($addlabel && $this->label) ? $sep . dol_trunc($this->label, ($addlabel > 1 ? $addlabel : 0)) : '');

		global $action, $hookmanager;
		$hookmanager->initHooks(array($this->element.'dao'));
		$parameters = array('id' => $this->id, 'getnomurl' => &$result);
		$reshook = $hookmanager->executeHooks('getNomUrl', $parameters, $this, $action); // Note that $action and $object may have been modified by some hooks
		if ($reshook > 0) {
			$result = $hookmanager->resPrint;
		} else {
			$result .= $hookmanager->resPrint;
		}

		return $result;
	}

	/**
	 * Return a link to the card of the Dolibarr object the flow was exchanged for.
	 *
	 * tracking_idref only holds the reference as it was when the flow was exchanged, so an invoice sent while
	 * still a draft keeps its "(PROV552)" there for good. The link is built from fk_element_type/fk_element_id,
	 * which follow the object through its renaming, and the stored text is only the fallback label.
	 *
	 * @param	int		$withvendorref	1=Add the vendor reference of a supplier invoice on a second line
	 * @return	string					Link to the object card, or the stored reference when there is no object to link
	 */
	public function getElementNomUrl($withvendorref = 0)
	{
		$out = dol_escape_htmltag((string) $this->tracking_idref);

		if (empty($this->fk_element_type) || empty($this->fk_element_id)) {
			return $out;
		}

		// The core ships install/inc.php, which defines DOL_DOCUMENT_ROOT as '..'; PHPStan
		// resolves the constant against it and looks for the file next to the module.
		if ($this->fk_element_type === 'facture') {
			// @phpstan-ignore requireOnce.fileNotFound
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$linkedobject = new Facture($this->db);
		} elseif ($this->fk_element_type === 'invoice_supplier') {
			// @phpstan-ignore requireOnce.fileNotFound
			require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
			$linkedobject = new FactureFournisseur($this->db);
		} else {
			return $out;
		}

		if ($linkedobject->fetch((int) $this->fk_element_id) <= 0) {
			return $out;
		}

		$out = $linkedobject->getNomUrl(1);

		if ($withvendorref && $linkedobject instanceof FactureFournisseur && !empty($linkedobject->ref_supplier)) {
			$out = '<div class="tdoverflowmax200 inline-block lineheightsmall">'.$out;
			// The vendor reference is a field of the received document, escaped like the rest of it.
			$out .= '<br><span class="spantitle small">'.dol_escape_htmltag($linkedobject->ref_supplier).'</span>';
			$out .= '</div>';
		}

		return $out;
	}

	/**
	 * Return HTML string to show a field into a page, overridden to link the reference of the object to its card
	 *
	 * @param	array<string,mixed>	$val			Array of properties of field to show
	 * @param	string				$key			Key of attribute
	 * @param	string				$value			Preselected value to show
	 * @param	string				$moreparam		To add more parameters on html tag
	 * @param	string				$keysuffix		Prefix string to add into name and id of field
	 * @param	string				$keyprefix		Suffix string to add into name and id of field
	 * @param	mixed				$morecss		Value for CSS to use (Old usage: May also be a numeric to define a size)
	 * @return	string
	 */
	public function showOutputField($val, $key, $value, $moreparam = '', $keysuffix = '', $keyprefix = '', $morecss = '')
	{
		if ($key === 'tracking_idref') {
			return $this->getElementNomUrl();
		}
		// These fields store text read from a received e-invoice or answered by the access point (flow
		// identifiers, lifecycle and acknowledgement data, messages of the processing, the recap the list
		// page builds from them): keep only the plain line and bold tags, escape the rest, so a row stored
		// before the source escaping was added is rendered inert as well. The core prints as is a value
		// that looks like HTML.
		if (in_array($key, array('recap', 'cdar_lifecycle_label', 'cdar_reason_desc', 'cdar_reason_detail', 'ack_status', 'ack_reason_code', 'ack_info',
			'flow_id', 'call_id', 'provider', 'flow_type', 'flow_direction', 'flow_syntax', 'flow_profile', 'processing_rule', 'fk_element_type',
			'cdar_lifecycle_code', 'cdar_reason_code', 'response_for_debug', 'processing_status', 'processing_message'), true)) {
			$value = einvoicingSafeMessageHtml((string) $value);
		}

		return parent::showOutputField($val, $key, $value, $moreparam, $keysuffix, $keyprefix, $morecss);
	}

	/**
	 *	Return a thumb for kanban views
	 *
	 *	@param	string	    			$option		Where point the link (0=> main card, 1,2 => shipment, 'nolink'=>No link)
	 *  @param	?array<string,mixed>	$arraydata	Array of data
	 *  @return	string								HTML Code for Kanban thumb.
	 */
	public function getKanbanView($option = '', $arraydata = null)
	{
		global $conf, $langs;

		$selected = (empty($arraydata['selected']) ? 0 : $arraydata['selected']);

		$return = '<div class="box-flex-item box-flex-grow-zero">';
		$return .= '<div class="info-box info-box-sm">';
		$return .= '<span class="info-box-icon bg-infobox-action">';
		$return .= img_picto('', $this->picto);
		$return .= '</span>';
		$return .= '<div class="info-box-content">';
		$return .= '<span class="info-box-ref inline-block tdoverflowmax150 valignmiddle">'.(method_exists($this, 'getNomUrl') ? $this->getNomUrl() : $this->ref).'</span>';
		if ($selected >= 0) {
			$return .= '<input id="cb'.$this->id.'" class="flat checkforselect fright" type="checkbox" name="toselect[]" value="'.$this->id.'"'.($selected ? ' checked="checked"' : '').'>';
		}
		if (property_exists($this, 'label')) {
			$return .= ' <div class="inline-block opacitymedium valignmiddle tdoverflowmax100">'.$this->label.'</div>';
		}
		if (property_exists($this, 'thirdparty') && is_object($this->thirdparty)) {
			$return .= '<br><div class="info-box-ref tdoverflowmax150">'.$this->thirdparty->getNomUrl(1).'</div>';
		}
		if (property_exists($this, 'amount')) {
			$return .= '<br>';
			$return .= '<span class="info-box-label amount">'.price($this->amount, 0, $langs, 1, -1, -1, $conf->currency).'</span>'; // @phan-suppress-current-line PhanUndeclaredProperty
		}
		if (method_exists($this, 'getLibStatut')) {
			$return .= '<br><div class="info-box-status">'.$this->getLibStatut(3).'</div>';
		}
		$return .= '</div>';
		$return .= '</div>';
		$return .= '</div>';

		return $return;
	}

	/**
	 *  Return the label of the status
	 *
	 *  @param	int<0,6>	$mode          0=long label, 1=short label, 2=Picto + short label, 3=Picto, 4=Picto + long label, 5=Short label + Picto, 6=Long label + Picto
	 *  @return	string 			       Label of status
	 */
	public function getLabelStatus($mode = 0)
	{
		return $this->LibStatut($this->status, $mode);
	}

	/**
	 *  Return the label of the status
	 *
	 *  @param	int<0,6>	$mode	0=long label, 1=short label, 2=Picto + short label, 3=Picto, 4=Picto + long label, 5=Short label + Picto, 6=Long label + Picto
	 *  @return	string				Label of status
	 */
	public function getLibStatut($mode = 0)
	{
		return $this->LibStatut($this->status, $mode);
	}

	// phpcs:disable PEAR.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
	/**
	 *  Return the label of a given status
	 *
	 *  @param	int			$status		Id status
	 *  @param	int<0,6>	$mode		0=long label, 1=short label, 2=Picto + short label, 3=Picto, 4=Picto + long label, 5=Short label + Picto, 6=Long label + Picto
	 *  @return	string					Label of status
	 */
	public function LibStatut($status, $mode = 0)
	{
		// phpcs:enable
		if (is_null($status)) {
			return '';
		}

		$paramsBadge = array('badgeParams' => array('attr' => array(
			'data-status-element' => $this->element,
			'data-status' => (int) $status
		)));


		if (empty($this->labelStatus) || empty($this->labelStatusShort)) {
			global $langs;
			//$langs->load("einvoicing@einvoicing");
			$this->labelStatus[self::STATUS_DRAFT] = $langs->transnoentitiesnoconv('Draft');
			$this->labelStatus[self::STATUS_VALIDATED] = $langs->transnoentitiesnoconv('Enabled');
			$this->labelStatus[self::STATUS_CANCELED] = $langs->transnoentitiesnoconv('Disabled');
			$this->labelStatusShort[self::STATUS_DRAFT] = $langs->transnoentitiesnoconv('Draft');
			$this->labelStatusShort[self::STATUS_VALIDATED] = $langs->transnoentitiesnoconv('Enabled');
			$this->labelStatusShort[self::STATUS_CANCELED] = $langs->transnoentitiesnoconv('Disabled');
		}

		$statusType = 'status'.$status;
		//if ($status == self::STATUS_VALIDATED) $statusType = 'status1';
		if ($status == self::STATUS_CANCELED) {
			$statusType = 'status6';
		}

		return dolGetStatus($this->labelStatus[$status], $this->labelStatusShort[$status], '', $statusType, $mode, '', $paramsBadge);
	}

	/**
	 *	Load the info information in the object
	 *
	 *	@param	int		$id       Id of object
	 *	@return	void
	 */
	public function info($id)
	{
		$sql = "SELECT t.rowid, t.date_creation as datec";
		if (!empty($this->isextrafieldmanaged) && $this->isextrafieldmanaged == 1) {
			$sql .= ", GREATEST(t.tms, te.tms) as datem";
		} else {
			$sql .= ", t.tms as datem";
		}
		if (!empty($this->fields['date_validation'])) {
			$sql .= ", t.date_validation as datev";
		}
		if (!empty($this->fields['fk_user_creat'])) {
			$sql .= ", t.fk_user_creat";
		}
		if (!empty($this->fields['fk_user_modif'])) {
			$sql .= ", t.fk_user_modif";
		}
		if (!empty($this->fields['fk_user_valid'])) {
			$sql .= ", t.fk_user_valid";
		}
		$sql .= " FROM ".$this->db->prefix().$this->table_element." as t";
		if (!empty($this->isextrafieldmanaged) && $this->isextrafieldmanaged == 1) {
			$sql .= " LEFT JOIN ".$this->db->prefix().$this->table_element."_extrafields as te ON te.fk_object = t.rowid";
		}
		$sql .= " WHERE t.rowid = ".((int) $id);

		$result = $this->db->query($sql);
		if ($result) {
			if ($this->db->num_rows($result)) {
				$obj = $this->db->fetch_object($result);

				$this->id = $obj->rowid;

				if (!empty($this->fields['fk_user_creat'])) {
					$this->user_creation_id = $obj->fk_user_creat;
				}
				if (!empty($this->fields['fk_user_modif'])) {
					$this->user_modification_id = $obj->fk_user_modif;
				}
				if (!empty($this->fields['fk_user_valid'])) {
					$this->user_validation_id = $obj->fk_user_valid;
				}
				$this->date_creation = $this->db->jdate($obj->datec);
				$this->date_modification = empty($obj->datem) ? '' : $this->db->jdate($obj->datem);
				if (!empty($obj->datev)) {
					$this->date_validation = empty($obj->datev) ? '' : $this->db->jdate($obj->datev);
				}
			}

			$this->db->free($result);
		} else {
			dol_print_error($this->db);
		}
	}

	/**
	 * Initialize object with example values
	 * Id must be 0 if object instance is a specimen
	 *
	 * @return	int
	 */
	public function initAsSpecimen()
	{
		// Set here init that are not commonf fields
		// $this->property1 = ...
		// $this->property2 = ...

		return $this->initAsSpecimenCommon();
	}

	/**
	 * 	Create an array of lines
	 *
	 * 	@return	CommonObjectLine[]|int		array of lines if OK, <0 if KO
	 */
	public function getLinesArray()
	{
		$this->lines = array();

		$objectline = new DocumentLine($this->db);
		$result = $objectline->fetchAll('ASC', 'position', 0, 0, '(fk_document:=:'.((int) $this->id).')');

		if (is_numeric($result)) {
			$this->setErrorsFromObject($objectline);
			return $result;
		} else {
			$this->lines = $result;
			return $this->lines;
		}
	}

	/**
	 *  Create a document onto disk according to template module.
	 *
	 *  @param	string		$modele			Force template to use ('' to not force)
	 *  @param	Translate	$outputlangs	object lang a utiliser pour traduction
	 *  @param	int<0,1>	$hidedetails    Hide details of lines
	 *  @param	int<0,1>	$hidedesc       Hide description
	 *  @param	int<0,1>	$hideref        Hide ref
	 *  @param	?array<string,string>  $moreparams     Array to provide more information
	 *  @return	int         				0 if KO, 1 if OK
	 */
	public function generateDocument($modele, $outputlangs, $hidedetails = 0, $hidedesc = 0, $hideref = 0, $moreparams = null)
	{
		global $langs;

		$result = 0;
		$includedocgeneration = 0;

		$langs->load("einvoicing@einvoicing");

		if (!dol_strlen($modele)) {
			if (!empty($this->model_pdf)) {
				$modele = $this->model_pdf;
			} else {
				$modele = getDolGlobalString('MYOBJECT_ADDON_PDF', 'standard_document');
			}
		}

		$modelpath = "core/modules/einvoicing/doc/";

		if ($includedocgeneration && !empty($modele)) {
			$result = $this->commonGenerateDocument($modelpath, $modele, $outputlangs, $hidedetails, $hidedesc, $hideref, $moreparams);
		}

		return $result;
	}

	/**
	 * Return validation test result for a field.
	 * Need MAIN_ACTIVATE_VALIDATION_RESULT to be called.
	 *
	 * @param   array<string,array{type:string,label:string,enabled:int<0,2>|string,position:int,notnull?:int,visible:int<-2,5>|string,noteditable?:int<0,1>,default?:int<0,1>|string,index?:int,foreignkey?:string,searchall?:int<0,1>,isameasure?:int<0,1>,css?:string,csslist?:string,help?:string,showoncombobox?:int<0,2>,disabled?:int<0,1>,arrayofkeyval?:array<int|string,string>,comment?:string,validate?:int<0,1>}>  $fields Array of properties of field to show
	 * @param	string  $fieldKey            Key of attribute
	 * @param	string  $fieldValue          value of attribute
	 * @return	bool 						Return false if fail, true on success, set $this->error for error message
	 */
	public function validateField($fields, $fieldKey, $fieldValue)
	{
		// Add your own validation rules here.
		// ...

		return parent::validateField($fields, $fieldKey, $fieldValue);
	}


	/**
	 * Action executed by scheduler. This is the only cron job of the module, declared by
	 * modEInvoicing::$cronjobs. It takes no parameter from the 'Parameters' setup field.
	 *
	 * @return	int			0 if OK, <>0 if KO (this function is used also by cron so only 0 is OK)
	 */
	public function cronSyncFlows()
	{
		global $conf, $langs;

		$error = 0;
		$this->output = '';

		dol_syslog(__METHOD__." start", LOG_INFO);

		// A slave entity using the master setup does not import: flows are retrieved by the master entity only,
		// as document_list.php already enforces for the manual sync. The job exists in every entity where the
		// module is enabled, so on a slave it ends as a success that did nothing instead of syncing with the
		// master token into the slave entity.
		$masterentity = getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP");
		if ($masterentity && $conf->entity != $masterentity) {
			$langs->load('einvoicing@einvoicing');
			$this->output = $langs->trans("EInvoicingImportManagedByMasterSetup", $masterentity);

			dol_syslog(__METHOD__." skipped, entity is a slave of entity ".$masterentity, LOG_INFO);
			return 0;
		}

		// Run from the scheduler, nothing has loaded the provider classes yet: the cron runner only
		// includes this class file. Without this the job dies on "Class PDPProviderManager not found",
		// a fatal the scheduler reports as a plain failed job.
		require_once __DIR__ . '/providers/PDPProviderManager.class.php';

		// Generation-only mode: nothing is ever sent or received, so the sync job must not reach the
		// network even if a real provider is still selected in EINVOICING_PDP.
		if (getDolGlobalString('EINVOICING_PDP') && !getDolGlobalString('EINVOICING_ONLY_GENERATE')) {
			$providerManager = new PDPProviderManager($this->db);
			$provider = $providerManager->getProvider(getDolGlobalString('EINVOICING_PDP'));
		}

		if (isset($provider)) {
			// A flow postponed on one run (nothing stored for it) is only re-listed by a later run if the
			// cursor still reaches back to it - a margin, applied here since the manual sync of
			// document_list.php can already be re-run with a hand-picked date, the cron cannot. The flows
			// it re-lists that are already stored are cheaply discarded by the alreadyProcessedFlowIds
			// pre-check in syncFlows(), which queries only the flowIds of the current listing.
			$syncFromDate = $provider->getLastSyncDate(getDolGlobalInt('EINVOICING_SYNC_MARGIN_TIME_HOURS'));
			$maxflows = self::getCronSyncBatchSize();

			// Sync all flows
			$sync_result = $provider->syncFlows($syncFromDate, $maxflows);

			if (!empty($sync_result['messages'])) {
				$this->output = implode('<br>', $sync_result['messages']);
			}

			if ($sync_result['res'] <= 0) {
				$error++;
				// The scheduler builds what it shows from $this->error and $this->errors, never from
				// $this->output. Leaving both empty is what turns a precise cause into the bare
				// "Unknown error" the job card ends up displaying.
				if (!empty($sync_result['actions'])) {
					// A business error already carries a message written for a human, and the technical
					// line with it, inside the tooltip its picto opens on the card. Handing the transcript
					// to the scheduler as well would print that same line a second time and in clear,
					// under the very action the operator is being asked to carry out. What is missing here
					// is a cause, not a copy of one: give the sentence that closes the list, and stop
					// writing it above them.
					$this->output .= '<br>';
					foreach ($sync_result['actions'] as $action) {
						$this->output .= "---<br>";
						$this->output .= $action['businessmessage'] . '<br>';
					}
					// Not rtrim($output, '<br>'): rtrim strips characters, not a string, so it eats into
					// the closing tags of the business message and leaves broken markup behind.
					$this->output = preg_replace('/<br>$/', '', $this->output);
					$this->error = $langs->trans("EINVOICING_JOB_MANUAL_ACTION_REQUIRED");
				} else {
					// Everything else has no message written for a human, so the transcript is what the
					// operator gets. A third-party provider may only fill the older 'details' key, so fall
					// back on it rather than on nothing.
					$this->errors = $sync_result['errors'] ?? ($sync_result['details'] ?? array());

					// The early returns of syncFlows() - the access point answering something other than
					// 200, the lookup of the already-processed flows failing - put their one message in
					// both keys. The scheduler prints output and then the cause, so leaving it in both
					// shows it twice.
					$this->output = implode('<br>', array_diff($sync_result['messages'] ?? array(), $this->errors));
				}
			}
		} else {
			$error++;
			// Set on error only, not on output: the scheduler concatenates the two and would show it twice.
			$this->error = $langs->trans("NoPDPProviderConfigured");
		}

		$this->output = trim($this->output);

		dol_syslog(__METHOD__." end", LOG_INFO);

		return $error ?: 0;
	}

	/**
	 * The hidden EINVOICING_FLOWS_SYNC_CRON_SIZE must keep falling back on EINVOICING_FLOWS_SYNC_CALL_SIZE, the admin setting.
	 *
	 * @return int	Number of flows the scheduled sync asks for
	 */
	public static function getCronSyncBatchSize()
	{
		return getDolGlobalInt('EINVOICING_FLOWS_SYNC_CRON_SIZE', getDolGlobalInt('EINVOICING_FLOWS_SYNC_CALL_SIZE', 100));
	}

	/**
	 * Return true if given XML data can be stored in Database (size < 16Mo)
	 * @param ?string $xmlData The XML data to check
	 * @return bool True if xmlData is within size bounds
	 */
	public static function checkXmlDataMaxSize(&$xmlData): bool
	{
		if (isset($xmlData)) {
			// 16Mo for MEDIUMTEXT
			return (strlen($xmlData) <= 16777215);
		}
		return true;
	}

	/**
	 * Clean XML data by removing or replacing specific contents like :
	 * - attachments
	 *
	 * Not optional: this column is a MEDIUMTEXT capped at 16 Mo by checkXmlDataMaxSize(), and one
	 * embedded PDF is enough to pass it - a document too big is then not stored at all.
	 * EINVOICING_SPLIT_XML_WITH_EMBEDDED_PDF_IN_TWO_FILES only concerns the file kept on disk beside
	 * the supplier invoice, which is otherwise the document the access point returned, byte for byte.
	 *
	 * @param ?string $xmlData The XML data to clean
	 * @return ?string The cleaned XML data
	 */
	public static function cleanXmlData($xmlData)
	{
		global $db;

		if (!isset($xmlData) || $xmlData === '') {
			return $xmlData;
		}

		$protocolManager = new ProtocolManager($db);
		$detectedProtocolName = $protocolManager->detectProtocolFromContent($xmlData);
		if (!isset($detectedProtocolName)) {
			throw new Exception(__METHOD__ . " : protocol not detected for XML data");
		}
		$protocol = $protocolManager->getProtocol($detectedProtocolName);
		$protocolClassName = get_class($protocol);

		$cleanedXmlData = $protocolClassName::removeAttachmentFromXml($xmlData);

		return $cleanedXmlData;
	}
}


require_once DOL_DOCUMENT_ROOT.'/core/class/commonobjectline.class.php';

/**
 * Class DocumentLine. You can also remove this and generate a CRUD class for lines objects.
 */
class DocumentLine extends CommonObjectLine
{
	// To complete with content of an object DocumentLine
	// We should have a field rowid, fk_document and position

	/**
	 * To overload
	 * @see CommonObjectLine
	 */
	public $parent_element = '';		// Example: '' or 'document'

	/**
	 * To overload
	 * @see CommonObjectLine
	 */
	public $fk_parent_attribute = '';	// Example: '' or 'fk_document'

	/**
	 * @var int<0,1>	Does object support extrafields ? 0=No, 1=Yes
	 */
	public $isextrafieldmanaged = 0;

	/**
	 * @var int<0,1>|string|null  	Does this object support multicompany module ?
	 * 								0=No test on entity, 1=Test with field entity in local table, 'field@table'=Test entity into the field@table (example 'fk_soc@societe')
	 */
	public $ismultientitymanaged = 0;


	/**
	 * Constructor
	 *
	 * @param	DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}
}
