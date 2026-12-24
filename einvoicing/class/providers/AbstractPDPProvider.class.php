<?php
/* Copyright (C) 2025       Laurent Destailleur         <eldy@users.sourceforge.net>
 * Copyright (C) 2026		Jose Martinez				<jose.martinez@pichinov.com>
 * Copyright (C) 2025       Mohamed DAOUD               <mdaoud@dolicloud.com>
 * Copyright (C) 2026		MDW							<mdeweerd@users.noreply.github.com>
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
 * \file    einvoicing/class/providers/AbstractPDPProvider.class.php
 * \ingroup einvoicing
 * \brief   Base class for all PDP provider integrations.
 */

require_once __DIR__ . '/../protocols/ProtocolManager.class.php';
require_once __DIR__ . '/../document.class.php';
require_once __DIR__ . '/../../lib/einvoicing.lib.php';	// removeAllSpaces(), used to normalize an electronic address


/**
 * AbstractPDPProvider
 */
abstract class AbstractPDPProvider
{
	/** @var DoliDB Database handler */
	public $db;

	/** @var string Error message */
	public $error;

	/** @var array Error messages */
	public $errors = [];

	/** @var array Provider configuration parameters */
	protected $config = [];

	/** @var array<string,null|int|string> OAuth token information */
	protected $tokenData = [];

	/** @var AbstractProtocol Exchange protocol */
	public $exchangeProtocol;

	/** @var ?string Provider name */
	public $providerName;

	/** @var string Short provider code, defined by each concrete provider (e.g. 'SuperPDP', 'Esalink') */
	public $name;

	/** @var string Help message to guide users in obtaining credentials for this provider */
	public $helpToGetCredentials;

	public static $EINVOICING_LAST_IMPORT_KEY;


	/**
	 * Constructor
	 *
	 * Load setup properties and last token.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->config = [];
		$this->tokenData = [];
		$this->providerName = null;
	}

	/**
	 * Validate configuration parameters before API calls.
	 *
	 * @param 	int		$mode 	0 check that user/pass is set, 1 check that token is set
	 * @return 	bool 			True if configuration is valid.
	 */
	abstract public function validateConfiguration($mode = 1);


	/**
	 * Get access token from OAUth server and save it into database.
	 * This erase old token.
	 *
	 * @return string|null 		Access token or null on failure.
	 * @see getTokenData() to get current token in memory (loaded by fetchOAuthTokenDB in constructor)
	 */
	abstract public function getAccessToken();

	/**
	 * Get current token in memory (loaded by fetchOAuthTokenDB in constructor)
	 *
	 * @return array<string,null|int|string>	Token, empty when none is stored (fetchOAuthTokenDB() returned false)
	 */
	public function getTokenData()
	{
		return is_array($this->tokenData) ? $this->tokenData : [];
	}

	/**
	 * Return of a token is expired
	 *
	 * @return boolean	yes or no
	 */
	public function isTokenExpired()
	{
		if (!empty($this->tokenData['token_expires_at'])) {
			try {
				// Check date
				$expiryDate = $this->tokenData['token_expires_at'];
				$now = dol_now();
				$expired = ($now >= ($expiryDate - 60));
				//var_dump($this->tokenData, dol_print_date($expiryDate, 'standard', 'gmt').' UTC', $expiryDate, $now, $expired);exit;

				return $expired;	// We report token as expired 60 seconds before real end.
			} catch (Exception $e) {
				return true;
			}
		}

		return true;
	}

	/**
	 * Refresh access token.
	 *
	 * @return string|null 		New access token or null on failure.
	 */
	abstract public function refreshAccessToken();


	/**
	 * Perform a health check call for the provider endpoint.
	 *
	 * @return array Contains 'status' (bool) and 'message' (string)
	 */
	abstract public function checkHealth();

	/**
	 * Retrieve and format remote account/company information from the provider and peppol directory, if available,
	 * For display to the user.
	 *
	 * @return array{status_code:int,message:string}
	 */
	abstract public function getRemoteInfo();

	/**
	 * Get the base API URL for provider depending on the mode (authentication or regular API calls).
	 *
	 * @param string 	$mode 		'auth', 'api' or 'ap_api'
	 * @return string				URL of the endpoint to call depending on the mode (authentication or regular API calls)
	 */
	public function getApiUrl($mode = 'api')
	{
		// Use getDolGlobalInt so that EINVOICING_LIVE = "0" is correctly treated as test mode.
		// A previous "$prod != ''" comparison was incorrect because '0' != '' is true in PHP,
		// which made the module hit the production endpoint as soon as the user had ever toggled
		// the "real mode" switch (the const gets stored as "0" instead of being deleted).
		$prod = getDolGlobalInt('EINVOICING_LIVE');

		$url = '';
		if ($mode === 'auth') {
			$url = $this->config['test_auth_url'];
			if (!empty($prod)) {
				$url = $this->config['prod_auth_url'];
			}
			return $url;
		} elseif ($mode === 'api') {
			$url = $this->config['test_api_url'];
			if (!empty($prod)) {
				$url = $this->config['prod_api_url'];
			}
		} elseif ($mode === 'ap_api') {
			$url = $this->config['ap_api_url'];
			if (!empty($prod)) {
				$url = $this->config['ap_api_url'];
			}
		} elseif ($mode === 'afnor_directory') {
			// Base of the standardized AFNOR Directory Service (XP Z12-013). Only providers that expose
			// it set the config keys; the others return an empty string and skip the standardized check.
			$url = !empty($this->config['test_afnor_directory_url']) ? $this->config['test_afnor_directory_url'] : '';
			if (!empty($prod) && !empty($this->config['prod_afnor_directory_url'])) {
				$url = $this->config['prod_afnor_directory_url'];
			}
		}

		return $url;
	}

	/**
	 * Check if the provider has a validator endpoint.
	 *
	 * @return bool True if the provider has a validator endpoint, false otherwise.
	 */
	public function hasValidator(): bool
	{
		return !empty($this->config['has_validator']);
	}

	/**
	 * Check whether a recipient has an active reception address in the Approved Platforms
	 * directory before attempting to send an e-invoice.
	 *
	 * A recipient that is absent from the directory, or present but without any active routing
	 * line, cannot receive electronic invoices: sending would be rejected by the platform with
	 * a routing error (lifecycle fr:213). Checking beforehand let the caller warn the user with
	 * a clear message instead of the opaque platform rejection.
	 *
	 * Providers that do not expose a directory lookup keep the default 'unsupported' status so
	 * the feature degrades gracefully and never blocks them.
	 *
	 * A SIREN can hold several reception addresses (the bare SIREN and one per SIRET) but only the
	 * BT-49 one receives the invoice: pass it as $addressingidentifier so the answer is about it alone.
	 *
	 * @param 	string 	$idprof1 				Recipient professional id 1 (SIREN for France)
	 * @param 	string 	$addressingidentifier 	Routing address the invoice is actually sent to (BT-49). Empty to answer on any line declared for the SIREN, which is what a caller with no invoice at hand wants.
	 * @return 	array{status:string,reachable:int,entries:int,active:int,unknown:int,identifier:string,linestatus:string,platform:string,effectivedate:int,message:string,messageparam:string,httpcode:int}
	 *								status: unsupported|error|absent|inactive|undetermined|routable|unknownaddress ;
	 *								reachable: 1 routable, 0 not routable, -1 unknown ;
	 *								identifier: electronic address the answer is about ;
	 *								linestatus/platform: directoryLineStatus and platformType of that address,
	 *								reported to the user so a positive answer carries its provenance ;
	 *								message: translation key naming where the answer comes from, with
	 *								messageparam as its single parameter when the key takes one.
	 */
	public function checkRecipientDirectory($idprof1, $addressingidentifier = '')
	{
		$result = array('status' => 'unsupported', 'reachable' => -1, 'entries' => 0, 'active' => 0, 'unknown' => 0, 'identifier' => '', 'linestatus' => '', 'platform' => '', 'effectivedate' => 0, 'message' => '', 'messageparam' => '', 'httpcode' => 0);

		// The standardized route check uses the AFNOR Directory Service (XP Z12-013), so any conformant
		// Approved Platform is supported. A provider that does not expose that base keeps the
		// 'unsupported' status (it may still override this method with its own directory lookup).
		$base = $this->getApiUrl('afnor_directory');
		if (empty($base) || !method_exists($this, 'callApi')) {
			return $result;
		}

		$siren = preg_replace('/[^0-9]/', '', (string) $idprof1);
		if (!preg_match('/^[0-9]{9}$/', (string) $siren)) {
			$result['status'] = 'error';
			$result['message'] = 'EInvoicingDirectoryNoSiren';
			return $result;
		}

		// 1) Search the directory lines for a reception address declared for this SIREN. No 'fields' is
		//    sent: the accepted values are limited to addressingIdentifier, siren, siret and
		//    addressingSuffix, so asking for 'directoryLineStatus' is rejected (HTTP 400) even though
		//    platforms do return it. Omitting the list is the only way to get the whole line.
		$body = json_encode(array('filters' => array('siren' => array('op' => 'strict', 'value' => $siren))));
		$response = $this->callApi('afnor-directory/v1/directory-line/search', 'POST', $body, array(), 'precheck_directory');
		$result['httpcode'] = (int) (isset($response['status_code']) ? $response['status_code'] : 0);

		if ($result['httpcode'] != 200) {
			$result['status'] = 'error';
			$result['message'] = isset($response['errorMessage']) ? $response['errorMessage'] : ('HTTP ' . $result['httpcode']);
			return $result;
		}

		$lines = array();
		if (isset($response['response']['results']) && is_array($response['response']['results'])) {
			$lines = $response['response']['results'];
		}
		// The search answers one page (25 lines on SuperPDP): a SIREN with more addresses, like the French State
		// with one per service, loses the address this invoice is sent to. Ask for that one by its exact identifier,
		// still under the same SIREN, rather than paging through thousands of lines on every check. Only when the
		// page is short of the total (SuperPDP and Esalink name it differently); a missing total counts as short.
		$wanted = self::normalizeAddressingIdentifier($addressingidentifier);
		$total = isset($response['response']['totalNumberOfResults']) ? $response['response']['totalNumberOfResults'] : (isset($response['response']['total_number_results']) ? $response['response']['total_number_results'] : null);
		if (!empty($lines) && $wanted !== '' && ($total === null || (int) $total > count($lines)) && !in_array($wanted, array_map(function ($line) {
			return self::normalizeAddressingIdentifier(isset($line['addressingIdentifier']) ? $line['addressingIdentifier'] : '');
		}, $lines), true)) {
			$exactbody = json_encode(array('filters' => array(
				'siren' => array('op' => 'strict', 'value' => $siren),
				'addressingIdentifier' => array('op' => 'strict', 'value' => $wanted),
			)));
			$exact = $this->callApi('afnor-directory/v1/directory-line/search', 'POST', $exactbody, array(), 'precheck_directory');
			if ((int) (isset($exact['status_code']) ? $exact['status_code'] : 0) == 200 && isset($exact['response']['results']) && is_array($exact['response']['results'])) {
				$lines = array_merge($lines, $exact['response']['results']);
			}
		}
		$result['entries'] = count($lines);

		if ($result['entries'] > 0 && $wanted !== '') {
			// Keep only the line of the address this invoice is sent to. Whoever recorded a routing
			// identifier for that third party (or forced one on the invoice) took responsibility for the
			// address: reporting on a sibling line, open or not, would answer a question nobody asked.
			$lines = array_values(array_filter($lines, function ($line) use ($wanted) {
				return self::normalizeAddressingIdentifier(isset($line['addressingIdentifier']) ? $line['addressingIdentifier'] : '') === $wanted;
			}));
			if (empty($lines)) {
				// The SIREN is in the directory, this address is not. Sending to an address the annuaire
				// does not declare is rejected with a routing error (fr:213) whatever the other lines say,
				// so this is a negative answer of its own, not an 'absent' recipient nor an 'inactive' one.
				$result['status'] = 'unknownaddress';
				$result['reachable'] = 0;
				$result['identifier'] = $wanted;
				return $result;
			}
		}

		if ($result['entries'] > 0) {
			// Only an 'Enabled' line can receive: 'Upcoming' (future effective date) and 'Disabled' ones
			// would be refused by the platform with a routing error (fr:213). A missing status proves
			// nothing either way, so it is counted apart rather than trusted.
			$firstunknown = '';
			$firstblocked = array('', '');
			foreach ($lines as $line) {
				$linestatus = isset($line['directoryLineStatus']) ? trim((string) $line['directoryLineStatus']) : '';
				if ($linestatus === '') {
					$result['unknown']++;
					if ($firstunknown === '' && !empty($line['addressingIdentifier'])) {
						$firstunknown = (string) $line['addressingIdentifier'];
					}
					continue;
				}
				if (strtolower($linestatus) != 'enabled') {
					if ($firstblocked[0] === '') {
						$firstblocked = array($linestatus, isset($line['platformType']) ? (string) $line['platformType'] : '');
					}
					continue;
				}
				$result['active']++;
				if ($result['identifier'] === '' && !empty($line['addressingIdentifier'])) {
					$result['identifier'] = (string) $line['addressingIdentifier'];
					$result['linestatus'] = $linestatus;
					$result['platform'] = isset($line['platformType']) ? (string) $line['platformType'] : '';
				}
			}

			if ($result['active'] > 0) {
				// The recipient has an enabled reception address on an Approved Platform.
				$result['status'] = 'routable';
				$result['reachable'] = 1;
			} elseif ($result['unknown'] > 0) {
				// Lines declared without a status, and it cannot be asked for: XP Z12-013 does not allow
				// directoryLineStatus as a search field, and a platform omitting it in the search omits it
				// on GET directory-line too. Enabled and upcoming are indistinguishable here: stay
				// non-conclusive so the caller fails open.
				$result['status'] = 'undetermined';
				$result['reachable'] = -1;
				$result['identifier'] = $firstunknown;
				$result['message'] = 'EInvoicingDirectoryNoLineStatus';
			} else {
				// Declared in the annuaire but no line able to receive yet. The line status is reported so
				// the user can tell a line waiting for its effective date ('Upcoming') from a closed one
				// ('Disabled'); the search answer carries no effective date to display, only the status.
				$result['status'] = 'inactive';
				$result['reachable'] = 0;
				$result['linestatus'] = $firstblocked[0];
				$result['platform'] = $firstblocked[1];
			}

			return $result;
		}

		// 2) No directory line: tell apart a legal unit known to the directory but not able to receive
		//    yet (inactive) from a SIREN that is unknown to the directory (absent).
		//    The search is used rather than the 'siren/code-insee:<siren>' consultation, which not every
		//    Approved Platform serves. An unknown SIREN answers 404 or an empty result set: both absent.
		$consultbody = json_encode(array('filters' => array('siren' => array('op' => 'strict', 'value' => $siren))));
		$consult = $this->callApi('afnor-directory/v1/siren/search', 'POST', $consultbody, array(), 'precheck_directory');
		$consultcode = (int) (isset($consult['status_code']) ? $consult['status_code'] : 0);
		if ($consultcode == 200 && !empty($consult['response']['results'][0]['siren'])) {
			$result['status'] = 'inactive';
		} else {
			$result['status'] = 'absent';
		}
		$result['reachable'] = 0;
		return $result;
	}

	/**
	 * Normalize an electronic address so two writings of the same one compare equal.
	 *
	 * Dolibarr records the bare address, while a user adds spaces to read it and a platform may prefix
	 * the scheme ('0225:' for the French SIREN scheme). Neither may turn a match into a mismatch.
	 *
	 * @param 	string 	$identifier 	Electronic address, as recorded or as returned by a platform
	 * @return 	string 					Comparable form of that address, empty when there is none
	 */
	protected static function normalizeAddressingIdentifier($identifier)
	{
		$identifier = removeAllSpaces((string) $identifier);

		$reg = array();
		if (preg_match('/^[0-9]{4}:(.+)$/', $identifier, $reg)) {
			$identifier = $reg[1];
		}

		return $identifier;
	}

	/**
	 * Generate a UUID used to correlate logs between Dolibarr and PDP.
	 *
	 * This function creates a random UUID.
	 * It can be used as a Request-Id header to trace requests
	 * and unify logs across distributed systems (Dolibarr and PDP).
	 *
	 * @return string A random UUID v4 string, e.g. "550e8400-e29b-41d4-a716-446655440000"
	 */
	public function generateUuidV4(): string
	{
		// Generate 16 random bytes (128 bits)
		$data = random_bytes(16);

		// Set version to 0100 (UUID v4)
		$data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
		// Set variant to 10xxxxxx (RFC 4122)
		$data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

		// Convert to standard UUID format
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
	}

	/**
	 * Get the base API URL for Esalink PDP
	 *
	 * @return array
	 */
	public function getConf()
	{
		return $this->config;
	}


	/**
	 * Set the setup factory specific to the provider.
	 *
	 * Optional: a provider with nothing of its own to configure keeps this empty block, and the setup
	 * page then simply shows nothing under the common one.
	 *
	 * @param FormSetup $formSetup 			The form setup object to initialize
	 * @param string 	$prefix 			The prefix for configuration keys ('EINVOICING_MYPDP_')
	 * @param string 	$prefixenv 			'prod' or 'test', depending on EINVOICING_LIVE
	 * @param array 	$providersConfig 	The array containing providers configuration
	 * @param array 	$TFieldProtocols 	The array of available protocols to set in the select field
	 * @param array 	$TFieldProfiles 	The array of available profiles to set in the select field
	 * @return void
	 */
	public function initFormSetup(&$formSetup, $prefix, $prefixenv, $providersConfig, $TFieldProtocols, $TFieldProfiles)
	{
		// Nothing to add to the setup page by default.
	}


