# Add a PDP / Access Point provider from an external module

The module ships with the providers it knows about (Esalink, SuperPDP...). Any other module can add
its own without patching this one: it declares it through a hook, and ships a class extending
`AbstractPDPProvider`.

Everything else comes for free: the setup page of the module builds the configuration screen of the
provider from the provider itself, the tokens are stored and refreshed by the base class, the API
calls are logged in the "API calls" list, and the invoices, the status messages and the cron
synchronization go through the provider exactly like for a native one.

Reference implementation to copy: `einvoicing/class/providers/TestPDPProvider.class.php`. In the
module it doubles as the `TESTPDP` "None" entry of the provider list: choosing it turns on the
generation-only mode (`EINVOICING_ONLY_GENERATE`), and nothing is ever sent or synchronized. It calls
nothing over the network; its credential field is commented out, so it is meant to be read and
copied rather than clicked through.

## 1. Declare the provider (hook)

In the descriptor of your module (`core/modules/modMyModule.class.php`):

```php
$this->module_parts = array(
    'hooks' => array('einvoicingproviders'),
);
```

In `class/actions_mymodule.class.php`:

```php
/**
 * Declare the PDP providers brought by this module.
 *
 * @param  array         $parameters   Parameters, holds 'providersList' (the providers already declared)
 * @param  object|null   $object       Not used here
 * @param  string        $action       Current action
 * @param  HookManager   $hookmanager  Hook manager
 * @return int                         0 to let the other hooks run
 */
public function addPDPProviders($parameters, &$object, &$action, $hookmanager)
{
    global $langs;

    $this->results = array(
        'MYPDP' => array(
            'class'                  => 'MyPDPProvider',              // mandatory, extends AbstractPDPProvider
            'classpath'              => '/mymodule/class/providers/',  // mandatory, relative to the Dolibarr root
            'position'               => 50,
            'provider_countries'     => array('FR'),
            'provider_name'          => 'My PDP',                      // label shown in the provider selector
            'description'            => 'My PDP Integration',
            'is_enabled'             => 1,
            'prod_account_admin_url' => 'https://mypdp.example.com/signup',
            'test_account_admin_url' => 'https://sandbox.mypdp.example.com/signup',
            'max_attachment_size'    => 10 * 1024 * 1024,              // bytes, only if your platform publishes it
        ),
    );

    return 0;
}
```

Only `class` and `classpath` are mandatory; the other keys fall back to a working default
(`position` 500, `provider_countries` `array('all')`, `provider_name` the code of the provider,
`is_enabled` 1, no account url, `max_attachment_size` 0).

`max_attachment_size` is the largest file, in bytes, your platform accepts as an attachment of the
e-invoice (BG-24). Set it only when the platform publishes it: with 0 the module warns against the
100 MB per file of the DGFiP external specifications, the only figure they write (a platform refuses
above its own limit with `IRR_TAILLE_PJ`). The class can give it instead, in its config
(`max_attachment_size`) or by overriding `getMaxAttachmentSize()` when the platform returns it by API;
the constant `EINVOICING_ATTACHMENT_MAX_SIZE` set by the user wins over both.

Rules:

- the key of the entry (`MYPDP` here) is the code stored in `EINVOICING_PDP`. Pick something
  unlikely to collide, it is global to the Dolibarr installation;
- an entry whose key is already taken by a provider of the module is **ignored** (a warning is
  written in the log). A module never redefines a native provider;
- the provider only shows up while your module is enabled. If the user disables it while it was the
  selected provider, the setup page says so and offers the other providers;
- the hook runs on every instantiation of `PDPProviderManager`, including in the cron job. Keep it to
  building the array: no query, no API call;
- an operator setting `EINVOICING_SUPERPDP_VIAPARTNER_ONLY` disables every provider but the
  via-partner one, hook-provided ones included. It has no effect unless `EINVOICING_SUPERPDP_VIAPARTNER`
  is set too, since that is what declares the via-partner entry.

## 2. Write the provider class

`/mymodule/class/providers/MyPDPProvider.class.php`:

