<?php

use App\Models\AppNotification;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('documents:make-private', function (): int {
    $public = Storage::disk('public');
    $private = Storage::disk('local');
    $moved = 0;
    $failed = 0;

    foreach (['professional_documents', 'care_requests'] as $directory) {
        foreach ($public->allFiles($directory) as $path) {
            // Never overwrite a different private file.
            if (! $private->exists($path)) {
                $private->writeStream($path, $public->readStream($path));
            }

            // The public copy is only removed once the private one is proven identical.
            if (! $private->exists($path) || $private->checksum($path) !== $public->checksum($path) || ! $public->delete($path)) {
                $this->error("Not moved: {$path}");
                $failed++;

                continue;
            }

            $moved++;
        }
    }

    $this->info("{$moved} document(s) moved to the private disk, {$failed} failed.");

    return $failed === 0 ? 0 : 1;
})->purpose('Move medical and identity documents from the public to the private disk');

Schedule::command('model:prune', ['--model' => [AppNotification::class]])->daily();
