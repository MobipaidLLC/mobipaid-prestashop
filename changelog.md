## 1.1.1 - 01 Jan 2027 - shop version compatible PrestaShop 1.7.8.0 - 9.x

- meet the rules of the PrestaShop Marketplace validator and follow its coding standard
- block direct access to the module's PHP files with an .htaccess file and version checks
- add a user guide in English as a PDF in the docs folder

## 1.1.0 - 30 Dec 2026 - shop version compatible PrestaShop 1.7.8.0 - 9.x

- update compatibility with prestashop 8 and 9 and php 8.5 (minimum 1.7.8.0 and php 7.2)
- create the order before the payment and update it only by signed and verified webhooks
- fix unpaid orders counted as paid and the return page trusting the browser's result
- send the confirmation email after the payment and cancel unpaid orders after 24 hours
- restore the cart after a failed or cancelled payment and warn about late payments
- refund by credit slip or order status, with payment details shown on the order page
- check the access key before saving it and add missing currencies to the POS link
- add webhook rate limiting, TLS 1.2, a host allowlist and redaction of sensitive logs
- complete the translations in 18 languages and add unit tests and phpcs checks

## 1.0.2 - shop version compatible PrestaShop 1.7.x

- change the logic to handle responses from the gateway

## 1.0.1 - shop version compatible PrestaShop 1.7.x

- add item price and sku to the payment link request
- change the way responses from the gateway are received

## 1.0.0 - shop version compatible PrestaShop 1.7.x

- initial plugin.
