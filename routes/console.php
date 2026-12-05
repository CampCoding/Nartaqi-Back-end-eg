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
