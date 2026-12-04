@extends('emails.layout')

@section('documentTitle', 'Installation & Support - Order #' . $order->id)

@section('title', "We hope you've received your new Haneri fan!")

@section('subtitle')
Order #{{ $order->id }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>We hope you've received your new Haneri fan!</p>

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order ID:</strong> #{{ $order->id }}</p>
    <p style="margin:0;"><strong>Product:</strong> {{ $productName }}</p>
</div>

<p>For assistance with installation, product setup or any other queries, please connect with our customer support team.</p>
<p>We're happy to help!</p>

<p style="margin:24px 0;">
    <a href="{{ $frontendUrl }}/contact"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; text-decoration:none; padding:10px 20px; border-radius:6px; font-weight:600;">
        Contact Support
    </a>
</p>

<p>Team Haneri</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
</p>
@endsection