	/**
	 * Get a document of a flow from its id and doc type.
	 *
	 * The copy stored when the flow was collected is read first, so processing a collected flow needs
	 * no call to the access point. The access point is asked when nothing is stored for that document.
	 *
	 * @param string	$flowId 		The id of the flow
	 * @param string	$docType 		The type of document we want to return
	 * @param string	$callType		The type of call to use when calling API
	 * @return array{status_code:int,response:null|string|array<string,mixed>,errorCode?:string,errorMessage?:string,id?:int,call_id?:string,stored?:int}
	 */
	public function fetchFlowData($flowId, $docType, $callType = '')
	{
		if (!in_array($docType, ['Metadata', 'Original', 'Converted', 'ReadableView'])) {
			$docType = 'Converted';
		}

		$stored = $this->readStoredFlowDocument($flowId, $docType);
		if ($stored !== null) {
			return $stored;
		}

		return $this->fetchFlowDataFromApi($flowId, $docType, $callType);
	}

	/**
	 * Get a document of a flow from the access point.
	 *
	 * @param string	$flowId 		The id of the flow
	 * @param string	$docType 		'Metadata', 'Original', 'Converted' or 'ReadableView'
	 * @param string	$callType		The type of call to use when calling API, empty for an unlogged call
	 * @return array{status_code:int,response:null|string|array<string,mixed>,errorCode?:string,errorMessage?:string,id?:int,call_id?:string}
	 */
	protected function fetchFlowDataFromApi($flowId, $docType, $callType = '')
	{
		// Retrieve the PDF file converted by Access Point
		$flowResource = 'flows/' . $flowId;
		$flowUrlparams = array(
			'docType' => $docType,
		);
		$flowResource .= '?' . http_build_query($flowUrlparams);
		$flowResponse = $this->callApi(
			$flowResource,
			"GET",
			false,
			['Accept' => 'application/octet-stream'],
			$callType
		);

		return $flowResponse;
	}

	/**
	 * Pick, among the documents the access point holds for a flow, the first one this module can read.
	 *
	 * 'Converted' (rewritten into the syntax set on the access point account) is tried first, as it
	 * shields the import from an issuer emitting a syntax with no reader here, such as UBL. That
	 * setting lives outside Dolibarr and may be unset or unsupported, so 'Original' then 'ReadableView'
	 * are tried in turn rather than failing the flow on the first miss.
	 *
	 * @param	string			$flowId				Identifier of the flow to read
	 * @param	ProtocolManager	$protocolManager	Protocol factory used to recognize the documents
	 * @return	array{file:?string,protocol:?AbstractProtocol,protocol_name:string,doc_type:string,fetched:int,documents:array<string,string>,attempts:string[],client_not_configured:bool}	The importable document, or a null protocol and the reason each shape was rejected
	 */
	protected function fetchImportableFlowDocument($flowId, $protocolManager)
	{
		$result = array(
			'file' => null,
			'protocol' => null,
			'protocol_name' => '',
			'doc_type' => '',
			'fetched' => 0,				// nb of documents the access point did return, whatever their syntax
			'documents' => array(),		// every document returned, by docType, readable or not
			'attempts' => array(),
			'client_not_configured' => false
		);

		// Always the Converted first, so the import reads the format set on the access point account.
		// The Original is kept beside it with EINVOICING_SAVE_ALWAYS_ALSO, see fetchOtherReceivedFormats().
		foreach (array('Converted', 'Original', 'ReadableView') as $docType) {
			$flowResponse = $this->fetchFlowData($flowId, $docType, 'get_flow_for_supplier_invoice');

			if ($flowResponse['status_code'] != 200) {
				if (isset($flowResponse['errorCode']) && $flowResponse['errorCode'] == 'CLIENT_NOT_CONFIGURED') {
					// The access point has no conversion syntax configured for this client
					$result['client_not_configured'] = true;
				}
				$result['attempts'][] = $docType . ": HTTP " . $flowResponse['status_code'] . (empty($flowResponse['errorMessage']) ? '' : ' - ' . $flowResponse['errorMessage']);
				continue;
			}

			$result['fetched']++;

			$content = (string) $flowResponse['response'];
			$result['documents'][$docType] = $content;
			$protocolName = $protocolManager->detectProtocolFromContent($content);
			if (empty($protocolName)) {
				$result['attempts'][] = $docType . ": unrecognized syntax";
				continue;
			}

			$protocol = $protocolManager->getProtocol($protocolName);
			if (empty($protocol)) {
				$result['attempts'][] = $docType . ": " . $protocolName . " is not supported";
				continue;
			}

			// What was recognized above is the syntax of the file, not the syntax of the invoice it
			// carries. Open the document before accepting it, or a syntax with no reader here is
			// handed to the reader of another one.
			$payloadReason = '';
			if ($this->readableInvoicePayload($content, $protocol, $protocolManager, $payloadReason) === null) {
				$result['attempts'][] = $docType . ": " . $protocolName . " but " . $payloadReason;
				continue;
			}

			if ($docType != 'Converted') {
				dol_syslog(__METHOD__ . " No usable 'Converted' document for flowId " . $flowId . " (" . implode(' | ', $result['attempts']) . "), reading the '" . $docType . "' one instead", LOG_WARNING, 0, "_einvoicing");
			}

			$result['file'] = $content;
			$result['protocol'] = $protocol;
			$result['protocol_name'] = $protocolName;
			$result['doc_type'] = $docType;
			break;
		}

		return $result;
	}

	/**
	 * What EINVOICING_SAVE_ALWAYS_ALSO asks to keep beside the imported document.
	 *
	 * 'original' adds the Original, 'original+readable' also the readable view when the imported
	 * document is already a PDF. EINVOICING_PREFER_ORIGINAL, which it replaces, reads as 'original'.
	 *
	 * @return	string	'', 'original' or 'original+readable'
	 */
	public static function getSaveAlwaysAlso()
	{
		$mode = getDolGlobalString('EINVOICING_SAVE_ALWAYS_ALSO');
		if ($mode === '' && getDolGlobalString('EINVOICING_PREFER_ORIGINAL')) {
			$mode = 'original';
		}

		return in_array($mode, array('original', 'original+readable'), true) ? $mode : '';
	}

	/**
	 * Whether the readable view of the access point is fetched with the imported document.
	 *
	 * @param	string	$protocolName	Protocol of the imported document
	 * @return	bool					True unless that document is already readable, a Factur-X PDF
	 */
	protected function wantsReadableView($protocolName)
	{
		return $protocolName != 'FACTURX' || static::getSaveAlwaysAlso() === 'original+readable';
	}

	/**
	 * The Original of a received flow, to be kept as an attached file beside the imported one.
	 *
	 * Only with EINVOICING_SAVE_ALWAYS_ALSO, and only when the Original is not the imported document.
	 * A document already fetched by fetchImportableFlowDocument() is not asked for twice, and a failure
	 * is logged without stopping the import.
	 *
	 * @param	string	$flowId		Identifier of the flow
	 * @param	array{doc_type:string,documents?:array<string,string>}	$importable	What fetchImportableFlowDocument() returned
	 * @return	array<string,string>	The raw documents to keep, by docType ('Original')
	 */
	protected function fetchOtherReceivedFormats($flowId, $importable)
	{
		$docType = 'Original';
		if (static::getSaveAlwaysAlso() === '' || $importable['doc_type'] == $docType) {
			return array();
		}

		if (isset($importable['documents'][$docType])) {
			return array($docType => $importable['documents'][$docType]);
		}

		$flowResponse = $this->fetchFlowData($flowId, $docType, 'get_other_format_for_supplier_invoice');
		if ($flowResponse['status_code'] != 200 || (string) $flowResponse['response'] === '') {
			dol_syslog(__METHOD__ . " No '" . $docType . "' document kept for flowId " . $flowId . ": HTTP " . $flowResponse['status_code'] . (empty($flowResponse['errorMessage']) ? '' : ' - ' . $flowResponse['errorMessage']), LOG_WARNING, 0, '_einvoicing');
			return array();
		}

		return array($docType => (string) $flowResponse['response']);
	}

	/**
	 * The invoice a document carries, once its container has been opened, when this module can read it.
	 *
	 * detectProtocolFromContent() answers on the container alone: a PDF is 'FACTURX' on its '%PDF-'
	 * header, while the embedded invoice is picked by file name and may be UBL ('xrechnung.xml'), which
	 * has no reader here. Only "can this be read at all" is answered: the document keeps its container
	 * type, a Factur-X PDF is still imported as Factur-X.
	 *
	 * @param	string				$content			Raw document, as the access point returned it
	 * @param	AbstractProtocol	$protocol			Protocol recognized on the container
	 * @param	ProtocolManager		$protocolManager	Protocol factory used to recognize the payload
	 * @param	string				$reason				Filled with why the payload was rejected
	 * @return	?string									The invoice inside, or null when it cannot be read
	 */
	protected function readableInvoicePayload($content, $protocol, $protocolManager, &$reason)
	{
		$reason = '';

		try {
			// AbstractProtocol::extractXmlFromFileContent() returns the content unchanged, so a
			// document that is already an XML is its own payload and this costs nothing there.
			$payload = (string) $protocol->extractXmlFromFileContent($content);
		} catch (Throwable $e) {
			// A PDF with no embedded invoice at all raises ZugferdNoPdfAttachmentFoundException here.
			$reason = "its container holds no invoice - " . $e->getMessage();
			return null;
		}

		$payloadName = $protocolManager->detectProtocolFromContent($payload);
		if (empty($payloadName)) {
			$reason = "what it carries is in an unrecognized syntax";
			return null;
		}

		if (empty($protocolManager->getProtocol($payloadName))) {
			$reason = "what it carries is " . $payloadName . ", which is not supported";
			return null;
		}

		return $payload;
	}

	/**
	 * Tell whether a document would be accepted by the import, running the same checks as fetchImportableFlowDocument().
	 * Used by the developer tools to test a file without fetching it from the access point.
	 *
	 * @param	string			$content			Raw document (PDF or XML)
	 * @param	ProtocolManager	$protocolManager	Protocol factory used to recognize the document
	 * @return	array{readable:bool,protocol_name:string,payload_name:string,payload:string,reason:string}	Result of the checks
	 */
	public function checkImportableContent($content, $protocolManager)
	{
		$result = array('readable' => false, 'protocol_name' => '', 'payload_name' => '', 'payload' => '', 'reason' => '');

		$protocolName = $protocolManager->detectProtocolFromContent($content);
		if (empty($protocolName)) {
			$result['reason'] = "unrecognized syntax";
			return $result;
		}
		$result['protocol_name'] = $protocolName;

		$protocol = $protocolManager->getProtocol($protocolName);
		if (empty($protocol)) {
			$result['reason'] = $protocolName . " is not supported";
			return $result;
		}

		$payloadReason = '';
		$payload = $this->readableInvoicePayload($content, $protocol, $protocolManager, $payloadReason);
		if ($payload === null) {
			$result['reason'] = $protocolName . " but " . $payloadReason;
			return $result;
		}

		$result['readable'] = true;
		$result['payload'] = $payload;
		$result['payload_name'] = (string) $protocolManager->detectProtocolFromContent($payload);

		return $result;
	}

	/**
	 * Send a sample electronic invoice for testing purposes.
	 * This function generates a sample invoice and sends it to PDP
	 *
	 * @param 	int 			$onlymake		1=to only make the sample
	 * @return 	array|string 					True if the invoice was successfully sent, false otherwise.
	 */
	abstract public function sendSampleInvoice($onlymake = 0);


	/**
	 * Validate an electronic invoice file using the provider's validation service.
	 *
	 * @param 	int 	$idinvoice 	ID of the invoice to check
	 * @param 	string 	$filePath 	Path to the invoice file to validate
	 * @return 	array|string 		Validation result or error message.
	 */
	abstract public function validateEInvoiceFile($idinvoice, $filePath);


	/**
	 * Call the provider API.
	 *
	 * @param string 						$resource 	    Resource relative URL ('Flows', 'healthcheck' or others)
	 * @param 'POST'|'GET'|'HEAD'|'PUT'|'PUTALREADYFORMATED'|'POSTALREADYFORMATED'|'DELETE' $method         HTTP method (dolibarr's types)
	 * @param string|false|array<string,mixed> 	$options 	    Body of the request: a JSON encoded string, or an array carrying a CURLFile for a multipart upload. False when there is none.
	 * @param array<string, string>         $extraHeaders   Optional additional headers
	 * @param string|null                   $callType       Functional type of the API call for logging purposes (e.g., 'sync_flows', 'send_invoice')
	 *
	 * @return array{status_code:int,response:null|string|array<string,mixed|array<string,mixed>>,call_id:null|string}
	 */
	abstract public function callApi($resource, $method, $options = false, $extraHeaders = [], $callType = '');

	/**
	 * Synchronize flows with EsaLink.
	 * @param   int   $syncFromDate     Timestamp from which to start synchronization. If 0, begins from epoch (1970-01-01).
	 * @param   int   $limit            Maximum number of flows to synchronize. 0 means no limit.
	 *
	 * @return 	bool|array{res:int, messages:string[], totalFlows?:?int, alreadyExist?:int, syncedFlows?:int, batchlimit?:int, actions?:array<string,array{actionurl:string,actioncode:string,action:string,businessmessage:string}>, details?:string[], errors?:string[]} 	True on success, false on failure along with messages, details for debugging, the errors that aborted the run, and suggested optional actions.
	 */
	abstract public function syncFlows($syncFromDate = 0, $limit = 0);

	/**
	 * sync flow data.
	 *
	 * @param string $flowId        FlowId
	 * @param string|null $call_id  Call ID for logging purposes
	 *
	 * @return array{res:int, message:string, action?:string|null, actioncode?:string|null, actionurl?:string|null, actiondata?:array<string,mixed>, allactiondata?:array<string,array<string,mixed>>, postponeflow?:int, businessmessage?:string} Returns array with 'res' (1 on success, 0 if exists or already processed, -1 on failure) with a 'message' and, for a business error, the action to do. 'postponeflow' marks a failure worth retrying later.
	 */
	abstract public function syncFlow($flowId, $call_id = null);

	/**
	 * Have the value of a setup field stored encrypted, whatever its constant is named.
	 *
	 * dolibarr_set_const() decides on the END of the name, and the environment marker of the production
	 * credentials hides the keyword it matches (#599, #1013). dolEncrypt() returns an already encrypted
	 * string unchanged, so a core that does encrypt that name still stores a single layer.
	 *
	 * @param	FormSetupItem	$item	Setup field holding a credential
	 * @return	void
	 */
	protected function storeThisFieldEncrypted($item)
	{
		$item->setSaveCallBack(function (FormSetupItem $credentialitem) {
			$res = dolibarr_set_const($credentialitem->db, $credentialitem->confKey, AbstractPDPProvider::encryptIfReadable((string) $credentialitem->fieldValue), 'chaine', 0, '', $credentialitem->entity);

			return ($res < 0 ? -1 : 1);
		});
	}

	/**
	 * Encrypt a credential, unless this core would not give it back.
	 *
	 * Dolibarr 23 refuses a decrypted value that is not plain ASCII and hands the encrypted string over
	 * instead (its dolDecrypt() tests ascii_check(), which 24 relaxed to ascii or utf8), so a password
	 * carrying an accent would come back unusable. Such a value is stored the way it was before.
	 *
	 * @param	string	$value	Value of the credential
	 * @return	string			What to store: encrypted, or the value itself when it would not read back
	 */
	public static function encryptIfReadable($value)
	{
		$encrypted = dolEncrypt((string) $value);

		return (dolDecrypt($encrypted) === (string) $value) ? $encrypted : (string) $value;
	}

	/**
	 * Serialize OAuth token refreshes for this service across concurrent requests (cron, page loads,
	 * several browser tabs, ...).
	 *
	 * A refresh_token is single-use: if two requests both read the same (still valid) refresh_token
	 * and submit it concurrently, the provider processes one and rejects the other as an already-used
	 * token. Some providers treat that reuse as a theft signal and revoke the whole token family,
	 * including the one the first, successful call just obtained - turning a benign race into a
	 * permanent lockout that only a full re-authorization can fix.
	 *
	 * Uses a named/advisory lock on MySQL/MariaDB (GET_LOCK) and PostgreSQL (pg_try_advisory_lock,
	 * polled since Postgres advisory locks have no built-in timeout). Both are released automatically
	 * if the holding connection dies, so a crashed process cannot leave the lock stuck forever. No
	 * portable equivalent on other drivers (sqlite3): a sqlite3 install is single-writer by nature, so
	 * this race is far less of a concern there, and we proceed without a lock rather than block it.
	 *
	 * @param	int		$timeout	Max seconds to wait for the lock
	 * @return	bool				True if the lock was acquired (false: proceed without it, e.g. a
	 *								driver with no lock support here, or a lock still held past the timeout)
	 */
	protected function acquireRefreshLock($timeout = 10)
	{
		global $db;

		$lockname = $this->getOAuthServiceName().'_refresh';

		if ($db->type == 'mysqli') {
			$resql = $db->query("SELECT GET_LOCK('".$db->escape($lockname)."', ".((int) $timeout).") as acquired");
			if (!$resql) {
				return false;
			}

			$obj = $db->fetch_object($resql);

			return !empty($obj) && (int) $obj->acquired === 1;
		}

		if ($db->type == 'pgsql') {
			// pg_advisory_lock() takes a bigint key, not a name: hash the lock name into one. No native
			// timeout on Postgres advisory locks, so poll the non-blocking pg_try_advisory_lock() instead.
			$lockkey = (int) crc32($lockname); // Fits an int8/bigint on any PHP build (32-bit CRC).
			$deadline = time() + $timeout;
			do {
				$resql = $db->query("SELECT pg_try_advisory_lock(".$lockkey.") as acquired");
				if ($resql) {
					$obj = $db->fetch_object($resql);
					if (!empty($obj) && ($obj->acquired === 't' || $obj->acquired == 1)) {
						return true;
					}
				}
				usleep(200000);
			} while (time() < $deadline);

			return false;
		}

		return false;
	}

