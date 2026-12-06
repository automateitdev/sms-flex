# SMS Flex

A small, stateless SMS microservice built on Laravel 12. Calling systems (for example the institute portal or back-office) send SMS through one API. The service picks the vendor, sends each message, and reports back the result per recipient. It does **not** handle balances, billing, or institute data. Those stay with the caller.

## Features

- Single authenticated endpoint for sending SMS in batches (up to 1,000 recipients per request).
- Pluggable vendor layer: **GenNet** and **Automas** are implemented.
- Per-recipient results with delivery references, vendor messages, and the number of SMS segments to bill.
- Automatic GSM / Unicode detection and segment counting (160/153, 140/134, 70/67 rules).
- Per-caller API keys configured via environment variables. No database is required.

## Requirements

- PHP 8.2+
- Composer 2
- Node.js 18+ and npm (only for building front-end assets)
- A database supported by Laravel (MySQL by default), used for sessions, cache, and queues

## Installation

```bash
git clone <repository-url> sms-flex
cd sms-flex

composer install
cp .env.example .env
php artisan key:generate

# Configure DB_* and the vendor/client variables in .env (see below), then:
php artisan migrate

npm install
npm run build
```

Or run the bundled setup script, which performs the steps above:

```bash
composer run setup
```

## Configuration

Set the following in `.env`:

| Variable | Purpose |
| --- | --- |
| `GENNET_SMS_DOMAIN` | Base URL of the GenNet SMS API |
| `GENNET_SMS_API_TOKEN` | GenNet API token |
| `AUTOMAS_SMS_URL` | Automas base URL (default `https://api.automas.com.bd`) |
| `AUTOMAS_SMS_API_KEY` | Automas API key |
| `SMS_CLIENT_KEY_INSTITUTE_PORTAL` | API key used by the institute portal |
| `SMS_CLIENT_KEY_BACKOFFICE` | API key used by the back-office |

Calling systems are defined in [config/sms.php](config/sms.php). To onboard a new caller, add one entry under `clients` (mapping an API key to a name) and a matching variable in `.env`.

## Running

```bash
# Development: web server, queue worker, and Vite together
composer run dev

# Or individually
php artisan serve
```

Run the test suite with:

```bash
composer run test
```

## API

### Authentication

Every request must include the caller's key in the header:

```
X-API-Key: <client key>
```

A missing or unknown key returns `401 Unauthorized`.

### Send SMS

`POST /api/v1/sms/send`

Request body:

```json
{
  "vendor": "gennet",
  "sender_id": "8809612345678",
  "recipients": [
    { "phone": "01712345678", "message": "Your admission form is approved.", "ref": "inv-1001" },
    { "phone": "01812345678", "message": "Fee due on 15 Dec.", "ref": "inv-1002" }
  ]
}
```

| Field | Type | Rules |
| --- | --- | --- |
| `vendor` | string | Required. One of `gennet`, `automas`. |
| `sender_id` | string | Required. Sender ID or masking/non-masking SID, resolved by the caller. |
| `recipients` | array | Required. 1 to 1,000 items. |
| `recipients.*.phone` | string | Required. Local format, e.g. `017XXXXXXXX`. |
| `recipients.*.message` | string | Required. |
| `recipients.*.ref` | string | Optional. Echoed back unchanged so the caller can match results to its own records. |

Successful response (`200 OK`):

```json
{
  "status": "success",
  "vendor": "gennet",
  "results": [
    {
      "ref": "inv-1001",
      "phone": "01712345678",
      "success": true,
      "segments": 1,
      "reference_id": "REF123",
      "vendor_message_id": "ABCDEFGHIJKLMNOPQRST",
      "message": "SUCCESS"
    }
  ]
}
```

Each result includes:

- `success`: whether the vendor accepted the message.
- `segments`: the number of SMS units to deduct from the caller's balance. Charge only when `success` is `true`.
- `reference_id` / `vendor_message_id`: identifiers from the vendor, for tracking.
- `message`: the vendor's status text, or the error message on failure.

Validation errors return `422 Unprocessable Entity` with Laravel's standard error format.

### Example

```bash
curl -X POST http://localhost:8000/api/v1/sms/send \
  -H "Content-Type: application/json" \
  -H "X-API-Key: $SMS_CLIENT_KEY_BACKOFFICE" \
  -d '{"vendor":"automas","sender_id":"MYSCHOOL","recipients":[{"phone":"01712345678","message":"Hello"}]}'
```

## Architecture

```
Caller ──► auth.sms-client middleware ──► SmsController ──► SmsDispatcher
                                                              │
                                                              ├─► SmsVendorFactory ──► GenNetVendor | AutomasVendor
                                                              └─► SmsLengthCalculator (segment counting)
```

| Path | Role |
| --- | --- |
| [app/Http/Middleware/AuthenticateSmsClient.php](app/Http/Middleware/AuthenticateSmsClient.php) | Validates `X-API-Key` and records the caller name |
| [app/Http/Requests/SendSmsRequest.php](app/Http/Requests/SendSmsRequest.php) | Input validation for the send endpoint |
| [app/Http/Controllers/SmsController.php](app/Http/Controllers/SmsController.php) | Handles the request and logs the batch |
| [app/Services/SmsDispatcher.php](app/Services/SmsDispatcher.php) | Loops over recipients, calls the vendor, and computes segments |
| [app/Services/SmsVendorFactory.php](app/Services/SmsVendorFactory.php) | Maps a vendor key to its implementation |
| [app/Contracts/SmsVendorContract.php](app/Contracts/SmsVendorContract.php) | Interface every vendor implements |
| [app/Services/AutomasVendor.php](app/Services/AutomasVendor.php), [app/Services/GenNetVendor.php](app/Services/GenNetVendor.php) | Vendor HTTP clients and status mapping |
| [app/Support/SmsLengthCalculator.php](app/Support/SmsLengthCalculator.php) | Pure segment and encoding logic |
| [config/sms.php](config/sms.php) | Vendor credentials and allowed callers |

### Adding a vendor

1. Create a class in `app/Services/` that implements `SmsVendorContract`.
2. Add its key to the `match` in `SmsVendorFactory::make()`.
3. Add its credentials to `config/sms.php` and `.env.example`.
4. Add `in:` values in `SendSmsRequest` for the `vendor` field.

## Security notes

- API keys are sent in a header. Serve the API over HTTPS in production.
- Keep `.env` out of version control. It holds vendor tokens and caller keys.
- Rotate a caller's key by changing its `.env` value. Old keys stop working immediately.
