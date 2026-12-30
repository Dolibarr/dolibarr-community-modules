<?php
/* Copyright (C) 2026		Frédéric France			<frederic.france@free.fr>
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
 *	\file		einvoicing/core/boxes/box_einvoicing_permonth.php
 *	\ingroup	einvoicing
 *	\brief		Widget that shows the invoices issued and received through the Access Point, per month
 */

include_once DOL_DOCUMENT_ROOT.'/core/boxes/modules_boxes.php';	// @phpstan-ignore includeOnce.fileNotFound (PHPStan takes DOL_DOCUMENT_ROOT from install/inc.php of the core, where it is '..')
require_once DOL_DOCUMENT_ROOT.'/core/class/dolgraph.class.php';	// @phpstan-ignore requireOnce.fileNotFound (see above)
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';	// @phpstan-ignore requireOnce.fileNotFound (see above)

/**
 * Widget of the invoices issued and received per month
 */
class box_einvoicing_permonth extends ModeleBoxes
{
	/**
	 * Number of months shown, the current one included
	 */
	const NB_MONTHS = 12;

	/**
	 * @var string
	 */
	public $boxcode = "einvoicingpermonth";

	/**
	 * @var string
	 */
	public $boximg = "einvoicing@einvoicing";

	/**
	 * @var string
	 */
	public $boxlabel = "EInvoicingPerMonthWidget";

	/**
	 * @var string[]
	 */
	public $depends = array("einvoicing");

	/**
	 * @var string
	 */
	public $widgettype = 'graph';

	/**
	 * @var string
	 */
	public $param;

	/**
	 * @var array<array{text:string,nbcol?:int,limit?:int,graph?:int<0,1>,sublink?:string,subtext?:string,picto?:string,target?:string,td?:string}>|array{text:string,nbcol?:int,limit?:int,graph?:int<0,1>,sublink?:string,subtext?:string,picto?:string,target?:string,td?:string}	Declared here, the base class only declares it from Dolibarr 19
	 */
	public $info_box_head = array();

	/**
	 * @var array<array<array{td?:string,text:string,asis?:int<0,1>,maxlength?:int}|array{td?:string,textnoformat:string,asis?:int<0,1>,maxlength?:int}>>|array<array{td?:string,text:string,asis?:int<0,1>,maxlength?:int}|array{td?:string,textnoformat:string,asis?:int<0,1>,maxlength?:int}>
	 */
	public $info_box_contents = array();

	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	string	$param		More parameters
	 */
	public function __construct($db, $param = '')
	{
		global $user;

		$this->db = $db;
		$this->param = $param;
		$this->hidden = !$user->hasRight('einvoicing', 'read');
	}

	/**
	 * Invoices issued and received per month, counted on the date the flow was submitted
	 *
	 * Each flow is counted once, whatever the number of documents recorded for it.
	 *
	 * @param	int		$now		Current timestamp
	 * @param	int		$nbmonths	Number of months, the current one included
	 * @return	array<string,array{issued:int,received:int}>	Counts per month 'YYYY-MM', oldest first, 0 for a month without flow
	 */
	public function getMonthlyCounts($now, $nbmonths)
	{
		// First day of each month (GMT), oldest first
		$tmp = dol_getdate($now, true, 'gmt');
		$year = (int) $tmp['year'];
		$month = (int) $tmp['mon'];
		$starts = array();
		for ($i = 0; $i < $nbmonths; $i++) {
			$starts[sprintf('%04d-%02d', $year, $month)] = dol_mktime(0, 0, 0, $month, 1, $year, 'gmt');
			$prev = dol_get_prev_month($month, $year);
			$month = (int) $prev['month'];
			$year = (int) $prev['year'];
		}
		$starts = array_reverse($starts, true);

		$result = array();
		$columns = array();
		$periods = array_keys($starts);
		foreach ($periods as $i => $period) {
			$result[$period] = array('issued' => 0, 'received' => 0);
			$condition = "d.submittedat >= '".$this->db->idate($starts[$period])."'";
			if (isset($periods[$i + 1])) {
				$condition .= " AND d.submittedat < '".$this->db->idate($starts[$periods[$i + 1]])."'";
			}
			$columns[] = "COUNT(DISTINCT CASE WHEN ".$condition." THEN d.flow_id END) as m".$i;
		}
		if (empty($periods)) {
			return $result;
		}

		$sql = "SELECT d.flow_type, d.flow_direction, ".implode(", ", $columns);
		$sql .= " FROM ".$this->db->prefix()."einvoicing_document as d";
		$sql .= " WHERE d.entity IN (".(getDolGlobalInt('EINVOICING_MULTICOMPANY_USE_MASTER_SETUP') ? getDolGlobalInt('EINVOICING_MULTICOMPANY_USE_MASTER_SETUP') : getEntity('document')).")";
		$sql .= " AND ((d.flow_type = 'CustomerInvoice' AND d.flow_direction = 'Out') OR (d.flow_type = 'SupplierInvoice' AND d.flow_direction = 'In'))";
		$sql .= " AND d.flow_id IS NOT NULL AND d.flow_id <> ''";
		$sql .= " AND d.submittedat >= '".$this->db->idate($starts[$periods[0]])."'";
		$sql .= " GROUP BY d.flow_type, d.flow_direction";
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return $result;
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$key = ($obj->flow_direction == 'Out') ? 'issued' : 'received';
			foreach ($periods as $i => $period) {
				$column = 'm'.$i;
				$result[$period][$key] = (int) $obj->$column;
			}
		}
		$this->db->free($resql);