```php
dol_include_once('einvoicing/class/providers/AbstractPDPProvider.class.php');
dol_include_once('einvoicing/class/protocols/ProtocolManager.class.php');
dol_include_once('einvoicing/class/call.class.php');   // needed by logCall()

class MyPDPProvider extends AbstractPDPProvider
{
    public $name = 'MyPDP';

    public function __construct($db)
    {
        parent::__construct($db);

        $this->config = array(
            'provider_url'   => 'https://mypdp.example.com',
            'prod_auth_url'  => 'https://api.mypdp.example.com/v1/',
            'prod_api_url'   => 'https://api.mypdp.example.com/v1/',
            'test_auth_url'  => 'https://sandbox.mypdp.example.com/v1/',
            'test_api_url'   => 'https://sandbox.mypdp.example.com/v1/',
            'dol_prefix'     => 'EINVOICING_MYPDP',
            'has_validator'  => 0,
            'live'           => getDolGlobalInt('EINVOICING_LIVE', 0),
        );

        $this->tokenData = $this->fetchOAuthTokenDB(getDolGlobalInt('EINVOICING_MULTICOMPANY_USE_MASTER_SETUP'));
    }

    // ... the methods below
}
```

Do not load the exchange protocol in the constructor: a constructor must never load classes through
autoload. Load it where it is used (`sendInvoice()`, `sendSampleInvoice()`):

```php
if (empty($this->exchangeProtocol)) {
    $ProtocolManager = new ProtocolManager($this->db);
    $this->exchangeProtocol = $ProtocolManager->getProtocol(getDolGlobalString('EINVOICING_PROTOCOL'));
}
```

The class **must** extend `AbstractPDPProvider`: a class that does not is refused by
`PDPProviderManager::getProvider()`, with a line in the log, rather than failing later on a missing
method.

### `dol_prefix`, the only naming convention to respect

`$this->config['dol_prefix']` is the prefix of everything belonging to your provider:

- its constants: `EINVOICING_MYPDP_API_KEY`, `EINVOICING_MYPDP_USERNAME`, `EINVOICING_MYPDP_ROUTING_ID`...
- the actions of the setup page: `setEINVOICING_MYPDP_TOKEN`, `callEINVOICING_MYPDP_HEALTHCHECK`,
  `callEINVOICING_MYPDP_REMOTEINFO`, `deleteEINVOICING_MYPDP_TOKEN`,
  `makeEINVOICING_MYPDP_sampleinvoice`, `makesendEINVOICING_MYPDP_sampleinvoice`;
- the OAuth token rows stored by `saveOAuthTokenDB()` / read by `fetchOAuthTokenDB()`.

Suffix the credentials with `_PROD` for the production ones (`EINVOICING_MYPDP_API_KEY_PROD`), as the
native providers do: `EINVOICING_LIVE` then switches the whole set at once, and the sandbox keys are
never sent to the production platform. A `_PROD` suffix hides the name from the automatic encryption
of Dolibarr: call `$this->storeThisFieldEncrypted($item)` on every secret field (password, client
secret, API key) so it reaches the database encrypted (a value this core could not decrypt back,
such as a non-ASCII secret on Dolibarr 23, is kept in clear rather than made unusable).

### Methods to implement

Abstract, so the class does not load without them:

| Method | Returns | Called by |
| --- | --- | --- |
| `validateConfiguration($mode = 1)` | `bool` — `$mode` 0: credentials are set, 1: a token is set | before the API calls |
| `getAccessToken()` | `string|null` — new token, saved with `saveOAuthTokenDB()` | setup page, and on an expired token |
| `refreshAccessToken()` | `string|null` | when `isTokenExpired()` is true |
| `checkHealth()` | `array{status_code:int,message:string}` | "Test connection" of the setup page |
| `getRemoteInfo()` | `array{status_code:int,message:string}` — account details shown to the user | "Show remote info" link of the setup page (`call<prefix>REMOTEINFO`) |
| `callApi($resource, $method, $options, $extraHeaders, $callType)` | `array{status_code:int,response:mixed,call_id:?string}` | every other method of your class |
| `sendInvoice($object)` | flow id given by the platform, `false` on failure | validation/transmission of a customer invoice |
| `sendStatusMessage($object, $statusCode, $reasonCode, $paymentData)` | `array{res:int,message:string}` | lifecycle of the e-invoice (received, rejected, cashed...) |
| `sendSampleInvoice($onlymake = 0)` | array of messages, `0` on failure | setup page |
| `validateEInvoiceFile($idinvoice, $filePath)` | `array{res:int,message:string}` | only when `has_validator` is 1 |
| `syncFlows($syncFromDate = 0, $limit = 0)` | `array{res:int,messages:string[],totalFlows:?int,alreadyExist:int,syncedFlows:int,batchlimit:int,actions?:array,details?:string[],errors?:string[]}` | cron job and "Synchronize" button |
| `syncFlow($flowId, $call_id = null)` | `array{res:int,message:string,action?:?string,actioncode?:string,actionurl?:string,actiondata?:array,allactiondata?:array,businessmessage?:string,postponeflow?:int}` | one flow of the synchronization |

