<?php

namespace HlsVideos\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

class FolderVideoResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->pivot->id,
            'video_id' => $this->id,
            'title' => $this->pivot?->title,
            'thumb_url' => $this->thumb_url,
            'status' => $this->is_support_original ? 'ready' : $this->status,
            'original_extension' => $this->original_extension,
            'file_name' => $this->file_name,
            'original_file_name' => $this->original_file_name,
            'original_steam_quality' => $this->original_steam_quality,
            // Never the encryption key.
            'stream_data' => Arr::except($this->stream_data ?? [], ['hls_key', 'hls_key_id']),

            'created_at' => date('d-m-Y', strtotime($this->pivot->created_at)),
            'updated_at' => date('d-m-Y', strtotime($this->pivot->updated_at)),
        ];
    }
}
