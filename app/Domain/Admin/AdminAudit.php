<?php

namespace App\Domain\Admin;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class AdminAudit
{
    /** @param list<string> $fields */
    public static function record(int $adminId, string $action, string $subject, int $subjectId, array $fields, ?string $reason = null): void
    {
        DB::table('audit_events')->insert([
            'admin_id' => $adminId,
            'action' => $action,
            'subject_type' => $subject,
            'subject_id' => $subjectId,
            'details' => json_encode(['fields' => $fields, 'reason' => $reason === null ? null : Crypt::encryptString($reason)], JSON_THROW_ON_ERROR),
        ]);
    }
}
