<?php

namespace App\Models;

use App\Support\UnicodeText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SavedFolder extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'normalized_name',
        'client_request_id',
    ];

    public const WATCH_LATER_NAME = 'المشاهدة لاحقًا';

    public function getNameAttribute(?string $value): string
    {
        return $value === null || $value === '' ? 'قائمة محفوظة' : $value;
    }

    public static function normalizeName(mixed $name): string
    {
        $clean = self::cleanName($name);

        return mb_strtolower($clean !== '' ? $clean : 'قائمة محفوظة', 'UTF-8');
    }

    public static function cleanName(mixed $name): string
    {
        $clean = UnicodeText::clean($name, false);

        return $clean === 'للمشاهدة لاحقًا' ? self::WATCH_LATER_NAME : $clean;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $owner): Builder
    {
        return $query->where('saved_folders.user_id', $owner->id);
    }

    /**
     * Get the user that owns the saved folder.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the lessons saved in this folder.
     */
    public function lessons(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'saved_folder_lessons')
            ->withTimestamps();
    }
}
