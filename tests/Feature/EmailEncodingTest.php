<?php

namespace Tests\Feature;

use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

/**
 * Text a visitor typed cannot become a link in an email this app sends.
 *
 * Every notification puts user text into MailMessage lines, and Laravel renders
 * those lines as Markdown. Without Markdown::withSecuredEncoding() (set in
 * AppServiceProvider) a name of "[Pay here](https://…)" arrives as a real link
 * under this app's name. This builds a bare MailMessage rather than one of the
 * app's notifications so that it outlives whichever domain the app has.
 */
class EmailEncodingTest extends TestCase
{
    public function test_markdown_a_visitor_typed_is_shown_not_followed(): void
    {
        $html = (string) (new MailMessage)
            ->greeting('Hello [Pay here](https://evil.example/pay),')
            ->line('They wrote: ![x](https://evil.example/pixel.png)')
            ->render();

        $this->assertStringNotContainsString('href="https://evil.example/pay"', $html);
        $this->assertStringNotContainsString('src="https://evil.example/pixel.png"', $html);
        $this->assertStringContainsString('Pay here', $html);
    }
}
