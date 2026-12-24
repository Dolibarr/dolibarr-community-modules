<?php
/* Copyright (C) 2004-2018	Laurent Destailleur			<eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019	Nicolas ZABOURI				<info@inovea-conseil.com>
 * Copyright (C) 2019-2026	Frédéric France				<frederic.france@free.fr>
 * Copyright (C) 2025		SuperAdmin					<daoud.mouhamed@gmail.com>
 * Copyright (C) 2026		MDW							<mdeweerd@users.noreply.github.com>
 * Copyright (C) 2026		Jose Martinez				<jose.martinez@pichinov.com>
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
 * 	\defgroup   einvoicing     Module EInvoicing
 *  \brief      EInvoicing module descriptor.
 *
 *  \file       htdocs/einvoicing/core/modules/modEInvoicing.class.php
 *  \ingroup    einvoicing
 *  \brief      Description and activation file for module EInvoicing
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';


/**
 *  Description and activation class for module EInvoicing
 */
class modEInvoicing extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf, $langs;

		$this->db = $db;

		// Id for module (must be unique).
		// Use here a free id (See in Home -> System information -> Dolibarr for list of used modules id).
		$this->numero = 95020;

		// Key text used to identify module (for permissions, menus, etc...)
		$this->rights_class = 'einvoicing';

		// Family can be 'base' (core modules),'crm','financial','hr','projects','products','ecm','technic' (transverse modules),'interface' (link with external tools),'other','...'
		// It is used to group modules by family in module setup page
		$this->family = "financial";

		// Module position in the family on 2 digits ('01', '10', '20', ...)
		$this->module_position = '90';

		// Gives the possibility for the module, to provide his own family info and position of this family (Overwrite $this->family and $this->module_position. Avoid this)
		//$this->familyinfo = array('myownfamily' => array('position' => '01', 'label' => $langs->trans("MyOwnFamily")));
		// Module label (no space allowed), used if translation string 'ModuleEInvoicingName' not found (EInvoicing is name of module).
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		// DESCRIPTION_FLAG
		// Module description, used if translation string 'ModuleEInvoicingDesc' not found (EInvoicing is name of module).
		$this->description = "EInvoicingDescription";
		// Used only if file README.md and README-LL.md not found.
		$this->descriptionlong = "EInvoicingDescription";

		// Author
		$this->editor_name = 'Dolibarr Association';
		$this->editor_url = 'https://www.dolibarr.org';		// Must be an external online web site
		$this->editor_squarred_logo = '';					// Must be image filename into the module/img directory followed with @modulename. Example: 'myimage.png@einvoicing'

		// Possible values for version are: 'development', 'experimental', 'dolibarr', 'dolibarr_deprecated', 'experimental_deprecated' or a version string like 'x.y.z'
		// Read guarded like einvoicingModuleStamp() guards the same file: a deployment is free to drop
		// VERSION, and __DIR__ resolves outside the instance when the module is a symlink, so an
		// unguarded read prints two PHP warnings on the module list instead of leaving the value empty.
		$versionfile = __DIR__.'/../../VERSION';
		$this->version = (is_readable($versionfile) ? trim((string) file_get_contents($versionfile)) : '');
		// Url to the file with your last numberversion of this module
		$this->url_last_version = 'https://raw.githubusercontent.com/Dolibarr/dolibarr-community-modules/refs/heads/main/einvoicing/VERSION';

		// Key used in llx_const table to save module status enabled/disabled (where EINVOICING is value of property name of module in uppercase)
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);

		// Name of image file used for this module.
		// If file is in theme/yourtheme/img directory under name object_pictovalue.png, use this->picto='pictovalue'
		// If file is in module/img directory under name object_pictovalue.png, use this->picto='pictovalue@module'
		// To use a supported fa-xxx css style of font awesome, use this->picto='xxx'
		$this->picto = 'einvoicing.png@einvoicing';

		// Define some features supported by module (triggers, login, substitutions, menus, css, etc...)
		$this->module_parts = array(
			// Set this to 1 if module has its own trigger directory (core/triggers)
			'triggers' => 1,
			// Set this to 1 if module has its own login method file (core/login)
			'login' => 0,
			// Set this to 1 if module has its own substitution function file (core/substitutions)
			'substitutions' => 0,
			// Set this to 1 if module has its own menus handler directory (core/menus)
			'menus' => 0,
			// Set this to 1 if module overwrite template dir (core/tpl)
			'tpl' => 0,
			// Set this to 1 if module has its own barcode directory (core/modules/barcode)
			'barcode' => 0,
			// Set this to 1 if module has its own models directory (core/modules/xxx)
			'models' => 0,
			// Set this to 1 if module has its own printing directory (core/modules/printing)
			'printing' => 0,
			// Set this to 1 if module has its own theme directory (theme)
			'theme' => 0,
			// Set this to relative path of css file if module has its own css file
			'css' => array(),
			// Set this to relative path of js file if module must load a js on all pages
			'js' => array(
				//   '/einvoicing/js/einvoicing.js.php',
			),
			// Set here all hooks context managed by module. To find available hook context, make a "grep -r '>initHooks(' *" on source code. You can also set hook context to 'all'
			/* BEGIN MODULEBUILDER HOOKSCONTEXTS */
			// Contexts are listed one by one on purpose: 'all' loads this class into every HookManager of the
			// request, including the ones other modules build for their own contexts.
			'hooks' => [
				'invoicecard', 'invoicesuppliercard', 'ordercard', 'thirdpartycard', 'thirdpartycomm', 'productcard',
				'invoicedocument', 'invoicesuppliercarddocument',
				'invoicelist', 'supplierinvoicelist', 'thirdpartylist', 'societelist', 'productlist',
				'productservicelist', 'accountancysupplierlist',
				'pdfgeneration', 'odtgeneration',
				'api', 'index',
			],
			/* END MODULEBUILDER HOOKSCONTEXTS */
			// Set this to 1 if features of module are opened to external users
			'moduleforexternal' => 0,
			// Set this to 1 if the module provides a website template into doctemplates/websites/website_template-mytemplate
			'websitetemplates' => 0,
			// Set this to 1 if the module provides a captcha driver
			'captcha' => 0
		);

		// Data directories to create when module is enabled.
		// Example: this->dirs = array("/einvoicing/temp","/einvoicing/subdir");
		$this->dirs = array("/einvoicing/temp");

		// Config pages. Put here list of php page, stored into einvoicing/admin directory, to use to setup module.
		$this->config_page_url = array("setup.php@einvoicing");

		// Dependencies
		// A condition to hide module
		$this->hidden = (!empty($conf->global->MODULE_EINVOICING_DISABLED) ? (int) $conf->global->MODULE_EINVOICING_DISABLED : 0); // A condition to disable module;
		// List of module class names that must be enabled if this module is enabled. Example: array('always'=>array('modModuleToEnable1','modModuleToEnable2'), 'FR'=>array('modModuleToEnableFR')...)
		$this->depends = array('always'=>array('modFacture', 'modFournisseur', 'modProduct'));
		// List of module class names to disable if this one is disabled. Example: array('modModuleToDisable1', ...)
		$this->requiredby = array();
		// List of module class names this module is in conflict with. Example: array('modModuleToDisable1', ...)
		$this->conflictwith = array();

		// The language file dedicated to your module
		$this->langfiles = array("einvoicing@einvoicing");

		// Prerequisites
		$this->phpmin = array(7, 0); // Minimum version of PHP required by module
		// $this->phpmax = array(8, 0); // Maximum version of PHP required by module
		$this->need_dolibarr_version = array(18, -3); // Minimum version of Dolibarr required by module
		// $this->max_dolibarr_version = array(19, -3); // Maximum version of Dolibarr required by module
		$this->need_javascript_ajax = 0;
		if (property_exists($this, 'need_setup')) {
			$this->need_setup = 1; // The module can't work without a setup (show warning WarningModuleNeedSetup after activation)
		}

		// Messages at activation
		$this->warnings_activation = array(); 		// Warning to show when we activate module. array('always'='text') or array('FR'='textfr','MX'='textmx'...)
		$this->warnings_activation_ext = array(); 	// Warning to show when we activate an external module. array('always'='text') or array('FR'='textfr','MX'='textmx'...)
		//$this->automatic_activation = array('FR'=>'EInvoicingWasAutomaticallyActivatedBecauseOfYourCountryChoice');
		//$this->always_enabled = false;			// If true, can't be disabled. Value true is reserved for core modules. Not allowed for external modules.

		// Constants
		// List of particular constants to add when module is enabled (key, 'chaine', value, desc, visible, 'current' or 'allentities', deleteonunactive)
		// Example: $this->const=array(1 => array('EINVOICING_MYNEWCONST1', 'chaine', 'myvalue', 'This is a constant to add', 1),
		//                             2 => array('EINVOICING_MYNEWCONST2', 'chaine', 'myvalue', 'This is another constant to add', 0, 'current', 1)
		// );
		$this->const = array(
			1 => array('EINVOICING_EINVOICE_IN_REAL_TIME', 'chaine', '1', '0'),
			2 => array('EINVOICING_FLOWS_SYNC_CALL_LIMIT', 'chaine', '1', '0'),
			3 => array('EINVOICING_SYNC_MARGIN_TIME_HOURS', 'chaine', '12', '0'),
			4 => array('EINVOICING_FLOWS_SYNC_CALL_SIZE', 'chaine', '100', '0'),
			5 => array('EINVOICING_PROTOCOL', 'chaine', 'CII', '0'),
			// Transifex project carrying the translations of this module, used by the translation admin page to build its links
			6 => array('EINVOICING_TRANSIFEX_PROJECT', 'chaine', 'dolibarr-association/dolibarr-community-modules', '0'),
		);

		// Some keys to add into the overwriting translation tables
		/*$this->overwrite_translation = array(
			'en_US:ParentCompany'=>'Parent company or reseller',
			'fr_FR:ParentCompany'=>'Maison mère ou revendeur'
		)*/

		// For retrocompatibility with older Dolibarr versions to avoid crashing when module is present into custom modules repository of an older Dolibarr installation
		if (function_exists('isModEnabled')) {
			$moduleIsEnabled = isModEnabled("einvoicing");
		} else {
			$moduleIsEnabled = !empty($conf->einvoicing->enabled);
		}

		// Check if the module is enabled and initialize the configuration if not
		if (!$moduleIsEnabled) {
			$conf->einvoicing = new stdClass();
			$conf->einvoicing->enabled = 0;
		}

		// Array to add new pages in new tabs
		/* BEGIN MODULEBUILDER TABS */
		// Don't forget to deactivate/reactivate your module to test your changes
		$this->tabs = array();
		$this->tabs[] = array('data' => 'invoice:+EinvoiceEvents:EinvoiceEventsTab:@einvoicing:$user->hasRight("facture","read") && getDolGlobalString("EINVOICING_ADD_A_DEDICATED_AGENDA_VIEW"):/einvoicing/einvoice_tracking.php?id=__ID__');

		/* END MODULEBUILDER TABS */
		// Example:
		// To add a new tab identified by code tabname1
		// $this->tabs[] = array('data' => 'objecttype:+tabname1:Title1:mylangfile@einvoicing:$user->hasRight('einvoicing', 'document', 'read'):/einvoicing/mynewtab1.php?id=__ID__');
		// To add another new tab identified by code tabname2. Label will be result of calling all substitution functions on 'Title2' key.
		// $this->tabs[] = array('data' => 'objecttype:+tabname2:SUBSTITUTION_Title2:mylangfile@einvoicing:$user->hasRight('othermodule', 'otherobject', 'read'):/einvoicing/mynewtab2.php?id=__ID__',
		// To remove an existing tab identified by code tabname
		// $this->tabs[] = array('data' => 'objecttype:-tabname:NU:conditiontoremove');
		//
		// Where objecttype can be
		// 'categories_x'	  to add a tab in category view (replace 'x' by type of category (0=product, 1=supplier, 2=customer, 3=member)
		// 'contact'          to add a tab in contact view
		// 'contract'         to add a tab in contract view
		// 'delivery'         to add a tab in delivery view
		// 'group'            to add a tab in group view
		// 'intervention'     to add a tab in intervention view
		// 'invoice'          to add a tab in customer invoice view
		// 'supplier_invoice' to add a tab in supplier invoice view
		// 'member'           to add a tab in foundation member view
		// 'opensurveypoll'	  to add a tab in opensurvey poll view
		// 'order'            to add a tab in sale order view
		// 'supplier_order'   to add a tab in supplier order view
		// 'payment'		  to add a tab in payment view
		// 'supplier_payment' to add a tab in supplier payment view
		// 'product'          to add a tab in product view
		// 'propal'           to add a tab in propal view
		// 'project'          to add a tab in project view
		// 'stock'            to add a tab in stock view
		// 'thirdparty'       to add a tab in third party view
		// 'user'             to add a tab in user view


		// Dictionaries
		/* Example:
		 $this->dictionaries=array(
		 'langs' => 'einvoicing@einvoicing',
		 // List of tables we want to see into dictionary editor
		 'tabname' => array("table1", "table2", "table3"),
		 // Label of tables
		 'tablib' => array("Table1", "Table2", "Table3"),
		 // Request to select fields
		 'tabsql' => array('SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.$this->db->prefix().'table1 as f', 'SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.$this->db->prefix().'table2 as f', 'SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.$this->db->prefix().'table3 as f'),
		 // Sort order
		 'tabsqlsort' => array("label ASC", "label ASC", "label ASC"),
		 // List of fields (result of select to show dictionary)
		 'tabfield' => array("code,label", "code,label", "code,label"),
		 // List of fields (list of fields to edit a record)
		 'tabfieldvalue' => array("code,label", "code,label", "code,label"),
		 // List of fields (list of fields for insert)
		 'tabfieldinsert' => array("code,label", "code,label", "code,label"),
		 // Name of columns with primary key (try to always name it 'rowid')
		 'tabrowid' => array("rowid", "rowid", "rowid"),
		 // Condition to show each dictionary
		 'tabcond' => array(isModEnabled('einvoicing'), isModEnabled('einvoicing'), isModEnabled('einvoicing')),
		 // Tooltip for every fields of dictionaries: DO NOT PUT AN EMPTY ARRAY
		 'tabhelp' => array(array('code' => $langs->trans('CodeTooltipHelp'), 'field2' => 'field2tooltip'), array('code' => $langs->trans('CodeTooltipHelp'), 'field2' => 'field2tooltip'), ...),
		 );
		 */
		/* BEGIN MODULEBUILDER DICTIONARIES */
		$this->dictionaries = array(
			'langs' => 'einvoicing@einvoicing',
			'tabname' => array('c_einvoicing_untdid4451',),
			'tablib' => array('EInvoicingUntdidDictionary',),
			'tabsql' => array('SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.MAIN_DB_PREFIX.'c_einvoicing_untdid4451 as f'),
			'tabsqlsort' => array('code ASC',),
			'tabfield' => array('code,label'),
			'tabfieldvalue' => array('code,label'),
			'tabfieldinsert' => array('code,label'),
			'tabrowid' => array('rowid'),
			'tabcond' => array(isModEnabled('einvoicing')),
			'tabhelp' => array(array('code' => $langs->trans('CodeTooltipHelpEInvoicing')))
		);
		/* END MODULEBUILDER DICTIONARIES */

		// Boxes/Widgets
		// Add here list of php file(s) stored in einvoicing/core/boxes that contains a class to show a widget.
		/* BEGIN MODULEBUILDER WIDGETS */
		$this->boxes = array(
			0 => array(
				'file' => 'box_einvoicing_sync.php@einvoicing',
				'note' => 'Widget provided by EInvoicing',
				'enabledbydefaulton' => 'Home',
			),
		);
		/* END MODULEBUILDER WIDGETS */

		// Cronjobs (List of cron jobs entries to add when module is enabled)
		// unit_frequency must be 60 for minute, 3600 for hour, 86400 for day, 604800 for week
		/* BEGIN MODULEBUILDER CRON */
		$this->cronjobs = array(
			  0 => array(
				  'label' => 'EInvoicingDocumentSync',
				  'jobtype' => 'method',
				  'class' => '/einvoicing/class/document.class.php',
				  'objectname' => 'Document',
				  'method' => 'cronSyncFlows',
				  'parameters' => '',
				  'comment' => 'EInvoicingDocumentSyncDescription',
				  'frequency' => 1,
				  'unitfrequency' => 3600,
				  'status' => 0,
				  'test' => 'isModEnabled("einvoicing")',
				  'priority' => 50,
				  ),
		);
		/* END MODULEBUILDER CRON */

		// Permissions provided by this module
		$this->rights = array();
		$r = 0;
		// Add here entries to declare new permissions
		/* BEGIN MODULEBUILDER PERMISSIONS */
		$this->rights[$r][0] = $this->numero . sprintf('%02d', 1);
		$this->rights[$r][1] = 'Read synchronized documents and logs';
		$this->rights[$r][4] = 'read';
		$this->rights[$r][5] = '';
		$r++;
		$this->rights[$r][0] = $this->numero . sprintf('%02d', 2);
		$this->rights[$r][1] = 'Create/Run/Update synchronization of documents and logs';
		$this->rights[$r][4] = 'write';
		$this->rights[$r][5] = '';
		$r++;
		$this->rights[$r][0] = $this->numero . sprintf('%02d', 3);
		$this->rights[$r][1] = 'Delete synchronization documents and logs';
		$this->rights[$r][4] = 'delete';
		$this->rights[$r][5] = '';
		$r++;

		/* END MODULEBUILDER PERMISSIONS */


		// Main menu entries to add
		$this->menu = array();
		$r = 0;
		// Add here entries to declare new menus
		/* BEGIN MODULEBUILDER TOPMENU */
		/*$this->menu[$r++] = array(
			'fk_menu' => '', // Will be stored into mainmenu + leftmenu. Use '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'top', // This is a Top menu entry
			'titre' => 'ModuleEInvoicingName',
			'prefix' => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'einvoicing',
			'leftmenu' => '',
			'url' => '/einvoicing/einvoicingindex.php',
			'langs' => 'einvoicing@einvoicing', // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => 'isModEnabled("einvoicing")', // Define condition to show or hide menu entry. Use 'isModEnabled("einvoicing")' if entry must be visible if module is enabled.
			'perms' => '1', // Use 'perms'=>'$user->hasRight("einvoicing", "call", "read")' if you want your menu with a permission rules
			'target' => '',
			'user' => 2, // 0=Menu for internal users, 1=external users, 2=both
		);*/
		/* END MODULEBUILDER TOPMENU */



		/* BEGIN MODULEBUILDER LEFTMENU PDPEXCHANGE */
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing',
			'type' => 'left',
			'titre' => 'EInvoiceManagement',
			'prefix' => img_picto('', 'einvoicing.png@einvoicing', 'class="pictofixedwidth valignmiddle paddingright"'),
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_billing',
			'url' => '/einvoicing/einvoicingindex.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1000,
			'enabled' => 'isModEnabled("einvoicing") && !getDolGlobalString("EINVOICING_ONLY_GENERATE")',
			'perms' => '$user->hasRight("einvoicing", "read")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* END MODULEBUILDER LEFTMENU PDPEXCHANGE */
		/* BEGIN MODULEBUILDER LEFTMENU PDPDOCUMENTS */
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_billing',
			'type' => 'left',
			'titre' => 'EInvoiceSynchronization',
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_documents',
			'url' => '/einvoicing/document_list.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1001,
			'enabled' => 'isModEnabled("einvoicing") && preg_match(\'/^(einvoicing|all)/\', $leftmenu) && !getDolGlobalString("EINVOICING_ONLY_GENERATE")',
			'perms' => '$user->hasRight("einvoicing", "write")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* END MODULEBUILDER LEFTMENU PDPDOCUMENTS */
		/* BEGIN MODULEBUILDER LEFTMENU PDPPRODUCTMAPPING */
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_documents',
			'type' => 'left',
			'titre' => 'MapEInvoiceProducts',
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_product_mapping',
			'url' => '/einvoicing/product_mapping.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1002,
			'enabled' => 'isModEnabled("einvoicing") && preg_match(\'/^(einvoicing|all)/\', $leftmenu) && !getDolGlobalString("EINVOICING_ONLY_GENERATE") && !getDolGlobalString("EINVOICING_DISABLE_SYNC_AP_TO_DOLI")',
			'perms' => '$user->hasRight("einvoicing", "write")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* END MODULEBUILDER LEFTMENU PDPPRODUCTMAPPING */
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_documents',
			'type' => 'left',
			'titre' => 'EInvoiceProductMatching',
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_product_matching',
			'url' => '/einvoicing/product_matching.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1003,
			'enabled' => 'isModEnabled("einvoicing") && preg_match(\'/^(einvoicing|all)/\', $leftmenu) && !getDolGlobalString("EINVOICING_ONLY_GENERATE") && !getDolGlobalString("EINVOICING_DISABLE_SYNC_AP_TO_DOLI")',
			'perms' => '$user->hasRight("einvoicing", "read")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* BEGIN MODULEBUILDER LEFTMENU PDPMAPPEDVENDORREFS */
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_documents',
			'type' => 'left',
			'titre' => 'MappedVendorRefs',
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_vendorrefs',
			'url' => '/einvoicing/vendorref_list.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1003,
			'enabled' => 'isModEnabled("einvoicing") && preg_match(\'/^(einvoicing|all)/\', $leftmenu) && !getDolGlobalString("EINVOICING_ONLY_GENERATE") && !getDolGlobalString("EINVOICING_DISABLE_SYNC_AP_TO_DOLI")',
			'perms' => '$user->hasRight("einvoicing", "read")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* END MODULEBUILDER LEFTMENU PDPMAPPEDVENDORREFS */
		/* BEGIN MODULEBUILDER LEFTMENU PDPSYNCPENDING */
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_documents',
			'type' => 'left',
			'titre' => 'EInvoiceSyncPending',
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_sync_pending',
			'url' => '/einvoicing/sync_pending_list.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1004,
			'enabled' => 'isModEnabled("einvoicing") && preg_match(\'/^(einvoicing|all)/\', $leftmenu) && !getDolGlobalString("EINVOICING_ONLY_GENERATE") && getDolGlobalInt("EINVOICING_ENABLE_MANUAL_ACTION_QUEUE")',
			'perms' => '$user->hasRight("einvoicing", "read")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* END MODULEBUILDER LEFTMENU PDPSYNCPENDING */
		/* BEGIN MODULEBUILDER LEFTMENU PDPSOCIETIES */
		// $this->menu[$r++] = array(
		// 	'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_billing',
		// 	'type' => 'left',
		// 	'titre' => 'pdpSocieties',
		// 	'mainmenu' => 'billing',
		// 	'leftmenu' => 'einvoicing_societies',
		// 	'url' => '/einvoicing/einvoicingindex.php',
		// 	'langs' => 'einvoicing@einvoicing',
		// 	'position' => 1002,
		// 	'enabled' => 'isModEnabled(\'einvoicing\')',
		// 	'perms' => '$user->hasRight(\'facture\', \'lire\')',
		// 	'target' => '',
		// 	'user' => 2,
		// 	'object' => '',
		// );
		/* END MODULEBUILDER LEFTMENU PDPSOCIETIES */
		/* BEGIN MODULEBUILDER LEFTMENU PDPFEEDBACK */
		$this->menu[$r++] = array( // TODO : we can move this page into the administration menu or module configuration page
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=einvoicing_billing',
			'type' => 'left',
			'titre' => 'pdpFeedback',
			'mainmenu' => 'billing',
			'leftmenu' => 'einvoicing_feedback',
			'url' => '/einvoicing/call_list.php?mainmenu=billing&leftmenu=einvoicing',
			'langs' => 'einvoicing@einvoicing',
			'position' => 1003,
			'enabled' => 'isModEnabled("einvoicing") && preg_match(\'/^(einvoicing|all)/\', $leftmenu) && !getDolGlobalString("EINVOICING_ONLY_GENERATE")',
			'perms' => '$user->hasRight("einvoicing", "read")',
			'target' => '',
			'user' => 2,
			'object' => '',
		);
		/* END MODULEBUILDER LEFTMENU PDPFEEDBACK */


		/*
		$this->menu[$r++]=array(
			'fk_menu' => 'fk_mainmenu=einvoicing,fk_leftmenu=call',	    // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',			                // This is a Left menu entry
			'titre' => 'New_Call',
			'mainmenu' => 'einvoicing',
			'leftmenu' => 'einvoicing_call_new',
			'url' => '/einvoicing/call_card.php?action=create',
			'langs' => 'einvoicing@einvoicing',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => 'isModEnabled("einvoicing")', // Define condition to show or hide menu entry. Use 'isModEnabled("einvoicing")' if entry must be visible if module is enabled. Use '$leftmenu==\'system\'' to show if leftmenu system is selected.
			'perms' => '$user->hasRight("einvoicing", "call", "write")'
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
			'object' => 'Call'
		);
		$this->menu[$r++]=array(
			'fk_menu' => 'fk_mainmenu=einvoicing,fk_leftmenu=call',	    // '' if this is a top menu. For left menu, use 'fk_mainmenu=xxx' or 'fk_mainmenu=xxx,fk_leftmenu=yyy' where xxx is mainmenucode and yyy is a leftmenucode
			'type' => 'left',			                // This is a Left menu entry
			'titre' => 'List_Call',
			'mainmenu' => 'einvoicing',
			'leftmenu' => 'einvoicing_call_list',
			'url' => '/einvoicing/call_list.php',
			'langs' => 'einvoicing@einvoicing',	        // Lang file to use (without .lang) by module. File must be in langs/code_CODE/ directory.
			'position' => 1000 + $r,
			'enabled' => 'isModEnabled("einvoicing")', // Define condition to show or hide menu entry. Use 'isModEnabled("einvoicing")' if entry must be visible if module is enabled.
			'perms' => '$user->hasRight("einvoicing", "call", "read")'
			'target' => '',
			'user' => 2,				                // 0=Menu for internal users, 1=external users, 2=both
			'object' => 'Call'
		);
		*/
		/* END MODULEBUILDER LEFTMENU MYOBJECT */


		// Exports profiles provided by this module
		$r = 0;
		/* BEGIN MODULEBUILDER EXPORT MYOBJECT */
		/*
		$langs->load("einvoicing@einvoicing");
		$this->export_code[$r] = $this->rights_class.'_'.$r;
		$this->export_label[$r] = 'CallLines';	// Translation key (used only if key ExportDataset_xxx_z not found)
		$this->export_icon[$r] = $this->picto;
		// Define $this->export_fields_array, $this->export_TypeFields_array and $this->export_entities_array
		$keyforclass = 'Call'; $keyforclassfile='/einvoicing/class/call.class.php'; $keyforelement='call@einvoicing';
		include DOL_DOCUMENT_ROOT.'/core/commonfieldsinexport.inc.php';
		//$this->export_fields_array[$r]['t.fieldtoadd']='FieldToAdd'; $this->export_TypeFields_array[$r]['t.fieldtoadd']='Text';
		//unset($this->export_fields_array[$r]['t.fieldtoremove']);
		//$keyforclass = 'CallLine'; $keyforclassfile='/einvoicing/class/call.class.php'; $keyforelement='callline@einvoicing'; $keyforalias='tl';
		//include DOL_DOCUMENT_ROOT.'/core/commonfieldsinexport.inc.php';
		$keyforselect='call'; $keyforaliasextra='extra'; $keyforelement='call@einvoicing';
		include DOL_DOCUMENT_ROOT.'/core/extrafieldsinexport.inc.php';
		//$keyforselect='callline'; $keyforaliasextra='extraline'; $keyforelement='callline@einvoicing';
		//include DOL_DOCUMENT_ROOT.'/core/extrafieldsinexport.inc.php';
		//$this->export_dependencies_array[$r] = array('callline' => array('tl.rowid','tl.ref')); // To force to activate one or several fields if we select some fields that need same (like to select a unique key if we ask a field of a child to avoid the DISTINCT to discard them, or for computed field than need several other fields)
		//$this->export_special_array[$r] = array('t.field' => '...');
		//$this->export_examplevalues_array[$r] = array('t.field' => 'Example');
		//$this->export_help_array[$r] = array('t.field' => 'FieldDescHelp');
		$this->export_sql_start[$r]='SELECT DISTINCT ';
		$this->export_sql_end[$r]  =' FROM '.$this->db->prefix().'einvoicing_call as t';
		//$this->export_sql_end[$r]  .=' LEFT JOIN '.$this->db->prefix().'einvoicing_call_line as tl ON tl.fk_call = t.rowid';
		$this->export_sql_end[$r] .=' WHERE 1 = 1';
		$this->export_sql_end[$r] .=' AND t.entity IN ('.getEntity('call').')';
		$r++; */
		/* END MODULEBUILDER EXPORT MYOBJECT */

		// Imports profiles provided by this module
		$r = 0;
		/* BEGIN MODULEBUILDER IMPORT MYOBJECT */
		/*
		$langs->load("einvoicing@einvoicing");
		$this->import_code[$r] = $this->rights_class.'_'.$r;
		$this->import_label[$r] = 'CallLines';	// Translation key (used only if key ExportDataset_xxx_z not found)
		$this->import_icon[$r] = $this->picto;
		$this->import_tables_array[$r] = array('t' => $this->db->prefix().'einvoicing_call', 'extra' => $this->db->prefix().'einvoicing_call_extrafields');
		$this->import_tables_creator_array[$r] = array('t' => 'fk_user_author'); // Fields to store import user id
		$import_sample = array();
		$keyforclass = 'Call'; $keyforclassfile='/einvoicing/class/call.class.php'; $keyforelement='call@einvoicing';
		include DOL_DOCUMENT_ROOT.'/core/commonfieldsinimport.inc.php';
		$import_extrafield_sample = array();
		$keyforselect='call'; $keyforaliasextra='extra'; $keyforelement='call@einvoicing';
		include DOL_DOCUMENT_ROOT.'/core/extrafieldsinimport.inc.php';
		$this->import_fieldshidden_array[$r] = array('extra.fk_object' => 'lastrowid-'.$this->db->prefix().'einvoicing_call');
		$this->import_regex_array[$r] = array();
		$this->import_examplevalues_array[$r] = array_merge($import_sample, $import_extrafield_sample);
		$this->import_updatekeys_array[$r] = array('t.ref' => 'Ref');
		$this->import_convertvalue_array[$r] = array(
			't.ref' => array(
				'rule'=>'getrefifauto',
				'class'=>(!getDolGlobalString('EINVOICING_MYOBJECT_ADDON') ? 'mod_call_standard' : getDolGlobalString('EINVOICING_MYOBJECT_ADDON')),
				'path'=>"/core/modules/einvoicing/".(!getDolGlobalString('EINVOICING_MYOBJECT_ADDON') ? 'mod_call_standard' : getDolGlobalString('EINVOICING_MYOBJECT_ADDON')).'.php',
				'classobject'=>'Call',
				'pathobject'=>'/einvoicing/class/call.class.php',
			),
			't.fk_soc' => array('rule' => 'fetchidfromref', 'file' => '/societe/class/societe.class.php', 'class' => 'Societe', 'method' => 'fetch', 'element' => 'ThirdParty'),
			't.fk_user_valid' => array('rule' => 'fetchidfromref', 'file' => '/user/class/user.class.php', 'class' => 'User', 'method' => 'fetch', 'element' => 'user'),
			't.fk_mode_reglement' => array('rule' => 'fetchidfromcodeorlabel', 'file' => '/compta/paiement/class/cpaiement.class.php', 'class' => 'Cpaiement', 'method' => 'fetch', 'element' => 'cpayment'),
		);
		$this->import_run_sql_after_array[$r] = array();
		$r++; */
		/* END MODULEBUILDER IMPORT MYOBJECT */
	}

	/**
	 *  Function called when module is enabled.
	 *  The init function add constants, boxes, permissions and menus (defined in constructor) into Dolibarr database.
	 *  It also creates data directories
	 *
	 *  @param      string  $options    Options when enabling module ('', 'noboxes')
	 *  @return     int<-1,1>          	1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		// Create tables of module at module activation
		//$result = $this->_load_tables('/install/mysql/', 'einvoicing');
		$result = $this->_load_tables('/einvoicing/sql/');
		if ($result < 0) {
			return -1; // Do not activate module if error 'not allowed' returned when loading module SQL queries (the _load_table run sql with run_sql with the error allowed parameter set to 'default')
		}

		// Create extrafields during init
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		$param = array('options' => array(1 => 0));
		$sql = array();

		// Chorus fields
		// TODO : Remove Chorus extrafields and move them to einvoicing_extrafield table
		// The text fields are declared printable = 2 ("print only when filled") and not 1: on cores 19, 20
		// and 21 getExtrafieldsInHtml() ignores the 'enabled' condition, so a field of a feature nobody
		// turned on still reached the PDF of every invoice and every order (issue #614).
		$result = $extrafields->addExtraField('d4d_separator', $langs->trans('ChorusSeparator'), 'separate', 95024, '', 'facture', 0, 1, '', $param, 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")');
		$result = $extrafields->addExtraField('d4d_service_code', $langs->trans('ChorusServiceCode'), 'varchar', 95026, '100', 'facture', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 2);
		$result = $extrafields->addExtraField('d4d_contract_number', $langs->trans('ChorusContractNumber'), 'varchar', 95028, '50', 'facture', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 2);
		$result = $extrafields->addExtraField('d4d_promise_code', $langs->trans('ChorusPromiseCode'), 'varchar', 95030, '50', 'facture', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 2);
		// No computed formula here: the field must stay editable (see openDSI note below). A formula
		// pointing at options_chorus_id also warns on every render, that extrafield belongs to openDSI.
		$result = $extrafields->addExtraField('d4d_chorus_id', $langs->trans('ChorusId'), 'varchar', 95032, '36', 'facture', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 1);

		// Same fields for orders
		$result = $extrafields->addExtraField('d4d_separator', $langs->trans('ChorusSeparator'), 'separate', 95042, '', 'commande', 0, 1, '', $param, 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")');
		$result = $extrafields->addExtraField('d4d_service_code', $langs->trans('ChorusServiceCode'), 'varchar', 95044, '100', 'commande', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 2);
		$result = $extrafields->addExtraField('d4d_contract_number', $langs->trans('ChorusContractNumber'), 'varchar', 95046, '50', 'commande', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 2);
		$result = $extrafields->addExtraField('d4d_promise_code', $langs->trans('ChorusPromiseCode'), 'varchar', 95048, '50', 'commande', 0, 0, '', '', 1, '', '1', '0', '', '', 'einvoicing@einvoicing', 'getDolGlobalInt("EINVOICING_USE_CHORUS")', 0, 2);

		// Fix condition of extrafields for old installations
		$sql = array_merge(
			$sql,
			array(
				"UPDATE " . MAIN_DB_PREFIX . "extrafields SET enabled='getDolGlobalInt(\"EINVOICING_USE_CHORUS\")' WHERE enabled = '\$conf->einvoicing->enabled'",
				"UPDATE " . MAIN_DB_PREFIX . "extrafields SET enabled='getDolGlobalInt(\"EINVOICING_USE_CHORUS\")' WHERE enabled = '\$conf->global->EINVOICING_USE_CHORUS'",
				// Drop the stale computed formula on d4d_chorus_id: it targets options_chorus_id (openDSI),
				// which raises a PHP warning on every invoice render and makes the field read-only.
				"UPDATE " . MAIN_DB_PREFIX . "extrafields SET fieldcomputed = '' WHERE name = 'd4d_chorus_id' AND fieldcomputed LIKE '%options_chorus_id%'",
			)
		);

		// Update extrafield par rapport au module openDSI, il faut pouvoir éditer le champ ChorusId
		// The $param below is '' and not array(): before Dolibarr 18, ExtraFields::update_label() lets an
		// empty array fall through to strlen($param), which kills the module installation on PHP 8. Both
		// forms store the same empty string, and the parameter was declared '' up to 19, hence the phan
		// annotation below.
		$result = $extrafields->update(
			'd4d_chorus_id', //$attrname	// @phan-suppress-current-line PhanTypeMismatchArgumentProbablyReal
			$langs->trans('ChorusId'), //$label
			'varchar', //$type
			'36', //$length
			'facture', //$elementtype
			0, //$unique
			0, //$required
			95032, //$pos
			'', //$param
			1, //$alwayseditable
			'', //$perms
			'1', //$list
			'0', //$help
			'', //$default
			'', //$computerd
			'', //$entity
			'einvoicing@einvoicing', //$langfile
			'getDolGlobalInt("EINVOICING_USE_CHORUS")',
			0, //$totalizable
			0, //$printable
			array() //$moreparams
		);

		// Permissions
		$this->remove($options);

		// Set the live mode to on by default, but only if it is the first time we enable the module
		if (!getDolGlobalString('EINVOICING_PDP')) {
			$sqltmp = "INSERT INTO ".MAIN_DB_PREFIX."const (name, value, visible, entity, note) VALUES";
			$sqltmp .= " ('EINVOICING_LIVE'";
			$sqltmp .= ", ".$this->db->encrypt('1');
			$sqltmp .= ", 0, ".((int) $conf->entity);
			$sqltmp .= ", '')";
			$this->db->query($sqltmp);
		}

		$result = $this->_init($sql, $options);

		// What the import writes in the buying prices of the vendors became two options: written once, an
		// installation that already used the module keeps what the import did, a new one writes nothing
		require_once __DIR__.'/../../class/utils/BuyPriceRules.class.php';
		BuyPriceRules::materializeSetup($this->db);

		// Disabled, the _init contains already the launch of update_x.y.z.sql sorted by name.
		//$updatesql = file_get_contents(dol_buildpath('/einvoicing/sql/update_v1.1.0.sql'));
		//run_sql($updatesql);	// The run_sql is a SQL error tolerant function.

		return $result;
	}

	/**
	 *	Function called when module is disabled.
	 *	Remove from database constants, boxes and permissions from Dolibarr database.
	 *	Data directories are not deleted
	 *
	 *	@param	string		$options	Options when enabling module ('', 'noboxes')
	 *	@return	int<-1,1>				1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
