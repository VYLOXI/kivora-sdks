<?php

return [
    /*
     | Your Kivora API key (kiv_live_...). Keep it in .env, never in code.
     */
    'api_key' => env('KIVORA_API_KEY'),

    /*
     | Base URL of the API.
     */
    'base_url' => env('KIVORA_BASE_URL', 'https://kivoraai.io/v1'),

    /*
     | Attribute requests to a project when the key is not tied to one.
     */
    'project' => env('KIVORA_PROJECT'),

    /*
     | Seconds before a request times out.
     */
    'timeout' => (float) env('KIVORA_TIMEOUT', 60),

    /*
     | Retries on 429, 5xx and connection errors (Retry-After is honoured).
     */
    'max_retries' => (int) env('KIVORA_MAX_RETRIES', 2),

    /*
     | Dispatch Kivora\Laravel\Events\RequestCompleted after every call, to record spend.
     */
    'events' => (bool) env('KIVORA_EVENTS', true),
];
