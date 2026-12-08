<?php

namespace HlsVideos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use HlsVideos\Services\EncodeStatus;
use HlsVideos\Services\VideoArchiveService;
use HlsVideos\Services\VideoService;
use HlsVideos\Services\VideoUsage;

class HlsVideo extends Model
{
    // A soft deleted video lost its last lesson. hls-videos:purge-trashed removes
    // its files and row after a few days, and restore() brings it back before that.
    use SoftDeletes;

    const PENDING_UPLOAD = 'pending_upload';
    const UPLOAD_FAILED = 'upload_failed';
    const UPLOADED = 'uploaded';
    const PROCESSING = 'processing';
    const READY = 'ready';
    const ORIENTATION_PORTRAIT = 'P';
    const ORIENTATION_LANDSCAPE = 'L';

    // storage_bucket: the bucket the video plays from.
    const STORAGE_LEGACY = 'legacy';
    const STORAGE_TENANT = 'tenant';

    // storage_state: where the segments are. `status` stays READY in every one.
    const STORAGE_HOT = 'hot';
    const STORAGE_MIGRATING = 'migrating';
    const STORAGE_ARCHIVING = 'archiving';
    const STORAGE_ARCHIVED = 'archived';
    const STORAGE_RESTORING = 'restoring';
    const STORAGE_FAILED = 'failed';

    protected $guarded = [];
    public $casts = [
        'stream_data' => 'array',
        'upload_started_at' => 'datetime',
        'archive_manifest' => 'array',
        'hot_size_bytes' => 'integer',
        'archived_at' => 'datetime',
        'restored_at' => 'datetime',
        'last_active_at' => 'datetime',
        'last_played_at' => 'datetime',
        'encode_percent' => 'integer',
        'encode_stage_at' => 'datetime',
    ];
    public $incrementing = false;
    protected $keyType = 'string';

    protected static function boot()
    {
        parent::boot();

        static::created(function ($video) {
            $videoService = new VideoService;

            // Direct-to-R2: the row exists so that its id can be used to build
            // the storage key, but no bytes have been uploaded yet. Probing the
            // file or starting the encoder here would act on nothing --
            // DirectUploadController::complete() does both once the upload
            // actually finishes.
            if ($video->status === self::PENDING_UPLOAD) {
                $videoService->protectVideo($video);

                return;
            }

            $videoService->createThumb($video);
            $videoService->getVideoDuration($video);
            $videoService->protectVideo($video);
            $videoService->handleVideoQualities($video);
        });
    }

    /**
     * Archives the video's files to the Storage Box (see VideoArchiveService).
     * Not called automatically anywhere yet.
     */
    public function archive(?callable $stillArchivable = null): self
    {
        return app(VideoArchiveService::class)->archive($this, $stillArchivable);
    }

    /**
     * Brings the archived files back. $testTarget restores a copy to that rclone
     * path instead, without touching the video.
     */
    public function unArchive(?string $testTarget = null): self
    {
        return app(VideoArchiveService::class)->unArchive($this, $testTarget);
    }

    /** Stage and percent for the dashboard's progress card (EncodeStatus::forVideo). */
    public function getEncodeProgressAttribute(): array
    {
        return EncodeStatus::forVideo($this);
    }

    /** Back to the start of the progress bar: the video is waiting for an encoder. */
    public function markEncodeQueued(): void
    {
        $this->forceFill([
            'encode_stage' => EncodeStatus::QUEUED,
            'encode_percent' => null,
            'encode_stage_at' => now(),
        ])->save();
    }

    public function getIsArchivedAttribute(): bool
    {
        return $this->storage_state === self::STORAGE_ARCHIVED;
    }

    public function scopePendingUpload($query)
    {
        return $query->where('status', self::PENDING_UPLOAD);
    }

    /**
     * Remote key of the original file. Prefers the value stored at init time,
     * falling back to recomputing it for rows created by the legacy driver.
     */
    public function getOriginalKeyAttribute(): string
    {
        return $this->r2_key ?: VideoService::originalKey($this);
    }

