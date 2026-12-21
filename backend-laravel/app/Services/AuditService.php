<?php

namespace App\Services;

use App\Models\AuditLog;
use Carbon\Carbon;

/**
 * Append-only trail of security-relevant events. Runs in the caller's transaction so the audit row
 * commits or rolls back together with the change it describes. Never pass secrets as details.
 */
class AuditService
{
    public function record(string $actorType, ?string $actorId, string $action, string $entityType, ?string $entityId, ?string $details = null): void
    {
        $request = app()->bound('request') ? app('request') : null;
        $device = $entityType === 'Book' && $request?->is('v1/publish/books', 'v1/publish/books/*')
            ? $request->attributes->get('developer_token_id') : null;

        AuditLog::create([
            ...($device === null ? [] : ['studio_token_id' => $device]),
            'occurred_at' => Carbon::now(),
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => $details === null ? null : mb_substr($details, 0, 1000),
        ]);
    }

    public function system(string $action, string $entityType, ?string $entityId, ?string $details = null): void
    {
        $this->record('SYSTEM', null, $action, $entityType, $entityId, $details);
    }

    public function user(string $userId, string $action, string $entityType, ?string $entityId, ?string $details = null): void
    {
        $this->record('USER', $userId, $action, $entityType, $entityId, $details);
    }

    public function admin(string $adminId, string $action, string $entityType, ?string $entityId, ?string $details = null): void
    {
        $this->record('ADMIN', $adminId, $action, $entityType, $entityId, $details);
    }
}
