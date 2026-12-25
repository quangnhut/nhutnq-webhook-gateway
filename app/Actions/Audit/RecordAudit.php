<?php

namespace App\Actions\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Write down who did what to which record of a team. Never put secrets in $meta.
 */
class RecordAudit
{
    /**
     * @param  Model&object{team_id: int}  $subject
     * @param  array<string, mixed>  $meta
     */
    public function handle(User $user, string $action, Model $subject, array $meta = []): AuditLog
    {
        $log = new AuditLog([
            'user_id' => $user->id,
            'action' => $action,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'meta' => $meta === [] ? null : $meta,
            'created_at' => now(),
        ]);
        $log->team_id = $subject->team_id;
        $log->save();

        return $log;
    }
}
