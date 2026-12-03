@extends('emails.layout')

@section('documentTitle', 'Payment Failed - Order #' . $order->id)

@section('title', 'Payment Could Not Be Completed')

@section('subtitle')
Order #{{ $order->id }}
@endsection

@section('content')
<h2 style="color:#00473e; margin-top:0;">Hello {{ $user->name }},</h2>
<p>We were unable to complete the payment for your Haneri order <strong>#{{ $order->id }}</strong>.</p>

<div style="background-color:#dff2f0; border-left:4px solid #00473e; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order:</strong> #{{ $order->id }}</p>
    <p style="margin:0 0 6px 0;"><strong>Amount:</strong> ₹{{ number_format((float) $order->total_amount, 2) }}</p>
    <p style="margin:0;"><strong>Payment Status:</strong> Failed</p>
</div>

<p>If any amount was debited by your bank, it is automatically reversed by the payment gateway within 5–7 business days. You can retry payment anytime from your Haneri account.</p>

<p style="margin:24px 0;">
    <a href="{{ $frontendUrl }}/account/orders/{{ $order->id }}"
       style="display:inline-block; background-color:#00473e; color:#ffffff; text-decoration:none; padding:10px 20px; border-radius:6px; font-weight:600;">
        Retry Payment
    </a>
</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#00473e;">{{ $supportEmail }}</a>.
</p>
@endsection
