<?php
/*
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
 * \file    htdocs/einvoicing/class/api_einvoicing.class.php
 * \ingroup einvoicing
 * \brief   REST API of the e-invoicing module.
 *
 * Served at /api/index.php/einvoicingapi/...
 *
 * The endpoint is "einvoicingapi" and not "einvoicing" on purpose: the REST entry point of the core
 * derives the class to register from the first segment of the URL, and the business class EInvoicing
 * already answers to "Einvoicing" (class names are case insensitive in PHP). The "api" suffix is the
 * convention of the module builder template; the core strips it to find this file, on every core the
 * module supports (18 and above).
 */

use Luracast\Restler\RestException;

require_once __DIR__.'/einvoicing.class.php';
require_once __DIR__.'/einvoicingsyncpending.class.php';
require_once __DIR__.'/providers/PDPProviderManager.class.php';
require_once __DIR__.'/../lib/einvoicing.lib.php';


/**
 * API of the e-invoicing module
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class EInvoicingApi extends DolibarrApi
{
	/**
	 * @var EInvoicing	Business class of the module
	 */
	private $einvoicing;

	/**
	 * Constructor
	 */
	public function __construct()
	{
		global $db, $langs;

		$this->db = $db;
		$this->einvoicing = new EInvoicing($this->db);

		$langs->load('einvoicing@einvoicing');
	}


	/**
	 * Get the status of the e-invoicing system
	 *
	 * Tells whether the module is configured, which Access Point it talks to and whether a token is stored for it,
	 * whether the company setup is complete enough to issue e-invoices, and how the synchronization is doing.
	 * Nothing here calls the Access Point unless checkremote is set.
	 *
	 * @param	int		$checkremote	1 to also call the health check of the Access Point (needs the e-invoicing write permission, since it may refresh the token and writes the call log)
	 * @return	array<string,mixed>		Status of the e-invoicing system
	 * @phan-return array{module:array{version:string,enabled:bool},configured:bool,mode:string,access_point:array{code:string,name:string,available:bool,generation_only:bool,token:array{stored:bool,expired:bool,expires_at:?int}},protocol:array{code:string,profile:string},company:array{electronic_address:string,country_code:string,configuration:array{result:int,messages:string[]}},synchronization:array{last_flow_update:?int,pending_flows:int,scheduled_job:array{state:string,enabled:bool,last_run:?int,next_run:?int}},remote_check:?array{reachable:bool,message:string}}
	 * @phpstan-return array{module:array{version:string,enabled:bool},configured:bool,mode:string,access_point:array{code:string,name:string,available:bool,generation_only:bool,token:array{stored:bool,expired:bool,expires_at:?int}},protocol:array{code:string,profile:string},company:array{electronic_address:string,country_code:string,configuration:array{result:int,messages:string[]}},synchronization:array{last_flow_update:?int,pending_flows:int,scheduled_job:array{state:string,enabled:bool,last_run:?int,next_run:?int}},remote_check:?array{reachable:bool,message:string}}
	 *
	 * @url	GET status
	 *
	 * @throws	RestException	403		Not allowed
	 */
	public function getSystemStatus($checkremote = 0)
	{
		global $mysoc;

		if (!DolibarrApiAccess::$user->hasRight('einvoicing', 'read')) {
			// @phan-suppress-next-line PhanTypeMismatchArgument (the PHPDoc of RestException types the code as a string on the older cores)
			throw new RestException(403);	// @phpstan-ignore argument.type (the PHPDoc of RestException types the code as a string on the older cores, 18.0 among them)
		}
		if ($checkremote && !DolibarrApiAccess::$user->hasRight('einvoicing', 'write')) {
			// @phan-suppress-next-line PhanTypeMismatchArgument (same as above)
			throw new RestException(403, 'Parameter checkremote needs the e-invoicing write permission');	// @phpstan-ignore argument.type (same as above)
		}

		$providerCode = getDolGlobalString('EINVOICING_PDP');
		$provider = null;
		if ($providerCode !== '' && $providerCode !== '-1') {
			$manager = new PDPProviderManager($this->db);
			$provider = $manager->getProvider($providerCode);
		} else {
			$providerCode = '';
		}

		// Never the token itself: only whether there is one and until when it is valid.
		$token = array('stored' => false, 'expired' => true, 'expires_at' => null);
		if ($provider instanceof AbstractPDPProvider) {
			$tokenData = $provider->getTokenData();
			$token['stored'] = !empty($tokenData['token']);
			$token['expired'] = $provider->isTokenExpired();
			$token['expires_at'] = empty($tokenData['token_expires_at']) ? null : (int) $tokenData['token_expires_at'];
		}

		$companyCheck = $this->einvoicing->validateMyCompanyConfiguration();

		$syncHealth = einvoicingSyncJobHealth($this->db);

		$result = array(
			'module' => array(
				'version' => $this->getModuleVersion(),
				'enabled' => isModEnabled('einvoicing'),
			),
			'configured' => ($this->einvoicing->checkModulePrerequisites() > 0),
			'mode' => getDolGlobalInt('EINVOICING_LIVE') ? 'production' : 'test',
			'access_point' => array(
				'code' => $providerCode,
				'name' => ($provider instanceof AbstractPDPProvider) ? (string) $provider->name : '',
				'available' => ($provider instanceof AbstractPDPProvider),
				'generation_only' => (bool) getDolGlobalInt('EINVOICING_ONLY_GENERATE'),
				'token' => $token,
			),
			'protocol' => array(
				'code' => getDolGlobalString('EINVOICING_PROTOCOL'),
				'profile' => getDolGlobalString('EINVOICING_XML_PROFILE'),
			),
			'company' => array(
				'electronic_address' => $this->einvoicing->getSellerCommunicationURI(0),
				'country_code' => (string) $mysoc->country_code,
				'configuration' => array(
					// 1 = complete, 0 = warnings only, -1 = errors that prevent issuing e-invoices
					'result' => (int) $companyCheck['res'],
					'messages' => $this->htmlMessageToList($companyCheck['message']),
				),
			),
			'synchronization' => array(
				'last_flow_update' => $this->getLastFlowUpdate($providerCode),
				'pending_flows' => $this->countPendingFlows(),
				'scheduled_job' => array(
					'state' => einvoicingSyncJobState($syncHealth),
					'enabled' => $syncHealth !== null && $syncHealth['enabled'],
					'last_run' => ($syncHealth !== null && $syncHealth['datelastrun'] > 0) ? $syncHealth['datelastrun'] : null,
					'next_run' => ($syncHealth !== null && $syncHealth['datenextrun'] > 0) ? $syncHealth['datenextrun'] : null,
				),
			),
			'remote_check' => null,
		);

		if ($checkremote) {
			if ($provider instanceof AbstractPDPProvider) {
				$health = $provider->checkHealth();
				// The providers do not agree on the code: true for some, the HTTP code 200 for others.
				$statusCode = $health['status_code'] ?? false;
				$result['remote_check'] = array(
					'reachable' => ($statusCode === true || (int) $statusCode === 200),
					'message' => dol_string_nohtmltag((string) ($health['message'] ?? '')),
				);
			} else {
				$result['remote_check'] = array(
					'reachable' => false,
					'message' => 'No Access Point is configured',
				);
			}
		}

		return $result;
	}


	/**
	 * Date of the most recent flow update received from the Access Point, for the current entity.
	 *
	 * Same source as AbstractPDPProvider::getLastSyncDate(), which the synchronization starts from.
	 *
	 * @param	string	$providerCode	Code of the Access Point (EINVOICING_PDP)
	 * @return	?int					Timestamp, null when nothing was synchronized yet
	 */
	private function getLastFlowUpdate($providerCode)
	{
		global $conf;

		if ($providerCode === '') {
			return null;
		}

		$sql = "SELECT MAX(updatedat) as last_update FROM ".$this->db->prefix()."einvoicing_document";
		$sql .= " WHERE provider = '".$this->db->escape((string) preg_replace('/ViaPartner$/', '', $providerCode))."'";
		$sql .= " AND entity = ".((int) $conf->entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return ($obj && !empty($obj->last_update)) ? (int) $this->db->jdate($obj->last_update) : null;
	}

	/**
	 * Number of received flows the synchronization could not process and that wait for a manual action.
	 *
	 * @return	int
	 */
	private function countPendingFlows()
	{
		global $conf;

		$sql = "SELECT COUNT(rowid) as nb FROM ".$this->db->prefix()."einvoicing_sync_pending";
		$sql .= " WHERE status = ".((int) EInvoicingSyncPending::STATUS_PENDING);
		$sql .= " AND entity = ".((int) $conf->entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return 0;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ? (int) $obj->nb : 0;
	}

	/**
	 * Version of the module, as its descriptor declares it.
	 *
	 * @return	string
	 */
	private function getModuleVersion()
	{
		require_once __DIR__.'/../core/modules/modEInvoicing.class.php';
		$module = new modEInvoicing($this->db);

		return (string) $module->version;
	}

	/**
	 * Turn a message built for the setup pages (lines separated by <br>) into a list of plain text lines.
	 *
	 * @param	string	$html	Message
	 * @return	string[]
	 */
	private function htmlMessageToList($html)
	{
		$lines = array_map(function ($line) {
			return trim(dol_string_nohtmltag($line));
		}, preg_split('/<br\s*\/?>/i', (string) $html) ?: array());

		return array_values(array_filter($lines, function ($line) {
			return $line !== '';
		}));
	}
}
