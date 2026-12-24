<?php

namespace App\Services\Video;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Finds free stock photos in Wikimedia Commons.
 */
class CommonsImageFinder
{
    private const API = 'https://commons.wikimedia.org/w/api.php';

    private const MINIMUM_WIDTH = 1200;

    private const ATTEMPTS = 5;

    /**
     * A video without a photo is better than no video, so any problem just means "no image".
     *
     * @return array{contents: string, author: string, license: string, page_url: string}|null
     */
    public function find(string $query): ?array
    {
        $query = Str::squish($query);

        if ($query === '' || ! config('services.commons_images.enabled')) {
            return null;
        }

        try {
            $image = Cache::remember('commons-image:'.md5(Str::lower($query)), now()->addDay(), fn (): ?array => $this->search($query));

            if (! $image) {
                return null;
            }

            $contents = $this->get($image['url'])->body();

            return @getimagesizefromstring($contents) ? [
                'contents' => $contents,
                'author' => $image['author'],
                'license' => $image['license'],
                'page_url' => $image['page_url'],
            ] : null;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @return array{url: string, author: string, license: string, page_url: string}|null
     */
    private function search(string $query): ?array
    {
        $pages = $this->get(self::API, [
            'action' => 'query',
            'format' => 'json',
            'formatversion' => 2,
            'generator' => 'search',
            'gsrsearch' => $query.' filetype:bitmap',
            'gsrnamespace' => 6,
            'gsrlimit' => 50,
            'prop' => 'imageinfo',
            'iiprop' => 'url|size|mime|extmetadata',
            'iiurlwidth' => 1920,
            'iiextmetadatafilter' => 'LicenseShortName|Artist|Restrictions',
        ])->json('query.pages', []);

        foreach (collect($pages)->sortBy('index') as $page) {
            $info = $page['imageinfo'][0] ?? null;
            $license = trim((string) data_get($info, 'extmetadata.LicenseShortName.value'));

            if (! $info
                || ! in_array($info['mime'] ?? '', ['image/jpeg', 'image/png'], true)
                || (int) ($info['width'] ?? 0) < self::MINIMUM_WIDTH
                || filled(data_get($info, 'extmetadata.Restrictions.value'))
                || ! $this->isUsable($license)) {
                continue;
            }

            $author = html_entity_decode(strip_tags((string) data_get($info, 'extmetadata.Artist.value')), ENT_QUOTES | ENT_HTML5);
            $author = trim(Str::squish(preg_replace('~https?://\S+~', '', $author)), ' ,;-');

            return [
                'url' => $info['thumburl'] ?? $info['url'],
                'author' => Str::limit($author !== '' ? $author : 'Wikimedia Commons', 60),
                'license' => $license,
                'page_url' => $info['descriptionurl'],
            ];
        }

        return null;
    }

    /**
     * Public domain and CC BY only: "share alike" would extend to the whole video.
     */
    private function isUsable(string $license): bool
    {
        return preg_match('/^(public domain|pd\b|cc0|cc by \d)/i', $license) === 1;
    }

    /**
     * Wikimedia is a free, shared service that is often busy. It says so with a 429 and the
     * seconds to wait, or with an error inside a normal answer, and expects clients to wait.
     *
     * @param  array<string, mixed>  $query
     */
    private function get(string $url, array $query = []): Response
    {
        return retry(
            self::ATTEMPTS,
            function () use ($url, $query): Response {
                // Wikimedia asks automated clients to say what they are and where to find them.
                $response = Http::timeout(20)
                    ->withUserAgent('Noticiario/1.0 ('.config('app.url').')')
                    ->get($url, $query ?: null)
                    ->throw();

                if ($query && $response->json('error')) {
                    throw new RuntimeException('Wikimedia Commons: '.$response->json('error.code'));
                }

                return $response;
            },
            function (int $attempt, Throwable $exception): int {
                $seconds = $exception instanceof RequestException ? (int) $exception->response->header('Retry-After') : 0;

                return 1000 * min(30, max($seconds, 3 * $attempt));
            },
            fn (Throwable $exception): bool => $exception instanceof RequestException
                ? $exception->response->status() === 429
                : $exception instanceof RuntimeException && str_contains($exception->getMessage(), 'too-busy'),
        );
    }
}
