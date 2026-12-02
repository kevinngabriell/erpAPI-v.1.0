<?php
/**
 * F0-2 dry-run: finds General Journal entries posted before the P0-1 fix
 * (purchase_invoice recognition + finance_payment settlement) that were posted
 * at face value in the invoice/payment currency instead of being converted to
 * IDR by kurs/exchange_rate, and reports the correct amount vs. the diff.
 *
 * READ-ONLY. This script runs no INSERT/UPDATE/DELETE — it only SELECTs and
 * prints a report. Do not turn its output into an automatic UPDATE script
 * without an accountant reviewing each row first; see the "needs_review" flag
 * below for rows whose kurs itself looks wrong, not just unconverted.
 *
 * Usage: php v2/scripts/fx_journal_correction_dryrun.php [--csv=out.csv] [--xlsx=out.xlsx] [--company=<company_id>]
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

$opts = getopt('', ['csv:', 'xlsx:', 'company:']);
$csv_path   = $opts['csv'] ?? null;
$xlsx_path  = $opts['xlsx'] ?? null;
$company_id = $opts['company'] ?? null;

$conn = new mysqli('100.98.160.119', $_ENV['DB_USER'], $_ENV['DB_PASS'], 'aluria', 3306);
if ($conn->connect_error) {
    fwrite(STDERR, "DB connection failed: {$conn->connect_error}\n");
    exit(1);
}

// A kurs/exchange_rate below this is almost certainly not a real IDR rate — it's
// either "not filled in" (0, meaning the invoice/payment really is in IDR) or a
// value mangled by the DetailPurchaseInvoice.js revise-kurs bug fixed alongside
// this script (typing "16.000" got parsed as 16 instead of 16000 by parseFloat).
// Rows in this bucket are reported as needs_review, not auto-corrected.
const PLAUSIBLE_KURS_FLOOR = 100;

function effectiveRate(float $raw): array {
    if ($raw <= 0) return [1.0, false];              // not filled -> treated as IDR, not valas
    if ($raw < PLAUSIBLE_KURS_FLOOR) return [$raw, true]; // suspiciously small -> needs manual review
    return [$raw, false];
}

function moneyFmt($n): string {
    return number_format((float)$n, 2, '.', ',');
}

$rows = [];

// ── Purchase invoice recognition (Hutang Usaha + Beban) ──────────────────────
$company_filter = $company_id ? "AND pi.company_id = '" . $conn->real_escape_string($company_id) . "'" : '';
$result = $conn->query("
    SELECT pi.id, pi.invoice_display_number, pi.kurs, gj.id AS journal_id, po.po_display_number,
           (SELECT SUM(pii.total) FROM purchase_invoice_item pii WHERE pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL) AS total_fc,
           (SELECT ABS(gjd.amount) FROM general_journal_detail gjd WHERE gjd.general_journal_id = gj.id LIMIT 1) AS posted_amount
    FROM purchase_invoice pi
    JOIN general_journal gj ON gj.source_module = 'purchase_invoice' AND gj.source_document_id = pi.id AND gj.deleted_at IS NULL
    LEFT JOIN purchase_order po ON po.id = pi.purchase_order_id
    WHERE pi.deleted_at IS NULL $company_filter
    ORDER BY pi.company_id, pi.created_at
");
while ($r = $result->fetch_assoc()) {
    $total_fc = (float)($r['total_fc'] ?? 0);
    if ($total_fc <= 0) continue;
    [$rate, $needs_review] = effectiveRate((float)$r['kurs']);
    $corrected = round($total_fc * $rate, 2);
    $posted    = (float)$r['posted_amount'];
    $diff      = round($corrected - $posted, 2);
    if (abs($diff) < 0.01) continue; // already correct (kurs is 1/unused, or already fixed)

    $rows[] = [
        'keterangan'   => 'Pengakuan Hutang (invoice pembelian disetujui)',
        'no_invoice'   => $r['invoice_display_number'],
        'no_po'        => $r['po_display_number'] ?? '-',
        'journal_id'   => $r['journal_id'],
        'raw_kurs'     => $r['kurs'],
        'used_rate'    => $rate,
        'face_value'   => $total_fc,
        'posted_idr'   => $posted,
        'corrected_idr'=> $corrected,
        'diff_idr'     => $diff,
        'needs_review' => $needs_review ? 'YA - kurs terlihat salah ketik (kurang nol), konfirmasi kurs asli dulu' : '',
    ];
}

// ── Finance payment settlement (Kas/Bank vs Piutang/Hutang) ──────────────────
$company_filter = $company_id ? "AND fp.company_id = '" . $conn->real_escape_string($company_id) . "'" : '';
$result = $conn->query("
    SELECT fp.id, fp.invoice_number, fp.paid_amount, fp.exchange_rate, gj.id AS journal_id, po.po_display_number,
           (SELECT ABS(gjd.amount) FROM general_journal_detail gjd WHERE gjd.general_journal_id = gj.id LIMIT 1) AS posted_amount
    FROM finance_payment fp
    JOIN general_journal gj ON gj.source_module = 'finance_payment' AND gj.source_document_id = fp.id AND gj.deleted_at IS NULL
    LEFT JOIN purchase_invoice pi ON pi.invoice_display_number = fp.invoice_number AND pi.company_id = fp.company_id AND pi.deleted_at IS NULL
    LEFT JOIN purchase_order po ON po.id = pi.purchase_order_id
    WHERE fp.deleted_at IS NULL $company_filter
    ORDER BY fp.company_id, fp.payment_date
");
while ($r = $result->fetch_assoc()) {
    $paid_fc = (float)$r['paid_amount'];
    if ($paid_fc <= 0) continue;
    [$rate, $needs_review] = effectiveRate((float)($r['exchange_rate'] ?? 0));
    $corrected = round($paid_fc * $rate, 2);
    $posted    = (float)($r['posted_amount'] ?? 0);
    $diff      = round($corrected - $posted, 2);
    if (abs($diff) < 0.01) continue;

    $rows[] = [
        'keterangan'   => 'Pembayaran ke Supplier',
        'no_invoice'   => $r['invoice_number'],
        'no_po'        => $r['po_display_number'] ?? '-',
        'journal_id'   => $r['journal_id'],
        'raw_kurs'     => $r['exchange_rate'],
        'used_rate'    => $rate,
        'face_value'   => $paid_fc,
        'posted_idr'   => $posted,
        'corrected_idr'=> $corrected,
        'diff_idr'     => $diff,
        'needs_review' => $needs_review ? 'YA - kurs terlihat salah ketik (kurang nol), konfirmasi kurs asli dulu' : '',
    ];
}

// ── Report ────────────────────────────────────────────────────────────────────
$clean   = array_filter($rows, fn($r) => $r['needs_review'] === '');
$flagged = array_filter($rows, fn($r) => $r['needs_review'] !== '');

printf("%-24s %-16s %-12s %10s %18s %18s %18s  %s\n",
    'no_invoice', 'no_po', 'raw_kurs', 'used_rate', 'posted_idr', 'corrected_idr', 'diff_idr', 'flag');
foreach ($rows as $r) {
    printf("%-24s %-16s %-12s %10s %18s %18s %18s  %s\n",
        mb_strimwidth($r['no_invoice'], 0, 24, ''), mb_strimwidth($r['no_po'], 0, 16, ''), $r['raw_kurs'], $r['used_rate'],
        moneyFmt($r['posted_idr']), moneyFmt($r['corrected_idr']), moneyFmt($r['diff_idr']), $r['needs_review']);
}

echo "\n== Summary ==\n";
echo 'Total GL entries examined with a currency mismatch: ' . count($rows) . "\n";
echo 'Ready to correct once approved (kurs/rate looks real): ' . count($clean) . "\n";
echo 'Needs manual kurs/rate review before correcting: ' . count($flagged) . "\n";
echo 'Total understatement on Hutang/Kas (corrected - posted), clean rows only: Rp '
    . moneyFmt(array_sum(array_column($clean, 'diff_idr'))) . "\n";

if ($csv_path) {
    $fh = fopen($csv_path, 'w');
    fputcsv($fh, array_keys($rows[0] ?? []));
    foreach ($rows as $r) fputcsv($fh, $r, ',', '"', '\\');
    fclose($fh);
    echo "\nCSV written to $csv_path\n";
}

if ($xlsx_path) {
    $headers = ['Keterangan', 'No. Invoice Pembelian', 'No. PO', 'Journal ID', 'Kurs/Rate Tersimpan', 'Kurs yang Dipakai', 'Nilai Asli (mata uang invoice)', 'Ter-posting (IDR)', 'Seharusnya (IDR)', 'Selisih (IDR)', 'Perlu Review'];
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('FX Journal Correction');
    $sheet->fromArray($headers, null, 'A1');
    $sheet->getStyle('A1:K1')->getFont()->setBold(true);
    $sheet->getStyle('A1:K1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $row_num = 2;
    foreach ($rows as $r) {
        $sheet->fromArray([
            $r['keterangan'], $r['no_invoice'], $r['no_po'], $r['journal_id'],
            (float)$r['raw_kurs'], (float)$r['used_rate'], (float)$r['face_value'],
            (float)$r['posted_idr'], (float)$r['corrected_idr'], (float)$r['diff_idr'],
            $r['needs_review'] !== '' ? 'PERLU REVIEW' : '',
        ], null, "A$row_num");
        $row_num++;
    }

    foreach (['G', 'H', 'I', 'J'] as $col) {
        $sheet->getStyle("{$col}2:{$col}" . ($row_num - 1))->getNumberFormat()->setFormatCode('#,##0.00');
    }
    $sheet->getStyle('A1:K' . ($row_num - 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    foreach (range('A', 'K') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    $summary = $spreadsheet->createSheet();
    $summary->setTitle('Summary');
    $summary->fromArray([
        ['Total jurnal yang salah (nilai valas tidak dikali kurs)', count($rows)],
        ['Siap dikoreksi (kurs/rate terlihat valid)', count($clean)],
        ['Perlu review manual dulu (kurs/rate mencurigakan)', count($flagged)],
        ['Total understatement di Hutang/Kas, hanya baris yang siap dikoreksi (Rp)', array_sum(array_column($clean, 'diff_idr'))],
    ], null, 'A1');
    $summary->getStyle('A1:A4')->getFont()->setBold(true);
    $summary->getStyle('B4')->getNumberFormat()->setFormatCode('#,##0.00');
    foreach (['A', 'B'] as $col) {
        $summary->getColumnDimension($col)->setAutoSize(true);
    }

    $spreadsheet->setActiveSheetIndex(0);
    (new Xlsx($spreadsheet))->save($xlsx_path);
    echo "\nXLSX written to $xlsx_path\n";
}
