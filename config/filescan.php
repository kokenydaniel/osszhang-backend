<?php

return [
    /*
     * Optional ClamAV (clamd) virus scanning for uploaded files.
     *
     * When CLAMAV_HOST is empty (the default, and the current
     * production setup: no extra machine is run for this), uploads are
     * stored with scan_status "pending_scan" — honestly unchecked,
     * never silently marked clean. Point CLAMAV_HOST at a reachable
     * clamd to scan synchronously at upload time: clean files become
     * "clean", infected ones "rejected" and cannot be downloaded.
     */
    'clamav_host' => env('CLAMAV_HOST'),
    'clamav_port' => (int) env('CLAMAV_PORT', 3310),
    'clamav_timeout_seconds' => (float) env('CLAMAV_TIMEOUT_SECONDS', 10),
];
