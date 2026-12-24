<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Link the questions of course exam copies made before question syncing existed to their bank question,
// so editing a question anywhere edits the bank and every course. Safe to run again.
Artisan::command('questions:link-copies {--dry-run : Only report what would be linked}', function () {
    $apply = !$this->option('dry-run');
    $this->info($apply ? 'Linking copied questions to the bank...' : 'Dry run (nothing is saved)...');

    $bar = null;
    $report = app(\Modules\Courses\Services\QuestionSyncService::class)->linkExistingCopies($apply, function ($done, $total) use (&$bar) {
        $bar ??= $this->output->createProgressBar($total);
        $bar->setProgress($done);
    });
    $bar?->finish();
    $this->newLine(2);

    $this->line(json_encode(['applied' => $apply] + $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Link course exam copies to their bank questions (question edits sync everywhere)');

// Shows which Fawaterk API is in use and checks the keys in .env work (prints no secrets).
Artisan::command('fawaterk:check', function (Modules\Courses\Services\FawaterkClient $client) {
    $this->line('Server:        ' . $client->baseUrl());
    $this->line('API key:       ' . ($client->apiKey() ? 'set (FAWATERK_API_KEY)' : 'MISSING: add FAWATERK_API_KEY to .env (needed for webhook signatures)'));
    $this->line('New payments:  ' . ($client->usesV3()
        ? 'API v3 (OAuth credentials set)'
        : 'API v2: add FAWATERK_CLIENT_ID and FAWATERK_CLIENT_SECRET to .env to move to v3 (v2 stops on 1 Jan 2027)'));
    $this->line('Webhooks:      ' . (config('services.fawaterk.verify_webhooks', true) ? 'wrong signatures are rejected' : 'signatures NOT enforced (FAWATERK_VERIFY_WEBHOOKS=false)'));

    try {
        $methods = $client->paymentMethods();
        $names = array_map(fn ($m) => $m['name_en'] ?? ($m['name'] ?? '?'), $methods);
        $this->info('Connection OK. Payment methods: ' . (implode(', ', $names) ?: 'none enabled'));
    } catch (Throwable $e) {
        $this->error('Connection failed: ' . $e->getMessage());
        return 1;
    }

    $this->line('Webhook URL for Fawaterk → Integrations (webhook, failed, cancellation and refund): <site>/api/payment/fawaterk/webhook');
    return 0;
})->purpose('Check the Fawaterk payment settings');

// Old v2 payments: put back the invoice the old code lost and fold the webhook's "paid, amount 0" row into the
// attempt (admin payments page). --check-gateway also asks Fawaterk about attempts still shown unpaid (v2 works
// until 31 Dec 2026). Safe to run again.
Artisan::command('payments:fix-old-invoices {--dry-run : Only report} {--check-gateway : Also ask Fawaterk about unpaid attempts} {--delay=1 : Seconds between two Fawaterk calls}', function (Modules\Courses\Services\OldInvoicesRepair $repair) {
    $apply = !$this->option('dry-run');
    $bars = [];
    $report = $repair->run($apply, (bool) $this->option('check-gateway'), function (string $step, int $done, int $total) use (&$bars) {
        if (!isset($bars[$step])) {
            $this->line($step === 'gateway' ? 'Asking Fawaterk about unpaid attempts...' : 'Old attempts without their invoice...');
            $bars[$step] = $this->output->createProgressBar(max($total, 1));
            $bars[$step]->start();
        }
        $bars[$step]->setProgress(min($done, max($total, 1)));
        if ($done >= $total) {
            $bars[$step]->finish();
            $this->newLine();
        }
    }, max(0.0, (float) $this->option('delay')));

    $this->newLine();
    $this->line(json_encode(['applied' => $apply] + $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
})->purpose('Repair old Fawaterk v2 payment rows (lost invoice ids, duplicate "paid 0" rows)');

// Exams two or more courses share (one exam id, so a student's results in one course show in the other).
// Each one stays with the course that got it first, with all its results; every other course gets its own
// copy, and its students start it from zero there. Only a report unless --apply.
Artisan::command('exams:split-shared {--apply : Really give each other course its own copy (without it, only a report)}', function (Modules\Courses\Services\SharedExamsSplitter $splitter) {
    if (!Modules\Courses\Services\ExamSyncService::enabled()) {
        $this->error('Run php artisan migrate first (the copied_from_id columns are missing).');
        return 1;
    }
    $apply = (bool) $this->option('apply');
    $this->info($apply ? 'Giving each other course its own copy...' : 'Report only (nothing is saved). Add --apply to do it.');

    $bar = null;
    $report = $splitter->run($apply, function ($done, $total) use (&$bar) {
        $bar ??= $this->output->createProgressBar($total);
        $bar->setProgress($done);
    });
    $bar?->finish();
    $this->newLine(2);

    $this->table(['exam', 'title', 'kept by course', 'own copy for', 'students start over'], collect($report['exams'])->map(fn ($e) => [
        $e['exam_id'] . ($e['bank_exam'] ? ' (bank)' : ''),
        mb_strimwidth((string) $e['title'], 0, 40, '…'),
        '[' . $e['kept_by']['round_id'] . '] ' . $e['kept_by']['name'],
        collect($e['copies_for'])->map(fn ($r) => '[' . $r['round_id'] . '] ' . $r['name']
            . (isset($e['new_copies']) ? ' → exam ' . (collect($e['new_copies'])->firstWhere('round_id', $r['round_id'])['exam_id'] ?? '?') : ''))->implode(', '),
        $e['students_starting_over'],
    ])->all());
    unset($report['exams']);
    $this->line(json_encode(['applied' => $apply] + $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
})->purpose('Give every course its own copy of the exams courses share (results stay with the first course)');
