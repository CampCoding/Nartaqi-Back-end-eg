<?php

namespace Modules\Courses\Services;

use Illuminate\Support\Facades\DB;
use Modules\Courses\Models\PaymentTransaction;
use Modules\Courses\Models\UserRounds;
use Throwable;

/**
 * Repairs payment rows saved by the old v2 code.
 *
 * Fawaterk v2 answered createInvoiceLink with "invoiceId" but the old code read "invoice_id", so each attempt
 * was saved without its invoice (amount right, shown "started but did not pay"). When the payment went through,
 * the webhook found no row for the invoice and made a second one: paid, amount 0. Pressing "pay" again for the
 * same order often got the same invoice back from Fawaterk, so several attempts can share one invoice.
 *
 * Per invoice, everything becomes one row: the last attempt keeps the invoice, the right amount and the final
 * status; the other attempts and the webhook's row are removed (each kept inside raw_response.merged_duplicates).
 *
 * Paid rows made by the webhook with no attempt behind them are only listed: the Saudi and Egyptian sites share
 * one Fawaterk account and its webhook pointed at one site, so these would be the other site's payments.
 */
class OldInvoicesRepair
{
    private const REPORT_LIMIT = 300;
    private const RETRY_WAITS = [5, 15, 30, 60]; // seconds, when Fawaterk answers 429 (too many requests)

    /** @var callable */
    private $sleep;

    public function __construct(private FawaterkClient $client)
    {
        $this->sleep = fn (float $seconds) => usleep((int) round($seconds * 1000000));
    }

    /** Tests replace the waiting. */
    public function setSleeper(callable $sleep): self
    {
        $this->sleep = $sleep;
        return $this;
    }

    /**
     * @param bool          $apply        false = only report
     * @param bool          $checkGateway also ask Fawaterk (v2, until 31 Dec 2026) about attempts still shown unpaid
     * @param callable|null $progress     fn (string $step, int $done, int $total)
     * @param float         $delay        seconds between two Fawaterk calls
     */
    public function run(bool $apply, bool $checkGateway = false, ?callable $progress = null, float $delay = 1.0): array
    {
        $report = [
            'invoices_restored' => 0,
            'invoices_merged' => 0,
            'rows_removed' => 0,
            'merged' => [],
            'conflicts' => [],
            'webhook_rows_without_attempt' => ['count' => 0, 'rows' => []],
        ];
        $removing = []; // ids of rows folded (or, in a dry run, to be folded) into another row
        $keepers = [];  // invoice id => row id that keeps it
        $planned = [];  // keeper row id => its status after the repair

        // 1. Attempts saved without their invoice (the invoice is in their own creation response), by invoice.
        $groups = [];
        PaymentTransaction::whereNull('invoice_id')->where('raw_response', 'like', '%invoiceId%')
            ->orderBy('id')->select(['id', 'raw_response'])
            ->chunkById(200, function ($rows) use (&$groups) {
                foreach ($rows as $row) {
                    if ($invoiceId = self::invoiceIdOf($row)) {
                        $groups[$invoiceId][] = $row->id;
                    }
                }
            });

        $total = count($groups);
        $done = 0;
        foreach ($groups as $invoiceId => $attemptIds) {
            $done++;
            $invoiceId = (string) $invoiceId;
            $attempts = PaymentTransaction::whereIn('id', $attemptIds)->orderBy('id')->get();
            $holder = PaymentTransaction::where('invoice_id', $invoiceId)->whereNotIn('id', $attemptIds)->first();
            $keeper = $attempts->last();
            $others = $attempts->slice(0, -1)->values();
            if ($holder) {
                $others->push($holder);
            }

            $students = $attempts->pluck('student_id')->push($holder?->student_id)->filter()->map(fn ($s) => (int) $s)->unique();
            if ($students->count() > 1) {
                $report['conflicts'][] = ['invoice_id' => $invoiceId, 'row_ids' => $attempts->pluck('id')->push($holder?->id)->filter()->values()->all(),
                    'student_ids' => $students->values()->all(), 'why' => 'different students on one invoice'];
                $progress && $progress('attempts', $done, $total);
                continue;
            }

            $keepers[$invoiceId] = $keeper->id;
            $planned[$keeper->id] = (string) $keeper->status;
            if ($others->isEmpty()) {
                $report['invoices_restored']++;
                if ($apply) {
                    $keeper->update(['invoice_id' => $invoiceId]);
                }
                $progress && $progress('attempts', $done, $total);
                continue;
            }

            $status = self::mergedStatus($keeper->status, $others->pluck('status')->all(), $holder?->status);
            $planned[$keeper->id] = $status;
            foreach ($others as $other) {
                $removing[$other->id] = true;
            }
            $report['invoices_merged']++;
            $report['rows_removed'] += $others->count();
            if (count($report['merged']) < self::REPORT_LIMIT) {
                $report['merged'][] = [
                    'invoice_id' => $invoiceId, 'kept_id' => $keeper->id, 'removed_ids' => $others->pluck('id')->all(),
                    'removed_paid_zero_row' => $holder ? $holder->id : null,
                    'student_id' => $keeper->student_id, 'amount' => self::money($keeper->amount), 'status' => $status,
                ];
            }
            if ($apply) {
                $this->merge($keeper, $others, $invoiceId, $status);
            }
            $progress && $progress('attempts', $done, $total);
        }
        if ($total === 0 && $progress) {
            $progress('attempts', 0, 0);
        }

        // 2. Rows the old webhook made with no attempt of this site behind them.
        PaymentTransaction::where('raw_response', 'like', '%"webhook_creation"%')->orderBy('id')
            ->chunkById(200, function ($rows) use (&$report, $removing, $keepers) {
                $enrolled = UserRounds::whereIn('payment_id', $rows->pluck('invoice_id')->filter()->all())
                    ->get(['student_id', 'round_id', 'payment_id'])
                    ->groupBy('payment_id');

                foreach ($rows as $row) {
                    if (isset($removing[$row->id]) || in_array($row->id, $keepers, true)) {
                        continue;
                    }
                    $report['webhook_rows_without_attempt']['count']++;
                    if (count($report['webhook_rows_without_attempt']['rows']) < self::REPORT_LIMIT) {
                        $report['webhook_rows_without_attempt']['rows'][] = [
                            'id' => $row->id, 'invoice_id' => $row->invoice_id, 'student_id' => $row->student_id,
                            'round_id' => $row->round_id, 'type' => $row->type, 'currency' => $row->currency,
                            'status' => $row->status, 'created_at' => (string) $row->created_at,
                            'enrolled_here_by_it' => ($enrolled[$row->invoice_id] ?? collect())
                                ->map(fn ($e) => ['student_id' => $e->student_id, 'round_id' => $e->round_id])->values()->all(),
                        ];
                    }
                }
            });

        if ($checkGateway) {
            $report['gateway_check'] = $this->checkGateway($apply, $removing, $keepers, $planned, $progress, $delay);
        }

        return $report;
    }

