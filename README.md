<div align="center">

  <h1>Mobipaid for PrestaShop</h1>
  <p>
    Official PrestaShop payment module for Mobipaid!
  </p>

  <h4>
    <a href="https://github.com/MobipaidLLC/mobipaid-prestashop#readme">Documentation</a>
    <span> · </span>
    <a href="https://github.com/MobipaidLLC/mobipaid-prestashop/issues/">Report Bug</a>
    <span> · </span>
    <a href="https://github.com/MobipaidLLC/mobipaid-prestashop/issues/">Request Feature</a>
  </h4>
</div>

<br />

<!-- About the Project -->

## 📝 About the Project

The **Mobipaid for PrestaShop** module lets merchants accept card-not-present payments in their PrestaShop store. Customers pay on Mobipaid's hosted payment page with credit/debit cards, Apple Pay, Google Pay, SEPA, Nedbank EFT and more, and the order is updated by a signed webhook.

<!-- Features -->

### 🌟 Features

- **Hosted Checkout**: Redirects customers to a Mobipaid payment link per order.
- **Clear Status**: Orders wait as "Awaiting Mobipaid payment" until they are paid.
- **Refunds**: Full and partial refunds from the PrestaShop order page via the API.
- **Signed Webhooks**: HMAC-SHA256 tokens, amount checks and idempotent updates.
- **Translations**: Ready out of the box with translations for 18 languages.
- **Sandbox & Live**: Test and live modes driven by your Mobipaid API access key.
- **Safe Logging**: Optional debug log with keys, tokens and card data redacted.

<!-- Getting Started -->

## 🚀 Getting Started

<!-- Prerequisites -->

### 🔧 Prerequisites

- **PrestaShop** (v1.7.8.0 – v9.x)
- **SSL Certificate** (HTTPS required for production mode)
- **PHP** (v7.2+ required, as supported by your PrestaShop version, with the cURL extension)
- An active **Mobipaid Merchant Account** and **API Access Key** from the [Mobipaid Portal](https://merchant.mobipaid.com)

<!-- Installation -->

### 🏃 Installation

1. Go to **Modules > Module Manager**, click **Upload a module** and select `mobipaid-prestashop-<version>.zip`.
2. Click **Configure**, enter your access key and save. Mobipaid appears at checkout once a valid key is saved.
3. Check **Payment > Preferences**: Mobipaid must be allowed for your currencies, customer groups, countries and carriers.

To update, upload the new zip the same way. Settings and payment records are kept.

Unpaid orders older than 24 hours are cancelled when the next webhook arrives, which releases their stock.

<!-- Refunds -->

### 💸 Refunds

| Action on the order page                     | Result                                                      |
| -------------------------------------------- | ----------------------------------------------------------- |
| **Partial refund** or **Standard refund**    | Refunds the amount of the credit slip.                      |
| Change the status to **Refunded**            | Refunds everything that has not been refunded yet.          |
| Refund with **Generate a voucher** turned on | Creates the voucher only; no money is returned by Mobipaid. |

If Mobipaid refuses a refund, PrestaShop shows the reason and nothing changes on the order.

<!-- Available Settings -->

### 📜 Available Settings

| Setting       | Description                                                                             |
| ------------- | --------------------------------------------------------------------------------------- |
| `Title`       | Payment method title presented to customers during checkout.                            |
| `Description` | Payment method description displayed to customers during checkout.                      |
| `Access Key`  | API access key issued by the Mobipaid Merchant Portal (never shown again).              |
| `Debug Log`   | Write redacted payment details to **Advanced Parameters > Logs**. Errors always appear. |

<!-- Development -->

### 🧪 Development

```bash
  composer install
  composer test            # PHP unit tests
  composer test:coverage   # fails below 100%
  composer lint            # PSR-12 and security checks
  composer lint:compat     # PHP 7.2+ compatibility
```

See [tests/README.md](tests/README.md) for details. To build the module zip into `build/`, run `python .github/scripts/build-packages.py`.

<!-- Contributing -->

## 👋 Contributing

Contributions are welcome! Please read our [Contributing Guidelines](.github/CONTRIBUTING.md) for details on our code of conduct, the Git branching and release workflow (`develop-<version>` ➔ `v<version>` ➔ `master`), and how to submit pull requests.

<!-- License -->

## ⚠️ License

This module is licensed under the [GNU General Public License v3.0](./LICENSE).

<!-- Contact -->

## 🤝 Contact

Mobipaid Team - [info@mobipaid.com](mailto:info@mobipaid.com)

Project Link: [https://github.com/MobipaidLLC/mobipaid-prestashop](https://github.com/MobipaidLLC/mobipaid-prestashop)

<!-- Acknowledgements -->

## 🎓 Acknowledgements

We extend our gratitude to the creators and maintainers of the outstanding tools and libraries that power this project:

- [PrestaShop](https://www.prestashop.com/) - For the eCommerce platform and module architecture.
- [Smarty](https://www.smarty.net/) - For the template engine behind the module views.
- [Mobipaid Engineering](https://mobipaid.com) - For payment infrastructure and API v2 services.
