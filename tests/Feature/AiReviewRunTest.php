<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\FixtureActors;
use Tests\TestCase;

class AiReviewRunTest extends TestCase
{
    use DatabaseTransactions;
    use FixtureActors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTestDatabase();
        $this->seedFixtureActors();
        config(['services.gemini.key_1' => 'k', 'services.gemini.key_2' => null, 'services.gemini.key_3' => null]);
    }

    private function run9(array $extra = []): array
    {
        $before = glob(storage_path('app/ai-review/rating-sheet-*.csv')) ?: [];
        Artisan::call('vfrb:ai-review-run', ['--orders' => '9', '--sleep' => 0, '--retry' => 0] + $extra);
        $new = array_values(array_diff(glob(storage_path('app/ai-review/rating-sheet-*.csv')) ?: [], $before));
        $this->assertCount(1, $new);
        $csv = file_get_contents($new[0]);
        $json = json_decode(file_get_contents(str_replace(['rating-sheet-', '.csv'], ['run-', '.json'], $new[0])), true);
        File::delete([$new[0], str_replace(['rating-sheet-', '.csv'], ['run-', '.json'], $new[0])]);

        return [$csv, $json];
    }

    public function test_catalog_fallback_lines_stay_out_of_the_rating_sheet_unless_asked(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'overloaded']], 503)]);

        [$csv, $json] = $this->run9();
        $this->assertSame('catalog_default', $json['orders'][0]['source']);
        $this->assertSame(1, substr_count(trim($csv), "\n") + 1, 'header only: a fallback list is not an AI answer to rate');

        [$csvAll] = $this->run9(['--keep-fallback' => true]);
        $this->assertGreaterThan(1, substr_count(trim($csvAll), "\n") + 1);
    }
}