    /** Attempts still shown unpaid: what Fawaterk says about them now. Paid ones are marked paid (nobody is enrolled here). */
    private function checkGateway(bool $apply, array $removing, array $keepers, array $planned, ?callable $progress, float $delay): array
    {
        $result = ['checked' => 0, 'paid' => 0, 'ended_unpaid' => 0, 'still_pending' => 0, 'errors' => 0,
            'paid_rows' => [], 'error_samples' => []];

        // Which row stands for which invoice (one Fawaterk call per invoice).
        $byInvoice = [];
        PaymentTransaction::whereRaw(PaymentTransaction::SQL_PENDING)->orderBy('id')
            ->chunkById(200, function ($rows) use (&$byInvoice, $removing, $keepers, $planned) {
                foreach ($rows as $row) {
                    $version = ((array) $row->raw_response)['api_version'] ?? 'v2';
                    if (isset($removing[$row->id]) || $version === 'v3') {
                        continue; // folded into another row / v3 rows are checked by the current code
                    }
                    $invoiceId = $row->invoice_id ?: self::invoiceIdOf($row);
                    if (!$invoiceId || !ctype_digit((string) $invoiceId)) {
                        continue;
                    }
                    if (!$row->invoice_id && ($keepers[$invoiceId] ?? null) !== $row->id) {
                        continue; // its invoice group was not repaired (conflict): left for a person
                    }
                    if (!in_array(strtolower(trim($planned[$row->id] ?? 'pending')), ['pending', ''], true)) {
                        continue; // a dry run: the merge will already make it paid / failed
                    }
                    $byInvoice[(string) $invoiceId] = $row->id;
                }
            });

        $total = count($byInvoice);
        $done = 0;
        foreach ($byInvoice as $invoiceId => $rowId) {
            $done++;
            if ($done > 1 && $delay > 0) {
                ($this->sleep)($delay);
            }
            $result['checked']++;

            try {
                $payment = $this->askFawaterk((string) $invoiceId);
            } catch (Throwable $e) {
                $result['errors']++;
                if (count($result['error_samples']) < 5) {
                    $result['error_samples'][] = ['id' => $rowId, 'invoice_id' => (string) $invoiceId, 'error' => mb_substr($e->getMessage(), 0, 200)];
                }
                $progress && $progress('gateway', $done, $total);
                continue;
            }

            $row = PaymentTransaction::find($rowId);
            $raw = (array) $row->raw_response;
            if ($payment['paid']) {
                $result['paid']++;
                if (count($result['paid_rows']) < self::REPORT_LIMIT) {
                    $result['paid_rows'][] = ['id' => $row->id, 'invoice_id' => (string) $invoiceId, 'student_id' => $row->student_id,
                        'round_id' => $row->round_id, 'type' => $row->type, 'amount' => self::money($row->amount),
                        'student_has_this_course' => $row->round_id
                            ? UserRounds::where('student_id', $row->student_id)->where('round_id', $row->round_id)->exists()
                            : null];
                }
                if ($apply) {
                    $row->update(['invoice_id' => (string) $invoiceId, 'status' => 'paid', 'raw_response' => $raw + ['verification' => $payment['raw']]]);
                }
            } elseif (in_array($payment['status'], ['expired', 'failed', 'canceled', 'cancelled'], true)) {
                $result['ended_unpaid']++;
                if ($apply) {
                    $row->update(['invoice_id' => (string) $invoiceId, 'status' => $payment['status'] === 'cancelled' ? 'canceled' : $payment['status'],
                        'raw_response' => $raw + ['verification' => $payment['raw']]]);
                }
            } else {
                $result['still_pending']++;
            }
            $progress && $progress('gateway', $done, $total);
        }
        if ($total === 0 && $progress) {
            $progress('gateway', 0, 0);
        }

        return $result;
    }

