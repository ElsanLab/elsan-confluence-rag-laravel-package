<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('confluenceChunk', function (Blueprint $table) {
            $table->id();
            $table->string('pageId');
            $table->string('pageTitle');
            $table->string('spaceKey');
            $table->text('content');
            $table->string('pageUrl');
            $table->integer('chunkIndex');
            $table->timestamp('confluenceUpdatedAt');
            $table->datetime('createdAt');
            $table->datetime('updatedAt')->nullable();

            $table->unique(['pageId', 'chunkIndex']);
        });

        DB::statement('ALTER TABLE "confluenceChunk" ADD COLUMN embedding vector(1024)');
        DB::statement('CREATE INDEX ON "confluenceChunk" USING ivfflat (embedding vector_cosine_ops) WITH (lists = 100)');

        DB::statement(
            'CREATE INDEX confluencechunk_fts_idx ON "confluenceChunk" USING GIN (
                to_tsvector(\'french\', "pageTitle" || \' \' || content)
            )'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS confluencechunk_fts_idx');
        Schema::dropIfExists('confluenceChunk');
    }
};
