# Aluria Schema Addendum — v55: FX journal correction (P0-1) — PENDING, not applied

**Status: PENDING.** This is a tracking doc for a production data-correction case that is **not yet executed**.
No UPDATE has been run against `aluria` (prod). Do not run one without accountant sign-off — see "Blocking" below.

## Background

Audit finding P0-1 (`docs/AUDIT_EKSPOR_IMPOR_ALURIA.md` in the VenkenReact repo, §5.1): `postPurchaseInvoiceRecognition()`
and `postFinancePaymentSettlement()` posted the invoice/payment's face-value amount straight to the General Journal
without multiplying by `kurs` / `exchange_rate`. A USD 10,000 invoice at kurs 15,500 got posted as Rp 10,000 instead
of Rp 155,000,000.

**Code fix (already shipped, 2026-12-02):**
- `v2/purchase/purchase-invoice/index.php` — `postPurchaseInvoiceRecognition()` now converts by `kurs`.
- `v2/finance/finance-payment/index.php` — `postFinancePaymentSettlement()` now converts by `exchange_rate`.
- `VenkenReact: src/main/page/purchase/DetailPurchaseInvoice.js` — the "revise after reject" kurs input used free
  text + `parseFloat`, which misreads an Indonesian-formatted "16.000" (meant as 16,000) as `16`. This is very likely
  the source of the suspiciously small kurs values found in prod (see below). Fixed to use the same
  `formatDecimalInputIDR`/`parseDecimalInputIDR` helpers the rest of the form uses.

These three fixes only affect **invoices/payments approved from now on**. They do nothing to journals already posted
in `aluria` (prod) — that's what this doc tracks.

## What's wrong in prod today

Company `cmp7738323d94503bbc` (Venken). Found via `v2/scripts/fx_journal_correction_dryrun.php` (read-only, run
directly against `aluria` on 2026-12-02):

| | Count |
|---|---|
| Posted GL entries (purchase_invoice recognition + finance_payment settlement) with a currency mismatch | 71 |
| ...of which kurs/rate looks real (plain numeric, ≥ 100) — safe to compute a correction for | 42 |
| ...of which kurs/rate looks truncated (2–19) — likely the parseFloat bug above; **true rate is unknown** | 29 |
| Total understatement on Hutang Usaha / Kas from the 42 "clean" rows | **≈ Rp 36,874,159,189** |

Full row-by-row detail (invoice number, linked PO number, stored kurs, posted amount, correct amount, diff) is in
`v2/scripts/fx_journal_correction_dryrun.php`'s output — export with `--xlsx=path.xlsx` or `--csv=path.csv`. A copy
was handed to the user as `~/Desktop/FX_Journal_Correction_Dryrun.xlsx` on 2026-12-02.

Example: invoice `IPHS20250428` posted Hutang Usaha = Rp 121,100; at its stored kurs (2291) it should be
Rp 277,478,100.

## Blocking — why nothing has been corrected yet

1. **29 of 71 rows have an untrustworthy kurs** (single/double-digit values like 2, 15, 16, 17, 19). The correction
   formula (`corrected = face_value × kurs`) can't be trusted for these until someone confirms the real rate against
   the original supplier invoice/payment receipt. Guessing (e.g. assuming "16" meant "16000") risks introducing a
   different wrong number.
2. Even for the 42 "clean" rows, correcting posted General Journal entries for a live company's books requires the
   client's accountant to review and approve first (per the roadmap's own F0-2 criteria — "Akuntan klien bisa melihat
   daftar jurnal yang akan dikoreksi beserta nilainya sebelum menyetujui"). This changes historical financials; it is
   not a decision for engineering to make unilaterally.
3. Correcting a `purchase_invoice` recognition entry and its related `finance_payment` settlement entries together,
   for partially-paid invoices, needs the realized FX gain/loss leg (kurs at invoice time vs. kurs at payment time)
   to balance cleanly — there's currently no "Selisih Kurs" default account flag in `account_code` to post that to.
   Adding one is itself a small schema change (new `is_default_*` flag, following the `v50` pattern) that hasn't
   been scoped yet.

## Next steps (not started)

- [ ] Get the 29 flagged invoices/payments in front of Venken's accountant (or whoever entered them) to confirm the
      real kurs/exchange_rate for each — the dry-run XLSX's "Perlu Review" rows.
- [ ] Decide whether to add an `is_default_exchange_difference` account flag (schema change) before correcting, so
      realized FX gain/loss has somewhere to post, or accept posting straight corrections without that leg for now.
- [ ] Once kurs values are confirmed and the above is decided, write the actual correction SQL (temp-table pattern
      like `v50`, preview query first) and get it approved before running on `aluria`.
- [ ] Re-run `v2/scripts/fx_journal_correction_dryrun.php` after any correction to confirm the mismatch count drops
      to 0 for the rows that were fixed.

## How to re-check current state

```bash
php v2/scripts/fx_journal_correction_dryrun.php                       # console report
php v2/scripts/fx_journal_correction_dryrun.php --xlsx=report.xlsx    # same, as Excel
php v2/scripts/fx_journal_correction_dryrun.php --company=<id>        # scope to one company
```

Read-only. It never runs INSERT/UPDATE/DELETE.