    /** getInvoiceData, waiting and trying again when Fawaterk says "too many requests". */
    private function askFawaterk(string $invoiceId): array
    {
        foreach (self::RETRY_WAITS as $wait) {
            try {
                return $this->client->getPayment($invoiceId, 'v2');
            } catch (Throwable $e) {
                if (!str_contains($e->getMessage(), 'HTTP 429')) {
                    throw $e;
                }
                ($this->sleep)($wait);
            }
        }

        return $this->client->getPayment($invoiceId, 'v2');
    }

    private function merge(PaymentTransaction $keeper, $others, string $invoiceId, string $status): void
    {
        DB::transaction(function () use ($keeper, $others, $invoiceId, $status) {
            $raw = (array) $keeper->raw_response;
            $removed = (array) ($raw['merged_duplicates'] ?? []);
            foreach ($others as $other) {
                foreach ((array) $other->raw_response as $key => $value) {
                    if ($key !== 'merged_duplicates' && !array_key_exists($key, $raw)) {
                        $raw[$key] = $value; // webhook_creation, webhook_update, payment_callback...
                    }
                }
                $removed[] = $other->attributesToArray();
                $other->delete(); // before the update: invoice_id is unique
            }
            $raw['merged_duplicates'] = $removed;

            $keeper->update(['invoice_id' => $invoiceId, 'status' => $status, 'raw_response' => $raw]);
        });
    }

    /** paid wins, then refunded, then what the webhook said, then the last attempt's own status. */
    private static function mergedStatus(?string $keeper, array $others, ?string $webhook): string
    {
        $all = array_map(fn ($s) => strtolower(trim((string) $s)), array_merge([$keeper, $webhook], $others));
        foreach (['paid', 'refunded'] as $wins) {
            if (in_array($wins, $all, true)) {
                return $wins;
            }
        }
        $webhook = strtolower(trim((string) $webhook));
        $keeper = strtolower(trim((string) $keeper));

        return $webhook !== '' ? $webhook : ($keeper !== '' ? $keeper : 'pending');
    }

    private static function money($amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    private static function invoiceIdOf(PaymentTransaction $row): ?string
    {
        $raw = (array) $row->raw_response;
        $id = $raw['data']['invoiceId'] ?? null;

        return is_scalar($id) && ctype_digit((string) $id) ? (string) $id : null;
    }
}
