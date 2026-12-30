<?php
/* Copyright (C) 2025       Laurent Destailleur         <eldy@users.sourceforge.net>
 * Copyright (C) 2025       Mohamed DAOUD               <mdaoud@dolicloud.com>
 * Copyright (C) 2026		MDW							<mdeweerd@users.noreply.github.com>
 * Copyright (C) 2026		Jose Martinez				<jose.martinez@pichinov.com>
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
 * \file    einvoicing/class/providers/SuperPDPProvider.class.php
 * \ingroup einvoicing
 * \brief   SuperPDP PDP provider integration class
 */

dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
dol_include_once('einvoicing/class/protocols/ProtocolManager.class.php');
dol_include_once('einvoicing/class/call.class.php');
dol_include_once('einvoicing/class/einvoicing.class.php');
dol_include_once('einvoicing/lib/einvoicing.lib.php');
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';

/**
 * Class to manage SuperPDP PDP provider integration.
 */
class SuperPDPProvider extends AbstractPDPProvider
{
	/**
	 * @var string		Name
	 */
	public $name = 'SuperPDP';

	/**
	 * @var string		Help to get credentials and set up the provider configuration.
	 */
	public $helpToGetCredentials = '';


	/** @var string Callback url - url to come back to after remote call */
	public $callbackurl;

	/**
	 * Highest number of search batches a single synchronization walks through.
	 *
	 * A backstop, not a business rule: the loop already stops on its own as soon as a batch comes
	 * back short. This only bounds a run when the window holds far more flows than a session should
	 * chew through in one go, and it is reported rather than applied silently.
	 *
	 * @const int
	 */
	const MAX_SYNC_BATCHES = 50;

	/**
	 * Host of the SuperPDP API.
	 *
	 * @const string
	 */
	const API_HOST = 'api.superpdp.tech';

	/**
	 * Host of EU PROXY, a reverse proxy of the SuperPDP API run by SuperPDP outside the perimeter of the
	 * Plateforme Agréée. The SuperPDP servers refuse any IP address outside the European Union (geographic
	 * IP filtering required of a Plateforme Agréée); EU PROXY takes traffic from anywhere and serves the
	 * same paths, so using it is only a host swap. See https://euproxy.superpdp.tech
	 *
	 * @const string
	 */
	const EUPROXY_HOST = 'euproxy.superpdp.tech';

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

		$envislive = getDolGlobalInt('EINVOICING_LIVE');

		$this->config = array(
			'provider_url'  => 'https://superpdp.tech/',
			'prod_auth_url' => 'https://api.superpdp.tech/oauth2/',
			'test_auth_url' => 'https://api.superpdp.tech/oauth2/',
			'prod_api_url'  => 'https://api.superpdp.tech/afnor-flow/v1/',
			'test_api_url'  => 'https://api.superpdp.tech/afnor-flow/v1/',
			'ap_api_url' 	=> 'https://api.superpdp.tech/v1.beta/',
			'prod_afnor_directory_url' => 'https://api.superpdp.tech/afnor-directory/',
			'test_afnor_directory_url' => 'https://api.superpdp.tech/afnor-directory/',
			'client_id'     => getDolGlobalString('EINVOICING_SUPERPDP_CLIENT_ID'.($envislive ? '_PROD' : '')),
			'client_secret' => getDolGlobalString('EINVOICING_SUPERPDP_CLIENT_SECRET'.($envislive ? '_PROD' : '')),
			'dol_prefix'    => getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner' ? 'EINVOICING_SUPERPDPVIAPARTNER' : 'EINVOICING_SUPERPDP',
			'has_validator' => 1,
			'live' => $envislive
		);

		if (isModEnabled('multicompany') && getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP")) {
			// We are in a multicompany environment where supplier invoices are retrieved from the Access Point by the master entity only and moved manually
			// into another environment manually (All env have the same SIREN).
			// So when on a slave env, we need to use the master setup so a slave can send answers to the Access Point.
			include_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';

			$entitymaster = getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP");

			$envislive = dolibarr_get_const($db, 'EINVOICING_LIVE', $entitymaster);

			$this->config['client_id'] = dolibarr_get_const($db, 'EINVOICING_SUPERPDP_CLIENT_ID'.($envislive ? '_PROD' : ''), $entitymaster);
			$this->config['client_secret'] = dolibarr_get_const($db, 'EINVOICING_SUPERPDP_CLIENT_SECRET'.($envislive ? '_PROD' : ''), $entitymaster);
			// The provider kind is held by EINVOICING_PDP, not by the client id: the token of a via-partner master is stored under its own prefix.
			$this->config['dol_prefix'] = dolibarr_get_const($db, 'EINVOICING_PDP', $entitymaster) == 'SUPERPDPViaPartner' ? 'EINVOICING_SUPERPDPVIAPARTNER' : 'EINVOICING_SUPERPDP';
			$this->config['live'] = $envislive;
		}