	/**
	 * Release the lock acquired by acquireRefreshLock().
	 *
	 * @return	void
	 */
	protected function releaseRefreshLock()
	{
		global $db;

		$lockname = $this->getOAuthServiceName().'_refresh';

		if ($db->type == 'mysqli') {
			$db->query("SELECT RELEASE_LOCK('".$db->escape($lockname)."')");
		} elseif ($db->type == 'pgsql') {
			$db->query("SELECT pg_advisory_unlock(".((int) crc32($lockname)).")");
		}
	}

	/**
	 * Service name used as the OAuth token storage key (and, by acquireRefreshLock(), as the lock
	 * name) for this provider/environment. Same value saveOAuthTokenDB()/fetchOAuthTokenDB() build
	 * inline; kept in sync manually since those two are not going through this helper.
	 *
	 * @return	string
	 */
	protected function getOAuthServiceName()
	{
		return $this->config['dol_prefix'] . '_' . ($this->config['live'] ? 'PROD' : 'TEST');
	}

	/**
	 * Insert or update OAuth token for the given PDP.
	 *
	 * @param  string      $accessToken    Access token string
	 * @param  string|null $refreshToken   refresh token string
	 * @param  int|null    $expiresIn      token validity in seconds
	 * @return bool                        True if success, false otherwise
	 */
	public function saveOAuthTokenDB($accessToken, $refreshToken = null, $expiresIn = null)
	{
		global $conf;

		$db = $this->getTokenStorageDb();

		$now = dol_now();

		// Calculate expiration timestamp if provided
		$expire_at = $expiresIn !== null ? $now + (int) $expiresIn : null;

		// Build service name depending on environment
		$serviceName = $this->config['dol_prefix'] . '_' . ($this->config['live'] ? 'PROD' : 'TEST');

		// For backward compatibility with Dolibarr versions < 23.0.0
		if (version_compare(DOL_VERSION, '23.0.0-alpha', '<')) {
			$forceentity = $conf->entity;
			if (getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP")) {
				$forceentity = getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP");
			}

			// Neither '_TOKEN' nor '_REFRESH' is in the list dolibarr_set_const() matches, so both would
			// be stored as received. They are decrypted when the constants are loaded, and by fetchOAuthTokenDB() in memory.
			dolibarr_set_const($db, $serviceName.'_TOKEN', self::encryptIfReadable($accessToken), 'chaine', 0, '', $forceentity);

			if ($refreshToken !== null) {
				dolibarr_set_const($db, $serviceName.'_REFRESH', self::encryptIfReadable($refreshToken), 'chaine', 0, '', $forceentity);
			}

			if ($expire_at !== null) {
				dolibarr_set_const($db, $serviceName.'_EXPIRE', $expire_at, 'chaine', 0, '', $forceentity);
			}
		} else {
			// Check if a token already exists for this service

			$forceentity = $conf->entity;
			if (getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP")) {
				$forceentity = getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP");
			}

			$sql_check = "SELECT rowid FROM ".MAIN_DB_PREFIX."oauth_token";
			$sql_check .= " WHERE service = '".$db->escape($serviceName)."'";
			$sql_check .= " AND entity = ".((int) $forceentity);

			$resql = $db->query($sql_check);
			if (!$resql) {
				$this->errors[] = __METHOD__." SQL error (check): ".$db->lasterror();
				return false;
			}

			if ($db->num_rows($resql) > 0) {
				// --- Update existing token ---
				$sql  = "UPDATE ".MAIN_DB_PREFIX."oauth_token SET ";
				$sql .= "tokenstring = '".$db->escape(self::encryptIfReadable($accessToken))."'";
				if ($refreshToken !== null) {
					$sql .= ", tokenstring_refresh = '".$db->escape(self::encryptIfReadable($refreshToken))."'";
				}
				if ($expire_at !== null) {
					$sql .= ", expire_at = '".$db->idate($expire_at, 'gmt')."'";
				}
				$sql .= " WHERE service = '".$db->escape($serviceName)."'";
				$sql .= " AND entity = ".((int) $forceentity);
			} else {
				// --- Insert new token ---
				$sql  = "INSERT INTO ".MAIN_DB_PREFIX."oauth_token (service, tokenstring";
				$sql .= $refreshToken !== null ? ", tokenstring_refresh" : "";
				$sql .= ", datec";
				$sql .= $expire_at !== null ? ", expire_at" : "";
				$sql .= ", entity) VALUES (";
				$sql .= "'".$db->escape($serviceName)."', ";
				$sql .= "'".$db->escape(self::encryptIfReadable($accessToken))."'";
				$sql .= $refreshToken !== null ? ", '".$db->escape(self::encryptIfReadable($refreshToken))."'" : "";
				$sql .= ", '".$db->idate($now)."'";
				$sql .= $expire_at !== null ? ", '".$db->idate($expire_at, 'gmt')."'" : "";
				$sql .= ", ".(int) $forceentity.")";
			}

			// Execute SQL
			$res = $db->query($sql);
			if (!$res) {
				$this->errors[] = __METHOD__." SQL error (insert/update): ".$db->lasterror();
				return false;
			}
		}

		// Update config array
		$this->tokenData['token'] = $accessToken;
		$this->tokenData['token_expires_at'] = $expire_at;
		$this->tokenData['refresh_token'] = $refreshToken;

		return true;
	}


	/**
	 * Retrieve OAuth token for the given PDP service.
	 *
	 * @param	int		$forceentity		0=Use current entity, >0=Use specific entity
	 * @return 	array{token:string,refresh_token:string,token_expires_at:string}|false   Array with keys 'access_token', 'refresh_token', 'expire_at', or false if not found
	 */
	public function fetchOAuthTokenDB($forceentity = 0)
	{
		global $conf;

		// Build service name depending on environment
		$serviceName = $this->config['dol_prefix'] . '_' . ($this->config['live'] ? 'PROD' : 'TEST');

		// For backward compatibility with Dolibarr versions < 23.0.0
		if (version_compare(DOL_VERSION, '23.0.0-alpha', '<')) {
			$token = getDolGlobalString($serviceName.'_TOKEN');
			$refresh = getDolGlobalString($serviceName.'_REFRESH');
			$expire = getDolGlobalString($serviceName.'_EXPIRE');

			if ($forceentity) {
				require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";

				$db = $this->getTokenStorageDb();
				$token = dolibarr_get_const($db, $serviceName.'_TOKEN', (int) $forceentity);
				$refresh = dolibarr_get_const($db, $serviceName.'_REFRESH', (int) $forceentity);
				$expire = dolibarr_get_const($db, $serviceName.'_EXPIRE', (int) $forceentity);
			}

			if (empty($token)) {
				return false;
			}

			// dolibarr_set_const() leaves in memory the value it stored, encrypted by saveOAuthTokenDB(). dolDecrypt()
			// returns unchanged a value already in clear (loaded at the start of the page, or read by dolibarr_get_const()).
			return [
				'token' => dolDecrypt($token),
				'refresh_token' => dolDecrypt($refresh),
				'token_expires_at' => $expire
			];
		}

		$db = $this->getTokenStorageDb();

		// Prepare SQL
		$sql = "SELECT tokenstring, tokenstring_refresh, expire_at
				FROM ".MAIN_DB_PREFIX."oauth_token
				WHERE service = '".$db->escape($serviceName)."'
				AND entity = ".((int) ($forceentity ? $forceentity : $conf->entity))." LIMIT 1";

		$resql = $db->query($sql);
		if (!$resql) {
			$this->errors[] = __METHOD__." SQL error: ".$db->lasterror();
			return false;
		}

		if ($db->num_rows($resql) === 0) {
			return false; // No token found
		}

		$obj = $db->fetch_object($resql);

		// dolDecrypt() returns unchanged what has no 'dolcrypt:' prefix: a row written in clear by an
		// earlier version is read as before.
		return [
			'token' => (string) dolDecrypt((string) $obj->tokenstring),
			'refresh_token' => (string) dolDecrypt((string) $obj->tokenstring_refresh),
			'token_expires_at' => (string) $db->jdate($obj->expire_at, 'gmt')
		];
	}

	/**
	 * Connection the OAuth token is read and written on, apart from the caller's transaction (same as logCall()).
	 *
	 * A refresh rotates the refresh_token on the platform at once: saved in a transaction the caller then rolled
	 * back (a supplier invoice validation failing after BILL_SUPPLIER_VALIDATE, ...), the new token was lost and
	 * the old one, already rejected, came back. Read on the same connection, or the caller's snapshot hides it.
	 *
	 * @return	DoliDB		Independent connection, or the main one when it cannot be opened
	 */
	protected function getTokenStorageDb()
	{
		global $conf, $dolibarr_main_db_pass, $dbhistory;

		if (empty($dbhistory)) {
			$dbhistory = getDoliDBInstance($conf->db->type, $conf->db->host, (string) $conf->db->user, $dolibarr_main_db_pass, (string) $conf->db->name, (int) $conf->db->port);
		}

		return empty($dbhistory->connected) ? $this->db : $dbhistory;
	}


	/**
	 * Insert or update OAuth token for the given PDP.
	 * Called by the deleteAccessToken() only, itself called by the setup page only.
	 *
	 * @param	int		$forceentity		0=Use current entity, >0=Use specific entity
	 * @return bool                        True if success, false otherwise
	 */
	public function deleteOAuthTokenDB($forceentity = 0)
	{
		global $conf, $db;

		// Build service name depending on environment
		$serviceName = $this->config['dol_prefix'] . '_' . ($this->config['live'] ? 'PROD' : 'TEST');
		// For backward compatibility with Dolibarr versions < 23.0.0

		if (version_compare(DOL_VERSION, '23.0.0-alpha', '<')) {
			require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";

			dolibarr_del_const($this->db, $serviceName.'_TOKEN', (int) ($forceentity ? $forceentity : $conf->entity));
			dolibarr_del_const($this->db, $serviceName.'_REFRESH', (int) ($forceentity ? $forceentity : $conf->entity));
			dolibarr_del_const($this->db, $serviceName.'_EXPIRE', (int) ($forceentity ? $forceentity : $conf->entity));
			return true;
		}

		// Check if a token already exists for this service
		$sql_check = "DELETE FROM ".MAIN_DB_PREFIX."oauth_token
						WHERE service = '".$db->escape($serviceName)."'
						AND entity = ".((int) ($forceentity ? $forceentity : $conf->entity));

		$resql = $db->query($sql_check);
		if (!$resql) {
			$this->errors[] = __METHOD__." SQL error (check): ".$db->lasterror();
			return false;
		}

		return true;
	}


	/**
	 * Delete the access token of this provider.
	 * Called by the setup page only.
	 *
	 * @param	int		$forceentity		0=Use current entity, >0=Use specific entity
	 * @return	bool						True if success, false otherwise
	 */
	public function deleteAccessToken($forceentity = 0)
	{
		return $this->deleteOAuthTokenDB($forceentity);
	}


	/**
	 * Get the last synchronization date with the PDP provider.
	 * Retrieves the timestamp of the most recent successful flow synchronization
	 * for this provider. If no sync has occurred yet, returns 0.
	 * Optionally applies a margin in hours to the returned timestamp.
	 *
	 * @param 	int 		$marginHours 	Optional time margin in hours to go back from the current date of the last synchronization
	 * @return 	int			 				Timestamp of the last synchronization date
	 */
	public function getLastSyncDate($marginHours = 0)
	{
		global $conf, $db;

		$LastSyncDate = null;

		// Retrieve the last synchronization timestamp from the database.
		// The PDP API does not support per-document synchronization yet: we perform a global sync for all
		// flows and track the last modification timestamp (tms) of the einvoicing_document table to know
		// which flows need to be synchronized since the last successful sync.

		$provider = (string) $this->providerName;
		$providershort = '';
		if ($provider) {
			$providershort = preg_replace('/ViaPartner$/', '', $provider);
		}

		$LastSyncDateSql = "SELECT MAX(t.updatedat) as last_sync_date";
		$LastSyncDateSql .= " FROM ".MAIN_DB_PREFIX."einvoicing_document as t";
		$LastSyncDateSql .= " WHERE t.provider = '".$db->escape($providershort)."'";
		$LastSyncDateSql .= " AND entity = ".((int) $conf->entity);		// Do not use getentity here, must always be on 1 entity.

		$resql = $db->query($LastSyncDateSql);

		if ($resql) {
			$obj = $db->fetch_object($resql);
			$LastSyncDate = $obj->last_sync_date ? strtotime($obj->last_sync_date) : null;
		} else {
			dol_syslog(__METHOD__ . " SQL warning: Failed to get last sync date: we try to sync all flows from today", LOG_WARNING);
		}

		if ($LastSyncDate === null) {
			$LastSyncDate = 0;
		}

		// Apply margin in hours
		if ($marginHours !== 0) {
			$LastSyncDate -= ($marginHours * 3600);
		}

		return $LastSyncDate;
	}

	/**
	 * Keys whose value must never be persisted in clear in the API call log (llx_einvoicing_call),
	 * whatever request/response they appear in (OAuth token exchanges in particular).
	 *
	 * @var array<int,string>
	 */
	const LOGCALL_SENSITIVE_KEYS = array('client_secret', 'access_token', 'refresh_token', 'id_token', 'password');

	/**
	 * Maximum number of bytes of a payload stored in the debug columns of the trace. Beyond it the
	 * payload is stored truncated: an INSERT refused for one oversized column loses the whole trace
	 * of the call (issue #995), and 1 MiB is already far more than a diagnosis reads.
	 */
	const LOGCALL_MAX_PAYLOAD_SIZE = 1048576;

	/**
	 * Bytes kept free inside LOGCALL_MAX_PAYLOAD_SIZE for the marker appended to a truncated payload.
	 */
	const LOGCALL_TRUNCATION_MARKER_SIZE = 64;

	/**
	 * Describe why a call to the access point failed, from what callApi() returned: the HTTP code, then the error
	 * the access point sent, then the curl error.
	 *
	 * The curl error is the only cause when the request never left the instance: getURLContent() answers an HTTP
	 * 400 with an empty body when the host name of the access point cannot be resolved, for example. Without it,
	 * such a failure reads as a request the access point refused.
	 *
	 * @param	array<string,mixed>	$response	Array returned by callApi()
	 * @return	string							For example 'HTTP 400 - Curl error 1 - Failed to resolve the host name api.example.com'
	 */
	public static function describeFailedCall($response)
	{
		$description = 'HTTP ' . ($response['status_code'] ?? 0);
		if (!empty($response['errorCode'])) {
			$description .= ' - ' . $response['errorCode'];
		}
		if (!empty($response['errorMessage'])) {
			$description .= ' - ' . $response['errorMessage'];
		}
		if (!empty($response['curl_error_no'])) {
			$description .= ' - ' . self::describeCurlError($response);
		}

		return $description;
	}

	/**
	 * The curl error of a call, as the call log and describeFailedCall() show it.
	 *
	 * @param	array<string,mixed>	$response	Array returned by getURLContent() or by callApi()
	 * @return	string							For example 'Curl error 1 - Failed to resolve the host name api.example.com', '' without curl error
	 */
	public static function describeCurlError($response)
	{
		if (empty($response['curl_error_no'])) {
			return '';
		}

		return 'Curl error ' . $response['curl_error_no'] . (empty($response['curl_error_msg']) ? '' : ' - ' . $response['curl_error_msg']);
	}

	/**
	 * Redact known sensitive fields (@see LOGCALL_SENSITIVE_KEYS) from a value before it is
	 * persisted in the API call log, whatever its shape: PHP array, application/x-www-form-urlencoded
	 * string (OAuth token requests), JSON string, or plain text (left untouched in that last case).
	 *
	 * Public because the redaction has a second caller outside the write path: SupportExport
	 * replays it on everything it puts in a support archive, so that rows written before this
	 * method existed do not carry their tokens out of the instance.
	 *
	 * @param  array<mixed>|string|null $value Value to redact
	 * @return array<mixed>|string|null Redacted value, same shape as the input
	 */
	public static function redactSensitiveData($value)
	{
		if (is_array($value)) {
			$redacted = array();
			foreach ($value as $key => $item) {
				if (is_string($key) && in_array(strtolower($key), self::LOGCALL_SENSITIVE_KEYS, true)) {
					$redacted[$key] = '[REDACTED]';
				} else {
					$redacted[$key] = is_array($item) ? self::redactSensitiveData($item) : $item;
				}
			}
			return $redacted;
		}

		if (is_string($value)) {
			// application/x-www-form-urlencoded body, e.g. "grant_type=...&client_secret=..."
			if (preg_match('/^[a-zA-Z0-9_.\[\]]+=/', $value)) {
				parse_str($value, $parsed);
				if (is_array($parsed) && !empty($parsed)) {
					$changed = false;
					foreach (self::LOGCALL_SENSITIVE_KEYS as $sensitiveKey) {
						if (isset($parsed[$sensitiveKey])) {
							$parsed[$sensitiveKey] = '[REDACTED]';
							$changed = true;
						}
					}
					if ($changed) {
						return http_build_query($parsed);
					}
				}
			}

			// JSON body
			$decoded = json_decode($value, true);
			if (is_array($decoded)) {
				$redacted = self::redactSensitiveData($decoded);
				if ($redacted !== $decoded) {
					return json_encode($redacted);
				}
			}
		}

		return $value;
	}

