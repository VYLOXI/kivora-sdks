<?php

namespace Kivora\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Kivora\Laravel\Testing\KivoraFake;

/**
 * @method static \Kivora\Laravel\Chat chat()
 * @method static \Kivora\Laravel\Responses\EmbeddingResponse embeddings(string $model, string|array $input, array|\Kivora\Laravel\Http\RequestOptions $options = [])
 * @method static \Kivora\Laravel\Responses\ImageResponse images(string $model, string $prompt, ?int $n = null, array|\Kivora\Laravel\Http\RequestOptions $options = [])
 * @method static list<\Kivora\Laravel\Responses\Model> models(?string $category = null)
 * @method static \Kivora\Laravel\Responses\Model model(string $id)
 * @method static \Kivora\Laravel\Responses\UsageReport usage(int $days = 30)
 * @method static float balance()
 * @method static array account()
 *
 * @see \Kivora\Laravel\Kivora
 */
class Kivora extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Kivora\Laravel\Kivora::class;
    }

    /**
     * Replace the client with a fake that records requests and returns queued responses.
     *
     * @param  array<int, mixed>  $responses  ChatCompletion, array, string (chat text), or Throwable
     */
    public static function fake(array $responses = []): KivoraFake
    {
        $fake = new KivoraFake($responses);
        static::swap($fake);

        return $fake;
    }
}
