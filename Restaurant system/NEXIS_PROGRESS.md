# Nexis — Progress

Last updated: 2026-12-20 (architecture audit). Details: `NEXIS_ARCHITECTURE_AUDIT.md`, `NEXIS_SECURITY_FINDINGS.md`.

## Accounting status (verified in the repo)

There were no accounting progress documents in this repository, on any branch, in the stash, or in earlier Claude sessions for this project. The reported "Prompt 06 (reconciliation) done, Prompt 07 (financial statements) next" does **not** match the code:

| Reported prompt | Actual state |
|---|---|
| Ledger core (double entry, hash chain, immutability, voids, period locks) | Built; gaps ACC-02, ACC-04, ACC-06, ACC-07 |
| Business-event postings | Built except subscription upfront (ACC-01) |
| Settlements (COD, rider, supplier, VAT, bank) | Not built (ACC-05) |
| 06 Reconciliation | **Not built** |
| 07 Financial statements | Only the P&L endpoint exists; trial balance and balance sheet are not built |

So the next accounting work is not Prompt 07. It is fixing ACC-01…04, then settlements, then reconciliation, then statements (see the prompt order below).

## Module status

| Module | Status |
|---|---|
| Ordering, quotas, BOM, alarms | Done |
| TrxID payments, COD, MFS mode switch | Done |
| Official bKash/Nagad API | Stub (by design) |
| Refunds | Missing |
| Meal subscriptions | Calendar done; payment missing (broken) |
| Rider delivery, GPS, rewards | Done |
| Ledger | Partial |
| Reconciliation / statements | Missing (P&L only) |
| Restaurant PC (Electron) | Done (hybrid only) |
| DCC (Electron) | Done; read-only plus a repair whitelist |
| Customer PWA + Flutter customer, rider, manager | Done |
| Flutter kitchen | Shell only |
| FCM push | Missing (Web Push only) |
| SMS gateway | Missing (log only) |

## Prioritized implementation plan

| # | Prompt | Fixes | Main files |
|---|---|---|---|
| 1 | Commit and push the current work | REL-01 | git only |
| 2 | Lock down `desk/*` by setup type and token ability; stop OTP codes reaching logs outside local | SEC-01, SEC-02 | `routes/api.php`, `DeskController`, `SendSms`, tests |
| 3 | Meal-plan payment: pay → approve → `active` → `postSubscriptionUpfront`; recognize only paid plans | ACC-01 | `SubscriptionService`, `SubscriptionController`, `TrxIdGateway`, `MorningPrep`, ledger tests |
| 4 | Full void and refund: reverse the order's COGS/commission/stock with the sale; refund record and refund-owed liability for rejected-after-payment TrxIDs | ACC-02, ACC-03 | `DeskController::reverse`, `OrderService::cancel`, ledger service, new refunds migration |
| 5 | Period-lock management (owner + second-manager PIN) and hash coverage of void fields | ACC-04, ACC-06 | ledger service, new controller route, migration for hash v2 |
| 6 | Settlements: COD deposit, rider payout, supplier payment, VAT remittance, SIM→bank transfer; bank/equity/opening-balance accounts | ACC-05 | ledger service, new accounts migration, Manager app / Restaurant PC screens |
| 7 | Reconciliation (the real Prompt 06): SIM statement vs payments, COD per rider, cash drawer close | ACC-09 | new service and tables, reports |
| 8 | Financial statements (Prompt 07): trial balance, balance sheet, P&L, cash summary; cache the chain check | ACC-08, ACC-09 | `DeskController` reports or a new `ReportsController` |
| 9 | MariaDB 11.4 parity: run the suite and the test server on MariaDB; prove triggers and CHECKs | ACC-07, REL-06 | `phpunit.xml`, `.env` (test PC only) |
| 10 | Manager app alongside the Restaurant PC in hybrid; Manager app voids/inventory/reports | REL-04 | `AuthController::staffLogin`, `mobile/apps/manager` |
| 11 | Kitchen Flutter app (queue, status, handover) | REL-03 | `mobile/app`, new `apps/kitchen`, `GET kitchen/orders` |
| 12 | DCC: gate `run_migrations` on backup age + confirmation; fix the flaky DCC test | SEC-04, REL-05 | `DccController`, `dcc/test` |
| 13 | FCM push for Flutter apps; SMS gateway | REL-03, SEC-02 | `SendCustomerPush`, `SendSms`, `mobile/packages/core` |
| 14 | Cleanup: boilerplate, `isp` vertical, manifest colour, PIN length | Duplicates list | small |
