<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('confluence-sync', function () {
     app(\Elsan\ConfluenceRag\Services\ConfluenceService::class)->syncSpace(config('workbench.confluence_space_key'));
})->purpose('Sync Confluence content');

Artisan::command('ask', function () {
     $question = $this->ask('What is your question?');

     $response = app(\Elsan\ConfluenceRag\Services\RagService::class)->ask(config('workbench.confluence_space_key'), $question);
     $this->info($response['answer']);
});
