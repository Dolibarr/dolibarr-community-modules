<?php
/* Copyright (C) 2025       Laurent Destailleur         <eldy@users.sourceforge.net>
 * Copyright (C) 2026       Jose Martinez               <jose.martinez@pichinov.com>
 * Copyright (C) 2025       Mohamed DAOUD               <mdaoud@dolicloud.com>
 * Copyright (C) 2026       Frédéric France             <frederic.france@free.fr>
 * Copyright (C) 2026       Alexandre Spangaro          <alexandre@inovea-conseil.com>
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
 * \file    einvoicing/class/providers/EsalinkPDPProvider.class.php
 * \ingroup einvoicing
 * \brief   Esalink PDP provider integration class
 */

dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
dol_include_once('einvoicing/class/protocols/ProtocolManager.class.php');
dol_include_once('einvoicing/class/call.class.php');
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/lib/einvoicing.lib.php');
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';


/**
 * Class to manage Esalink PDP provider integration.
 */
class EsalinkPDPProvider extends AbstractPDPProvider
{
	/**
	 * @var string		Name
	 */
	public $name = 'Esalink';

	/**
	 * @var string		Help to get credentials and set up the provider configuration.
	 */
	public $helpToGetCredentials = '';

	/**
	 * Highest number of search batches a single synchronization walks through: a backstop, reported when reached.
	 *
	 * @const int
	 */
	const MAX_SYNC_BATCHES = 50;


