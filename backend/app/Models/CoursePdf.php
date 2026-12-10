<?php

namespace App\Models;

use App\Support\FileSize;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class CoursePdf extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'course_id',
        'title',
        'title_en',
        'description',
        'description_en',
        'file_path',
        'storage_disk',
        'original_filename',
        'file_size',
        'content_sha256',
        'source_type',
        'platform',
        'external_url',
        'mime_type',
        'file_extension',
        'order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'file_size' => 'integer',
        'order' => 'integer',
    ];

    /**
     * Get the course that owns the PDF.
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function getStorageDiskAttribute($value): string
    {
        return trim((string) $value);
    }

    /**
     * Get file size in human-readable format.
     */
    public function getFormattedFileSizeAttribute()
    {
        if ($this->isExternal() || $this->file_size === null) {
            return '';
        }

        return FileSize::display((int) $this->file_size);
    }

    /**
     * Keep existing uploaded PDF records compatible with the source contract.
     */
    public function getSourceTypeAttribute($value): string
    {
        return $value ?: 'upload';
    }

    public function getPlatformAttribute($value): string
    {
        return $value ?: 'mobile';
    }

    public function isExternal(): bool
    {
        return $this->source_type === 'external';
    }

    public function requiresAppDownloadProof(): bool
    {
        return ! $this->isExternal() && ! $this->requiresBrowserDownload();
    }

    public function requiresBrowserDownload(): bool
    {
        return ! $this->isExternal() && $this->platform === 'computer';
    }

    public function getMimeTypeAttribute($value): ?string
    {
        return $this->isExternal() ? null : ($value ?: 'application/pdf');
    }

    public function getFileExtensionAttribute($value): ?string
    {
        return $this->isExternal() ? null : ($value ?: 'pdf');
    }

    /** Scope active attachments. */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope ordered PDFs.
     */
    public function scopeOrdered($query)
    {
        return $query->orderBy('order', 'asc');
    }
}