		return $result;
	}

	/**
	 * Load the chart of the widget
	 *
	 * @param	int		$max		Unused, the widget shows a fixed number of months
	 * @return	void
	 */
	public function loadBox($max = 5)
	{
		global $user, $langs;

		$langs->load("einvoicing@einvoicing");

		$this->info_box_head = array(
			'text' => $langs->trans("EInvoicingPerMonthWidget"),
			'graph' => 1,
			'sublink' => dol_buildpath('/einvoicing/document_list.php', 1),
			'subtext' => $langs->trans("List"),
			'subpicto' => 'list',
			'target' => 'none',
		);

		if (!$user->hasRight('einvoicing', 'read')) {
			$this->info_box_contents[0][0] = array(
				'td' => 'class="nohover left"',
				'text' => '<span class="opacitymedium">'.$langs->trans("ReadPermissionNotAllowed").'</span>',
			);
			return;
		}

		$data = array();
		foreach ($this->getMonthlyCounts(dol_now(), self::NB_MONTHS) as $period => $counts) {
			$data[] = array($period, $counts['issued'], $counts['received']);
		}

		$graph = new DolGraph();
		$mesg = $graph->isGraphKo();
		if ($mesg) {
			$this->info_box_contents[0][0] = array(
				'td' => 'class="nohover left"',
				'maxlength' => 500,
				'text' => $mesg,
			);
			return;
		}
		$graph->SetData($data);
		$graph->SetLegend(array($langs->transnoentitiesnoconv("EInvoicingPerMonthIssued"), $langs->transnoentitiesnoconv("EInvoicingPerMonthReceived")));
		$graph->SetType(array('bars'));
		$graph->SetMaxValue($graph->GetCeilMaxValue());
		$graph->SetMinValue(min(0, $graph->GetFloorMinValue()));
		$graph->SetWidth('320');
		$graph->SetHeight('192');
		$graph->SetCssPrefix('cssboxes');
		$graph->draw('einvoicingpermonth');
		$this->info_box_contents[0][0] = array(
			'td' => 'class="nohover center"',
			'textnoformat' => $graph->show(),
		);
	}

	/**
	 * Show the widget
	 *
	 * @param	?array<array{text?:string,sublink?:string,subpicto:?string,nbcol?:int,limit?:int,subclass?:string,graph?:int,target?:string}>	$head	Array with properties of box title
	 * @param	?array<array{tr?:string,td?:string,target?:string,text?:string,text2?:string,textnoformat?:string,tooltip?:string,logo?:string,url?:string,maxlength?:int,asis?:int<0,1>}>	$contents	Array with properties of box lines
	 * @param	int<0,1>	$nooutput	No print, only return string
	 * @return	string
	 */
	public function showBox($head = null, $contents = null, $nooutput = 0)
	{
		return parent::showBox($this->info_box_head, $this->info_box_contents, $nooutput);
	}
}
