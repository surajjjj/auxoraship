# Prepaid wallet

A company recharges first and ships from the balance. Code: `backend/app/Modules/Prepaid`, tables: `database/schema/010_prepaid_wallet.sql`, screens: `web/src/screens/wallet.tsx`.
Do not mix it up with the table `wallets`: that is the balance a company keeps with a courier.

## Switching on

Platform, Wallets. The wallet is off after an update and changes nothing. No rule has a default; it can be switched on only when all are answered.
Companies that exist when the migration runs are **exempt** (no recharge, balance may go below zero). Every later one is **prepaid**.

## When money moves

| Moment | Wallet |
|---|---|
| Booking starts | Price is kept aside (`prepaid_holds`). Too little balance: nothing is sent to the courier |
| Courier gives an AWB | Charged |
| Courier refuses | Nothing is charged; the money is free again |
| Answer unclear | Stays aside until the booking is resolved |
| Courier confirms a cancellation | Paid back, if the rule says so |
| RTO starts | Charged by the rule, once. May go below zero. Needs an active rate card with RTO prices; otherwise staff add it by hand |
| Extra weight | Staff add it by hand |

Test shipments cost nothing. Prices in another currency than INR cannot be booked while the wallet is on.
`prepaid_entries` is append only. A database trigger works out the balance, and the app has no right to write it.

## Razorpay

Keys are saved in Platform, Wallets (encrypted, tried first). Webhook: `https://<address>/public/razorpay`, events `order.paid` and `payment.captured`.
Whatever the browser or webhook says, the server asks Razorpay and counts only a captured payment of the exact amount. The scheduler looks for lost payments for three days.
Only `/pay/*` may load Razorpay's script. A refund made in the Razorpay Dashboard is not noticed: add a "Paid back" entry.

## Open

- Shipments go out on the courier account that is connected in the company itself. If wallet companies should ship on Auxora's accounts, that still has to be built, with prices they cannot change (until then their price edits are blocked, `Prepaid::guardPrices`).
- The rate comparison API still shows the courier's own price beside the wallet price.
- No GST invoice is made for recharges or charges yet.
