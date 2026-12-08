<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The encode stage the dashboard shows while a video is processing
     * (EncodeStatus). The master writes them from the encoder's reports.
     */
    public function up()
    {
        if (! Schema::hasColumn('hls_videos', 'encode_stage')) {
            Schema::table('hls_videos', function (Blueprint $table) {
                $table->string('encode_stage', 20)->nullable();
                $table->unsignedTinyInteger('encode_percent')->nullable();
                $table->timestamp('encode_stage_at')->nullable();
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('hls_videos', 'encode_stage')) {
            Schema::table('hls_videos', function (Blueprint $table) {
                $table->dropColumn(['encode_stage', 'encode_percent', 'encode_stage_at']);
            });
        }
    }
};
