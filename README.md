# KramKit Checkout Paytrail

This optional Magento 2 module adds the official Paytrail hosted payment page to KramKit Checkout. Shoppers choose Paytrail in Magento and choose their bank, card, or other eligible payment method on Paytrail's page. The official Paytrail plugin creates the payment and manages the return, callback, and order status. [Paytrail for Adobe Commerce](https://github.com/paytrail/paytrail-for-adobe-commerce#usage) · [Paytrail payment methods](https://www.paytrail.com/en/payment-methods)

## Install with Composer

This release candidate is for staging and provider sandbox testing. From your staging Magento project root, install the exact candidate with Composer.

```sh
composer require 'kramkit/module-checkout-paytrail:0.1.0-rc.1'
```

## Requirements and setup

1. Install `paytrail/paytrail-for-adobe-commerce:~2.3.2` and KramKit Checkout 0.6.2 or a later 0.6 release. Install `kramkit/module-checkout-paytrail` through your Magento release process, or extract the module into `app/code/KramKit/CheckoutPaytrail`.
2. Enable `KramKit_CheckoutPaytrail` alongside `Paytrail_PaymentService` and `KramKit_Checkout`, then run Magento's setup and deployment steps.
3. Configure and enable Paytrail under **Stores > Configuration > Sales > Payment Methods > Paytrail for Adobe Commerce** for the relevant store scope. Set **Payment method selection on a separate page** to **Yes**, and save the merchant credentials through the Paytrail settings.
4. Allow the `paytrail` method in KramKit Checkout at the same scope. Paytrail's hosted flow supports EUR orders. Magento and the Paytrail plugin continue to apply their cart and country rules. [Paytrail payment API](https://docs.paytrail.com/)

## Checkout and fallback

- The bridge waits for Magento to place the order, then uses a one-use checkout session reference to pass the pending order to the official Paytrail redirect. The hosted page displays the provider methods configured for the merchant and available for that purchase.
- Use standard Magento checkout for the in-checkout provider list, saved cards, pay-and-save, recurring payments, and the inline Apple Pay button.
- If Paytrail cannot start the payment, the official plugin handles cancellation and cart recovery. If the hosted redirect cannot be opened, KramKit returns the shopper to the cart with a prompt to check the order before trying again.

Use Paytrail's public test account to place a guest order and a signed-in order in EUR. Verify the amount on the hosted payment page, the completed order status after returning, and the cart after a canceled payment. Keep the official Paytrail return and callback routes available.

## Third-party software

KramKit develops this extension independently. Product names identify compatible services and software. The trademarks belong to their respective owners. References to these products do not imply sponsorship or endorsement. The [MIT license](LICENSE) covers KramKit code. Each external package or service retains its own terms.
