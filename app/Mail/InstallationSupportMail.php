<?php

namespace App\Mail;

use App\Models\OrderModel;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InstallationSupportMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $siteName;
    public string $frontendUrl;
    public string $supportEmail;

    public function __construct(
        public User $user,
        public OrderModel $order,
        public string $productName,
    ) {
        $this->siteName = (string) config('app.name', 'Haneri');
        $this->frontendUrl = rtrim((string) config('app.frontend_url', env('APP_FRONTEND_URL', 'https://haneri.com')), '/');
        $this->supportEmail = (string) (env('MAIL_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.in'));
    }

    public function subjectLine(): string
    {
        return "We hope you've received your new Haneri fan!";
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.installation_support',
            with: [
                'user' => $this->user,
                'order' => $this->order,
                'productName' => $this->productName,
                'siteName' => $this->siteName,
                'frontendUrl' => $this->frontendUrl,
                'supportEmail' => $this->supportEmail,
            ],
        );
    }
}
