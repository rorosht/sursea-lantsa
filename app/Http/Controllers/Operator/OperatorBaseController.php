<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;

/**
 * Shared vessel-scoping, route normalization, and activity logging helpers for Operator portal controllers.
 */
abstract class OperatorBaseController extends Controller
{
    protected function recordActivity(string $moduleName, string $actionText, string $detailText): void
    {
        self::recordActivityLog('operator', $moduleName, $actionText, $detailText, 'Completed', null, $this->currentVessel());
    }

    protected function currentVessel(): string
    {
        return (string) (session('user.lantsa') ?: (self::currentUser()?->lantsa ?? ''));
    }

    /**
     * Normalize origin/destination or legacy route input into "Origin → Destination".
     *
     * @return array{route: ?string, error: ?string}
     */
    protected function resolveRouteString(array $formData): array
    {
        $origin = trim((string) ($formData['origin'] ?? ''));
        $destination = trim((string) ($formData['destination'] ?? ''));

        if ($origin !== '' && $destination !== '') {
            if (strcasecmp($origin, $destination) === 0) {
                return ['route' => null, 'error' => 'Origin and destination must be different locations.'];
            }

            return ['route' => $origin.' → '.$destination, 'error' => null];
        }

        [$parsedOrigin, $parsedDestination] = self::parseRouteEndpoints($formData['route'] ?? '', $formData['port'] ?? null);

        return ['route' => $parsedOrigin.' → '.$parsedDestination, 'error' => null];
    }
}