	/**
	 * Make an API payload safe to store in the utf8mb4 TEXT debug columns
	 * (llx_einvoicing_call.response, llx_einvoicing_document.response_for_debug).
	 *
	 * Some PDP responses carry non-UTF-8 bytes (signed or compressed payloads): stored as-is they raise a
	 * SQL error 1366 (Incorrect string value) and abort the flow. Valid UTF-8 is kept as is, anything else
	 * is base64-encoded behind a marker, and what exceeds LOGCALL_MAX_PAYLOAD_SIZE is truncated (issue #995).
	 *
	 * @param   string|null $payload    Raw payload, possibly binary
	 * @return  string                  UTF-8-safe representation
	 */
	protected function makeStorableDebugPayload($payload)
	{
		if (!is_string($payload) || $payload === '') {
			return (string) $payload;
		}
		if (preg_match('//u', $payload)) {	// already valid UTF-8
			return self::truncateDebugPayload($payload);
		}
		// Encode only what fits: base64 grows by a third, and cutting the result afterwards would
		// leave an undecodable tail (4 characters carry 3 bytes).
		$room = self::LOGCALL_MAX_PAYLOAD_SIZE - self::LOGCALL_TRUNCATION_MARKER_SIZE - strlen('[base64] ');
		$fits = intdiv($room, 4) * 3;
		if (strlen($payload) <= $fits) {
			return '[base64] ' . base64_encode($payload);
		}
		return '[base64] ' . base64_encode(substr($payload, 0, $fits)) . self::debugPayloadTruncationMarker(strlen($payload) - $fits);
	}

	/**
	 * Keep a UTF-8 payload within LOGCALL_MAX_PAYLOAD_SIZE bytes, cutting on a character boundary:
	 * a multi-byte character left in half makes the whole column invalid UTF-8 (SQL error 1366).
	 *
	 * @param   string  $payload    Valid UTF-8 payload
	 * @return  string              Payload, truncated and marked as such when it was too long
	 */
	protected static function truncateDebugPayload($payload)
	{
		if (strlen($payload) <= self::LOGCALL_MAX_PAYLOAD_SIZE) {
			return $payload;
		}
		$kept = substr($payload, 0, self::LOGCALL_MAX_PAYLOAD_SIZE - self::LOGCALL_TRUNCATION_MARKER_SIZE);
		while ($kept !== '' && !preg_match('//u', $kept)) {	// step back over a character cut in half
			$kept = substr($kept, 0, -1);
		}
		return $kept . self::debugPayloadTruncationMarker(strlen($payload) - strlen($kept));
	}

	/**
	 * Marker appended to a payload stored truncated, so the trace says what it does not hold.
	 *
	 * @param   int     $dropped    Number of bytes left out
	 * @return  string              Marker, shorter than LOGCALL_TRUNCATION_MARKER_SIZE
	 */
	protected static function debugPayloadTruncationMarker($dropped)
	{
		return "\n[truncated: " . ((int) $dropped) . " more bytes]";
	}

	/**
	 * Log an API call into llx_einvoicing_call using a SEPARATE database connection.
	 *
	 * The trace must survive a rollback of the caller's transaction (issue #291), so it is written on
	 * an independent connection ($dbhistory) and committed whether the action succeeds or fails.
	 *
	 * Request/response payloads are redacted (@see redactSensitiveData()) before being
	 * persisted: this log is readable by any user with the 'einvoicing' read right, so
	 * OAuth secrets and tokens must never end up in llx_einvoicing_call in clear.
	 *
	 * @param   ?string                     $callType   Functional type of the call (empty/null = do not log)
	 * @param   string                      $resource   API resource/endpoint (without leading slash)
	 * @param   string                      $method     HTTP method (POSTALREADYFORMATED is normalized to POST)
	 * @param   string|array<mixed>         $params     Request body
	 * @param   string|array<mixed>         $response   Response payload
	 * @param   int                         $statusCode HTTP status code of the response
	 * @param   string                      $requestId  Request-Id header sent with the call, kept to correlate our log with the one of the Access Point
	 * @return  ?array{id:int,call_id:?string}           Created log identifiers, or null if not logged
	 */
	protected function logCall($callType, $resource, $method, $params, $response, $statusCode, string $requestId = '')
	{
		global $conf, $user, $dolibarr_main_db_pass, $dbhistory;

		if (empty($callType)) { // TODO : Add a parameter in module configuration to enable/disable logging
			return null;
		}

		// Reuse a process-wide independent connection so the trace is not bound to the
		// caller's transaction and persists even if that transaction is rolled back.
		if (empty($dbhistory)) {
			$dbhistory = getDoliDBInstance($conf->db->type, $conf->db->host, (string) $conf->db->user, $dolibarr_main_db_pass, (string) $conf->db->name, (int) $conf->db->port);
		}

		// The number and the row it belongs to are taken on the same connection, inside the same
		// transaction: getNextCallId() locks the range it reads (FOR UPDATE) until this commit, so no
		// other request can take the number in between and lose the trace on uk_einvoicing_call_callid.
		$dbhistory->begin();

		$params = self::redactSensitiveData($params);
		$response = self::redactSensitiveData($response);

		$call = new Call($dbhistory);
		$call->call_id = $call->getNextCallId();
		$call->call_type = $callType;
		$call->method = ($method == 'POSTALREADYFORMATED' ? 'POST' : $method);
		$call->endpoint = '/' . $resource;
		$call->request_id = $requestId;
		$call->request_body = $this->makeStorableDebugPayload(is_array($params) ? json_encode($params) : $params);
		$call->response = $this->makeStorableDebugPayload(is_array($response) ? json_encode($response) : $response);
		$call->provider = $this->name;
		$call->entity = $conf->entity;
		$call->status = ($statusCode == 200 || $statusCode == 202) ? 1 : 0;

		$call->context['statusCode'] = $statusCode;

		if ($call->create($user) > 0) {
			$dbhistory->commit();
			return array('id' => $call->id, 'call_id' => $call->call_id);
		}

		$dbhistory->rollback();
		dol_syslog(__METHOD__ . " Failed to log API call to PDP provider: " . $call->error . " - " . implode(',', $call->errors), LOG_ERR);
		return null;
	}

	/**
	 * Object a status sent is recorded on: the invoice itself, or for a received invoice refused before it
	 * was imported, the row of the reception journal it waits in.
	 *
	 * @param	object	$object		Invoice the status is about
	 * @return	array{0:int,1:string}	Id and element type, as storeStatusMessage() takes them
	 */
	protected function statusMessageElement($object)
	{
		if ($object instanceof ReceivedFlowInvoice) {
			return array((int) $object->journalRowid, Document::JOURNAL_ELEMENT_TYPE);
		}

		return array((int) $object->id, (string) $object->element);
	}

	/**
	 * Add an event/action record to track changes or activities related to an object
	 *
	 * @param   string      $eventType 	The type of event
	 * @param   string      $eventLabel The label of event
	 * @param   string      $eventMesg 	The message/label describing the event
	 * @param   object      $object 	The object (Invoice / Supplier invoice) that the event is associated with.
	 *
	 * @return  int         Id of created event, < 0 if KO
	 */
	public function addEvent($eventType, $eventLabel, $eventMesg, $object)
	{
		global $db, $user;
		require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';

		$actioncomm = new ActionComm($db);

		$actioncomm->type_code = 'AC_OTH_AUTO';
		$actioncomm->code = 'AC_EINVOICING_'.$eventType;

		if (!isset($object->thirdparty->id)) {
			$object->fetch_thirdparty();
		}
		// $object->thirdparty may still be null (e.g. document/flow with no resolvable socid)
		$actioncomm->socid = is_object($object->thirdparty ?? null) ? $object->thirdparty->id : 0;
		$actioncomm->label = $eventLabel;
		$actioncomm->note_private = $eventMesg;
		$actioncomm->fk_project = $object->fk_project;
		$actioncomm->datep = dol_now();
		$actioncomm->datef = dol_now();
		$actioncomm->percentage = -1;
		$actioncomm->authorid = $user->id;
		$actioncomm->userownerid = $user->id;
		// Dolibarr 18 writes fk_element only, 22 and later read elementid: both, or the event is not linked.
		// A received invoice that is not in Dolibarr has nothing to be linked to: the event stays on its vendor.
		if (!($object instanceof ReceivedFlowInvoice)) {
			$actioncomm->fk_element = $object->id;	// @phan-suppress-current-line PhanDeprecatedProperty
			$actioncomm->elementid = $object->id;
			$actioncomm->elementtype = $object->element;
		}

		$res = $actioncomm->create($user);

		if ($res < 0) {
			dol_syslog(__METHOD__ . " Error adding event: " . $actioncomm->error, LOG_ERR);
			return -1;
		}

		return $res;
	}

	/**
	 * Write on the timeline of an imported supplier invoice where it comes from (issue #1022): the flow,
	 * the access point and the build of the module that read it. Same untranslated "EINVOICING - " prefix
	 * as the status events, so one search on the label finds them all.
	 *
	 * @param   FactureFournisseur  $supplierInvoice    The supplier invoice the import created or rebuilt
	 * @param   Document            $document           The flow record the invoice was imported from
	 * @return  int                                     Id of the created event, < 0 if KO
	 */
	protected function addSupplierInvoiceImportEvent($supplierInvoice, $document)
	{
		global $langs;

		$langs->load('einvoicing@einvoicing');
		// A re-import rebuilds the draft Document::reimport() names for the run. transnoentitiesnoconv():
		// an event label is stored raw and escaped where it is printed.
		$prefix = AbstractProtocol::$rebuildSupplierInvoiceId > 0 ? 'EInvoicingEventReimport' : 'EInvoicingEventImport';
		$label = "EINVOICING - " . $langs->transnoentitiesnoconv($prefix . 'Label', (string) ($supplierInvoice->ref_supplier ?: $supplierInvoice->ref));
		$message = $langs->transnoentitiesnoconv($prefix . 'Note', (string) $document->flow_id, $this->name, einvoicingModuleStamp());

		$res = $this->addEvent('IMPORT', $label, $message, $supplierInvoice);
		if ($res < 0) {
			dol_syslog(__METHOD__ . " Failed to log the import event of supplier invoice " . $supplierInvoice->id, LOG_WARNING);
		}

		return $res;
	}

	/**
	 * Build the return of processIncomingSupplierInvoiceStatus() for a reason this run could not read
	 * the incoming status that may not be there anymore on the next one (a platform GET failure, an
	 * empty response body). Nothing is stored, and 'postponeflow' tells syncFlows() to carry on with
	 * the flows behind it instead of aborting the whole batch.
	 *
	 * @param	string	$flowId		Flow identifier of the lifecycle message
	 * @param	string	$message	Technical detail for the synchronization log
	 * @return	array{res:int, postponeflow:int, message:string, actioncode:string, actionurl:string, action:string, businessmessage:string}
	 */
	protected function postponeIncomingSupplierInvoiceStatus($flowId, $message)
	{
		global $langs;

		$langs->load('einvoicing@einvoicing');

		return array(
			'res' => -1,
			'postponeflow' => 1,
			'message' => $message,
			'actioncode' => 'CANT_READ_INCOMING_LIFECYCLE_STATUS',
			'actionurl' => '',
			'action' => $langs->trans('CheckAccessPointCantReadIncomingStatus'),
			'businessmessage' => $langs->trans('CantReadTheStatusSentByTheVendor', $flowId)
		);
	}

	/**
	 * Record a lifecycle status the vendor issued about one of its invoices, onto the supplier
	 * invoice it refers to.
	 *
	 * A status this Dolibarr instance cannot attach to an invoice (refused, an unparsable CDAR, or an
	 * access point account shared with another system) is not worth retrying: the flow is stored with
	 * res=0 so the synchronization does not stall on it run after run. A negative result is reserved for
	 * a transient failure of the platform call itself - the caller must NOT store the flow in that case
	 * (return instead of break) so this flowId is retried on the next run instead of being lost for good;
	 * it carries 'postponeflow' so syncFlows() carries on with the flows behind it instead of aborting.
	 *
	 * Shared by every provider (moved out of SuperPDPProvider, issue: EsalinkPDPProvider's
	 * "SupplierInvoiceLC" case had no equivalent guard and always fell through to the
	 * fetchStatusMessages() path built for the flows WE send, which an incoming status is not).
	 *
	 * @param	string		$flowId			Flow identifier of the lifecycle message
	 * @param	Document	$document		Flow document being built, completed here with the CDAR data
	 * @param	EInvoicing	$einvoicing		E-invoicing helper of the running synchronization
	 * @return	array{res:int, message:string, postponeflow?:int, actioncode?:string, actionurl?:string, action?:string, businessmessage?:string}	1 attached, 0 resolved but stored without attaching, negative (with postponeflow) on a transient platform failure that must not be stored
	 */
	protected function processIncomingSupplierInvoiceStatus($flowId, $document, $einvoicing)
	{
		global $db, $langs;

		require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
		dol_include_once('einvoicing/class/utils/CdarHandler.class.php');

		$langs->load('einvoicing@einvoicing');

		// On some platforms (verified on Hubtimize) an incoming flow's own trackingId is the flowId of
		// the flow of the invoice the status comments on - the received supplier invoice itself, already
		// booked in llx_einvoicing_document with fk_element_type = 'invoice_supplier'. Not an outgoing
		// SupplierInvoiceLC we sent: an incoming status never has one, that is the whole point of #857.
		// An exact link to try below, before it is overwritten with the CDAR's IssuerAssignedID.
		$flowTrackingId = (string) $document->tracking_idref;

		$flowResponse = $this->fetchFlowData($flowId, 'Original', 'get_flow_for_lifecycle_status');
		if ($flowResponse['status_code'] != 200) {
			// Some flows have no 'Original' on the access point, only the converted copy. Both carry
			// the same CDAR, so fall back rather than fail the flow (and every flow behind it).
			$flowResponse = $this->fetchFlowData($flowId, 'Converted', 'get_flow_for_lifecycle_status');
		}
		if ($flowResponse['status_code'] != 200) {
			return $this->postponeIncomingSupplierInvoiceStatus($flowId, "Failed to retrieve flow details for flowId: " . $flowId);
		}
		if ($flowResponse['response'] === '') {
			// A 200 with nothing to serve: the document is not materialized on the access point yet.
			// Unlike a malformed body below, this can resolve on its own on a later run.
			return $this->postponeIncomingSupplierInvoiceStatus($flowId, "FlowId " . $flowId . " - Empty flow document body");
		}

		$cdarHandler = new CdarHandler($db);
		try {
			$cdarDocument = $cdarHandler->readFromString($flowResponse['response']);
		} catch (Exception $e) {
			// Malformed XML this run received (a JSON error body, an HTML page): unlike the empty body
			// above, this will not parse any better on retry.
			dol_syslog(__METHOD__ . " FlowId " . $flowId . " - " . $e->getMessage(), LOG_WARNING);
			$cdarDocument = array();
		}
		// Every value of a parsed CDAR may be empty, but the array itself never is (parseReferencedDocument()
		// always returns its seven keys): test the code this function is here to record, not the array.
		if (empty($cdarDocument['AcknowledgementDocument']['ReferenceReferencedDocument']['ProcessConditionCode'])) {
			// Not transient, unlike the empty body above: a CDAR that does not parse, or that parses but
			// carries no lifecycle code, never will. Stored so the synchronization does not read it again.
			dol_syslog(__METHOD__ . " FlowId " . $flowId . " carries no readable CDAR", LOG_WARNING);
			return array('res' => 0, 'message' => "FlowId: " . $flowId . " - Failed to parse CDAR document");
		}

		$refDoc = $cdarDocument['AcknowledgementDocument']['ReferenceReferencedDocument'];

		$document->cdar_lifecycle_code = $refDoc['ProcessConditionCode'];
		$document->cdar_lifecycle_label = isset($refDoc['ProcessCondition']) ? $refDoc['ProcessCondition'] : '';
		$document->cdar_reason_code = isset($refDoc['StatusReasonCode']) ? $refDoc['StatusReasonCode'] : '';
		$document->cdar_reason_desc = isset($refDoc['StatusReason']) ? $refDoc['StatusReason'] : '';
		$document->cdar_reason_detail = isset($refDoc['StatusIncludedNoteContent']) ? $refDoc['StatusIncludedNoteContent'] : '';
		$recipientRoles = CdarHandler::recipientRoles($cdarDocument);

		// The referenced document is the vendor invoice, identified the way its issuer numbered it:
		// that is our ref_supplier, and the issuing party is the vendor it belongs to.
		$vendorReference = isset($refDoc['IssuerAssignedID']) ? (string) $refDoc['IssuerAssignedID'] : '';
		$vendorLegalId = isset($refDoc['IssuerTradeParty']['GlobalID']) ? (string) $refDoc['IssuerTradeParty']['GlobalID'] : '';

		$document->tracking_idref = $vendorReference;

		// Exact match first: no reference matching involved once the flow is found. Not guaranteed on
		// every platform (on SuperPDP trackingId may hold an invoice reference instead), so a miss here
		// falls back to the vendor reference below rather than failing the flow.
		$flowMatchedSupplierInvoiceId = $this->findSupplierInvoiceByFlowId($flowTrackingId);
		$supplierInvoiceId = $flowMatchedSupplierInvoiceId;

		if ($supplierInvoiceId <= 0 && $vendorReference === '') {
			dol_syslog(__METHOD__ . " FlowId " . $flowId . " carries no IssuerAssignedID, nothing to attach the status to", LOG_WARNING);
			return array('res' => 0, 'message' => "FlowId " . $flowId . " - Vendor lifecycle status with no invoice reference");
		}

		if ($supplierInvoiceId <= 0 && $vendorReference !== '') {
			$supplierInvoiceId = $this->findSupplierInvoiceByVendorReference($vendorReference, $vendorLegalId);
		}
		if ($supplierInvoiceId <= 0) {
			dol_syslog(__METHOD__ . " No supplier invoice found for vendor reference " . $vendorReference . " (vendor " . $vendorLegalId . "), flowId " . $flowId, LOG_WARNING);
			return array('res' => 0, 'message' => "FlowId " . $flowId . " - No supplier invoice matching the vendor reference " . $vendorReference);
		}

		$supplierInvoice = new FactureFournisseur($this->db);
		if ($supplierInvoice->fetch($supplierInvoiceId) <= 0) {
			// Only worth retrying when this id came from the exact flow match above: when it came from
			// findSupplierInvoiceByVendorReference() instead, calling it again with the same two arguments
			// can only return the same id whose fetch() just failed. fetch() only scopes by entity when it
			// searches by ref, not by rowid (core: "Don't use entity if you use rowid"), so an invoice moved
			// to another entity is fetched fine - this only covers a row deleted without going through the
			// trigger that clears fk_element_id (isEInvoice() false, a hand-made delete).
			$retryId = ($flowMatchedSupplierInvoiceId > 0 && $vendorReference !== '')
				? $this->findSupplierInvoiceByVendorReference($vendorReference, $vendorLegalId)
				: 0;
			if ($retryId <= 0 || $supplierInvoice->fetch($retryId) <= 0) {
				return array('res' => 0, 'message' => "FlowId " . $flowId . " - Failed to load supplier invoice id " . $supplierInvoiceId);
			}
		}

		$document->fk_element_id = $supplierInvoice->id;
		$document->tracking_idref = $supplierInvoice->ref;

		$statusComment = $document->cdar_reason_detail ? $document->cdar_reason_detail : $document->cdar_reason_desc;

		// What the vendor reports in figures (MDG-43): the amount cashed in of a 212 above all, which is
		// the only thing telling a cash-in from the refund of a credit note (both are a 212).
		$amountsReported = empty($refDoc['StatusCharacteristics'])
			? ''
			: CdarHandler::describeStatusCharacteristics($refDoc['StatusCharacteristics'], $langs);
		if ($amountsReported !== '') {
			$statusComment = $statusComment ? $amountsReported . ' - ' . $statusComment : $amountsReported;
		}

		$db->begin();

		// Neither write throws: a SQL failure comes back as -1, so the rollback below is only reachable
		// if the two results are read.
		// The flow_id of the link is left alone on purpose: on a supplier invoice it points at the
		// received invoice document, which stays the source of its XML. Only the status moves.
		// 0 leaves the status the invoice already carries untouched: a duplicate rejection refuses the
		// new delivery, not the invoice the platform already holds and this status quotes (issue #985).
		$statusToRecord = $einvoicing->isTransmissionOnlyRejection($supplierInvoice->id, $supplierInvoice->element, $document->cdar_lifecycle_code, $document->cdar_reason_code)
			? 0 : $document->cdar_lifecycle_code;
		// Same for a status older than one the invoice already holds (a flow imported again): it only goes
		// into the history, the current status and its comment stay the newer ones.
		$isOlderStatus = (!empty($document->submittedat) && $einvoicing->hasNewerStatusMessage($supplierInvoice->id, $supplierInvoice->element, $document->submittedat) > 0);
		if ($isOlderStatus) {
			dol_syslog(__METHOD__ . " FlowId " . $flowId . " - status " . $document->cdar_lifecycle_code . " is older than the current status of supplier invoice " . $supplierInvoice->ref . ", only added to its history", LOG_INFO);
			$statusToRecord = 0;
		}

		$resExtLink = $einvoicing->insertOrUpdateExtLink($supplierInvoice->id, $supplierInvoice->element, '', $statusToRecord, '', ($isOlderStatus ? '' : $statusComment));

		$resStatusMessage = ($resExtLink > 0 ? $einvoicing->storeStatusMessage(
			$supplierInvoice->id,
			$supplierInvoice->element,
			$document->cdar_lifecycle_code,
			$statusComment,
			$document->flow_direction,
			$flowId,
			$document->ack_status,
			$document->ack_info,
			$document->submittedat,
			$document->cdar_reason_code,
			$recipientRoles
		) : -1);

		if ($resExtLink <= 0 || $resStatusMessage <= 0) {
			$db->rollback();
			dol_syslog(__METHOD__ . " FlowId " . $flowId . " - failed to record the vendor status: " . $db->lasterror(), LOG_ERR);
			return array('res' => 0, 'message' => "FlowId " . $flowId . " - Failed to record the vendor status on supplier invoice " . $supplierInvoice->ref);
		}

		$db->commit();

		$statusLabel = $document->cdar_lifecycle_label ? $document->cdar_lifecycle_label : $document->cdar_lifecycle_code;
		$reasonDetail = $statusComment ? " - " . $statusComment : '';
		$this->addEvent('STATUS', "EINVOICING - Status: " . $statusLabel, "EINVOICING - Status: " . $statusLabel . $reasonDetail, $supplierInvoice);

		return array('res' => 1, 'message' => "FlowId " . $flowId . " - Vendor status " . $document->cdar_lifecycle_code . ($amountsReported !== '' ? " (" . $amountsReported . ")" : '') . " recorded on supplier invoice " . $supplierInvoice->ref . ($isOlderStatus ? " (older than its current status, history only)" : ''));
	}

