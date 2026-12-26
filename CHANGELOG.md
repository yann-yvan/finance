# Changelog

## Unreleased

### Fixed

- Dohone pay-in notification: `rI` is decoded (`Notification::payInTransactionId()`) before looking the transaction up,
  so the 28-character reference sent by the web payment / request to pay of `dohone/payment` ^1.1 is found instead of
  answering "Order not found" to a paid customer. The hash is checked on `rI` as received (`Notification::verifyPayIn()`);
  the plain UUID of `payWithAPI()` still works.

## 2.4.0

Requires `dohone/payment` ^1.1 (Dohone API Exchange): composer refuses an older version installed next to it.
Tested against a faked Dohone API only, not yet on the Dohone sandbox.

### Changed

- Dohone payouts are asynchronous. `withdrawal()` sends the notify URL (`withdrawalNotificationUrl()`; Dohone used to
  call `APP_URL`) and reads the cash_in state: `ACCEPTED` completes the transaction at once with the Dohone reference,
  `PENDING` or `UNKNOWN` (timeout, 5xx or unreadable answer after sending) leaves it PENDING with the reference when there is one, anything else
  fails it. `isSuccess()` alone now only means that Dohone took the request, so it no longer completes a payout.
- The Dohone payout notification (GET `transID`, `amount`, `refTrans`, `status`, `Hash`) settles it: `transID` is
  decoded back to the transaction id, a bad `Hash` is rejected and audited, `SUCCESS` completes it with `refTrans`,
  `CANCELED` fails it (the amount is no longer reserved). An authenticated `SUCCESS` for another amount leaves it
  PENDING with a critical log: the money left, failing it would give it back to the wallet.
- `finance:expire-pending` never cancels a payout the provider may still pay
  (`PaymentProviderGateway::mayExpire()`, false for Dohone withdrawals). Output:
  `X pending transaction(s) canceled, Y skipped (A acknowledged, W awaiting provider, F failed)`; those rows do not
  change the exit code and wait for their notification or a human.
- Such payouts stay reserved beyond `FINANCE_PENDING_RESERVATION_TTL`: an older pending Dohone payout used to free its
  amount after an hour, and it could be withdrawn a second time.

## 2.3.0

### Added

- `finance.pending_expiry_minutes` (`FINANCE_PENDING_EXPIRY_MINUTES`, default 10080 = 7 days): how long a transaction
  may stay PENDING before `finance:expire-pending` cancels it. `--minutes` still overrides it; a published config
  without the key keeps 7 days.

## 2.2.0

### Added

- `finance.api_prefix` (`FINANCE_API_PREFIX`, default `api`): the API routes are served under `{api_prefix}/{prefix}`
  instead of the hard-coded `api/{prefix}`. `finance.prefix` now reads `FINANCE_ROUTE_PREFIX` (default `finance`).
  Either may be empty; surrounding slashes are ignored. Defaults keep `api/finance`, and a published config without
  `api_prefix` keeps `api`. Callback URLs follow, so update them at your providers when you change a prefix.

## 2.1.1

### Fixed

- `finance:expire-pending` sorted on `created_at` while paging with `chunkById` (id > last id): pages overlapped, so
  some transactions were seen twice (wrong `skipped` count) and others were left PENDING until the next run. The
  command now pages on the id only, and each transaction is seen exactly once per run.

## 2.1.0

### Added

- `finance.integrity.acknowledged`: legacy transactions whose signature failure was investigated, as id => reason.
  `finance:verify-integrity` reports them as warnings and counts them in `acknowledged_transactions`; the chain,
  wallets and balances are still verified.
- `finance.integrity.acknowledged_mode` (`FINANCE_INTEGRITY_ACKNOWLEDGED_MODE`): `rounding` (default) accepts an entry
  only when its signatures verify with the `start_log` amount rounded to the stored one (amounts signed with
  6 decimals before 2.0); `any` accepts every listed id.
- Warnings for listed ids that no longer exist or whose signature verifies again.

### Fixed

- `finance:expire-pending` no longer stops at the first transaction it cannot cancel (e.g. a
  `CompromisedTransactionException` on a start signature that fails): each failure is logged (id and reason only),
  counted, and the command goes on. Output: `X pending transaction(s) canceled, Y skipped (A acknowledged, F failed)`.
  Exit code 1 only when a non-acknowledged transaction failed.
- Acknowledged PENDING transactions are skipped by `finance:expire-pending` and stay PENDING, untouched. Canceling them
  would compute a checksum over a start signature that fails, which amounts to re-signing them and would erase the
  proof; skipping keeps the original signature, and a PENDING row counts in no balance. A listed id that the
  `rounding` mode does not accept is still attempted and reported as a failure.

## 2.0.0

- Signature v3 (HMAC-SHA256 with `FINANCE_SIGNATURE_KEY`, key id and rotation); v1 and v2 rows are still verified.
- Hash chain, signed audit log and the `finance:verify-integrity`, `finance:seal-history` and `finance:expire-pending`
  commands.
- Atomic, idempotent finalization; pending debits reserved while checking a new debit.
- Translatable `display` (`TransactionDisplay`, signed) and indexed tags (`tagged()`, `taggedAny()`).
- No runtime dependency on nycorp/lite-api; same JSON responses.
