

# BT iPay PrestaShop Payment Module

### Index
- [About](#about)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Contribute](#contribute)
- [Versioning](#versioning)
- [Additional information](#additional-information)
---

### About

BT iPay PrestaShop Payment Module is developed to integrate Banca Transilvania's BT iPay with PrestaShop, allowing merchants to easily accept payments. This module is designed with a focus on ease of use, security, and providing a seamless payment experience for both the merchant and their customers. Compatible with PrestaShop 1.7.6 – 9.2.x, this module supports various payment methods and is tailored for merchants looking to offer a robust online payment solution.

### Requirements

To ensure a smooth operation of the BT iPay payment module, the following requirements should be met:
- A valid Banca Transilvania account with BT iPay service activated.
- PrestaShop 1.7.6 – 9.2.x.
- PHP 7.4 – 8.5.

### Installation

1. Download the latest version of the BT iPay module from the [Releases page](https://github.com/Banca-Transilvania/prestashop).
2. Log in to your PrestaShop backend and navigate to **Modules** → **Module Manager** → **Upload a Module**.
3. Drag and drop the downloaded `.ZIP` file or select the file to upload it. The installation process will begin automatically.
4. Once installed, the BT iPay module will appear in the **Payment** section of your **Module Manager**.

### Configuration

For detailed configuration instructions, please refer to the module's configuration section within your PrestaShop admin panel. Here you'll find all necessary steps to set up the BT iPay module, including configuring payment methods and setting up transaction modes.

Should you need any assistance, please contact Banca Transilvania's support team at [contact@bancatransilvania.com](mailto:contact@bancatransilvania.com).

### Contribute

Contributions are welcome and appreciated. If you'd like to contribute to the development and improvement of the BT iPay PrestaShop Payment Module, please follow our contributing guidelines available on the GitHub repository.

### Versioning

For transparency into our release cycle and in striving to maintain backward compatibility, the BT iPay PrestaShop Payment Module is maintained under [Semantic Versioning guidelines](https://semver.org/).

### Additional information
- **Support:** For any questions or issues, please reach out to [contact@bancatransilvania.com](mailto:contact@bancatransilvania.com).

**Note:** This document is prepared with care and continuously updated. However, it may contain typographical errors or inaccuracies.

### CHANGELOG
- [v.1.1.6] - Round refund and capture amounts to whole bani so 79.99 RON reaches the bank as 7999 bani. Prevent duplicate status emails and stale payment updates when a webhook overlaps the customer's return, capture or cancellation. Use default order states when the approved or partial capture setting is unset. Count card and loyalty captures together even when the webhook arrives first or only loyalty points are captured. Update the payment after each capture and mark a fully captured order as paid even when a partial invoice exists. Update unpaid backorders after approval, partial capture or full capture. Preserve paid backorders and unrelated merchant-defined order states. Retry a busy order lock once. Return HTTP 503 with Retry-After on webhook lock timeouts and database errors during lock acquisition. Keep the space between long address lines and preserve UTF-8 characters at billing and delivery address boundaries.
- [v.1.1.5] - Stricter validation for payment retry and order status updates. Updated storage of credentials and saved cards, admin payment actions and webhook handling.
- [v.1.1.4] - Compatibility with PrestaShop 9.2.1 and 8.2.9, PHP 8.5. Fix the checkout card-on-file script (JavaScript error on every page, and toggles lost after the one-page checkout reloads the payment step).
- [v.1.1.2] - Fix PHP 8.x compatibility. Add combined status for split (card + loyalty) payments.
- [v.1.1.1] - Finalize 2-phase APPROVED/DECLINED webhook callbacks
- [v.1.1.0] - Added compatbility with version 9.0.x and php 8.4.
- [v.1.0.1] - Added Romanian translation.
