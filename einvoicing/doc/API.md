# REST API of the e-invoicing module

The module adds routes to the REST API of Dolibarr (module *API REST*). They let an external tool,
such as a monitoring probe, an integration or a dashboard, read the state of e-invoicing without
opening the pages of Dolibarr.

The routes live under **`/api/index.php/einvoicingapi/`**, not `/einvoicing/`. The core picks the
class to call from the first segment of the URL, and the name `einvoicing` already belongs to the
business class of the module. The `api` suffix is the module builder convention, and the core
strips it to find `class/api_einvoicing.class.php`. It works the same way on every supported core,
from Dolibarr 18 up.

Call them like any other route of the Dolibarr API, with the API key of a user in the `DOLAPIKEY`
header. They also appear in the API explorer (`/api/index.php/explorer`).

```bash
curl -H "DOLAPIKEY: <key>" https://erp.example.com/api/index.php/einvoicingapi/status
```

Dates are Unix timestamps, as elsewhere in the Dolibarr API. Labels are plain text in the language
of the instance.

## Routes

| Method and path | Returns | Needs |
|---|---|---|
| `GET status` | Status of the e-invoicing system | *E-invoicing: Read synchronized documents and logs* |
| `GET status?checkremote=1` | The same, plus a live health check of the Access Point | also *E-invoicing: Create/Run/Update*, because it calls the Access Point, may refresh the token and writes the call log |

A user without the permission gets a 403.

### `GET status`

Reads only the local configuration and database. The Access Point is not called unless you add
`checkremote=1`. The token itself is never returned, only whether one is stored and when it expires.

```json
{
    "module": { "version": "1.5.0", "enabled": true },
    "configured": true,
    "mode": "test",
    "access_point": {
        "code": "SUPERPDP", "name": "SuperPDP", "available": true, "generation_only": false,
        "token": { "stored": true, "expired": false, "expires_at": 1796369534 }
    },
    "protocol": { "code": "FACTURX", "profile": "EN16931" },
    "company": {
        "electronic_address": "0225:123456789",
        "country_code": "FR",
        "configuration": { "result": 1, "messages": [] }
    },
    "synchronization": {
        "last_flow_update": 1796365934,
        "pending_flows": 1,
        "scheduled_job": { "state": "ok", "enabled": true, "last_run": 1796368000, "next_run": 1796371600 }
    },
    "remote_check": null
}
```

- `configured`: an Access Point and a protocol are chosen.
- `mode`: `production` or `test`, from the *live* option of the setup.
- `company.configuration.result`: `1` means complete, `0` means warnings only, and `-1` means errors
  that prevent issuing e-invoices. The reasons are listed in `messages`.
- `synchronization.last_flow_update`: the most recent flow update received from the Access Point,
  `null` when nothing was synchronized yet.
- `synchronization.pending_flows`: received flows that the synchronization could not process and
  that wait for someone to act on them (*Synchronization pending* list).
- `synchronization.scheduled_job.state`: one of `notfound`, `disabled`, `stuck`, `failed`, `late`,
  `running`, `neverrun` or `ok`. These are the states the module home page shows.
- `remote_check` (with `checkremote=1`): `{ "reachable": bool, "message": string }`.
