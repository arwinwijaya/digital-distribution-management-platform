<?php

namespace Tests\Feature;

use App\Models\InvoiceTemplate;
use App\Models\User;
use App\Services\AuthService;
use Database\Seeders\InvoiceTemplateSeeder;
use Database\Seeders\RbacMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * E.1 file-upload security: the invoice logo may be an SVG, and the stored file is served from the application's own
 * origin (`/storage/...`) and rendered by Dompdf. An SVG is an active document, so only a passive drawing is accepted:
 * scripts, event handlers, foreign objects, external or file references and entity declarations are rejected.
 */
class InvoiceTemplateSvgSafetyTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RbacMatrixSeeder::class, InvoiceTemplateSeeder::class]);
        Storage::fake('public');
        $this->token = app(AuthService::class)->createToken(User::factory()->admin()->create())['token'];
    }

    private function upload(string $svg)
    {
        return $this->withToken($this->token)->postJson('/api/admin/invoice-template', [
            'logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg),
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function activeSvgs(): array
    {
        $wrap = fn (string $inner) => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10">'.$inner.'</svg>';

        return [
            'script element' => [$wrap('<script>alert(document.cookie)</script>')],
            'script upper case' => [$wrap('<SCRIPT >alert(1)</SCRIPT>')],
            'event handler' => [$wrap('<rect width="5" height="5" onload="alert(1)"/>')],
            'event handler single quote' => [$wrap("<circle r='3' onclick='steal()'/>")],
            'foreignObject html' => [$wrap('<foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><iframe src="//evil"></iframe></body></foreignObject>')],
            'javascript url' => [$wrap('<a xlink:href="javascript:alert(1)"><rect width="5" height="5"/></a>')],
            'external image' => [$wrap('<image href="https://evil.example/x.png" width="5" height="5"/>')],
            'local file image' => [$wrap('<image xlink:href="file:///etc/passwd" width="5" height="5"/>')],
            'use external' => [$wrap('<use xlink:href="https://evil.example/a.svg#x"/>')],
            'doctype entity' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>'],
            'css import' => [$wrap('<style>@import url(https://evil.example/x.css);</style>')],
            'not svg at all' => ['<html><body><script>alert(1)</script></body></html>'],
            'not well formed' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'],
        ];
    }

    /** @dataProvider activeSvgs */
    #[\PHPUnit\Framework\Attributes\DataProvider('activeSvgs')]
    public function test_active_or_external_svg_content_is_rejected_and_nothing_is_stored(string $svg): void
    {
        $this->upload($svg)->assertUnprocessable()->assertJsonValidationErrors(['logo']);

        $this->assertNull(InvoiceTemplate::firstOrFail()->logo_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_passive_drawing_svg_is_still_accepted(): void
    {
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" width="10" height="10"><defs><linearGradient id="g"><stop offset="0" stop-color="#f00"/></linearGradient></defs><rect width="10" height="10" fill="url(#g)"/><path d="M0 0L10 10" stroke="#000"/><text x="1" y="9">PT</text><image href="data:image/png;base64,iVBORw0KGgo=" width="2" height="2"/></svg>';

        $this->upload($svg)->assertOk();

        $this->assertNotNull(InvoiceTemplate::firstOrFail()->logo_path);
    }

    public function test_raster_logos_are_unaffected(): void
    {
        $this->withToken($this->token)->postJson('/api/admin/invoice-template', [
            'logo' => UploadedFile::fake()->image('logo.png', 40, 40),
        ])->assertOk();

        $this->assertNotNull(InvoiceTemplate::firstOrFail()->logo_path);
    }
}
