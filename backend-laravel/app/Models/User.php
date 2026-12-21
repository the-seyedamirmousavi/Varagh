<?php

namespace App\Models;

class User extends BaseModel
{
    public function assertAccountEnabled(): void
    {
        if (! $this->enabled) {
            throw \App\Support\ApiException::forbidden('ACCOUNT_BANNED', $this->ban_reason ?: 'حساب شما توسط مدیر مسدود شده است.');
        }
    }

    public function publicDisplayName(?string $name = null): string
    {
        $label = $name ?: ($this->display_name ?: $this->username);
        return $this->is_ai ? $label.' · AI' : $label;
    }

    protected $hidden = ['password_hash'];

    /** Every reader's page is public; there is no private profile. */
    protected $attributes = ['is_public' => true];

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
