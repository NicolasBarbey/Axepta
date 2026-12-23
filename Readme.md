# Axepta

This module adds the Axepta payment solution from BNP Paribas to your Thelia shop.

This module supports two payment features :

  - One time payment.
  - Recurring card payments (Subscription), for variable amount and/or frequency.

/!\ Recurring payments for a fixed amount and frequency is not yet supported.

You have to select the operating mode you want to use in the module configuration.
The module does not support both operating modes at the same time

## Requirements

Thelia 3.4.0 or later. Version 2.1.x is the line for Thelia 2.

## Installation

Add it in your main thelia composer.json file

```
composer require thelia/axepta-module
```

## Upgrade from 2.1.x

Before updating from 2.1.4 or older, check the HMAC key in the module configuration: it must be the one the bank gave you for your merchant ID. Versions 2.1.0 to 2.1.4 never used it, so a wrong key could go unnoticed. With a wrong key, payments are refused by the bank or are not confirmed in the shop. In production mode, an empty key and the public demonstration key are refused and the payment method is hidden.

Update the package to 3.0.0: the module keeps its configuration and its data, and needs no reactivation.

After updating, pay a real order of a small amount and check that it is marked as paid.

The back office no longer shows the HMAC and Blowfish keys: leave the fields empty to keep them.

## Usage
* Contact Axepta to create an account, or get test environment parameters (see below).
* Go to the module configuration and add your HMAC key, Blowfish encryption key, and your merchant id (MID).
* Select the payment feature you want to use (One-time payment / Subscription)
* Set the operation mode to production

Documentation : https://docs.axepta.bnpparibas

Test environment parameters : https://docs.axepta.bnpparibas/display/DOCBNP/3DSV2+Test+environment

If you want to test your configuration you can use this credit cards : https://docs.axepta.bnpparibas/display/DOCBNP/Test+Cards+-+Authentication

Axepta is based on Computop Paygate solution, a very detailed documentation is here : https://developer.computop.com/display/EN/Paygate+EN

## Command

When in subscription mode, you can use the `create-axcepta-payment` command to create en new payment. You have to
provide the first order of the subscription, and the order of the new payment.

Exemple : `create-axcepta-payment ORD000000000031 ORD000000000046`

ORD000000000031 is the first payement of the subscription, ORD000000000046 is the new
payment.

The result of the payment, and the potential error message is displayed on, the console.
