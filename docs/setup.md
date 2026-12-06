# Xendit: setup, webhook and go-live

A store-owner's checklist for `sunrice/commerce-xendit` 0.2: test mode first, then live. The
README explains how the method works; this page is what to do, in order. On Furnishop, Xendit is
the **backup** to Midtrans: same steps, placed second in the payment order.

## 1. Install (the developer)

```bash
composer require sunrice/commerce-xendit:^0.2
php artisan config:cache
```

No migrations. Until both keys are set the method stays hidden at checkout and the dashboard's
health card says **Xendit payments: Not configured**.

## 2. Test keys

In the [Xendit dashboard](https://dashboard.xendit.co), switch to **Test mode** (toggle at the top):

1. **Settings → Developers → API Keys → Generate secret key**: name it after the store, give
   **Money-in: Write** (invoices) and **Refunds: Write**. Copy the key (`xnd_development_…`); Xendit
   shows it once.
2. **Settings → Developers → Webhooks**: copy the **Webhook verification token**.
3. Put both in the site's `.env` (never in the admin, chat or email):

   ```dotenv
   XENDIT_SANDBOX_SECRET_KEY=xnd_development_…
   XENDIT_SANDBOX_CALLBACK_TOKEN=…
   ```

4. `php artisan config:cache`.

## 3. Webhook URL (paste in the dashboard)

Same Webhooks page (still in Test mode), **Invoices → Invoice paid** (Xendit sends paid and expired
invoice callbacks there):

```
https://<your-store>/commerce/webhooks/xendit
```

For Furnishop staging: `https://furnishop.stag.demo-ku.com/commerce/webhooks/xendit`. Use
**Test and save**: Xendit's test call answers `200` (logged as an unknown reference, which is fine).
Only the Invoices webhook is needed; Fixed Virtual Account, e-wallet and refund webhooks stay empty
(payments arrive through the invoice). The success/failure redirect needs no setting.

## 4. Switch it on

1. Admin → Settings → Store → **Features**: turn on **Xendit** (group Payments).
2. Settings → Store → **Payments → Xendit**: switch it on, keep **Sandbox (test mode)** on, set the
   title and instructions. The help text says "Configured (sandbox)" and which keys are set (never
   their values).
3. Settings → Store → Payments: order the methods. Midtrans first, Xendit second gives "Midtrans
   primary, Xendit backup"; shoppers see both, and only Xendit while Midtrans is down.

## 5. Test in test mode

Pay test invoices from the invoice page (Xendit's test mode shows "Simulate payment" for virtual
accounts and retail outlets; e-wallets use the test phone numbers in Xendit's docs). Check:

| Try | Expected |
| --- | --- |
| BCA virtual account, simulate payment | Order → Processing, Paid |
| Resend the callback from the dashboard (Webhooks → logs → Resend) | Nothing changes (duplicate) |
| Cancel the order on My Account | Order cancelled, stock back; the invoice shows Expired at Xendit |
| Pick Xendit, then switch to bank transfer on the pay page | The Xendit invoice is expired; the transfer gets its unique code |
| OVO / ShopeePay, refund part from the order page through Xendit | Refund recorded; Xendit shows it |

## 6. Go-live checklist

- [ ] Xendit account activated (business verification done), the channels you want enabled.
- [ ] In **Live mode**: a secret key (`xnd_production_…`, Money-in write, Refunds write) and the live
      Webhook verification token in `.env` as `XENDIT_SECRET_KEY` and `XENDIT_CALLBACK_TOKEN`, then
      `php artisan config:cache`.
- [ ] Live mode → Webhooks → Invoices paid = `https://<your-store>/commerce/webhooks/xendit`.
- [ ] Settings → Store → Payments → Xendit: **Sandbox off**; the help text says "Configured (live)".
- [ ] Scheduler (`* * * * * php artisan schedule:run`) and queue worker running.
- [ ] One real small payment and its refund, end to end.
- [ ] Health card / `php artisan commerce:doctor`: "Xendit payments: Live".

Test payments stay test payments: after the switch, a test-mode callback for them is refused.

## Failover

When Xendit can't create an invoice the shopper is told so and can pick another method (Commerce ≥
0.6.58 words it "Xendit isn't responding right now… You haven't been charged."); the order stays
unpaid with no invoice, so nothing can be paid twice. After 3 failures within 5 minutes Xendit is
taken off checkout for 5 minutes (`XENDIT_FAILOVER_THRESHOLD`, 0 = off; `XENDIT_FAILOVER_COOLDOWN`).
An invoice whose answer was lost in a timeout is found by its `external_id` before a new one is made.

## Timeouts and retries

Connect 5 s, answer 15 s, two quick retries on no answer or a 5xx (`XENDIT_CONNECT_TIMEOUT`,
`XENDIT_TIMEOUT`, `XENDIT_RETRIES`); creating invoices is never retried blindly (lookup first).
Errors are logged with the reference and Xendit's error code, never the secret key.
