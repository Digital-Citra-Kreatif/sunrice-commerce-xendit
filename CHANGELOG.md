# Changelog

## 0.2.3 (2026-12-31)

- **The settings form says in plain words whether Xendit is connected**, for tests or for real
  payments, what the Sandbox switch does, and when real payments still need their keys before it is
  switched off. The names of the keys and the webhook address are in [docs/setup.md](docs/setup.md).
- The Xendit line in Features says what customers can pay with, also in Indonesian.

## 0.2.2 (2026-12-06)

- The **Sandbox (test mode)** switch shows on for a method that was never saved, as it runs; it
  showed off, so saving the form unchanged switched the method to live.

## 0.2.1 (2026-12-06)

- The settings form's status line ("Not configured: add … to .env") and the refund refusal read in
  Indonesian for staff whose panel language is Bahasa Indonesia (`resources/lang/id.json`).

## 0.2.0 (2026-12-06)

Needs Sunrice Commerce 0.6 (`sunrice/commerce` `^0.6`, Sunrice 0.8). Update with
`composer require sunrice/commerce-xendit:^0.2 -W`. No migration. Store owners: see
[docs/setup.md](docs/setup.md) for keys, the webhook URL and the go-live checklist.

- **Breaking**: no Xendit SDK. `XenditSdkClient` and `xendit/xendit-php` (and its Guzzle 7 pin) are
  gone; `XenditHttpClient` is bound instead, with connect/total timeouts and retries.
  `XenditClient` gains `expireInvoice()` and `refund()`.
- **Mode and invoice checks**: callbacks must carry the token of the payment's own mode and name the
  payment's invoice; a test payment can never pay a live order.
- **Mismatches** (partial or over payment, another currency) are noted on the timeline and answered
  `200` (ignored), never recorded as paid.
- **Expiring invoices**: when Commerce cancels or expires a Xendit payment, a queued job expires the
  invoice at Xendit (`SupportsCancel`).
- **No duplicate invoices** after a lost answer: the invoice is looked up by `external_id` first.
- **Refunds from the admin** through Xendit's Refund API for e-wallets, cards, QRIS and direct debit;
  virtual accounts and retail outlets are refused with a clear message.
- **Failover**: 3 failed invoices within 5 minutes take Xendit off checkout for 5 minutes.
- **Health check** "Xendit payments" (Not configured / switched on without keys / test mode in
  production / down); the settings form starts with the same status line.
- Callback data kept on the payment is a whitelist.
- Docs: [docs/setup.md](docs/setup.md); tests with `Http::fake()` and Xendit's documented payloads.

## 0.1.3 (2026-11-21)

Works with Sunrice Commerce 0.4 (and Sunrice 0.8) as well as 0.1 to 0.3 (`sunrice/commerce`
`^0.1 || ^0.2 || ^0.3 || ^0.4`). No code changes. Update with `composer update sunrice/commerce-xendit`.

## 0.1.2 (2026-11-19)

Works with Sunrice Commerce 0.3 as well as 0.1 and 0.2. No code changes: commerce 0.3's deposits
work as they are, and the README covers the scheduler, deposits, refunds and troubleshooting.

- README: the scheduler as the webhook safety net, deposits, and troubleshooting with the webhook
  log, plus recording Xendit refunds by hand.

Works with Sunrice Commerce 0.3 (`sunrice/commerce` `^0.1 || ^0.2 || ^0.3`). Its deposits need no
change here: the deposit and the balance are separate payments, each with its own invoice
for its own amount. Tests cover a deposit order end to end (skipped on commerce 0.1 and 0.2).

## 0.1.1 (2026-11-07)

Works with Sunrice Commerce 0.2 (`sunrice/commerce` `^0.1 || ^0.2`) as well as 0.1. Nothing else changes.

## 0.1.0 (2026-11-06)

The first release, moved out of commerce into its own package. Needs Sunrice Commerce 0.1
(`sunrice/commerce`, on `sunrice/admin` and `sunrice/cms` 0.6), PHP 8.4,
Laravel 13 and `xendit/xendit-php` 7.x (Guzzle 7). Its settings page is Settings → Store →
Payments → Xendit, at `/admin/commerce/settings/payments/xendit`.

Renamed before the first release to match the other commerce packages (`sunrice/commerce-biteship`):
the package is `sunrice/commerce-xendit` (was `sunrice/xendit`), the namespace
`Sunrice\CommerceXendit\` (was `Sunrice\Xendit\`), the config `config/commerce-xendit.php` with key
`commerce-xendit` and publish tag `commerce-xendit-config` (were `xendit` and `xendit-config`), and
the repository
[sunrice-commerce-xendit](https://github.com/Digital-Citra-Kreatif/sunrice-commerce-xendit). The
module and method key stay `xendit`, so the webhook URL and the `.env` keys are unchanged.

- The `xendit` module (Payments; needs `payments`, off by default) and the Xendit method, key
  `xendit`: a Xendit invoice with a redirect (virtual accounts, e-wallets, QRIS, cards, retail
  outlets) in IDR, PHP, THB, VND or MYR.
- The invoice is created once per payment, with the payment's amount, the customer's email, the
  return URL and a duration up to the payment deadline; paying again reuses it.
- Invoice webhooks at commerce's `/commerce/webhooks/xendit`, verified by `x-callback-token`:
  `PAID` and `SETTLED` paid (the amount checked against the payment), `EXPIRED` expired, `PENDING`
  pending. The return and the status check read the invoice.
- Live and test keys in `.env` (`config/commerce-xendit.php`, publish tag
  `commerce-xendit-config`); the method's Sandbox switch picks the test ones.
- SDK calls behind `Gateways\XenditClient`, swappable in the container.