	/**
	 * Minutes after which a flow left in 'processing' is taken again: the run that took it has stopped
	 * (time limit, memory) without saying how it ended.
	 */
	const PROCESSING_STALE_MINUTES = 30;

	/**
	 * Whether the synchronization of this access point collects the received flows into the reception
	 * journal before processing them. The reception modes and the screen of a received flow need it.
	 *
	 * @return	bool
	 */
	public function supportsReceptionJournal()
	{
		return false;
	}

	/**
	 * Whether the received supplier invoices wait for a user to import them (reception mode 'validate')
	 * instead of being imported by the synchronization.
	 *
	 * @return	bool
	 */
	public function receptionWaitsForValidation()
	{
		return $this->supportsReceptionJournal() && getDolGlobalString('EINVOICING_RECEPTION_MODE') === 'validate';
	}

	/**
	 * Name of the access point as the provider column of the reception journal stores it.
	 *
	 * @return	string
	 */
	protected function journalProviderName()
	{
		$provider = (string) $this->providerName;
		if ($provider === '') {
			$provider = getDolGlobalString('EINVOICING_PDP');
		}

		return (string) preg_replace('/ViaPartner$/', '', $provider);
	}

	/**
	 * Read what was stored for a document of a collected flow.
	 *
	 * @param	string	$flowId		Flow identifier
	 * @param	string	$docType	'Metadata', 'Original', 'Converted' or 'ReadableView'
	 * @return	?array{status_code:int,response:?string,errorCode?:string,errorMessage?:string,stored:int}	Null when nothing is stored for that document
	 */
	public function readStoredFlowDocument($flowId, $docType)
	{
		$manifest = $this->readFlowManifest($flowId);
		if (!isset($manifest[$docType]) || !is_array($manifest[$docType])) {
			return null;
		}
		$entry = $manifest[$docType];
		$result = array('status_code' => (int) ($entry['status_code'] ?? 0), 'response' => null, 'stored' => 1);
		if (!empty($entry['errorCode'])) {
			$result['errorCode'] = (string) $entry['errorCode'];
		}
		if (!empty($entry['errorMessage'])) {
			$result['errorMessage'] = (string) $entry['errorMessage'];
		}
		if (!empty($entry['file'])) {
			$path = Document::flowStorageDir($this->journalProviderName(), $flowId).'/'.basename((string) $entry['file']);
			$content = is_readable($path) ? file_get_contents($path) : false;
			if ($content === false) {
				// The manifest outlived its file: the access point is asked again.
				return null;
			}
			$result['response'] = $content;
		}

		return $result;
	}

	/**
	 * Store the answer of the access point for a document of a flow.
	 *
	 * A document is stored with its content. A definitive refusal (a 4xx other than an authentication,
	 * timeout or rate limit) is stored too, so the processing does not ask again. Anything else, an
	 * empty body included, is not stored: the access point is asked again later.
	 *
	 * @param	string	$flowId		Flow identifier
	 * @param	string	$docType	'Metadata', 'Original', 'Converted' or 'ReadableView'
	 * @param	array{status_code:int,response:null|string|array<string,mixed>,errorCode?:string,errorMessage?:string}	$answer	What fetchFlowDataFromApi() returned
	 * @return	bool				True when the document itself is stored
	 */
	protected function storeFlowDocument($flowId, $docType, $answer)
	{
		$status = (int) ($answer['status_code'] ?? 0);
		$content = $answer['response'] ?? null;
		if (is_array($content)) {
			$content = json_encode($content);
		}
		$content = (string) $content;

		$entry = null;
		if ($status == 200 && $content !== '') {
			$entry = array('status_code' => 200, 'file' => $docType.'.'.self::flowDocumentExtension($content));
		} elseif ($status >= 400 && $status < 500 && !in_array($status, array(401, 403, 408, 429))) {
			$entry = array('status_code' => $status, 'errorCode' => (string) ($answer['errorCode'] ?? ''), 'errorMessage' => (string) ($answer['errorMessage'] ?? ''));
		}
		if ($entry === null) {
			return false;
		}

		$dir = Document::flowStorageDir($this->journalProviderName(), $flowId);
		if ($dir === '' || dol_mkdir($dir) < 0) {
			dol_syslog(__METHOD__.' Cannot create the directory '.$dir.' of flow '.$flowId, LOG_ERR, 0, '_einvoicing');
			return false;
		}
		if (!empty($entry['file'])) {
			if (file_put_contents($dir.'/'.$entry['file'], $content) === false) {
				dol_syslog(__METHOD__.' Cannot write the '.$docType.' document of flow '.$flowId, LOG_ERR, 0, '_einvoicing');
				return false;
			}
			dolChmod($dir.'/'.$entry['file']);
		}

		$manifest = $this->readFlowManifest($flowId);
		$manifest[$docType] = $entry;
		file_put_contents($dir.'/manifest.json', json_encode($manifest));
		dolChmod($dir.'/manifest.json');

		return !empty($entry['file']);
	}

	/**
	 * What is stored for each document of a collected flow.
	 *
	 * @param	string	$flowId		Flow identifier
	 * @return	array<string,array<string,mixed>>	By docType
	 */
	protected function readFlowManifest($flowId)
	{
		$path = Document::flowStorageDir($this->journalProviderName(), $flowId).'/manifest.json';
		if (!is_readable($path)) {
			return array();
		}
		$manifest = json_decode((string) file_get_contents($path), true);

		return is_array($manifest) ? $manifest : array();
	}

	/**
	 * File extension of a document, read from its first bytes.
	 *
	 * @param	string	$content	Document
	 * @return	string				'pdf', 'xml', 'json' or 'bin'
	 */
	protected static function flowDocumentExtension($content)
	{
		$start = ltrim(substr($content, 0, 64), "\xEF\xBB\xBF \t\r\n");
		if (strpos($start, '%PDF-') === 0) {
			return 'pdf';
		}
		if (strpos($start, '<') === 0) {
			return 'xml';
		}
		if (strpos($start, '{') === 0 || strpos($start, '[') === 0) {
			return 'json';
		}

		return 'bin';
	}

	/**
	 * Documents to collect for a flow, by what the flow is.
	 *
	 * @param	string	$flowType		Flow type
	 * @param	string	$flowDirection	'In' or 'Out'
	 * @return	array{all:string[],required:string[]}	Every document to ask for, and the ones of which one at least is needed to process the flow
	 */
	protected function flowDocumentsToCollect($flowType, $flowDirection)
	{
		if ($flowType === 'SupplierInvoice' && $flowDirection === 'In' && !einvoicingReceptionDisabled()) {
			return array('all' => array('Metadata', 'Converted', 'Original', 'ReadableView'), 'required' => array('Converted', 'Original', 'ReadableView'));
		}
		if (in_array($flowType, array('CustomerInvoiceLC', 'SupplierInvoiceLC'), true)) {
			return array('all' => array('Metadata', 'Original', 'Converted'), 'required' => array('Original', 'Converted'));
		}

		return array('all' => array('Metadata'), 'required' => array());
	}

