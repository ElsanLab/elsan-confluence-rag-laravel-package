<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

// Le workbench sert /ask sans préfixe /api : on étend le CORS par défaut (api/*) à ce chemin.
config(["cors.paths" => ["*"]]);

Route::post("/ask", function (Request $request) {
    $response = app(\Elsan\ConfluenceRag\Services\RagService::class)->ask(config('workbench.confluence_space_key'), $request->question, $request->history);
    return response()->json($response, 200);
});