# Tests

Unit tests for the module in `../mobipaid`. They run without PrestaShop, a database or network access: `stubs/prestashop.php` holds small doubles for the PrestaShop classes the module uses, and `FakeRepository.php` keeps payment records in memory.

| Folder / file                    | What it covers                                                                      |
| -------------------------------- | ----------------------------------------------------------------------------------- |
| `Unit/SecurityTest.php`          | Webhook tokens, ID and key validation, amount comparison, URL checks, log redaction |
| `Unit/ApiTest.php`               | API client: allowed hosts, sandbox keys, GET-only retries, cURL transport           |
| `Unit/PosLinkTest.php`           | Currencies of the POS link                                                          |
| `Unit/AccessKeyCheckTest.php`    | Access key and POS link checks before the settings are saved                        |
| `Unit/ModuleTest.php`            | Install, settings form, checkout option, order page, refunds with their hooks       |
| `Unit/ProcessorTest.php`         | Orders, payment results, cancellation, late payments, emails and refunds            |
| `Unit/PaymentRepositoryTest.php` | Escaped SQL, locks, rate limit and import of 1.0.x payments                         |
| `Unit/WebhookTest.php`           | Webhook authentication, payload parsing, size and rate limits                       |
| `Unit/FrontControllerTest.php`   | Checkout, return and cancel links, webhook endpoint                                 |
| `Unit/UpgradeTest.php`           | Upgrade from 1.0.x                                                                  |
| `Unit/LanguageTest.php`          | Every translation has all texts and placeholders                                    |
| `Unit/DocblockFormatTest.php`    | One docblock format across the module PHP source                                    |

## Run

```bash
composer install
composer test                 # PHP unit tests
composer lint                 # PSR-12 and security checks
composer lint:compat          # PHP 7.2+ compatibility of mobipaid/
```

## Coverage (target: 100%)

```bash
composer test:coverage      # fails below 100% lines/methods
```

`composer test:coverage` runs `tests/run-coverage.php`, which needs no setup when PHP already has PCOV or Xdebug, or when Laravel Herd is installed (it loads Herd's bundled Xdebug for the running PHP version). Anywhere else, point it at an Xdebug binary:

```bash
MOBIPAID_XDEBUG="/path/to/xdebug.so" composer test:coverage
```

Reports are written to `coverage/php/` (HTML and Clover).