`syncFlows()`: the synchronization page and the cron read all of these keys; `res` ≤ 0 with `actions`
is shown as a business warning, without it as a technical error. `syncFlow()`: `res` is 1 for done,
0 for already known, -1 for a failure. On a business failure set `actioncode` / `action` /
`actiondata`, which feed the manual-action queue; set `postponeflow` to 1 only when nothing was
stored for the flow, so dropping it loses nothing.

Not abstract but required in practice:

- `initFormSetup(&$formSetup, $prefix, $prefixenv, $providersConfig, $TFieldProtocols, $TFieldProfiles)`
  builds the configuration block of your provider in the setup page (credentials, token, actions).
  Without it the page shows nothing to configure. `$prefix` is your `dol_prefix` followed by `_`, and
  `$prefixenv` is `prod` or `test`.

Optional: declare `exchangeAuthorizationCode($code)` to have an OAuth authorization-code return
(`?code&state`) handled on the setup page. The page only calls it when `state` matches
`$_SESSION['einvoicing_superpdp_oauth_state']`, so the code that builds your authorize URL must store
its state under that key, and use `dol_buildpath('/einvoicing/admin/setup.php', 2)` as the redirect
URI. A proxy that already holds the tokens can instead send the user back to the setup page with
`?accesstoken=…&refresh_token=…&expires_in=…`, which the page stores through `saveOAuthTokenDB()`.
Fill `$helpToGetCredentials` (HTML shown above your block).

### What the base class already does for you

- `getApiUrl($mode)` returns the URL of your config for `$mode`: `auth` and `api` pick `prod_*` or
  `test_*` depending on `EINVOICING_LIVE`; `ap_api` returns the single `ap_api_url`;
  `afnor_directory` returns `prod_/test_afnor_directory_url`, or an empty string when your config
  has none;
- `saveOAuthTokenDB()` / `fetchOAuthTokenDB()` / `deleteOAuthTokenDB()` / `isTokenExpired()` store
  (encrypted, on an independent database connection so a refreshed token survives a rollback) and
  read the tokens of your provider; `deleteAccessToken($forceentity)` backs the "remove the
  connection" link;
- `acquireRefreshLock()` / `releaseRefreshLock()` serialize token refreshes across requests
  (MySQL/MariaDB `GET_LOCK`, PostgreSQL advisory lock). Wrap your `refreshAccessToken()` in them when
  your platform issues single-use refresh tokens, and re-read the token with `fetchOAuthTokenDB()`
  once the lock is held: another process may already have rotated it;
- `logCall()` records an API call in `llx_einvoicing_call`, on an independent database connection so
  the trace survives a rollback, and redacts the secrets. Call it from your `callApi()` and the whole
  module gets a complete call log. It only logs a call given a non-empty `$callType`, so always pass
  one; payloads above 1 MiB are stored truncated;
- `checkRecipientDirectory($idprof1, $addressingidentifier = '')` pre-checks that a recipient is reachable, through the AFNOR
  directory service (XP Z12-013) when your config declares `prod_afnor_directory_url` /
  `test_afnor_directory_url`;
- `getLastSyncDate($marginHours = 0)`, the last `updatedat` stored for your provider code;
- `clearIncomingDiagnosticFiles()` (call it first in `syncFlows()`), `fetchImportableFlowDocument()`,
  `processIncomingSupplierInvoiceStatus()`, `findSupplierInvoiceByFlowId()`;
- `addSupplierInvoiceImportEvent()` writes the "imported from" event on the timeline of a supplier
  invoice your `syncFlow()` created;
- `getMaxAttachmentSize()`, the limit of your platform on an attached file (see `max_attachment_size`
  above), read by the "E-invoice attachments" tab to warn before sending;
- `fetchFlowData()`, `fetchFlowXml()`, `resolveFlowProfile()`, `addEvent()`, `generateUuidV4()`.

The XML itself is **not** the business of the provider: it is built by the exchange protocol chosen by
the user (CII, the default, or Factur-X; UBL is declared but disabled), loaded on first use. A provider transports a file, it does
not produce it.

## 3. Check the integration

1. enable your module, then go to `Setup > Modules > E-invoicing`: your provider is in the list;
2. select it: the block built by your `initFormSetup()` appears;
3. enter the credentials, generate the token, run the health check;
4. enable the developer tools of the module (`EINVOICING_ALLOW_DEVTOOLS`) to get the "generate a
   sample invoice" action, which exercises the generation without sending anything;
5. then a real invoice: validate it, transmit it, and follow the "API calls" list of the module,
   which shows every call your `callApi()` logged.
