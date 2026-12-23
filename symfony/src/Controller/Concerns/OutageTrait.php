<?php

namespace App\Controller\Concerns;

use App\Service\Media\TautulliClient;
use App\Service\Media\TracearrClient;

/**
 * Review 2026-12-22 (M20-M23): tells an outage from "nothing here". The media
 * clients never throw: a failed read answers [] or null and records an error.
 */
trait OutageTrait
{
    /**
     * True when a read came back empty because the service failed. Call it
     * right after the read: the next successful call clears the error.
     */
    private function readFailed(mixed $result, object $client): bool
    {
        if ($result !== [] && $result !== null) {
            return false;
        }
        return (method_exists($client, 'isUnavailable') && $client->isUnavailable())
            || (method_exists($client, 'getLastError') && $client->getLastError() !== null);
    }

    /** Why a Tautulli/Tracearr panel has nothing to show: 'auth', 'unreachable', or null when it didn't fail. */
    private function panelError(TautulliClient|TracearrClient $client): ?string
    {
        $err = $client->getLastError();
        if ($err === null) {
            return null;
        }
        // Tautulli answers 200 with result "error" for a bad key (see TautulliClient::getActivity()).
        return in_array($err['code'], [401, 403], true) || ($err['code'] === 200 && str_starts_with($err['message'], 'tautulli result')) ? 'auth' : 'unreachable';
    }
}
