<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;

/**
 * Shared operator lookup and audit-trail logging helpers for Admin portal controllers.
 */
abstract class AdminBaseController extends Controller
{
    protected function findOperatorByApplicationId(string $applicationId): ?User
    {
        $operatorUser = User::where('role', 'operator')
            ->where('app_id', $applicationId)
            ->first();

        if ($operatorUser !== null) {
            return $operatorUser;
        }

        $parsedOperatorId = $this->extractOperatorIdFromApplicationId($applicationId);
        if ($parsedOperatorId !== null) {
            return User::where('role', 'operator')
                ->where('id', $parsedOperatorId)
                ->whereNull('app_id')
                ->first();
        }

        return null;
    }

    protected function extractOperatorIdFromApplicationId(string $applicationId): ?int
    {
        return preg_match('/^OP-\d{4}-(\d+)$/', $applicationId, $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    protected function recordAudit(string $moduleName, string $actionText, string $targetReference): void
    {
        self::recordActivityLog('admin', $moduleName, $actionText, $targetReference, 'Completed');
    }
}
