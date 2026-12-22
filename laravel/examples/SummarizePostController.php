<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Kivora\Laravel\Exceptions\InsufficientBalanceException;
use Kivora\Laravel\Facades\Kivora;

class SummarizePostController
{
    public function __invoke(Request $request)
    {
        try {
            $reply = Kivora::chat()->create([
                'model' => 'kivora:free',
                'messages' => [['role' => 'user', 'content' => 'Summarize: '.$request->string('text')]],
            ], ['idempotency_key' => $request->header('Idempotency-Key')]);
        } catch (InsufficientBalanceException) {
            return response()->json(['error' => 'The AI wallet is empty.'], 503);
        }

        return ['summary' => $reply->text(), 'cost_usd' => $reply->costUsd()];
    }
}
