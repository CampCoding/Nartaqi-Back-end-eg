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
