<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client;

/**
 * SMS through Twilio.
 *
 * Configured means it sends. Unconfigured means it writes the message to the
 * log and returns normally — a fresh clone of this starter runs end to end
 * before anyone has signed up for a Twilio account. Keep that shape for any
 * integration you add: absent credentials are a feature that is off, not a
 * crash.
 *
 * Numbers are E.164 in and out (+15551234567). Normalise at the edge so the
 * database never holds two spellings of one number.
 */
class Sms
{
    public function __construct(
        private ?string $sid = null,
        private ?string $token = null,
        private ?string $from = null,
    ) {
        $this->sid ??= config('services.twilio.sid');
        $this->token ??= config('services.twilio.token');
        $this->from ??= config('services.twilio.from');
    }

    /**
     * An Sms that will never send, whatever is in .env.
     *
     *   $this->swap(Sms::class, Sms::unconfigured());
     *
     * `new Sms(null, null, null)` looks like it does this and does not: the
     * constructor falls back to config on null, so on a machine with real
     * Twilio credentials that object is fully configured and a test using it
     * calls the carrier. It passed everywhere only because .env.example ships
     * the keys empty — a test passing for a reason nobody chose. This says what
     * it means instead.
     */
    public static function unconfigured(): self
    {
        return new self('', '', '');
    }

    public function configured(): bool
    {
        return filled($this->sid) && filled($this->token) && filled($this->from);
    }

    /**
     * @return string|null The provider's message id, or null when unconfigured.
     *
     * @throws TwilioException when the carrier rejects it
     */
    public function send(string $to, string $body): ?string
    {
        if (! $this->configured()) {
            Log::info('SMS not configured; would have sent.', ['to' => $to, 'body' => $body]);

            return null;
        }

        return (new Client($this->sid, $this->token))
            ->messages
            ->create($to, ['from' => $this->from, 'body' => $body])
            ->sid;
    }
}