		// A server outside the European Union cannot reach api.superpdp.tech: send every call through EU PROXY.
		// The setting describes where the server is, so a slave entity also follows the master's choice.
		$useeuproxy = getDolGlobalInt('EINVOICING_SUPERPDP_EUPROXY');
		if (!$useeuproxy && isModEnabled('multicompany') && getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP")) {
			$useeuproxy = (int) dolibarr_get_const($db, 'EINVOICING_SUPERPDP_EUPROXY', getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));
		}
		if ($useeuproxy) {
			$this->config = self::applyEuProxy($this->config);
		}

		// Default mode
		$this->helpToGetCredentials = '<div class="">' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL1") . '</div>';
		$this->helpToGetCredentials .= '<div class="margintoponly">' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL2", '{s1}') . '</div>';
		$this->helpToGetCredentials .= '<div class="margintoponly">' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL3", '{s2}') . '</div>';
		// The step above describes a creation; an account that already has an application only needs the format changed
		$this->helpToGetCredentials .= '<div class="margintoponly">' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL3B") . '</div>';
		$this->helpToGetCredentials .= '<div class="margintoponly">' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL4", '{s3}', '{s4}', '{s5}', '{s6}') . '</div>';

		// Stated apart from the steps: this one setting decides whether received invoices can be read at all
		// We do not show warning when there may be no need. Warning will be shown at running if we detect a wrong setup
		//if (getDolGlobalString('EINVOICING_PROTOCOL') != 'CII') {
		//	$this->helpToGetCredentials .= '<div class="margintoponly warning">' . img_picto('', 'warning') . ' ' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL_CONVERSION") . '</div>';
		//}

		if (getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner') {
			$this->helpToGetCredentials = '<div class="">' . $langs->trans("EINVOICING_SUPERPDP_HELP_CREDENTIAL_VIA_PARTNER", '{s1}') . '</div>';
		}

		$redirect_uri = dol_buildpath('/einvoicing/admin/setup.php', 2);

		$this->callbackurl = $redirect_uri;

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
		global $langs, $mysoc, $user;

		$tokenData = $this->getTokenData();

		$langs->load("oauth");

		// Set content of the help page
		if (getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner') {
			if (getDolGlobalString("EINVOICING_SUPERPDP_VIAPARTNER") != 'proxy') {
				/*
				// Define $urlwithroot
				global $dolibarr_main_url_root;
				$urlwithouturlroot = preg_replace('/'.preg_quote(DOL_URL_ROOT, '/').'$/i', '', trim($dolibarr_main_url_root));
				//$urlwithroot = $urlwithouturlroot.DOL_URL_ROOT; // This is to use external domain name found into config file
				$urlwithroot = DOL_MAIN_URL_ROOT;				// This is to use same domain name than current

				include DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';
				$currentrooturl = getRootURLFromURL(DOL_MAIN_URL_ROOT);
				$externalrooturl = getRootURLFromURL($urlwithroot);
				*/

				$urltogeneratetoken = getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER_OAUTH_URL');
				// $urltogeneratetoken .= '?proxy=superpdp&state=none&response_type=code&redirect_uri=' . urlencode(dol_buildpath('/einvoicing/admin/setup.php', 2));
				$query = [
					'state' => 'none',
					'response_type' => 'code',
					'redirect_uri' => dol_buildpath('/einvoicing/admin/setup.php', 2)
				];

				if ($mysoc->email) {
					$query['login_hint'] = $mysoc->email;
				} elseif (!empty($user->email)) {
					$query['login_hint'] = $user->email;
				}

				// Prefill company information: number and scheme must be paired together.
				// Use 'sandbox' scheme for non-live environment, otherwise use country-specific scheme (fr_siren for France, be_numero_entreprise for Belgium).
				if (!empty($mysoc->idprof1)) {
					$companyscheme = '';
					if (!getDolGlobalInt('EINVOICING_LIVE')) {
						$companyscheme = 'sandbox';
					} elseif ($mysoc->country_code == 'FR') {
						$companyscheme = 'fr_siren';
					} elseif ($mysoc->country_code == 'BE') {
						$companyscheme = 'be_numero_entreprise';
					}
					// Include company number (idprof1/SIREN) in request only if a valid scheme is available.
					// Invalid company numbers will cause the onboarding process to fail.
					if ($companyscheme) {
						$query += [
							'superpdp_company_number' => removeAllSpaces($mysoc->idprof1),
							'superpdp_company_number_scheme' => $companyscheme,
						];
					}
				}
				$urltogeneratetoken .= '?' . http_build_query($query);
				$urltoshow = $langs->trans("EINVOICING_LINK_CREATE_ACCOUNTVia", getDolGlobalString("EINVOICING_SUPERPDP_VIAPARTNER"));

				if (empty($tokenData['token'])) {
					// No account created yet: this is a legal requirement in France, so show it as a warning, not as a simple info
					$this->helpToGetCredentials = str_replace('{s1}', '<br><br><center>' . img_picto('', 'url', 'class="pictofixedwidth"') . '<a href="' . $urltogeneratetoken . '" target="_new">' . $urltoshow . '</a></center>', $this->helpToGetCredentials);
					$this->helpToGetCredentials = '<div class="formborderx warning">' . $this->helpToGetCredentials . '</div>';
				} else {
					$this->helpToGetCredentials = '<div class="green greenborder">';
					$this->helpToGetCredentials .= '<center>';
					$this->helpToGetCredentials .= $langs->trans("YourSoftwareSeemsConnectedWith", strtoupper($this->name));
					$this->helpToGetCredentials .= ' <a href="'.$this->config['provider_url'].'" target="_blank">('.$this->config['provider_url'].')</a>';
					$this->helpToGetCredentials .= '<br><br>' . img_picto('', 'delete', 'class="pictofixedwidth"') . '<a href="' . $_SERVER["PHP_SELF"] . '?action=delete' . $prefix . "TOKEN&token=" . newToken() . '">' . $langs->trans("ClickHereToRemoveConnection") . '</a>';
					$this->helpToGetCredentials .= '</center>';
					$this->helpToGetCredentials .= '</div>';
				}
			} else {
				$urlforproxy =  dol_buildpath('einvoicing/public/proxy_oauthcallback.php', 3);

				$this->helpToGetCredentials = '<div class="green greenborder">';
				$this->helpToGetCredentials .= 'You are on the proxy for SuperPDP Access Point registration.<br><br>';
				$this->helpToGetCredentials .= 'URL of proxy is:<br><input type="text" class="quatrevingtpercent" id="urlproxy" value="' . $urlforproxy . '"spellcheck="false">';
				$this->helpToGetCredentials .= ajax_autoselect("urlproxy");
				$this->helpToGetCredentials .= '</div>';
			}
		} else {
			$url = $providersConfig[getDolGlobalString('EINVOICING_PDP')][$prefixenv . '_account_admin_url'];
			$urltoshow = $url;

			// Default help
			if (empty($tokenData['token'])) {
				$this->helpToGetCredentials = str_replace('{s1}', img_picto('', 'url', 'class="pictofixedwidth"') . '<a href="' . $url . '" target="_new">' . $urltoshow . '</a>', $this->helpToGetCredentials);
				$this->helpToGetCredentials = str_replace('{s2}', '<input type="text" class="width300" value="' . $this->callbackurl . '" spellcheck="false">', $this->helpToGetCredentials);
				$this->helpToGetCredentials = str_replace('{s3}', $langs->transnoentitiesnoconv("EINVOICING_CLIENT_ID"), $this->helpToGetCredentials);
				$this->helpToGetCredentials = str_replace('{s4}', $langs->transnoentitiesnoconv("EINVOICING_CLIENT_SECRET"), $this->helpToGetCredentials);
				$this->helpToGetCredentials = str_replace('{s5}', $langs->transnoentitiesnoconv("Save"), $this->helpToGetCredentials);
				$this->helpToGetCredentials = str_replace('{s6}', $langs->transnoentitiesnoconv("ConnectTo"), $this->helpToGetCredentials);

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

		if (getDolGlobalString('EINVOICING_PDP') != 'SUPERPDPViaPartner' || getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') == 'proxy') {
			// OAuth grant type: client_credentials (own account, paste credentials) or
			// authorization_code (delegated authorization / onboarding of a third party).

			/* If module is on a customer client instance not using proxy (getDolGlobalString('EINVOICING_PDP') == 'SUPERPDP'), he use the grant type client_credentials
			 * If module is on a customer client instance to use proxy (getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner'), he use the grant type authorization_code
			 * If module is the proxy instance (getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') =='proxy'), we use grant type client_credentials but we may use both so we add the option
			 */

			/* This option seems useless, see previous comment
			if (getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') == 'proxy') {
				$item = $formSetup->newItem($prefix.'GRANT_TYPE')->setAsSelect(array(
					'client_credentials' => $langs->trans('EINVOICING_SUPERPDP_GRANT_CLIENT_CREDENTIALS'),
					'authorization_code' => $langs->trans('EINVOICING_SUPERPDP_GRANT_AUTHORIZATION_CODE'),
				));

				$item->nameText = $langs->trans('EINVOICING_SUPERPDP_GRANT_TYPE');
				$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_GRANT_TYPE_HELP');
				$item->defaultFieldValue = 'client_credentials';
				$item->cssClass = 'minwidth500';
			}
			*/

			// Username
			$item = $formSetup->newItem($prefix.'CLIENT_ID'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
			$item->nameText = $langs->trans('EINVOICING_CLIENT_ID');
			$item->cssClass = 'minwidth500';
			$item->fieldAttr['autocomplete'] = "new-password";

			// Password
			$item = $formSetup->newItem($prefix.'CLIENT_SECRET'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
			if (method_exists($item, 'setAsGenericPassword')) {
				$item->setAsGenericPassword();
			} else {
				// Dolibarr 18/19 fallback: setAsGenericPassword() does not exist yet.
				// Force a masked password input so the secret is not displayed in clear text.
				$item->fieldAttr['type'] = 'password';
			}
			$item->fieldAttr['autocomplete'] = "new-password";
			$item->nameText = $langs->trans('EINVOICING_CLIENT_SECRET');
			$item->cssClass = 'minwidth500';
			$this->storeThisFieldEncrypted($item);

			// Authorization Code specific settings
			// We suggest all these options if we are on the proxy.
			if (getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') == 'proxy' && preg_match('/ViaPartner/', getDolGlobalString('EINVOICING_PDP'))) {
				// Redirect URI to register in the SuperPDP interface (must match exactly)
				$urlforredirecturiinproxymode = dol_buildpath('einvoicing/public/proxy_oauthcallback.php', 3);

				$item = $formSetup->newItem($prefix.'REDIRECT_URI_INFO');
				$item->nameText = $langs->trans('EINVOICING_SUPERPDP_REDIRECT_URI');
				$item->fieldOverride = '<span class="opacitymedium">'.dol_escape_htmltag($urlforredirecturiinproxymode).'</span>';
				$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_REDIRECT_URI_HELP');
				$item->cssClass = 'minwidth500';

				// Directory registration UI behaviour during onboarding
				$item = $formSetup->newItem($prefix.'SEND_AND_RECEIVE')->setAsSelect(array(
					'any' => 'any', 'send' => 'send', 'receive' => 'receive',
				));
				$item->nameText = $langs->trans('EINVOICING_SUPERPDP_SEND_AND_RECEIVE');
				$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_SEND_AND_RECEIVE_HELP');
				$item->defaultFieldValue = 'any';
				$item->cssClass = 'minwidth500';

				$item = $formSetup->newItem($prefix.'ONLY_FUTURE')->setAsYesNo();
				$item->nameText = $langs->trans('EINVOICING_SUPERPDP_ONLY_FUTURE');
				$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_ONLY_FUTURE_HELP');
				$item->defaultFieldValue = '0';
				$item->cssClass = 'minwidth500';

				$item = $formSetup->newItem($prefix.'ONLY_DOMAIN');
				$item->nameText = $langs->trans('EINVOICING_SUPERPDP_ONLY_DOMAIN');
				$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_ONLY_DOMAIN_HELP');
				$item->defaultFieldValue = '';
				$item->cssClass = 'minwidth500';

				$item = $formSetup->newItem($prefix.'DIRECTORY_ENTRY_IDENTIFIER');
				$item->nameText = $langs->trans('EINVOICING_SUPERPDP_DIRECTORY_ENTRY_IDENTIFIER');
				$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_DIRECTORY_ENTRY_IDENTIFIER_HELP');
				$item->cssClass = 'minwidth500';
			}
		}

		// EU PROXY: one switch, not a free URL field. The proxy serves the same paths as the API, so only the
		// host changes, and a free field would let the client secret and the tokens be sent to any host.
		// Not prefixed: it says where this server is, whichever SuperPDP mode is used (own account, via partner or proxy instance).
		$item = $formSetup->newItem('EINVOICING_SUPERPDP_EUPROXY')->setAsYesNo();
		$item->nameText = $langs->trans('EINVOICING_SUPERPDP_EUPROXY');
		$item->helpText = $langs->transnoentities('EINVOICING_SUPERPDP_EUPROXY_HELP', self::API_HOST, self::EUPROXY_HOST);
		$item->defaultFieldValue = '0';
		$item->cssClass = 'minwidth500';

		// API_KEY
		//$item = $formSetup->newItem($prefix . 'API_KEY'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''));
		//$item->cssClass = 'minwidth500';

		// Token
		if (getDolGlobalString('EINVOICING_PDP') != 'SUPERPDPViaPartner' || getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') != 'proxy') {
			if ((getDolGlobalString('EINVOICING_PDP') == 'SUPERPDP' || getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner')) {	// When we are on a proxy server, no token need to be generated here.
				$texttoshow = '';
				$urltogeneratetoken = '';
				if (getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner' && getDolGlobalString("EINVOICING_SUPERPDP_VIAPARTNER")) {
					$texttoshow = $langs->trans('ConnectTo').' ('.$langs->trans('generateAccessToken') . ' via ' . getDolGlobalString("EINVOICING_SUPERPDP_VIAPARTNER").')';
					$urltogeneratetoken = getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER_OAUTH_URL');
					// $urltogeneratetoken .= '?state=none&response_type=code&redirect_uri=' . urlencode(dol_buildpath('/einvoicing/admin/setup.php', 2));
					$query = [
						'state' => 'none',
						'response_type' => 'code',
						'redirect_uri' => dol_buildpath('/einvoicing/admin/setup.php', 2)
					];
					// Company prefill (number + scheme are an indissociable pair). Sandbox scheme off-live,
					// otherwise fr_siren / be_numero_entreprise by country.
					if (!empty($mysoc->idprof1)) {
						$companyscheme = '';
						if (!getDolGlobalInt('EINVOICING_LIVE')) {
							$companyscheme = 'sandbox';
						} elseif ($mysoc->country_code == 'FR') {
							$companyscheme = 'fr_siren';
						} elseif ($mysoc->country_code == 'BE') {
							$companyscheme = 'be_numero_entreprise';
						}
						if ($companyscheme) {
							$query += [
								'superpdp_company_number' => removeAllSpaces($mysoc->idprof1), // The number (idprof1) must be valid, otherwise onboarding will fail.
								'superpdp_company_number_scheme' => $companyscheme,
							];
						}
					}
					$urltogeneratetoken .= '?' . http_build_query($query);
				} elseif (getDolGlobalString($prefix . 'CLIENT_ID'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : '')) && getDolGlobalString($prefix . 'CLIENT_SECRET'.(getDolGlobalInt('EINVOICING_LIVE') ? '_PROD' : ''))) {
					if (getDolGlobalString($prefix . 'GRANT_TYPE') == 'authorization_code') {
						// OAuth 2.1 Authorization Code: redirect the user to SuperPDP's authorize endpoint.
						$texttoshow = $langs->trans('ConnectTo').' ('.$langs->trans('EINVOICING_SUPERPDP_GRANT_AUTHORIZATION_CODE').')';
						$urltogeneratetoken = $this->getAuthorizationCodeUrl();
					} else {
						$texttoshow = $langs->trans('ConnectTo').' ('.$langs->trans('generateAccessToken').')';
						$urltogeneratetoken = $_SERVER["PHP_SELF"] . "?action=set" . $prefix . "TOKEN&token=" . newToken();
					}
				}

				if ($urltogeneratetoken && (getDolGlobalString('EINVOICING_PDP') != 'SUPERPDPViaPartner' || !empty($tokenData['token']))) {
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
			}

			if (getDolGlobalString('EINVOICING_PDP') != 'SUPERPDPViaPartner' || getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') != 'proxy') {	// When we are on a proxy server, no token need to be generated here.
				if (!empty($tokenData['token'])) {
					// Actions
					$item = $formSetup->newItem($prefix . 'ACTIONS');
					$item->nameText = "&nbsp;";

					$item->fieldOverride .= '<a class="reposition" href="' . $_SERVER["PHP_SELF"] . "?action=call" . $prefix . "HEALTHCHECK&token=" . newToken() . '"><i class="fa fa-heartbeat pictofixedwidth centerimp"></i>' . $langs->trans('testConnection') . ' (Healthcheck)</a>';
					$item->fieldOverride .= ' - <a class="reposition" href="' . $_SERVER["PHP_SELF"] . "?action=call" . $prefix . "REMOTEINFO&token=" . newToken() . '"><i class="fa fa-info-circle pictofixedwidth centerimp"></i>' . $langs->trans('showRemoteInfo') . '</a><br>';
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
							$item->fieldOverride .= ' - <a class="reposition" href="https://www.superpdp.tech/outils/info-annuaire/?query='.urlencode($idtocheck).'&mode=fr&env=production" target="_blank">' . $langs->trans('SuperPDPAnnuary') . '</a>';
						} else {
							$item->fieldOverride .= ': <a class="reposition" href="https://www.superpdp.tech/outils/info-annuaire/?query='.urlencode($idtocheck).'&mode=fr&env=sandbox" target="_blank">' . $langs->trans('SuperPDPAnnuary') . '</a>';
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
			if (empty($this->config['client_id'])) {
				$langs->loadLangs(array("main", "oauth"));
				$error[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('EINVOICING_CLIENT_ID'));
			}
			if (empty($this->config['client_secret'])) {
				$langs->loadLangs(array("main", "oauth"));
				$error[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('EINVOICING_CLIENT_SECRET'));
			}
		} elseif ($mode == 1) {  // @phan-suppress-current-line PhanPluginEmptyStatementIf
			// Not used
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

		$providerconfig = $this->getConf();

		$param = array(
			'grant_type' => "client_credentials",
			'client_id' => $providerconfig['client_id'],
			'client_secret' => $providerconfig['client_secret']
		);
		$paramstring = http_build_query($param);

		$extraHeaders = array(
			'Content-Type' => 'application/x-www-form-urlencoded'
		);

		$response = $this->callApi("token", "POST", $paramstring, $extraHeaders, 'get_access_token');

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
		// OAuth 2.1: when a refresh_token is available (Authorization Code grant), renew the access token
		// with grant_type=refresh_token instead of re-authenticating from scratch. A full re-auth opens a
		// new session on the PA each time, whereas refreshing does not. The refresh token is rotated on each
		// use, so we must persist the new one returned by the server.
		if (!empty($this->tokenData['refresh_token'])) { // Refresh token is available only for Authorization Code grant, not for Client Credentials grant.
			// Serialize concurrent refreshes for this service (cron, page loads, several browser tabs, ...):
			// a refresh_token is single-use, so two requests racing on the same one would have the PA accept
			// one and reject the other - and some providers revoke the whole token family on that reuse,
			// taking the token the winning request just obtained down with it. See acquireRefreshLock().
			$lockacquired = $this->acquireRefreshLock();
			if ($lockacquired) {
				// Another process may have refreshed (and rotated the refresh_token) while we waited for the lock.
				$this->tokenData = $this->fetchOAuthTokenDB(getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));
				if (!$this->isTokenExpired()) {
					$this->releaseRefreshLock();
					return $this->tokenData['token'];
				}
			}

			try {
				$providerconfig = $this->getConf();

				// "Via partner" (grey-label) client: it holds no client_secret, so it cannot run the
				// refresh_token grant against the PA directly. Route the refresh through the operator's
				// proxy, which holds the secret and performs the grant on our behalf, then returns the
				// rotated tokens. Mirrors the delegated enrolment flow (proxy_oauthcallback.php).
				$proxyurl = getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER_OAUTH_URL');
				if (getDolGlobalString('EINVOICING_PDP') == 'SUPERPDPViaPartner'
					&& getDolGlobalString('EINVOICING_SUPERPDP_VIAPARTNER') != 'proxy'
					&& !empty($proxyurl)) {
					require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';

					$param = array(
						'action'        => 'refresh',
						'grant_type'    => 'refresh_token',
						'refresh_token' => $this->tokenData['refresh_token'],
					);

					// Allow HTTP and local URLs for testing only if the configuration allows it. Otherwise, only HTTPS is allowed.
					$allowedprotocols = array('https');
					$allowlocalurl = 0;
					if (!empty(getDolGlobalInt('EINVOICING_ALLOW_LOCAL_URL'))) {
						$allowlocalurl = 2;
						$allowedprotocols[] = 'http';
					}
					$resultget = getURLContent($proxyurl, 'POST', http_build_query($param), 1, array('Content-Type: application/x-www-form-urlencoded'), $allowedprotocols, $allowlocalurl);

					$httpcode = empty($resultget['http_code']) ? 0 : $resultget['http_code'];
					if (empty($resultget['curl_error_no']) && $httpcode == 200) {
						$body = json_decode($resultget['content'], true);
						if (is_array($body) && !empty($body['access_token']) && isset($body['expires_in'])) {
							$this->saveOAuthTokenDB($body['access_token'], $body['refresh_token'] ?? $this->tokenData['refresh_token'], $body['expires_in']);
							$this->tokenData = $this->fetchOAuthTokenDB(getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));
							return $body['access_token'];
						}
					}
					// Proxy refresh failed: a via-partner client has no secret to fall back on, so we stop here.
					// The proxy relays the PA's raw error body (e.g. invalid_grant when the refresh_token was
					// already rotated away), which curl_error_msg alone does not capture on a clean HTTP error.
					dol_syslog(__METHOD__." refresh via partner proxy failed http_code=".$httpcode . " error=".$resultget['curl_error_msg'] . " response=".dol_trunc((string) ($resultget['content'] ?? ''), 500), LOG_WARNING, 0, "_einvoicing");
					// Return a generic error message to avoid leaking the proxy URL in the logs.
					setEventMessages('FailedToRetrieveAccessToken', null, 'errors');
					$this->errors[] = 'FailedToRetrieveAccessToken';
					return null;
				}

				$param = array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $this->tokenData['refresh_token'],
					'client_id'     => $providerconfig['client_id'],
					'client_secret' => $providerconfig['client_secret'],
				);
				$paramstring = http_build_query($param);
				$extraHeaders = array('Content-Type' => 'application/x-www-form-urlencoded');

				$response = $this->callApi("token", "POST", $paramstring, $extraHeaders, 'refresh_access_token');
				$status_code = $response['status_code'] ?? 0;
				$body = $response['response'] ?? null;

				if ($status_code == 200 && is_array($body) && isset($body['access_token']) && isset($body['expires_in'])) {
					// Persist the rotated refresh_token (keep the previous one if the server did not rotate it).
					$this->saveOAuthTokenDB($body['access_token'], $body['refresh_token'] ?? $this->tokenData['refresh_token'], $body['expires_in']);
					$this->tokenData = $this->fetchOAuthTokenDB(getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));
					return $body['access_token'];
				}
				// Refresh failed (refresh token expired or already rotated away): fall through to a full re-auth.
			} finally {
				if ($lockacquired) {
					$this->releaseRefreshLock();
				}
			}
		}

		// No refresh token (e.g. Client Credentials grant, which issues none) or refresh failed: re-authenticate.
		return $this->getAccessToken();
	}

	/**
	 * Point the SuperPDP API URLs of a provider configuration at EU PROXY.
	 *
	 * Only the host of the API URLs changes, paths are kept. Any other entry (provider_url, credentials...)
	 * is left as it is.
	 *
	 * @param	array<string,mixed>	$config		Provider configuration, as built by the constructor
	 * @return	array<string,mixed>				The same configuration, its API URLs on EU PROXY
	 */
	public static function applyEuProxy($config)
	{
		$urlkeys = array('prod_auth_url', 'test_auth_url', 'prod_api_url', 'test_api_url', 'ap_api_url', 'prod_afnor_directory_url', 'test_afnor_directory_url');
		foreach ($urlkeys as $key) {
			if (!empty($config[$key]) && is_string($config[$key])) {
				$config[$key] = str_replace('://'.self::API_HOST.'/', '://'.self::EUPROXY_HOST.'/', $config[$key]);
			}
		}

		return $config;
	}

	/**
	 * Build the OAuth 2.1 Authorization Code authorize URL (delegated authorization / onboarding).
	 *
	 * Generates and stores an anti-CSRF state in the session, then returns the SuperPDP authorize URL with
	 * the client_id, redirect_uri and optional prefill parameters (company number, login hint, directory
	 * options). No PKCE: SuperPDP's reference example uses a random state and a confidential client.
	 *
	 * @return string 	Authorize URL to redirect the user to (empty string if client_id is missing)
	 */
	public function getAuthorizationCodeUrl()
	{
		global $user, $mysoc;

		$providerconfig = $this->getConf();
		if (empty($providerconfig['client_id'])) {
			return '';
		}

		$authbase = $providerconfig['live'] ? $providerconfig['prod_auth_url'] : $providerconfig['test_auth_url'];

		// Anti-CSRF state, stored in session and verified on the callback.
		$state = bin2hex(random_bytes(16));
		$_SESSION['einvoicing_superpdp_oauth_state'] = $state;

		// SuperPDP: scopes must be left empty — the parameter is OMITTED, not sent as scope='' (which the
		// authorize endpoint rejects with invalid_request, like the reference golang.org/x/oauth2 example).
		$query = array(
			'response_type' => 'code',
			'client_id'     => $providerconfig['client_id'],
			'redirect_uri'  => $this->callbackurl,
			'state'         => $state,
		);

		if ($mysoc->email) {
			$query['login_hint'] = $mysoc->email;
		} elseif (!empty($user->email)) {
			$query['login_hint'] = $user->email;
		}

		// Company prefill (number + scheme are an indissociable pair). Sandbox scheme when not in live mode.
		$companyscheme = '';
		if (!empty($mysoc->idprof1)) {
			if (empty($providerconfig['live'])) {
				$companyscheme = 'sandbox';
			} elseif ($mysoc->country_code == 'FR') {
				$companyscheme = 'fr_siren';
			} elseif ($mysoc->country_code == 'BE') {
				$companyscheme = 'be_numero_entreprise';
			}
			if ($companyscheme) {
				$query['superpdp_company_number'] = removeAllSpaces($mysoc->idprof1); // The number (idprof1) must be valid, otherwise onboarding will fail.
				$query['superpdp_company_number_scheme'] = $companyscheme;
			}
		}

		// Optional directory options. directory_entry_identifier and only_future are fr_siren-specific
		// (per SuperPDP docs) — do not send them for the sandbox/be schemes.
		if (getDolGlobalString('EINVOICING_SUPERPDP_SEND_AND_RECEIVE')) {
			$query['superpdp_send_and_receive'] = getDolGlobalString('EINVOICING_SUPERPDP_SEND_AND_RECEIVE');
		}
		if ($companyscheme === 'fr_siren') {
			if (getDolGlobalString('EINVOICING_SUPERPDP_DIRECTORY_ENTRY_IDENTIFIER')) {
				// TODO The EINVOICING_SUPERPDP_DIRECTORY_ENTRY_IDENTIFIER should be a prefix only
				// and superpdp_directory_entry_identifier should be removeAllSpaces($mysoc->idprof1).'_'.getDolGlobalString('EINVOICING_SUPERPDP_DIRECTORY_ENTRY_IDENTIFIER');
				// or it should be a param on the end client side, not on proxy ?
				$query['superpdp_directory_entry_identifier'] = getDolGlobalString('EINVOICING_SUPERPDP_DIRECTORY_ENTRY_IDENTIFIER');
			}
			if (getDolGlobalInt('EINVOICING_SUPERPDP_ONLY_FUTURE')) {
				$query['superpdp_only_future'] = 'true';
			}
		}

		return $authbase . 'authorize?' . http_build_query($query);
	}

	/**
	 * Exchange an OAuth 2.1 authorization code for an access token + refresh token, and store them.
	 *
	 * @param 	string 			$code 	Authorization code received on the redirect callback
	 * @return 	string|null 			Access token on success, null on failure (errors filled)
	 */
	public function exchangeAuthorizationCode($code)
	{
		global $langs;

		$providerconfig = $this->getConf();

		$param = array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => $this->callbackurl,
			'client_id'     => $providerconfig['client_id'],
			'client_secret' => $providerconfig['client_secret'],
		);
		$paramstring = http_build_query($param);
		$extraHeaders = array('Content-Type' => 'application/x-www-form-urlencoded');

		$response = $this->callApi("token", "POST", $paramstring, $extraHeaders, 'authorization_code');
		$status_code = $response['status_code'] ?? 0;
		$body = $response['response'] ?? null;

		if ($status_code == 200 && is_array($body) && isset($body['access_token']) && isset($body['expires_in'])) {
			$this->saveOAuthTokenDB($body['access_token'], $body['refresh_token'] ?? '', $body['expires_in']);
			$this->tokenData = $this->fetchOAuthTokenDB(getDolGlobalInt("EINVOICING_MULTICOMPANY_USE_MASTER_SETUP"));
			return $body['access_token'];
		}

		$this->errors[] = $langs->trans("FailedToRetrieveAccessToken");
		return null;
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
	 * Retrieve information about the current OAuth2 session/company from SuperPDP.
	 *
	 * @return array{status_code:int,response:null|string|array<string,mixed>,call_id:null|string}
	 */
	private function getRemoteSessionInfo()
	{
		// TODO ADD Session info (Email, company name, siren, address(0225)...)
		return $this->callApi('oauth2_sessions/me', 'GET', false, [], 'get_remote_session_info');
	}

	/**
	 * Check the status of the "ppf" entry in the SuperPDP directory (PPF network registration).
	 * That can be used to determine if the company is registered and if the registration is valid.
	 *
	 * @return array{status_code:int,response:null|string|array<string,mixed>,call_id:null|string,ppf_identifier:string,ppf_status:string|null,ppf_effective_date:string,ppf_message:string,ppf_error:bool,listof_ppf_entries:string,ppf_expected_identifier:string,ppf_identifier_registered:bool,listof_other_ppf_identifiers:string,listof_peppol_identifiers:string,company:array<string,mixed>}
	 */
	private function checkDirectoryStatus()
	{
		$result = $this->callApi('directory_entries', 'GET', false, [], 'check_directory_status');

		$entries = is_array($result['response']) ? ($result['response']['data'] ?? []) : [];

		// A company can hold several PPF entries at once (one per document family - '<siren>_Invoice',
		// '<siren>_Status' - beside the bare identifier), and the API returns them by creation date. The
		// entry to report is the one the module signs its invoices with, not the oldest one.
		$einvoicingtmp = new EInvoicing($this->db);
		$expectedidentifier = $einvoicingtmp->getSellerCommunicationURI(0);

		$ppfEntry = null;
		$firstPpfEntry = null;
		$company = array();
		$ppfidentifiers = array();
		$peppolidentifiers = array();

		$listofentries = '';
		foreach ($entries as $entry) {
			if (empty($company) && !empty($entry['company']) && is_array($entry['company'])) {
				$company = $entry['company'];		// Every entry of the account carries the same company block
			}
			if (($entry['directory'] ?? null) === 'peppol') {
				$peppolidentifiers[] = $entry['identifier'] ?? '';
				continue;
			}
			if (($entry['directory'] ?? null) === 'ppf') {		// Entry in PPF directory, not a peppol directory entry
				if (is_null($firstPpfEntry)) {
					$firstPpfEntry = $entry;
				}
				$ppfidentifiers[] = $entry['identifier'] ?? '';
				if (!empty($expectedidentifier) && strcasecmp((string) ($entry['identifier'] ?? ''), $expectedidentifier) == 0) {
					$ppfEntry = $entry;		// The address we send with
				}
				if (!empty($listofentries)) {
					$listofentries .= "<br>\n";
				}
				$listofentries .= $entry['identifier'] ?? 'No identifier';
				$listofentries .= '-' . ($entry['company']['formal_name'] ?? 'No formal name');
				$listofentries .= '-' . ($entry['effective_date'] ?? '');
				$listofentries .= '-' . ($entry['status'] ?? '');
			}
		}

		// Reported apart from 'ppf_identifier': the address the invoices carry has no directory entry, so
		// the platform will refuse them, even though the company does have other entries.
		$result['ppf_expected_identifier'] = $expectedidentifier;
		$result['ppf_identifier_registered'] = !is_null($ppfEntry);

		if (is_null($ppfEntry)) {
			$ppfEntry = $firstPpfEntry;		// Nothing matches: fall back on the first entry so the company is still described
		}

		$result['ppf_identifier'] = (string) ($ppfEntry['identifier'] ?? '');
		$result['ppf_status'] = isset($ppfEntry['status']) ? (string) $ppfEntry['status'] : null;
		$result['ppf_effective_date'] = (string) ($ppfEntry['effective_date'] ?? '');
		$result['ppf_message'] = (string) ($ppfEntry['status_message'] ?? '');

		$result['company'] = (array) $company;
		$result['listof_other_ppf_identifiers'] = implode(', ', array_diff(array_filter($ppfidentifiers), array($result['ppf_identifier'])));
		$result['listof_peppol_identifiers'] = implode(', ', array_filter($peppolidentifiers));
		$result['listof_ppf_entries'] = $listofentries;
		$result['ppf_error'] = ($result['ppf_status'] === 'error');

		return $result;
	}


	/**
	 * Translate a SuperPDP KYC/KYB verification status enum value into a short, human-readable label.
	 *
	 * @param  string|null 	$status 	'verified', 'needs_review', 'failed' or 'not_verified'
	 * @return string
	 */
	private function formatKycStatus($status)
	{
		global $langs;

		switch ($status) {
			case 'verified':
				return $langs->transnoentitiesnoconv('KYCStatusVerified');
			case 'needs_review':
				return $langs->transnoentitiesnoconv('KYCStatusPending');
			case 'failed':
				return $langs->transnoentitiesnoconv('KYCStatusFailed');
			case 'not_verified':
				return $langs->transnoentitiesnoconv('KYCStatusNotVerified');
			default:
				return (string) $status;
		}
	}

	/**
	 * Retrieve and format remote account/company information from the provider and peppol directory, if available,
	 * for display to the user.
	 *
	 * @return array{status_code:int,message:string}
	 */
	public function getRemoteInfo()
	{
		global $langs, $mysoc;

		// Check KYC status
		$session = $this->getRemoteSessionInfo();	// Call the oauth2_sessions/me endpoint

		$lines = array();
		if ($session['status_code'] == 200 && is_array($session['response'])) {
			$lines[] = $langs->trans(
				'RemoteInfoCompanyVerification',
				$this->name,
				$this->formatKycStatus($session['response']['company_verification_status'] ?? null)
			);
			if (isset($session['response']['user_identity_verification_status'])) {		// Sometimes this is empty
				$lines[] = $langs->trans('RemoteInfoUserVerification', $this->name, $this->formatKycStatus($session['response']['user_identity_verification_status'] ?? null));
			}
		} else {
			$lines[] = $langs->trans('RemoteInfoSessionError') . ' (HTTP ' . ($session['status_code'] ?? 'N/A') . ')';
		}
		$lines[] = "";

		// Check AP using SuperPDP api
		$directory = $this->checkDirectoryStatus();

		if ($directory['status_code'] == 200) {
			$paName = (!$directory['ppf_error'] && $directory['ppf_status'] !== null) ? 'SuperPDP' : $langs->transnoentitiesnoconv('RemoteInfoPAUndetermined');

			if (empty($directory['ppf_identifier'])) {
				$lines[] = $langs->trans('RemoteInfoPPFNoEntry', 'SuperPDP', $paName);
			} else {
				if ($directory['ppf_status'] !== 'error') {
					$lines[] = $langs->trans('RemoteInfoPPFDetection', 'SuperPDP', $paName) . ' <span class="smallimp">['. $directory['ppf_identifier'] . ' - ' . $langs->trans('RemoteInfoPPFStatusDetail', $directory['ppf_status']) . ' - ' . ($directory['ppf_status'] === 'error' ? $directory['ppf_message'] : $directory['ppf_effective_date']).']</span>';
				} else {
					//$form = new Form($this->db);
					//$s = $form->textwithpicto('', $langs->trans("Message").': '.$directory['ppf_identifier'] . ' - ' . $langs->trans('RemoteInfoPPFStatusDetail', $directory['ppf_status']) . ' - ' . $directory['ppf_message']);
					//$lines[] = $langs->trans('RemoteInfoPPFDetection', 'SuperPDP', $paName).' '.$s;
					$lines[] = $langs->trans('RemoteInfoPPFDetection', 'SuperPDP', $paName);
					$lines[] = '<span class="smallimp">'. $langs->trans("EInvMessage").': '.$directory['ppf_identifier'] . ' - ' . $langs->trans('RemoteInfoPPFStatusDetail', $directory['ppf_status']) . ' - ' . $directory['ppf_message'].']</span>';
				}
			}
			if (!empty($directory['listof_other_ppf_identifiers'])) {
				$lines[] = $langs->trans('RemoteInfoOtherPPFEntries', $directory['listof_other_ppf_identifiers']);
			}
			if (!empty($directory['listof_peppol_identifiers'])) {
				$lines[] = $langs->trans('RemoteInfoPeppolEntries', $directory['listof_peppol_identifiers']);
			}

			$lines[] = "";

			// The address the invoices are signed with must have a directory entry, otherwise the platform
			// answers "unknown address". Reported only when the company does have entries: when it has none,
			// RemoteInfoPPFNoEntry above already says it, and saying it twice helps nobody.
			if (!empty($directory['ppf_identifier']) && empty($directory['ppf_identifier_registered'])) {
				$lines[] = '<b>' . $langs->trans('RemoteInfoRoutingIdentifierNotRegistered', $directory['ppf_expected_identifier'], 'SuperPDP') . '</b>';
				$directory['ppf_error'] = true;

				$lines[] = "";
			}

			// Identity held by the Access Point for the company. Not available anywhere else: the session
			// endpoint only returns the verification statuses.
			$company = $directory['company'];
			if (!empty($company)) {
				$remotename = (string) ($company['formal_name'] ?? '');
				$remotenumber = (string) ($company['number'] ?? '');
				$remoteaddress = trim(($company['address'] ?? '') . ' ' . ($company['postcode'] ?? '') . ' ' . ($company['city'] ?? '') . ' ' . ($company['country'] ?? ''));
				$localaddress = trim($mysoc->address . ' ' . $mysoc->zip . ' ' . $mysoc->town . ' ' . $mysoc->country_code);
				$localnumber = idprof($mysoc);

				$lines[] = $langs->trans('RemoteInfoCompanyIdentity', 'SuperPDP', $remotename . ' - ' . ($company['number_scheme'] ?? '') . ' ' . $remotenumber);
				$lines[] = $langs->trans('RemoteInfoCompanyAddress', 'SuperPDP', $remoteaddress);

				// A company number differing from the one of the invoices is refused at sending time
				// ("the seller is not the company of the session"), so it is worth more than a note.
				if ($remotenumber !== '' && $localnumber !== '' && strcasecmp($remotenumber, $localnumber) != 0) {
					$lines[] = '<b>' . $langs->trans('RemoteInfoNumberMismatch', 'SuperPDP', $remotenumber, $localnumber) . '</b>';
					$directory['ppf_error'] = true;
				}
				if ($remotename !== '' && $mysoc->name !== '' && strcasecmp($remotename, (string) $mysoc->name) != 0) {
					$lines[] = '<span class="smallimp">'.$langs->trans('RemoteInfoNameMismatch', 'SuperPDP', $remotename, $mysoc->name).'</span>';
				}
				if ($remoteaddress !== '' && $localaddress !== '' && strcasecmp(preg_replace('/[^a-z0-9]/i', '', $remoteaddress), preg_replace('/[^a-z0-9]/i', '', $localaddress)) != 0) {
					$lines[] = '<span class="smallimp">'.$langs->trans('RemoteInfoAddressMismatch', 'SuperPDP', $remoteaddress, $localaddress).'</span>';
				}
			}
		} else {
			$lines[] = $langs->trans('RemoteInfoDirectoryError') . ' (HTTP ' . ($directory['status_code'] ?? 'N/A') . ')';
		}
		$lines[] = "";

		// Show registered PA for your company (Peppol directory)
		$tokenData = $this->getTokenData();
		if (!empty($tokenData['token']) && !empty($mysoc->country_code) && $mysoc->country_code === 'FR' && !empty($mysoc->idprof1)) {
			$peppolPA = (new EInvoicing($this->db))->getPeppolAccessPointBySiren($mysoc->idprof1);
			$detectedPA = (!empty($peppolPA['exists']) && !empty($peppolPA['pa_label'])) ? $peppolPA['pa_label'] : '';

			if (empty($detectedPA)) {
				$lines[] = $langs->trans('RemoteInfoPeppolPAUnknown');
			} else {
				$lines[] = $langs->trans('RemoteInfoPeppolPAMismatch', $detectedPA);
				if (strcasecmp($detectedPA, 'SuperPDP') !== 0) {	// If not SuperPDP, show a warning
					$msg = '<span class="smallimp">'.$langs->trans('RemoteInfoPeppolPAMismatchCheck', $detectedPA);
					if (!empty($directory['ppf_identifier'])) {
						$msg .= ' <b>'.$langs->trans('RemoteInfoPeppolPAMismatchRequestPortability', 'SuperPDP').'</b>';
					}
					$msg .= '</span>';
					$lines[] = $msg;

					$directory['ppf_error'] = true;
				}
			}
		}

		// Return
		$ok = ($session['status_code'] == 200 && $directory['status_code'] == 200 && !$directory['ppf_error']);

		return array(
			'status_code' => $ok ? 200 : 400,
			'message' => implode('<br>', $lines).' <!-- listof_ppf_entries: '.$directory['listof_ppf_entries'].' -->',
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

		if (empty($filePath) || !is_string($filePath)) {
			return array('res' => -1, 'message' => 'Invalid file path provided for validation');
		}

		if (!file_exists($filePath)) {
			return array('res' => -1, 'message' => "E-invoice file not found: " . $filePath);
		}

		$mimeType = mime_content_type($filePath) ?: 'application/octet-stream';

		$params = [
			'file' => new CURLFile($filePath, $mimeType, basename($filePath)),
		];

		// Extra headers
		$extraHeaders = [
			'Content-Type' => 'multipart/form-data'
		];

		$response = $this->callApi("validation_reports", "POSTALREADYFORMATED", $params, $extraHeaders, 'precheck_invoice');

		if (empty($response) || !isset($response['response']['data']['0'])) {
			return array('res' => -1, 'message' => 'Invalid response from validation service');
		}

		$report = $response['response']['data']['0'] ?? null;
		$isValid = !empty($report['is_valid']);

		$report_details = [];
		if (!empty($report['error'])) {
			$report_details['error'] = $report['error'];
		}
		if (!empty($report['subreports'])) {
			$report_details['subreports'] = $report['subreports'];
		}

		// Save the validation report and status
		$einvoicing = new EInvoicing($this->db);
		$einvoicing->insertOrUpdateExtLink($idinvoice, 'facture', '', 0, '', '', null, ($isValid ? 'passed' : 'failed'), json_encode($report_details));

		return array(
			'res'     => $isValid ? 1 : -1,
			'message' => ''
		);
	}

	/**
	 * Send an electronic invoice.
	 *
	 * This function send an invoice to PDP
	 *
	 * @param	Facture		$object 	Invoice object
	 * @return 	false|string|array{res:int<-1,-1>,message:string}	flowId if the invoice was successfully sent, false otherwise.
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
			 * PDP validation may take some time, so we initially set the status to "Sent", then make an additional call
			 * to retrieve the acknowledgment information: if the validation is successful we update the status to
			 * "Sent (awaiting acknowledgment)", if it fails we set the status to "Error".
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
		/*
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

		// The OAuth token endpoint lives on the auth base (/oauth2/), not the Flow API base. This applies to
		// every token grant: client_credentials, authorization_code and refresh_token.
		$url = $this->getApiUrl(($resource == 'token' || $callType == 'get_access_token') ? 'auth' : 'api') . $resource;
		if ($resource == 'validation_reports' || strpos($resource, 'french_directory') === 0 || strpos($resource, 'oauth2_sessions') === 0 || strpos($resource, 'directory_entries') === 0) {
			// validation_reports, the French directory lookup, the oauth2 session info and the directory
			// entries listing all live on the AP API base (v1.beta).
			$url = $this->getApiUrl('ap_api') . $resource;
		}
		if (strpos($resource, 'afnor-directory/') === 0) {
			// Standardized AFNOR Directory Service (XP Z12-013) lives on its own base. The 'afnor-directory/'
			// prefix is only a routing marker and is stripped before appending the real resource path.
			$url = $this->getApiUrl('afnor_directory') . substr($resource, strlen('afnor-directory/'));
		}

		$httpheader = array();
		if (!isset($extraHeaders['Content-Type'])) {
			$httpheader[] = 'Content-Type: application/json';
			$httpheader[] = 'Accept: application/json';
		}

		foreach ($extraHeaders as $key => $value) {
			$httpheader[] = $key . ': ' . $value;
		}

		// check or get access token
		if ($resource != 'token') {
			if (!empty($this->tokenData['token'])) {
				if ($this->isTokenExpired()) {
					$this->refreshAccessToken(); // This will fill again $this->tokenData['token'] and save it in database
				}
			} else {
				$this->getAccessToken(); // This will fill again $this->tokenData['token'] and save it in database
			}
		}

		// Add Authorization header if we have a token
		if (!empty($this->tokenData['token']) && $resource != 'token') {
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
	 * Check whether a recipient (SIREN) is routable, preferring the standardized AFNOR Directory
	 * Service (XP Z12-013) handled by the parent, and falling back to the SuperPDP specific
	 * french_directory endpoint only when the standardized lookup is not available.
	 *
	 * @param 	string 	$idprof1 				Recipient SIREN (idprof1)
	 * @param 	string 	$addressingidentifier 	Routing address the invoice is actually sent to (BT-49), empty to answer on any line of the SIREN
	 * @return 	array{status:string,reachable:int,entries:int,active:int,unknown:int,identifier:string,linestatus:string,platform:string,effectivedate:int,message:string,messageparam:string,httpcode:int}
	 */
	public function checkRecipientDirectory($idprof1, $addressingidentifier = '')
	{
		// Standardized AFNOR directory check first (works for any conformant Approved Platform).
		$result = parent::checkRecipientDirectory($idprof1, $addressingidentifier);
		if (in_array($result['status'], array('routable', 'inactive', 'absent', 'unknownaddress'), true)) {
			// The standardized answer carried the line status: it decides, and nothing else may
			// override it. This is what keeps the specific endpoint from re-introducing a wrong
			// positive on a line the annuaire reports as not open - or on a line other than the one
			// the invoice is addressed to, which the standardized answer just reported as undeclared.
			return $result;
		}
		if ($result['status'] === 'undetermined') {
			// Lines exist for that SIREN but the platform did not report their status, and it cannot be
			// asked for it. Its own directory endpoint does carry that information: use it to settle the
			// answer instead of leaving the user with a shrug.
			return $this->settleUndeterminedDirectory($idprof1, $result, $addressingidentifier);
		}

		// Standardized lookup unavailable or errored: fall back to the SuperPDP specific endpoint.
		// That answer is weaker (a boolean with no effective date, so it cannot conclude 'routable' on its
		// own) and it must say so: without the provenance, the non-conclusive badge reads as a verdict on
		// the recipient instead of a call that did not go through on this instance (issue #698).
		$legacy = $this->checkRecipientDirectoryLegacy($idprof1, $addressingidentifier);
		if ($legacy['status'] !== 'error') {
			// Only when the fallback itself answered: its own error message is what the caller must
			// display in that case, and overwriting it would hide the reason of the second failure.
			if ($result['status'] === 'error') {
				$legacy['message'] = 'EInvoicingDirectoryFallbackAfterError';
				$legacy['messageparam'] = (string) $result['httpcode'];
			} else {
				// 'unsupported': no standardized base for this configuration, so no call was even made
				// and there is no HTTP code to report.
				$legacy['message'] = 'EInvoicingDirectoryFallbackNoService';
			}
		}
		return $legacy;
	}

	/**
	 * Settle a standardized directory answer that came back without line statuses, using the SuperPDP
	 * specific french_directory endpoint as a tie-breaker.
	 *
	 * The line status cannot be requested ('directoryLineStatus' is not accepted in 'fields'). The
	 * specific endpoint carries a boolean that matches it (true for 'Enabled', false for 'Upcoming'), so
	 * it only settles a non-conclusive answer and never overrides a status given.
	 *
	 * @param 	string 	$idprof1 				Recipient SIREN (idprof1)
	 * @param 	array{status:string,reachable:int,entries:int,active:int,unknown:int,identifier:string,linestatus:string,platform:string,effectivedate:int,message:string,messageparam:string,httpcode:int} 	$result 	Non-conclusive result of the standardized check
	 * @param 	string 	$addressingidentifier 	Routing address the invoice is actually sent to (BT-49), empty to settle on any entry of the SIREN
	 * @return 	array{status:string,reachable:int,entries:int,active:int,unknown:int,identifier:string,linestatus:string,platform:string,effectivedate:int,message:string,messageparam:string,httpcode:int}
	 */
	private function settleUndeterminedDirectory($idprof1, $result, $addressingidentifier = '')
	{
		$legacy = $this->checkRecipientDirectoryLegacy($idprof1, $addressingidentifier);

		if ($legacy['status'] === 'unknownaddress') {
			// The specific endpoint knows this SIREN but not the address the invoice is sent to. It is
			// the weaker of the two answers, so it does not get to turn a non-conclusive standardized
			// answer into a negative verdict: the address stays undetermined, and the caller keeps
			// failing open on it.
			return $result;
		}

		if ($legacy['entries'] == 0 || $legacy['status'] === 'error') {
			// Nothing to settle with: the specific endpoint failed, or knows no entry for a SIREN the
			// standardized annuaire holds lines for. Keep the non-conclusive answer rather than
			// contradicting the standardized one.
			return $result;
		}

		// 'active' counts entries flagged as able to receive with an effective date already reached,
		// 'unknown' those flagged the same way with no date in the payload: both are entries this
		// platform reports as receiving, which is exactly the status the standardized answer dropped.
		if ($legacy['active'] > 0 || $legacy['unknown'] > 0) {
			$result['status'] = 'routable';
			$result['reachable'] = 1;
			if (!empty($legacy['identifier'])) {
				$result['identifier'] = $legacy['identifier'];
			}
		} else {
			$result['status'] = 'inactive';
			$result['reachable'] = 0;
			$result['linestatus'] = $legacy['linestatus'];
			$result['effectivedate'] = $legacy['effectivedate'];
		}
		// Provenance: this verdict does not come from the standardized answer displayed by the annuaire
		// consultation, so a user comparing the two must be able to tell where it comes from.
		$result['message'] = 'EInvoicingDirectoryStatusFromPlatform';

		return $result;
	}

	/**
	 * Legacy fallback: check the recipient reception address through the SuperPDP specific directory
	 * endpoint (GET french_directory/entries on the v1.beta base). Kept for platforms or environments
	 * where the standardized AFNOR Directory Service is not reachable.
	 *
	 * This endpoint only exposes a boolean 'is_active', which does not tell an open reception address from
	 * one merely declared with a future effective date: it cannot conclude 'routable' on its own.
	 *
	 * @param 	string 	$idprof1 				Recipient SIREN (idprof1)
	 * @param 	string 	$addressingidentifier 	Routing address the invoice is actually sent to (BT-49), empty to answer on any entry of the SIREN
	 * @return 	array{status:string,reachable:int,entries:int,active:int,unknown:int,identifier:string,linestatus:string,platform:string,effectivedate:int,message:string,messageparam:string,httpcode:int}
	 */
	private function checkRecipientDirectoryLegacy($idprof1, $addressingidentifier = '')
	{
		$result = array('status' => 'error', 'reachable' => -1, 'entries' => 0, 'active' => 0, 'unknown' => 0, 'identifier' => '', 'linestatus' => '', 'platform' => '', 'effectivedate' => 0, 'message' => '', 'messageparam' => '', 'httpcode' => 0);

		$siren = preg_replace('/[^0-9]/', '', (string) $idprof1);
		if ($siren === '') {
			$result['message'] = 'EInvoicingDirectoryNoSiren';
			return $result;
		}

		$resource = 'french_directory/entries?number=' . urlencode($siren);
		$response = $this->callApi($resource, 'GET', false, array(), 'precheck_directory');
		$result['httpcode'] = (int) (isset($response['status_code']) ? $response['status_code'] : 0);

		if ($result['httpcode'] != 200) {
			$result['message'] = isset($response['errorMessage']) ? $response['errorMessage'] : ('HTTP ' . $result['httpcode']);
			return $result;
		}

		$data = array();
		if (isset($response['response']['data']) && is_array($response['response']['data'])) {
			$data = $response['response']['data'];
		}
		$result['entries'] = count($data);

		if ($result['entries'] > 0 && ($wanted = self::normalizeAddressingIdentifier($addressingidentifier)) !== '') {
			// Same rule as the standardized lookup: answer about the address the invoice carries, not
			// about a sibling entry of the same SIREN. This endpoint qualifies its identifiers with the
			// scheme ('0225:<siren>'), which the normalization strips before comparing.
			$data = array_values(array_filter($data, function ($entry) use ($wanted) {
				return self::normalizeAddressingIdentifier(isset($entry['identifier']) ? $entry['identifier'] : '') === $wanted;
			}));
			if (empty($data)) {
				$result['status'] = 'unknownaddress';
				$result['reachable'] = 0;
				$result['identifier'] = $wanted;
				return $result;
			}
		}

		$upcoming = 0;
		$upcomingdate = 0;
		foreach ($data as $entry) {
			if (empty($entry['is_active'])) {
				continue;
			}
			// 'is_active' says the entry is declared, not that it can receive today: the annuaire also
			// holds addresses bound to a platform with a future effective date ('Upcoming' in the
			// standardized directory). When the entry carries such a date, honour it.
			$startdate = $this->getDirectoryEntryStartDate($entry);
			if (!empty($startdate) && $startdate > dol_now()) {
				$upcoming++;
				if (empty($upcomingdate) || $startdate < $upcomingdate) {
					$upcomingdate = $startdate;
				}
				continue;
			}
			if (empty($startdate)) {
				// No effective date at all in the payload: an open address and one that only opens later
				// are indistinguishable, so this entry cannot support a positive answer.
				$result['unknown']++;
				if ($result['identifier'] === '' && !empty($entry['identifier'])) {
					$result['identifier'] = (string) $entry['identifier'];
				}
				continue;
			}
			$result['active']++;
			if ($result['identifier'] === '' && !empty($entry['identifier'])) {
				$result['identifier'] = (string) $entry['identifier'];
			}
		}

		if ($result['entries'] == 0) {
			// Recipient not present in the directory at all.
			$result['status'] = 'absent';
			$result['reachable'] = 0;
		} elseif ($result['active'] > 0) {
			$result['status'] = 'routable';
			$result['reachable'] = 1;
		} elseif ($result['unknown'] > 0) {
			// Entries exist and are flagged active, but nothing in the payload dates them: stay
			// non-conclusive (the caller keeps failing open) instead of showing the recipient as
			// reachable, which is the one answer that let's a doomed transmission through.
			$result['status'] = 'undetermined';
			$result['reachable'] = -1;
			$result['message'] = 'EInvoicingDirectoryNoLineStatus';
		} elseif ($upcoming > 0) {
			// Declared, with an effective date still in the future: cannot receive yet.
			$result['status'] = 'inactive';
			$result['reachable'] = 0;
			$result['linestatus'] = 'Upcoming';
			$result['effectivedate'] = $upcomingdate;
		} else {
			// Present but no active routing line (reason NON_TRANSMISE): still cannot receive.
			$result['status'] = 'inactive';
			$result['reachable'] = 0;
		}

		return $result;
	}

	/**
	 * Read the effective date of a legacy french_directory entry, when the payload carries one.
	 *
	 * The endpoint is not covered by XP Z12-013 and its entries have been seen with only the boolean
	 * 'is_active', so the date is looked up under the names the SuperPDP payloads and the AFNOR
	 * vocabulary use for it. Nothing is guessed from the value alone: an unparsable or absent date
	 * returns 0, which the caller treats as "not datable" rather than as "open now".
	 *
	 * @param 	array<string,mixed> 	$entry 	One entry of the french_directory answer
	 * @return 	int 							Timestamp of the effective date, 0 if the entry has none
	 */
	private function getDirectoryEntryStartDate($entry)
	{
		$candidates = array('start_date', 'startDate', 'date_start', 'effective_date', 'effectiveDate', 'activation_date', 'activationDate', 'valid_from', 'validFrom');

		foreach ($candidates as $key) {
			if (empty($entry[$key]) || !is_string($entry[$key])) {
				continue;
			}
			$value = trim($entry[$key]);
			// The platform answers dates both ISO ('2026-08-07') and French ('07-08-2026', '07/08/2026'),
			// which are ambiguous for strtotime(), hence the explicit formats.
			foreach (array('Y-m-d', 'd-m-Y', 'd/m/Y') as $format) {
				$date = DateTime::createFromFormat($format . '|', $value, new DateTimeZone('UTC'));
				if ($date instanceof DateTime && $date->format($format) === $value) {
					return (int) $date->getTimestamp();
				}
			}
			// Timestamps with a time part or a timezone (ISO 8601) are left to the generic parser.
			$parsed = strtotime($value);
			if ($parsed !== false && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ]/', $value)) {
				return (int) $parsed;
			}
		}

		return 0;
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

		// If limit is 0, we first need to get the total number of flows to sync because AP set a default limit of 25 if not specified.
		// NOTE: Response param "total" not supported by SuperPDP, so we disable this. Instead we will use a batch mode in the loop later.
		// NOTE: EsaLink support the param "total" so no batch mode is implemented for this provider.
		/*
		if ($limit == 0) {
			$jsonparams = json_encode($params);
			$response = $this->callApi($resource, "POST", $jsonparams, array('Request-Id' => $uuid));

			$totalFlows = 0;
			if ($response['status_code'] != 200) {
				$errormessage = "Failed to retrieve flows for synchronization.";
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
		*/

		// This search endpoint does not paginate: it ignores offset and page, caps a batch at 100 rows
		// and reports no total. Left to itself it also applies its own default of 25, so a synchronization
		// only ever saw the 25 oldest flows of the window - and once those had all been processed it kept
		// reporting "25 skipped, 0 new" run after run while recent flows sat just behind them, out of
		// reach for good. The single cursor this API offers is updatedAfter, so the batches walk it.
		$batchlimit = $limit;						// What the operator asked for, kept for the recap
		$maxToProcess = $limit;						// Ceiling on flows actually synchronized, 0 for none
		$batchSize = getDolGlobalInt('EINVOICING_FLOWS_SYNC_CALL_SIZE', 100);
		if ($batchSize <= 0) {
			$batchSize = 100;
		}

		$totalFlows = null;							// Not part of the answer of this API
		$error = 0;
		$alreadyExist = 0;
		$syncedFlows = 0;
		$postponedFlows = 0;	// Flows left unread on purpose, retried on the next run (see 'postponeflow')
		$pendingQueued = 0;		// Flows recorded in the manual-action queue instead of aborting the whole run
		$newProcessedFlows = 0;	// New flows processed during this run (synced or skipped), compared to $maxToProcess
		$providershort = preg_replace('/ViaPartner$/', '', (string) $this->providerName);
		dol_include_once('/einvoicing/class/einvoicingsyncpending.class.php');
		$syncPending = new EInvoicingSyncPending($db);
		$call_id = null;
		$i = 0;
		$flow = null;
		$batchNumber = 0;
		$cursor = dol_print_date($dateafter, '%Y-%m-%dT%H:%M:%S.000Z', 'gmt');

		// The waiting flows come first, and by identifier: they are older than the start of the window
		// below, so the search endpoint may never list them again whatever this run does.
		$replay = $this->replayPostponedFlows($results_messages, $actions);
		$replayedFlows = $replay['imported'];
		$syncedFlows += $replayedFlows;
		$postponedFlows += $replay['waiting'];

		while (true) {
			$batchNumber++;
			if ($batchNumber > self::MAX_SYNC_BATCHES) {
				// Said out loud rather than stopping quietly: the window is not exhausted, and the operator
				// has to run the synchronization again to walk further.
				$results_messages[] = "Stopped after " . self::MAX_SYNC_BATCHES . " batches, the window still holds flows. Run the synchronization again to continue.";
				break;
			}

			$params['where']['updatedAfter'] = $cursor;
			$params['limit'] = $batchSize;

			// Only the first call is typed as a synchronization: it is the one creating the Call row the
			// whole run is reported on, and one run must stay one line of history.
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
			}

			$results = $response['response']['results'] ?? array();
			if (empty($results)) {
				break;	// end of loop for batch management
			}

			// The batch really returned may be smaller than the one asked for, the API caps it.
			$effectiveLimit = (int) ($response['response']['limit'] ?? $batchSize);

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
				if (in_array($flow['flowId'], $replay['handled'])) {
					// Taken again from the queue at the start of this run, and counted there.
					dol_syslog(__METHOD__ . " #" . $i . " Flow " . $flow['flowId'] . " already replayed by id, discard it.", LOG_DEBUG, 0, "_einvoicing");
					continue;
				}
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
						if (getDolGlobalInt('EINVOICING_ENABLE_POSTPONE_FLOWS') && !empty($res['postponeflow'])) {
							// Critical pb. When a flow is postponed, if some flow are recorded after, the postponed one may become out of range of the next sync
							// and be definitely lost.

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

							// Queued, because nothing was stored for this flow: this row is what lets the next run
							// ask for it by identifier once the window has left it behind.
							$syncPending->queueFromFlow($flow, $providershort, (string) ($res['actioncode'] ?? ''), (string) ($res['message'] ?? ''), array(), $user, (string) ($res['action'] ?? ''), (array) ($res['actiondata'] ?? array()));

							$postponedFlows++;
							continue;
						}

						if (isset($res['action']) && $res['action'] != '') {	// Save the business errors if it is
							$rescode = $res['actioncode'] ?? '0';
							// Set the result code and label into array $actions.
							$actions[$rescode] = array(
								'actionurl' => $res['actionurl'],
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
						}

						// A manual-action business error (a missing product, a missing thirdparty, a supplier
						// invoice found with a different amount) aborts the whole batch here by default, and every
						// flow behind it with it - and since the cause does not go away on its own, the next run
						// stops at the same place. The skip-and-continue queue below is an opt-in alternative, off
						// by default and enabled only by the hidden option EINVOICING_ENABLE_MANUAL_ACTION_QUEUE:
						// the strict ordering of the flow updates makes carrying on risky, so it stays a debug /
						// power-user behaviour. When enabled, the flow is recorded in a persistent manual-action
						// queue and the batch carries on, the same way the postponed flows above do; the queued
						// flow is retried on demand once the product/thirdparty exists, and it is not lost when it
						// drifts out of the rolling synchronization window.
						if (getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE')
							&& in_array($rescode, array('THIRDPARTY_NOT_FOUND', 'PRODUCT_NOT_FOUND', 'DEFAULT_ROUTING_MIXED_UNSET', 'SUPPLIER_INVOICE_FOUND_WITH_BAD_AMOUNT'))) {
							// Normalize the manual actions the protocol computed (create / associate an existing product / set a default one...) into a compact list the queue renders as icons.
							$manualactions = EInvoicingSyncPending::manualActionsFromResult($res, $rescode);
							$syncPending->queueFromFlow($flow, $providershort, $rescode, ($res['message'] ?? ''), $manualactions, $user, ($res['action'] ?? ''), ($res['actiondata'] ?? array()));
							dol_syslog(__METHOD__ . " Flow " . $flow['flowId'] . " queued for manual action (" . $rescode . "), synchronization continues.", LOG_WARNING, 0, "_einvoicing");
							$results_messages[] = "<span class=\"opacitylow\">Flow " . dol_escape_htmltag((string) $flow['flowId']) . " queued for manual action (" . $rescode . "): " . einvoicingSafeMessageHtml((string) $res['message']) . "</span>";
							$pendingQueued++;
							continue;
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

					// A flow that finally synchronized (or now already exists) leaves the queue, whatever queued
					// it: a postponed flow is queued under the other option, so testing only that one here
					// would leave its row pending for ever. When an incoming flow created a supplier invoice,
					// keep the link to it for traceability. 'res' is a status, not an id: the invoice is the
					// one booked on the flow's document.
					if ((getDolGlobalInt('EINVOICING_ENABLE_MANUAL_ACTION_QUEUE') || getDolGlobalInt('EINVOICING_ENABLE_POSTPONE_FLOWS')) && $res['res'] >= 0) {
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

				// The ceiling counts flows, not batches: a batch holds up to a hundred of them, so
				// checking it only between batches would blow straight past what was asked for.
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

			// updatedAfter is exclusive and several flows share the very same updatedAt, so the cursor
			// stops just before the last timestamp of the batch instead of on it: those flows come back in
			// the next batch, this time with the siblings that did not fit, and the ones already handled
			// are discarded by the lookup above. Costs one overlap, never skips a flow.
			$sortKeys = array();
			foreach ($results as $resultFlow) {
				$sortKeys[] = self::updatedAtSortKey($resultFlow['updatedAt'] ?? '');
			}
			$lastKey = end($sortKeys);
			$previousCursor = '';
			foreach ($results as $resultFlow) {
				if (self::updatedAtSortKey($resultFlow['updatedAt'] ?? '') < $lastKey) {
					$previousCursor = $resultFlow['updatedAt'];
				}
			}

			if ($previousCursor !== '') {
				$cursor = $previousCursor;
			} else {
				// A full batch sharing one single timestamp cannot be stepped back from without standing
				// still. Moving onto it is the only way forward, and it is worth saying.
				dol_syslog(__METHOD__ . " A whole batch of " . count($results) . " flows shares updatedAt " . $results[0]['updatedAt'] . ", moving the cursor onto it: flows sharing that timestamp beyond the batch cannot be reached.", LOG_WARNING, 0, "_einvoicing");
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
		if ($replayedFlows > 0) {
			// Said apart from the new ones: those had been waiting, sometimes for days
			$messages[] = $langs->trans("TotalReplayedSync") . ": <b>" . $replayedFlows . "</b>";
		}
		if ($postponedFlows > 0) {
			// Counted apart from the skipped ones: those flows were not stored, they come back next run
			$messages[] = $langs->trans("TotalPostponedSync") . ": <b>" . $postponedFlows . "</b>";
		}
		if ($pendingQueued > 0) {
			// Flows put in the manual-action queue during this run (a missing product or thirdparty, a supplier
			// invoice with a different amount): the run carried on instead of stalling on them. Point to the
			// queue where the manual action is done and the flow retried.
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
			'docType' => 'Metadata', 				// docType can be 'Metadata' (JSON), 'Original', 'Converted' or 'ReadableView'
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
			return array('res' => -1, 'message' => "ERROR_FLOW_METADATA Failed to retrieve flow metadata for flowId: " . $flowId);
		}

		// Process flow data
		$flowData = array();
		try {
			$flowData = json_decode($response['response'], true);
		} catch (Exception $e) {
			return array('res' => -1, 'message' => "ERROR_FLOW_METADATA Failed to parse the json answer for flowId: " . $flowId);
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
			$document->submittedat = $dt->getTimestamp();	// $dt is already in GMT in received , no need to compensate with the database timezone with db->idate() to get it GMT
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
						return array('res' => -1, 'message' => "ERROR_FETCH_INVOICE Failed to fetch customer invoice for flowId: " . $flowId);
					} elseif ($res == 0) {
						$returnRes = 1;
						$returnMessage = 'Source invoice not found for '.$document->flow_id;
					} else {
						// TODO: save received converted document as attachment to customer invoice
						/*
						try {
							$db->begin();

							$db->commit();
						} catch(Exception $e)
						{
							$db->rollback();
						}
						*/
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

				// STEP 1: Retrieve the invoice of the flow in 'Converted' shape.
				// It if fails, it fallbacks on 'Original', then the 'Readable' view.
				// Asking only for 'Converted' makes the import depend on a setting of the access point account: pointed at UBL, every received invoice is lost.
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

				// STEP 2: Retrieve also einvoice file that is the 'Readable' generated by Access Point (usually a PDF generated by AP)
				// Getting it is optional, so a failure does not stop the import - but it is traced: the call
				// is logged like any other, and the reason is said out loud instead of being dropped (#980).
				$readableViewFile = null;
				if ($this->wantsReadableView($detectedProtocol)) {	// A Factur-X PDF is already readable, unless asked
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
						'message' => "Failed to retrieve flow details for flowId: " . $flowId,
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

					// A negative result is a transient failure of the platform call only (a CDAR parsing
					// failure is stored as res=0, it would not parse any better on retry): return without
					// storing the flow so this flowId is retried on the next sync run instead of being
					// marked processed and losing the vendor status for good.
					if ($resIncoming['res'] < 0) {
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

			if ($response['status_code'] == 200 || $response['status_code'] == 202) {
				/**
				 * PDP validation may take some time, so we initially set the status to "Sent", then make an additional
				 * call to retrieve the acknowledgment information: if the validation is successful we update the status of
				 * the electronic invoice accordingly, if it fails we set the status to "Error" and log the reason.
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
						$eventMessage = "EINVOICING - ".$langs->trans("SendingStatus")." (From sendStatusMessage) - [Dolibarr: " . $statusLabelToSend . ", ".$langs->trans("ResultOnAP").': '.$ack_statusLabel . (!empty($syncComment) ? " - " . $syncComment : "")."]";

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
