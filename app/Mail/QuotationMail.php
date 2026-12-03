<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\Models\QuotationModel;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class QuotationMail extends Mailable
{
    use Queueable, SerializesModels;

    public $quotation;
    public $user;
    public $siteName;
    public $frontendUrl;
    public string $supportEmail;
    public string $techSupportEmail;

    // Constructor to pass the necessary data
    public function __construct(QuotationModel $quotation, $user)
    {
        $this->quotation = $quotation;
        $this->user = $user;
        $this->siteName = (string) env('APP_NAME', 'Haneri');
        $this->frontendUrl = (string) env('APP_FRONTEND_URL', 'https://haneri.com');
        $this->supportEmail = (string) (env('MAIL_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.com'));
        $this->techSupportEmail = (string) (env('MAIL_TECH_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.com'));
    }

    // Build the email
    public function build()
    {
        return $this->subject('Your Quotation has been generated!')
                    ->view('emails.quotation') // Your email view to display details
                    ->with([
                        'user' => $this->user,
                        'quotation' => $this->quotation,
                        'siteName' => $this->siteName,
                        'frontendUrl' => $this->frontendUrl,
                        'supportEmail'     => $this->supportEmail,
                        'techSupportEmail' => $this->techSupportEmail
                    ]);
    }
    /**
     * Get the message envelope.
     */
    // public function envelope(): Envelope
    // {
    //     return new Envelope(
    //         subject: 'Quotation Mail',
    //     );
    // }

    // /**
    //  * Get the message content definition.
    //  */
    // public function content(): Content
    // {
    //     return new Content(
    //         view: 'view.name',
    //     );
    // }

    // /**
    //  * Get the attachments for the message.
    //  *
    //  * @return array<int, \Illuminate\Mail\Mailables\Attachment>
    //  */
    // public function attachments(): array
    // {
    //     return [];
    // }
}
