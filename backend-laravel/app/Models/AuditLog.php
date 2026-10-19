<?php

namespace App\Models;

class AuditLog extends BaseModel
{
    protected $table = 'audit_log';

    public $timestamps = false;

    protected $casts = ['occurred_at' => 'datetime'];
}
