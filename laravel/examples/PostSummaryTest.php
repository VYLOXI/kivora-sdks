<?php

namespace Tests\Feature;

use Kivora\Laravel\Facades\Kivora;
use Kivora\Laravel\Responses\ChatCompletion;
use Tests\TestCase;

class PostSummaryTest extends TestCase
{
    public function test_it_summarizes(): void
    {
        $fake = Kivora::fake([ChatCompletion::fake('A short summary.')]);

        $this->postJson('/summaries', ['text' => 'A long text'])->assertOk()->assertJson(['summary' => 'A short summary.']);

        $fake->assertSent(fn ($path, $body) => $body['model'] === 'kivora:free');
    }
}
