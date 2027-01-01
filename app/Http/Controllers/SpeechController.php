<?php

namespace App\Http\Controllers;

use App\Support\SpeechToText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Turns a recording from the browser into text (resources/js/recorder.js).
 */
class SpeechController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(SpeechToText::isReady(), 404);
        $data = $request->validate([
            'audio' => ['required', 'file', 'max:5120'],
            'language' => ['nullable', 'string', 'regex:/^[a-z]{2}$/'],
        ]);

        try {
            return response()->json(['text' => SpeechToText::transcribe($data['audio'], $data['language'] ?? 'de')]);
        } catch (ConnectionException|RequestException $exception) {
            report($exception);

            return response()->json(['message' => __('The speech server does not answer.')], 503);
        }
    }
}
