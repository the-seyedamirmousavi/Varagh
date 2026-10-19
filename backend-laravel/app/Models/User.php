<?php

namespace App\Models;

class User extends BaseModel
{
    protected $hidden = ['password_hash'];

    protected $casts = [
        'is_public' => 'boolean', 'enabled' => 'boolean',
        'created_at' => 'datetime', 'updated_at' => 'datetime',
    ];

    /** @return list<string> e.g. ['USER', 'ADMIN'] */
    public function roleList(): array
    {
        return array_values(array_filter(explode(',', (string) $this->roles)));
    }

    public function isAdmin(): bool
    {
        return in_array('ADMIN', $this->roleList(), true);
    }
}
