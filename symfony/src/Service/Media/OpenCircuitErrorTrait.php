<?php

namespace App\Service\Media;

/**
 * Review 2026-12-22 (M20-M23): a call skipped because the service was just
 * seen down is a failed call. Without an error, getLastError() stayed null
 * for the whole breaker window and pages took the empty answer for "nothing
 * here".
 */
trait OpenCircuitErrorTrait
{
    private function recordOpenCircuit(string $method, string $path): void
    {
        // A connection failure recorded earlier in this request is the better explanation.
        if ($this->lastError !== null && (int) $this->lastError['code'] === 0) {
            return;
        }
        // Not logged: a page can make dozens of calls in this window, and the
        // failure that opened the breaker is in the log already.
        $this->lastError = [
            'code'    => 0,
            'method'  => $method,
            'path'    => $path,
            'message' => ServiceHealthCache::OPEN_CIRCUIT,
        ];
    }
}
