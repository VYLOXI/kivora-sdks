<?php

namespace App\Ai;

use App\Models\Post;
use Kivora\Laravel\Responses\ChatCompletion;

/** Handler for ChatCompletionJob: called with the answer and the context you passed. */
class SaveSummary
{
    public function __invoke(ChatCompletion $completion, array $context): void
    {
        Post::findOrFail($context['post_id'])->update(['summary' => $completion->text()]);
    }
}
