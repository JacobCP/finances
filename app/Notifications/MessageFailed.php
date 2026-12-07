<?php

namespace App\Notifications;

use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email, on a queue — the shape to copy for anything this app sends.
 *
 * Three things make it the example. It is a Notification rather than a
 * Mailable, so the recipient is a model and adding a second channel later is
 * one more entry in `via()`. It implements ShouldQueue, so the call to the mail
 * provider happens in a worker and never inside a web request. And it needs no
 * mail account to work: `.env.example` ships MAIL_MAILER=log, so a fresh clone
 * writes the rendered email to storage/logs and every path through the app
 * still runs — the same bargain app/Services/Sms.php makes with Twilio.
 *
 * The body is built with MailMessage's fluent methods, which render through
 * Laravel's own markdown mail template. Email cannot reach the app's
 * stylesheet, so do not try to give it one: plain and specific is the design.
 */
class MessageFailed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Message $message) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reason = $this->message->failure_reason ?: 'The carrier did not say why.';

        return (new MailMessage)
            ->subject("Your message to {$this->message->recipient} was not sent")
            ->greeting("Hello {$notifiable->name},")
            ->line("We could not deliver your message to {$this->message->recipient}.")
            ->line("Reason given: {$reason}")
            ->line('The message said:')
            ->line("\"{$this->message->body}\"")
            ->line('Nothing was sent, and nothing will be retried on its own. Check that the number is right and written in international format — +15551234567, country code and all — then open your queue and press Send on that row to try again.')
            ->action('Open your queue', route('messages'))
            ->salutation('— '.config('app.name'));
    }
}
