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
of the instance. Status codes are those of [`LIFECYCLE-STATUSES.md`](LIFECYCLE-STATUSES.md): below
100 for the internal states of Dolibarr, from 200 to 213 for the lifecycle statuses of the reform.

## Permissions

| Route | Needs |
|---|---|
| every route | *E-invoicing: Read synchronized documents and logs* |
| `status?checkremote=1` | also *E-invoicing: Create/Run/Update*, because it calls the Access Point, may refresh the token and writes the call log |
| `invoices/{id}` | also *Customer invoices: Read*, and access to the invoice's third party, as for the core route `/invoices/{id}` |
| `supplierinvoices/{id}` | also *Supplier invoices: Read*, and access to the invoice's third party, as for the core route `/supplierinvoices/{id}` |

A user without the permission gets a 403, also for an invoice they may not read, whatever their
e-invoicing permission. An unknown invoice id gets a 404.

## Routes

| Method and path | Returns |
|---|---|
| `GET status` | Status of the e-invoicing system |
| `GET status?checkremote=1` | The same, plus a live health check of the Access Point |
| `GET invoices/{id}` | E-invoice status of a customer invoice |
| `GET supplierinvoices/{id}` | E-invoice status of a supplier invoice |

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

### `GET invoices/{id}`

The status the customer invoice card shows, with the same rules. For example, a 213 names the AP
that rejected the invoice when the lifecycle message tells it. The Access Point is not called.

```json
{
    "id": 476, "ref": "FA2606-0001", "element": "facture",
    "managed": true,
    "status": { "code": 213, "label": "Rejected by buyer's AP", "stored_code": 213 },
    "info": "Rejected by AP",
    "reason": { "code": "DEST_INC", "label": "Unknown recipient" },
    "flow_id": "…",
    "other_provider": "",
    "file_generated": true,
    "transmitted": true,
    "ever_transmitted": true,
    "send_locked": true,
    "override_routing_id": "",
    "ap_precheck": { "status": "", "result": "" },
    "processing_rule": "",
    "last_lifecycle_message": {
        "id": 2, "date": 1796365934, "direction": "IN", "provider": "SUPERPDP", "flow_id": "…",
        "status_code": 213, "status_label": "Rejected by buyer's AP",
        "status_message": "Unknown recipient address",
        "reason_code": "DEST_INC", "reason_label": "Unknown recipient",
        "recipient_roles": "SE,BY",
        "validation_status": "Ok", "validation_message": ""
    }
}
```

- `managed`: whether this invoice falls under e-invoicing (customer, country, B2C rules…).
- `status.code` can differ from `stored_code`. It says *generated* when the e-invoice file is on
  disk, and *not generated* when the file of a never transmitted invoice is gone, the way the card
  does, while `stored_code` is the value kept in the database.
- `transmitted`: the current status is one the Access Point gave. `ever_transmitted`: the Access
  Point has received this invoice at least once, even if it was regenerated since.
- `send_locked`: the invoice may not be regenerated or sent again.
- `other_provider`: set when the status comes from another Access Point than the configured one.
- `last_lifecycle_message`: the last lifecycle status received from or sent to the Access Point,
  `null` when there is none. `direction` is `IN` for a status the Access Point sent us and `OUT` for
  one we sent; `validation_status` and `validation_message` describe how the Access Point took a
  status we sent.

### `GET supplierinvoices/{id}`

The status the supplier invoice card shows, with the same rules. The Access Point is not called.

```json
{
    "id": 16, "ref": "SI2606-0001", "ref_supplier": "FR70813", "element": "invoice_supplier",
    "received": true,
    "provider": "SUPERPDP",
    "flow_id": "…",
    "status": { "code": 207, "label": "Disputed" },
    "reason": { "code": "QTE_ERR", "label": "Incorrect billed quantity" },
    "status_message": "Wrong quantity",
    "last_sent_status": {
        "id": 3, "date": 1796369534, "direction": "OUT", "provider": "SUPERPDP", "flow_id": "…",
        "status_code": 205, "status_label": "Approved by customer",
        "status_message": "",
        "reason_code": "", "reason_label": "",
        "recipient_roles": "",
        "validation_status": "Pending", "validation_message": "Waiting for the AP"
    },
    "processing_rule": "B2B"
}
```

- `received`: the invoice came in through the Access Point. A supplier invoice keyed in by hand
  has `received` false, `provider` and `flow_id` empty, status code `0` (unknown) and no
  `last_sent_status`, as its card shows no e-invoice status.
- `status`, `reason` and `status_message`: the current status, which is the last lifecycle status
  the Access Point accepted, whether it sent it to us or accepted one we sent (approval, dispute,
  refusal, payment…). A received invoice that has no accepted status yet also has status code `0`
  (unknown), where its card shows `-`: `received` is then true, which tells it from an invoice keyed
  in by hand, and a status we sent that is still pending comes in `last_sent_status`.
- `last_sent_status`: the last status we sent, only while the Access Point has not accepted it yet
  (`validation_status` `Pending`) or refused it (`Error`, with the reason in `validation_message`),
  `null` otherwise. Once accepted, it becomes the current status.
- `processing_rule`: the rule the platform computed for the flow that brought the invoice in
  (`B2B`, `B2BInt`, `NotApplicable`…), empty when unknown. Under `B2BInt` the platform accepts no
  lifecycle status on the invoice.
