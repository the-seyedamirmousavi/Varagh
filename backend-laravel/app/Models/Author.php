<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Author extends BaseModel
{
    public $timestamps = false;

    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    public static function primaryName(?string $value): string
    {
        $name = trim(explode(';', (string) $value, 2)[0]);
        return trim(preg_replace('/[,،]?\s*[0-9۰-۹]{3,4}\s*[-–]\s*[0-9۰-۹]{0,4}$/u', '', $name));
    }

    public static function nameKey(?string $value): string
    {
        $name = self::primaryName($value);
        if (substr_count($name, ',') === 1) {
            $name = implode(' ', array_reverse(explode(',', $name)));
        }
        $normalized = Book::normalize($name);
        return match (str_replace(' ', '', $normalized)) {
            'فیودورداستایفسکی', 'فئودورداستایفسکی', 'داستایفسکی', 'fyodordostoevsky', 'fyodordostoyevsky' => 'fyodordostoyevsky',
            'marktwain', 'مارکتواین', 'مارکتوین' => 'mark twain',
            'hgwells', 'herbertgeorgewells', 'هربرتجورجولز', 'اچجیولز' => 'h g wells',
            default => $normalized,
        };
    }

    public static function identityKey(?string $name): ?string
    {
        $key = self::nameKey($name);
        if (in_array($key, ['', 'anonymous', 'unknown', 'various', 'ناشناس', 'نویسنده ناشناس'], true)) return null;
        return hash('sha256', $key);
    }

    public static function idFor(?string $name, ?string $localized = null): ?string
    {
        $digest = self::identityKey($name);
        if ($digest === null) return null;
        $id = self::where('name_key', $digest)->value('id');
        if ($id === null) {
            DB::table('authors')->insertOrIgnore(['id' => (string) Str::uuid(), 'name_key' => $digest, 'name' => self::primaryName($name)]);
            $id = self::where('name_key', $digest)->value('id');
        }
        if ($localized && $id !== null) {
            DB::table('author_aliases')->insertOrIgnore([
                'author_id' => $id, 'name_key' => hash('sha256', self::nameKey($localized)),
            ]);
        }
        return $id;
    }
}
