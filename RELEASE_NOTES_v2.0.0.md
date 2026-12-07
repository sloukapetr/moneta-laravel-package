# Release Notes: 2.0.0

Not tagged yet. Petr tags and pushes this release.

## Summary

Major release because PHP 8.2 and Laravel 11 and 12 are no longer supported. The Moneta client API is unchanged. The package now registers the `moneta` driver for `bank-core-laravel-package`.

## Highlights

- PHP ^8.3 and Laravel 13 only.
- Dependency `sloukapetr/bank-core-laravel-package` (`dev-main` until 1.0.0 is on Packagist, then `^1.0`).
- Driver name `moneta`. Capabilities: transactions, balances, accounts, payments, payment status.
- `credentials['token']` or a profile (`meta['profile']` or `credentials['profile']`). No fallback to the configured API token.
- Payments are prepared for a signature in Internet Banking. `moneta.bank.payment_mode` is `batch` (default) or `onebyone`.
- Express and instant priorities, and batches over 200 payments, are rejected before the HTTP call.

## Upgrade Notes

- Move the application to PHP 8.3+ and Laravel 13 before requiring `^2.0`.
- Install `sloukapetr/bank-core-laravel-package`. This package requires `dev-main` until 1.0.0 is published, so the application needs that branch (or `minimum-stability: dev`) as well.
- `TransactionData::$amount`, `BalanceData::$value` and absolute `amountMinor` on the Moneta DTOs stay. Bank-core `Transaction` and `Balance` amounts are signed minor units (`DBIT` is negative).
- Statement download stays on `Moneta::statements()`. The driver does not implement `StatementSource`.
- Who may submit payments is the application's decision. The package exposes every operation the API allows.

## Validation

- `composer validate --strict`
- `composer test`
