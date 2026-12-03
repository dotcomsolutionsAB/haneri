<?php

namespace App\Mail;

use App\Models\OrderModel;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderCancelledMail extends Mailable
{
    use Queueable, SerializesModels;

    public OrderModel $order;
    public User $user;
    public string $note;
    public string $siteName;
    public string $frontendUrl;
    public string $supportEmail;

    public function __construct(
        OrderModel $order,
        User $user,
        string $note = 'If you paid online, any eligible refund will be processed shortly to your original payment method.'
    ) {
        $this->order = $order;
        $this->user = $user;
        $this->note = $note;
        $this->siteName = (string) config('app.name', 'Haneri');
        $this->frontendUrl = rtrim((string) config('app.frontend_url', env('APP_FRONTEND_URL', 'https://haneri.com')), '/');
        $this->supportEmail = (string) (env('MAIL_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.com'));
    }

    public function subjectLine(): string
    {
        return 'Order Cancelled - Order #' . $this->order->id;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order_cancelled',
            with: [
                'order' => $this->order,
                'user' => $this->user,
                'note' => $this->note,
                'siteName' => $this->siteName,
                'frontendUrl' => $this->frontendUrl,
                'supportEmail' => $this->supportEmail,
            ],
        );
    }
}