	/**
	 * Ask the access point for the documents of a flow and store them.
	 *
	 * @param	string	$flowId			Flow identifier
	 * @param	string	$flowType		Flow type
	 * @param	string	$flowDirection	'In' or 'Out'
	 * @return	bool					True when the flow can be processed from what is stored
	 */
	protected function collectFlowDocuments($flowId, $flowType, $flowDirection)
	{
		$toCollect = $this->flowDocumentsToCollect($flowType, $flowDirection);
		$manifest = $this->readFlowManifest($flowId);

		foreach ($toCollect['all'] as $docType) {
			if (isset($manifest[$docType])) {
				continue;	// Already answered, by a document or a definitive refusal
			}
			// Metadata is read on every flow and was never logged, the documents are logged as the import did
			$callType = ($docType == 'Metadata' ? '' : (strpos($flowType, 'LC') !== false ? 'get_flow_for_lifecycle_status' : 'get_flow_for_supplier_invoice'));
			$this->storeFlowDocument($flowId, $docType, $this->fetchFlowDataFromApi($flowId, $docType, $callType));
		}

		$manifest = $this->readFlowManifest($flowId);
		if (empty($manifest['Metadata']['file'])) {
			return false;
		}
		if (empty($toCollect['required'])) {
			return true;
		}
		foreach ($toCollect['required'] as $docType) {
			if (!empty($manifest[$docType]['file'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Record a flow listed by the access point in the reception journal, with its documents.
	 *
	 * Nothing here depends on the business data of the flow: it fails only on a technical problem, so
	 * every flow listed is kept, whatever its processing gives later.
	 *
	 * @param	array<string,mixed>	$flow		Flow as the search of the access point lists it
	 * @param	?string				$call_id	Call of the synchronization
	 * @return	array{res:int,message:string}	res 1 when collected now, 0 when already in the journal, -1 on error
	 */
	public function collectFlow(array $flow, $call_id = null)
	{
		global $conf, $user;

		$flowId = (string) ($flow['flowId'] ?? '');
		if ($flowId === '') {
			return array('res' => -1, 'message' => 'Flow listed without flowId');
		}
		// The identifier names the folder of the flow and is shown on every screen: an access point only
		// gives letters, digits and separators, anything else is refused rather than stored
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,254}$/', $flowId)) {
			return array('res' => -1, 'message' => 'Flow listed with an invalid flowId: '.dol_trunc($flowId, 80));
		}
		$provider = $this->journalProviderName();

		$existing = $this->fetchJournalRecord($flowId);
		if ($existing === false) {
			return array('res' => -1, 'message' => 'Failed to read the reception journal: '.$this->db->lasterror());
		}
		if ($existing !== null) {
			$this->refreshCollectedFlow($existing, $flow);
			return array('res' => 0, 'message' => 'Flow '.$flowId.' already collected');
		}

		// The metadata says what the flow is, and so which documents it needs.
		$metadataAnswer = $this->fetchFlowDataFromApi($flowId, 'Metadata', '');
		$metadata = array();
		if ((int) $metadataAnswer['status_code'] == 200) {
			$decoded = json_decode((string) (is_array($metadataAnswer['response']) ? json_encode($metadataAnswer['response']) : $metadataAnswer['response']), true);
			$metadata = is_array($decoded) ? $decoded : array();
		}

		$document = new Document($this->db);
		$document->date_creation = dol_now();
		$document->fk_user_creat = $user->id;
		$document->call_id = $call_id;
		$document->flow_id = $flowId;
		$document->tracking_idref = (string) ($metadata['trackingId'] ?? ($flow['trackingId'] ?? ''));
		$document->flow_type = $this->resolveFlowType($flowId, $metadata['flowType'] ?? ($flow['flowType'] ?? null));
		$document->flow_direction = $metadata['flowDirection'] ?? ($flow['flowDirection'] ?? null);
		$document->flow_syntax = $metadata['flowSyntax'] ?? ($flow['flowSyntax'] ?? null);
		$document->flow_profile = $metadata['flowProfile'] ?? ($flow['flowProfile'] ?? null);
		$updatedAt = self::flowTimestamp($metadata['updatedAt'] ?? ($flow['updatedAt'] ?? ''));
		$submittedAt = self::flowTimestamp($metadata['submittedAt'] ?? ($flow['submittedAt'] ?? ''));
		$document->updatedat = $updatedAt;
		$document->submittedat = ($submittedAt ?: ($updatedAt ?: dol_now()));
		$document->provider = $provider ?: null;
		$document->entity = $conf->entity;
		$document->flow_uiid = $metadata['uuid'] ?? null;
		$document->processing_status = Document::PROCESSING_DOCS_PENDING;
		$document->nb_attempts = 0;

		if ($document->create($user, 1) <= 0) {
			// Another synchronization recorded it in the meantime: the unique key refused the second record.
			if ($this->fetchJournalRecord($flowId)) {
				return array('res' => 0, 'message' => 'Flow '.$flowId.' collected by another synchronization');
			}
			return array('res' => -1, 'message' => 'Failed to record flow '.$flowId.' in the reception journal: '.implode(', ', $document->errors).' '.$document->error);
		}

		if (!empty($metadata)) {
			$this->storeFlowDocument($flowId, 'Metadata', $metadataAnswer);
		}
		$complete = $this->collectFlowDocuments($flowId, (string) $document->flow_type, (string) $document->flow_direction);
		if ($complete) {
			$this->setJournalStatus((int) $document->id, Document::PROCESSING_RECEIVED, null);
		}

		return array('res' => 1, 'message' => 'Flow '.$flowId.' collected'.($complete ? '' : ', its documents are not available yet'));
	}

	/**
	 * Take into account, for a flow already collected and not processed yet, what the access point says now.
	 *
	 * A flow whose documents were missing is asked for them again. A flow updated on the access point
	 * since it was collected gets its metadata again, so the processing reads the current one.
	 *
	 * @param	object				$record		Row of the reception journal
	 * @param	array<string,mixed>	$flow		Flow as listed now, empty when it is not listed
	 * @return	void
	 */
	protected function refreshCollectedFlow($record, array $flow)
	{
		$status = (string) $record->processing_status;
		if (!in_array($status, array(Document::PROCESSING_DOCS_PENDING, Document::PROCESSING_RECEIVED, Document::PROCESSING_ERROR), true)) {
			return;
		}
		$flowId = (string) $record->flow_id;

		$listedUpdatedAt = self::flowTimestamp($flow['updatedAt'] ?? '');
		if ($listedUpdatedAt && $listedUpdatedAt > (int) strtotime((string) $record->updatedat)) {
			if ($this->storeFlowDocument($flowId, 'Metadata', $this->fetchFlowDataFromApi($flowId, 'Metadata', ''))) {
				$sql = "UPDATE ".MAIN_DB_PREFIX."einvoicing_document SET updatedat = '".$this->db->idate($listedUpdatedAt)."'";	// Written as Document::create() writes it
				$sql .= " WHERE rowid = ".((int) $record->rowid);
				$this->db->query($sql);
			}
		}

		if ($status == Document::PROCESSING_DOCS_PENDING && $this->collectFlowDocuments($flowId, (string) $record->flow_type, (string) $record->flow_direction)) {
			$this->setJournalStatus((int) $record->rowid, Document::PROCESSING_RECEIVED, null);
		}
	}

	/**
	 * Ask again for the documents of the flows collected without them.
	 *
	 * @return	int		Number of flows now complete
	 */
	protected function collectPendingFlowDocuments()
	{
		global $conf;

		$this->removeOrphanStoredFlowFiles();

		$sql = "SELECT rowid, flow_id, flow_type, flow_direction, updatedat, processing_status FROM ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		$sql .= " AND provider = '".$this->db->escape($this->journalProviderName())."'";
		$sql .= " AND processing_status = '".$this->db->escape(Document::PROCESSING_DOCS_PENDING)."'";
		$sql .= " ORDER BY updatedat ASC, rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return 0;
		}
		$records = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$records[] = $obj;
		}
		$this->db->free($resql);

		$nb = 0;
		foreach ($records as $record) {
			$this->refreshCollectedFlow($record, array());
			$current = $this->fetchJournalRecord((string) $record->flow_id);
			if ($current && $current->processing_status == Document::PROCESSING_RECEIVED) {
				$nb++;
			}
		}

		return $nb;
	}

	/**
	 * Remove the documents stored for flows that are imported. A draft whose deletion failed after its
	 * documents were copied back to its flow leaves them there (see Document::returnImportedFlowsOfDeletedDraft()).
	 *
	 * @return	int		Number of flows cleaned
	 */
	protected function removeOrphanStoredFlowFiles()
	{
		$base = dirname(Document::flowStorageDir($this->journalProviderName(), 'x'));
		if (!is_dir($base)) {
			return 0;
		}
		$nb = 0;
		foreach (scandir($base) ?: array() as $flowId) {
			if ($flowId === '.' || $flowId === '..' || !is_dir($base.'/'.$flowId)) {
				continue;
			}
			$record = $this->fetchJournalRecord($flowId);
			if ($record && $record->processing_status == Document::PROCESSING_IMPORTED) {
				Document::deleteStoredFlowFiles($this->journalProviderName(), $flowId);
				$nb++;
			}
		}

		return $nb;
	}

	/**
	 * Row of the reception journal for a flow of this access point and this entity.
	 *
	 * @param	string	$flowId		Flow identifier
	 * @return	object|null|false	The row, null when the flow is not in the journal, false on error
	 */
	public function fetchJournalRecord($flowId)
	{
		global $conf;

		$sql = "SELECT rowid, flow_id, flow_type, flow_direction, tracking_idref, updatedat, processing_status, nb_attempts, date_lastattempt";
		$sql .= " FROM ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " WHERE flow_id = '".$this->db->escape($flowId)."'";
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= " AND provider = '".$this->db->escape($this->journalProviderName())."'";
		$sql .= " ORDER BY rowid ASC";
		$sql .= $this->db->plimit(1);
		$resql = $this->db->query($sql);
		if (!$resql) {
			return false;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		return $obj ?: null;
	}

	/**
	 * Set where a flow stands in the reception journal.
	 *
	 * @param	int		$rowid		Row of the journal
	 * @param	string	$status		One of the Document::PROCESSING_* constants
	 * @param	?string	$message	Message of the processing, null to clear it
	 * @return	bool
	 */
	protected function setJournalStatus($rowid, $status, $message)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " SET processing_status = '".$this->db->escape($status)."'";
		$sql .= ", processing_message = ".($message === null ? "NULL" : "'".$this->db->escape(dol_trunc(Document::journalMessage($message), 65000, 'right', 'UTF-8', 1))."'");
		$sql .= " WHERE rowid = ".((int) $rowid);

		return (bool) $this->db->query($sql);
	}

	/**
	 * Take a collected flow for processing, unless another synchronization has just taken it.
	 *
	 * @param	object	$record		Row of the reception journal
	 * @return	bool				True when this run may process the flow
	 */
	protected function claimCollectedFlow($record)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " SET processing_status = '".$this->db->escape(Document::PROCESSING_PROCESSING)."'";
		$sql .= ", date_lastattempt = '".$this->db->idate(dol_now())."'";
		$sql .= ", nb_attempts = ".$this->db->ifsql('nb_attempts IS NULL', '0', 'nb_attempts')." + 1";
		$sql .= " WHERE rowid = ".((int) $record->rowid);
		$sql .= " AND processing_status = '".$this->db->escape((string) $record->processing_status)."'";
		if ($record->processing_status == Document::PROCESSING_PROCESSING) {
			$sql .= " AND date_lastattempt < '".$this->db->idate(dol_now() - self::PROCESSING_STALE_MINUTES * 60)."'";
		}
		$resql = $this->db->query($sql);

		return $resql && $this->db->affected_rows($resql) == 1;
	}

