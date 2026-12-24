<?php

namespace Tests\Feature;

use App\Services\EditorialScheduling\AiResponseParser;
use App\Services\Video\CommonsImageFinder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class CommonsImageFinderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'services.commons_images.enabled' => true]);
        Cache::flush();
    }

    public function test_it_takes_the_first_result_that_can_be_used_freely(): void
    {
        $this->fakeSearch([
            $this->page(4, 'CC BY 4.0', 'https://img.test/good.png', ['artist' => '<a href="x">Ana &amp; Co</a>']),
            $this->page(1, 'CC BY-SA 4.0', 'https://img.test/sharealike.png'),
            $this->page(2, 'CC BY 4.0', 'https://img.test/small.png', ['width' => 300]),
            $this->page(3, 'CC BY 4.0', 'https://img.test/person.png', ['restrictions' => 'personality']),
        ]);

        $image = app(CommonsImageFinder::class)->find('las vegas strip');

        $this->assertSame('Ana & Co', $image['author']);
        $this->assertSame('CC BY 4.0', $image['license']);
        Http::assertSent(fn ($request) => $request->url() === 'https://img.test/good.png');
    }

    public function test_problems_mean_no_image(): void
    {
        Sleep::fake();
        Http::fake(['*' => Http::response('Too many requests', 429, ['Retry-After' => '8'])]);

        $this->assertNull(app(CommonsImageFinder::class)->find('anything'));
        Sleep::assertSleptTimes(4);
        Http::assertSentCount(5);
        $this->assertNull(app(CommonsImageFinder::class)->find(' '));
    }

    public function test_it_tries_again_when_the_search_is_busy(): void
    {
        Sleep::fake();
        Http::fakeSequence()
            ->push(['error' => ['code' => 'cirrussearch-too-busy-error']])
            ->push(['query' => ['pages' => [$this->page(1, 'CC0', 'https://img.test/a.png')]]])
            ->push($this->png());

        $this->assertSame('CC0', app(CommonsImageFinder::class)->find('cinema')['license']);
        Sleep::assertSleptTimes(1);
    }

    public function test_image_words_are_read_from_the_ai_answer_and_kept_out_of_the_script(): void
    {
        $parsed = app(AiResponseParser::class)->parse("TITLE: T\nNEWS ITEMS:\n1. HEADLINE: One\nSUMMARY: S\nSCRIPT: Spoken text.\nIMAGE SEARCH: rocket launch pad\nEDITORIAL ANGLE: A\nSOURCE HINTS: X\nOUTRO: Bye");

        $this->assertSame('rocket launch pad', $parsed['items'][0]['image_search']);
        $this->assertSame('Spoken text.', $parsed['items'][0]['script']);
    }

    private function fakeSearch(array $pages): void
    {
        Http::fake([
            'commons.wikimedia.org/*' => Http::response(['query' => ['pages' => $pages]]),
            'img.test/*' => Http::response($this->png()),
        ]);
    }

    private function png(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(4, 4));

        return ob_get_clean();
    }

    private function page(int $index, string $license, string $url, array $extra = []): array
    {
        return ['index' => $index, 'imageinfo' => [[
            'mime' => 'image/png',
            'width' => $extra['width'] ?? 3000,
            'url' => $url,
            'thumburl' => $url,
            'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:X',
            'extmetadata' => [
                'LicenseShortName' => ['value' => $license],
                'Artist' => ['value' => $extra['artist'] ?? 'Someone'],
                'Restrictions' => ['value' => $extra['restrictions'] ?? ''],
            ],
        ]]];
    }
}