    public function parentFolders()
    {
        return $this->belongsToMany(
            HlsFolder::class,
            'hls_folder_video',
            'hls_video_id',
            'folder_id'
        )->using(HlsFolderVideo::class)   //! مهم عشان يعدي علي البوت بتاع موديل HlsFolderVideo 
            ->withPivot('id', 'title')
            ->withTimestamps();
    }

    public function qualities()
    {
        return $this->hasMany(HlsVideoQuality::class, 'hls_video_id');
    }

    public function exports()
    {
        return $this->hasMany(HlsVideoExport::class, 'hls_video_id');
    }

    // This relation is likely incorrect.
    // If you want to get all models (of any type) that are related to this HlsVideo,
    // you should use morphToMany, not morphByMany, and the related model should not be HlsVideo itself.
    // Typically, the inverse of a morphToMany is a morphedByMany.
    // For example, if HlsVideo is related to other models via 'videoable', you might want:

    public function videoables()
    {
        return $this->morphedByMany(
            config('hls-videos.videoable_models', []), // or specify the model(s) you expect, e.g. User::class, Post::class, etc.
            'videoable',
            'hls_videoables',
            'hls_video_id',
            'videoable_id'
        );
    }

    /** Linked to a lesson (or any videoable) that still exists, trashed included. */
    public function isLinked(): bool
    {
        return VideoUsage::isLinked($this->id);
    }

    /** In at least one library folder, whoever is looking. */
    public function isInLibrary(): bool
    {
        return $this->parentFolders()->withoutGlobalScope('checkSharedFolders')->exists();
    }

    public function HlsVideoables()
    {
        return $this->hasMany(
            HlsVideoable::class,
            'hls_video_id',
            'id'
        );
    }

    public function scopeReady($query)
    {
        return $query->where('status', self::READY);
    }

    public function getThumbUrlAttribute()
    {
        $stream = $this->stream_data;
        $thumbPath = VideoService::getMediaPath()."$this->id/thumb.jpg";
        $storageStreamDomain = config('hls-videos.storage_stream_domain');

        $disk = config('hls-videos.thumb_disk');
        // A disk with no public url (the R2 API endpoint) holds the thumb at the
        // same key the CDN serves: give the CDN url, the API one can't be opened.
        if (isset($stream['thumb_disk']) || ! config("filesystems.disks.{$disk}.url")) {
            return "https://{$storageStreamDomain}/".$thumbPath;
        }

        return Storage::disk($disk)->url($thumbPath);
    }

    public function getTempVideoAttribute()
    {

        $path = VideoService::getMediaPath()."{$this->id}/{$this->file_name}";
        return Storage::disk(config('hls-videos.temp_disk'))->exists($path) ? Storage::disk(config('hls-videos.temp_disk'))->path($path) : null;
    }

    public function getTempVideoFolderAttribute()
    {

        $path = VideoService::getMediaPath()."{$this->id}";
        return Storage::disk(config('hls-videos.temp_disk'))->exists($path) ? Storage::disk(config('hls-videos.temp_disk'))->path($path) : null;
    }

    public function getTempVideoPathAttribute()
    {

        return VideoService::getMediaPath()."{$this->id}/{$this->file_name}";
    }

    public function getTempFolderPathAttribute()
    {

        return VideoService::getMediaPath()."{$this->id}";
    }

    public function getIsReadyAttribute()
    {

        return $this->status == self::READY;
    }

    public function getVideoLinkAttribute()
    {

        return route(config('hls-videos.access_route_stream'), [$this->id]);
    }

    public function getOriginalVideoLinkAttribute()
    {
        $storageStreamDomain = config('hls-videos.storage_stream_domain');
        return "https://{$storageStreamDomain}/temp-videos/".VideoService::getMediaPath().$this->id."/{$this->file_name}";
    }

    public function getIsSupportOriginalAttribute()
    {
        return false;
        // return isset($this->stream_data['support_original']) && $this->stream_data['support_original'] && $this->status != self::READY;
    }
}