	/**
	 * Collected flows waiting to be processed, in the order they have to be processed.
	 *
	 * @param	int		$onlyRowid	Only this row of the journal, which may then also wait for validation
	 * @return	list<object>|false	Rows of the journal, false on error
	 */
	protected function fetchFlowsToProcess($onlyRowid = 0)
	{
		global $conf;

		$statuses = array(Document::PROCESSING_RECEIVED, Document::PROCESSING_ERROR);
		if ($onlyRowid > 0) {
			$statuses[] = Document::PROCESSING_TO_VALIDATE;
		}
		$sql = "SELECT rowid, flow_id, flow_type, flow_direction, tracking_idref, updatedat, processing_status, nb_attempts, date_lastattempt";
		$sql .= " FROM ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		$sql .= " AND provider = '".$this->db->escape($this->journalProviderName())."'";
		if ($onlyRowid > 0) {
			$sql .= " AND rowid = ".((int) $onlyRowid);
		}
		$sql .= " AND (processing_status IN ('".implode("', '", array_map(array($this->db, 'escape'), $statuses))."')";
		$sql .= " OR (processing_status = '".$this->db->escape(Document::PROCESSING_PROCESSING)."' AND date_lastattempt < '".$this->db->idate(dol_now() - self::PROCESSING_STALE_MINUTES * 60)."'))";
		$sql .= " ORDER BY updatedat ASC, rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return false;
		}
		$records = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$records[] = $obj;
		}
		$this->db->free($resql);

		// Same second: the invoice before the statuses about it, then the order they were collected in,
		// which is the order of the access point to the microsecond.
		usort($records, function ($a, $b) {
			$cmp = strcmp((string) $a->updatedat, (string) $b->updatedat);
			if ($cmp == 0) {
				$cmp = self::flowTypeSortRank((string) $a->flow_type) - self::flowTypeSortRank((string) $b->flow_type);
			}
			if ($cmp == 0) {
				$cmp = (int) $a->rowid - (int) $b->rowid;
			}
			return $cmp;
		});

		return $records;
	}

	/**
	 * Write the record of a processed flow: onto its row of the reception journal when it has one,
	 * as a new row otherwise. The documents stored for it are then removed, the import having attached
	 * to the invoice the ones it keeps.
	 *
	 * @param	Document	$document	Record built by the processing of the flow
	 * @return	int						Id of the row, < 0 on error
	 */
	protected function storeProcessedDocument(Document $document)
	{
		global $user;

		$document->processing_status = Document::PROCESSING_IMPORTED;
		$document->processing_message = null;

		$existing = $this->fetchJournalRecord((string) $document->flow_id);
		if ($existing) {
			$record = new Document($this->db);
			if ($record->fetch((int) $existing->rowid) <= 0) {
				$document->errors = $record->errors;
				return -1;
			}
			// What belongs to the row as a row is kept, everything said about the flow is taken.
			$ownfields = array('rowid', 'entity', 'date_creation', 'tms', 'fk_user_creat', 'fk_user_modif', 'nb_attempts', 'date_lastattempt');
			foreach (array_keys($record->fields) as $field) {
				if (!in_array($field, $ownfields)) {
					$record->$field = $document->$field;
				}
			}
			$record->fk_user_modif = $user->id;
			if ($record->update($user, 1) <= 0) {
				$document->errors = $record->errors;
				return -1;
			}
			$document->id = $record->id;
			$result = (int) $record->id;
		} else {
			$result = $document->create($user);
			if ($result <= 0) {
				return -1;
			}
		}

		Document::deleteStoredFlowFiles((string) $document->provider, (string) $document->flow_id);

		return $result;
	}

	/**
	 * Key of the vendor of a collected supplier invoice, read from its stored documents.
	 *
	 * @param	string	$flowId		Flow identifier
	 * @return	string				Legal identifier, VAT number or name of the seller, empty when unknown
	 */
	protected function collectedFlowVendorKey($flowId)
	{
		$protocolManager = new ProtocolManager($this->db);
		foreach (array('Converted', 'Original') as $docType) {
			$stored = $this->readStoredFlowDocument($flowId, $docType);
			if (empty($stored['response'])) {
				continue;
			}
			$protocolName = $protocolManager->detectProtocolFromContent($stored['response']);
			$protocol = $protocolName ? $protocolManager->getProtocol($protocolName) : null;
			if (empty($protocol)) {
				continue;
			}
			$reason = '';
			$payload = $this->readableInvoicePayload($stored['response'], $protocol, $protocolManager, $reason);
			if ($payload === null) {
				continue;
			}
			try {
				$header = $protocol->parseInvoiceHeader($payload);
			} catch (Throwable $e) {
				continue;
			}
			foreach (array('id:' => 'sellerLegalOrgId', 'vat:' => 'sellervatnumber', 'name:' => 'sellername') as $prefix => $key) {
				$value = strtolower(trim((string) ($header[$key] ?? '')));
				if ($value !== '') {
					return $prefix.$value;
				}
			}
		}

		return '';
	}

	/**
	 * Timestamp of a date of the access point (ISO 8601, UTC).
	 *
	 * @param	mixed	$value	Date as the access point gives it
	 * @return	int				Timestamp, 0 when absent or unreadable
	 */
	protected static function flowTimestamp($value)
	{
		if (!is_string($value) || $value === '') {
			return 0;
		}
		try {
			$dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
		} catch (Exception $e) {
			return 0;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Process the flows of the reception journal waiting for it, in order: the ones collected by this
	 * run and the ones an earlier run could not finish.
	 *
	 * A business error stops the run, as it always did, and the flow stays in the journal in 'error'
	 * to be processed again by the next run. With EINVOICING_RECEPTION_CONTINUE_ON_ERROR the run goes on
	 * with the other flows instead, except the supplier invoices of the same vendor and the statuses of
	 * supplier invoices, which wait: an invoice must not be imported before the one it follows (a final
	 * invoice deducting a deposit), nor a status before its invoice.
	 *
	 * In reception mode 'validate', the received supplier invoices are not imported here: they wait for
	 * a user in 'to_validate', and the statuses received about supplier invoices wait for their invoice.
	 * The statuses about our own invoices are processed in both modes, there is nothing to validate.
	 *
	 * @param	?string		$call_id		Call of the synchronization
	 * @param	int			$maxToProcess	Ceiling on the flows processed, 0 for none
	 * @param	int			$onlyRowid		Process only this row of the journal, asked by a user: it is imported whatever the reception mode
	 * @return	array{index:int,error:int,failed:int,synced:int,processed:int,postponed:int,queued:int,waiting:int,tovalidate:int,actions:array<string,array<string,mixed>>,messages:string[],errors:string[],lastFlowId:string}
	 */
	protected function processCollectedFlows($call_id, $maxToProcess = 0, $onlyRowid = 0)
	{
		global $db, $langs, $user, $form;

		if (!is_object($form)) {
			require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';	// @phpstan-ignore requireOnce.fileNotFound (PHPStan takes DOL_DOCUMENT_ROOT from install/inc.php of the core, where it is '..')
			$form = new Form($db);
		}
		dol_include_once('/einvoicing/class/einvoicingsyncpending.class.php');

		$out = array('index' => 0, 'error' => 0, 'failed' => 0, 'synced' => 0, 'processed' => 0, 'postponed' => 0, 'queued' => 0, 'waiting' => 0, 'tovalidate' => 0, 'actions' => array(), 'messages' => array(), 'errors' => array(), 'lastFlowId' => '');
		$actions = array();
		$results_messages = array();
		$error_messages = array();
		$providershort = $this->journalProviderName();
		$syncPending = new EInvoicingSyncPending($db);
		$continueOnError = getDolGlobalInt('EINVOICING_RECEPTION_CONTINUE_ON_ERROR');
		$blockedVendors = array();		// Vendors with a supplier invoice that failed in this run, by key
		$supplierFlowFailed = false;	// A supplier invoice failed in this run, whatever its vendor
		$waitsForValidation = ($onlyRowid <= 0 && $this->receptionWaitsForValidation());

		$records = $this->fetchFlowsToProcess($onlyRowid);
		if ($records === false) {
			$errormessage = "Failed to read the reception journal. " . $db->lasterror();
			$out['messages'][] = $errormessage;
			$out['errors'][] = $errormessage;
			$out['error'] = 1;
			return $out;
		}

		$i = 0;
		foreach ($records as $record) {
			$i++;
			$flow = array(
				'flowId' => (string) $record->flow_id,
				'flowType' => (string) $record->flow_type,
				'flowDirection' => (string) $record->flow_direction,
				'trackingId' => (string) $record->tracking_idref,
				'updatedAt' => $record->updatedat ? dol_print_date(strtotime((string) $record->updatedat), '%Y-%m-%dT%H:%M:%S.000Z', 'gmt') : '',
			);
			$isSupplierInvoice = ($flow['flowType'] == 'SupplierInvoice' && $flow['flowDirection'] == 'In');

			// Reception mode 'validate': a received supplier invoice waits for a user. One that failed when a
			// user imported it stays in error with its message, it is not imported again behind their back.
			if ($waitsForValidation && $isSupplierInvoice) {
				if ($record->processing_status != Document::PROCESSING_ERROR) {
					$this->setJournalStatus((int) $record->rowid, Document::PROCESSING_TO_VALIDATE, null);
					$out['tovalidate']++;
				}
				continue;
			}
			if ($waitsForValidation && $flow['flowType'] == 'SupplierInvoiceLC' && $flow['flowDirection'] == 'In' && $this->incomingStatusWaitsForItsInvoice($record)) {
				$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag($flow['flowId']) . " left for the next run: its invoice is not imported yet</span>";
				$this->setJournalStatus((int) $record->rowid, (string) $record->processing_status, $langs->transnoentitiesnoconv('EInvoiceStatusWaitsForItsInvoice'));
				$out['waiting']++;
				continue;
			}

			// After a failure, what may depend on the flow that failed waits for the next run.
			if ($continueOnError && $supplierFlowFailed) {
				$wait = false;
				if ($isSupplierInvoice) {
					$vendorKey = $this->collectedFlowVendorKey($flow['flowId']);
					$wait = ($vendorKey === '' || isset($blockedVendors[$vendorKey]) || isset($blockedVendors['']));
				} elseif ($flow['flowType'] == 'SupplierInvoiceLC' && $flow['flowDirection'] == 'In') {
					$wait = true;
				}
				if ($wait) {
					$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag($flow['flowId']) . " left for the next run: an earlier flow it may depend on failed</span>";
					$out['waiting']++;
					continue;
				}
			}

			if (!$this->claimCollectedFlow($record)) {
				dol_syslog(__METHOD__ . " #" . $i . " Flow " . $flow['flowId'] . " taken by another synchronization, skipped.", LOG_DEBUG, 0, "_einvoicing");
				continue;
			}
			$out['lastFlowId'] = $flow['flowId'];
			$out['index'] = $i;

			$rescode = '';
			$failed = false;
			$failureMessage = '';
			try {
				dol_syslog(__METHOD__ . " #" . $i . " Process flow " . $flow['flowId'], LOG_DEBUG, 0, "_einvoicing");

				$res = $this->syncFlow($flow['flowId'], $call_id);

				if ($res['res'] < 0) {
					$failureMessage = (string) $res['message'];

					if (getDolGlobalInt('EINVOICING_ENABLE_POSTPONE_FLOWS') && !empty($res['postponeflow'])) {
						// This flow could not be read, it stays in the journal and the next synchronization
						// tries it again, so no invoice is lost. Report it with the action to do and carry on,
						// instead of stalling the run - and every flow behind it - on a problem that has to be
						// fixed on the access point side anyway.
						$postponeCode = (string) ($res['actioncode'] ?? 'POSTPONED');
						$actions[$postponeCode] = array(
							'actionurl' => ($res['actionurl'] ?? ''),
							'actioncode' => $postponeCode,
							'action' => ($res['action'] ?? ''),
							// A postponed flow says itself what happened when it can: only the caller knows
							// whether the document was unreadable or referenced an invoice that is missing.
							'businessmessage' => (empty($res['businessmessage']) ? $langs->transnoentitiesnoconv("CantReadTheDocumentOfTheImportedInvoice", dol_escape_htmltag((string) $flow['flowId'])) : $res['businessmessage'])
								. $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help')
						);

						dol_syslog(__METHOD__ . " Flow " . $flow['flowId'] . " postponed: " . $res['message'], LOG_WARNING, 0, "_einvoicing");
						$results_messages[] = "Flow " . dol_escape_htmltag((string) $flow['flowId']) . " postponed, it will be retried on the next synchronization: " . einvoicingSafeMessageHtml((string) $res['message']);

						$this->setJournalStatus((int) $record->rowid, Document::PROCESSING_ERROR, $failureMessage);
						$out['postponed']++;
						continue;
					}

					if (isset($res['action']) && $res['action'] != '') {	// Save the business errors if it is
						$rescode = $res['actioncode'] ?? '0';
						// Set the result code and label into array $actions.
						$actions[$rescode] = array(
							'actionurl' => ($res['actionurl'] ?? ''),
							'actioncode' => ($res['actioncode'] ?? '0'),
							'action' => $res['action'],
							'actiondata' => $res['actiondata'] ?? array()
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
						if ($rescode == 'THIRDPARTY_DUPLICATE_VAT') {
							$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("SuppliersWithDuplicateVATCode", dol_escape_htmltag((string) ($res['actiondata']['vatnumber'] ?? '')));
							// Add technical message in tooltip on the picto
							$actions[$rescode]['businessmessage'] .= $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help');
						}
						if ($rescode == 'THIRDPARTY_DUPLICATE_SUPPLIER_CODE') {
							$actions[$rescode]['businessmessage'] = $langs->transnoentitiesnoconv("SuppliersWithDuplicateCode", dol_escape_htmltag((string) ($res['actiondata']['suppliercode'] ?? '')));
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
						if (!empty($actions[$rescode]['businessmessage'])) {
							// Kept without the technical message of its help picto, which the log already holds
							$technicalPicto = $form->textwithpicto('', "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']), 1, 'help', '', 0, 2, 'help');
							$failureMessage = str_replace($technicalPicto, '', $actions[$rescode]['businessmessage']);
						}
					}

					// The skip-and-continue queue is an opt-in alternative, enabled only by the hidden option
					// EINVOICING_ENABLE_MANUAL_ACTION_QUEUE: the flow is recorded in a persistent manual-action
					// queue and the batch carries on, the same way the postponed flows above do.
					if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE')
						&& in_array($rescode, array('THIRDPARTY_NOT_FOUND', 'PRODUCT_NOT_FOUND', 'DEFAULT_ROUTING_MIXED_UNSET', 'SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT'))) {
						// Normalize the manual actions the protocol computed (create / associate an existing product / set a default one...) into a compact list the queue renders as icons.
						$manualactions = array();
						if (!empty($res['allactiondata']) && is_array($res['allactiondata'])) {
							foreach ($res['allactiondata'] as $akey => $adata) {
								if (!empty($adata['url'])) {
									$manualactions[] = array('key' => $akey, 'url' => $adata['url'], 'label' => ($adata['label'] ?? ''));
								}
							}
						} elseif (!empty($res['actionurl'])) {
							$manualactions[] = array('key' => ($rescode == 'THIRDPARTY_NOT_FOUND' ? 'createthirdparty' : 'create'), 'url' => $res['actionurl'], 'label' => '');
						}
						$syncPending->queueFromFlow($flow, $providershort, $rescode, ($res['message'] ?? ''), $manualactions, $user, ($res['action'] ?? ''), ($res['actiondata'] ?? array()));
						dol_syslog(__METHOD__ . " Flow " . $flow['flowId'] . " queued for manual action (" . $rescode . "), synchronization continues.", LOG_WARNING, 0, "_einvoicing");
						$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " queued for manual action (" . $rescode . "): " . einvoicingSafeMessageHtml((string) $res['message']) . "</span>";
						$this->setJournalStatus((int) $record->rowid, Document::PROCESSING_ERROR, $failureMessage);
						$out['queued']++;
						continue;
					}

					dol_syslog(__METHOD__ . " Failed to synchronize flow " . $flow['flowId'] . ": " . $res['message'], LOG_DEBUG, 0, "_einvoicing");
					$errormessage = "ERROR_SYNCFLOW - Failed to synchronize flow " . dol_escape_htmltag((string) $flow['flowId']) . ": " . einvoicingSafeMessageHtml((string) $res['message']);
					$results_messages[] = $errormessage;
					$error_messages[] = $errormessage;
					$failed = true;
				}

				// If res == 0, the flow is stored but not attached to an object: it is still a new flow, so count it as synced
				if ($res['res'] == 0) {
					$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " skipped: " . einvoicingSafeMessageHtml((string) $res['message']) . "</span>";
					$out['synced']++;
				}
				if ($res['res'] > 0) {
					$out['synced']++;
				}
				if ($res['res'] >= 0) {
					$out['processed']++;
					// The processing wrote the record of the flow. Said here too, for a provider whose
					// processing does not write onto the journal yet.
					$current = $this->fetchJournalRecord($flow['flowId']);
					if ($current && $current->processing_status == Document::PROCESSING_PROCESSING) {
						$this->setJournalStatus((int) $record->rowid, Document::PROCESSING_IMPORTED, null);
					}
				}

				// A flow that finally synchronized (or now already exists) leaves the manual-action queue.
				// When an incoming flow created a supplier invoice, keep the link to it for traceability.
				// 'res' is a status, not an id: the invoice is the one booked on the flow's document.
				if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE') && $res['res'] >= 0) {
					$resolvedElementId = (($flow['flowDirection'] === 'In') ? $this->findSupplierInvoiceByFlowId((string) $flow['flowId']) : 0);
					$syncPending->resolveByFlowId($flow['flowId'], $providershort, $user, ($resolvedElementId > 0 ? 'invoice_supplier' : ''), $resolvedElementId);
				}
			} catch (Exception $e) {
				$failureMessage = $e->getMessage();
				$errormessage = "Exception occurred while synchronizing flow " . dol_escape_htmltag($flow['flowId']) . ": " . dol_escape_htmltag($e->getMessage());
				$results_messages[] = $errormessage;
				$error_messages[] = $errormessage;
				$failed = true;
			}

			if ($failed) {
				// The flow stays in the journal, the next run processes it again.
				$this->setJournalStatus((int) $record->rowid, Document::PROCESSING_ERROR, $failureMessage);

				if ($continueOnError) {
					if ($isSupplierInvoice) {
						$supplierFlowFailed = true;
						$blockedVendors[$this->collectedFlowVendorKey($flow['flowId'])] = 1;
					}
					$out['failed']++;
				} else {
					$out['error']++;
					if (in_array($rescode, array(
						'THIRDPARTY_NOT_FOUND',
						'PRODUCT_NOT_FOUND',
						'DEFAULT_ROUTING_MIXED_UNSET',
						'THIRDPARTY_DUPLICATE_VAT',
						'THIRDPARTY_DUPLICATE_SUPPLIER_CODE'
					))) {
						$results_messages[] = "Aborting synchronization due to a business error. There is a manual action to do.";
					} else {
						$results_messages[] = "Aborting synchronization due to errors.";
					}
					break;
				}
			}

			if ($maxToProcess > 0 && $out['processed'] >= $maxToProcess) {
				break;
			}
		}

		$out['actions'] = $actions;
		$out['messages'] = $results_messages;
		$out['errors'] = $error_messages;

		return $out;
	}

	/**
	 * Import now one flow of the reception journal, at the request of a user: a supplier invoice waiting
	 * for validation, or a flow whose processing failed.
	 *
	 * @param	int		$rowid		Row of the journal
	 * @return	array{res:int,message:string,elementId:int,actions:array<string,array<string,mixed>>,messages:string[]}	res 1 imported, 0 not waiting for processing (already imported, taken by a synchronization), -1 failed
	 */
	public function processJournalFlow($rowid)
	{
		global $langs;

		$langs->load('einvoicing@einvoicing');

		$out = $this->processCollectedFlows(null, 0, (int) $rowid);
		$result = array('res' => 1, 'message' => '', 'elementId' => 0, 'actions' => $out['actions'], 'messages' => $out['messages']);
		if ($out['lastFlowId'] === '') {
			$result['res'] = 0;
			$result['message'] = $langs->trans('EInvoiceFlowNotWaitingForProcessing');
		} else {
			$sql = "SELECT processing_status, processing_message, fk_element_id FROM ".MAIN_DB_PREFIX."einvoicing_document WHERE rowid = ".((int) $rowid);
			$resql = $this->db->query($sql);
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			if ($out['error'] > 0 || $out['postponed'] > 0 || $out['queued'] > 0 || !$obj || $obj->processing_status != Document::PROCESSING_IMPORTED) {
				$result['res'] = -1;
				$result['message'] = ($obj && (string) $obj->processing_message !== '') ? (string) $obj->processing_message : implode(' ', $out['errors']);
			} else {
				$result['elementId'] = (int) $obj->fk_element_id;
			}
		}

		return $result;
	}

	/**
	 * Statuses of a received supplier invoice of the journal a user may still act on: import it, refuse
	 * it, or set it aside.
	 *
	 * @return	string[]
	 */
	public static function journalOpenStatuses()
	{
		return array(Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_ERROR);
	}

	/**
	 * Read a received supplier invoice of the reception journal of this access point and this entity.
	 *
	 * @param	int		$rowid		Row of the journal
	 * @return	?object				Its row, null when it is not one
	 */
	protected function fetchJournalSupplierInvoice($rowid)
	{
		global $conf;

		$sql = "SELECT rowid, flow_id, processing_status, processing_rule FROM ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " WHERE rowid = ".((int) $rowid);
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= " AND provider = '".$this->db->escape($this->journalProviderName())."'";
		$sql .= " AND flow_type = 'SupplierInvoice' AND flow_direction = 'In'";
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;

		return $obj ?: null;
	}

	/**
	 * Move a received supplier invoice of the journal from one of the given statuses to another one.
	 * Only one request does it: two clicks, or a synchronization at the same time, find it moved already.
	 *
	 * @param	int			$rowid		Row of the journal
	 * @param	string[]	$from		Statuses it may be in
	 * @param	string		$to			Status it goes to
	 * @param	?string		$message	Message of the journal, null for none
	 * @return	bool					True when this request moved it
	 */
	protected function moveJournalSupplierInvoice($rowid, array $from, $to, $message)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " SET processing_status = '".$this->db->escape($to)."'";
		$sql .= ", processing_message = ".($message === null ? "NULL" : "'".$this->db->escape(dol_trunc(Document::journalMessage($message), 65000, 'right', 'UTF-8', 1))."'");
		$sql .= " WHERE rowid = ".((int) $rowid);
		$sql .= " AND processing_status IN ('".implode("', '", array_map(array($this->db, 'escape'), $from))."')";
		$resql = $this->db->query($sql);

		return $resql && $this->db->affected_rows($resql) == 1;
	}

	/**
	 * Refuse a received supplier invoice of the reception journal without importing it: the refusal
	 * (status 210) goes to its vendor, read from the document received, and is recorded on the row of
	 * the journal, which is then 'refused'.
	 *
	 * An invoice need not be in Dolibarr to be refused: the access point finds it by the SIREN of its
	 * vendor, its number and its date. Importing invoices sent in bulk by a dishonest vendor only to
	 * refuse them would write them in the accounts.
	 *
	 * @param	int		$rowid			Row of the journal
	 * @param	string	$reasonCode		Reason of the refusal, one of those of status 210
	 * @return	array{res:int,message:string}	res 1 refused, 0 not waiting any more (refused, imported, taken by a synchronization), -1 failed: the invoice waits as before
	 */
	public function refuseJournalFlow($rowid, $reasonCode)
	{
		global $langs;

		$langs->load('einvoicing@einvoicing');
		dol_include_once('/einvoicing/class/einvoicing.class.php');
		dol_include_once('/einvoicing/class/utils/ReceivedInvoiceFlow.class.php');
		dol_include_once('/einvoicing/class/utils/ReceivedInvoiceVendor.class.php');
		dol_include_once('/einvoicing/class/utils/ReceivedFlowInvoice.class.php');

		$einvoicing = new EInvoicing($this->db);
		$reasons = $einvoicing->getReasonsByStatus(EInvoicing::STATUS_REFUSED, 0);
		if ((string) $reasonCode === '' || !isset($reasons[$reasonCode])) {
			return array('res' => -1, 'message' => $langs->transnoentitiesnoconv('EInvoiceRefuseReasonRequired'));
		}

		$record = $this->fetchJournalSupplierInvoice($rowid);
		if (!$record || !in_array((string) $record->processing_status, self::journalOpenStatuses(), true)) {
			return array('res' => 0, 'message' => $langs->transnoentitiesnoconv('EInvoiceFlowNotWaitingForProcessing'));
		}
		// The platform takes no status on a flow it filed as B2B international (issue #799)
		if ((string) $record->processing_rule === EInvoicing::PROCESSING_RULE_INTERNATIONAL) {
			return array('res' => -1, 'message' => $langs->transnoentitiesnoconv('EInvoiceFlowInternationalNoLifecycle', (string) $record->processing_rule));
		}
		$previous = (string) $record->processing_status;
		// Taken while the refusal is sent: an import or a second refusal started meanwhile finds it busy
		if (!$this->moveJournalSupplierInvoice((int) $rowid, array($previous), Document::PROCESSING_PROCESSING, null)) {
			return array('res' => 0, 'message' => $langs->transnoentitiesnoconv('EInvoiceFlowNotWaitingForProcessing'));
		}

		$document = new Document($this->db);
		$document->fetch((int) $rowid);
		$flow = new ReceivedInvoiceFlow($this->db, $document);
		$failure = '';
		$invoice = null;
		$siren = '';
		if (!$flow->load($this)) {
			$failure = $flow->loadError;
		} else {
			$invoice = ReceivedFlowInvoice::fromFlow($this->db, $flow);
			$siren = ReceivedInvoiceVendor::documentSiren($flow->header);
			if ($siren === '' && is_object($invoice->thirdparty)) {
				$siren = (string) $invoice->thirdparty->idprof1;
			}
			if ($invoice->ref_supplier === '' || empty($invoice->date) || $siren === '') {
				// What the access point finds the invoice by: without it, the refusal would only be refused
				$failure = $langs->transnoentitiesnoconv('EInvoiceRefuseMissingIdentifiers');
			}
		}

		$result = array('res' => 1, 'message' => '');
		if ($failure === '' && is_object($invoice)) {
			// A refusal is never sent twice: a deposit on the access point cannot be taken back
			if (!$einvoicing->hasLiveStatusMessage((int) $rowid, Document::JOURNAL_ELEMENT_TYPE, EInvoicing::STATUS_REFUSED)) {
				$result = $this->sendStatusMessage($invoice, EInvoicing::STATUS_REFUSED, $reasonCode);
			}
			if ($result['res'] < 0) {
				$failure = (string) $result['message'];
			}
		}

		if ($failure !== '') {
			$this->moveJournalSupplierInvoice((int) $rowid, array(Document::PROCESSING_PROCESSING), $previous, $langs->transnoentitiesnoconv('EInvoiceRefuseFailed').' '.dol_string_nohtmltag($failure));
			return array('res' => -1, 'message' => $failure);
		}

		// What the credit note the vendor sends to close the matter is recognised by: it is refused too
		$einvoicing->insertOrUpdateExtraField((int) $rowid, Document::JOURNAL_ELEMENT_TYPE, Document::EXTRAFIELD_REFUSED_REF, trim((string) $invoice->ref_supplier));
		$einvoicing->insertOrUpdateExtraField((int) $rowid, Document::JOURNAL_ELEMENT_TYPE, Document::EXTRAFIELD_REFUSED_SIREN, (string) preg_replace('/\D/', '', (string) $siren));
		$this->moveJournalSupplierInvoice((int) $rowid, array(Document::PROCESSING_PROCESSING), Document::PROCESSING_REFUSED, $langs->transnoentitiesnoconv('EInvoiceRefusedWithReason', $langs->transnoentitiesnoconv($reasons[$reasonCode]['label'])));

		return array('res' => 1, 'message' => (string) $result['message']);
	}

	/**
	 * Ignore a received supplier invoice of the reception journal: it is neither imported nor answered,
	 * and stays in the journal, where it can be taken back.
	 *
	 * @param	int		$rowid		Row of the journal
	 * @return	int					1 ignored, 0 not waiting any more
	 */
	public function ignoreJournalFlow($rowid)
	{
		$record = $this->fetchJournalSupplierInvoice($rowid);
		if (!$record) {
			return 0;
		}

		return $this->moveJournalSupplierInvoice((int) $rowid, self::journalOpenStatuses(), Document::PROCESSING_IGNORED, null) ? 1 : 0;
	}

	/**
	 * Take back a received supplier invoice ignored: it waits for a user again, whatever the reception
	 * mode, since a user set it aside.
	 *
	 * @param	int		$rowid		Row of the journal
	 * @return	int					1 taken back, 0 not ignored
	 */
	public function reopenJournalFlow($rowid)
	{
		$record = $this->fetchJournalSupplierInvoice($rowid);
		if (!$record) {
			return 0;
		}

		return $this->moveJournalSupplierInvoice((int) $rowid, array(Document::PROCESSING_IGNORED), Document::PROCESSING_TO_VALIDATE, null) ? 1 : 0;
	}

	/**
	 * Whether a status received about a supplier invoice has to wait for its invoice: the invoice is not
	 * in Dolibarr yet, and a received supplier invoice still waits in the journal, maybe that one.
	 * Processed now, the status would be recorded without its invoice, for good.
	 *
	 * @param	object	$record		Row of the journal of the status
	 * @return	bool
	 */
	protected function incomingStatusWaitsForItsInvoice($record)
	{
		global $conf;

		$sql = "SELECT COUNT(rowid) as nb FROM ".MAIN_DB_PREFIX."einvoicing_document";
		$sql .= " WHERE entity = ".((int) $conf->entity);
		$sql .= " AND provider = '".$this->db->escape($this->journalProviderName())."'";
		$sql .= " AND flow_type = 'SupplierInvoice' AND flow_direction = 'In'";
		$sql .= " AND processing_status IN ('".implode("', '", array_map(array($this->db, 'escape'), array(Document::PROCESSING_DOCS_PENDING, Document::PROCESSING_RECEIVED, Document::PROCESSING_TO_VALIDATE, Document::PROCESSING_PROCESSING, Document::PROCESSING_ERROR)))."')";
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		if (!$obj || (int) $obj->nb == 0) {
			return false;
		}

		// Same lookups as the processing of the status: the flow of the invoice, then its vendor reference.
		if ((string) $record->tracking_idref !== '' && $this->findSupplierInvoiceByFlowId((string) $record->tracking_idref) > 0) {
			return false;
		}
		dol_include_once('einvoicing/class/utils/CdarHandler.class.php');
		foreach (array('Original', 'Converted') as $docType) {
			$stored = $this->readStoredFlowDocument((string) $record->flow_id, $docType);
			if (empty($stored['response'])) {
				continue;
			}
			try {
				$cdarHandler = new CdarHandler($this->db);
				$cdar = $cdarHandler->readFromString((string) $stored['response']);
			} catch (Exception $e) {
				continue;
			}
			$refDoc = $cdar['AcknowledgementDocument']['ReferenceReferencedDocument'] ?? array();
			$vendorReference = (string) ($refDoc['IssuerAssignedID'] ?? '');
			if ($vendorReference === '') {
				return false;	// Nothing to attach it to, waiting would change nothing
			}

			return $this->findSupplierInvoiceByVendorReference($vendorReference, (string) ($refDoc['IssuerTradeParty']['GlobalID'] ?? '')) <= 0;
		}

		return false;
	}

	/**
	 * Type of a flow, completed when the platform lists it before typing it: a status we sent on a
	 * supplier invoice is recognised by its flow id, recorded when it was sent.
	 *
	 * @param	string		$flowId		Flow ID (UUID)
	 * @param	?string		$flowType	Flow type given by the platform
	 * @return	?string					Flow type to process the flow with
	 */
	protected function resolveFlowType($flowId, $flowType)
	{
		if (!empty($flowType)) {
			return $flowType;
		}

		dol_include_once('einvoicing/class/einvoicing.class.php');
		$sentStatus = (new EInvoicing($this->db))->fetchStatusMessages($flowId);
		if (is_array($sentStatus) && ($sentStatus['element_type'] ?? '') === 'invoice_supplier') {
			return 'SupplierInvoiceLC';
		}

		return $flowType;
	}

	/**
	 * Rank of a flow type to order flows sharing the same updatedAt: an invoice comes before the
	 * lifecycle statuses about it (the platform issues its 202 at the very instant it receives the invoice).
	 *
	 * @param	string	$flowType	Flow type (SupplierInvoice, SupplierInvoiceLC, CustomerInvoice, ...)
	 * @return	int					0 for an invoice, 1 for any other flow
	 */
	protected static function flowTypeSortRank($flowType)
	{
		return in_array((string) $flowType, array('SupplierInvoice', 'CustomerInvoice')) ? 0 : 1;
	}

	/**
	 * Find the supplier invoice already booked on the flow a vendor lifecycle status carries as its own
	 * trackingId - the flow of the invoice itself, the received supplier invoice flow, on a platform
	 * that sets it that way (verified on Hubtimize). Not the flowId of an outgoing SupplierInvoiceLC we
	 * sent: an incoming status this exists for never has one.
	 *
	 * @param	string	$flowTrackingId		trackingId carried by the incoming flow's own metadata, empty when unusable
	 * @return	int							Supplier invoice id, 0 when that flow is not booked on one (or the trackingId does not identify a flow)
	 */
	public function findSupplierInvoiceByFlowId($flowTrackingId)
	{
		global $db;

		if ($flowTrackingId === '') {
			return 0;
		}

		$sql = "SELECT fk_element_id FROM " . $db->prefix() . "einvoicing_document";
		$sql .= " WHERE flow_id = '" . $db->escape($flowTrackingId) . "'";
		$sql .= " AND fk_element_type = 'invoice_supplier'";
		$sql .= " AND fk_element_id > 0";
		$sql .= " AND entity IN (" . $db->sanitize(getEntity('document')) . ")";
		$sql .= " ORDER BY rowid DESC";
		$sql .= $db->plimit(1);

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__ . " " . $db->lasterror(), LOG_ERR);
			return 0;
		}

		$obj = $db->fetch_object($resql);
		$db->free($resql);

		return $obj ? (int) $obj->fk_element_id : 0;
	}

	/**
	 * Whether a vendor's legal identifier, as carried by a CDAR GlobalID, matches a third party's own
	 * SIREN, SIRET or intra-community VAT number.
	 *
	 * The VAT number is compared the way the rest of the module already does for a seller match
	 * (CommonProtocol::_syncOrCreateThirdpartyFromEInvoiceSeller(), removeAllSpaces() both sides), since
	 * a third party can be keyed in with spaces where a CDAR never carries any. A GlobalID under scheme
	 * 0002 (SIREN) is also tried against the first 9 digits of the SIRET, since a third party recorded
	 * with only its SIRET filled in still carries the same SIREN (verified on the Hubtimize case behind
	 * #857: GlobalID '908544638' under scheme 0002). Spaces are ignored everywhere, a SIRET GlobalID matches
	 * the SIREN, and a French VAT number matches the SIREN it embeds (third party created from its VAT only).
	 *
	 * @param	string	$vendorLegalId	Legal identifier carried by the CDAR, empty when it carries none
	 * @param	string	$siren			Third party SIREN
	 * @param	string	$siret			Third party SIRET
	 * @param	string	$tvaIntra		Third party intra-community VAT number
	 * @return	bool
	 */
	protected function matchesVendorLegalId($vendorLegalId, $siren, $siret, $tvaIntra)
	{
		$vendorLegalId = removeAllSpaces((string) $vendorLegalId);
		if ($vendorLegalId === '') {
			return false;
		}
		$siren = removeAllSpaces((string) $siren);
		$siret = removeAllSpaces((string) $siret);
		$tvaIntra = dol_strtoupper(removeAllSpaces((string) $tvaIntra));

		if ($vendorLegalId === $siren || $vendorLegalId === $siret) {
			return true;
		}
		if ($siret !== '' && $vendorLegalId === dol_substr($siret, 0, 9)) {
			return true;
		}
		// A GlobalID given as a SIRET (scheme 0009) while the third party only carries its SIREN
		if ($siren !== '' && dol_strlen($vendorLegalId) == 14 && dol_substr($vendorLegalId, 0, 9) === $siren) {
			return true;
		}
		// A third party known only by its French VAT number (FR + 2-char key + SIREN) still carries the SIREN
		$reg = array();
		if (preg_match('/^FR[0-9A-Z]{2}([0-9]{9})$/', $tvaIntra, $reg) && dol_substr($vendorLegalId, 0, 9) === $reg[1]) {
			return true;
		}

		return dol_strtoupper($vendorLegalId) === $tvaIntra;
	}

	/**
	 * Find the supplier invoice a vendor lifecycle status refers to.
	 *
	 * A vendor reference is only unique per vendor, never globally, so it is only trusted alone when it
	 * matches exactly one invoice AND, if the CDAR carries a legal identifier, that invoice's vendor is
	 * the one it names - one match in this Dolibarr is not one match for this vendor: a generic supplier
	 * numbering (e.g. "2026-001") can just as well belong to a vendor this instance never received
	 * anything from. When several vendors happen to use the same numbering, the legal identifier settles
	 * it the same way; when it cannot, no invoice is returned rather than the wrong one.
	 *
	 * @param	string	$vendorReference	Invoice number as assigned by the vendor (BT-1 of the referenced invoice)
	 * @param	string	$vendorLegalId		Legal identifier of the issuing party, empty when the CDAR carries none
	 * @return	int							Supplier invoice id, 0 when there is no single certain match
	 */
	protected function findSupplierInvoiceByVendorReference($vendorReference, $vendorLegalId)
	{
		global $db;

		$sql = "SELECT f.rowid, s.siren, s.siret, s.tva_intra";
		$sql .= " FROM " . $db->prefix() . "facture_fourn as f";
		$sql .= " INNER JOIN " . $db->prefix() . "societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.ref_supplier = '" . $db->escape($vendorReference) . "'";

		$listofentityids = getEntity('facture_fourn');
		if (getDolGlobalString('EINVOICING_ALLOW_MULTICOMPANY_INVOICE_MOVE')) {
			$listofentityids .= ','.getDolGlobalString('EINVOICING_ALLOW_MULTICOMPANY_INVOICE_MOVE');
		}
		$sql .= " AND f.entity IN (" . $db->sanitize($listofentityids) . ")";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__ . " " . $db->lasterror(), LOG_ERR);
			return 0;
		}

		$candidates = array();
		while ($obj = $db->fetch_object($resql)) {
			$candidates[] = $obj;
		}
		$db->free($resql);

		if (count($candidates) == 1) {
			$candidate = $candidates[0];
			if ($vendorLegalId === '' || $this->matchesVendorLegalId($vendorLegalId, $candidate->siren, $candidate->siret, $candidate->tva_intra)) {
				return (int) $candidate->rowid;
			}

			return 0;
		}
		if (empty($candidates) || $vendorLegalId === '') {
			return 0;
		}

		// Several invoices carry that number: only the one whose vendor is the issuer of the status.
		$matches = array();
		foreach ($candidates as $candidate) {
			if ($this->matchesVendorLegalId($vendorLegalId, $candidate->siren, $candidate->siret, $candidate->tva_intra)) {
				$matches[] = (int) $candidate->rowid;
			}
		}

		return count($matches) == 1 ? $matches[0] : 0;
	}

	/**
	 * Send an electronic invoice.
	 *
	 * This function send an invoice to PDP
	 *
	 * @param  Facture $object Invoice object
	 * @return string   flowId if the invoice was successfully sent, false otherwise.
	 */
	abstract public function sendInvoice($object);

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
	abstract public function sendStatusMessage($object, $statusCode, $reasonCode = '', $paymentData = array());

	/**
	 * Clear the fixed "last invoice that could not be processed" diagnostic files at the start of a
	 * sync run, so the diagnostic shown in the document list reflects the latest run. Each failed flow
	 * during the run re-creates its slot (see AbstractProtocol::cleanupIncomingTempFiles()). Call this
	 * from syncFlows() (the batch), not from syncFlow(), so a later flow does not erase an earlier
	 * failure within the same run.
	 *
	 * @return void
	 */
	protected function clearIncomingDiagnosticFiles()
	{
		global $conf;

		$tempDir = $conf->einvoicing->dir_temp;

		$protocolManager = new ProtocolManager($this->db);
		$diagFiles = $protocolManager->getIncomingDiagnosticFileNames();
		$diagFiles[] = AbstractProtocol::INCOMING_DIAGNOSTIC_READABLE_FILE_NAME;
		// Names used before the Factur-X reception was merged into CIIProtocol: no longer written, only
		// cleaned up here so an installation upgraded with such a leftover does not keep it forever.
		$diagFiles[] = 'facturx.pdf';
		$diagFiles[] = 'facturx_readable.pdf';

		foreach ($diagFiles as $f) {
			if (file_exists($tempDir . '/' . $f)) {
				dol_delete_file($tempDir . '/' . $f);
			}
		}
	}

	/**
	 * The invoice of a flow, read from the same document the supplier invoice was imported from.
	 *
	 * It used to ask for the 'Original' while the import reads what fetchImportableFlowDocument()
	 * picks, so the check compared the invoice against a file it was not built from, and opened a
	 * PDF reader on installations whose reception path is plain XML.
	 *
	 * @param	string	$flowId			The id of the flow to fetch
	 * @param	bool	$cleanXml		Whether you need to remove (attachments presents in XML content...)
	 * @return	?string					The invoice XML, or null when no document of the flow can be read
	 * @throws	Exception				When the access point returned no document at all
	 */
	public function fetchFlowXml($flowId, $cleanXml)
	{
		$importable = $this->fetchImportableFlowDocument($flowId, new ProtocolManager($this->db));

		if (empty($importable['fetched'])) {
			throw new Exception('Failed to get flow XML for flow id n° ' . $flowId);
		}

		if (empty($importable['protocol'])) {
			dol_syslog(__METHOD__ . " Flow " . $flowId . " holds no document this module can read: " . implode(' | ', $importable['attempts']), LOG_WARNING, 0, "_einvoicing");
			return null;
		}

		$xmlData = $importable['protocol']->extractXmlFromFileContent((string) $importable['file']);

		if ($cleanXml) {
			$xmlData = Document::cleanXmlData($xmlData);
		}

		return $xmlData;
	}

	/**
	 * AFNOR flowProfile to declare for a given CII guideline URN.
	 *
	 * The values are the ones the platforms actually accept: anything outside their enumeration is
	 * answered with a HTTP 400 "invalid flowProfile". Profiles with no AFNOR equivalent (MINIMUM,
	 * BASIC WL, and the generic Factur-X EXTENDED) are deliberately absent, so the field is omitted
	 * for them, which both platforms accept.
	 *
	 * @var array<string,string>
	 */
	const FLOW_PROFILE_BY_GUIDELINE = array(
		'urn:factur-x.eu:1p0:basic' => 'Basic',
		'urn:cen.eu:en16931:2017' => 'CIUS',
		'urn:cen.eu:en16931:2017#conformant#urn.cpro.gouv.fr:1p0:extended-ctc-fr' => 'Extended-CTC-FR',
	);

	/**
	 * Read the guideline URN (BT-24) carried by the e-invoice about to be sent.
	 *
	 * Works on a standalone CII XML and on a Factur-X PDF, whose embedded XML is extracted first.
	 *
	 * @param	string		$invoicePath	Path of the file that will be transmitted
	 * @return	string						Guideline URN, empty string when it cannot be read
	 */
	protected function readGuidelineUrn($invoicePath)
	{
		if (!is_readable($invoicePath)) {
			return '';
		}

		$content = '';
		if (strtolower(pathinfo($invoicePath, PATHINFO_EXTENSION)) === 'pdf') {
			// Factur-X: the CII lives as a PDF/A-3 attachment
			try {
				require_once __DIR__ . '/../../vendor/autoload.php';
				$content = (string) \horstoeko\zugferd\ZugferdDocumentPdfReaderExt::getInvoiceDocumentContentFromFile($invoicePath);
			} catch (\Throwable $e) {
				dol_syslog(get_class($this) . '::readGuidelineUrn could not extract the XML from ' . basename($invoicePath) . ': ' . $e->getMessage(), LOG_WARNING);
				return '';
			}
		} else {
			$content = (string) file_get_contents($invoicePath);
		}

		$reg = array();
		if (preg_match('#GuidelineSpecifiedDocumentContextParameter>\s*<[^:>]*:?ID>([^<]*)<#', $content, $reg)) {
			return trim($reg[1]);
		}

		return '';
	}

	/**
	 * flowProfile to declare to the platform for the e-invoice about to be sent.
	 *
	 * Derived from what the document actually contains rather than hardcoded, so the declaration and
	 * the transmitted file can never contradict each other (issue #395).
	 *
	 * @param	string		$invoicePath	Path of the file that will be transmitted
	 * @return	string						AFNOR flowProfile, empty string when the field must be omitted
	 */
	public function resolveFlowProfile($invoicePath)
	{
		$guideline = $this->readGuidelineUrn($invoicePath);

		if ($guideline === '') {
			dol_syslog(get_class($this) . '::resolveFlowProfile no guideline found in ' . basename($invoicePath) . ', flowProfile omitted', LOG_WARNING);
			return '';
		}

		if (!isset(self::FLOW_PROFILE_BY_GUIDELINE[$guideline])) {
			dol_syslog(get_class($this) . '::resolveFlowProfile no AFNOR flowProfile for guideline "' . $guideline . '", field omitted', LOG_NOTICE);
			return '';
		}

		return self::FLOW_PROFILE_BY_GUIDELINE[$guideline];
	}
}
