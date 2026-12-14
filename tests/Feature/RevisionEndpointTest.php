<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RevisionEndpointTest extends TestCase
{
    private string $revisionFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->revisionFile = base_path('REVISION');
        File::delete($this->revisionFile);
    }

    protected function tearDown(): void
    {
        File::delete($this->revisionFile);

        parent::tearDown();
    }

    public function test_revision_returns_the_packaged_commit_sha_as_plain_text(): void
    {
        config(['app.key' => '']);
        File::put($this->revisionFile, "0123456789abcdef0123456789abcdef01234567\n");

        $response = $this->get('/revision');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeaderMissing('Set-Cookie')
            ->assertContent('0123456789abcdef0123456789abcdef01234567');

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_revision_is_not_found_when_the_release_has_no_revision_file(): void
    {
        $response = $this->get('/revision')->assertNotFound();

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
}