	/**
	 * Constructor
	 *
	 * Load setup properties and last token.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs;

		parent::__construct($db);

		$this->config = array(
			'provider_url' => 'https://hubtimize.fr',
			'prod_auth_url' => 'https://hubtimize.fr/api/orchestrator/v1/',
			'prod_api_url' => 'https://hubtimize.fr/api/orchestrator/v1/',
			'test_auth_url' => 'https://ppd.hubtimize.fr/api/orchestrator/v1/',
			'test_api_url' => 'https://ppd.hubtimize.fr/api/orchestrator/v1/',
			// The AFNOR Directory Service (XP Z12-013) is served from the same base as the flows on this
			// platform, so the recipient reachability pre-check of AbstractPDPProvider works here too.
			'prod_afnor_directory_url' => 'https://hubtimize.fr/api/orchestrator/v1/',
			'test_afnor_directory_url' => 'https://ppd.hubtimize.fr/api/orchestrator/v1/',
			'username' => getDolGlobalString('EINVOICING_ESALINK_USERNAME'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : '')),
			'password' => getDolGlobalString('EINVOICING_ESALINK_PASSWORD'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : '')),
			'api_key'  => getDolGlobalString('EINVOICING_ESALINK_API_KEY'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : '')),
			'dol_prefix' => 'EINVOICING_ESALINK',
			'has_validator' => 0,
			'live' => getDolGlobalInt('EINVOICING_LIVE', 0)
		);


		$this->helpToGetCredentials = $langs->trans("EINVOICING_ESALINKP_HELP_CREDENTIAL1");
		$this->helpToGetCredentials .= '<br>' . $langs->trans("EINVOICING_ESALINKP_HELP_CREDENTIAL2", '{s1}');

		// Retrieve and complete the OAuth token information from the database
		$this->tokenData = $this->fetchOAuthTokenDB(getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));

		/*
		$exchangeProtocolConf = getDolGlobalString('EINVOICING_PROTOCOL');
		$ProtocolManager = new ProtocolManager($this->db);
		$this->exchangeProtocol = $ProtocolManager->getProtocol($exchangeProtocolConf);
		*/
	}


	/**
	 * Set the setup factory specific to the provider.
	 *
	 * @param FormSetup $formSetup 			The form setup object to initialize
	 * @param string 	$prefix 			The prefix for configuration keys
	 * @param string 	$prefixenv 			The prefix for environment variable keys
	 * @param array 	$providersConfig 	The array containing providers configuration
	 * @param array 	$TFieldProtocols 	The array of available protocols to set in the select field
	 * @param array 	$TFieldProfiles 	The array of available profiles to set in the select field
	 * @return void
	 */
	public function initFormSetup(&$formSetup, $prefix, $prefixenv, $providersConfig, $TFieldProtocols, $TFieldProfiles)
	{
		global $langs, $mysoc;

		$tokenData = $this->getTokenData();

		$langs->load("oauth");

		// Set content of the help page
		$url = $providersConfig[getDolGlobalString('EINVOICING_PDP')][$prefixenv . '_account_admin_url'];
		$urltosubscribe = img_picto('', 'url', 'class="pictofixedwidth"') . '<a href="' . $url . '" target="_new">' . $url . '</a>';

		if (empty($tokenData['token'])) {
			$this->helpToGetCredentials = str_replace('{s1}', $urltosubscribe, $this->helpToGetCredentials);

			$this->helpToGetCredentials = '<div class="formborderx info">' . $this->helpToGetCredentials . '</div>';
		} else {
			$this->helpToGetCredentials = '<div class="green greenborder">';
			$this->helpToGetCredentials .= '<center>';
			$this->helpToGetCredentials .= $langs->trans("YourSoftwareSeemsConnectedWith", strtoupper($this->name));
			$this->helpToGetCredentials .= ' <a href="'.$this->config['provider_url'].'" target="_blank">('.$this->config['provider_url'].')</a>';
			$this->helpToGetCredentials .= '<br><br>' . img_picto('', 'delete', 'class="pictofixedwidth"') . '<a href="' . $_SERVER["PHP_SELF"] . '?action=delete' . $prefix . "TOKEN&token=" . newToken() . '">' . $langs->trans("ClickHereToRemoveConnection") . '</a>';
			$this->helpToGetCredentials .= '</center>';
			$this->helpToGetCredentials .= '</div>';
		}


		// E-Invoice ID
		$item = $formSetup->newItem($prefix . 'ROUTING_ID');
		$item->nameText = $langs->transnoentities('EINVOICING_ROUTING_ID');
		$item->helpText = $langs->transnoentities('EINVOICING_ROUTING_ID_HELP');
		$item->helpText .= '<br><br>'.img_picto('', 'warning').' '.$langs->trans('WarningIfYouSetAnIDItMustExistsInAnnuary');
		// @phan-suppress-next-line PhanTypeMismatchArgumentNullable
		$item->fieldAttr['placeholder'] = idprof($mysoc);
		$item->fieldParams['isMandatory'] = 0;
		$item->fieldAttr['autocomplete'] = "new-password";
		$item->cssClass = 'minwidth300';

		// Setup conf to choose a protocol of exchange
		/* Moved into the tab "Options"
		$item = $formSetup->newItem('EINVOICING_PROTOCOL')->setAsSelect($TFieldProtocols);
		$item->helpText = $langs->transnoentities('EINVOICING_PROTOCOL_HELP');
		$item->defaultFieldValue = 'FACTURX';
		$item->cssClass = 'minwidth500';
		$item->fieldParams['trClass'] = 'advancedoption';
		*/

		// Setup conf to choose a profil of exchange
		// $item = $formSetup->newItem('EINVOICING_PROFILE')->setAsSelect($TFieldProfiles);
		// $item->helpText = $langs->transnoentities('EINVOICING_PROFILE_HELP');
		// $item->defaultFieldValue = 'EN16931';
		// $item->cssClass = 'minwidth500';
		// $item->fieldParams['trClass'] = 'advancedoption';

		// Client ID
		$item = $formSetup->newItem($prefix . 'USERNAME'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
		$item->nameText = $langs->transnoentities('EINVOICING_CLIENT_ID');
		$item->cssClass = 'minwidth500';
		$item->fieldAttr['autocomplete'] = "new-password";

		// Client secret
		$item = $formSetup->newItem($prefix . 'PASSWORD'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
		if (method_exists($item, 'setAsGenericPassword')) {
			$item->setAsGenericPassword();
		} else {
			// Dolibarr 18/19 fallback: setAsGenericPassword() does not exist yet.
			// Force a masked password input so the secret is not displayed in clear text.
			$item->fieldAttr['type'] = 'password';
		}
		$item->fieldAttr['autocomplete'] = "new-password";
		$item->nameText = $langs->transnoentities('EINVOICING_CLIENT_SECRET');
		$item->cssClass = 'minwidth500';
		$this->storeThisFieldEncrypted($item);

		// API_KEY
		$item = $formSetup->newItem($prefix . 'API_KEY'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
		$item->nameText = $langs->transnoentities('EINVOICING_API_KEY');
		$item->cssClass = 'minwidth500';
		$this->storeThisFieldEncrypted($item);

		// Token
		if (getDolGlobalString($prefix . 'API_KEY'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''))) {
			$texttoshow = $langs->trans('ConnectTo').' ('.$langs->trans('generateAccessToken').')';
			$urltogeneratetoken = $_SERVER["PHP_SELF"] . "?action=set" . $prefix . "TOKEN&token=" . newToken();

			$item = $formSetup->newItem($prefix . 'TOKEN'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
			$item->nameText = $langs->trans('EInvAccessToken');
			$item->cssClass = 'maxwidth500 ';
			$item->fieldOverride = "";
			if (!empty($tokenData['token'])) {
				$item->fieldOverride = htmlspecialchars('**************' . substr($tokenData['token'], -4));

				if (!empty($tokenData['token_expires_at'])) {
					$item->fieldOverride .= ' &nbsp; <span class="opacitymedium hideonsmartphone">(' . $langs->trans("Until") . ' ' . dol_print_date($tokenData['token_expires_at'], 'dayhoursec', 'tzuserrel') . ')</span>';
				}
				//var_dump($tokenData);
			}
			if (empty($tokenData['token'])) {
				$item->fieldOverride .= '<a class="reposition" href="' . $urltogeneratetoken . '">' . $texttoshow . '<i class="fa fa-key paddingleft"></i></a>';
			}
			if (!empty($tokenData['token'])) {
				$item->fieldOverride .= ' &nbsp; &nbsp; &nbsp; <a class="reposition" href="' . $urltogeneratetoken . '"><i class="fa fa-key paddingright"></i>' . $langs->trans('reGenerateAccessToken') . '</a>';
			}

			if (!empty($tokenData['token'])) {
				$item->fieldOverride .= ' &nbsp; &nbsp; <a class="reposition" href="' . $_SERVER["PHP_SELF"] . "?action=delete" . $prefix . "TOKEN&token=" . newToken() . '">' . img_picto($langs->trans("Delete"), 'delete') . '</a>';
			}
		}

		if (!empty($tokenData['token'])) {
			// Actions
			$item = $formSetup->newItem($prefix . 'ACTIONS');
			$item->nameText = "&nbsp;";

			$item->fieldOverride .= '<a class="reposition" href="' . $_SERVER["PHP_SELF"] . "?action=call" . $prefix . "HEALTHCHECK&token=" . newToken() . '"><i class="fa fa-heartbeat pictofixedwidth centerimp"></i>' . $langs->trans('testConnection') . ' (Healthcheck)</a><br>';
			$item->cssClass = 'minwidth500';

			if ($tokenData['token'] && getDolGlobalString('EINVOICING_PROTOCOL')) {
				if (getDolGlobalString('EINVOICING_LIVE')) {
					$item->fieldOverride .= '<span class="opacitymedium" title="'.$langs->trans("DisabledInProductionMode").'"><i class="fa fa-file pictofixedwidth centerimp"></i>' . $langs->trans('generateSendSampleInvoice') . '</span><br>';
				} else {
					if (getDolGlobalInt('EINVOICING_ALLOW_DEVTOOLS')) {
						$item->fieldOverride .= '<a class="reposition" href="' . $_SERVER["PHP_SELF"] . "?action=make" . $prefix . "sampleinvoice&token=" . newToken() . '"><i class="fa fa-file pictofixedwidth centerimp"></i>' . $langs->trans('generateSampleInvoice') . '</a><br>';
					}
					$item->fieldOverride .= '<a class="reposition" href="' . $_SERVER["PHP_SELF"] . "?action=makesend" . $prefix . "sampleinvoice&token=" . newToken() . '"><i class="fa fa-file pictofixedwidth centerimp"></i>' . $langs->trans('generateSendSampleInvoice') . '</a><br>';
				}
			}

			// Check your ID in E-Invoice Annuary
			$showannuary = 0;
			$idtocheck = '';
			if ($mysoc->country_code == 'FR') {
				$showannuary++;

				$item->fieldOverride .= '<i class="fa fa-list-alt pictofixedwidth centerimp"></i>'.$langs->trans('CheckYourIDInEInvoiceAnnuary');

				$einvoicing = new EInvoicing($this->db);
				$idtocheck = (string) $einvoicing->getSellerCommunicationURI(0);

				if (getDolGlobalString('EINVOICING_LIVE')) {
					$item->fieldOverride .= ': <a class="reposition" href="https://facturation.chorus-pro.gouv.fr/annuaire/#/" target="_blank">' . $langs->trans('FrenchGovAnnuary') . '</a>';
				}
			}
			if (!getDolGlobalString('EINVOICING_LIVE')) {
				if ($showannuary) {
					$item->fieldOverride .= ' - ';
				}
				$item->fieldOverride .= '<a class="reposition" href="https://test-directory.peppol.eu/public/locale-en_US/menuitem-search?q='.urlencode($idtocheck).'&mode=fr&env=sandbox" target="_blank">' . $langs->trans('PeppolTestAnnuary') . '</a>';
			}
		}
	}

	/**
	 * Validate configuration parameters before API calls.
	 *
	 * @param 	int		$mode 	0 check that user/pass is set, 1 check that api key is set
	 * @return 	bool 			True if configuration is valid.
	 */
	public function validateConfiguration($mode = 1)
	{
		global $langs;

		$error = array();
		if ($mode == 0) {
			if (empty($this->config['username'])) {
				$langs->loadLangs(array("main", "oauth"));
				$error[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('EINVOICING_CLIENT_ID'));
			}
			if (empty($this->config['password'])) {
				$langs->loadLangs(array("main", "oauth"));
				$error[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('EINVOICING_CLIENT_SECRET'));
			}
		} elseif ($mode == 1) {
			if (empty($this->config['api_key'])) {
				$error[] = $langs->trans('ApiKeyIsRequired');
			}
		}

		if (!empty($error)) {
			$this->errors[] = $langs->trans("CheckPdpConfiguration");
			$this->errors = array_merge($this->errors, $error);
		}
		return empty($error);
	}

	/**
	 * Get access token from OAUth server and save it into database.
	 * This erase old token.
	 *
	 * @return string|null 		Access token or null on failure.
	 * @see getTokenData() to get current token in memory (loaded by fetchOAuthTokenDB in constructor)
	 */
	public function getAccessToken()
	{
		global $langs;

		$extraHeaders = [];

		// OAuth2 client_credentials — RFC 6749, application/x-www-form-urlencoded
		// Replace old POST /v1/token (JSON username/password) disabled since v1.2.6 (2026-07).
		// grant_type is REQUIRED by RFC 6749 section 4.4.2 whatever the client authentication method is:
		// without it the endpoint answers 400 and no token is ever issued. Credentials go in the body, or in
		// an HTTP Basic header (RFC 6749 section 2.3.1) with ESALINK_AUTHENT_USING_BASIC_AUTH, never in both.
		if (getDolGlobalString('ESALINK_AUTHENT_USING_BASIC_AUTH')) {
			$param = http_build_query(array(
				'grant_type'    => 'client_credentials',
			));
			$extraHeaders["Authorization"] = "Basic ".base64_encode(urlencode($this->config['username']).":".urlencode($this->config['password']));
		} else {
			$param = http_build_query(array(
				'grant_type'    => 'client_credentials',
				'client_id'     => $this->config['username'],
				'client_secret' => $this->config['password'],
			));
		}

		$extraHeaders['Content-Type'] ='application/x-www-form-urlencoded';

		$response = $this->callApi("oauth2/token", "POSTALREADYFORMATED", $param, $extraHeaders, 'get_access_token');

		$status_code = $response['status_code'];
		$body = $response['response'];

		if ($status_code == 200 && isset($body['access_token']) && isset($body['expires_in'])) {
			$this->saveOAuthTokenDB($body['access_token'], $body['refresh_token'] ?? '', $body['expires_in']);

			return $body['access_token'];
		} else {
			$this->errors[] = $langs->trans("FailedToRetrieveAccessToken");
			return null;
		}
	}

	/**
	 * Refresh access token.
	 *
	 * @return string|null New access token or null on failure.
	 */
	public function refreshAccessToken()
	{
		// Get access token from OAUth server and save it into database.
		$result = $this->getAccessToken();

		return $result;
	}

	/**
	 * Perform a health check call for PDP provider.
	 *
	 * @return array Contains 'status' (bool) and 'message' (string)
	 */
	public function checkHealth()
	{
		global $langs;

		$response = $this->callApi("healthcheck", "GET", false, [], 'healthcheck');		// This include the refresh of token
		$returnarray = array();

		$nameOfAccessPoint = getDolGlobalString('EINVOICING_PDP');
		$nameOfAccessPoint = preg_replace('/ViaPartner/', '', $nameOfAccessPoint);

		if ($response['status_code'] === 200) {
			$returnarray['status_code'] = true;
			$returnarray['message'] = $langs->trans('APApiReachable', $nameOfAccessPoint);
		} else {
			$returnarray['status_code'] = false;
			$returnarray['message'] = $langs->trans('APApiNotReachable', $nameOfAccessPoint) . ' (HTTP ' . ($response['status_code'] ?? 'N/A') . ')' . (!empty($response['response']) ? ' - ' . $response['response'] : '');
		}

		return $returnarray;
	}

	/**
	 * Retrieve and format remote account/company information from the provider and peppol directory, if available,
	 * for display to the user.
	 *
	 * @return array{status_code:int,message:string}
	 */
	public function getRemoteInfo()
	{
		return array(
			'status_code' => -1,
			'message' => 'Not yet implemented',
		);
	}

	/**
	 * Validate an electronic invoice file using the provider validation service.
	 *
	 * @param 	int 	$idinvoice 	ID of the invoice to validate
	 * @param 	string 	$filePath 	Path to the invoice file to validate
	 * @return 	array|string 		Validation result or error message.
	 */
	public function validateEInvoiceFile($idinvoice, $filePath)
	{
		global $langs;

		if (empty($this->config['has_validator']) || $this->config['has_validator'] != 1) {
			return array('res' => -1, 'message' => $langs->trans('NoAvailableValidatorforThisAccessPoint'));
		}

		return array('res' => 0, 'message' => $langs->trans('Skipped'));
	}

	/**
	 * Send an electronic invoice.
	 *
	 * This function send an invoice to PDP
	 *
	 * @param	Facture		$object 	Invoice object
	 * @return 	false|string|array{res:int<-1,-1>,message:string}   flowId if the invoice was successfully sent, false otherwise.
	 */
	public function sendInvoice($object)
	{
		global $conf, $langs;

		$outputLog = array(); // Feedback to display

		$filename = dol_sanitizeFileName($object->ref);
		$filedir = $conf->invoice->multidir_output[$object->entity ?? $conf->entity] . '/' . dol_sanitizeFileName($object->ref);
		switch (getDolGlobalString('EINVOICING_PROTOCOL')) {
			case 'FACTURX':
				$suffix = '_facturx.pdf';
				$mime_type = 'application/pdf';
				$flowSyntax = 'Factur-X';
				break;
			case 'CII':
				$suffix = '_cii.xml';
				$mime_type = 'application/xml';
				$flowSyntax = 'CII';
				break;
			default:
				$suffix = '_facturx.pdf';
				$mime_type = 'application/pdf';
				$flowSyntax = 'Factur-X';
		}
		$invoice_path = $filedir . '/' . $filename . $suffix;

		if (!file_exists($invoice_path)) {
			$this->errors[] = "Electronic Invoice file not found";
			return false;
		}

		$file_info = pathinfo($invoice_path);

		// UUID used to correlate our logs with the ones of the Access Point. The flow API declares
		// Request-Id as a header, not as a query parameter: put in the URL it is simply ignored, so
		// the correlation it exists for was never established. callApi() records it in the call log.
		$uuid = $this->generateUuidV4();

		// Format AP resource Url
		$resource = 'flows';

		// Extra headers
		$extraHeaders = [
			'Content-Type' => 'multipart/form-data',
			'Request-Id' => $uuid,
		];

		// Params
		// The profile is declared from what the document actually carries, never hardcoded, so the
		// declaration cannot contradict the transmitted file (issue #395). Empty means "omit it",
		// which both platforms accept and which is the only correct answer for a profile that has
		// no AFNOR flowProfile of its own.
		$flowInfo = [
			"flowSyntax" => $flowSyntax,			// CII or Factur-X
			"trackingId" => $object->ref,
			"name" => "Invoice_" . $object->ref,
			"sha256" => hash_file('sha256', $invoice_path)
		];

		$flowProfile = $this->resolveFlowProfile($invoice_path);
		if ($flowProfile !== '') {
			$flowInfo = array("flowProfile" => $flowProfile) + $flowInfo;
		}

		$params = [
			'flowInfo' => json_encode($flowInfo),
			'file' => new CURLFile($invoice_path, $mime_type, basename($invoice_path))
		];

		$response = $this->callApi($resource, "POSTALREADYFORMATED", $params, $extraHeaders, 'send_invoice');

		if ($response['status_code'] == 200 || $response['status_code'] == 202) {
			$flowId = $response['response']['flowId'] ?? '';
			$callId = $response['id'];
			$callRef = $response['call_id'];

			/**
			 * Document validation on the PDP side may take some time, so we initially set the status to
			 * "Sent", then make an additional call to retrieve the acknowledgment information:
			 * - If the validation is successful, we update the status to "Sent (awaiting acknowledgment)".
			 * - If the PDP validation fails, we set the status to "Error".
			 * If no response is available yet, we wait for the next synchronization.
			 **/

			// Update einvoice status with awaiting validation
			$einvoicing = new EInvoicing($this->db);
			$einvoicing->insertOrUpdateExtLink($object->id, $object->element, $flowId, EInvoicing::STATUS_AWAITING_VALIDATION, $object->ref);

			// Call the API to retrieve flow details and check the validation status.
			// A short delay is applied to allow the PDP time to process the document.
			$resource = 'flows/' . $flowId;
			$urlparams = array(
				'docType' => 'Metadata',
			);
			$resource .= '?' . http_build_query($urlparams);
			$response = $this->callApi(
				$resource,
				"GET",
				false,
				['Accept' => 'application/octet-stream'],
				'check_invoice_validation'
			);

			if ($response['status_code'] != 200 && $response['status_code'] != 202) {
				return array('res' => -1, 'message' => "FlowId: " . $flowId . " - Failed to retrieve flow details");
			}

			// Process flow data
			$flowData = array();
			try {
				$flowData = json_decode($response['response'], true);
			} catch (Exception $e) {
				return array('res' => -1, 'message' => "FlowId: " . $flowId . " - Failed to parse the json answer");
			}

			// Update einvoice status with received validation result
			$syncStatus = $einvoicing::STATUS_AWAITING_VALIDATION;
			$ack_statusLabel = $flowData['acknowledgement']['status'] ?? '';
			if ($ack_statusLabel) {
				$syncStatus = $einvoicing->getDolibarrStatusCodeFromPdpLabel($ack_statusLabel);
			}
			$syncRef = $flowData['trackingId'] ?? '';
			$syncComment = $flowData['acknowledgement']['details'][0]['reasonMessage'] ?? '';
			$einvoicing->insertOrUpdateExtLink($object->id, $object->element, $flowId, $syncStatus, $syncRef, $syncComment);

			// Log an event in the invoice timeline
			$eventLabel = "EINVOICING - Status: " . $ack_statusLabel;
			$eventLabel .= " - " . $callRef;

			$eventMessage = "EINVOICING - Status: " . $ack_statusLabel . (!empty($syncComment) ? " - " . $syncComment : "");
			$eventMessage .= "\nFlowID=" . $flowId;
			$eventMessage .= "\nCallID " . $callRef;

			$resLogEvent = $this->addEvent('STATUS', $eventLabel, $eventMessage, $object);
			if ($resLogEvent < 0) {
				dol_syslog(__METHOD__ . " Failed to log event for flowId: {$flowId}", LOG_WARNING);
			}

			return $flowId;
		} else {
			$this->error = $langs->trans("ErrorSendingInvoiceToPDP");
			$this->error .= '<br>HTTP ' . $response['status_code'];
			if (!empty($response['errorCode'])) {
				$this->error .= ' - ' . $response['errorCode'] . (empty($response['errorMessage']) ? '' : ' - ' . $response['errorMessage']);
			}
			if (!empty($response['curl_error_no'])) {
				$this->error .= ' - Curl error ' . $response['curl_error_no'] . (empty($response['curl_error_msg']) ? '' : ' - ' . $response['curl_error_msg']);
			}
			$this->errors[] = $this->error;
			return false;
		}
	}

	/**
	 * Send a sample electronic invoice for testing purposes.
	 * This function generates a sample invoice and sends it to PDP
	 *
	 * @param 	int<0,1>		$onlymake		1=to only make the sample
	 * @return 	string[]|0	 					Array of messages if the invoice was successfully sent, 0 otherwise.
	 */
	public function sendSampleInvoice($onlymake = 0)
	{
		global $langs;

		$outputLog = array(); // Feedback to display
		$invoice_path = null;

		// Generate sample invoice
		$einvoicing = new EInvoicing($this->db);

		try {
			if (empty($this->exchangeProtocol)) {
				$exchangeProtocolConf = getDolGlobalString('EINVOICING_PROTOCOL');
				$ProtocolManager = new ProtocolManager($this->db);
				$this->exchangeProtocol = $ProtocolManager->getProtocol($exchangeProtocolConf);
			}

			if ((float) DOL_VERSION < 24.0) {
				$resarray = $this->exchangeProtocol->generateSampleInvoiceOld($einvoicing);
			} else {
				$resarray = $this->exchangeProtocol->generateSampleInvoice($einvoicing);
			}
			if ($resarray === -1) {
				$this->errors[] = $this->exchangeProtocol->error;
				return 0;
			}
			$invoice_path = (string) $resarray['path'];
			$ref = $resarray['ref'];
		} catch (Exception $e) {
			$this->errors[] = $e->getMessage();
			return 0;
		}

		if (empty($ref) || empty($invoice_path)) {
			$this->errors[] = 'Failed to generate the sample invoice';
			return 0;
		}

		// invoice_path is something like "/.../documents/einvoicing/temp/..." or "/.../documents/facture/temp/..."

		$invoice_path = (string) $invoice_path;  // Phan workaround
		if ($invoice_path) {
			$outputLog[] = "Sample invoice generated successfully.";
		}


		// Stop here if we want just generation
		if ($onlymake) {
			return $outputLog;
		}


		$file_info = pathinfo($invoice_path);
		$fileext = $file_info['extension'] ?? ''; // Should be "pdf" or "xml" depending on the protocol
		if (strtolower($fileext) == 'pdf') {
			$mime_type = 'application/pdf';
		} else {
			$mime_type = 'text/xml';
		}

		// Format PDP resource Url
		/* The URL must be like : https://ppd.hubtimize.fr/api/orchestrator/v1/flows?Request-Id={UUID}
		$uuid = $this->generateUuidV4(); // UUID used to correlate logs between Dolibarr and PDP
		$resource = 'flows';
		$urlparams = array(
			'Request-Id' => $uuid,
		);
		$resource .= '?' . http_build_query($urlparams);
		*/

		// Extra headers
		$extraHeaders = [
			'Content-Type' => 'multipart/form-data'
		];

		// Params
		$params = [
			'flowInfo' => json_encode([
				"trackingId" => $ref,
				"name" => "Invoice_" . $ref,
				"flowSyntax" => "Factur-X",
				"flowProfile" => "CIUS",
				"sha256" => hash_file('sha256', $invoice_path)
			]),
			'file' => new CURLFile($invoice_path, $mime_type, basename($invoice_path))
		];

		$response = $this->callApi("flows", "POSTALREADYFORMATED", $params, $extraHeaders, 'send_sample_invoice');


		if ($response['status_code'] == 200 || $response['status_code'] == 202) {
			if (!is_array($response['response']) || empty($response['response']['flowId'])) {
				// Accepted, but the answer is not the JSON body the platform announces. Everything below
				// is built on that flow id, so stop here rather than call 'flows/' with nothing.
				$this->errors[] = "Sample invoice sent but the platform returned no flow id.";
				return 0;
			}
			$flowId = $response['response']['flowId'];
			$outputLog[] = "Sample invoice sent successfully.";

			// Try to retrieve flow using callback information
			$resource = 'flows/' . $flowId;
			$urlparams = array(
				'docType' => 'Original',
			);
			$resource .= '?' . http_build_query($urlparams);

			$response = $this->callApi(
				$resource,
				"GET",
				false,
				['Accept' => 'application/octet-stream'],
				'retrieve_sample_invoice'
			);

			if ($response['status_code'] == 200 || $response['status_code'] == 202) {
				include_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
				$tmpobject = new Facture($this->db);
				$output_path = getMultidirTemp($tmpobject, 'einvoicing') . '/test_retrieved_invoice.' . $fileext;

				file_put_contents($output_path, $response['response']);

				$outputLog[] = "Sample invoice retrieved successfully.";

				return $outputLog;
			} else {
				$this->errors[] = "Failed to retrieve sample invoice.";
				return 0;
			}
		} else {
			$errormsg = $langs->trans("ErrorSendingInvoiceToPDP");
			$errormsg .= '<br>HTTP ' . $response['status_code'];
			if (!empty($response['errorCode'])) {
				$errormsg .= ' - ' . $response['errorCode'] . (empty($response['errorMessage']) ? '' : ' - ' . $response['errorMessage']);
			}
			if (!empty($response['curl_error_no'])) {
				$errormsg .= ' - Curl error ' . $response['curl_error_no'] . (empty($response['curl_error_msg']) ? '' : ' - ' . $response['curl_error_msg']);
			}
			$this->error = $errormsg;
			$this->errors[] = $errormsg;
			return 0;
		}
	}

	/**
	 * Call the provider API.
	 *
	 * @param string 						$resource 	    Resource relative URL ('token', 'healthcheck', 'Flows', or others)
	 * @param 'POST'|'GET'|'HEAD'|'PUT'|'PUTALREADYFORMATED'|'POSTALREADYFORMATED'|'DELETE' $method         HTTP method (dolibarr's types)
	 * @param string|false|array<string,mixed> 	$params 	    Body of the request: a JSON encoded string, or an array carrying a CURLFile for a multipart upload. False when there is none.
	 * @param array<string, string>         $extraHeaders   Optional additional headers
	 * @param string|null                   $callType       Functional type of the API call for logging purposes (e.g., 'sync_flows', 'send_invoice')
	 *
	 * @return array{status_code:int,response:null|string|array<string,mixed>|mixed,errorCode?:string,errorMessage?:string,id?:int,call_id?:?string,curl_error_no?:int,curl_error_msg?:string}
	 */
	public function callApi($resource, $method, $params = false, $extraHeaders = [], $callType = '')
	{
		global $conf, $user;

		// Validate configuration
		if (!$this->validateConfiguration(($callType == 'get_access_token') ? 0 : 1)) {
			return array('status_code' => 400, 'response' => $this->errors);
		}

		require_once DOL_DOCUMENT_ROOT . '/core/lib/geturl.lib.php';

		$url = $this->getApiUrl(($callType == 'get_access_token') ? 'auth' : 'api') . $resource;
		if (strpos($resource, 'afnor-directory/v1/') === 0) {
			// Standardized AFNOR Directory Service (XP Z12-013). The 'afnor-directory/v1/' prefix is only a
			// routing marker used by AbstractPDPProvider::checkRecipientDirectory(): this platform serves the
			// directory from its regular versioned base, so the marker is stripped instead of appended (the
			// prefixed path itself answers 403 here).
			$url = $this->getApiUrl('afnor_directory') . substr($resource, strlen('afnor-directory/v1/'));
		}

		$httpheader = array(
			'hubtimize-api-key: ' . $this->config['api_key']
		);

		if (!isset($extraHeaders['Content-Type'])) {
			$httpheader[] = 'Content-Type: application/json';
			$httpheader[] = 'Accept: application/json';
		}

		foreach ($extraHeaders as $key => $value) {
			$httpheader[] = $key . ': ' . $value;
		}

		// check or get access token
		if ($callType != 'get_access_token') {
			if (!empty($this->tokenData['token'])) {
				if ($this->isTokenExpired()) {
					$this->refreshAccessToken(); // This will fill again $this->tokenData['token'] and save it in database
				}
			} else {
				$this->getAccessToken(); // This will fill again $this->tokenData['token'] and save it in database
			}
		}

		// Add Authorization header if we have a token
		if (!empty($this->tokenData['token']) && $callType != 'get_access_token') {
			$httpheader[] = 'Authorization: Bearer ' . $this->tokenData['token'];
		}

		/*
		if (is_array($params)){
			$params = http_build_query($params);
		}*/

		$response = getURLContent($url, $method, $params, 1, $httpheader, array('http', 'https'), 0, -1, 0, 0, array(), '_einvoicing');

		$status_code = $response['http_code'] ?? 0;
		$content = $response['content'] ?? '';
		$body = 'Error';

		if ($status_code == 200 || $status_code == 202) {
			$body = $content;
			if (!isset($extraHeaders['Accept'])) { // Json if default format
				$body = json_decode($body, true);
			}
			$returnarray = array(
				'status_code' => $status_code,
				'response' => $body
			);
		} else {
			$returnarray = array(
				'status_code' => $status_code,
				'response' => 'Error ' . $status_code . ' - ' . (string) $content
			);
			if ((string) $content === '' && !empty($response['curl_error_no'])) {
				// No answer from the access point (host name not resolved, connection refused...): the curl error
				// is the only cause, and the call log must show it rather than a bare HTTP code.
				$returnarray['response'] .= self::describeCurlError($response);
			}
			if (!empty($response['curl_error_no'])) {
				$returnarray['curl_error_no'] = $response['curl_error_no'];
			}
			if (!empty($response['curl_error_msg'])) {
				$returnarray['curl_error_msg'] = $response['curl_error_msg'];
			}
			// An error body is not always the {errorCode, errorMessage} pair this expects: a plain JSON
			// string decodes into a string, and indexing that is a fatal on PHP 8, not a warning.
			// Each key is set only when the body really carries it: callers tell "no message" from
			// "empty message" with isset(), and would otherwise report an empty error instead of
			// falling back on the HTTP code.
			$contentarray = json_decode((string) $content, true);
			if (is_array($contentarray)) {
				if (isset($contentarray['errorCode'])) {
					$returnarray['errorCode'] = (string) $contentarray['errorCode'];
				}
				if (isset($contentarray['errorMessage'])) {
					$returnarray['errorMessage'] = (string) $contentarray['errorMessage'];
				}
			}
		}

		// Log the API call through an independent connection so the trace survives a
		// rollback of the caller's transaction on error (see logCall(), issue #291).
		$logged = $this->logCall($callType, $resource, $method, $params, $returnarray['response'], $returnarray['status_code'], (string) ($extraHeaders['Request-Id'] ?? ''));
		if ($logged !== null) {
			$returnarray['id'] = $logged['id'];
			$returnarray['call_id'] = $logged['call_id'];
		}

		return $returnarray;
	}

	/**
	 * Synchronize flows with Access Point.
	 *
	 * TODO Code very similar with syncFlows of other providers
	 *
	 * @param   int   $syncFromDate     Timestamp from which to start synchronization. If 0, begins from epoch (1970-01-01).
	 * @param   int   $limit            Maximum number of flows to synchronize. 0 means no limit.
	 * @return 	bool|array{res:int, messages:string[], totalFlows?:?int, alreadyExist?:int, syncedFlows?:int, batchlimit?:int, actions?:array<string,array{actionurl:string,actioncode:string,action:string,businessmessage:string}>, details?:string[], errors?:string[]} 	True on success, false on failure along with messages, details for debugging, the errors that aborted the run, and suggested optional actions.
	 */
	public function syncFlows($syncFromDate = 0, $limit = 0)
	{
		global $db, $langs, $user;
		global $form;

		if (!is_object($form)) {
			require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
			$form = new Form($db);
		}

		// Start the run with a clean "last unprocessed invoice" diagnostic; failed flows re-create it.
		$this->clearIncomingDiagnosticFiles();

		$results_messages = array();	// result message (technical error)
		$error_messages = array();		// subset of the above holding only what made the run fail
		$actions = array();				// business message (manual action to do)

		$resource = 'flows/search';
		// Correlation id, sent as the Request-Id header of the call below and recorded in the call log.
		$uuid = $this->generateUuidV4();

		//self::$EINVOICING_LAST_IMPORT_KEY = $uuid;
		self::$EINVOICING_LAST_IMPORT_KEY = dol_print_date(dol_now(), 'dayhourlog');

		// Calculate dateafter
		if ($syncFromDate > 0) {
			$dateafter = $syncFromDate;
		} else {
			$dateafter = dol_mktime(0, 0, 0, 1, 1, 1970, 'gmt');
		}

		// First call to get a total count of flows to sync
		$params = array(
			'where' => array(
				'updatedAfter' => dol_print_date($dateafter, '%Y-%m-%dT%H:%M:%S.000Z', 'gmt')
			)
		);

		dol_syslog(__METHOD__ . " syncFlows start from " . dol_print_date($dateafter, 'standard') . " limit " . $limit, LOG_DEBUG);
		dol_syslog(__METHOD__ . " syncFlows start from " . dol_print_date($dateafter, 'standard') . " limit " . $limit, LOG_DEBUG, 0, "_einvoicing");

		// If limit is 0, we first need to get the total number of flows to sync because AP set a default limit of 25 if not specified
		if ($limit == 0) {
			$jsonparams = json_encode($params);
			$response = $this->callApi($resource, "POST", $jsonparams, array('Request-Id' => $uuid));

			$totalFlows = 0;
			if ($response['status_code'] != 200) {
				$errormessage = "Failed to retrieve flows for synchronization." . ' (' . self::describeFailedCall($response) . ')';
				$this->errors[] = $errormessage;
				$results_messages[] = $errormessage;
				$error_messages[] = $errormessage;
				return array('res' => 0, 'messages' => $results_messages, 'errors' => $error_messages);
			}

			$totalFlows = $response['response']['total'] ?? 0;
			$limit = $totalFlows;

			if ($limit == 0) {
				dol_syslog(__METHOD__ . " No flows to synchronize.", LOG_DEBUG);
				dol_syslog(__METHOD__ . " No flows to synchronize.", LOG_DEBUG, 0, "_einvoicing");

				$results_messages[] = "No flows to synchronize.";
				return array('res' => 1, 'messages' => $results_messages);
			}

			dol_syslog(__METHOD__ . " Total flows to synchronize: " . $totalFlows, LOG_DEBUG);
			dol_syslog(__METHOD__ . " Total flows to synchronize: " . $totalFlows, LOG_DEBUG, 0, "_einvoicing");
		}


		// A single call used to read the $limit oldest flows of the window: once they were all processed,
		// every run got them back and nothing moved any more (#1340). The search returns updatedAt ascending
		// with an exclusive updatedAfter, so the batches walk that cursor, as in SuperPDPProvider.
		$batchlimit = $limit;						// What the operator asked for, kept for the recap
		$maxToProcess = $limit;						// Ceiling on flows actually synchronized, 0 for none
		$batchSize = getDolGlobalInt('EINVOICING_FLOWS_SYNC_CALL_SIZE', 100);
		if ($batchSize <= 0) {
			$batchSize = 100;
		}

		$totalFlows = null;
		$error = 0;
		$alreadyExist = 0;
		$syncedFlows = 0;
		$postponedFlows = 0;	// Flows left unread on purpose, retried on the next run (see 'postponeflow')
		$pendingQueued = 0;	// Flows recorded in the manual-action queue instead of aborting the whole run
		$newProcessedFlows = 0;	// New flows processed during this run (synced or skipped), compared to $maxToProcess
		$providershort = preg_replace('/ViaPartner$/', '', (string) $this->providerName);
		dol_include_once('/einvoicing/class/einvoicingsyncpending.class.php');
		$syncPending = new EInvoicingSyncPending($db);
		$call_id = null;
		$i = 0;
		$flow = null;
		$batchNumber = 0;
		$cursor = $params['where']['updatedAfter'];

		while (true) {
			$batchNumber++;
			if ($batchNumber > self::MAX_SYNC_BATCHES) {
				$results_messages[] = "Stopped after " . self::MAX_SYNC_BATCHES . " batches, the window still holds flows. Run the synchronization again to continue.";
				break;
			}

			$params['where']['updatedAfter'] = $cursor;
			$params['limit'] = $batchSize;

			// Only the first call creates the Call row the whole run is reported on.
			$response = $this->callApi($resource, "POST", json_encode($params), array('Request-Id' => $uuid), ($batchNumber == 1 ? "synchronization" : ""));

			if ($response['status_code'] != 200) {
				$errormessage = "Failed to retrieve flows for synchronization." . ' (' . self::describeFailedCall($response) . ')';
				$this->errors[] = $errormessage;
				$results_messages[] = $errormessage;
				$error_messages[] = $errormessage;

				dol_syslog(__METHOD__ . " Failed to retrieve the list of flows for synchronization.", LOG_DEBUG, 0, "_einvoicing");
				return array('res' => 0, 'messages' => $results_messages, 'errors' => $error_messages);
			}

			if ($batchNumber == 1) {
				$call_id = $response['call_id'] ?? null;
				$totalFlows = ($response['response']['total'] ?? null);		// Count of the whole window, when given
			}

			$results = $response['response']['results'] ?? array();
			if (empty($results)) {
				break;
			}

			// The batch really returned may be smaller than the one asked for, if the platform caps it.
			$effectiveLimit = (int) ($response['response']['limit'] ?? 0);
			$effectiveLimit = ($effectiveLimit > 0 ? min($effectiveLimit, $batchSize) : $batchSize);

			// Since AP may not return flows in the order they want (by updatedAt ASC), we sort them here.
			// On the sub-second key, because the cursor moves along it.
			dol_syslog(__METHOD__ . " Sort the flows per updatedAt", LOG_DEBUG, 0, "_einvoicing");
			usort($results, function ($a, $b) {
				$cmp = strcmp(self::updatedAtSortKey($a['updatedAt'] ?? ''), self::updatedAtSortKey($b['updatedAt'] ?? ''));
				if ($cmp == 0) {	// Same updatedAt: the invoice before its lifecycle statuses, so they can find it
					$cmp = self::flowTypeSortRank($a['flowType'] ?? '') - self::flowTypeSortRank($b['flowType'] ?? '');
				}
				return $cmp;
			});

			// Clean already processed flows from the list
			$alreadyProcessedFlowIds = [];
			$flowIds = array_column($results, 'flowId');
			$sanitizedFlowIds = array();
			foreach ($flowIds as $flowId) {
				$sanitizedFlowIds[] = "'" . $db->escape($flowId) . "'";
			}
			if (count($sanitizedFlowIds)) {
				$sql = "SELECT flow_id FROM " . MAIN_DB_PREFIX . "einvoicing_document";
				$sql .= " WHERE flow_id IN (" . implode(',', $sanitizedFlowIds) . ")";
				$resql = $db->query($sql);
				if ($resql) {
					while ($obj = $db->fetch_object($resql)) {
						$alreadyProcessedFlowIds[$obj->flow_id] = $obj->flow_id;
					}
				} else {
					$errormessage = "Failed to retrieve from database the list of flows already processed. ".$this->db->lasterror();
					$this->errors[] = $errormessage;
					$results_messages[] = $errormessage;
					$error_messages[] = $errormessage;

					dol_syslog(__METHOD__ . " Failed to retrieve flows already processed among the list of flows received. ".$this->db->lasterror(), LOG_DEBUG, 0, "_einvoicing");
					return array('res' => 0, 'messages' => $results_messages, 'errors' => $error_messages);
				}
			}

			// Loop on each flow received in list
			$i = 0;
			foreach ($results as $flow) {
				$i++;
				if (in_array($flow['flowId'], $alreadyProcessedFlowIds)) {
					dol_syslog(__METHOD__ . " #" . $i . " Flow " . $flow['flowId'] . " already processed, discard it.", LOG_DEBUG, 0, "_einvoicing");
					$alreadyExist++;
					continue;
				}

				$rescode = '';
				try {
					// Process flow

					dol_syslog(__METHOD__ . " #" . $i . " Process flow " . $flow['flowId'], LOG_DEBUG, 0, "_einvoicing");

					// Do a unitary sync of flow $flow['flowId'] instead the global transaction $call_id
					$res = $this->syncFlow($flow['flowId'], $call_id);

					// If res < 0, rollback
					if ($res['res'] < 0) {
						// also queue flows carrying 'manualaction' => 1 (e.g. a reason returned by a hook),
						// not only the official postponeflow ones, so a blocked flow does not stall the whole batch.
						if (getDolGlobalInt('EINVOICING_ENABLE_POSTPONE_FLOWS') && (!empty($res['postponeflow']) || !empty($res['manualaction']))) {
							// This flow could not be read, but nothing was stored for it: it stays pending and
							// the next synchronization will try it again, so no invoice is lost. Report it with
							// the action to do and carry on, instead of stalling this batch - and every flow
							// behind it - on a problem that has to be fixed on the access point side anyway.
							$actions[$res['actioncode']] = array(
								'actionurl' => ($res['actionurl'] ?? ''),
								'actioncode' => $res['actioncode'],
								'action' => $res['action'],
								// A postponed flow says itself what happened when it can: only the caller knows
								// whether the document was unreadable or referenced an invoice that is missing.
								'businessmessage' => (empty($res['businessmessage']) ? $langs->transnoentitiesnoconv("CantReadTheDocumentOfTheImportedInvoice", dol_escape_htmltag((string) $flow['flowId'])) : $res['businessmessage'])
									. $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help')
							);

							dol_syslog(__METHOD__ . " Flow " . $flow['flowId'] . " postponed: " . $res['message'], LOG_WARNING, 0, "_einvoicing");
							$results_messages[] = "Flow " . dol_escape_htmltag((string) $flow['flowId']) . " postponed, it will be retried on the next synchronization: " . einvoicingSafeMessageHtml((string) $res['message']);

							$postponedFlows++;
							continue;
						}

						// Same persistent manual-action queue as SuperPDPProvider: when
						// EINVOICING_ENABLE_MANUAL_ACTION_QUEUE is on, a manual-action business error
						// (missing product/thirdparty, bad amount, or any 'manualaction' => 1 reason
						// returned by a hook) is recorded in einvoicing_sync_pending and the batch
						// carries on instead of aborting at this flow.
						if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE')
							&& (in_array($res['actioncode'] ?? '', array('THIRDPARTY_NOT_FOUND', 'PRODUCT_NOT_FOUND', 'DEFAULT_ROUTING_MIXED_UNSET', 'SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT')) || !empty($res['manualaction']))) {
							$manualactions = array();
							if (!empty($res['allactiondata']) && is_array($res['allactiondata'])) {
								foreach ($res['allactiondata'] as $akey => $adata) {
									if (!empty($adata['url'])) {
										$manualactions[] = array('key' => $akey, 'url' => $adata['url'], 'label' => ($adata['label'] ?? ''));
									}
								}
							} elseif (!empty($res['actionurl'])) {
								$manualactions[] = array('key' => (($res['actioncode'] ?? '') == 'THIRDPARTY_NOT_FOUND' ? 'createthirdparty' : 'create'), 'url' => $res['actionurl'], 'label' => '');
							}
							$rescode = $res['actioncode'] ?? '';
							$syncPending->queueFromFlow($flow, $providershort, $rescode, ($res['message'] ?? ''), $manualactions, $user, ($res['action'] ?? ''), ($res['actiondata'] ?? array()));
							dol_syslog(__METHOD__ . " Flow " . $flow['flowId'] . " queued for manual action (" . $rescode . "), synchronization continues.", LOG_WARNING, 0, "_einvoicing");
							$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " queued for manual action (" . $rescode . "): " . einvoicingSafeMessageHtml((string) $res['message']) . "</span>";
							$pendingQueued++;
							continue;
						}

						if (isset($res['action']) && $res['action'] != '') {	// Save business errors if it is
							$rescode = $res['actioncode'] ?? '0';
							// Set the result code and label into array $actions.
							$actions[$rescode] = array(
								'actionurl' => $res['actionurl'],
								'actioncode' => ($res['actioncode'] ?? '0'),
								'action' => $res['action'],
								'actiondata' => $res['actiondata'] ?? array(),
							);
							// Some error return directly the business action to do.
							if (!empty($res['businessmessage'])) {
								$actions[$rescode]['businessmessage'] = $res['businessmessage'] . $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help');
							}

							// Complete the $actions array with the Business error message for common known cases.
							if ($rescode == 'THIRDPARTY_NOT_FOUND') {
								$infostring = '';
								foreach ($res['actiondata'] ?? [] as $datakey => $dataval) {
									if ($datakey && $dataval && in_array($datakey, array('name', 'email', 'vatnumber', 'idprof1'))) {
										$transdatakey = ucfirst($datakey);
										if ($transdatakey == 'Vatnumber') {
											$transdatakey = 'VATIntraShort';
										}
										if ($transdatakey == 'Idprof1') {
											$transdatakey = 'ProfId1';
										}
										$infostring .= ($infostring ? ', ' : '');
										$infostring .= $langs->transnoentitiesnoconv($transdatakey);
										$infostring .= ': '.dol_escape_htmltag((string) $dataval);
									}
								}
								$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("CantFindThirdpartyFromTheImportedInvoice", $infostring);
								// Add technical message in tooltip on the picto
								$actions[$rescode]['businessmessage'] .= $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help');
							}
							if ($rescode == 'PRODUCT_NOT_FOUND') {
								$langs->load("products");
								$infostring = '';
								if (!empty($res['actiondata']['socid'])) {
									$socid = $res['actiondata']['socid'];
									$tmpthirdparty = new Societe($db);
									$tmpthirdparty->fetch($socid);
									$infostring .= $langs->transnoentitiesnoconv("Supplier") . ': ' . dol_escape_htmltag((string) $tmpthirdparty->name);
								}
								foreach ($res['actiondata'] ?? [] as $datakey => $dataval) {
									if ($datakey && $dataval && in_array($datakey, array('supplierref', 'label'))) {
										$transdatakey = ucfirst($datakey);
										if ($transdatakey == 'Supplierref') {
											$transdatakey = 'SupplierRef';
										}
										if ($transdatakey == 'Label') {
											$transdatakey = 'ProductLabel';
										}
										$infostring .= ($infostring ? ', ' : '');
										$infostring .= $langs->transnoentitiesnoconv($transdatakey);
										$infostring .= ': '.dol_escape_htmltag((string) $dataval);
									}
								}
								$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("CantFindProductFromTheImportedInvoice", $infostring);
								// Add technical message in tooltip on the picto
								$actions[$rescode]['businessmessage'] .= $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help');
							}
						}
						dol_syslog(__METHOD__ . " Failed to synchronize flow " . $flow['flowId'] . ": " . $res['message'], LOG_DEBUG, 0, "_einvoicing");
						$errormessage = "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']);
						$results_messages[] = $errormessage;
						$error_messages[] = $errormessage;

						$error++;
					}

					// If res == 0, the flow is stored but not attached to an object: it is still a new flow, so count it as synced
					if ($res['res'] == 0) {
						$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " skipped: " . einvoicingSafeMessageHtml((string) $res['message']) . "</span>";
						$syncedFlows++;
						//$lastsuccessfullSyncronizedFlow = $flow['flowId'];
					}

					// If res == 1, commit and count as synced
					if ($res['res'] > 0) {
						$syncedFlows++;
						//$lastsuccessfullSyncronizedFlow = $flow['flowId'];
					}

					// A new flow skipped (res == 0, e.g. a life cycle flow) is still recorded, so it counts in the ceiling too
					if ($res['res'] >= 0) {
						$newProcessedFlows++;
					}

					// A flow that finally synchronized (or now already exists) leaves the manual-action queue.
					if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE') && $res['res'] >= 0) {
						$resolvedElementId = ((($flow['flowDirection'] ?? '') === 'In') ? $this->findSupplierInvoiceByFlowId((string) $flow['flowId']) : 0);
						$syncPending->resolveByFlowId($flow['flowId'], $providershort, $user, ($resolvedElementId > 0 ? 'invoice_supplier' : ''), $resolvedElementId);
					}
				} catch (Exception $e) {
					$errormessage = "Exception occurred while synchronizing flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . dol_escape_htmltag($e->getMessage());
					$results_messages[] = $errormessage;
					$error_messages[] = $errormessage;
					$error++;
				}

				if ($error > 0) {
					if (in_array($rescode, array('THIRDPARTY_NOT_FOUND','PRODUCT_NOT_FOUND','DEFAULT_ROUTING_MIXED_UNSET'))) {
						$results_messages[] = "Aborting synchronization due to a business error. There is a manual action to do.";
					} else {
						$results_messages[] = "Aborting synchronization due to errors.";
					}
					break;
				}

				// The ceiling counts flows, not batches: checking it only between batches would overshoot it.
				if ($maxToProcess > 0 && $newProcessedFlows >= $maxToProcess) {
					break;
				}
			}

			if ($error > 0) {
				break;
			}
			if ($maxToProcess > 0 && $newProcessedFlows >= $maxToProcess) {
				break;
			}
			if (count($results) < $effectiveLimit) {		// Short batch: the window is exhausted
				break;
			}

			// updatedAt is not unique, so the cursor stops just before the last timestamp of the batch: those
			// flows come back with their siblings that did not fit, and the lookup above discards the ones
			// already handled. Costs one overlap, never skips a flow.
			$lastKey = self::updatedAtSortKey(end($results)['updatedAt'] ?? '');
			$previousCursor = '';
			foreach ($results as $resultFlow) {
				if (self::updatedAtSortKey($resultFlow['updatedAt'] ?? '') < $lastKey) {
					$previousCursor = $resultFlow['updatedAt'];
				}
			}
			if ($previousCursor !== '') {
				$cursor = $previousCursor;
			} else {
				// A full batch sharing one timestamp cannot be stepped back from without standing still.
				dol_syslog(__METHOD__ . " A whole batch of " . count($results) . " flows shares updatedAt " . $results[0]['updatedAt'] . ", moving the cursor onto it.", LOG_WARNING, 0, "_einvoicing");
				$results_messages[] = "A whole batch shares the timestamp " . $results[0]['updatedAt'] . ", raise EINVOICING_FLOWS_SYNC_CALL_SIZE if flows are missing.";
				$cursor = end($results)['updatedAt'];
			}
		}


		$globalres = ($error > 0 ? -1 : 1);

		$globalresultmessage = ($globalres == 1) ? $langs->trans("SyncCompletedSuccessfuly") . ($batchlimit > 0 ? ' <span class="opacitylow">(' . $langs->trans("maxNumberToProcess") . ': ' . $batchlimit . ")</span>" : "") : ($langs->trans("SyncAborted", $i, $limit, ($flow['flowId'] ?? 'N/A')));

		dol_syslog(__METHOD__ . " syncFlows end : " . $globalresultmessage, LOG_DEBUG, 0, "_einvoicing");


		$messages = array();
		$messages[] = $globalresultmessage;
		if ($globalres == 1) {
			if (!is_null($totalFlows)) {
				$messages[] = $langs->trans("TotalToSync") . ": <b>" . $totalFlows . "</b>";
			}
		}
		$messages[] = $langs->trans("TotalSkippedSync") . ": <b>" . $alreadyExist . "</b> - " . $langs->trans("TotalNewSync") . ": <b>" . $syncedFlows . "</b>";
		if ($postponedFlows > 0) {
			// Counted apart from the skipped ones: those flows were not stored, they come back next run
			$messages[] = $langs->trans("TotalPostponedSync") . ": <b>" . $postponedFlows . "</b>";
		}
		if ($pendingQueued > 0) {
			$messages[] = $langs->trans("TotalQueuedForManualAction") . ": <b>" . $pendingQueued . "</b> "
				. '<a href="' . dol_buildpath('/einvoicing/sync_pending_list.php', 1) . '" class="paddingleft">' . $langs->trans("GoToPendingQueue") . ' &rarr;</a>';
		}

		// Processing result that will be saved in DB
		$processingResult = '';
		if (!empty($results_messages)) {
			$processingResult .= implode("<br>----------------------<br>", $results_messages);
		}
		$processingResult .= "<br>----------------------<br>" . implode("<br>", $messages);
		$processingResult = "Processing result:<br>" . $processingResult;
		// The recap grows with the number of flows: keep it inside its column, a refused UPDATE loses it whole
		$processingResult = $this->makeStorableDebugPayload($processingResult);

		// Save sync recap (only when this sync is attached to a Call row; otherwise $sql would be undefined/stale)
		if ($call_id) {
			$sql = "UPDATE " . MAIN_DB_PREFIX . "einvoicing_call";
			$sql .= " SET totalflow = " . (is_null($totalFlows) ? "null" : ((int) $totalFlows)) . ",
                successflow = " . ((int) $syncedFlows) . ",
                skippedflow = " . ((int) $alreadyExist) . ",
                batchlimit = " . ((int) $batchlimit) . ",
                processing_result = '" . $db->escape($processingResult) . "',
                    fk_user_modif = " . ((int) $user->id) . "
            WHERE call_id = '" . $db->escape($call_id) . "'";
			$db->query($sql);
		}

		// Return result
		// 'actions' contains the action to do (in case of business error)
		// 'details' will contain all technical error (for Log)
		// 'errors' holds only what aborted the run, for a caller that has to report a cause
		return [
			'res' => $globalres,
			'messages' => $messages,
			'totalFlows' => $totalFlows,
			'alreadyExist' => $alreadyExist,
			'syncedFlows' => $syncedFlows,
			'postponedFlows' => $postponedFlows,
			'pendingQueued' => $pendingQueued,
			'batchlimit' => $batchlimit,
			'actions' => $actions,
			'details' => $results_messages,
			'errors' => $error_messages
		];
	}

	/**
	 * Comparable key for the updatedAt of a flow.
	 *
	 * The platform does not pad the fractional seconds to a fixed width - '.47288Z' and '.626638Z'
	 * both occur - so the raw strings cannot be compared to each other, and strtotime() drops the
	 * fraction entirely, which is precisely what the cursor needs. Padding it to six digits gives a
	 * key that sorts on the microsecond.
	 *
	 * @param	string	$updatedAt	Timestamp as returned by the platform
	 * @return	string				Key to sort and compare on
	 */
	private static function updatedAtSortKey($updatedAt)
	{
		$reg = array();
		if (!preg_match('/^([^.Z]+)(?:\.(\d+))?/', (string) $updatedAt, $reg)) {
			return (string) $updatedAt;
		}

		return $reg[1] . '.' . str_pad(substr(isset($reg[2]) ? $reg[2] : '', 0, 6), 6, '0');
	}

	/**
	 * Sync a given flow data.
	 * Called by syncFlows() for example.
	 *
	 * @param string 		$flowId        	FlowId
	 * @param string|null 	$call_id  		Call ID for logging purposes
	 * @return array{res:int<-1,1>, message:string, postponeflow?:int, actioncode?:string|null, actionurl?:string|null, action?:string|null, actiondata?:array<string,mixed>, businessmessage?:string} Returns array with 'res' (1 on success, 0 if exists or already processed, -1 on failure) with a 'message' and for business errors an optional 'actioncode', 'actionurl' and 'action'. 'postponeflow' marks a failure that stored nothing, so the batch may go on and the flow be retried later.
	 */
	public function syncFlow($flowId, $call_id = null)
	{
		global $db, $conf, $user, $langs;

		dol_include_once('einvoicing/class/document.class.php');
		$einvoicing = new EInvoicing($db);

		// call API to get flow details
		$flowResource = 'flows/' . $flowId;
		$flowUrlparams = array(
			'docType' => 'Metadata', 					// docType can be 'Metadata' (JSON), 'Original', 'Converted' or 'ReadableView'
		);
		$flowResource .= '?' . http_build_query($flowUrlparams);
		$response = $this->callApi(
			$flowResource,
			"GET",
			false,
			['Accept' => 'application/octet-stream'],
			''			// No call type, so won't be logged
		);

		if ($response['status_code'] != 200) {
			return array('res' => -1, 'message' => "ERROR_FLOW_METADATA Failed to retrieve flow metadata for flowId: " . dol_escape_htmltag((string) $flowId));
		}

		// Process flow data
		$flowData = array();
		try {
			$flowData = json_decode($response['response'], true);
		} catch (Exception $e) {
			return array('res' => -1, 'message' => "ERROR_FLOW_METADATA Failed to parse the json answer for flowId: " . dol_escape_htmltag((string) $flowId));
		}

		$provider = getDolGlobalString('EINVOICING_PDP');
		$providershort = preg_replace('/ViaPartner$/', '', $provider);

		$document = new Document($this->db);
		$document->date_creation        = dol_now();
		$document->fk_user_creat        = $user->id;
		$document->call_id              = $call_id;		// Call id for unitary fetch
		$document->flow_id              = $flowId;
		$document->tracking_idref       = $flowData['trackingId'] ?? (getDolGlobalString('EINVOICING_PDP', 'REF').' '.$flowId);
		$document->flow_type            = $this->resolveFlowType($flowId, $flowData['flowType'] ?? null);
		$document->flow_direction       = $flowData['flowDirection'] ?? null;
		$document->flow_syntax          = $flowData['flowSyntax'] ?? null;
		$document->flow_profile         = $flowData['flowProfile'] ?? null;
		$document->processing_rule      = $flowData['processingRule'] ?? null;
		$document->ack_status           = $flowData['acknowledgement']['status'] ?? null;
		// Change this fields to fit with the new api response ===============================================
		$document->ack_reason_code      = $flowData['acknowledgement']['details'][0]['reasonCode'] ?? null;
		$document->ack_info             = $flowData['acknowledgement']['details'][0]['reasonMessage'] ?? null;
		// Change this fields to fit with the new api response ===============================================
		$document->document_body        = null;
		$document->fk_element_id        = null;
		$document->fk_element_type      = null;

		if (!empty($flowData['submittedAt'])) {
			$dt = new DateTimeImmutable($flowData['submittedAt'], new DateTimeZone('UTC'));
			$document->submittedat = $dt->getTimestamp();	// $dt is already in GMT in received, no need to compensate with the database timezone with db->idate() to get it GMT
		} else {
			$document->submittedat = null;
		}
		if (!empty($flowData['updatedAt'])) {
			$dt = new DateTimeImmutable($flowData['updatedAt'], new DateTimeZone('UTC'));
			$document->updatedat = $dt->getTimestamp();		// $dt is already in GMT, no need to compensate with the database timezone with db->idate() to get it GMT
		} else {
			$document->updatedat = null;
		}
		$document->provider             = $providershort ?: null;
		$document->entity               = $conf->entity;
		$document->flow_uiid            = $flowData['uuid'] ?? null;

		if (getDolGlobalString('EINVOICING_DEBUG_MODE')) {
			$document->response_for_debug = $this->makeStorableDebugPayload($response['response']);
		}


		$returnRes = 1;
		$returnMessage = "";
		switch ($document->flow_type) {
			// CustomerInvoice
			case "CustomerInvoice":
				// 1. link flow to customer invoice
				require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
				$factureObj = new Facture($this->db);
				$document->fk_element_type = $factureObj->element;
				if (!empty($document->tracking_idref)) {
					$res = $factureObj->fetch(0, $document->tracking_idref);
					if ($res < 0) {
						return array('res' => -1, 'message' => "ERROR_FETCH_INVOICE Failed to fetch customer invoice for flowId: " . dol_escape_htmltag((string) $flowId));
					} elseif ($res == 0) {
						$returnRes = 1;
						$returnMessage = 'Source invoice not found for '.$document->flow_id;
					} else {
						// TODO: save received converted document as attachment to customer invoice
					}
				} else {
					$returnRes = 1;
					$returnMessage = 'Source invoice not found for '.$document->flow_id;
				}

				$document->fk_element_id = !empty($factureObj->id) ? $factureObj->id : 0;
				$document->tracking_idref = !empty($factureObj->ref) ? $factureObj->ref : $document->tracking_idref . ' (NOTFOUND)'; // Probably the customer invoice was sent from another system that use the same PDP account

				break;
				// SupplierInvoice
			case "SupplierInvoice":
				// --- Fetch received documents (Einvoice)
				$document->fk_element_type = 'invoice_supplier';

				// Reception of supplier invoices is disabled: record the flow without importing it.
				if (einvoicingReceptionDisabled()) {
					$document->fk_element_id = 0;
					$returnRes = 1;
					$returnMessage = "Skipped SupplierInvoice flow " . $flowId . " (reception is disabled)";
					dol_syslog(__METHOD__ . " " . $returnMessage, LOG_INFO, 0, "_einvoicing");
					break;
				}

				// AFNOR XP Z12-013: a supplier invoice to book is an INCOMING flow (issued by the
				// platform to us). An outgoing/errored "SupplierInvoice" flow is NOT a received
				// invoice and must not be imported as a facture fournisseur — otherwise lifecycle
				// actions (e.g. a refusal) fail on the PDP side with "no matching invoices found".
				if ($document->flow_direction !== 'In') {
					$document->fk_element_id = 0;
					$returnRes = 1;		// mark the flow as processed, just do not create an invoice
					$returnMessage = "Skipped SupplierInvoice flow " . $flowId . " (flowDirection=" . ($document->flow_direction ?: 'null') . ", not an incoming invoice)";
					dol_syslog(__METHOD__ . " " . $returnMessage, LOG_WARNING, 0, "_einvoicing");
					break;
				}

				// Retrieve the invoice of the flow in whichever shape this module can read: 'Converted' first,
				// then 'Original', then the readable view. Asking only for 'Converted' makes the import depend
				// on a setting of the access point account: pointed at UBL, every received invoice is lost.
				$tmpProtocolManager = new ProtocolManager($this->db);
				$importable = $this->fetchImportableFlowDocument($flowId, $tmpProtocolManager);

				if (empty($importable['protocol'])) {
					// Nothing readable in this flow. Return without storing the document, so the flow stays
					// pending and a later synchronization imports it once the access point side is fixed:
					// a received invoice must never be silently dropped.
					$errorcode = ($importable['fetched'] > 0 ? 'ERROR_FLOW_NOT_SUPPORTED_PROTOCOL' : 'ERROR_FLOW_GETDOC');

					$action = $langs->trans('SetTheAccessPointConversionFormat');
					if ($importable['client_not_configured']) {
						$action = $langs->trans('AccessPointConversionFormatNotSet') . ' ' . $action;
					}

					return array(
						'res' => -1,
						'postponeflow' => 1,
						'message' => $errorcode . " No document this module can read for SupplierInvoice flow (flowId: " . dol_escape_htmltag((string) $flowId) . ") - " . implode(' | ', $importable['attempts']),
						'actioncode' => 'CONVERSION_FORMAT_NOT_SUPPORTED',
						'actionurl' => '',
						'action' => $action,
						'actiondata' => array()
					);
				}

				// All three are set together, the guard above is what guarantees they are there
				$receivedFile = (string) $importable['file'];
				$detectedProtocol = $importable['protocol_name'];
				$exchangeProtocol = $importable['protocol'];

				// Retrieve also einvoice file that is readable generated by Access Point (usually a PDF generated by AP)
				// Getting it is optional, so a failure does not stop the import - but it is traced: the call
				// is logged like any other, and the reason is said out loud instead of being dropped (#980).
				$readableViewFile = null;
				if ($this->wantsReadableView($detectedProtocol)) {
					$flowResponse = $this->fetchFlowData($flowId, 'ReadableView', 'get_readable_view_for_invoice');
					if ($flowResponse['status_code'] != 200) {
						dol_syslog(__METHOD__ . " No readable view for flowId " . $flowId . ": HTTP " . $flowResponse['status_code'] . (empty($flowResponse['errorMessage']) ? '' : ' - ' . $flowResponse['errorMessage']) . ". The supplier invoice is imported without it.", LOG_WARNING, 0, '_einvoicing');
					} else {
						$readableViewFile = $flowResponse['response'];	// This is a string with PDF file content.
					}
				}

				$exceptionmessage = '';

				// No transaction opened here: createSupplierInvoiceFromSource() owns it. It synchronizes
				// the vendor first, out of transaction, then imports the invoice atomically - so a business
				// error on the invoice (product not found, ...) no longer rolls back the created thirdparty.
				try {
					// Try to create the supplier + product + invoice
					$res = $exchangeProtocol->createSupplierInvoiceFromSource($receivedFile, $readableViewFile, $flowId, $this->fetchOtherReceivedFormats($flowId, $importable));
					if ($res['res'] < 0) {
						$retarray = array(
							'res' => -1,
							'message' => "Failed to create supplier invoice from E-invoice document for flowId: " . dol_escape_htmltag((string) $flowId) . ". " . einvoicingSafeMessageHtml((string) $res['message'])
						);
						$retarray['actioncode'] = $res['actioncode'] ?? null;
						$retarray['actionurl'] = $res['actionurl'] ?? null;
						$retarray['action'] = $res['action'] ?? null;
						// Set only when the import sent one, the way postponeflow and businessmessage are just
						// below: the key is declared optional, and carrying it at null instead hands every caller
						// a null to index into.
						if (isset($res['actiondata'])) {
							$retarray['actiondata'] = $res['actiondata'];
						}
						// A failure that stored nothing may be retried later: the flag and the message that
						// goes with it have to reach syncFlows(), which is what decides to carry on. Both are
						// set only when the import sent them, so the shape stays the one declared above.
						if (!empty($res['postponeflow'])) {
							$retarray['postponeflow'] = (int) $res['postponeflow'];
						}
						if (!empty($res['businessmessage'])) {
							$retarray['businessmessage'] = (string) $res['businessmessage'];
						}

						return $retarray;
					} else {
						// Complete the document object with the created supplier invoice details
						$supplierInvoiceObj = new FactureFournisseur($this->db);
						$resFetch = $supplierInvoiceObj->fetch($res['res']);
						$document->fk_element_id = !empty($supplierInvoiceObj->id) ? $supplierInvoiceObj->id : 0;
						$document->tracking_idref = !empty($supplierInvoiceObj->ref) ? $supplierInvoiceObj->ref : 'Error'; // Should always be found here
						$cleanedXmlData = Document::cleanXmlData($res['xml_data'] ?? '');
						if (!empty($cleanedXmlData) && Document::checkXmlDataMaxSize($cleanedXmlData)) {
							$document->xml_data = $cleanedXmlData;
						}

						// Only when this call is what brought the invoice in: a flow read again must not
						// write a second import event on an invoice that was already there.
						if (!empty($res['created']) && !empty($supplierInvoiceObj->id)) {
							$this->addSupplierInvoiceImportEvent($supplierInvoiceObj, $document);
						}

						//return array('res' => 0, 'message' => "supplier invoice already exists for flowId: " . $flowId . ". " . $res['message']);
						$returnRes = 1;		// If invoice did already exists, we process one more line from list of flows, so we must return 1, even if nothing was done.
						$returnMessage = "Supplier invoice " . $supplierInvoiceObj->ref . " created or already existing for flowId: " . dol_escape_htmltag((string) $flowId) . ". " . einvoicingSafeMessageHtml((string) $res['message']);
					}
				} catch (Exception $e) {
					$exceptionmessage = $e->getMessage();
				}

				if ($exceptionmessage) {
					throw new Exception($exceptionmessage);
				}

				break;

				// Customer Invoice LC (life cycle)
			case "CustomerInvoiceLC":
				// 1. link flow document to customer invoice
				require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';

				// This part seems useless:, if invoice ref not found we continue the same way if found
				/*
				$factureObj = new Facture($this->db);
				$document->fk_element_type = $factureObj->element;

				$refinvoice = $document->tracking_idref;

				$res = 0;
				if ($refinvoice) {
					$res = $factureObj->fetch(0, $refinvoice);		// tracking_idref is field trackingId into the CDAR message that contains invoice ref with AP
				} else {
					return array('res' => -1, 'message' => "FlowId: ".$flowId." - Receive flow with type CustomerInvoiceLC without any ref of invoice");
				}
				if ($factureObj->entity && $factureObj->entity != $conf->entity) {
					return array('res' => -1, 'message' => "FlowId: ".$flowId." - Failed to fetch customer invoice ref '" . $document->tracking_idref."' in entity ".$conf->entity);
				}
				if ($res < 0) {
					return array('res' => -1, 'message' => "FlowId: ".$flowId." - Failed to fetch customer invoice ref '" . $document->tracking_idref . "'");
				}
				*/

				// 2. Read CDAR and update status of linked customer invoice
				// Some flows have no 'Original' on the platform, only the converted copy, and the sync then
				// stops on that flow and on every flow behind it. Both carry the same CDAR, so fall back on
				// the converted one. docType can be 'Metadata', 'Original', 'Converted' or 'ReadableView'.
				$flowResponse = $this->fetchFlowData($flowId, 'Original', 'get_flow_for_lifecycle_status');

				if ($flowResponse['status_code'] != 200) {
					dol_syslog(__METHOD__ . " No 'Original' document for flowId: " . $flowId . " (HTTP " . $flowResponse['status_code'] . "), reading the CDAR from the 'Converted' document instead", LOG_WARNING);
					$flowResponse = $this->fetchFlowData($flowId, 'Converted', 'get_flow_for_lifecycle_status');
				}

				if ($flowResponse['status_code'] != 200) {
					// Transient, and nothing was stored for this flow: without 'postponeflow' the batch
					// aborts here and on every run after it, since an unstored flow never leaves the
					// synchronization window. The #718 convention is meant for exactly this.
					return array(
						'res' => -1,
						'postponeflow' => 1,
						'message' => "Failed to retrieve flow details (neither 'Original' nor 'Converted' document) for flowId: " . dol_escape_htmltag((string) $flowId),
						'actioncode' => 'CANT_RECORD_SENT_INVOICE_LIFECYCLE_STATUS',
						'actionurl' => '',
						'action' => $langs->trans('CheckSyncLogCantRecordSentInvoiceStatus'),
						'businessmessage' => $langs->transnoentitiesnoconv('CantRecordTheStatusOfTheInvoiceYouSent', dol_escape_htmltag((string) $flowId))
					);
				}
				$cdarXml = $flowResponse['response'];

				dol_include_once('einvoicing/class/utils/CdarHandler.class.php');

				$cdarHandler = new CdarHandler($db);

				try {
					// Parse the CDAR document (returns an array)
					try {
						$cdarDocument = $cdarHandler->readFromString($cdarXml);
					} catch (Exception $e) {
						// Malformed XML (a JSON error body, an HTML page): it will not parse any better on
						// a later run, so it falls into the guard below instead of the catch at the end.
						dol_syslog(__METHOD__ . " FlowId " . $flowId . " - " . $e->getMessage(), LOG_WARNING);
						$cdarDocument = array();
					}

					//var_dump($cdarDocument); exit;

					// Check the lifecycle code this case exists to record, not the array: a parsed CDAR
					// always carries every key, empty or not (CdarHandler::parseReferencedDocument()), so
					// a non-empty array proves nothing. Left untested, IssuerAssignedID below reads as ''
					// and Facture::fetch(0, '') returns -1 on its own guard - which aborted the batch on
					// a message naming an empty reference, and aborted it again on every later run.
					if (empty($cdarDocument['AcknowledgementDocument']['ReferenceReferencedDocument']['ProcessConditionCode'])) {
						// Not transient: a document that carries no lifecycle status never will. Stored, so
						// the next synchronization skips it instead of reading it again.
						dol_syslog(__METHOD__ . " FlowId " . $flowId . " carries no readable CDAR", LOG_WARNING);
						$returnRes = 0;
						$returnMessage = "FlowId: " . $flowId . " - Failed to parse CDAR document";
						break;
					}

					$factureObj = new Facture($this->db);
					$document->fk_element_type = $factureObj->element;

					// Get Invoice Reference from CDAR
					$issuerAssignedID = $cdarDocument['AcknowledgementDocument']['ReferenceReferencedDocument']['IssuerAssignedID'];

					$res = $factureObj->fetch(0, $issuerAssignedID);
					if ($res < 0) {
						// A reference matching no invoice returns 0, and is stored below with no invoice
						// attached: a negative result is an SQL failure only, so it is worth retrying.
						return array(
							'res' => -1,
							'postponeflow' => 1,
							'message' => "FlowId " . dol_escape_htmltag((string) $flowId) . " - Failed to fetch customer invoice using CDAR IssuerAssignedID/ref: " . dol_escape_htmltag((string) $issuerAssignedID),
							'actioncode' => 'CANT_RECORD_SENT_INVOICE_LIFECYCLE_STATUS',
							'actionurl' => '',
							'action' => $langs->trans('CheckSyncLogCantRecordSentInvoiceStatus'),
							'businessmessage' => $langs->transnoentitiesnoconv('CantRecordTheStatusOfTheInvoiceYouSent', dol_escape_htmltag((string) $flowId))
						);
					}
					if ($factureObj->entity && $factureObj->entity != $conf->entity) {
						// That invoice belongs to another entity, so this flow is not this one's business:
						// treated exactly like a reference matching nothing (the flow is stored, with no
						// invoice attached), instead of aborting the batch and every flow behind it.
						dol_syslog(__METHOD__ . " FlowId " . $flowId . " refers to customer invoice " . $factureObj->ref . " of entity " . $factureObj->entity . ", not entity " . $conf->entity, LOG_WARNING);
						$factureObj = new Facture($this->db);
					}


					$document->fk_element_id = !empty($factureObj->id) ? $factureObj->id : 0;
					$document->tracking_idref = !empty($factureObj->ref) ? $factureObj->ref : $issuerAssignedID . ' (NOTFOUND)'; // Probably the customer invoice is sent from another system that use the same PDP account

					// TODO: Consider creating a new customer invoice if invoice not found even if this should not happen ?

					// Retrieve reference data
					$refDoc = $cdarDocument['AcknowledgementDocument']['ReferenceReferencedDocument'];

					// Fill CDAR information in the document
					$document->cdar_lifecycle_code = $refDoc['ProcessConditionCode'];
					$document->cdar_lifecycle_label = $refDoc['ProcessCondition'];
					$document->cdar_reason_code = isset($refDoc['StatusReasonCode']) ? $refDoc['StatusReasonCode'] : '';
					$document->cdar_reason_desc = isset($refDoc['StatusReason']) ? $refDoc['StatusReason'] : '';
					$document->cdar_reason_detail = isset($refDoc['StatusIncludedNoteContent']) ? $refDoc['StatusIncludedNoteContent'] : '';
					$recipientRoles = CdarHandler::recipientRoles($cdarDocument);

					$exceptionmessage = '';
					$db->begin();

					try {
						// Update einvoice status with received CDAR status
						if ($factureObj->id > 0) {
							$syncStatus = $refDoc['ProcessConditionCode'];
							$syncValidationStatus = $document->ack_status;
							$syncValidationComment = $document->ack_info;
							$syncComment = $document->cdar_reason_detail ? $document->cdar_reason_detail : '';
							if (!$syncStatus && $document->ack_status == 'Error') {
								$syncStatus = $einvoicing::STATUS_ERROR;
								$syncComment = $document->ack_info;
							}
							// 0 keeps the status the invoice already carries: a duplicate rejection refuses the
							// new delivery, not the invoice the platform holds and quotes (issue #985).
							if ($einvoicing->isTransmissionOnlyRejection($factureObj->id, $factureObj->element, $syncStatus, $document->cdar_reason_code)) {
								$syncStatus = 0;
							}
							// Neither write throws: a SQL failure comes back as -1. Left unread, the commit below ran anyway
							// and the flow was stored as processed, so the status was never recorded, even on a later run.
							$resExtLink = $einvoicing->insertOrUpdateExtLink($factureObj->id, $factureObj->element, $flowId, $syncStatus, $factureObj->ref, $syncComment);

							$resStatusMessage = ($resExtLink < 0 ? -1 : $einvoicing->storeStatusMessage($document->fk_element_id, $document->fk_element_type, $document->cdar_lifecycle_code, $syncComment, $document->flow_direction, $flowId, $syncValidationStatus, $syncValidationComment, $document->submittedat, $document->cdar_reason_code, $recipientRoles));
							if ($resExtLink < 0 || $resStatusMessage < 0) {
								dol_syslog(__METHOD__ . " FlowId " . $flowId . " - failed to record the status of customer invoice " . $factureObj->ref . ": " . $db->lasterror(), LOG_ERR);
								$db->rollback();
								return array(
									'res' => -1,
									'postponeflow' => 1,
									'message' => "FlowId " . $flowId . " - Failed to record the status on customer invoice " . $factureObj->ref,
									'actioncode' => 'CANT_RECORD_SENT_INVOICE_LIFECYCLE_STATUS',
									'actionurl' => '',
									'action' => $langs->trans('CheckSyncLogCantRecordSentInvoiceStatus'),
									'businessmessage' => $langs->transnoentitiesnoconv('CantRecordTheStatusOfTheInvoiceYouSent', dol_escape_htmltag((string) $flowId))
								);
							}
						} else {
							dol_syslog(__METHOD__ . " Customer invoice not found for flowId: {$flowId}, so we save the flow into document table but we don't create an entry into einvoicing_extlinks table", LOG_WARNING); // This can happen if the invoice was sent from another system using the same PDP account
						}

						// Log an event in the invoice timeline
						$statusLabel = $document->cdar_lifecycle_label;
						$reasonDetail = $document->cdar_reason_detail ? " - {$document->cdar_reason_detail}" : '';


						$eventLabel = "EINVOICING - Status: {$statusLabel}";
						$eventMessage = "EINVOICING - Status: {$statusLabel}{$reasonDetail}";

						$resLogEvent = $this->addEvent('STATUS', $eventLabel, $eventMessage, $factureObj);
						if ($resLogEvent < 0) {
							dol_syslog(__METHOD__ . " Failed to log event for flowId: {$flowId}", LOG_WARNING);
						}
						$db->commit();
					} catch (Exception $e) {
						$exceptionmessage = $e->getMessage();

						$db->rollback();
					}

					if ($exceptionmessage) {
						throw new Exception($exceptionmessage);
					}

					// Update customer invoice status based on CDAR lifecycle code
					// Mapping of lifecycle codes to Dolibarr invoice statuses
					$lifecycleCode = $refDoc['ProcessConditionCode'];

					switch ($lifecycleCode) {
						case CdarHandler::PROC_DEPOSITED:  // 200 - Deposited
						case CdarHandler::PROC_ISSUED:     // 201 - Issued
							break;

						case CdarHandler::PROC_RECEIVED:   // 202 - Received
						case CdarHandler::PROC_AVAILABLE:  // 203 - Available
							break;

						case CdarHandler::PROC_TAKEN_OVER: // 204 - Taken over
							break;

						case CdarHandler::PROC_APPROVED:   // 205 - Approved
						case CdarHandler::PROC_PARTIALLY_APPROVED: // 206 - Partially approved
							break;

						case CdarHandler::PROC_DISPUTED:   // 207 - Disputed
						case CdarHandler::PROC_SUSPENDED:  // 208 - Suspended
							break;

						case CdarHandler::PROC_COMPLETED:  // 209 - Completed
							break;

						case CdarHandler::PROC_REFUSED:    // 210 - Refused
						case CdarHandler::PROC_REJECTED:   // 213 - Rejected
							break;

						case CdarHandler::PROC_PAYMENT_TRANSMITTED: // 211 - Payment transmitted
							break;

						case CdarHandler::PROC_PAID:       // 212 - Paid
							break;

						default:
							// Unknown lifecycle code
							dol_syslog("Unknown CDAR lifecycle code: " . $lifecycleCode, LOG_WARNING);
							break;
					}
				} catch (Exception $e) {
					// Nothing is committed when this is reached: the inner block rolls back before it
					// rethrows, and what runs after its commit cannot throw. So the flow was not stored
					// either, and postponing it retries it whole rather than aborting the batch for good.
					return array(
						'res' => -1,
						'postponeflow' => 1,
						'message' => "FlowId " . dol_escape_htmltag((string) $flowId) . " - Error processing CDAR document - " . dol_escape_htmltag($e->getMessage()),
						'actioncode' => 'CANT_RECORD_SENT_INVOICE_LIFECYCLE_STATUS',
						'actionurl' => '',
						'action' => $langs->trans('CheckSyncLogCantRecordSentInvoiceStatus'),
						'businessmessage' => $langs->transnoentitiesnoconv('CantRecordTheStatusOfTheInvoiceYouSent', dol_escape_htmltag((string) $flowId))
					);
				}

				break;

				// Supplier Invoice LC (life cycle)
			case "SupplierInvoiceLC":
				// This is a supplier invoice lifecycle message that we sent to PDP.
				// We link it to the supplier invoice in dolibarr and we check validation response.
				// Since we trigger an AJAX every X seconds to get validation response while validation of sent LC message remains in the "Pending" status after sending. That will be a double check of validation of sent LC message in case ajax call it not triggered or failed for some reason.

				require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
				$document->fk_element_type = 'invoice_supplier';

				// An incoming one is a status the VENDOR issues about one of its own invoices - "Cashed in"
				// (212) above all, the answer to the payment we reported with a 211. We never sent it, so it
				// has no row in einvoicing_lifecycle_msg and the flowId lookup below cannot resolve it.
				if ($document->flow_direction == 'In') {
					$resIncoming = $this->processIncomingSupplierInvoiceStatus($flowId, $document, $einvoicing);

					if ($resIncoming['res'] < 0) {
						// Left unrecorded on purpose: a stored flow is treated as known and never retried.
						return $resIncoming;
					}

					$returnRes = $resIncoming['res'];
					$returnMessage = $resIncoming['message'];
					break;
				}

				// Fetch the linked supplier invoice using flowId stored in einvoicing_lifecycle_msg table when the LC message was sent
				$resFetchStatusMessages = $einvoicing->fetchStatusMessages($flowId);
				if (!is_array($resFetchStatusMessages) /* || $resFetchStatusMessages < 0 */ || empty($resFetchStatusMessages)) {
					$returnRes = 0;
					$returnMessage = "Failed to fetch status messages for flowId: " . $flowId;
				} else {
					// Fetch ref and id to link the document to supplier invoice
					$supplierInvoiceObj = new FactureFournisseur($this->db);
					$resFetch = $supplierInvoiceObj->fetch($resFetchStatusMessages['element_id']);
					if ($resFetch <= 0) {
						$returnRes = 0;
						$returnMessage = "Failed to fetch supplier invoice for flowId: " . $flowId . " using rowid from einvoicing_lifecycle_msg table: " . $resFetchStatusMessages['rowid'];
					} else {
						$document->fk_element_id = !empty($supplierInvoiceObj->id) ? $supplierInvoiceObj->id : 0;
						$document->tracking_idref = !empty($supplierInvoiceObj->ref) ? $supplierInvoiceObj->ref : '(NOTFOUND)'; // Should always be found here
					}

					// The status we sent is the one recorded when the message left, so the flow row can carry
					// it like an incoming one does. Without it the list and the card show a lifecycle line
					// with an empty code, and the two directions cannot be read the same way.
					if (!empty($resFetchStatusMessages['lc_status'])) {
						$document->cdar_lifecycle_code = (string) $resFetchStatusMessages['lc_status'];
						$document->cdar_lifecycle_label = $einvoicing->getStatusLabel($resFetchStatusMessages['lc_status']);
					}
					if (empty($document->cdar_reason_code) && !empty($resFetchStatusMessages['lc_reason_code'])) {
						$document->cdar_reason_code = $resFetchStatusMessages['lc_reason_code'];
					}

					// Update LC message status in einvoicing_lifecycle_msg table based on validation response
					$syncStatusComment = $document->cdar_reason_detail ? $document->cdar_reason_detail : '';
					$syncValidationStatus = $document->ack_status;
					$syncValidationComment = $document->ack_info;

					$exceptionmessage = '';
					$db->begin();

					try {
						$einvoicing->updateStatusMessageValidation($resFetchStatusMessages['rowid'], $syncStatusComment, $syncValidationStatus, $syncValidationComment);

						$db->commit();
					} catch (Exception $e) {
						$exceptionmessage = $e->getMessage();

						$db->rollback();
					}


					if ($exceptionmessage) {
						throw new Exception($exceptionmessage);
					}
				}
				break;
			case "":
				// This is likely a validation response for an invoice that was previously sent, and not a lifecycle message.
				// Since we trigger an AJAX every X seconds to get validation response while an invoice remains in the "Pending" status after sending, we should not
				// need to handle this case and to store all validation responses in document table.
				// TODO: Move all this case or condition into a function. We should also call this into the Ajax component that update the status of an einvoice sent.

				// In this case, the trackingId may be null.
				// - If trackingId is set, it is used to find the invoice as usual.
				// - If trackingId is null, we try to retrieve the linked invoice using the flowId
				//   stored in the einvoicing_extlinks table when the invoice was sent.

				$obj = null;
				$document->fk_element_type = 'facture';
				if (empty($document->tracking_idref)) {
					// Try to get tracking_idref from einvoicing_extlinks table
					$sql = "SELECT d.syncref as tracking_idref";
					$sql .= " FROM " . MAIN_DB_PREFIX . "einvoicing_extlinks as d";
					$sql .= " WHERE d.flow_id = '" . $db->escape($flowId) . "'";
					$resql = $db->query($sql);
					if ($resql) {
						$obj = $db->fetch_object($resql);
						if ($obj && !empty($obj->tracking_idref)) {
							$document->tracking_idref = $obj->tracking_idref;
						} else {
							//return array('res' => 0, 'message' => "No tracking_idref found in einvoicing_extlinks table for flowId: " . $flowId);
						}
					} else {
						// return array('res' => 0, 'message' => "Failed to query einvoicing_extlinks table for flowId: " . $flowId);
						$returnRes = 0;
					}
				}

				if (!empty($document->tracking_idref) && is_object($obj)) {
					require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
					$factureObj = new Facture($this->db);
					$res = $factureObj->fetch(0, $document->tracking_idref);
					if ($res < 0) {
						return array('res' => -1, 'message' => "Failed to fetch customer invoice for flowId: " . $flowId . " using syncref from einvoicing_extlinks table: " . $obj->tracking_idref);
					}
					$document->fk_element_id = !empty($factureObj->id) ? $factureObj->id : 0;
					$document->tracking_idref = !empty($factureObj->ref) ? $factureObj->ref : $document->tracking_idref . ' (NOTFOUND)'; // Probably the customer invoice is sent from another system that use the same PDP account

					// If ack_status is Error, and there is no entry in einvoicing_extlinks table, or there is an entry with status Awaiting Validation we log an event in the invoice and we add an entry in einvoicing_extlinks table with status Error
					// Should never happen because we make an ajax call every x seconds when an invoice is in status Pending after sending it
					// we maintain this code to handle old einvoices sent before table einvoicing_extlinks was created
					// TODO : REMOVE THIS CODE IN A FUTURE
					if ($document->ack_status == 'Error' && !empty($factureObj->id)) {
						// SQL query to check whether: there is no entry in the einvoicing_extlinks table, or there is an entry with status Awaiting Validation
						$sql = "SELECT d.syncstatus as status";
						$sql .= " FROM " . MAIN_DB_PREFIX . "einvoicing_extlinks as d";
						$sql .= " WHERE d.fk_element = " . ((int) $factureObj->id);
						$sql .= " AND d.element_type = '" . $db->escape($factureObj->element) . "'";
						$resql = $db->query($sql);
						$needToInsertExtLink = 0;
						if ($resql) {
							$obj = $db->fetch_object($resql);
							if (!$obj) {
								$needToInsertExtLink = 1;
							} elseif ($obj && $obj->status == $einvoicing::STATUS_AWAITING_VALIDATION) {
								$needToInsertExtLink = 1;
							}
						}

						if ($needToInsertExtLink) {
							$exceptionmessage = '';
							$db->begin();

							try {
								$einvoicing->insertOrUpdateExtLink($factureObj->id, $factureObj->element, $flowId, $einvoicing::STATUS_ERROR, $factureObj->ref, $document->ack_info);

								// Log an event in the invoice timeline
								$statusLabel = $document->ack_status;
								$reasonDetail = $document->ack_info ? " - {$document->ack_info}" : '';

								$eventLabel = "EINVOICING - Status: {$statusLabel}";
								$eventMessage = "EINVOICING - Status: {$statusLabel}{$reasonDetail}";

								$resLogEvent = $this->addEvent('STATUS', $eventLabel, $eventMessage, $factureObj);
								if ($resLogEvent < 0) {
									dol_syslog(__METHOD__ . " Failed to log event for flowId: {$flowId}", LOG_WARNING);
								}

								$db->commit();
							} catch (Exception $e) {
								$exceptionmessage = $e->getMessage();

								$db->rollback();
							}

							if ($exceptionmessage) {
								throw new Exception($exceptionmessage);
							}
						}
					}
				} else {
					$document->fk_element_id = 0;
					$document->tracking_idref = 'NOTFOUND'; // Probably the customer invoice is sent from another system that use the same PDP account and the PDP flow does not contain trackingId (Should not happen)
				}
				break;
		}

		$res = $document->create($user);
		if ($res < 0) {
			//print_r($document->errors);
			return array('res' => -1, 'message' => "Failed to store flow data for flowId: " . $flowId . ". Errors: " . implode(", ", $document->errors));
		}

		return array('res' => $returnRes, 'message' => $returnMessage);
	}

	/**
	 * Send status message of an invoice to PDP/PA
	 *
	 * @param mixed $object Invoice object (CustomerInvoice or SupplierInvoice)
	 * @param int $statusCode   Status code to send (see class constants for available codes)
	 * @param string $reasonCode Reason code to send (optional)
	 * @param array{amount?:float,breakdown?:array<array{vatrate:float,amount:float}>,reason?:string} $paymentData Amount (TTC) moved for status 212 (Encaissee), negative on a refund, with the reason of the cancellation (rules BR-FR-CDV-14, P1.17)
	 *
	 * @return array{res:int, message:string}       Returns array with 'res' (1 on success, -1 on failure) with a 'message'.
	 */
	public function sendStatusMessage($object, $statusCode, $reasonCode = '', $paymentData = array())
	{
		global $langs, $db;

		$res = 1;
		$message = '';

		if (!in_array($object->element, ['facture', 'invoice_supplier'])) {
			$res = -1;
			$message = 'SendStatusMessage Not does not support this object type: ' . $object->element;
			return ['res' => $res, 'message' => $message];
		}

		//Clear reason code if status code is -1
		if ($reasonCode == '-1') {
			$reasonCode = '';
		}


		$einvoicing = new EInvoicing($db);
		$availableStatuses = $object->element === 'invoice_supplier'
			? $einvoicing->getEinvoiceStatusOptions(1, 1, 1)
			: [$einvoicing::STATUS_PAID => $einvoicing::STATUS_LABEL_KEYS[$einvoicing::STATUS_PAID]];	// Required to send the new status of customer invoices. We may need to consider a new method for obtaining these statuses or update the current method.
		if (!array_key_exists($statusCode, $availableStatuses)) {
			$res = -1;
			$message = 'SendStatusMessage Unsupported status code: ' . $statusCode;
			return ['res' => $res, 'message' => $message];
		}
		$statusLabelToSend = $einvoicing->getStatusLabel($statusCode);

		dol_include_once('/einvoicing/class/utils/CdarHandler.class.php');
		$cdarHandler = new CdarHandler($db);
		$result = $cdarHandler->generateCdarFile($object, $statusCode, $reasonCode, $paymentData);
		if ($result['res'] < 0) {
			$res = -1;
			$message = 'Failed to generate CDAR file: ' . $result['message'];
			return ['res' => $res, 'message' => $message];
		}

		$filepath = $result['file'];
		if (file_exists($filepath)) {
			dol_syslog(__METHOD__ . " Generated CDAR file path: " . $filepath, LOG_DEBUG, 0, "_einvoicing");

			// Extra headers
			$extraHeaders = [
				'Content-Type' => 'multipart/form-data'
			];

			// Params
			$params = [
				'flowInfo' => json_encode([
					"name" => "LC_" . $object->ref,
					"flowSyntax" => "CDAR"
				]),
				'file' => new CURLFile($filepath, 'application/xml', basename($filepath))
			];

			// Call API to send CDAR
			$response = $this->callApi("flows", "POSTALREADYFORMATED", $params, $extraHeaders, 'Send Status Message');

			// The CDAR temp file was only needed for the upload above; drop it now (unique name, #226).
			dol_delete_file($filepath);

			if ($response['status_code'] == 200 || $response['status_code'] == 202) {
				/**
				 * Document validation on the PDP side may take some time, so we initially set the status to
				 * "Sent", then make an additional call to retrieve the acknowledgment information:
				 * - If the validation is successful, we update the status of the electronic invoice accordingly.
				 * - If the PDP validation fails, we set the status to "Error" and log the reason.
				 * If no response is available yet, we wait for the next synchronization.
				 **/

				$flowId = $response['response']['flowId'] ?? '';

				// Update einvoice status with awaiting validation
				$einvoicing = new EInvoicing($db);
				//$einvoicing->insertOrUpdateExtLink($object->id, $object->element, $flowId, EInvoicing::STATUS_AWAITING_VALIDATION, $object->ref);
				$resStoreStatus = $einvoicing->storeStatusMessage($object->id, $object->element, $statusCode, '', 'out', $flowId, '', '', null, $reasonCode);

				// Call the API to retrieve flow details and check the validation status.
				$resource = 'flows/' . $flowId;
				$urlparams = array(
					'docType' => 'Metadata',
				);
				$resource .= '?' . http_build_query($urlparams);
				$response = $this->callApi(
					$resource,
					"GET",
					false,
					['Accept' => 'application/octet-stream'],
					'Check Status validation'
				);

				if ($response['status_code'] == 200 || $response['status_code'] == 202) {
					//dol_include_once('einvoicing/class/document.class.php');

					// Process flow data
					$flowData = array();
					try {
						$flowData = json_decode($response['response'], true);
					} catch (Exception $e) {
						return array('res' => -1, 'message' => "Failed to parse the json answer for flowId: " . $flowId);
					}

					// Update einvoice status with received validation result
					$syncStatus = $einvoicing::STATUS_AWAITING_VALIDATION;
					$ack_statusLabel = $flowData['acknowledgement']['status'] ?? '';
					if ($ack_statusLabel === 'Ok') { // So status is sent and validated so we log sent status
						$syncStatus = $statusCode;
					} else {
						if ($ack_statusLabel) {
							$syncStatus = $einvoicing->getDolibarrStatusCodeFromPdpLabel($ack_statusLabel);
						}
					}

					$syncRef = $flowData['trackingId'] ?? '';
					$syncComment = $flowData['acknowledgement']['details'][0]['reasonMessage'] ?? '';
					//$einvoicing->insertOrUpdateExtLink($object->id, $object->element, $flowId, $syncStatus, $syncRef, $syncComment);
					$einvoicing->updateStatusMessageValidation($resStoreStatus, '', $ack_statusLabel, $syncComment);

					// Log an event in the invoice timeline if status not pending
					// We have just POST a new status so we log a rcord here in agenda to remind date (even if message is pending, so not yet fully processed by AP)
					//if ($ack_statusLabel != 'Pending') {
						$eventLabel = "EINVOICING - ".$langs->trans("SendingStatus").' ['.$statusLabelToSend.']';
						$eventMessage = "EINVOICING - ".$langs->trans("SendingStatus")." (From sendStatusMessage) - [Dolibarr: " . $statusLabelToSend . ', '.$langs->trans("ResultOnAP").': '.$ack_statusLabel . (!empty($syncComment) ? " - " . $syncComment : "")."]";

						$resLogEvent = $this->addEvent('STATUS', $eventLabel, $eventMessage, $object);
					if ($resLogEvent < 0) {
						dol_syslog(__METHOD__ . " Failed to log event for flowId: {$flowId}", LOG_WARNING);
					}
					//}
				} else {
					dol_syslog(__METHOD__ . " Unable to retrieve flow details after sending status message for flowId: {$flowId}. Status code: " . $response['status_code'], LOG_WARNING);
					$res = 1;
					$message = 'Failed to retrieve flow details after sending status message. Status code: ' . $response['status_code'];
				}
			} else {
				$res = -1;
				$platformMessage = (string) (!empty($response['response']['message'])
					? $response['response']['message']
					: ($response['errorMessage'] ?? 'No message'));
				// Name the platform that refused: this wording is identical in every provider, so a bug
				// report quoting it alone never says which platform answered (issue #799).
				$message = 'Failed to send CDAR file to ' . $this->name . '. Status code: ' . $response['status_code'] . '. Message: ' . $platformMessage;
				// MDT-73 is the electronic address the status is sent to. The platform refuses the CDAR when
				// it does not know the vendor under the address the module used, and says nothing about what
				// to do next - while the received invoice stays impossible to approve or refuse, and so
				// impossible to delete. Name the third party and the field that fixes it.
				if (strpos($platformMessage, 'MDT-73') !== false) {
					if (empty($object->thirdparty)) {
						$object->fetch_thirdparty();
					}
					$vendorName = !empty($object->thirdparty->name) ? $object->thirdparty->name : ('#' . (int) $object->socid);
					$usedAddress = $cdarHandler->recipientURIID !== '' ? $cdarHandler->recipientURIID : '-';
					$message .= ' - ' . ($cdarHandler->recipientURIIDOrigin === 'routing'
						? $langs->trans('CdarAddressRefusedRecordedRouting', $vendorName, $usedAddress)
						: $langs->trans('CdarAddressRefusedNoRouting', $vendorName, $usedAddress));
				}
				return ['res' => $res, 'message' => $message];
			}
		} else {
			$res = -1;
			$message = 'CDAR file does not exist: ' . $filepath;
			return ['res' => $res, 'message' => $message];
		}

		return ['res' => $res, 'message' => $message];
	}
}
